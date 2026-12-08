# POTVMS operations: the background worker

Covers the account-existence rule for public forms (FR1 recovery, FR2 registration, [Blueprint decision] in `RegistrationService`) and POTVMS.md §8.5 (scheduled jobs).

| What | Where |
|---|---|
| Deferred actions (queue, handlers, retries) | `app/Services/DeferredActions.php`, `app/Repositories/DeferredActionRepository.php`, table `deferred_actions` (migration 012) |
| Queued mail (outbox, decoys, isolated delivery, retries, retention) | `app/Services/Mailer.php`, `app/Services/Mail/OutboxDispatcher.php`, `app/Services/Mail/ProcessDeliveryLauncher.php`, `app/Repositories/MailOutboxRepository.php`, table `mail_outbox` (migration 011) |
| Worker | `bin/worker.php` |
| Cron jobs doing the same work | `app/Jobs/ProcessDeferredActionsJob.php` (`php bin/cron.php process-deferred-actions`), `app/Jobs/SendQueuedMailJob.php` (`send-queued-mail`) |
| After-response processing on PHP-FPM | `public/index.php` |
| Automated tests | `tests/Feature/Accounts/DeferredActionsTest.php`, `tests/Feature/Accounts/RegistrationOracleTest.php`, `tests/Feature/Accounts/IsolatedDispatchPoolTest.php`, `tests/Feature/Accounts/SendQueuedMailJobTest.php`, `tests/Feature/Accounts/MailerOutboxTest.php`, `tests/Unit/MailPoolSizingTest.php`, `tests/Integration/DeferredMailHttpTest.php`, `tests/Integration/IsolatedMailDeliveryTest.php`, `tests/Integration/WorkerLoopConnectionsTest.php`, `tests/Integration/RecoveryLockOrderTest.php` |

## 1. Why a worker is needed

A public form must never reveal whether an account exists or an identity number is registered: not by its answer, not by how long the answer takes, not by how long the **next** request on the same connection takes, and not by **when the requester's own email arrives**. Three forms would otherwise leak it:

- `/recover`, which emails a password reset link only to an existing, active account;
- `/register/resend`, which emails a new verification link only to a registration that is still waiting for it;
- `/register`, which creates an account, a claim on a taken identity number, or nothing (the address is taken), and alerts an identity number's holder.

So these requests do exactly the same work for every submission. They check the form's format, count against the rate limits, write one `deferred_actions` row (what was typed, the requester's IP and the time, as encrypted JSON) and write one audit entry (`auth.recovery_request`, `tenant.verification_resend_request` or `tenant.register_request`, outcome `success`, context `{"deferred": true}` and digests only). A registration also hashes the password in the request, so the plaintext never leaves it: the payload carries the hash. They look nothing up, create no account or link and send or queue no mail.

A **handler** does the rest later, outside any HTTP request, and audits the real outcome:

- **Recovery and resend** (`RecoveryService::completeRequest`, `RegistrationService::completeResend`) lock the account row, check it, create the link (the expiry counts from this moment) and **queue** the email in `mail_outbox` (purpose `auth.recovery` or `registration.resend`) in the same transaction as the outcome audit: `auth.recovery_processed` or `tenant.verification_resend_processed` — `success` with `{"mail": "queued", "outbox_id": …}` (or `{"mail": "coalesced"}` when the account already got a link in the last 5 minutes), `no_match`, or `denied` with the reason. Locking the account row before the "already got a link?" check means two requests for the same account processed at once (PHP-FPM and the worker, say) produce one link and one email.
- **Registration** (`RegistrationService::completeRegistration`) runs the branch logic: (a) a new account and profile, (b) the same with the taken identity number kept as an open conflict claim, or (c) nothing, because the address is already registered. A concurrent registration that wins a unique key makes it look again. It audits `tenant.register` (`success` for (a) and (b), with `identity_conflict`, `holder_alert` and the outbox ids; `denied` with `duplicate_identifier` for (c)).

Every handler entry carries the requester's IP and the user agent `deferred:<kind>`. A handler never talks to the SMTP server itself, so it is quick database work whatever it found.

### 1.1 Symmetric outcomes: the same messages whatever exists

Every handler outcome queues **the same number of messages, due at the same times**:

