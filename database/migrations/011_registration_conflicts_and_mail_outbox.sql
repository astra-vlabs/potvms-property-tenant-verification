-- Registration must never reveal whether an identity number is already registered — not on
-- screen, not by timing, not by email. Every registration is therefore accepted the same way
-- (pending account + identical verification email). A registration whose identity number
-- is already held becomes an identity CONFLICT: the number is kept encrypted, its lookup hash
-- goes into claimed_identity_hash (not unique), and only a platform administrator resolves it
-- during the identity-document review. The registrant learns the outcome only from that
-- human review, never from the registration flow.

ALTER TABLE tenant_profiles
    ADD claimed_identity_hash CHAR(64) NULL
        COMMENT 'lookup hash of an identity number that was already registered to another profile at registration; not unique',
    ADD claimed_identity_kind VARCHAR(16) NULL COMMENT 'national_id | passport',
    ADD identity_conflict_profile_id CHAR(36) NULL
        COMMENT 'profile that held the number at registration (no FK: an unverified one may be purged)',
    ADD identity_conflict_status VARCHAR(16) NULL COMMENT 'NULL = no conflict; open | rejected | resolved',
    ADD KEY idx_tenant_profiles_claimed (claimed_identity_hash),
    ADD KEY idx_tenant_profiles_conflict (identity_conflict_status);

ALTER TABLE tenant_profiles DROP CONSTRAINT chk_tenant_profiles_identity;

ALTER TABLE tenant_profiles
    ADD CONSTRAINT chk_tenant_profiles_identity
        CHECK (national_id_hash IS NOT NULL OR passport_hash IS NOT NULL OR claimed_identity_hash IS NOT NULL),
    ADD CONSTRAINT chk_tenant_profiles_claim_kind
        CHECK (claimed_identity_hash IS NULL OR claimed_identity_kind IN ('national_id', 'passport')),
    ADD CONSTRAINT chk_tenant_profiles_conflict_status
        CHECK (identity_conflict_status IS NULL OR identity_conflict_status IN ('open', 'rejected', 'resolved'));

-- Mail that must not be sent inside the request (so every registration request does the same
-- synchronous work), drained by the 'send-queued-mail' job. Recipient and body are encrypted
-- (the body can hold links and names); the subject is generic.
CREATE TABLE mail_outbox (
    id                   CHAR(36)     NOT NULL,
    purpose              VARCHAR(40)  NOT NULL COMMENT 'e.g. registration.holder_alert',
    recipient_encrypted  TEXT         NOT NULL,
    subject              VARCHAR(255) NOT NULL,
    text_encrypted       MEDIUMTEXT   NOT NULL,
    html_encrypted       MEDIUMTEXT   NULL,
    status               VARCHAR(16)  NOT NULL DEFAULT 'queued',
    attempts             SMALLINT     NOT NULL DEFAULT 0,
    available_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at              DATETIME     NULL,
    last_error           VARCHAR(255) NULL,
    created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_mail_outbox_due (status, available_at),
    CONSTRAINT chk_mail_outbox_status CHECK (status IN ('queued', 'sent', 'suppressed', 'failed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
