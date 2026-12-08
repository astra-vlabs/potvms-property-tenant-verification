-- Proof of residence certificates (§5.6), consent tokens and institutional verification (§5.7).

-- A tenant's request for a certificate against an active tenancy.
CREATE TABLE verification_requests (
    id                 CHAR(36)     NOT NULL,
    reference          VARCHAR(20)  NOT NULL COMMENT 'e.g. VR-7K3Q-9XPA',
    tenancy_id         CHAR(36)     NOT NULL,
    tenant_profile_id  CHAR(36)     NOT NULL,
    requested_by       CHAR(36)     NOT NULL,
    disclose_address   TINYINT(1)   NOT NULL DEFAULT 1 COMMENT 'tenant chooses whether the address prints on the certificate',
    tenant_note        VARCHAR(500) NULL,
    status             VARCHAR(24)  NOT NULL DEFAULT 'requested',
    decided_by         CHAR(36)     NULL,
    decided_at         DATETIME     NULL,
    decision_reason    VARCHAR(500) NULL,
    created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_verification_requests_reference (reference),
    KEY idx_vr_status (status, created_at),
    KEY idx_vr_tenant (tenant_profile_id, status),
    KEY idx_vr_tenancy (tenancy_id),
    CONSTRAINT fk_vr_tenancy FOREIGN KEY (tenancy_id) REFERENCES tenancies (id),
    CONSTRAINT fk_vr_tenant FOREIGN KEY (tenant_profile_id) REFERENCES tenant_profiles (id),
    CONSTRAINT fk_vr_requested_by FOREIGN KEY (requested_by) REFERENCES users (id),
    CONSTRAINT fk_vr_decided_by FOREIGN KEY (decided_by) REFERENCES users (id),
    CONSTRAINT chk_vr_status CHECK (status IN (
        'requested', 'under_review', 'more_info_requested', 'approved', 'rejected'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An issued certificate. The QR/verify token is stored encrypted (so the PDF can be
-- regenerated) and as an HMAC hash (the only thing the public lookup uses).
-- Once revoked or expired a certificate never becomes valid again.
CREATE TABLE certificates (
    id                       CHAR(36)     NOT NULL,
    reference                VARCHAR(24)  NOT NULL COMMENT 'e.g. POR-2026-7K3Q9X',
    verification_request_id  CHAR(36)     NOT NULL,
    tenancy_id               CHAR(36)     NOT NULL,
    tenant_profile_id        CHAR(36)     NOT NULL,
    token_encrypted          TEXT         NOT NULL,
    token_hash               CHAR(64)     NOT NULL,
    disclose_address         TINYINT(1)   NOT NULL DEFAULT 1,
    issued_by                CHAR(36)     NOT NULL,
    issued_at                DATETIME     NOT NULL,
    expires_at               DATETIME     NOT NULL,
    status                   VARCHAR(16)  NOT NULL DEFAULT 'valid',
    revoked_at               DATETIME     NULL,
    revoked_by               CHAR(36)     NULL COMMENT 'NULL when revoked automatically (tenancy ended)',
    revoked_reason           VARCHAR(255) NULL,
    pdf_path                 VARCHAR(255) NULL COMMENT 'relative to storage/',
    pdf_sha256               CHAR(64)     NULL,
    created_at               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_certificates_reference (reference),
    UNIQUE KEY uq_certificates_request (verification_request_id),
    UNIQUE KEY uq_certificates_token (token_hash),
    KEY idx_certificates_tenancy (tenancy_id, status),
    KEY idx_certificates_tenant (tenant_profile_id, status),
    KEY idx_certificates_expiry (status, expires_at),
    CONSTRAINT fk_certificates_request FOREIGN KEY (verification_request_id) REFERENCES verification_requests (id),
    CONSTRAINT fk_certificates_tenancy FOREIGN KEY (tenancy_id) REFERENCES tenancies (id),
    CONSTRAINT fk_certificates_tenant FOREIGN KEY (tenant_profile_id) REFERENCES tenant_profiles (id),
    CONSTRAINT fk_certificates_issued_by FOREIGN KEY (issued_by) REFERENCES users (id),
    CONSTRAINT fk_certificates_revoked_by FOREIGN KEY (revoked_by) REFERENCES users (id),
    CONSTRAINT chk_certificates_status CHECK (status IN ('valid', 'expired', 'revoked')),
    CONSTRAINT chk_certificates_window CHECK (expires_at > issued_at),
    CONSTRAINT chk_certificates_revoked CHECK (status <> 'revoked' OR revoked_at IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A tenant-issued, short-lived code that lets a Level 2 institution confirm current
-- residence for a specific certificate. Only the hash is stored; the code is shown once.
CREATE TABLE consent_tokens (
    id                 CHAR(36)    NOT NULL,
    tenant_profile_id  CHAR(36)    NOT NULL,
    certificate_id     CHAR(36)    NOT NULL,
    token_hash         CHAR(64)    NOT NULL,
    institution_id     CHAR(36)    NULL COMMENT 'optionally bound to one institution',
    expires_at         DATETIME    NOT NULL,
    max_uses           SMALLINT    NOT NULL DEFAULT 1,
    used_count         SMALLINT    NOT NULL DEFAULT 0,
    revoked_at         DATETIME    NULL,
    created_at         DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_consent_tokens_hash (token_hash),
    KEY idx_consent_tokens_tenant (tenant_profile_id),
    CONSTRAINT fk_consent_tokens_tenant FOREIGN KEY (tenant_profile_id) REFERENCES tenant_profiles (id),
    CONSTRAINT fk_consent_tokens_certificate FOREIGN KEY (certificate_id) REFERENCES certificates (id),
    CONSTRAINT fk_consent_tokens_institution FOREIGN KEY (institution_id) REFERENCES institutions (id),
    CONSTRAINT chk_consent_tokens_uses CHECK (used_count >= 0 AND used_count <= max_uses)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per institutional check, whatever the outcome (TC07: logged even on no match).
CREATE TABLE verification_records (
    id                  CHAR(36)     NOT NULL,
    reference           VARCHAR(20)  NOT NULL COMMENT 'verification reference shown on the result screen, e.g. VF-7K3Q-9XPA',
    certificate_id      CHAR(36)     NULL,
    tenant_profile_id   CHAR(36)     NULL,
    requester_user_id   CHAR(36)     NOT NULL,
    institution_id      CHAR(36)     NOT NULL,
    purpose_code        VARCHAR(32)  NOT NULL,
    purpose_text        VARCHAR(255) NULL,
    lookup_type         VARCHAR(24)  NOT NULL,
    query_digest        CHAR(64)     NOT NULL,
    outcome             VARCHAR(24)  NOT NULL,
    created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_verification_records_reference (reference),
    KEY idx_vrec_institution (institution_id, created_at),
    KEY idx_vrec_certificate (certificate_id),
    KEY idx_vrec_outcome (outcome, created_at),
    CONSTRAINT fk_vrec_certificate FOREIGN KEY (certificate_id) REFERENCES certificates (id),
    CONSTRAINT fk_vrec_tenant FOREIGN KEY (tenant_profile_id) REFERENCES tenant_profiles (id),
    CONSTRAINT fk_vrec_requester FOREIGN KEY (requester_user_id) REFERENCES users (id),
    CONSTRAINT fk_vrec_institution FOREIGN KEY (institution_id) REFERENCES institutions (id),
    CONSTRAINT fk_vrec_purpose FOREIGN KEY (purpose_code) REFERENCES verification_purposes (code),
    CONSTRAINT chk_vrec_lookup CHECK (lookup_type IN ('certificate_reference', 'qr_token', 'consent')),
    CONSTRAINT chk_vrec_outcome CHECK (outcome IN (
        'verified_current', 'verified_historical', 'not_verified', 'no_match',
        'certificate_expired', 'certificate_revoked'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
