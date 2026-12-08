-- Household hierarchy (new-upgrade/IMPLEMENTATION-PLAN.md §2; TC36–TC45).
--
-- A household is anchored to its head's CURRENT tenancy (plan §1 A3): the head of household is
-- the tenant account holding that tenancy (A5). Other people are either tenant accounts or
-- household_persons rows (children, a maid: people with no POTVMS account, A1). No plaintext
-- identity numbers anywhere: names, dates of birth and identity numbers are *_encrypted
-- (Crypto, AES-256-GCM) and uniqueness uses *_hash (Hasher::lookup, the kind mixed into the key,
-- so a national ID, a passport and a birth certificate with the same characters never collide, A2).
--
-- "One active household per person" (A4): MariaDB 10.4 has no partial or functional index, so
-- household_active_identities holds one row per ACTIVE membership, keyed by the identity hash.
-- It is inserted with the membership and deleted when the membership ends, in the same
-- transaction; its primary key is the database-level guarantee on both engines.
--
-- Memberships and households are never deleted (A11): a membership ends as delisted or
-- transferred, a household ends as dissolved. Triggers keep that true for any SQL session.
-- Compatible with MySQL 8.0 and MariaDB 10.4 (named CHECKs, no JSON functions, utf8mb4_unicode_ci).

