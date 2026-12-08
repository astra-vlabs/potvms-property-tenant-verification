-- Property registry (§5.3): properties, their management history and units.

CREATE TABLE properties (
    id                         CHAR(36)     NOT NULL,
    stand_number               VARCHAR(60)  NOT NULL COMMENT 'stand/cadastre number, stored normalised (uppercase, single spaces); unique system-wide',
    address_encrypted          TEXT         NOT NULL COMMENT 'Crypto::encrypt of the street address',
    city                       VARCHAR(80)  NOT NULL,
    locality                   VARCHAR(120) NULL     COMMENT 'suburb / ward',
    property_type              VARCHAR(20)  NOT NULL,
    occupancy_type             VARCHAR(20)  NOT NULL DEFAULT 'single' COMMENT 'single: one tenancy at a time; multi: tenancies are per unit',
    endorsement_status         VARCHAR(20)  NOT NULL DEFAULT 'pending',
    endorsement_note           VARCHAR(255) NULL,
    endorsed_by                CHAR(36)     NULL,
    endorsed_at                DATETIME     NULL,
    managed_by_institution_id  CHAR(36)     NOT NULL,
    created_by                 CHAR(36)     NOT NULL,
    created_at                 DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at                 DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_properties_stand_number (stand_number),
    KEY idx_properties_institution (managed_by_institution_id),
    KEY idx_properties_endorsement (endorsement_status),
    CONSTRAINT fk_properties_institution FOREIGN KEY (managed_by_institution_id) REFERENCES institutions (id),
    CONSTRAINT fk_properties_created_by FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT fk_properties_endorsed_by FOREIGN KEY (endorsed_by) REFERENCES users (id),
    CONSTRAINT chk_properties_type CHECK (property_type IN ('residential', 'commercial')),
    CONSTRAINT chk_properties_occupancy CHECK (occupancy_type IN ('single', 'multi')),
    CONSTRAINT chk_properties_endorsement CHECK (endorsement_status IN ('pending', 'endorsed', 'rejected'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- History is never overwritten: a management change closes the open row (to_date) and opens a new one.
CREATE TABLE property_management_history (
    id              CHAR(36)     NOT NULL,
    property_id     CHAR(36)     NOT NULL,
    institution_id  CHAR(36)     NOT NULL,
    from_date       DATE         NOT NULL,
    to_date         DATE         NULL,
    changed_by      CHAR(36)     NOT NULL,
    reason          VARCHAR(255) NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_pmh_property (property_id, from_date),
    KEY idx_pmh_institution (institution_id),
    CONSTRAINT fk_pmh_property FOREIGN KEY (property_id) REFERENCES properties (id),
    CONSTRAINT fk_pmh_institution FOREIGN KEY (institution_id) REFERENCES institutions (id),
    CONSTRAINT fk_pmh_changed_by FOREIGN KEY (changed_by) REFERENCES users (id),
    CONSTRAINT chk_pmh_dates CHECK (to_date IS NULL OR to_date >= from_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Units of a multi-occupancy property (flats, rooms, cottages). A 'single' unit holds one
-- tenancy at a time; a 'shared' unit (e.g. a shared room) may hold several.
CREATE TABLE units (
    id              CHAR(36)    NOT NULL,
    property_id     CHAR(36)    NOT NULL,
    label           VARCHAR(40) NOT NULL,
    occupancy_type  VARCHAR(20) NOT NULL DEFAULT 'single',
    status          VARCHAR(20) NOT NULL DEFAULT 'active',
    created_by      CHAR(36)    NOT NULL,
    created_at      DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_units_property_label (property_id, label),
    CONSTRAINT fk_units_property FOREIGN KEY (property_id) REFERENCES properties (id),
    CONSTRAINT fk_units_created_by FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT chk_units_occupancy CHECK (occupancy_type IN ('single', 'shared')),
    CONSTRAINT chk_units_status CHECK (status IN ('active', 'inactive'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
