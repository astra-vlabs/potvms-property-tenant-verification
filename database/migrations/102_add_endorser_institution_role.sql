-- Accounts module, Phase 5 (docs/CHAIN-ARCHITECTURE.md §2 C9): a council institution's staff
-- endorse properties themselves, so the on-chain endorsement (PropertyAnchor.endorseProperty,
-- COUNCIL role) is attributable to the council rather than to the POTVMS operator. Adds the
-- institution sub-role 'endorser' to the allowed set. MySQL 8.0.19+ and MariaDB 10.4 both accept
-- DROP CONSTRAINT / ADD CONSTRAINT for CHECK constraints.

ALTER TABLE users
    DROP CONSTRAINT chk_users_institution_role;

ALTER TABLE users
    ADD CONSTRAINT chk_users_institution_role CHECK (
        institution_role IS NULL OR institution_role IN ('verifier', 'officer', 'supervisor', 'auditor', 'endorser'));
