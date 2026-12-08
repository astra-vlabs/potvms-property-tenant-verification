-- Reference data and platform settings editable by the platform administrator (§5.14).

CREATE TABLE settings (
    `key`        VARCHAR(64)  NOT NULL,
    value        VARCHAR(255) NOT NULL,
    description  VARCHAR(255) NOT NULL,
    updated_by   CHAR(36)     NULL,
    updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`key`),
    CONSTRAINT fk_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (`key`, value, description) VALUES
    ('certificate_validity_days', '90', 'Maximum validity of a proof of residence certificate, in days (never beyond the tenancy end date)'),
    ('zrp_max_access_days', '30', 'Maximum length of one investigative access grant or extension, in days'),
    ('rating_retention_months', '24', 'Ratings older than this are excluded from landlord lookup summaries'),
    ('inactive_account_days', '90', 'Accounts without a login for this many days are flagged for access review'),
    ('consent_token_hours', '72', 'Lifetime of a tenant consent code for Level 2 confirmation');

-- Controlled list of verification purposes (§5.7). "other" requires free text.
CREATE TABLE verification_purposes (
    code           VARCHAR(32)  NOT NULL,
    label          VARCHAR(100) NOT NULL,
    requires_text  TINYINT(1)   NOT NULL DEFAULT 0,
    active         TINYINT(1)   NOT NULL DEFAULT 1,
    sort_order     SMALLINT     NOT NULL DEFAULT 0,
    PRIMARY KEY (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO verification_purposes (code, label, requires_text, sort_order) VALUES
    ('kyc', 'Know your customer (KYC)', 0, 10),
    ('sim_registration', 'SIM registration', 0, 20),
    ('school_enrolment', 'School enrolment', 0, 30),
    ('tax_compliance', 'Tax compliance', 0, 40),
    ('other', 'Other (state the purpose)', 1, 99);