| Form | Every outcome queues |
|---|---|
| `/recover`, `/register/resend` (queued, coalesced, `no_match`, `denied`) | **exactly one** message, due at once: the email, or a **decoy** |
| `/register` ((a) new, (b) claim, (c) address taken) | **exactly two**: the registrant's own message to the typed address, due at once (the verification link for (a) and (b), the "address already registered" notice for (c)); and a second one due a **random 5–30 minutes later**: the alert to the number's holder when (b)'s holder is identity-checked, otherwise a **decoy** |

A **decoy** (`Mailer::queueDecoy()`) is an ordinary outbox row: purpose `decoy`, recipient `decoy@potvms.invalid` (the reserved `.invalid` domain), a fixed message of about a real one's size, the recipient and both bodies encrypted exactly like real mail. It is delivered like any message — its own child process, claim, decrypt, `Mailer::send()` — and ends `suppressed` without any network. `Mailer::send()` refuses a decoy outright (by its purpose or its address), so it never reaches an SMTP transport even if `mail.suppress_domains` were misconfigured. Decoys are not mail to anyone: they are not written to the mail log, not listed as sent, and not counted in the worker's or the cron jobs' `sent`/`suppressed`/`retrying`/`failed` counts (only in `started`, as the delivery processes they are). The audit entry of the outcome names the decoy as `decoy_outbox_id` (a real message is `outbox_id`, a holder alert `holder_alert_outbox_id`).

Why: the worker delivers each message in a child process of its own (§1.2). If only existing accounts produced a message, a batch would start one more child when an earlier request named an existing account, and the attacker's own email, in the same batch, would arrive a few milliseconds later; likewise a registration whose number belongs to an identity-checked holder would put a second message (the alert) into the registrant's own batch. With a decoy in every empty place, and the registration's second message always 5–30 minutes later, the number of children and messages never depends on what exists. The holder alert therefore reaches the holder 5–30 minutes after the registration.

The queued email is then delivered **in a process of its own** (§1.2). A failed delivery is retried by the outbox with the same message, so the same link.

What runs the handlers and delivers the mail depends on how PHP is served:

| How PHP runs | After the response | What you must run |
|---|---|---|
| **PHP-FPM** (nginx, or Apache with `proxy_fcgi`) | `public/index.php` calls `fastcgi_finish_request()`, which releases the client. It then runs **this request's** actions and delivers the mail **this request's process** queued (`Mailer::queuedIds()`), in queue order, in the same process. A message queued with a delay (a registration's second message) is not due yet and is left to the worker or cron. | The worker or cron, for the delayed second messages, for retries and for a process that dies. |
| **Apache mod_php** (XAMPP), **`php -S`** | Nothing. On these SAPIs the process would keep the connection busy, and so the client's next request, while the handler ran. | **The worker** (§2), or cron (§3). Without one of them **no registration is ever completed** (no account is created) and no reset or verification email is ever sent. |

With the worker's default interval, a request is handled and its email leaves within about 5 seconds (plus the action's processing slot, §1.3). With cron alone it takes up to a minute.

### 1.2 Why every email gets its own process

A processor runs actions one after another. If a handler sent its email itself, an action for an **existing** account would take an SMTP session (1–3 seconds) and one for an unknown address would take none, and every later action in the same pass would wait. An attacker who owns an account could submit a target's identifier and then their own, and time their own reset email: it would arrive about two seconds later when the target exists.

So handlers only queue, and the worker (and the cron jobs) deliver queued mail with `OutboxDispatcher::dispatchIsolated()`: every due message goes to its own child process, `php bin/worker.php --deliver=<outbox id>`, started with `proc_open` and polled without blocking. Up to `mail.concurrency` children (**32**) run at once, and the next message starts as soon as one finishes. Children are started in a **random order** within each batch: a spawn costs the worker tens of milliseconds, so with a fixed order one message would push back the start of every message behind it. The worker itself never delivers. While children are still delivering, the worker keeps its rhythm: every `--interval` seconds it runs newly due actions and starts their mail as slots free up. **No request's email ever waits for another request's SMTP session**, and — with the symmetric outcomes of §1.1 — a batch starts the same number of children whatever the requests named. `tests/Integration/IsolatedMailDeliveryTest.php` measures this.

On PHP-FPM each request is its own process, so delivering in-process after the response has the same effect: there is no queue shared with other requests.