CREATE TABLE households (
    id                      CHAR(36)     NOT NULL,
    reference               VARCHAR(20)  NOT NULL COMMENT 'human-facing, e.g. HH-7K3Q-9XPA',
    head_tenant_profile_id  CHAR(36)     NOT NULL,
    tenancy_id              CHAR(36)     NOT NULL COMMENT 'the head''s current tenancy the household lives in',
    status                  VARCHAR(24)  NOT NULL DEFAULT 'pending_verification',
    verified_by             CHAR(36)     NULL,
    verified_at             DATETIME     NULL,
    suspended_at            DATETIME     NULL,
    suspension_reason       VARCHAR(40)  NULL     COMMENT 'code only, e.g. tenancy_ended',
    created_by              CHAR(36)     NOT NULL,
    dissolved_at            DATETIME     NULL,
    dissolved_by            CHAR(36)     NULL,
    created_at              DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at              DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_households_reference (reference),
    KEY idx_households_head (head_tenant_profile_id, status),
    KEY idx_households_status (status, created_at),
    KEY idx_households_tenancy (tenancy_id, status),
    CONSTRAINT fk_households_head FOREIGN KEY (head_tenant_profile_id) REFERENCES tenant_profiles (id),
    CONSTRAINT fk_households_tenancy FOREIGN KEY (tenancy_id) REFERENCES tenancies (id),
    CONSTRAINT fk_households_verified_by FOREIGN KEY (verified_by) REFERENCES users (id),
    CONSTRAINT fk_households_created_by FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT fk_households_dissolved_by FOREIGN KEY (dissolved_by) REFERENCES users (id),
    CONSTRAINT chk_households_status CHECK (status IN ('pending_verification', 'active', 'suspended', 'dissolved')),
    CONSTRAINT chk_households_active_verified CHECK (status <> 'active' OR verified_at IS NOT NULL),
    CONSTRAINT chk_households_dissolved CHECK ((status = 'dissolved') = (dissolved_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- People without a POTVMS account (a child, a maid). One row per identity document: the hash
-- column is unique, and the kind (national_id / passport / birth_certificate) is mixed into it.
-- tenant_profile_id links the person to a tenant account holding the same identity once that
-- account's identity is checked (the member's limited view); the head never sees that link.
CREATE TABLE household_persons (
    id                       CHAR(36)     NOT NULL,
    full_name_encrypted      TEXT         NOT NULL COMMENT 'latest name registered for this identity',
    date_of_birth_encrypted  TEXT         NULL,
    id_type                  VARCHAR(20)  NOT NULL,
    id_number_encrypted      TEXT         NOT NULL,
    id_hash                  CHAR(64)     NOT NULL COMMENT 'Hasher::lookup(number, id_type)',
    tenant_profile_id        CHAR(36)     NULL,
    created_by               CHAR(36)     NOT NULL,
    created_at               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_household_persons_identity (id_hash),
    KEY idx_household_persons_profile (tenant_profile_id),
    CONSTRAINT fk_household_persons_profile FOREIGN KEY (tenant_profile_id) REFERENCES tenant_profiles (id),
    CONSTRAINT fk_household_persons_created_by FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT chk_household_persons_id_type CHECK (id_type IN ('national_id', 'passport', 'birth_certificate'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per membership, never deleted. The name and date of birth are kept as the head
-- registered them for THIS household (a later household's spelling never reaches an earlier
-- head's history). identity_* is the membership's own encrypted copy of the identity number and
-- its hash, so person history lookups and key rotation work without a join.
CREATE TABLE household_members (
    id                          CHAR(36)     NOT NULL,
    household_id                CHAR(36)     NOT NULL,
    person_type                 VARCHAR(20)  NOT NULL,
    tenant_profile_id           CHAR(36)     NULL,
    household_person_id         CHAR(36)     NULL,
    relationship                VARCHAR(24)  NOT NULL,
    dependent_role              VARCHAR(60)  NULL,
    full_name_encrypted         TEXT         NOT NULL,
    date_of_birth_encrypted     TEXT         NULL,
    identity_kind               VARCHAR(20)  NOT NULL,
    identity_number_encrypted   TEXT         NOT NULL,
    identity_hash               CHAR(64)     NOT NULL,
    status                      VARCHAR(16)  NOT NULL DEFAULT 'active',
    registered_at               DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    registered_by               CHAR(36)     NOT NULL,
    delisted_at                 DATETIME     NULL,
    delisted_by                 CHAR(36)     NULL,
    delisted_by_role            VARCHAR(20)  NULL     COMMENT 'head, admin or system',
    delisting_reason_encrypted  TEXT         NULL,
    updated_at                  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_household_members_household (household_id, status),
    KEY idx_household_members_identity (identity_hash, registered_at),
    KEY idx_household_members_profile (tenant_profile_id, status),
    KEY idx_household_members_person (household_person_id, status),
    CONSTRAINT fk_household_members_household FOREIGN KEY (household_id) REFERENCES households (id),
    CONSTRAINT fk_household_members_profile FOREIGN KEY (tenant_profile_id) REFERENCES tenant_profiles (id),
    CONSTRAINT fk_household_members_person FOREIGN KEY (household_person_id) REFERENCES household_persons (id),
    CONSTRAINT fk_household_members_registered_by FOREIGN KEY (registered_by) REFERENCES users (id),
    CONSTRAINT fk_household_members_delisted_by FOREIGN KEY (delisted_by) REFERENCES users (id),
    CONSTRAINT chk_household_members_person_type CHECK (person_type IN ('tenant_profile', 'household_person')),
    CONSTRAINT chk_household_members_one_person CHECK (
        (person_type = 'tenant_profile' AND tenant_profile_id IS NOT NULL AND household_person_id IS NULL)
        OR (person_type = 'household_person' AND household_person_id IS NOT NULL AND tenant_profile_id IS NULL)),
    CONSTRAINT chk_household_members_relationship CHECK (relationship IN (
        'head_of_household', 'spouse', 'child', 'extended_family', 'dependent')),
    CONSTRAINT chk_household_members_head_account CHECK (relationship <> 'head_of_household' OR person_type = 'tenant_profile'),
    CONSTRAINT chk_household_members_dependent_role CHECK (dependent_role IS NULL OR relationship = 'dependent'),
    CONSTRAINT chk_household_members_identity_kind CHECK (identity_kind IN ('national_id', 'passport', 'birth_certificate')),
    CONSTRAINT chk_household_members_status CHECK (status IN ('active', 'delisted', 'transferred')),
    CONSTRAINT chk_household_members_delisted CHECK (
        (status = 'active' AND delisted_at IS NULL) OR (status <> 'active' AND delisted_at IS NOT NULL)),
    CONSTRAINT chk_household_members_dates CHECK (delisted_at IS NULL OR delisted_at >= registered_at),
    CONSTRAINT chk_household_members_delisted_role CHECK (delisted_by_role IS NULL OR delisted_by_role IN ('head', 'admin', 'system'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Plan §1 A4: exactly one ACTIVE membership per identity, on MariaDB 10.4 and MySQL 8 alike.
CREATE TABLE household_active_identities (
    identity_hash  CHAR(64)  NOT NULL,
    household_id   CHAR(36)  NOT NULL,
    member_id      CHAR(36)  NOT NULL,
    created_at     DATETIME  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (identity_hash),
    UNIQUE KEY uq_household_active_identities_member (member_id),
    KEY idx_household_active_identities_household (household_id),
    CONSTRAINT fk_household_active_identities_household FOREIGN KEY (household_id) REFERENCES households (id),
    CONSTRAINT fk_household_active_identities_member FOREIGN KEY (member_id) REFERENCES household_members (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Household proof of residence: an immutable snapshot of the active members at generation.
-- The snapshot holds names, relationships and MASKED identity numbers only (encrypted as a
-- whole); the public verify reads status, dates, the household reference and the count.
CREATE TABLE household_por (
    id                         CHAR(36)          NOT NULL,
    reference                  VARCHAR(24)       NOT NULL COMMENT 'human-facing, e.g. HPOR-2026-7K3Q9X',
    household_id               CHAR(36)          NOT NULL,
    token_hash                 CHAR(64)          NOT NULL,
    token_encrypted            TEXT              NOT NULL,
    member_snapshot_encrypted  MEDIUMTEXT        NOT NULL,
    member_count               SMALLINT UNSIGNED NOT NULL,
    valid_from                 DATE              NOT NULL,
    valid_to                   DATE              NOT NULL,
    status                     VARCHAR(16)       NOT NULL DEFAULT 'generated',
    archived_at                DATETIME          NULL     COMMENT 'when the household stopped being active (suspended or dissolved)',
    document_sha256            CHAR(64)          NULL,
    pdf_path                   VARCHAR(255)      NULL,
    issued_by                  CHAR(36)          NOT NULL,
    issued_at                  DATETIME          NOT NULL,
    download_count             INT UNSIGNED      NOT NULL DEFAULT 0,
    last_downloaded_at         DATETIME          NULL,
    created_at                 DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at                 DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_household_por_reference (reference),
    UNIQUE KEY uq_household_por_token (token_hash),
    KEY idx_household_por_household (household_id, issued_at),
    CONSTRAINT fk_household_por_household FOREIGN KEY (household_id) REFERENCES households (id),
    CONSTRAINT fk_household_por_issued_by FOREIGN KEY (issued_by) REFERENCES users (id),
    CONSTRAINT chk_household_por_status CHECK (status IN ('generated', 'verified', 'archived')),
    CONSTRAINT chk_household_por_dates CHECK (valid_to >= valid_from),
    CONSTRAINT chk_household_por_members CHECK (member_count >= 1),
    CONSTRAINT chk_household_por_archived CHECK ((status = 'archived') = (archived_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- History is never overwritten (plan §1 A11): a membership never comes back to active and is
-- never deleted; a household never leaves 'dissolved'; what a proof of residence certifies never
-- changes (ciphertext may still be re-encrypted by key rotation, the certified facts may not).
DELIMITER $$
CREATE TRIGGER trg_household_members_final BEFORE UPDATE ON household_members
FOR EACH ROW
BEGIN
    IF OLD.status <> 'active' AND NEW.status <> OLD.status THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'household_members: an ended membership never changes status again';
    END IF;
    IF NEW.household_id <> OLD.household_id OR NEW.registered_at <> OLD.registered_at THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'household_members: a membership never moves to another household';
    END IF;
END$$
CREATE TRIGGER trg_household_members_no_delete BEFORE DELETE ON household_members
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'household_members: memberships are never deleted (delist instead)';
END$$
CREATE TRIGGER trg_households_dissolved_final BEFORE UPDATE ON households
FOR EACH ROW
BEGIN
    IF OLD.status = 'dissolved' AND NEW.status <> 'dissolved' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'households: a dissolved household is final';
    END IF;
END$$
CREATE TRIGGER trg_household_por_immutable BEFORE UPDATE ON household_por
FOR EACH ROW
BEGIN
    IF NEW.reference <> OLD.reference OR NEW.household_id <> OLD.household_id OR NEW.member_count <> OLD.member_count
        OR NEW.valid_from <> OLD.valid_from OR NEW.valid_to <> OLD.valid_to OR NEW.issued_at <> OLD.issued_at THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'household_por: a proof of residence is an immutable snapshot';
    END IF;
    IF OLD.status = 'archived' AND NEW.status <> 'archived' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'household_por: an archived proof of residence stays archived';
    END IF;
END$$
DELIMITER ;

INSERT INTO settings (`key`, value, description) VALUES
    ('household_por_validity_days', '180',
     'Validity of a household proof of residence, in days (never beyond the head of household''s tenancy end date)');
