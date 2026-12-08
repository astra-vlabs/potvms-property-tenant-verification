-- Stakeholder lookups with history (new-upgrade/LOOKUPS-PLAN.md; TC60–TC68).
--
-- 1. A consent code now carries a scope the tenant chooses on /tenant/certificates: 'current' (as before: a
--    Level 2 institution may confirm current residence) or 'history' (it may also read the city-level residence
--    timeline at /institution/lookup). Every code issued before this migration is 'current'.
--
-- 2. lookup_records: one row per stakeholder lookup, matched or not: who looked (user, institution, role),
--    through which lawful gate, by what kind of key, for which purpose, with what outcome and the keyed digest of
--    the query. Never the query itself and never the result: results are rendered, not stored. The optional
--    free-text purpose is stored encrypted (Crypto, re-encrypted by bin/rotate-keys.php like every *_encrypted
--    column); the audit entry of the same lookup carries only its length and a digest. The auditor's
--    "Lookup activity" page (/audit/lookups) reads this table.
--
-- Compatible with MySQL 8.0 and MariaDB 10.4 (named CHECKs, utf8mb4_unicode_ci, no JSON functions).

ALTER TABLE consent_tokens
    ADD COLUMN scope VARCHAR(16) NOT NULL DEFAULT 'current'
        COMMENT 'current: confirm current residence; history: also the city-level residence timeline' AFTER institution_id,
    ADD CONSTRAINT chk_consent_tokens_scope CHECK (scope IN ('current', 'history'));

CREATE TABLE lookup_records (
    id                      CHAR(36)     NOT NULL,
    reference               VARCHAR(20)  NOT NULL COMMENT 'shown on the result screen, e.g. LK-7K3Q-9XPA',
    lookup_kind             VARCHAR(16)  NOT NULL COMMENT 'landlord, zrp, verifier, zimra, council, admin',
    actor_user_id           CHAR(36)     NOT NULL,
    actor_institution_id    CHAR(36)     NULL,
    actor_role              VARCHAR(40)  NOT NULL COMMENT 'role key at the time, e.g. institution.verifier',
    gate                    VARCHAR(24)  NOT NULL COMMENT 'the lawful gate the lookup went through',
    search_by               VARCHAR(24)  NOT NULL,
    purpose_code            VARCHAR(40)  NOT NULL,
    purpose_text_encrypted  TEXT         NULL     COMMENT 'optional free-text purpose (Crypto)',
    outcome                 VARCHAR(16)  NOT NULL,
    query_digest            CHAR(64)     NOT NULL COMMENT 'keyed digest of the normalised query; never the query',
    request_id              CHAR(36)     NULL     COMMENT 'the investigative request a ZRP lookup started',
    created_at              DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_lookup_records_reference (reference),
    KEY idx_lookup_records_created (created_at),
    KEY idx_lookup_records_kind (lookup_kind, created_at),
    KEY idx_lookup_records_institution (actor_institution_id, created_at),
    KEY idx_lookup_records_actor (actor_user_id, created_at),
    CONSTRAINT fk_lookup_records_actor FOREIGN KEY (actor_user_id) REFERENCES users (id),
    CONSTRAINT fk_lookup_records_institution FOREIGN KEY (actor_institution_id) REFERENCES institutions (id),
    CONSTRAINT fk_lookup_records_request FOREIGN KEY (request_id) REFERENCES investigative_access_requests (id),
    CONSTRAINT chk_lookup_records_kind CHECK (lookup_kind IN ('landlord', 'zrp', 'verifier', 'zimra', 'council', 'admin')),
    CONSTRAINT chk_lookup_records_gate CHECK (gate IN (
        'business_need', 'supervised_request', 'consent_history', 'tax_purpose', 'jurisdiction', 'registry_duty')),
    CONSTRAINT chk_lookup_records_outcome CHECK (outcome IN ('success', 'no_match', 'denied', 'submitted'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
