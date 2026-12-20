# SPEC-REVIEW-M — Review of SPEC.md (Draft v1)

**Reviewer verdict: NEEDS REVISION**

The spec is well-structured and the "verified against Stalwart" section (§11) is valuable. However, there are contradictions between sections, a security-relevant implementation gap around redirects, and a possible duplicate-send risk in the retry rule. No tests written yet, per instructions.

## Prioritized Findings

### CRITICAL

- **C1 — Retry-once rule can duplicate submissions (§6.1 step 5 vs §7 Idempotency).**
  §6.1 says: on `401`/`404` for *any* API call, drop the memoised session and retry once. If the failing call is `EmailSubmission/set` (or the blob upload), a retry can create a **duplicate submission / duplicate sent mail**, directly contradicting §7 ("a failed `EmailSubmission` … MUST NOT leave retries creating duplicates; no automatic retry except the single session-refresh retry"). The two clauses conflict: the session-refresh retry *is* a retry of an API call.
  **Required fix:** restrict the single retry to the session fetch and to read-only/idempotent calls (`Mailbox/get`, `Identity/get`); never retry the upload or `EmailSubmission/set`. State this explicitly.

- **C2 — Redirect handling must not rely on `Cake\Http\Client` auto-redirect (§6.1 step 1, §7 Security).**
  The requirement "follow redirects only within the same host; never forward `Authorization` to another host" is stated, but the spec does not say *how*. CakePHP's `Client` redirect handling can forward request headers (including `Authorization`) to the redirect target. The spec must explicitly **forbid** relying on client auto-redirect and mandate manual redirect handling: disable auto-redirect, inspect `Location`, re-issue the request with auth only if the target host matches the original host (307/308 preserve method+body). §9.1 already has the cross-host test; add the positive case (same-host 307 re-sends auth — §11 confirms Stalwart needs this).

### MAJOR

- **M1 — Plugin-name inconsistency in §3 #7 vs §4.2.**
  §3 #7 says to verify `addPlugin('Jmap')` loads and `Jmap.Jmap` resolves; §4.2 (closed decision) says the official name is `Thamey/Jmap` / `Thamey/Jmap.Jmap`. Fix §3 #7 to test `addPlugin('Thamey/Jmap')` and resolution of `Thamey/Jmap.Jmap`, and verify the `BasePlugin` fallback derives the correct name for a vendor-prefixed plugin name.

- **M2 — Round-trip count contradiction (§7 Performance vs §6.3 step 2).**
  §7 claims "3 with `identityId` configured", but §6.3 step 2 still requires a `Mailbox/get` (transient mailbox for the import) even when `identityId` is set — that is still 4 round trips (session, upload, resolve, import+submit). Either define the exact conditions under which the resolve call is skippable (e.g. both `identityId` and `draftsMailboxRole` configured) or correct the number to 4.

- **M3 — Config example may use a removed CakePHP 5 key (§4.2).**
  The example uses `'Email' => ['default' => ['transport' => 'jmap', …]]`. CakePHP 5 removed `Cake\Mailer\Email`; verify the correct profile configuration mechanism for CakePHP 5.1 (`Mailer::setConfig('default', …)` / `Configure` key) and fix the example so users don't copy a non-working snippet.

- **M4 — Credential validation timing is ambiguous (§4.4).**
  "throw `InvalidArgumentException` at construction/first send" — pick one. Recommendation: validate in the constructor (fail fast at `TransportFactory` build time), and say so.

- **M5 — Stale "to be verified" text and untested fallback (§6.3 step 3 vs §11).**
  §6.3 still says the back-reference approach is "to be verified against Stalwart", but §11 records it as verified working (including `onSuccessDestroyEmail`). Decide: either drop the sequential-calls fallback (it doubles the state machine and has no tests) or keep it and add explicit unit tests for the fallback path. Also remove the stale OQ reference.

