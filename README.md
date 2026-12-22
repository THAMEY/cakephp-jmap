# Jmap - a mail transport plugin for CakePHP 5

A [JMAP](https://jmap.io/) (RFC 8620 / RFC 8621) email transport for CakePHP 5. It lets a CakePHP
application send mail through a JMAP-capable mail server (e.g. Stalwart) instead of SMTP.

## How it works

For every message, the transport:

1. Fetches the JMAP session resource (`GET /.well-known/jmap`, or the URL you configure) and
   validates that the server supports the `core`, `mail` and `submission` capabilities.
2. Uploads the rendered RFC 5322 message as a blob (`POST` to the session's `uploadUrl`).
3. Imports the blob as an `Email` (`Email/import`) into a mailbox.
4. Submits it with an explicit envelope (`EmailSubmission/set`), using the identity that matches
   the envelope sender.

Unless `draftsMailboxRole` is configured, the imported email is destroyed again right after a
successful submission, so sent mail is not stored on the server.

## Requirements

* PHP >= 8.3
* CakePHP >= 5.1
* A JMAP server supporting the `urn:ietf:params:jmap:core`, `urn:ietf:params:jmap:mail` and
  `urn:ietf:params:jmap:submission` capabilities

## Installation

Install the plugin into your CakePHP application with [composer](https://getcomposer.org):

```bash
composer require thamey/cakephp-jmap
```

The plugin has no database schema, controllers, or middleware; loading it is enough:

```php
// src/Application.php
$this->addPlugin('Thamey/Jmap');
```

## Configuration

Configure the transport in `config/app.php` (or `config/app_local.php` for secrets) under the
`EmailTransport` key, and reference it from an `Email` profile:

```php
use Cake\Mailer\Mailer;

return [
    'EmailTransport' => [
        'jmap' => [
            'className' => 'Thamey/Jmap.Jmap', // Thamey\Jmap\Mailer\Transport\JmapTransport
            'host'      => env('JAMP_HOST', 'mail.example.org'),  // or: 'url' => 'https://mail.example.org'
            'username'  => env('JMAP_USERNAME'),
            'password'  => env('JMAP_PASSWORD'),
            // or, with an API token instead of basic auth:
            // 'token' => env('JMAP_TOKEN'),
        ],
    ],
    'Email' => [
        'default' => [
            'transport' => 'jmap',
            'from'      => 'me@example.org',
        ],
    ],
];
```

The fully qualified class name (`\Thamey\Jmap\Mailer\Transport\JmapTransport::class`) works as
`className` as well.

### Transport options

| Key | Type | Default | Description |
|---|---|---|---|
| `className` | string | – | `Thamey/Jmap.Jmap` (or the FQCN). |
| `url` | string\|null | `null` | Server base URL (`https://host[:port]`) or full session URL. An empty path or `/` gets `/.well-known/jmap` appended; any other path is used verbatim as the session URL. Must be `https` (`http` is only accepted for `localhost`/`127.0.0.1`). |
| `host` | string\|null | `null` | Plain host name only (no scheme, path or port), e.g. `mail.example.org`. IPv6 literals in brackets (`[2001:db8::1]`) are allowed. |
| `port` | int\|null | `null` | TCP port 1–65535; only used together with `host`. |
| `token` | string\|null | `null` | Bearer/API token. Takes precedence over `username`/`password`. |
| `username` | string\|null | `null` | Username for HTTP basic auth (must not contain a colon). |
| `password` | string\|null | `null` | Password or app password for HTTP basic auth. |
| `accountId` | string\|null | auto | JMAP account to use. Auto-detected from the session's `primaryAccounts` (submission, then mail) when not set. |
| `identityId` | string\|null | auto | Identity used for the submission. Auto-detected by matching the envelope sender against the account's identities (exact match first, then wildcard addresses like `*@example.org`). |
| `draftsMailboxRole` | string\|null | `null` | Role of the mailbox the message is stored in (e.g. `sent`). When set, the `$draft` keyword is cleared after sending and the email is kept. When not set, the email is destroyed after a successful submission. |
| `timeout` | int | `30` | HTTP timeout in seconds (positive integer), applied to every request. |

Exactly one server location is required: `url`, or `host` (optionally with `port`). If both `url`
and `host`/`port` are set, `url` wins and a `debug` log line notes that `host`/`port` are ignored.
Invalid configuration (missing location, invalid `host`, `port` without `host` or out of range,
non-positive `timeout`, missing credentials) throws an `InvalidArgumentException` when the
transport is constructed.

There is no user-configurable HTTP client: the transport creates a `Cake\Http\Client` internally
with TLS peer verification always enabled.

## Usage

Sending works through the standard CakePHP mailer API — nothing changes compared to any other
transport:

```php
use Cake\Mailer\Mailer;

$mailer = new Mailer('default'); // uses the 'jmap' transport from the profile above
$mailer
    ->setTo('recipient@example.org')
    ->setSubject('Hello')
    ->deliver('Plain text body');
```

You can also pick the transport explicitly:

```php
$mailer->setTransport('jmap');
```

The envelope sender is taken from `Return-Path`, then `Sender`, then `From`; recipients are the
union of `To`, `Cc` and `Bcc`. The returned result array of `send()` contains the usual `headers`
and `message` keys plus a `jmap` key with the server-side `emailId` and `submissionId`.

## Errors and logging

All failures while talking to the JMAP server are thrown as
`Thamey\Jmap\Mailer\Exception\JmapException` (a `Cake\Core\Exception\CakeException`); the
exception code carries the HTTP status code when there was one, and `getJmapType()` returns the
JMAP error type (e.g. `forbiddenFrom`) when the server reported one.

* `AuthenticationException` – the server rejected the credentials (HTTP 401) or denied access
  (HTTP 403).
* `CapabilityException` – the server or account lacks something required for sending (missing
  capability, unknown `accountId`, read-only account, no suitable mailbox).

Secrets are never logged and never appear in exception messages; `token`, `username` and
`password` are removed from the transport configuration right after construction. Informational
messages (which options take precedence, follow-up failures after the mail was already sent) are
written to the `jmap` log scope.

## Security notes

* HTTPS only (except `http://localhost` / `http://127.0.0.1` for local development); TLS
  verification is always on and not configurable.
* The `Authorization` header is never sent to another origin: redirects are followed manually,
  at most 3 times, only within the same origin (scheme + host + port), and only for `GET` with
  301/302/303. The session's `apiUrl`/`uploadUrl` must be on the same origin as the session URL.
* Credentials in the `url` (userinfo) are rejected.

## Development

```bash
composer test      # PHPUnit
composer cs-check  # code style
composer stan      # PHPStan
```

## License

MIT — see [LICENSE](LICENSE) if present, otherwise the license stated in `composer.json`.
