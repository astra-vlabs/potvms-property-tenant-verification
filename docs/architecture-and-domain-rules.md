# POTVMS Architecture and Domain Rules

Reference for developers. Code comments that cite "domain rules" point to the section of that name below.

## Architecture


Every request goes through `public/index.php` → `Bootstrap::createContainer()` → `Kernel::handle()`. The kernel starts the session, matches the route and runs middleware in a **fixed order no matter how a route lists it: Throttle → Csrf → Guest → Auth → ActiveAccount → Role**, then calls the controller. CSRF runs on every non-GET request automatically, and ActiveAccount runs after every `auth`. The kernel turns `ValidationException` into a redirect back with flashed errors and old input. It turns `HttpException` into an error page, and 403, 419 and 429 responses are audited there as `security.access_denied`, `security.csrf_rejected` and `security.throttled`.

**Layering rule (examiners check it):** controllers never write SQL, repositories never echo HTML, and views never query the database or call services.
- **Controllers** (`app/Controllers`): thin. They validate with `Validator::validate($request->all(), rules, labels, redirectTo)`, call one service method, then `return $this->view->render('area/page', $data, 'Title')` or `Response::redirect('/path')` plus `$session->flash('success', ...)`. The current user is `$request->user()` (an `AuthUser`).
- **Services** (`app/Services`): business rules. Each public method follows the same shape: `$guard->authorize($user, 'ability', $row)`, then `$db->transaction(fn () => /* writes */ + $audit->record(...))`. Audit writes must share the action's transaction.
- **Guards** (`app/Services/Guards`): one per entity, extending `Guard`, with `can(AuthUser, ability, row)`. Call them before every record read or write. A guard failure is an `HttpException` 403.
- **Repositories** (`app/Repositories`): all SQL, through `Database::run/fetchOne/fetchAll/fetchValue/insert/updateById` with bound parameters only. Never interpolate values into SQL; `bin/lint.php` flags it. Use `Database::placeholders()` for `IN` lists.
- **Container:** constructor autowiring by type, one shared instance per request. Only classes that take scalars need a factory in `Bootstrap`.

**Authorisation layers:** `role:` middleware per route, then guards per record, then output shaped by the institution's `access_level` (`validity` / `confirmation` / `investigative` / `oversight`). Role keys: `tenant`, `landlord`, `platform_admin`, `institution` (any), and `institution.verifier|officer|supervisor|auditor`. A landlord is a user whose `institution_id` is their managing institution. Properties belong to institutions via `managed_by_institution_id`; there are no owners tables.

**Schema:** `database/migrations/001–008` hold the whole data model (§9). Every PK is a `CHAR(36)` UUID (`Uuid::v4()`) and is never shown in the UI. Humans see references like `TN-XXXX-XXXX`, built with `Hasher::randomCode()`. Status columns are `VARCHAR` with named `CHECK` constraints, and separation of duties is also enforced by CHECKs, e.g. `decided_by <> officer_user_id`. SQL must run on **MariaDB 10.4 and MySQL 8**: use `utf8mb4_unicode_ci`, avoid `utf8mb4_0900_*`, JSON functions and functional indexes. Never edit an applied migration; the runner detects it by checksum. Add `NNN_*.sql` instead. Core migrations use `0NN`. Module migrations use their module's range: accounts `101+`, properties `111+`, tenancies `121+`, certificates `131+`, ZRP `141+`, ratings/documents `151+`, reports `161+`.

**Security primitives (`app/Core`):**
- `Crypto::encrypt/decrypt`: AES-256-GCM for every PII column (`*_encrypted`). `Crypto` is a keyring:
  - it encrypts with `APP_KEY` as `v2:<key-id>:…`;
  - it decrypts with `APP_KEY` or any `APP_PREVIOUS_KEYS` entry, and legacy `v1:` values stay readable;
  - build it with `Crypto::fromConfig()`.

  `bin/rotate-keys.php` re-encrypts every `*_encrypted` column (it finds them through `information_schema`) and recomputes every lookup hash from its encrypted source. So any new `*_hash` column needs an encrypted copy of its plaintext, and it must be added to the `KeyRotationService` map.
