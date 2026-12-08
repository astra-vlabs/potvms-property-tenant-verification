-- Tenant conduct ratings (§5.10) and supporting documents (§5.11).

-- Ratings are tied to one confirmed tenancy; at most one per landlord institution per tenancy.
-- Structured scores (1–5) plus a short moderated comment; the tenant can reply and dispute.
CREATE TABLE ratings (
    id                        CHAR(36)     NOT NULL,
    tenancy_id                CHAR(36)     NOT NULL,
    landlord_institution_id   CHAR(36)     NOT NULL,
    tenant_profile_id         CHAR(36)     NOT NULL,
    rated_by                  CHAR(36)     NOT NULL,
    rent_payment              TINYINT      NOT NULL,
    property_care             TINYINT      NOT NULL,
    lease_compliance          TINYINT      NOT NULL,
    comment                   VARCHAR(280) NULL,
    comment_status            VARCHAR(16)  NOT NULL DEFAULT 'none',
    moderated_by              CHAR(36)     NULL,
    moderated_at              DATETIME     NULL,
    tenant_reply              VARCHAR(500) NULL,
    tenant_replied_at         DATETIME     NULL,
    dispute_status            VARCHAR(16)  NOT NULL DEFAULT 'none',
    dispute_reason            VARCHAR(500) NULL,
    disputed_at               DATETIME     NULL,
    dispute_resolved_by       CHAR(36)     NULL,
    dispute_resolved_at       DATETIME     NULL,
    dispute_resolution_note   VARCHAR(500) NULL,
    created_at                DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at                DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ratings_tenancy_landlord (tenancy_id, landlord_institution_id),
    KEY idx_ratings_tenant (tenant_profile_id, created_at),
    KEY idx_ratings_moderation (comment_status),
    KEY idx_ratings_dispute (dispute_status),
    CONSTRAINT fk_ratings_tenancy FOREIGN KEY (tenancy_id) REFERENCES tenancies (id),
    CONSTRAINT fk_ratings_landlord FOREIGN KEY (landlord_institution_id) REFERENCES institutions (id),
    CONSTRAINT fk_ratings_tenant FOREIGN KEY (tenant_profile_id) REFERENCES tenant_profiles (id),
    CONSTRAINT fk_ratings_rated_by FOREIGN KEY (rated_by) REFERENCES users (id),
    CONSTRAINT fk_ratings_moderated_by FOREIGN KEY (moderated_by) REFERENCES users (id),
    CONSTRAINT fk_ratings_resolved_by FOREIGN KEY (dispute_resolved_by) REFERENCES users (id),
    CONSTRAINT chk_ratings_rent CHECK (rent_payment BETWEEN 1 AND 5),
    CONSTRAINT chk_ratings_care CHECK (property_care BETWEEN 1 AND 5),
    CONSTRAINT chk_ratings_compliance CHECK (lease_compliance BETWEEN 1 AND 5),
    CONSTRAINT chk_ratings_comment_status CHECK (comment_status IN ('none', 'pending', 'approved', 'removed')),
    CONSTRAINT chk_ratings_dispute_status CHECK (dispute_status IN ('none', 'disputed', 'upheld', 'amended', 'removed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Uploaded evidence. Files live under storage/documents (outside the web root) and are
-- served only through a permission-checked controller.
CREATE TABLE documents (
    id             CHAR(36)     NOT NULL,
    owner_type     VARCHAR(32)  NOT NULL,
    owner_id       CHAR(36)     NOT NULL,
    document_type  VARCHAR(32)  NOT NULL,
    original_name  VARCHAR(255) NOT NULL,
    storage_path   VARCHAR(255) NOT NULL COMMENT 'relative to storage/',
    mime_type      VARCHAR(100) NOT NULL,
    size_bytes     INT UNSIGNED NOT NULL,
    sha256         CHAR(64)     NOT NULL,
    uploaded_by    CHAR(36)     NOT NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_documents_path (storage_path),
    KEY idx_documents_owner (owner_type, owner_id),
    CONSTRAINT fk_documents_uploaded_by FOREIGN KEY (uploaded_by) REFERENCES users (id),
    CONSTRAINT chk_documents_owner_type CHECK (owner_type IN (
        'tenancy', 'property', 'verification_request', 'tenant_profile')),
    CONSTRAINT chk_documents_type CHECK (document_type IN (
        'lease_agreement', 'national_id', 'passport', 'council_endorsement', 'utility_bill', 'other'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
