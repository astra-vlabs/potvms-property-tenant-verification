-- Identity review outcome (POTVMS.md §5.4, Accounts & Identity module).
-- When the platform administrator cannot confirm a tenant's identity from the uploaded
-- document, the profile stays 'pending' and the reason is kept here so the tenant can see
-- what to fix. Both columns are cleared when the identity is marked checked.
-- Additive, nullable columns: compatible with MySQL 8.0 and MariaDB 10.4.

ALTER TABLE tenant_profiles
    ADD COLUMN identity_review_note VARCHAR(255) NULL COMMENT 'why the last identity review did not pass; NULL once checked',
    ADD COLUMN identity_reviewed_at DATETIME NULL COMMENT 'time of the last identity review decision';