- `Hasher::lookup($value, Hasher::KIND_*)`: HMAC with normalisation for `*_hash` columns. Always hash the same kind you search with.
- `Hasher::digest([...])` for the audit `query_digest`.
- `Hasher::randomToken()` for secrets.
- `Password::hash/verify/policyErrors`.
- `RateLimiter` with the buckets in `config/config.php` under `throttle`.
- `Storage` for private files under `storage/`.
- `Settings::int('certificate_validity_days')` etc. for admin-editable settings.

**Audit:** call `Audit::record(action, subjectType, subjectId, outcome, purpose, queryDigest, context, actorUserId, anonymous)`. Pass `anonymous: true` only for public certificate verification (§5.8), which stores no IP or user agent. Actions are dotted lowercase codes like `tenancy.create` or `zrp.request.submit`. Outcomes are `success|denied|failed|no_match`. **Never put plaintext PII in `context`**; use IDs, statuses and digests. `audit_logs` has DB triggers that reject UPDATE and DELETE.

**Auth and MFA:** only `AuthService` and `AccountService` call `Session::login`.
- **MFA:** for roles in `config('mfa.required_roles')` (platform_admin, institution.supervisor), a correct password only leaves a `_mfa_pending` session marker. Login completes in `MfaService` after a TOTP code (`App\Core\Totp`, RFC 6238, no reuse of a code) or a one-time recovery code. First sign-in forces enrolment at `/login/mfa/setup`.
- **Tests:** `FeatureTestCase::actingAs()` skips both the password and MFA by design. `tests/Support/MfaFactory` enrols accounts for the MFA tests.

**Mail:** `Mailer::send`/`sendTemplate` delivers through the transport chosen by `mail.driver`:
- `smtp` uses PHPMailer (mail.spacemail.com, secrets only in `config/env.php`);
- `log` delivers nothing;
- `array` is forced whenever `APP_ENV=testing`.

`Mailer::queue()` stores a message encrypted in `mail_outbox` for the `send-queued-mail` job. Use it for mail that must not be sent inside the request.

**Public forms never reveal whether an account or identity number exists.** Registration, password recovery and registration link resend all work the same way.

**In the request:**
- The request checks the format only and applies the rate limits. Rate limits are keyed only on typed values and the IP; `register_identity` is counted but never refused.
- Registration hashes the password.
- It calls `DeferredActions::enqueue(kind, payload)`, which writes an encrypted `deferred_actions` row, and writes one audit entry: `tenant.register_request`, `auth.recovery_request` or `tenant.verification_resend_request`.
- There are no account lookups or writes, and no mail.

**Handlers:** the `DeferredActions::handlers()` map lists them:
- `RegistrationService::completeRegistration` handles `registration.submit`;
- `RecoveryService::completeRequest` handles `auth.recovery`;
- `RegistrationService::completeResend` handles `registration.resend`.

Handlers run the real logic and audit the real outcome. Each claimed action takes at least `deferred_actions.slot_ms` (250 ms) in the worker, cron and PHP-FPM paths, and due actions and deliveries start in random order. A finished action's payload is scrubbed to an encrypted `{}` (§9.3).