**Residual (by design, documented):** the pool is finite. When more than `mail.concurrency` deliveries are in flight at once, later messages wait for a free slot. Message **counts** no longer depend on what exists, but how long a message holds its slot still does (a real SMTP session against a decoy suppressed at once), so the pool must stay larger than what one client can queue for immediate delivery: each recovery request queues one immediate message and spends the `recovery_ip` budget (20 per IP per 15 minutes); each registration and each "send a new link" queues one immediate message and spends the shared `register_ip` budget (10 per IP per hour). A registration's second message is spread over the next 25 minutes. The invariant is **`mail.concurrency` > `recovery_ip` + `register_ip`** (32 > 20 + 10 with the shipped values), checked by `tests/Unit/MailPoolSizingTest.php` — raise the pool whenever you raise either limit. Keep the SMTP timeout (`mail.timeout`, 15 s) short too. Each child is a PHP process of about 25 MB (measured on Windows), so a full pool means **up to 32 PHP children at once, roughly 0.8–1 GB of memory at peak**; plan that headroom on the server.

### 1.3 Constant-time processing slots

Without SMTP, a handler that finds an account still does a little more database work than one that finds nothing — the lock, the link or the new account, the rendered and encrypted email: about 20–60 ms. A processor runs actions one after another, so every later action (an attacker's own request included) would start that much later. Two measures remove that residual signal:

- **A minimum slot per action.** After an action's outcome is recorded, the processor sleeps for the rest of `deferred_actions.slot_ms` (default **250 ms**; `DeferredActions::DEFAULT_SLOT_MS` when the key is missing), measured from before the action was claimed. Every claimed action therefore takes the same wall time, whatever it found. The worker, both cron jobs and the PHP-FPM branch of `public/index.php` use the configured slot; the automated tests use none. An action that takes longer than its slot is logged (`Deferred action took longer than its processing slot`, with the action id, kind and timings): if that happens routinely, raise `slot_ms`.
- **Random order.** A pass runs the due actions in a random order (a CSPRNG shuffle), so no requester's action is always processed behind another's.

The cost is throughput: one processor handles at most `1000 / slot_ms` actions per second (4 per second with 250 ms), so a pass of 100 due actions takes at least 25 seconds. Under a flood of requests from many addresses, emails leave later; the rate limits bound what each address can add.

A child's contract: it claims and delivers exactly its one row through `OutboxDispatcher::deliverOne()`, prints nothing, inherits no stdin, and reports the outcome in its exit code (`OutboxDispatcher::CHILD_EXIT`: 0 sent, 10 suppressed, 11 retrying, 12 failed, 13 nothing to do, 14 decoy delivered). Any other exit code means the child failed: the worker logs the outbox id and the exit code, and the message is picked up again when its claim expires (15 minutes).

## 2. Running the worker

```
php bin/worker.php                 # run until stopped, a pass every 5 seconds
php bin/worker.php --interval=2    # a pass every 2 seconds (1–3600)
php bin/worker.php --once          # one pass, then exit (cron, tests, troubleshooting)
php bin/worker.php --max-passes=N  # stop after N passes (tests, diagnostics); only then may --interval be 0
php bin/worker.php --deliver=<id>  # internal: the child that delivers one mail_outbox row
```

Each pass:

1. runs every deferred action that is due (up to 100) — registrations, recovery requests, link resends — in a random order, each in its processing slot (§1.3): database work only; then
2. delivers every queued message that is due (up to 100), each in its own child process, up to `mail.concurrency` at once, started in a random order: the links and registration messages the actions just queued, decoys, and the second messages of registrations whose 5–30 minutes are up.

Each pass builds a fresh container, so it reads `config/env.php` and the keys again. At the end of the pass its database connection is closed explicitly and any reference cycle among the pass's objects is collected, so a worker left running holds **at most one database connection between passes**, however long it runs (`tests/Integration/WorkerLoopConnectionsTest.php` checks this over 20 passes). The worker and its children use the same `config/env.php` as the web server, and so the same database, keys and mail settings; the children get the worker's environment, `APP_ENV` included. The worker prints **counts only**. In loop mode it prints a line only when a pass did something:

```
[2026-09-24 18:18:06] actions: done 1, retry 0, failed 0; outbox mail: sent 1, suppressed 0, retrying 0, failed 0, started 1
```

`started` counts delivery processes. One that found its message already taken by another sender, that delivered a decoy, or that failed appears in no other count (a failure is logged).

If a pass fails (for example because the database is down), the worker writes the exception class and location to `storage/logs/app-YYYY-MM-DD.log`, prints `pass failed` on stderr and carries on with the next pass. With `--once` the exit code is then `1`. On SIGTERM or SIGINT (with the `pcntl` extension), or on Ctrl+C in a Windows console, the worker takes no new actions, finishes the current pass (its delivery children included) and exits. A delivery child killed on the way (a console Ctrl+C reaches every process in the console) only delays its message until the claim expires.

### 2.1 Linux: systemd

`/etc/systemd/system/potvms-worker.service`:

```ini
[Unit]
Description=POTVMS background worker (deferred actions, queued mail)
After=network.target mariadb.service

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=/var/www/potvms
ExecStart=/usr/bin/php /var/www/potvms/bin/worker.php --interval=5
Restart=always
RestartSec=5
KillSignal=SIGTERM
# SIGTERM to the worker only: it lets its delivery children finish, then exits.
KillMode=mixed
TimeoutStopSec=60
NoNewPrivileges=true
PrivateTmp=true

[Install]
WantedBy=multi-user.target
```

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now potvms-worker
sudo systemctl status potvms-worker
journalctl -u potvms-worker -f          # the count lines
```

Run the worker as the same user as the web server, so that files it writes under `storage/logs` stay readable by both.

### 2.2 Windows / XAMPP (demos)

Apache in XAMPP runs PHP as mod_php, so **the worker must run during a demo**. Otherwise **registration never completes** (the request only queues it: no account exists until the worker has run the action), and password recovery and "send a new link" never send an email.

- Simplest: open a console and leave it open:

  ```
  cd D:\MSU\potvms-property-tenant-verification
  C:\xampp\php\php.exe bin\worker.php
  ```

  Ctrl+C stops it after the current pass. It works the same way with `php -S localhost:8000 -t public public/index.php`: run the worker in a second console.

- Unattended: Windows Task Scheduler. Either use a task started **at log on** that runs `C:\xampp\php\php.exe` with the arguments `D:\MSU\potvms-property-tenant-verification\bin\worker.php` (no "stop after" limit), or a task every minute:

  ```
  schtasks /Create /TN "POTVMS worker" /SC MINUTE /MO 1 /TR "C:\xampp\php\php.exe D:\MSU\potvms-property-tenant-verification\bin\worker.php --once"
  ```

  The worker finds the project from its own path, so the task's start folder does not matter. Its delivery children are started with the same `php.exe`.

The demo accounts use reserved domains (`.test`). Their mail is never delivered, only written to `storage/mail.log`, so you can still follow reset and verification links there once the worker has run. A registration's holder alert appears there 5–30 minutes after the registration (decoys never appear).

## 3. Cron only

If a long-running process is not possible, run one pass every minute:

```cron
*    *  *   *   *   cd /var/www/potvms && php bin/worker.php --once >> storage/logs/worker.log 2>&1
*/15 *  *   *   *   cd /var/www/potvms && php bin/cron.php all >> storage/logs/cron.log 2>&1
```

`php bin/cron.php all` also includes `process-deferred-actions` (actions, then their mail, each message in its own process) and `send-queued-mail` (the same isolated delivery for all queued mail), so the 15-minute line alone still handles every request, only more slowly. Prefer `bin/worker.php --once` for the every-minute line: every `bin/cron.php` run writes a `cron.run` audit entry, and the worker does not.

Keep the `bin/cron.php all` line even when the worker runs: the retention clean-ups (§5) and the other jobs (expiry, notices, backups, …) only run there.

## 4. Retries, failures and monitoring

- **Claiming.** Each action, and each queued message, is claimed before it is handled: the attempt is counted and the row is held (5 minutes for an action, 15 for a message). So PHP-FPM, the worker, its children and cron never handle the same row twice at the same time. If a process dies after claiming, the row becomes due again when the hold ends.
- **Actions.** A handler that throws is retried after 1, 5, 15 and 60 minutes; after 5 attempts the action is marked `failed`. An unknown kind or a payload that cannot be decrypted fails at once. `last_error` holds a fixed code: `handler_error`, `unknown_kind`, `undecryptable`, or a handler's own code (`DeferredActionFailed`, e.g. `invalid_payload`). A mail server that is down does **not** make an action fail: the action is done once its messages are queued.
- **Mail.** Delivery is retried by the outbox: after 5, 15, 60 and 240 minutes, then the message is marked `failed` and the outbox writes a `mail.delivery_failed` audit entry (subject `mail_outbox`, context: outbox id, purpose, reason, attempts — never the recipient). The `outbox_id` in the `*_processed` or `tenant.register` entry links it to the request. A retry resends the **same** message, so the same link: a user whose email arrives after the link has expired (60 minutes for a password reset, `registration_verify_hours` for a verification link) simply asks for a new one. This is also why a "send a new link" request within 5 minutes of registering is coalesced (no second link or email, a decoy instead): the registration email is in the outbox and is retried until delivered.
- **Slow actions.** `Deferred action took longer than its processing slot` in `storage/logs` means an action overran `deferred_actions.slot_ms` (§1.3); occasional entries (a slow database moment) are harmless, frequent ones mean the slot should be raised.
- **Is the worker running?** Queued actions or messages that have been **due** for more than a minute or two mean it is not. Registrations' second messages (holder alerts and decoys) sit in the outbox with a due time up to 30 minutes ahead; that is normal.

  ```sql
  SELECT kind, status, COUNT(*) AS n, MIN(available_at) AS oldest_due
    FROM deferred_actions GROUP BY kind, status;
  SELECT kind, last_error, COUNT(*) FROM deferred_actions WHERE status = 'failed' GROUP BY kind, last_error;
  SELECT purpose, status, COUNT(*) AS n, MIN(available_at) AS oldest_due
    FROM mail_outbox WHERE purpose <> 'decoy' GROUP BY purpose, status;
  SELECT COUNT(*) AS overdue FROM mail_outbox WHERE status = 'queued' AND available_at < NOW() - INTERVAL 2 MINUTE;
  ```

- **Audit trail.** Each `auth.recovery_request` is followed by one `auth.recovery_processed` entry, with the same `query_digest` and the request time in its context. The same holds for `tenant.verification_resend_request` and `tenant.verification_resend_processed`, and for `tenant.register_request` and `tenant.register` (the request's `query_digest` is the address's digest; its context holds the identity number's digest, which is the `query_digest` of a successful `tenant.register`). What happened to an email is on its `mail_outbox` row (`sent`, `suppressed`, `failed`) and, when the outbox gives up, in `mail.delivery_failed`.
- **Privacy.** The payload (an address and an IP; for a registration also the names, the identity number and the password **hash**) and every queued message (recipient and bodies) are stored only encrypted. They are never printed or logged: log lines name the action or outbox id, kind, error code, exit code and exception class. Key rotation re-encrypts them with every other `*_encrypted` column.

## 5. Maintenance

- **Retention.** The `process-deferred-actions` job deletes finished actions 30 days after they finished (`DeferredActions::RETENTION_DAYS`). The `send-queued-mail` job deletes finished messages — `sent`, `suppressed` (decoys included) and `failed` — 30 days after their outcome (`OutboxDispatcher::RETENTION_DAYS`); its summary ends with `pruned N`. A message the outbox gave up on stays in the audit trail as `mail.delivery_failed`.
- **Key rotation and restores** (`docs/backup-restore.md` §4.1 and §5.3): stop the worker together with the web server and cron, and start it again afterwards. Each pass reads the keys afresh, so a worker left running picks up new keys on its next pass. It could still write a link hashed with the old pepper while the rotation runs, so stop it.
- **Deploying new code:** restart the worker (`systemctl restart potvms-worker`) so that it loads the new classes. Delivery children start fresh for every message, so they always run the deployed code. Registrations submitted before the deployment are completed by the new code: their payload carries everything the handler needs.
- **Tuning:** `mail.concurrency` in `config/config.php` (32, also the built-in default) bounds the delivery children; it must stay above `recovery_ip` + `register_ip` (§1.2), so see the residual there before lowering it or raising a rate limit. `deferred_actions.slot_ms` (250) is the minimum time per deferred action (§1.3); lowering it reintroduces the timing difference it hides.
