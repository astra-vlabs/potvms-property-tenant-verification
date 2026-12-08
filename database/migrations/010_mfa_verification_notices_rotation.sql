-- Closes the remaining open items:
--   * MFA for platform administrators and ZRP supervisors (§5.1 "[Blueprint decision — phase 2]")
--   * email verification for tenant self-registration (neutral registration answers)
--   * tenant notices after ZRP investigative access (§5.9 "[Open question]")
--   * encrypted copies of identity numbers that were stored only as hashes, so that key
--     rotation (bin/rotate-keys.php) can recompute every lookup hash under a new pepper.

-- ── MFA (TOTP, RFC 6238) ─────────────────────────────────────────────────────────────
ALTER TABLE users
    ADD mfa_secret_encrypted TEXT NULL COMMENT 'Crypto-encrypted base32 TOTP secret; NULL = not enrolled',
    ADD mfa_enabled_at DATETIME NULL,
    ADD mfa_last_step BIGINT NULL COMMENT 'last accepted TOTP time step (a code is never accepted twice)',
    ADD email_verified_at DATETIME NULL COMMENT 'set when a self-registered tenant follows the verification link';

-- One-time recovery codes, hashed with password_hash() (independent of HASH_PEPPER).
CREATE TABLE mfa_recovery_codes (
    id          CHAR(36)     NOT NULL,
    user_id     CHAR(36)     NOT NULL,
    code_hash   VARCHAR(255) NOT NULL,
    used_at     DATETIME     NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_mfa_recovery_user (user_id, used_at),
    CONSTRAINT fk_mfa_recovery_user FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Registration email verification ──────────────────────────────────────────────────
CREATE TABLE email_verifications (
    id          CHAR(36) NOT NULL,
    user_id     CHAR(36) NOT NULL,
    token_hash  CHAR(64) NOT NULL COMMENT 'HMAC of the verification token; the token itself is never stored',
    expires_at  DATETIME NOT NULL,
    used_at     DATETIME NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_email_verifications_token (token_hash),
    KEY idx_email_verifications_user (user_id),
    CONSTRAINT fk_email_verifications_user FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Encrypted copies for key rotation ────────────────────────────────────────────────
ALTER TABLE tenancies
    ADD invited_national_id_encrypted TEXT NULL COMMENT 'invited national ID, encrypted, so the hash can be recomputed on key rotation';

ALTER TABLE investigative_access_subjects
    ADD subject_identifier_encrypted TEXT NULL COMMENT 'subject national ID or passport number, encrypted, so the hash can be recomputed on key rotation';

-- ── Tenant notices after ZRP investigative access ────────────────────────────────────
-- One notice per accessed subject with a POTVMS profile. Scheduled when the grant ends
-- (closed, expired or revoked); sent after `zrp_tenant_notice_days` unless a supervisor of
-- the same institution defers it with a recorded legal reason (each deferral is capped by
-- `zrp_notice_max_deferral_days` and audited). A supervisor cannot cancel a notice.
CREATE TABLE investigative_access_notices (
    id                         CHAR(36)    NOT NULL,
    request_id                 CHAR(36)    NOT NULL,
    subject_id                 CHAR(36)    NOT NULL,
    tenant_profile_id          CHAR(36)    NOT NULL,
    status                     VARCHAR(16) NOT NULL DEFAULT 'scheduled',
    due_at                     DATETIME    NOT NULL,
    deferred_until             DATETIME    NULL,
    deferral_reason_encrypted  TEXT        NULL,
    deferred_by                CHAR(36)    NULL,
    deferred_at                DATETIME    NULL,
    deferral_count             SMALLINT    NOT NULL DEFAULT 0,
    sent_at                    DATETIME    NULL,
    email_status               VARCHAR(16) NULL COMMENT 'Mailer status when sent: sent | suppressed | failed',
    read_at                    DATETIME    NULL COMMENT 'tenant opened it in the workspace',
    created_at                 DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at                 DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ian_subject (subject_id),
    KEY idx_ian_due (status, due_at),
    KEY idx_ian_tenant (tenant_profile_id, status),
    KEY idx_ian_request (request_id),
    CONSTRAINT fk_ian_request FOREIGN KEY (request_id) REFERENCES investigative_access_requests (id),
    CONSTRAINT fk_ian_subject FOREIGN KEY (subject_id) REFERENCES investigative_access_subjects (id),
    CONSTRAINT fk_ian_tenant FOREIGN KEY (tenant_profile_id) REFERENCES tenant_profiles (id),
    CONSTRAINT fk_ian_deferred_by FOREIGN KEY (deferred_by) REFERENCES users (id),
    CONSTRAINT chk_ian_status CHECK (status IN ('scheduled', 'deferred', 'sent')),
    CONSTRAINT chk_ian_deferred_shape CHECK (
        status <> 'deferred' OR (deferred_until IS NOT NULL AND deferral_reason_encrypted IS NOT NULL AND deferred_by IS NOT NULL)),
    CONSTRAINT chk_ian_sent_shape CHECK (status <> 'sent' OR sent_at IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (`key`, value, description) VALUES
    ('registration_verify_hours', '48', 'Hours a tenant has to follow the email verification link after registering'),
    ('zrp_tenant_notice_days', '30', 'Days after investigative access ends before the tenant is told their record was accessed (0 = immediately)'),
    ('zrp_notice_max_deferral_days', '90', 'Longest single deferral a ZRP supervisor may record for a tenant notice');
