-- ZRP investigative access (§5.9, FR13–FR16). Separation of duties is also enforced in the
-- schema: the requesting officer can never be the decider/reviser of their own request.

CREATE TABLE investigative_access_requests (
    id                             CHAR(36)     NOT NULL,
    reference                      VARCHAR(24)  NOT NULL COMMENT 'e.g. IA-2026-7K3Q9X',
    officer_user_id                CHAR(36)     NOT NULL,
    institution_id                 CHAR(36)     NOT NULL,
    docket_reference_encrypted     TEXT         NOT NULL,
    docket_reference_hash          CHAR(64)     NOT NULL COMMENT 'HMAC of the normalised docket reference',
    lawful_purpose_encrypted       TEXT         NOT NULL COMMENT 'min. 30 characters before encryption',
    authorisation_basis_encrypted  TEXT         NOT NULL,
    requested_scope                VARCHAR(100) NOT NULL COMMENT 'comma list of identity_summary,current_residence,tenancy_history',
    approved_scope                 VARCHAR(100) NULL,
    requested_expires_at           DATETIME     NOT NULL,
    expires_at                     DATETIME     NULL     COMMENT 'set on approval; extended only by an approved extension',
    status                         VARCHAR(16)  NOT NULL DEFAULT 'pending',
    decided_by                     CHAR(36)     NULL,
    decided_at                     DATETIME     NULL,
    decision_reason_encrypted      TEXT         NULL,
    revoked_by                     CHAR(36)     NULL,
    revoked_at                     DATETIME     NULL,
    revoke_reason_encrypted        TEXT         NULL,
    closed_at                      DATETIME     NULL     COMMENT 'officer closed the case',
    created_at                     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at                     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_iar_reference (reference),
    KEY idx_iar_officer (officer_user_id, status),
    KEY idx_iar_institution (institution_id, status),
    KEY idx_iar_docket (docket_reference_hash),
    KEY idx_iar_expiry (status, expires_at),
    CONSTRAINT fk_iar_officer FOREIGN KEY (officer_user_id) REFERENCES users (id),
    CONSTRAINT fk_iar_institution FOREIGN KEY (institution_id) REFERENCES institutions (id),
    CONSTRAINT fk_iar_decided_by FOREIGN KEY (decided_by) REFERENCES users (id),
    CONSTRAINT fk_iar_revoked_by FOREIGN KEY (revoked_by) REFERENCES users (id),
    CONSTRAINT chk_iar_status CHECK (status IN ('pending', 'approved', 'denied', 'revoked', 'expired')),
    CONSTRAINT chk_iar_not_self_decided CHECK (decided_by IS NULL OR decided_by <> officer_user_id),
    CONSTRAINT chk_iar_not_self_revoked CHECK (revoked_by IS NULL OR revoked_by <> officer_user_id),
    CONSTRAINT chk_iar_approved_shape CHECK (
        status NOT IN ('approved', 'revoked', 'expired') OR (approved_scope IS NOT NULL AND expires_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Subjects of a request. Subjects in the original request are decided with it; later
-- additions stay 'pending' until a supervisor approves them.
CREATE TABLE investigative_access_subjects (
    id                        CHAR(36)    NOT NULL,
    request_id                CHAR(36)    NOT NULL,
    tenant_profile_id         CHAR(36)    NULL COMMENT 'resolved profile, if the identifier matched one',
    subject_national_id_hash  CHAR(64)    NULL,
    subject_passport_hash     CHAR(64)    NULL,
    subject_label_encrypted   TEXT        NULL COMMENT 'name or description as given by the officer',
    status                    VARCHAR(16) NOT NULL DEFAULT 'pending',
    added_by                  CHAR(36)    NOT NULL,
    decided_by                CHAR(36)    NULL,
    decided_at                DATETIME    NULL,
    created_at                DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_ias_request (request_id, status),
    KEY idx_ias_profile (tenant_profile_id),
    CONSTRAINT fk_ias_request FOREIGN KEY (request_id) REFERENCES investigative_access_requests (id),
    CONSTRAINT fk_ias_profile FOREIGN KEY (tenant_profile_id) REFERENCES tenant_profiles (id),
    CONSTRAINT fk_ias_added_by FOREIGN KEY (added_by) REFERENCES users (id),
    CONSTRAINT fk_ias_decided_by FOREIGN KEY (decided_by) REFERENCES users (id),
    CONSTRAINT chk_ias_status CHECK (status IN ('pending', 'approved', 'denied')),
    CONSTRAINT chk_ias_identifier CHECK (subject_national_id_hash IS NOT NULL OR subject_passport_hash IS NOT NULL),
    CONSTRAINT chk_ias_not_self_decided CHECK (decided_by IS NULL OR decided_by <> added_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE investigative_case_notes (
    id              CHAR(36)    NOT NULL,
    request_id      CHAR(36)    NOT NULL,
    author_user_id  CHAR(36)    NOT NULL,
    note_encrypted  TEXT        NOT NULL,
    created_at      DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    KEY idx_icn_request (request_id, created_at),
    CONSTRAINT fk_icn_request FOREIGN KEY (request_id) REFERENCES investigative_access_requests (id),
    CONSTRAINT fk_icn_author FOREIGN KEY (author_user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE investigative_extensions (
    id                       CHAR(36)    NOT NULL,
    request_id               CHAR(36)    NOT NULL,
    requested_by             CHAR(36)    NOT NULL,
    requested_expires_at     DATETIME    NOT NULL,
    reason_encrypted         TEXT        NOT NULL,
    status                   VARCHAR(16) NOT NULL DEFAULT 'pending',
    decided_by               CHAR(36)    NULL,
    decided_at               DATETIME    NULL,
    decision_note_encrypted  TEXT        NULL,
    created_at               DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_iext_request (request_id, status),
    CONSTRAINT fk_iext_request FOREIGN KEY (request_id) REFERENCES investigative_access_requests (id),
    CONSTRAINT fk_iext_requested_by FOREIGN KEY (requested_by) REFERENCES users (id),
    CONSTRAINT fk_iext_decided_by FOREIGN KEY (decided_by) REFERENCES users (id),
    CONSTRAINT chk_iext_status CHECK (status IN ('pending', 'approved', 'denied')),
    CONSTRAINT chk_iext_not_self_decided CHECK (decided_by IS NULL OR decided_by <> requested_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE investigative_flags (
    id              CHAR(36)    NOT NULL,
    request_id      CHAR(36)    NOT NULL,
    raised_by       CHAR(36)    NOT NULL,
    flag_type       VARCHAR(32) NOT NULL,
    note_encrypted  TEXT        NOT NULL,
    status          VARCHAR(16) NOT NULL DEFAULT 'open',
    resolved_by     CHAR(36)    NULL,
    resolved_at     DATETIME    NULL,
    created_at      DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_iflag_request (request_id, status),
    CONSTRAINT fk_iflag_request FOREIGN KEY (request_id) REFERENCES investigative_access_requests (id),
    CONSTRAINT fk_iflag_raised_by FOREIGN KEY (raised_by) REFERENCES users (id),
    CONSTRAINT fk_iflag_resolved_by FOREIGN KEY (resolved_by) REFERENCES users (id),
    CONSTRAINT chk_iflag_type CHECK (flag_type IN ('urgent', 'data_quality', 'scope_concern', 'other')),
    CONSTRAINT chk_iflag_status CHECK (status IN ('open', 'resolved'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
