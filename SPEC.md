# SPEC: `thamey/cakephp-jmap` – JMAP Email Transport for CakePHP 5

Status: Draft v1 · Scope: **sending mail only**

Normative keywords (MUST, SHOULD, MAY) follow RFC 2119.

## 1. Purpose & Scope

A CakePHP 5 plugin, installed with `composer require thamey/cakephp-jmap`, that adds a mailer transport speaking JMAP (RFC 8620 Core, RFC 8621 Mail) so that `Cake\Mailer\Mailer` can send through a JMAP server exactly like it does with the built-in `Smtp`, `Mail` or `Debug` transports.

**In scope:** session discovery, authentication, delivery of one `Cake\Mailer\Message` via JMAP (blob upload, `Email/import`, `EmailSubmission/set`), error mapping, tests (unit + one live test).

**Out of scope:** reading, listing, searching, deleting mail; mailbox management; push/EventSource; contacts/calendars; queueing/retry (use `cakephp/queue` in the app).

**Reference server:** Stalwart Mail Server at `https://mail.thamey.de` (live test target).

## 2. CakePHP 5 Conventions (binding)

The implementation MUST follow current CakePHP 5 idioms:

| Area | Requirement |
|---|---|
| PHP | **Minimum PHP 8.3 is a hard requirement** (PHP 8.2 is end of life); PHP < 8.3 is not supported. PHP 8.3 language and standard-library features MAY be used (e.g. typed class constants, `#[\Override]`, `json_validate()`, readonly improvements). Features introduced after 8.3 MUST NOT be used (code must run unchanged on 8.3, 8.4 and later) and the code must not trigger deprecations on newer versions (e.g. no implicit nullable parameter types). `declare(strict_types=1);` in every file, full scalar/return types, typed properties, `readonly`/enums where useful. No `@var` docblocks that duplicate native types. |
| CakePHP | Minimum **CakePHP 5.1** (`^5.1`). No API introduced after 5.1 may be used unless guarded; `prefer-lowest` is run locally. Newer 5.x releases are supported. |
| Coding standard | `cakephp/cakephp-codesniffer` (`phpcs`), PSR-12-based CakePHP ruleset; static analysis with PHPStan (level ≥ 6). |
| Base class | Transport extends `Cake\Mailer\AbstractTransport` and implements `send(Message $message): array`. |
| Configuration | Use `InstanceConfigTrait` features inherited from `AbstractTransport`: defaults in `protected array $_defaultConfig`, read via `getConfig()` / `getConfigOrFail()`. No custom config parser, no `env()` calls inside the transport (apps use `env()` in `app_local.php`). |
| Recipient check | Call inherited `checkRecipient()` first. |
| HTTP | Use `Cake\Http\Client` (PSR-18 compatible). No Guzzle or other new runtime dependency. |
| Errors | Throw `Cake\Core\Exception\CakeException` subclasses (namespace `Thamey\Jmap\Mailer\Exception`); `InvalidArgumentException` for invalid configuration. |
| Logging | `Cake\Log\LogTrait` with scope `jmap`. Credentials, tokens, and message bodies MUST NEVER be logged. |
| Plugin class | None. The plugin has no routes, middleware, console commands, services, bootstrap, controllers or schema, so no `JmapPlugin` class is shipped; CakePHP falls back to a default `BasePlugin` named `Thamey/Jmap` (see §3 #7). |
| Minimalism | Anything without a purpose is removed from the plugin (no stub hooks, empty dirs, unused files or config keys). |
| Naming | Vendor-prefixed plugin `Thamey/Jmap` (CakePHP convention `Vendor/Plugin`, like `CakeDC/Users`): PSR-4 root `Thamey\Jmap\` → `src/`, test root `Thamey\Jmap\Test\` → `tests/`. Composer package stays lowercase `thamey/cakephp-jmap`. Class `Thamey\Jmap\Mailer\Transport\JmapTransport` (CakePHP naming: `<Name>Transport` under `Mailer/Transport`). |
| Tests | PHPUnit 10.5/11 with `Cake\TestSuite\TestCase`, files under `tests/TestCase/…` mirroring `src/`. |
| Docs | Docblocks only where they add info (templates/generics, `@throws`). README is authored separately by the documenter (not part of this spec). |

## 3. Review of the Current Repository (consistency with a fresh CakePHP 5 plugin)

Findings against the existing bake-generated skeleton, with required action:

| # | File | Finding | Action |
|---|---|---|---|
| 1 | `composer.json` | `cakephp/cakephp: 5.1.*` locks to 5.1 only; target is 5.1 and up. | Change to `^5.1`; set `"php": ">=8.3"`. |
| 2 | `composer.json` | `phpunit/phpunit ^10.1` – CakePHP 5 uses `^10.5 \|\| ^11.1`. | Align. |
| 3 | `composer.json` | Missing dev tooling: `cakephp/cakephp-codesniffer`, `phpstan/phpstan`; no `scripts` (`test`, `cs-check`, `cs-fix`, `stan`). | Add. |
| 4 | `composer.json` | `autoload-dev` maps `Cake\Test\` to `vendor/cakephp/cakephp/tests/` – standard for plugin skeleton, keep. Add `"ext-json"`. Add `suggest`/`keywords`/`homepage`/`support` metadata for Packagist. | Add. |
| 5 | `composer.json` | `type: cakephp-plugin` and PSR-4 `Jmap\\` must become `Thamey\\Jmap\\` (and `autoload-dev` `Jmap\\Test\\` → `Thamey\\Jmap\\Test\\`) so that `cakephp/plugin-installer` derives plugin name `Thamey/Jmap`. `type: cakephp-plugin` is correct. | Change namespace; keep type. |
| 6 | `README.md` | Already corrected by the owner; will be rewritten by the documenter. | None. |
| 7 | `src/JmapPlugin.php` | Only contains unused hooks (routes `/jmap`, middleware, console, services, bootstrap). | **Delete.** `PluginCollection::create()` falls back to a default `BasePlugin` when no plugin class exists; name `Thamey/Jmap` comes from `plugins.php`/`addPlugin('Thamey/Jmap')`. Verify in a unit test that `addPlugin('Thamey/Jmap')` loads (the fallback `BasePlugin` reports the vendor-prefixed name `Thamey/Jmap`) and that `Thamey/Jmap.Jmap` resolves to `JmapTransport`. If this fails, re-add a minimal class with all `*Enabled` flags `false`. |
| 8 | `src/Controller/AppController.php` | Transport plugin has no controllers; creates a hard dependency on host app classes. | **Delete** (and `src/Controller/`). |
| 9 | `tests/bootstrap.php` | Loads `tests/schema.sql` via `SchemaLoader`; plugin has no DB. | Remove schema loading; delete `tests/schema.sql`. Keep root-finding and Cake test bootstrap. |
| 10 | `phpunit.xml.dist` | `tests/TestCase/` does not exist; fixture extension unused; no `live` group handling. | Create `tests/TestCase/`; drop fixture extension; exclude group `live` by default (§9). |
| 11 | repo root | No `.gitignore` (`/vendor/`, `composer.lock`, `.phpunit.cache/`, `phpunit.xml`, `.env*`), `phpcs.xml`, `phpstan.neon`, (no `LICENSE`, `CHANGELOG` or CI workflow – explicitly not wanted). | Add the listed config files only. `composer.lock` is NOT committed for a library. |
| 12 | `vendor/` | Dependencies not installed. | `composer install` before testing. |

## 4. Installation & Configuration (user-facing contract)

### 4.1 Loading

```
composer require thamey/cakephp-jmap
bin/cake plugin load Thamey/Jmap
```

(Plugin name `Thamey/Jmap`; adds `$this->addPlugin('Thamey/Jmap')` in `Application::bootstrap()`.)

### 4.2 Transport class name

CakePHP's `TransportRegistry` resolves `className` via `App::className($class, 'Mailer/Transport', 'Transport')`:

* A plain `'Jmap'` resolves only to `App\Mailer\Transport\JmapTransport` or `Cake\Mailer\Transport\JmapTransport`, **not** into a plugin namespace.
* The idiomatic CakePHP plugin syntax is therefore the documented configuration:

```php
// config/app_local.php  (secrets) – or config/app.php
'EmailTransport' => [
    'jmap' => [
        'className' => 'Thamey/Jmap.Jmap',   // Thamey\Jmap\Mailer\Transport\JmapTransport
        'hostname' => 'mail.thamey.de',   // or: 'url' => 'https://mail.thamey.de'
        'username' => env('JMAP_USERNAME'),
        'password' => env('JMAP_PASSWORD'),
        // or: 'token' => env('JMAP_TOKEN'),
    ],
],
'Email' => [
    'default' => ['transport' => 'jmap', 'from' => 'me@thamey.de'],
],
```

* The `Email` key is the standard CakePHP 5 mailer-profile config (the app skeleton's `config/bootstrap.php` calls `Mailer::setConfig(Configure::consume('Email'))`; `EmailTransport` is consumed by `TransportFactory::setConfig()`). `Cake\Mailer\Email` was removed in CakePHP 4, the profile config keys were not.
* FQCN (`\Thamey\Jmap\Mailer\Transport\JmapTransport::class`) MUST also work (supported natively by `App::className()`).
* **Decision (closed):** `Thamey/Jmap.Jmap` (class `Jmap` in plugin `Thamey/Jmap`) is the official class name, following the standard CakePHP `Vendor/Plugin.Class` plugin-syntax convention. (Supersedes the earlier plain `Jmap.Jmap`: vendor prefix avoids collisions with other plugins named `Jmap`.) No `class_alias()` shim.

The mailer usage is unchanged:

```php
(new Mailer('default'))->setTo('x@example.org')->setSubject('Hi')->deliver('Text');
$mailer->setTransport('jmap'); // also works
```

### 4.3 Configuration keys

All options live in the transport config array (`app.php` / `app_local.php`). Defaults are declared in `$_defaultConfig`. Everything except `className` and the server location (`url` **or** `hostname`) and credentials is optional and auto-detected or defaulted.

| Key | Type | Default | Description |
|---|---|---|---|
| `className` | string | – | `Thamey/Jmap.Jmap`. |
| `url` | string\|null | `null` | Server base URL (`https://host[:port]`) or full session URL. Path empty or just `/` → `/.well-known/jmap` is appended (RFC 8620 §2.2); any other path → used verbatim as the session URL (§4.3.1). Must be `https`. |
| `hostname` | string\|null | `null` | Plain hostname only (no scheme, path, or port), e.g. `mail.thamey.de`. |
| `port` | int\|null | `null` | TCP port 1–65535; only used together with `hostname`. Omitted from the URL when not set (→ 443). |
| `token` | string\|null | `null` | API token / bearer token. |
| `username` | string\|null | `null` | Username (basic auth). |
| `password` | string\|null | `null` | Password or app password. |
| `accountId` | string\|null | auto | Detected from the session (§6.1). |
| `identityId` | string\|null | auto | Detected by matching the envelope sender (§6.3). |
| `draftsMailboxRole` | string\|null | `null` | Role of the mailbox in which the message is stored (§6.3). Not set → the sent message is not stored. |
| `timeout` | int | `30` | HTTP timeout in seconds (positive integer). |

There is **no** user-configurable HTTP client: `Cake\Http\Client` is created internally with TLS verification always on and the configured `timeout`.

### 4.3.1 Server location rules

* `url` and `hostname`/`port` are mutually exclusive in effect; **`url` is preferred** if both are present (`hostname`/`port` are then ignored; one `debug` log line, no values).
* With `hostname` only: base URL = `https://` + `hostname` + (`:` + `port` if given); the session is then fetched from `/.well-known/jmap` on it. Example: `hostname=mail.example.org`, `port=8443` → `https://mail.example.org:8443/.well-known/jmap`.
* `hostname` containing `://`, `/`, `?`, `#`, `@`, whitespace or a `:`-port suffix → `InvalidArgumentException` (IPv6 literals in brackets are allowed). `port` without `hostname` (and no `url`) or out of range → `InvalidArgumentException`.
* Neither `url` nor `hostname` → `InvalidArgumentException`.
* `url` path rule: empty path or a lone `/` (`https://mail.example.org`, `https://mail.example.org/`) → `/.well-known/jmap` is appended; any other path (e.g. `https://mail.example.org/jmap/session`) is the session URL and used verbatim. The query string, if any, is preserved.
* `timeout` not a positive integer → `InvalidArgumentException`.

### 4.4 Credential rules

* Credentials are **mutually exclusive in effect**; it is sufficient to configure either `token` **or** `username` + `password`.
* If `token` is a non-empty string → `Authorization: Bearer <token>`; `username`/`password` are ignored even if present (token wins). Log one `debug` line in scope `jmap` (no values).
* Else if `username` and `password` are both non-empty → `Authorization: Basic base64(username:password)`.
* Else (nothing usable, or only one of username/password) → throw `InvalidArgumentException` **in the transport constructor** (fail fast when `TransportFactory` builds the transport; no network access in the constructor) with a message naming the missing keys (never values). All other configuration rules (§4.3.1, `timeout`, non-HTTPS `url`) are validated in the constructor too.
* Non-HTTPS `url` → `InvalidArgumentException`. Plain `http` is rejected, except hosts `localhost`/`127.0.0.1` for local test servers.

## 5. Components

```mermaid
flowchart LR
    App[App code / Mailer] -->|deliver| Msg[Cake Message]
    Msg --> T[JmapTransport]
    T --> Auth[Credentials resolver]
    T --> L[Server location resolver]
    T --> S[JmapClient]
    S --> H[Cake Http Client]
    H --> Srv[(JMAP server - Stalwart)]
```

| Component | Class (namespace `Thamey\Jmap\…`) | Responsibility |
|---|---|---|
| Transport | `Mailer\Transport\JmapTransport` | Public API (`send()`), config validation, orchestration, return value. |
| Config resolution | `Http\Credentials` (small value object/factory) | Resolve token-vs-basic, build `Authorization` header (§4.4); also builds the session URL from `url` or `hostname`/`port` (§4.3.1) – may be split into a second tiny class if it grows. |
| Session | `Http\JmapClient` | Wraps an internally created `Cake\Http\Client`: session fetch (memoised per transport instance), blob upload, API calls, JSON/HTTP error mapping. |
| Exceptions | `Mailer\Exception\JmapException` (+ `AuthenticationException`, `CapabilityException`) | Typed failures; extend `CakeException`. |

Keep the surface small: no interfaces/abstractions beyond what tests require (YAGNI). Constructor of `JmapTransport` stays `__construct(array $config = [])` (inherited) so `TransportRegistry` can build it.

## 6. Behaviour

### 6.1 Session discovery

1. `GET` the session URL (§4.3.1) with the auth header. Redirects are handled **manually** by `JmapClient`; the auto-redirect of `Cake\Http\Client` MUST NOT be used (it is off by default – keep `redirect` unset/`false` – because it re-sends the request, including `Authorization`, to whatever `Location` the server names):
   * Inspect `Location` of each `301/302/303/307/308` response and resolve relative references against the current URL (Stalwart answers `/.well-known/jmap` with `307` → `/jmap/session`).
   * Follow only if the target has the same origin (scheme `https`, same host, same port); then re-issue the request with the `Authorization` header. `307`/`308` preserve method and body; `301/302/303` are followed for `GET` only.
   * Any other target (other host/port, downgrade to `http`) or any other case → `JmapException`; the request is not sent and `Authorization` is never sent cross-origin. At most 3 redirects per request.
   * The same handling applies to all requests of `JmapClient` (upload, API calls).
2. Require capabilities `urn:ietf:params:jmap:core`, `urn:ietf:params:jmap:mail`, `urn:ietf:params:jmap:submission`; otherwise `CapabilityException`.
3. Read `apiUrl`, `uploadUrl` (template with `{accountId}`), `accounts`, `primaryAccounts`.
4. **Account detection** (only when `accountId` is not configured). Only mechanisms defined by RFC 8620 §2 are used; no vendor-specific or undefined flags (e.g. no `isPrimary`) are evaluated:
   1. `primaryAccounts['urn:ietf:params:jmap:submission']` – the account the server designates as primary for sending;
   2. else `primaryAccounts['urn:ietf:params:jmap:mail']`;
   3. else `CapabilityException` asking the user to set `accountId`.
   A configured `accountId` must exist in `accounts` and not be `isReadOnly`, else `CapabilityException`.
5. Memoise the session on the transport instance. If a request made with a **memoised** session fails with `401`/`404`, drop the memo, fetch the session again and retry that request **once**, but only for requests that cannot create a mail: the blob upload and the resolve request (`Mailbox/get`, `Identity/get`). A freshly fetched session is never refetched, so a `401` on the session fetch maps directly to `AuthenticationException`.
6. The `Email/import` + `EmailSubmission/set` request is **never** retried (§7 Idempotency); a failure there surfaces as an exception.

### 6.2 Message rendering

Use CakePHP's own rendering so that behaviour matches `SmtpTransport`:

* Headers: `Message::getHeadersString([...], "\r\n")` with `from, sender, replyTo, readReceipt, returnPath, to, cc, subject` – **`Bcc` is NOT a header**.
* Body: `Message::getBodyString("\r\n")`; assemble an RFC 5322 raw message (headers, empty line, body; CRLF line ends). This preserves attachments, inline images, multipart/alternative, charset and encoding exactly as other transports.
* Raw content is uploaded as a blob (`message/rfc822`) – avoids re-mapping Cake message structure to JMAP's structured `Email/set` format.

### 6.3 Sending flow

```mermaid
sequenceDiagram
    participant M as Mailer
    participant T as JmapTransport
    participant S as JMAP server
    M->>T: send(Message)
    T->>T: checkRecipient(), validate config
    T->>S: GET /.well-known/jmap (session)
    S-->>T: apiUrl, uploadUrl, accountId
    T->>S: POST uploadUrl (raw RFC 5322)
    S-->>T: blobId
    T->>S: POST apiUrl [Mailbox/get? , Identity/get]
    S-->>T: drafts mailboxId, identities
    T->>S: POST apiUrl [Email/import (draft), EmailSubmission/set (envelope)]
    S-->>T: created emailId, submissionId
    T-->>M: array{headers, message, jmap}
```

1. **Upload blob** to `uploadUrl`.
2. **Resolve ids** (one API request): `Mailbox/get` and `Identity/get` (the latter skipped if `identityId` is configured). Target mailbox for the import:
   * `draftsMailboxRole` set → the mailbox with that role; none found → `CapabilityException`. The message is **kept** there.
   * `draftsMailboxRole` not set (default) → **the sent message is not stored**. Storing sent mail is not a goal of this plugin. Because JMAP technically requires a submitted Email to exist in some mailbox, the import uses a transient location (role `drafts`, else `inbox`, else the first writable mailbox) and the Email is destroyed right after successful submission (`onSuccessDestroyEmail`). No Sent copy is created; no further storage options are planned.
3. **Import + submit** in a single API request using a creation-id back-reference:
   * `Email/import` into the mailbox chosen in step 2 with keywords `{ "$draft": true }`.
   * `EmailSubmission/set` create with `identityId`, `emailId` = `#<creationId>`, explicit `envelope`.
   * `$draft` is always set on import (the standard RFC 8621 draft-then-submit pattern, verified against Stalwart) – in keep mode as well.
   * Keep mode: `onSuccessUpdateEmail` clears `$draft` (`keywords/$draft: null`). This is **best-effort**: the mail is already sent, so if the implicit `Email/set` reports `notUpdated`, log a `warning` in scope `jmap` (no content) and return normally.
   * Temporary mode: `onSuccessDestroyEmail`.
   * There is no sequential-calls fallback: creation-id back-references are mandatory in RFC 8620 §5.3 and verified against Stalwart (§11).
   * If import succeeded but submission failed in temporary mode, destroy the imported Email on a best-effort basis before throwing.
4. **Envelope:** `mailFrom` = `Message::getReturnPath()` → else `getSender()` → else first `getFrom()` address; `rcptTo` = unique union of `To`, `Cc`, **`Bcc`** addresses. Display names are stripped (addresses only).
5. **Identity selection:** configured `identityId`, else the identity whose `email` equals the envelope sender (case-insensitive), else wildcard identity (`*@domain`) matching, else `JmapException` listing the available identity addresses.
6. Check method responses: any `error` response, `notCreated`, or `notImported` entry (not the best-effort `$draft` clearing of step 3) → `JmapException` including JMAP `type` and `description` (no body content).
7. Return value (CakePHP contract): `['headers' => string, 'message' => string, 'jmap' => ['emailId' => …, 'submissionId' => …]]`; `headers`/`message` follow the same format as `SmtpTransport` so `Mailer::deliver()` consumers and test helpers behave identically.

### 6.4 Error mapping

| Condition | Exception |
|---|---|
| Invalid config / missing credentials | `InvalidArgumentException` |
| `401` / `403` | `AuthenticationException` (message: "authentication or authorization failed", no credentials; `403` may mean the account may not use JMAP/submission) |
| Network/timeouts/TLS failure | `JmapException` wrapping previous |
| Missing capability, unresolvable account, configured mailbox role not found, no matching identity | `CapabilityException` / `JmapException` |
| JMAP `error` / `notCreated` / `forbiddenFrom` / `tooManyRecipients` etc. | `JmapException` with JMAP `type` |
| No recipient | `Cake\Core\Exception\CakeException` from `checkRecipient()` |

Failures MUST surface as exceptions (never a silent `false`), so `Mailer::deliver()` fails visibly like with SMTP.

## 7. Non-Functional Requirements

* **Security:** HTTPS only (§4.4); TLS verification always enabled (not configurable); secrets never logged or included in exception messages; `Authorization` never sent cross-host; `password`/`token` excluded from any `__debugInfo`/dumps.
* **Performance:** ≤ 4 HTTP round trips per message with cold session (session, upload, resolve, import+submit), also with `identityId` configured (`Mailbox/get` is always needed; `identityId` only saves the `Identity/get` method call, not a round trip); 3 with a memoised session (batch sends); `timeout` applies per HTTP request; session memoised per instance for batch sends.
* **Compatibility:** PHP ≥ 8.3 (8.3–8.4+ tested), CakePHP ≥ 5.1. Servers per RFC 8620/8621 (Stalwart verified; Fastmail/Cyrus should work). No Stalwart-specific API calls.
* **Dependencies:** only `cakephp/cakephp ^5.1`, `ext-json`.
* **Idempotency:** a failed `EmailSubmission` after successful import MUST NOT leave retries creating duplicates; no automatic retry of `Email/import`/`EmailSubmission/set`; the only retry is the single session-refresh retry of upload and resolve requests (§6.1 step 5).
* **Message size:** respect session `maxSizeUpload`/`maxSizeRequest`; throw `JmapException` early when exceeded.

## 8. Directory Layout (target)

```
cakephp-jmap/
├─ composer.json
├─ phpcs.xml  phpstan.neon  phpunit.xml.dist  .gitignore  SPEC.md  (README.md by documenter)
├─ src/
│  ├─ Http/{Credentials,JmapClient}.php
│  └─ Mailer/
│     ├─ Transport/JmapTransport.php
│     └─ Exception/{JmapException,AuthenticationException,CapabilityException}.php
└─ tests/
   ├─ bootstrap.php
   └─ TestCase/
      ├─ Http/{CredentialsTest,JmapClientTest}.php   # incl. url/hostname/port resolution
      └─ Mailer/Transport/{JmapTransportTest,JmapTransportLiveTest}.php
```

## 9. Testing Strategy

### 9.1 Unit tests (always run, no network)

Use `Cake\Http\Client::addMockResponse()` (CakePHP's built-in mock adapter) with canned JMAP JSON – no client config key is needed for testing.

* Server location: `hostname` → `https://host/.well-known/jmap`; `hostname`+`port`; `url` and `hostname` both set → `url` wins; invalid hostname (scheme/path/port inside), port out of range, port alone, nothing set → `InvalidArgumentException`.
* `url` with explicit path (`https://host/jmap/session`) is used verbatim as session URL; `url` with empty path or `/` gets `/.well-known/jmap`; non-positive/non-integer `timeout` → `InvalidArgumentException`; IPv6 bracket `hostname` (`[2001:db8::1]`) accepted, with and without `port`.
* Defaults/detection: `timeout` defaults to 30; `accountId` detection via `primaryAccounts` (submission, then mail, then failure; `isPrimary` ignored); `identityId` detection; `draftsMailboxRole` unset → temporary import + `onSuccessDestroyEmail`, set → kept.
* Configuration errors are thrown by the constructor (credentials, location, `timeout`), before any HTTP request.
* Config: token only → Bearer; user+password only → Basic; both → Bearer (token preferred); neither / only one of username or password → `InvalidArgumentException`; non-HTTPS URL rejected; `url` normalisation (`/.well-known/jmap`).
* `TransportFactory::setConfig('jmap', ['className' => 'Thamey/Jmap.Jmap', …])` resolves to `JmapTransport` (verifies plugin loading/name resolution as in a real app) and `Mailer::setTransport('jmap')` delivers.
* Rendering: To/Cc/Bcc → `rcptTo` union; Bcc not present in uploaded headers; attachments and HTML+text bodies present in uploaded blob.
* Envelope sender precedence; identity selection (explicit, exact, wildcard, none); envelope sender not allowed for the identity → JMAP `forbiddenFrom` → `JmapException` with type.
* Keep mode: `$draft` set on import and cleared via `onSuccessUpdateEmail`; `notUpdated` there only logs a warning and `send()` returns normally.
* Error mapping: 401, JMAP `error`, `notCreated`, missing capability, timeout.
* Session memoisation; `401`/`404` with a memoised session → session refetched and upload/resolve retried once; `401` on the `Email/import`+`EmailSubmission/set` request is **not** retried (exactly one such request); `401` on a fresh session fetch → `AuthenticationException` without retry.
* Redirects: same-origin `307` (as Stalwart) is followed and re-sends `Authorization`; redirect to another host/port or to `http` is refused with `JmapException` and no request (hence no `Authorization`) is sent there; more than 3 redirects → `JmapException`.
* `var_export`/`print_r`/`var_dump` of the transport (`__debugInfo`) contain neither `password` nor `token`.

### 9.2 Live test (`@group live`, excluded by default)

* Target: Stalwart at `https://mail.thamey.de`.
* Credentials come **only** from environment variables (never committed): `JMAP_URL` or `JMAP_HOSTNAME`, `JMAP_TOKEN` **or** `JMAP_USERNAME` + `JMAP_PASSWORD`, `JMAP_FROM`, `JMAP_TO`. Test is skipped (`markTestSkipped`) if absent. Local `phpunit.xml` / `.env` are git-ignored.
* Cases (each run once for both credential types if both are provided):
  1. Send a plain text + HTML mail with one attachment through `Mailer` → transport `jmap`; assert returned `emailId` and `submissionId`.
  2. Query `EmailSubmission/get` for the id and assert `undoStatus` is `final` (or `pending` → poll briefly) – proving the server accepted it for delivery.
  3. Negative: wrong password / invalid token → `AuthenticationException`.
* Run: `composer test` (unit) and `vendor/bin/phpunit --group live` (live).

> Disposable Stalwart test credentials were provided by the owner. They live only in the git-ignored `.env.live` (variables `JMAP_HOSTNAME`, `JMAP_USERNAME`, `JMAP_PASSWORD`, `JMAP_FROM`, `JMAP_TO`) and MUST NOT be committed or copied into tests, docs or logs.

### 9.3 Quality gates

`composer cs-check`, `composer stan`, `composer test` MUST pass locally before each release (no CI workflow is shipped; run on PHP 8.3 and, if available, 8.4, `prefer-lowest` (CakePHP 5.1) and `prefer-stable`). PHP 8.3 is the development/test baseline; 8.4 and later must pass without deprecation notices.

## 10. Roadmap

| Step | Deliverable | Exit criterion |
|---|---|---|
| 0 | Skeleton clean-up per §3 (remove controller/plugin class/routes/schema, fix composer, add tooling files). | `composer install`, empty test suite and `cs-check` pass. |
| 1 | `Credentials` + config validation + `JmapTransport` shell (`checkRecipient`, config tests). | Unit tests for §4.4 green; `Thamey/Jmap.Jmap` resolves via `TransportFactory`. |
| 2 | `JmapClient`: session discovery, upload, API call, error mapping. | Mocked-HTTP tests green. |
| 3 | Rendering + submission flow (§6.2–6.3), return value. | Full unit suite green incl. Bcc/identity/attachment cases. |
| 4 | Run the live test (credentials in `.env.live`, §9.2) against `mail.thamey.de`; fix server-specific findings. | Live test green for token and user/password; mail received. |
| 5 | Hand-over to documenter (README with `app.php`/`app_local.php` examples), tag `v0.1.0`, Packagist submission. | `composer require thamey/cakephp-jmap` works in a fresh CakePHP 5 app. |

## 11. Decisions & Open Questions

**Closed**
* Class name `Thamey/Jmap.Jmap`; plugin `Thamey/Jmap`, namespace `Thamey\Jmap` (PascalCase per PSR-1/CakePHP; only the Composer package name is lowercase).
* PHP ≥ 8.3 (8.2 and older not supported; PHP 8.3 features allowed, nothing newer); CakePHP ≥ 5.1 (`^5.1`, unchanged).
* Credentials: token → Bearer; otherwise `username` **and** `password` both mandatory, else `InvalidArgumentException`.
* Three exception classes (`JmapException`, `AuthenticationException`, `CapabilityException`) with expressive messages (never containing secrets).
* Message size limits from the session (`maxSizeUpload`, `maxSizeRequest`) are enforced.
* Account detection strictly via RFC 8620 `primaryAccounts`; unset `draftsMailboxRole` → message not stored; `url` preferred over `hostname`/`port`; no `client` key; no plugin class/hooks/controllers/schema.
* No `LICENSE`, `CHANGELOG`, or CI workflow files.
* Redirects are handled manually (same-origin only); the retry-once rule covers upload and resolve requests but never `Email/import` + `EmailSubmission/set`.
* No sequential-calls fallback for import + submit (back-references are RFC-mandated and verified).
* `$draft` is always set on import; clearing it in keep mode is best-effort (warning only).
* Configuration is validated in the transport constructor.

**Verified manually against Stalwart (mail.thamey.de, 2026-12-20)**
* Session: `GET /.well-known/jmap` → `307` to relative `/jmap/session` (same host; the client MUST follow it, re-sending auth). Basic auth OK; wrong password → `401`.
* `primaryAccounts` contains both `urn:ietf:params:jmap:submission` and `…:mail` (account id `t`); `accounts.t` has `isPersonal: true`, `isReadOnly: false`. No `isPrimary` property is needed.
* Limits: `maxSizeUpload` 50 000 000, `maxSizeRequest` 10 000 000, `maxCallsInRequest` 16.
* `Mailbox/get` roles present: drafts, inbox, sent, trash, junk. `Identity/get` returns one identity (`dev-test@thamey.de`).
* Upload to `uploadUrl` returns `blobId`; **`Email/import` + `EmailSubmission/set` in one request with `"emailId": "#m1"` works** (including with Bcc only in the envelope and the `$draft` keyword).
* `onSuccessDestroyEmail` works (response contains an implicit `Email/set` with `destroyed`); `onSuccessUpdateEmail` with `keywords/$draft: null` works.
* `EmailSubmission/get` → `undoStatus: final`, `deliveryStatus.delivered: yes` for both modes (the destroyed Email's submission remains readable).

**Still open (live test, implementation phase)**
* Token (Bearer) auth against Stalwart – needs an API token (optional; Basic is verified).
* Wildcard identities and a sender that matches no identity (only one identity exists on the test account).
* Behaviour when `Email/import` succeeds and the submission fails (best-effort cleanup).
