-- Public certificate verification is logged with the hashed token only and no requester
-- identity (POTVMS.md §5.8): allow audit entries without IP address or user agent.
-- ALTER does not fire the append-only row triggers; existing rows are unchanged.

ALTER TABLE audit_logs
    MODIFY ip_address VARCHAR(45) NULL,
    MODIFY user_agent VARCHAR(255) NULL;
