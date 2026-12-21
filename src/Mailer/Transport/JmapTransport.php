<?php
declare(strict_types=1);

namespace Thamey\Jmap\Mailer\Transport;

use Cake\Log\LogTrait;
use Cake\Mailer\AbstractTransport;
use Cake\Mailer\Message;
use InvalidArgumentException;
use Override;
use Psr\Log\LogLevel;
use Thamey\Jmap\Http\Credentials;
use Thamey\Jmap\Http\JmapClient;
use Thamey\Jmap\Mailer\Exception\CapabilityException;
use Thamey\Jmap\Mailer\Exception\JmapException;

/**
 * Sends mail through a JMAP server (RFC 8620 / RFC 8621).
 *
 * The message is rendered by CakePHP, uploaded as blob, imported as draft and submitted
 * with an explicit envelope.
 */
class JmapTransport extends AbstractTransport
{
    use LogTrait;

    private const string LOG_SCOPE = 'jmap';

    private const string IMPORT_CREATION_ID = 'm1';

    private const string SUBMISSION_CREATION_ID = 's1';

    /**
     * Credentials (`token`, `username`, `password`) are deliberately not part of the defaults:
     * they are read once in the constructor and then removed from the configuration.
     *
     * @var array<string, mixed>
     */
    protected array $_defaultConfig = [
        'url' => null,
        'hostname' => null,
        'port' => null,
        'accountId' => null,
        'identityId' => null,
        'draftsMailboxRole' => null,
        'timeout' => 30,
    ];

    private JmapClient $client;

    /**
     * @param array<string, mixed> $config Transport configuration.
     * @throws \InvalidArgumentException If the configuration is invalid.
     */
    public function __construct(array $config = [])
    {
        parent::__construct($config);

        $timeout = $this->getConfig('timeout');
        if (!is_int($timeout) || $timeout < 1) {
            throw new InvalidArgumentException('The JMAP `timeout` must be a positive integer.');
        }
        foreach (['accountId', 'identityId', 'draftsMailboxRole'] as $key) {
            $value = $this->getConfig($key);
            if ($value !== null && (!is_string($value) || $value === '')) {
                throw new InvalidArgumentException(sprintf('The JMAP `%s` option must be a non-empty string.', $key));
            }
        }

        $credentials = Credentials::fromConfig($this->getConfig());
        $this->logConfigPrecedence();
        // Secrets must not linger in the configuration where dumps could expose them.
        unset($this->_config['token'], $this->_config['username'], $this->_config['password']);

        $this->client = new JmapClient($credentials, $timeout, $this->getConfig('accountId'));
    }

    /**
     * @inheritDoc
     */
    #[Override]
    public function send(Message $message): array
    {
        $this->checkRecipient($message);

        $headers = $message->getHeadersString(
            ['from', 'sender', 'replyTo', 'readReceipt', 'to', 'cc', 'subject', 'returnPath'],
            "\r\n",
            fn(string $value): string => str_replace(["\r", "\n"], '', $value),
        );
        $body = $message->getBodyString("\r\n");
        [$sender, $recipients] = $this->prepareEnvelope($message);

        $blobId = $this->client->upload($headers . "\r\n\r\n" . $body);
        [$mailboxId, $identityId] = $this->resolveIds($sender);

        $keep = $this->getConfig('draftsMailboxRole') !== null;
        $reference = '#' . self::SUBMISSION_CREATION_ID;
        $followUp = $keep
            ? ['onSuccessUpdateEmail' => [$reference => ['keywords/$draft' => null]]]
            : ['onSuccessDestroyEmail' => [$reference]];
        $responses = $this->client->call(
            fn(string $accountId): array => [
                [
                    'Email/import',
                    [
                        'accountId' => $accountId,
                        'emails' => [self::IMPORT_CREATION_ID => [
                            'blobId' => $blobId,
                            'mailboxIds' => [$mailboxId => true],
                            'keywords' => ['$draft' => true],
                        ]],
                    ],
                    'i',
                ],
                [
                    'EmailSubmission/set',
                    [
                        'accountId' => $accountId,
                        'create' => [self::SUBMISSION_CREATION_ID => [
                            'identityId' => $identityId,
                            'emailId' => '#' . self::IMPORT_CREATION_ID,
                            'envelope' => [
                                'mailFrom' => ['email' => $sender],
                                'rcptTo' => array_map(fn(string $email): array => ['email' => $email], $recipients),
                            ],
                        ]],
                    ] + $followUp,
                    's',
                ],
            ],
        );

        $import = $this->requireResponse($responses, 'i', 'Email/import');
        $this->assertNotRejected($import, 'notCreated', self::IMPORT_CREATION_ID, 'Email/import');
        $emailId = $import['created'][self::IMPORT_CREATION_ID]['id'] ?? null;
        if (!is_string($emailId)) {
            throw new JmapException('The JMAP server did not report the imported email.');
        }

        try {
            $submission = $this->requireResponse($responses, 's', 'EmailSubmission/set');
            $this->assertNotRejected($submission, 'notCreated', self::SUBMISSION_CREATION_ID, 'EmailSubmission/set');
            $submissionId = $submission['created'][self::SUBMISSION_CREATION_ID]['id'] ?? null;
            if (!is_string($submissionId)) {
                throw new JmapException('The JMAP server did not report the email submission.');
            }
        } catch (JmapException $e) {
            if (!$keep) {
                $this->destroyQuietly($emailId);
            }

            throw $e;
        }

        $this->warnOnImplicitFailure($responses, $emailId, $keep);

        return [
            'headers' => $headers,
            'message' => $body,
            'jmap' => ['emailId' => $emailId, 'submissionId' => $submissionId],
        ];
    }