**Symmetric outcomes.** Every recovery or resend outcome queues exactly one message due at once: queued, coalesced, no_match or denied. Every registration outcome queues exactly two:
- the registrant's own message, at once;
- 5–30 minutes later, either the real holder alert (when the typed number's holder is identity-checked) or a decoy.

Missing real messages are replaced by decoys (`Mailer::queueDecoy()`: purpose `decoy`, sent to `decoy@potvms.invalid`). `Mailer::send` hard-suppresses decoys, and they never appear in counts, audits or the mail log.

Recovery and resend emails are coalesced to one per account per 5 minutes. Each queued message is delivered in its own child process (`OutboxDispatcher::dispatchIsolated`, up to `mail.concurrency` = 32), so no email waits on another's SMTP session.

**Who runs the actions and mail:** `bin/worker.php` and the `process-deferred-actions` and `send-queued-mail` cron jobs are always needed, because delayed messages and retries depend on them. Additionally, on PHP-FPM, `public/index.php` runs the request's own actions after `fastcgi_finish_request()` and delivers `Mailer::queuedIds()`. On Apache mod_php and `php -S`, nothing runs after the response, because the busy connection would leak timing. On XAMPP, a registration only completes, and its account only exists, once the worker has run.

`Response::send()` always sets `Content-Length`. Finished `mail_outbox` rows are pruned after 30 days.

**Tests:**
- `FeatureTestCase` runs the request's actions (slot 0), then delivers queued mail, like the worker.
- `$processDeferredActions`, `$lastDeferredActions`, `$lastDeferredMail`, `$lastQueuedMail` and `$lastRequestSends` expose what happened. `deliverDelayedMail()` makes the 5–30-minute messages due and delivers them.
- `lastRequestSeconds` covers the kernel only, and `$mailTransport` injects a slow or failing transport.
- A `DeferredActions` processor holds its container weakly, so keep the container in a variable while using it.
- Integration tests must delete what they commit (`tests/Support/IntegrationCleanup`). The Integration suite must not run in parallel with other users of `potvms_test`: two tests read the server-wide `PROCESSLIST`.
- Reserved domains (`.test`, `.local`, `.invalid`, `example.com`, …) are never delivered to, which covers all demo accounts. Use `@probe.home.arpa` for addresses that must reach the (in-memory) transport. Tests must never send real mail.

## Blockchain integrity layer (Phase 5)

The binding design is `docs/CHAIN-ARCHITECTURE.md`; start with its §0 reading guide.

**Switching the layer on.** It is off by default (`CHAIN_ENABLED`). Never edit `config/env.php` to switch it on.
Point `POTVMS_ENV_FILE` at an overlay instead, and give every process of that instance the same one (the app, the
worker, the tools):
- the overlay is `<?php return array_merge(require '…/config/env.php', ['CHAIN_ENABLED' => true, 'CHAIN_DEMO_MODE' => true, 'MAIL_DRIVER' => 'log']);`;
- in PowerShell, set `$env:POTVMS_ENV_FILE`;
- a second instance's overlay also sets `DB_NAME`, the `CHAIN_RPC_URL` and `CHAIN_BRIDGE_URL` ports and
  `CHAIN_DEPLOYMENT_PATH` (e.g. `storage/chain-iso/deployment.json`). `chain-demo` keeps every file of an instance
  next to that deployment file (§19.2).

**In tests the layer is always off.** With `APP_ENV=testing`, `config/env.php`'s `CHAIN_ENABLED` is ignored.
- A test process opts in only with the `CHAIN_ENABLED` environment variable.
- Feature tests use `ChainFake::install($this, $this->db)` (§16.8) instead of a real chain.
- Every existing test must stay green with the layer off.

```
php bin/demo-reset.php [--db --yes] [--resume] [--check]   # one command: new dev chain (1337), contracts, demo register on chain, bridge + indexer, worker passes, integrity check
php bin/chain-demo.php fresh --persist | up [--persist] | chain-down | deploy | env | seed | index | status | down   # the dev chain lifecycle (§14, §17.3)
php bin/chain-demo.php bridge-up indexer-up | bridge-down indexer-down | bridge-check   # the Path B bridge and the following indexer
php bin/chain-e2e.php [--steps=binding,property,…] [--reset]   # TC29–TC35 end to end against the running instance (docs/CHAIN-E2E.md)
node contracts/scripts/wallet-sim.js sign --app=http://localhost:8000 --as=<email> --page=<path> [--signer=0-9 --force --no-post]   # MetaMask stand-in
php bin/chain-session.php --as=<email>                     # dev-only signed-in session (local/testing + chain 1337 only; audited)
php bin/cron.php anchor-chain | chain-sync | integrity-check   # INTEGRITY_FORCE=1 re-runs today's heartbeat
cd contracts && npx hardhat test | npx hardhat coverage     # contracts (evidence in docs/evidence/)
cd bridge && npm test ;  cd indexer && npm test ;  node --test tests/js/   # Node suites (bridge, indexer, shared browser JS)
docker compose --profile chain up --build                  # the chain layer in Docker (opt-in profile; docs/setup-docker.md)
```

Chain migrations use the `171+` range, and test IDs continue at TC29–TC35. Browser JS lives in
`public/assets/js/chain/` as plain files: no CDN, no bundler. Chain styles live in `public/assets/css/chain.css`,
one section per module. **No personal data goes on chain**, nor into public pages, logs or audit context: only
keys, commitments, codes, timestamps and addresses.

## Domain rules

Rules that span modules:
- "Current" residence always means `status IN ('active','disputed') AND start_date <= CURDATE()`. A confirmed tenancy with a future start is *upcoming*, and certificates, Level 2 checks, ZRP `current_residence`, reports and dashboards all respect this.
- A certificate freezes what it certifies at issue time (`certificates.certified_*`, `holder_name_encrypted`). Changing an endorsed property's address or city revokes its valid certificates (`CertificateService::revokeForProperty`). Ending a tenancy revokes them too (`revokeForTenancy`), but naturally expired ones are marked `expired`, not `revoked`.
- A tenant with trust tier `pending` cannot confirm a tenancy (§12.3).
- **Registration never reveals whether an identity number is registered.** A taken number becomes an identity-conflict *claim* (`claimed_identity_hash`) that only admin review resolves. Wherever another party resolves a person by identity number (landlord invitations and lookups, ZRP subjects), only identity-checked profiles on active accounts count: `findCheckedByNationalIdHash`, `InvestigativeSubjectDataRepository`. Invitations are linked at the admin identity check.
- Admin free text (reasons, notes) lives in its own column. The audit context gets only `reason_length` and `reason_digest`.
- `Kernel::NEVER_FLASH` keeps passwords, identity numbers, consent codes, ZRP purposes and subjects, and lookup queries out of flashed old input. Don't re-populate those fields in views.
- Accounts with `must_change_password` can reach only `/account/password` and `/logout`.
- **Lock order for accounts:** the `users` row first, then `password_resets` or `email_verifications`. `resetPassword` finds the link without a lock, locks the user, then re-reads the link `FOR UPDATE`.
- **ZRP subjects** are re-resolved through `InvestigativeSubjectDataRepository` on every case view. The stored `investigative_access_subjects.tenant_profile_id` is never trusted for display, audit or notices.
- **ZRP tenant notices (§5.9):** when a grant ends, each approved subject whose data was actually viewed gets a notice, sent after `zrp_tenant_notice_days`. Only a supervisor of the same institution can defer it, with a written reason, capped per deferral by `zrp_notice_max_deferral_days`. Nobody can cancel it. Tenants see only notices that have been sent.

**Views:** `app/Views/<area>/<page>.php`, rendered in `layouts/app.php` (workspaces) or `layouts/public.php` (full-width marketing and public pages: `$view->render('home/index', $data, 'Title', 200, 'layouts/public')`). Escape every value with `e()`. Forms need `<?= csrf_field() ?>` and use `method_field('PUT')` for PUT/DELETE. Use `old('field')`, `error('field')` and `partials/form_errors`, plus `format_date()`, `label()` and `url()`. The CSP forbids inline `style=` attributes and inline `<script>`, so data-driven geometry is drawn as SVG attributes and behaviour lives in `public/assets/js/app.js` / `charts.js` (e.g. `data-confirm`). Workspace menus (with an `icon` per item) live in `config/navigation.php`.

**Design system (`docs/design-system.md` is binding; `/_design` is its live gallery, registered only outside production):**
- Tokens only (`public/assets/css/tokens.css`): Manrope, black/white first with the Zimbabwe flag colours as restrained accents, pills, no gradients, no emoji, no literal colours outside `tokens.css` (the PDF template and HTML email are the documented exceptions). Stylesheets cascade tokens → app → illustrations → charts → public (`home-*`/`pub-*`) → workspace (one section per area, prefixed `ws-*`).
- `icon('name')` renders the sprite `public/assets/icons.svg`; `illustration('name', ['title' => …])` renders `app/Views/illustrations/<name>.php`; `status_badge($domain, $status)` / `status_tone()` is the one status → badge colour map (never a local `$statusBadge` array).
- Charts come from `App\Core\Chart` (server-rendered SVG with a legend, a table view and keyboard/hover readouts; see docs §3 for the dataviz rules and report-period rules, §7 for the API). Dashboards compose the §8 workspace patterns (`.dash`, one `.focus-panel`, `.kpi-row` of `Chart::statTile`, `.queue-list`, `.activity-feed`, `.record-hero`, `.timeline-rail`, `.empty-state-compact`).
- Chart and dashboard data come from aggregate queries in `app/Repositories/Analytics/*`, composed by `app/Services/Dashboards/*`. They must show only what the role can already see and keep every existing guard and audit write.
- Check visual work with `bin/snapshot.php` at 1440 and a true 390 (and `--qa` for sideways scroll and chart readouts).

**Routes:** each module owns one file, `config/routes/NN_module.php`, returning `function (Router $router)`. Use `$router->group(['prefix' => '/tenant', 'middleware' => ['auth', 'role:tenant']], ...)`.

**Jobs:** `app/Jobs/<Name>Job.php` implements `Job` (`name`, `description`, `run`). Jobs are auto-discovered by `bin/cron.php`, and every run is audited as `cron.run`.

**Seeds:** `database/seeds/NN_*.php` return `function (Container $c)`. They must be idempotent and use the `DemoSeed` helpers. `00_base.php` creates one account per role.


## Testing

- **Unit tests** (`tests/Unit`) cover pure classes.
- **Feature tests** (`tests/Feature`) extend `Tests\Support\FeatureTestCase`. They drive the real kernel in-process inside one DB transaction that is rolled back after each test, with nested app transactions running as SAVEPOINTs.
  - Requests: `$this->actingAs($userId)->get('/path')`, and `->post('/path', $data)`, which adds the CSRF token automatically.
  - Assertions: `->assertOk()`, `->assertForbidden()`, `->assertRedirect('/x')`, `->follow()->assertSee('text')`.
  - Test data comes from `$this->factory`: `user('institution.officer')`, `tenant()`, `property()`, `tenancy()`, `activeTenancyScenario()`. Put module-specific builders in `tests/Support/<Module>Factory.php`.
  - For audit checks, use `assertAudited()`, `auditCount()` and `auditEntries()`. Never run a raw `COUNT(*)` on `audit_logs`: the table is append-only, so rows committed by earlier runs are never cleaned up.
- **Integration tests** (`tests/Integration`) boot the real app under `php -S` (`Tests\Support\HttpServer`) and commit data.
- Some tests sweep the whole route table or menu, so new routes are covered automatically:
  - `CsrfProtectionTest` checks that every non-GET route requires a CSRF token (TC23).
  - `Reports/AuditorReadOnlyTest` checks that an auditor can reach no write route. Self-service exceptions are listed in the test.
  - `NavigationTest` checks that every menu entry renders for its role and returns 403 for an unrelated role.
- Every route should also get allowed and denied role tests (TC15).
