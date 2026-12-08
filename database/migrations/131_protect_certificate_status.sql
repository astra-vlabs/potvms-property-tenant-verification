-- Certificates module (§5.6): "A revoked or expired certificate can never become valid again
-- — a new one must be issued." The application has no code path that does it; this trigger
-- makes the rule hold for any SQL session too (defence in depth, like the audit_logs triggers).
-- Only a 'valid' certificate may change status (to 'expired' or 'revoked'); once it has left
-- 'valid' its status is final.
DELIMITER $$
CREATE TRIGGER trg_certificates_status_final BEFORE UPDATE ON certificates
FOR EACH ROW
BEGIN
    IF OLD.status <> 'valid' AND NEW.status <> OLD.status THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'certificates: a revoked or expired certificate can never change status again';
    END IF;
END$$
DELIMITER ;