    /**
     * Envelope sender and unique recipients (To, Cc and Bcc), as plain addresses.
     *
     * @param \Cake\Mailer\Message $message Message.
     * @return array{0: string, 1: array<int, string>}
     */
    private function prepareEnvelope(Message $message): array
    {
        $sender = array_key_first($message->getReturnPath())
            ?? array_key_first($message->getSender())
            ?? array_key_first($message->getFrom());
        if ($sender === null) {
            throw new JmapException('The message has no sender address.');
        }

        $recipients = [];
        foreach ([$message->getTo(), $message->getCc(), $message->getBcc()] as $addresses) {
            foreach (array_keys($addresses) as $email) {
                $recipients[strtolower((string)$email)] ??= (string)$email;
            }
        }

        return [(string)$sender, array_values($recipients)];
    }

    /**
     * Looks up the mailbox for the import and the identity for the submission.
     *
     * @param string $sender Envelope sender.
     * @return array{0: string, 1: string} Mailbox id and identity id.
     */
    private function resolveIds(string $sender): array
    {
        $identityId = $this->getConfig('identityId');

        $responses = $this->client->call(function (string $accountId) use ($identityId): array {
            $calls = [[
                'Mailbox/get',
                ['accountId' => $accountId, 'ids' => null, 'properties' => ['role', 'myRights']],
                'mb',
            ]];
            if ($identityId === null) {
                $calls[] = [
                    'Identity/get',
                    ['accountId' => $accountId, 'ids' => null, 'properties' => ['email']],
                    'id',
                ];
            }

            return $calls;
        }, true);

        $mailboxes = $this->requireResponse($responses, 'mb', 'Mailbox/get')['list'] ?? [];
        $identityId ??= $this->selectIdentity(
            $this->requireResponse($responses, 'id', 'Identity/get')['list'] ?? [],
            $sender,
        );

        return [$this->selectMailbox($mailboxes), $identityId];
    }

    /**
     * @param array<int, array<string, mixed>> $mailboxes Result of `Mailbox/get`.
     * @return string
     */
    private function selectMailbox(array $mailboxes): string
    {
        $wanted = $this->getConfig('draftsMailboxRole');
        $byRole = static function (string $role) use ($mailboxes): ?string {
            foreach ($mailboxes as $mailbox) {
                if (is_string($mailbox['role'] ?? null) && strtolower($mailbox['role']) === strtolower($role)) {
                    return (string)$mailbox['id'];
                }
            }

            return null;
        };

        if ($wanted !== null) {
            return $byRole($wanted)
                ?? throw new CapabilityException(sprintf('The JMAP account has no mailbox with role `%s`.', $wanted));
        }

        // Transient location: the email is destroyed right after submission.
        $mailboxId = $byRole('drafts') ?? $byRole('inbox');
        foreach ($mailboxes as $mailbox) {
            if ($mailboxId !== null) {
                break;
            }
            if (($mailbox['myRights']['mayAddItems'] ?? true) === true) {
                $mailboxId = (string)$mailbox['id'];
            }
        }

        return $mailboxId ?? throw new CapabilityException('The JMAP account has no mailbox that accepts new email.');
    }

    /**
     * Picks the identity by exact address, then by wildcard address (`*@example.org`).
     *
     * @param array<int, array<string, mixed>> $identities Result of `Identity/get`.
     * @param string $sender Envelope sender.
     * @return string
     */
    private function selectIdentity(array $identities, string $sender): string
    {
        foreach ($identities as $identity) {
            if (is_string($identity['email'] ?? null) && strcasecmp($identity['email'], $sender) === 0) {
                return (string)$identity['id'];
            }
        }
        foreach ($identities as $identity) {
            $email = $identity['email'] ?? null;
            if (!is_string($email) || !str_contains($email, '*')) {
                continue;
            }
            $pattern = '/^' . str_replace('\*', '.*', preg_quote($email, '/')) . '$/i';
            if (preg_match($pattern, $sender)) {
                return (string)$identity['id'];
            }
        }

        throw new JmapException(sprintf(
            'No JMAP identity matches the sender address `%s`. Available identities: %s.',
            $sender,
            implode(', ', array_filter(array_column($identities, 'email'), 'is_string')) ?: 'none',
        ));
    }

