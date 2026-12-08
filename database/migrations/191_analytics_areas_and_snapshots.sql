-- Analytics and role dashboards (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md; TC46–TC53).
--
-- 1. The area hierarchy the dashboards group by. A property already has a city and a locality;
--    it gains an OPTIONAL ward (typed by the landlord) and a district and province derived from the
--    city by App\Services\Analytics\AreaReference (null for a city the reference does not know).
--    None of them is personal data, and none of them changes what a certificate certifies.
-- 2. A council's jurisdiction: the city whose population statistics its staff may see
--    (/council/insights). Null for every other institution, and for a council not yet configured.
-- 3. analytics_snapshots: nightly, pre-computed, ALREADY DE-IDENTIFIED aggregates, written only by
--    the analytics-refresh job (AnalyticsRefreshService). One row per (day, metric, area, dimension)
--    with the value and n, the number of people, households, tenancies or properties the cell is
--    derived from; small-cell suppression (k = 5) is applied on every read and every export from n.
--    There is no person key of any kind in this table: no user, profile, household, member,
--    tenancy or property id, name, reference or date of birth.
--
-- Compatible with MySQL 8.0 and MariaDB 10.4 (named CHECKs, no JSON functions, utf8mb4_unicode_ci).

ALTER TABLE properties
    ADD COLUMN ward     VARCHAR(40) NULL COMMENT 'optional council ward, e.g. Ward 17 (analytics only)' AFTER locality,
    ADD COLUMN district VARCHAR(80) NULL COMMENT 'derived from city by AreaReference' AFTER ward,
    ADD COLUMN province VARCHAR(80) NULL COMMENT 'derived from city by AreaReference' AFTER district,
    ADD KEY idx_properties_area (city, ward);

-- Backfill the derived hierarchy for the cities the reference knows (AreaReference::CITIES keeps the
-- same table for new and edited properties).
UPDATE properties SET district = 'Harare', province = 'Harare Metropolitan' WHERE city IN ('Harare', 'Epworth');
UPDATE properties SET district = 'Chitungwiza', province = 'Harare Metropolitan' WHERE city = 'Chitungwiza';
UPDATE properties SET district = 'Bulawayo', province = 'Bulawayo Metropolitan' WHERE city = 'Bulawayo';
UPDATE properties SET district = 'Gweru', province = 'Midlands' WHERE city = 'Gweru';
UPDATE properties SET district = 'Kwekwe', province = 'Midlands' WHERE city = 'Kwekwe';
UPDATE properties SET district = 'Mutare', province = 'Manicaland' WHERE city = 'Mutare';
UPDATE properties SET district = 'Masvingo', province = 'Masvingo' WHERE city = 'Masvingo';
UPDATE properties SET district = 'Marondera', province = 'Mashonaland East' WHERE city = 'Marondera';
UPDATE properties SET district = 'Chinhoyi', province = 'Mashonaland West' WHERE city = 'Chinhoyi';
UPDATE properties SET district = 'Kadoma', province = 'Mashonaland West' WHERE city = 'Kadoma';
UPDATE properties SET district = 'Bindura', province = 'Mashonaland Central' WHERE city = 'Bindura';
UPDATE properties SET district = 'Hwange', province = 'Matabeleland North' WHERE city = 'Victoria Falls';
UPDATE properties SET district = 'Gwanda', province = 'Matabeleland South' WHERE city = 'Gwanda';
UPDATE properties SET district = 'Beitbridge', province = 'Matabeleland South' WHERE city = 'Beitbridge';

ALTER TABLE institutions
    ADD COLUMN jurisdiction_city VARCHAR(80) NULL COMMENT 'a council''s city (population statistics scope)' AFTER contact_phone;

CREATE TABLE analytics_snapshots (
    id             CHAR(36)       NOT NULL,
    snapshot_date  DATE           NOT NULL,
    metric         VARCHAR(40)    NOT NULL COMMENT 'e.g. households, age_band, tenure_band, move_ins',
    area_level     VARCHAR(12)    NOT NULL,
    area_key       VARCHAR(200)   NOT NULL COMMENT 'e.g. all, Harare, Harare|Avondale, Harare|Ward 17',
    area_label     VARCHAR(160)   NOT NULL,
    parent_key     VARCHAR(200)   NOT NULL DEFAULT '' COMMENT 'the city of a locality or ward row',
    dimension      VARCHAR(40)    NOT NULL DEFAULT '' COMMENT 'a band, a type or a YYYY-MM month',
    value          DECIMAL(16, 4) NOT NULL,
    n              INT UNSIGNED   NOT NULL COMMENT 'people, households, tenancies or properties behind the cell',
    computed_at    DATETIME       NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_analytics_snapshots_cell (snapshot_date, metric, area_level, area_key, dimension),
    KEY idx_analytics_snapshots_read (snapshot_date, area_level, metric),
    CONSTRAINT chk_analytics_snapshots_level CHECK (area_level IN ('platform', 'province', 'district', 'city', 'locality', 'ward')),
    CONSTRAINT chk_analytics_snapshots_value CHECK (value >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
