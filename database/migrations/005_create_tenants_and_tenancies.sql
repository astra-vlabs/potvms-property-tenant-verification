-- Tenant identity (§5.4) and tenancies (§5.5).

CREATE TABLE tenant_profiles (
    id                     CHAR(36)    NOT NULL,
    user_id                CHAR(36)    NOT NULL,
    tvms_reference         VARCHAR(20) NOT NULL COMMENT 'public POTVMS reference, e.g. TV-7K3Q-9XPA',
    full_name_encrypted    TEXT        NOT NULL,
    national_id_encrypted  TEXT        NULL,
    national_id_hash       CHAR(64)    NULL     COMMENT 'HMAC of normalised national ID; one ID = one profile',
    passport_encrypted     TEXT        NULL,
    passport_hash          CHAR(64)    NULL,
    trust_tier             VARCHAR(24) NOT NULL DEFAULT 'pending',
    identity_checked_by    CHAR(36)    NULL,
    identity_checked_at    DATETIME    NULL,
    created_at             DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at             DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tenant_profiles_user (user_id),
    UNIQUE KEY uq_tenant_profiles_reference (tvms_reference),
    UNIQUE KEY uq_tenant_profiles_national_id (national_id_hash),
    UNIQUE KEY uq_tenant_profiles_passport (passport_hash),
    CONSTRAINT fk_tenant_profiles_user FOREIGN KEY (user_id) REFERENCES users (id),
    CONSTRAINT fk_tenant_profiles_checked_by FOREIGN KEY (identity_checked_by) REFERENCES users (id),
    CONSTRAINT chk_tenant_profiles_identity CHECK (national_id_hash IS NOT NULL OR passport_hash IS NOT NULL),
    CONSTRAINT chk_tenant_profiles_trust CHECK (trust_tier IN (
        'pending', 'identity_checked', 'tenancy_confirmed', 'biometric_verified'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A tenant never edits a verified identity field directly; changes go through review.
CREATE TABLE identity_change_requests (
    id                   CHAR(36)     NOT NULL,
    tenant_profile_id    CHAR(36)     NOT NULL,
    field                VARCHAR(20)  NOT NULL,
    new_value_encrypted  TEXT         NOT NULL,
    reason               VARCHAR(255) NOT NULL,
    status               VARCHAR(20)  NOT NULL DEFAULT 'pending',
    reviewed_by          CHAR(36)     NULL,
    reviewed_at          DATETIME     NULL,
    review_note          VARCHAR(255) NULL,
    created_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_icr_profile (tenant_profile_id, status),
    CONSTRAINT fk_icr_profile FOREIGN KEY (tenant_profile_id) REFERENCES tenant_profiles (id),
    CONSTRAINT fk_icr_reviewed_by FOREIGN KEY (reviewed_by) REFERENCES users (id),
    CONSTRAINT chk_icr_field CHECK (field IN ('full_name', 'national_id', 'passport')),
    CONSTRAINT chk_icr_status CHECK (status IN ('pending', 'approved', 'rejected'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Two-sided confirmation: the managing landlord creates the tenancy; it becomes 'active'
-- only when the tenant confirms. An invite may reference a tenant who has not registered
-- yet (invited_national_id_hash); registration links it to the new profile.
CREATE TABLE tenancies (
    id                        CHAR(36)     NOT NULL,
    reference                 VARCHAR(20)  NOT NULL COMMENT 'human-facing, e.g. TN-7K3Q-9XPA',
    property_id               CHAR(36)     NOT NULL,
    unit_id                   CHAR(36)     NULL,
    tenant_profile_id         CHAR(36)     NULL,
    invited_national_id_hash  CHAR(64)     NULL,
    landlord_institution_id   CHAR(36)     NOT NULL COMMENT 'managing institution when the tenancy was created',
    created_by                CHAR(36)     NOT NULL,
    start_date                DATE         NOT NULL,
    end_date                  DATE         NULL     COMMENT 'NULL for open-ended leases',
    status                    VARCHAR(32)  NOT NULL DEFAULT 'draft',
    confirmed_at              DATETIME     NULL,
    rejected_at               DATETIME     NULL,
    rejection_reason          VARCHAR(255) NULL,
    ended_at                  DATETIME     NULL,
    ended_by                  CHAR(36)     NULL,
    end_reason                VARCHAR(255) NULL,
    moved_out_on              DATE         NULL,
    created_at                DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at                DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tenancies_reference (reference),
    KEY idx_tenancies_property (property_id, status),
    KEY idx_tenancies_unit (unit_id, status),
    KEY idx_tenancies_tenant (tenant_profile_id, status),
    KEY idx_tenancies_invite (invited_national_id_hash),
    KEY idx_tenancies_landlord (landlord_institution_id, status),
    CONSTRAINT fk_tenancies_property FOREIGN KEY (property_id) REFERENCES properties (id),
    CONSTRAINT fk_tenancies_unit FOREIGN KEY (unit_id) REFERENCES units (id),
    CONSTRAINT fk_tenancies_tenant FOREIGN KEY (tenant_profile_id) REFERENCES tenant_profiles (id),
    CONSTRAINT fk_tenancies_landlord FOREIGN KEY (landlord_institution_id) REFERENCES institutions (id),
    CONSTRAINT fk_tenancies_created_by FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT fk_tenancies_ended_by FOREIGN KEY (ended_by) REFERENCES users (id),
    CONSTRAINT chk_tenancies_dates CHECK (end_date IS NULL OR end_date >= start_date),
    CONSTRAINT chk_tenancies_party CHECK (tenant_profile_id IS NOT NULL OR invited_national_id_hash IS NOT NULL),
    CONSTRAINT chk_tenancies_status CHECK (status IN (
        'draft', 'awaiting_tenant_confirmation', 'active', 'ended', 'terminated', 'disputed', 'rejected')),
    CONSTRAINT chk_tenancies_active_has_tenant CHECK (
        status IN ('draft', 'awaiting_tenant_confirmation', 'rejected') OR tenant_profile_id IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every status change is appended here; tenancies.status is only the latest state.
CREATE TABLE tenancy_status_history (
    id           CHAR(36)     NOT NULL,
    tenancy_id   CHAR(36)     NOT NULL,
    from_status  VARCHAR(32)  NULL,
    to_status    VARCHAR(32)  NOT NULL,
    changed_by   CHAR(36)     NULL COMMENT 'NULL when changed by a scheduled job',
    reason       VARCHAR(255) NULL,
    created_at   DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    KEY idx_tsh_tenancy (tenancy_id, created_at),
    CONSTRAINT fk_tsh_tenancy FOREIGN KEY (tenancy_id) REFERENCES tenancies (id),
    CONSTRAINT fk_tsh_changed_by FOREIGN KEY (changed_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