- **M6 — `url` semantics need a precise rule (§4.3 / §4.3.1).**
  "Full server base URL … or session URL. If no path is given, `/.well-known/jmap` is appended." Define exactly: URL with a non-empty path (including a bare trailing `/`?) is used verbatim as the session URL; only an empty path triggers the well-known append. Add a unit test for `url` with an explicit path (missing in §9.1).

- **M7 — Keep-mode `$draft` keyword (§6.3 steps 2–3).**
  The import always uses `keywords: {"$draft": true}`, even when `draftsMailboxRole` is set to e.g. `sent` (keep mode). Clarify whether `$draft` is set in keep mode and whether `onSuccessUpdateEmail` clearing `$draft` is mandatory or best-effort.

- **M8 — Repo state confirms §3 findings (informational).**
  Current `composer.json` still has `php: >=8.2`, `cakephp/cakephp: 5.1.*`, `phpunit ^10.1`, namespace `Jmap\`, and is missing `ext-json`, dev tooling, scripts and metadata; `src/JmapPlugin.php`, `src/Controller/AppController.php`, `tests/schema.sql` and the `SchemaLoader` in `tests/bootstrap.php` are still present. §3's actions are accurate and complete — no changes needed to §3 itself beyond M1.

### MINOR

- **m1 — HTTP 403 → `AuthenticationException` (§6.4).** 403 can also mean authorization failure, not authentication. Clarify the exception message wording ("authentication/authorization failed").
- **m2 — `timeout` validation.** Table says "positive integer" but §4.3.1's `InvalidArgumentException` list doesn't include non-positive/non-int `timeout`. Add it.
- **m3 — Missing `__debugInfo` test.** §7 requires `password`/`token` excluded from dumps; §9.1 has no test for it. Add one.
- **m4 — Stale roadmap step (§10 step 4).** "Request live credentials from owner" — credentials are already provided (§9.2 note). Reword.
- **m5 — §9.1 test gaps.** Missing: `url`-with-path used as session URL; positive same-host redirect re-sends `Authorization`; envelope-sender/identity mismatch → `forbiddenFrom` → `JmapException`; IPv6 bracket hostname.
- **m6 — Name the exact `Message` API in §6.2** (e.g. `getHeadersString()`/`getBody()`) so the rendering contract doesn't drift across CakePHP 5.x point releases.
- **m7 — §9.1 relies on `Client::addMockResponse()` with "no client config key".** Confirm this static mock API exists in CakePHP 5.1 (the minimum pinned version); if it landed later, raise the floor or document the injection point.

## Clarification Questions for the Planner

1. **Q1 (C1):** Is the single retry allowed only for session fetch + read-only calls, never for upload/`EmailSubmission/set`? Please confirm and reword §6.1 step 5.
2. **Q2 (M2):** Under which exact config combination are only 3 round trips needed? Or should §7 say 4?
3. **Q3 (M3):** What is the correct CakePHP 5.1 way to define the `default` mailer profile in `app.php`/`app_local.php` — fix the §4.2 example accordingly.
4. **Q4 (M6):** Does `url` with any path (incl. `/`) get used verbatim as the session URL, or only specific paths?
5. **Q5 (M5):** Keep or drop the sequential-calls fallback for import+submit? If kept, it needs tests.
6. **Q6 (M7):** In keep mode (`draftsMailboxRole` set), is the `$draft` keyword still set on import, and is clearing it via `onSuccessUpdateEmail` mandatory?

## What is good (no action needed)

- Error-mapping table (§6.4) and "failures surface as exceptions" are clear and testable.
- Security requirements (§7: TLS always on, no secrets in logs/exceptions, cross-host auth) are the right set — C2 just needs the implementation strategy made explicit.
- §11's manual verification against Stalwart (session 307, `primaryAccounts`, limits, back-reference import, `onSuccessDestroyEmail`, `undoStatus: final`) de-risks §6.1/§6.3 considerably.
- §3's skeleton clean-up list matches the actual repository state (verified: `composer.json`, `src/JmapPlugin.php`, `src/Controller/AppController.php`, `tests/bootstrap.php` + `tests/schema.sql`).
