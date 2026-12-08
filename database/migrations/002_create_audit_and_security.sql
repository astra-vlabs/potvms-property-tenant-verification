-- Append-only audit log (POTVMS.md §5.13) and rate-limit counters (§8.6).

CREATE TABLE audit_logs (
    id                    CHAR(36)     NOT NULL,
    actor_user_id         CHAR(36)     NULL     COMMENT 'NULL for anonymous (public verify, failed login) or system (cron)',
    actor_institution_id  CHAR(36)     NULL,
    actor_role            VARCHAR(40)  NULL     COMMENT 'role key at the time, e.g. institution.supervisor, anonymous, system',
    action                VARCHAR(64)  NOT NULL COMMENT 'dotted code, e.g. tenancy.create',
    subject_type          VARCHAR(40)  NULL,
    subject_id            VARCHAR(64)  NULL,
    outcome               VARCHAR(20)  NOT NULL,
    purpose               VARCHAR(255) NULL     COMMENT 'stated purpose for verifications and investigative access',
    query_digest          CHAR(64)     NULL     COMMENT 'keyed hash of what was searched; never the search itself',
    ip_address            VARCHAR(45)  NOT NULL,
    user_agent            VARCHAR(255) NOT NULL DEFAULT '',
    context               TEXT         NULL     COMMENT 'JSON of non-PII details',
    created_at            DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    KEY idx_audit_created (created_at),
    KEY idx_audit_action (action, created_at),
    KEY idx_audit_actor (actor_user_id, created_at),
    KEY idx_audit_institution (actor_institution_id, created_at),
    KEY idx_audit_subject (subject_type, subject_id),
    CONSTRAINT chk_audit_outcome CHECK (outcome IN ('success', 'denied', 'failed', 'no_match'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Defence in depth: even a direct SQL session cannot rewrite history. The application
-- has no update/delete path, and the production DB user gets only SELECT, INSERT here.
DELIMITER $$
CREATE TRIGGER trg_audit_logs_no_update BEFORE UPDATE ON audit_logs
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only: UPDATE is not permitted';
END$$

CREATE TRIGGER trg_audit_logs_no_delete BEFORE DELETE ON audit_logs
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs is append-only: DELETE is not permitted';
END$$
DELIMITER ;

CREATE TABLE login_attempts (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    bucket        VARCHAR(32)     NOT NULL COMMENT 'login, login_ip, recovery, verify, consent ...',
    key_hash      CHAR(64)        NOT NULL COMMENT 'HMAC of identifier+IP or IP',
    ip_address    VARCHAR(45)     NOT NULL,
    attempted_at  DATETIME        NOT NULL,
    PRIMARY KEY (id),
    KEY idx_login_attempts_lookup (bucket, key_hash, attempted_at),
    KEY idx_login_attempts_time (attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
