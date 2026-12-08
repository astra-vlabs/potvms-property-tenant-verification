-- Chain module, stage 5 core (docs/CHAIN-ARCHITECTURE.md §16). MySQL 8.0 / MariaDB 10.4.
--
-- App\Services\Chain\ChainSyncService applies each confirmed anchor to the domain once (applied_at). When a
-- registered effect cannot apply it (the domain row moved on, a transient database error), the anchor is not
-- marked applied: these columns record how often that was tried, the fixed code of the last failure and when
-- to try again. A failure that will be retried has apply_next_at set; one that failed for good keeps its
-- apply_error with apply_next_at NULL, so the integrity checker and the admin views can list "confirmed on
-- chain, not applied in POTVMS" honestly instead of retrying forever.
ALTER TABLE chain_anchors
    ADD COLUMN apply_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER applied_at,
    ADD COLUMN apply_error VARCHAR(64) NULL COMMENT 'fixed code of the last failed apply, never personal data' AFTER apply_attempts,
    ADD COLUMN apply_next_at DATETIME NULL AFTER apply_error;
