<?php
declare(strict_types=1);

namespace Thamey\Jmap\Http;

use Cake\Http\Client;
use Cake\Http\Client\Request;
use Cake\Http\Client\Response;
use Closure;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Thamey\Jmap\Mailer\Exception\AuthenticationException;
use Thamey\Jmap\Mailer\Exception\CapabilityException;
use Thamey\Jmap\Mailer\Exception\JmapException;

/**
 * Minimal JMAP client: session discovery, blob upload and API calls.
 *
 * Redirects are followed manually and only within the same origin, so that the
 * `Authorization` header is never sent to another host.
 *
 * @phpstan-type Session array{
 *     apiUrl: string,
 *     uploadUrl: string,
 *     accountId: string,
 *     maxSizeUpload: int|null,
 *     maxSizeRequest: int|null,
 *     maxCallsInRequest: int|null,
 * }
 */
final class JmapClient
{
    public const string CAPABILITY_CORE = 'urn:ietf:params:jmap:core';
    public const string CAPABILITY_MAIL = 'urn:ietf:params:jmap:mail';
    public const string CAPABILITY_SUBMISSION = 'urn:ietf:params:jmap:submission';

    private const int MAX_REDIRECTS = 3;

    private const array REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    /**
     * @var \Cake\Http\Client
     */
    private Client $http;

    /**
     * @var array<string, mixed>|null
     * @phpstan-var Session|null
     */
    private ?array $session = null;

    /**
     * @param \Thamey\Jmap\Http\Credentials $credentials Authentication and session location.
     * @param int $timeout HTTP timeout in seconds, applied to every request.
     * @param string|null $accountId Account to use; detected from the session when `null`.
     */
    public function __construct(
        private readonly Credentials $credentials,
        int $timeout,
        private readonly ?string $accountId = null,
    ) {
        $this->http = new Client([
            'timeout' => $timeout,
            'ssl_verify_peer' => true,
            'ssl_verify_peer_name' => true,
            'ssl_verify_host' => true,
        ]);
    }

    /**
     * Uploads a raw message as blob.
     *
     * Retried once with a fresh session when a memoised session is rejected (401/404).
     *
     * @param string $content RFC 5322 message.
     * @return string The blob id.
     * @throws \Thamey\Jmap\Mailer\Exception\JmapException
     */
    public function upload(string $content): string
    {
        return $this->withSession(function (array $session) use ($content): string {
            if ($session['maxSizeUpload'] !== null && strlen($content) > $session['maxSizeUpload']) {
                throw new JmapException(sprintf(
                    'The message (%d bytes) exceeds the server upload limit of %d bytes.',
                    strlen($content),
                    $session['maxSizeUpload'],
                ));
            }

            $url = str_replace('{accountId}', rawurlencode($session['accountId']), $session['uploadUrl']);
            $response = $this->send('POST', $url, 'message/rfc822', $content);
            $data = $this->decode($this->assertSuccess($response));

            if (!isset($data['blobId']) || !is_string($data['blobId']) || $data['blobId'] === '') {
                throw new JmapException('The JMAP upload response does not contain a blob id.');
            }

            return $data['blobId'];
        }, true);
    }

