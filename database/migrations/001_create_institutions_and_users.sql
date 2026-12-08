-- Institutions and user accounts (POTVMS.md §4, §5.2, §9.1).
-- An individual landlord is a one-person institution of type 'individual_landlord'.
-- Compatible with MySQL 8.0.16+ and MariaDB 10.4+ (CHECK constraints enforced on both).

CREATE TABLE institutions (
    id              CHAR(36)     NOT NULL,
    name            VARCHAR(150) NOT NULL,
    code            VARCHAR(20)  NOT NULL,
    type            VARCHAR(32)  NOT NULL,
    access_level    VARCHAR(20)  NOT NULL DEFAULT 'none',
    status          VARCHAR(20)  NOT NULL DEFAULT 'active',
    status_reason   VARCHAR(255) NULL,
    contact_email   VARCHAR(190) NULL,
    contact_phone   VARCHAR(40)  NULL,
    created_by      CHAR(36)     NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_institutions_code (code),
    KEY idx_institutions_type (type),
    CONSTRAINT chk_institutions_type CHECK (type IN (
        'individual_landlord', 'managing_agency', 'bank', 'zimra', 'mno', 'school',
        'council', 'zrp', 'audit_body', 'government', 'other')),
    -- §4.3 tiers: validity (1), confirmation (2), investigative (3), oversight; landlords have none.
    CONSTRAINT chk_institutions_access_level CHECK (access_level IN (
        'none', 'validity', 'confirmation', 'investigative', 'oversight')),
    CONSTRAINT chk_institutions_status CHECK (status IN ('active', 'suspended'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
    id                    CHAR(36)     NOT NULL,
    identifier            VARCHAR(190) NOT NULL COMMENT 'email, phone or username; stored lowercase without spaces',
    registry_number       VARCHAR(40)  NULL     COMMENT 'optional staff/registry number, alternative login identifier',
    display_name          VARCHAR(150) NOT NULL,
    password_hash         VARCHAR(255) NOT NULL,
    role                  VARCHAR(20)  NOT NULL,
    institution_id        CHAR(36)     NULL,
    institution_role      VARCHAR(20)  NULL,
    status                VARCHAR(20)  NOT NULL DEFAULT 'active',
    status_reason         VARCHAR(255) NULL,
    session_version       INT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'bump to force logout of all sessions',
    must_change_password  TINYINT(1)   NOT NULL DEFAULT 0,
    last_login_at         DATETIME     NULL,
    password_changed_at   DATETIME     NULL,
    review_flagged_at     DATETIME     NULL     COMMENT 'set by the inactive-account review job',
    created_by            CHAR(36)     NULL,
    created_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_identifier (identifier),
    UNIQUE KEY uq_users_registry_number (registry_number),
    KEY idx_users_institution (institution_id, institution_role),
    KEY idx_users_role_status (role, status),
    CONSTRAINT fk_users_institution FOREIGN KEY (institution_id) REFERENCES institutions (id),
    CONSTRAINT fk_users_created_by FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT chk_users_role CHECK (role IN ('tenant', 'landlord', 'institution', 'platform_admin')),
    CONSTRAINT chk_users_institution_role CHECK (
        institution_role IS NULL OR institution_role IN ('verifier', 'officer', 'supervisor', 'auditor')),
    CONSTRAINT chk_users_status CHECK (status IN ('pending', 'active', 'suspended', 'deactivated')),
    -- Role shape: institution users have an institution role; landlords belong to an institution;
    -- tenants and platform admins belong to none.
    CONSTRAINT chk_users_role_shape CHECK (
        (role = 'institution' AND institution_id IS NOT NULL AND institution_role IS NOT NULL)
        OR (role = 'landlord' AND institution_id IS NOT NULL AND institution_role IS NULL)
        OR (role IN ('tenant', 'platform_admin') AND institution_id IS NULL AND institution_role IS NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE institutions
    ADD CONSTRAINT fk_institutions_created_by FOREIGN KEY (created_by) REFERENCES users (id);

CREATE TABLE password_resets (
    id          CHAR(36) NOT NULL,
    user_id     CHAR(36) NOT NULL,
    token_hash  CHAR(64) NOT NULL COMMENT 'HMAC of the reset token; the token itself is never stored',
    issued_by   CHAR(36) NULL     COMMENT 'admin who issued it, or NULL for self-service',
    expires_at  DATETIME NOT NULL,
    used_at     DATETIME NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_password_resets_token (token_hash),
    KEY idx_password_resets_user (user_id),
    CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users (id),
    CONSTRAINT fk_password_resets_issued_by FOREIGN KEY (issued_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