    /**
     * @param array<int, array{0: string, 1: array<string, mixed>, 2: string}> $responses Method responses.
     * @param string $callId Client id of the method call.
     * @param string $name Expected method response name.
     * @return array<string, mixed>
     */
    private function requireResponse(array $responses, string $callId, string $name): array
    {
        return $this->findResponse($responses, $callId, $name)
            ?? throw new JmapException(sprintf('The JMAP response lacks the result of `%s`.', $name));
    }

    /**
     * @param array<int, array{0: string, 1: array<string, mixed>, 2: string}> $responses Method responses.
     * @param string $callId Client id of the method call.
     * @param string $name Method response name.
     * @return array<string, mixed>|null
     */
    private function findResponse(array $responses, string $callId, string $name): ?array
    {
        foreach ($responses as [$responseName, $arguments, $responseCallId]) {
            if ($responseCallId !== $callId) {
                continue;
            }
            if ($responseName === 'error') {
                throw $this->rejection($arguments, $name);
            }
            if ($responseName === $name) {
                return $arguments;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $result Method response arguments.
     * @param string $property `notCreated`, ...
     * @param string $creationId Creation id.
     * @param string $method Method name, for the message.
     * @return void
     */
    private function assertNotRejected(array $result, string $property, string $creationId, string $method): void
    {
        if (isset($result[$property][$creationId])) {
            throw $this->rejection($result[$property][$creationId], $method);
        }
    }

    /**
     * @param array<string, mixed> $error JMAP error object (`type`, `description`).
     * @param string $method Method name, for the message.
     * @return \Thamey\Jmap\Mailer\Exception\JmapException
     */
    private function rejection(array $error, string $method): JmapException
    {
        $type = is_string($error['type'] ?? null) ? $error['type'] : 'unknown';
        $description = is_string($error['description'] ?? null) ? ': ' . $error['description'] : '';

        return new JmapException(sprintf('%s failed with `%s`%s', $method, $type, $description), null, null, $type);
    }

    /**
     * The mail is already sent at this point, so problems with the follow-up change are only logged.
     *
     * @param array<int, array{0: string, 1: array<string, mixed>, 2: string}> $responses Method responses.
     * @param string $emailId Id of the imported email.
     * @param bool $keep Whether the email is kept (clearing `$draft`) or destroyed.
     * @return void
     */
    private function warnOnImplicitFailure(array $responses, string $emailId, bool $keep): void
    {
        try {
            $result = $this->findResponse($responses, 's', 'Email/set');
        } catch (JmapException) {
            $result = ['notUpdated' => [$emailId => []], 'notDestroyed' => [$emailId => []]];
        }

        if (isset($result[$keep ? 'notUpdated' : 'notDestroyed'][$emailId])) {
            $this->log(
                $keep
                    ? 'The mail was sent, but the `$draft` keyword could not be cleared.'
                    : 'The mail was sent, but the transient email could not be destroyed.',
                LogLevel::WARNING,
                self::LOG_SCOPE,
            );
        }
    }

    /**
     * Removes the imported email after a failed submission; failures are only logged.
     *
     * @param string $emailId Id of the imported email.
     * @return void
     */
    private function destroyQuietly(string $emailId): void
    {
        try {
            $this->client->call(fn(string $accountId): array => [
                ['Email/set', ['accountId' => $accountId, 'destroy' => [$emailId]], 'd'],
            ]);
        } catch (JmapException) {
            $this->log(
                'The transient email could not be destroyed after a failed submission.',
                LogLevel::WARNING,
                self::LOG_SCOPE,
            );
        }
    }

    /**
     * Notes (without values) which options were ignored because another one takes precedence.
     *
     * @return void
     */
    private function logConfigPrecedence(): void
    {
        if ($this->getConfig('token') && ($this->getConfig('username') || $this->getConfig('password'))) {
            $this->log(
                'Using the bearer token; `username` and `password` are ignored.',
                LogLevel::DEBUG,
                self::LOG_SCOPE,
            );
        }
        if ($this->getConfig('url') && ($this->getConfig('hostname') || $this->getConfig('port'))) {
            $this->log('Using `url`; `hostname` and `port` are ignored.', LogLevel::DEBUG, self::LOG_SCOPE);
        }
    }
}