    /**
     * Executes JMAP method calls.
     *
     * @param \Closure $buildCalls Receives the account id and returns the list of method calls
     *   (`[name, arguments, callId]`). Called again when the request is retried.
     * @param bool $retry Whether the request is safe to repeat once with a fresh session after a
     *   401/404 on a memoised session. Never enable it for requests that create mail.
     * @return array<int, array{0: string, 1: array<string, mixed>, 2: string}> Method responses.
     * @throws \Thamey\Jmap\Mailer\Exception\JmapException
     */
    public function call(Closure $buildCalls, bool $retry = false): array
    {
        return $this->withSession(function (array $session) use ($buildCalls): array {
            $calls = $buildCalls($session['accountId']);
            if ($session['maxCallsInRequest'] !== null && count($calls) > $session['maxCallsInRequest']) {
                throw new JmapException('The request exceeds the number of method calls allowed by the server.');
            }

            $body = json_encode([
                'using' => [self::CAPABILITY_CORE, self::CAPABILITY_MAIL, self::CAPABILITY_SUBMISSION],
                'methodCalls' => $calls,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if ($session['maxSizeRequest'] !== null && strlen($body) > $session['maxSizeRequest']) {
                throw new JmapException(sprintf(
                    'The request (%d bytes) exceeds the server limit of %d bytes.',
                    strlen($body),
                    $session['maxSizeRequest'],
                ));
            }

            $response = $this->send('POST', $session['apiUrl'], 'application/json', $body);
            $data = $this->decode($this->assertSuccess($response));
            if (!isset($data['methodResponses']) || !is_array($data['methodResponses'])) {
                throw new JmapException('The JMAP response does not contain `methodResponses`.');
            }

            /** @var array<int, array{0: string, 1: array<string, mixed>, 2: string}> */
            return $data['methodResponses'];
        }, $retry);
    }

    /**
     * Runs an operation with the memoised session.
     *
     * @template T
     * @param \Closure(array<string, mixed>): T $operation Operation receiving the session.
     * @param bool $retry Retry once with a freshly fetched session after 401/404 on a memoised one.
     * @return T
     */
    private function withSession(Closure $operation, bool $retry): mixed
    {
        $memoised = $this->session !== null;

        try {
            return $operation($this->getSession());
        } catch (JmapException $e) {
            if (!$memoised || !$retry || !in_array($e->getCode(), [401, 404], true)) {
                throw $e;
            }
        }

        $this->session = null;

        return $operation($this->getSession());
    }

    /**
     * @return array<string, mixed>
     * @phpstan-return Session
     */
    private function getSession(): array
    {
        return $this->session ??= $this->fetchSession();
    }

    /**
     * @return array<string, mixed>
     * @phpstan-return Session
     */
    private function fetchSession(): array
    {
        $sessionUrl = $this->credentials->getSessionUrl();
        $data = $this->decode($this->assertSuccess($this->send('GET', $sessionUrl)));

        $capabilities = $data['capabilities'] ?? null;
        if (!is_array($capabilities)) {
            throw new JmapException('The JMAP session does not contain `capabilities`.');
        }
        foreach ([self::CAPABILITY_CORE, self::CAPABILITY_MAIL, self::CAPABILITY_SUBMISSION] as $capability) {
            if (!array_key_exists($capability, $capabilities)) {
                throw new CapabilityException(sprintf('The JMAP server does not support `%s`.', $capability));
            }
        }

        $urls = [];
        foreach (['apiUrl', 'uploadUrl'] as $key) {
            if (!isset($data[$key]) || !is_string($data[$key]) || $data[$key] === '') {
                throw new JmapException(sprintf('The JMAP session does not contain `%s`.', $key));
            }
            $urls[$key] = $this->resolveUrl($sessionUrl, $data[$key]);
            if (!$this->isSameOrigin($sessionUrl, $urls[$key])) {
                throw new JmapException(sprintf(
                    'The JMAP `%s` is on a different origin than the session; refusing to send credentials there.',
                    $key,
                ));
            }
        }

        $core = is_array($capabilities[self::CAPABILITY_CORE]) ? $capabilities[self::CAPABILITY_CORE] : [];

        return [
            'apiUrl' => $urls['apiUrl'],
            'uploadUrl' => $urls['uploadUrl'],
            'accountId' => $this->detectAccountId($data),
            'maxSizeUpload' => self::optionalInt($core, 'maxSizeUpload'),
            'maxSizeRequest' => self::optionalInt($core, 'maxSizeRequest'),
            'maxCallsInRequest' => self::optionalInt($core, 'maxCallsInRequest'),
        ];
    }

    /**
     * Account detection using only RFC 8620 §2 mechanisms.
     *
     * @param array<string, mixed> $session Decoded session resource.
     * @return string
     */
    private function detectAccountId(array $session): string
    {
        $accounts = is_array($session['accounts'] ?? null) ? $session['accounts'] : [];

        if ($this->accountId !== null) {
            $accountId = $this->accountId;
            if (!isset($accounts[$accountId]) || !is_array($accounts[$accountId])) {
                throw new CapabilityException('The configured `accountId` does not exist on the JMAP server.');
            }
        } else {
            $primary = is_array($session['primaryAccounts'] ?? null) ? $session['primaryAccounts'] : [];
            $accountId = $primary[self::CAPABILITY_SUBMISSION] ?? $primary[self::CAPABILITY_MAIL] ?? null;
            if (!is_string($accountId) || $accountId === '') {
                throw new CapabilityException(
                    'The JMAP server names no primary account for mail submission; configure `accountId`.',
                );
            }
        }

        if (($accounts[$accountId]['isReadOnly'] ?? false) === true) {
            throw new CapabilityException('The JMAP account is read-only and cannot be used for sending.');
        }

        return $accountId;
    }

    /**
     * Sends a request, following same-origin redirects manually.
     *
     * @param string $method HTTP method.
     * @param string $url Absolute URL.
     * @param string|null $contentType Content type of the body.
     * @param string|null $body Request body.
     * @return \Cake\Http\Client\Response
     * @throws \Thamey\Jmap\Mailer\Exception\JmapException
     */
    private function send(string $method, string $url, ?string $contentType = null, ?string $body = null): Response
    {
        $headers = [
            'Authorization' => $this->credentials->getAuthorizationHeader(),
            'Accept' => 'application/json',
        ];
        if ($contentType !== null) {
            $headers['Content-Type'] = $contentType;
        }

        for ($redirects = 0;; $redirects++) {
            try {
                $response = $this->http->send(new Request($url, $method, $headers, $body), $this->http->getConfig());
            } catch (ClientExceptionInterface $e) {
                throw new JmapException('The JMAP request failed: ' . $e->getMessage(), null, $e);
            }

            $status = $response->getStatusCode();
            if (!in_array($status, self::REDIRECT_STATUSES, true)) {
                return $response;
            }

            if ($redirects >= self::MAX_REDIRECTS) {
                throw new JmapException('The JMAP server redirected too many times.', $status);
            }
            if ($method !== 'GET' && in_array($status, [301, 302, 303], true)) {
                throw new JmapException(
                    sprintf('Refusing to follow a %d redirect of a %s request.', $status, $method),
                    $status,
                );
            }
            $location = $response->getHeaderLine('Location');
            if ($location === '') {
                throw new JmapException('The JMAP server sent a redirect without a Location header.', $status);
            }

            $target = $this->resolveUrl($url, $location);
            if (!$this->isSameOrigin($url, $target)) {
                throw new JmapException(
                    'The JMAP server redirected to another origin; refusing to send credentials there.',
                    $status,
                );
            }
            $url = $target;
        }
    }

    /**
     * @param \Cake\Http\Client\Response $response Response to check.
     * @return \Cake\Http\Client\Response
     * @throws \Thamey\Jmap\Mailer\Exception\JmapException
     */
    private function assertSuccess(Response $response): Response
    {
        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 300) {
            return $response;
        }
        if ($status === 401 || $status === 403) {
            throw new AuthenticationException(
                sprintf('JMAP authentication or authorization failed (HTTP %d).', $status),
                $status,
            );
        }

        // Request-level errors are RFC 7807 problem details, e.g. `urn:ietf:params:jmap:error:limit`.
        $type = null;
        try {
            $problem = $this->decode($response);
            $type = is_string($problem['type'] ?? null) ? $problem['type'] : null;
        } catch (JmapException) {
        }

        throw new JmapException(
            sprintf('The JMAP server answered with HTTP %d%s.', $status, $type !== null ? ' (' . $type . ')' : ''),
            $status,
            null,
            $type,
        );
    }

    /**
     * @param \Cake\Http\Client\Response $response Response with a JSON body.
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        try {
            $data = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new JmapException('The JMAP server sent a response that is not valid JSON.', null, $e);
        }
        if (!is_array($data)) {
            throw new JmapException('The JMAP server sent an unexpected JSON response.');
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $values Values.
     * @param string $key Key.
     * @return int|null
     */
    private static function optionalInt(array $values, string $key): ?int
    {
        return isset($values[$key]) && is_int($values[$key]) && $values[$key] > 0 ? $values[$key] : null;
    }

    /**
     * @param string $first First URL.
     * @param string $second Second URL.
     * @return bool
     */
    private function isSameOrigin(string $first, string $second): bool
    {
        $origin = static function (string $url): ?string {
            $parts = parse_url($url);
            if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
                return null;
            }
            $scheme = strtolower($parts['scheme']);

            $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

            return $scheme . '://' . strtolower($parts['host']) . ':' . $port;
        };

        $firstOrigin = $origin($first);

        return $firstOrigin !== null && $firstOrigin === $origin($second);
    }

