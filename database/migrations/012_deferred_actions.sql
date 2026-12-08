-- Work a public form must not do inside its request (App\Services\DeferredActions). A password
-- recovery or registration-link request does the SAME synchronous work whether or not an
-- account exists: it only records this row (and its audit entry). The lookup, the eligibility
-- checks, the new link and the email happen off-request — right after the response on PHP-FPM
-- (fastcgi_finish_request), otherwise in bin/worker.php or the 'process-deferred-actions' job —
-- so neither the response nor its timing (nor that of the next request on the same connection)
-- can reveal whether an account exists.
--
-- The payload (the typed identifier, the requester's IP, the request time) is JSON encrypted
-- with Crypto (AES-256-GCM); key rotation re-encrypts it with every other *_encrypted column.
-- A row is claimed with a lease (available_at moves forward, attempts counts) before its
-- handler runs, so two processors never run the same action at the same time.
CREATE TABLE deferred_actions (
    id                 CHAR(36)     NOT NULL,
    kind               VARCHAR(40)  NOT NULL COMMENT 'handler key, e.g. auth.recovery, registration.resend',
    payload_encrypted  TEXT         NOT NULL COMMENT 'JSON payload, Crypto-encrypted',
    status             VARCHAR(16)  NOT NULL DEFAULT 'queued',
    attempts           SMALLINT     NOT NULL DEFAULT 0,
    available_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'due time; moved forward while claimed or backing off',
    finished_at        DATETIME     NULL,
    last_error         VARCHAR(64)  NULL COMMENT 'fixed code only, never payload data',
    created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_deferred_actions_due (status, available_at),
    CONSTRAINT chk_deferred_actions_status CHECK (status IN ('queued', 'done', 'failed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
