<?php
declare(strict_types=1);

namespace Thamey\Jmap\Http;

use Closure;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Validated authentication and server location taken from the transport configuration.
 *
 * The secret is kept inside a closure so that dumping the object (`var_export()`, `var_dump()`, ...)
 * can never reveal it.
 */
final class Credentials
{
    private const string WELL_KNOWN_PATH = '/.well-known/jmap';

    /**
     * @param \Closure(): string $authorization Returns the value of the `Authorization` header.
     * @param string $sessionUrl Absolute URL of the JMAP session resource.
     */
    private function __construct(
        private readonly Closure $authorization,
        private readonly string $sessionUrl,
    ) {
    }

    /**
     * Builds the credentials from transport configuration (keys `url`, `hostname`, `port`,
     * `token`, `username`, `password`).
     *
     * @param array<string, mixed> $config Transport configuration.
     * @return self
     * @throws \InvalidArgumentException If credentials or server location are missing or invalid.
     */
    public static function fromConfig(#[SensitiveParameter] array $config): self
    {
        $sessionUrl = self::resolveSessionUrl(
            self::optionalString($config, 'url'),
            self::optionalString($config, 'hostname'),
            $config['port'] ?? null,
        );

        $token = self::optionalString($config, 'token');
        if ($token !== null) {
            if (preg_match('/[\x00-\x20\x7f]/', $token)) {
                throw new InvalidArgumentException(
                    'The JMAP `token` must not contain whitespace or control characters.',
                );
            }
            $header = 'Bearer ' . $token;

            return new self(static fn(): string => $header, $sessionUrl);
        }

        $username = self::optionalString($config, 'username');
        $password = self::optionalString($config, 'password');
        if ($username === null || $password === null) {
            $missing = array_filter([
                '`username`' => $username === null,
                '`password`' => $password === null,
            ]);
            throw new InvalidArgumentException(sprintf(
                'Missing JMAP credentials: configure `token`, or both `username` and `password` (missing: %s).',
                implode(', ', array_keys($missing)),
            ));
        }
        if (str_contains($username, ':')) {
            throw new InvalidArgumentException('The JMAP `username` must not contain a colon.');
        }
        $header = 'Basic ' . base64_encode($username . ':' . $password);

        return new self(static fn(): string => $header, $sessionUrl);
    }

    /**
     * Value for the `Authorization` request header.
     *
     * @return string
     */
    public function getAuthorizationHeader(): string
    {
        return ($this->authorization)();
    }

    /**
     * Absolute URL of the JMAP session resource.
     *
     * @return string
     */
    public function getSessionUrl(): string
    {
        return $this->sessionUrl;
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['sessionUrl' => $this->sessionUrl];
    }

    /**
     * @param array<string, mixed> $config Configuration.
     * @param string $key Key to read.
     * @return string|null `null` for unset or empty values.
     */
    private static function optionalString(array $config, string $key): ?string
    {
        $value = $config[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('The JMAP `%s` option must be a string.', $key));
        }

        return $value;
    }

    /**
     * @param string|null $url Configured `url`.
     * @param string|null $hostname Configured `hostname`.
     * @param mixed $port Configured `port`.
     * @return string
     */
    private static function resolveSessionUrl(?string $url, ?string $hostname, mixed $port): string
    {
        if ($port !== null && (!is_int($port) || $port < 1 || $port > 65535)) {
            throw new InvalidArgumentException('The JMAP `port` must be an integer between 1 and 65535.');
        }

        if ($url !== null) {
            return self::normaliseUrl($url);
        }
        if ($hostname === null) {
            throw new InvalidArgumentException(
                $port === null
                    ? 'Missing JMAP server location: configure `url` or `hostname`.'
                    : 'The JMAP `port` requires `hostname`.',
            );
        }
        if (!self::isValidHostname($hostname)) {
            throw new InvalidArgumentException(
                'The JMAP `hostname` must be a plain host name without scheme, path or port.',
            );
        }

        return 'https://' . $hostname . ($port !== null ? ':' . $port : '') . self::WELL_KNOWN_PATH;
    }

    /**
     * @param string $url Configured `url`.
     * @return string
     */
    private static function normaliseUrl(string $url): string
    {
        $parts = preg_match('/[\x00-\x20\x7f]/', $url) ? false : parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new InvalidArgumentException('The JMAP `url` must be an absolute URL.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('The JMAP `url` must not contain credentials.');
        }

        $scheme = strtolower($parts['scheme']);
        $isLocal = in_array(strtolower($parts['host']), ['localhost', '127.0.0.1'], true);
        if ($scheme !== 'https' && !($scheme === 'http' && $isLocal)) {
            throw new InvalidArgumentException('The JMAP `url` must use https.');
        }

        $path = $parts['path'] ?? '';
        if ($path === '' || $path === '/') {
            $path = self::WELL_KNOWN_PATH;
        }

        return $scheme . '://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . $path
            . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /**
     * @param string $hostname Configured `hostname`.
     * @return bool
     */
    private static function isValidHostname(string $hostname): bool
    {
        if (preg_match('/^\[([0-9A-Fa-f:.]+)\]$/', $hostname, $matches)) {
            return filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        return (bool)preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$/', $hostname);
    }
}