    /**
     * Resolves a (possibly relative) reference against a base URL (RFC 3986 §5).
     *
     * @param string $base Absolute base URL.
     * @param string $reference URL or relative reference.
     * @return string
     */
    private function resolveUrl(string $base, string $reference): string
    {
        $reference = explode('#', $reference, 2)[0];
        if (preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $reference)) {
            return $reference;
        }

        $parts = parse_url($base);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new JmapException('Cannot resolve a relative JMAP URL.');
        }
        $authority = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

        if (str_starts_with($reference, '//')) {
            return $parts['scheme'] . ':' . $reference;
        }

        $basePath = $parts['path'] ?? '/';
        $query = '';
        if (str_contains($reference, '?')) {
            [$reference, $query] = explode('?', $reference, 2);
            $query = '?' . $query;
        } elseif ($reference === '') {
            $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        }

        if ($reference === '') {
            $path = $basePath;
        } elseif (str_starts_with($reference, '/')) {
            $path = $reference;
        } else {
            $path = substr($basePath, 0, (int)strrpos($basePath, '/') + 1) . $reference;
        }

        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                if (count($segments) > 1) {
                    array_pop($segments);
                }
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }
        if (in_array(basename($path), ['.', '..'], true)) {
            $segments[] = '';
        }

        return $parts['scheme'] . '://' . $authority . implode('/', $segments) . $query;
    }
}
