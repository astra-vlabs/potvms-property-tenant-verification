-- Chain module, ZRP investigative access on chain (docs/CHAIN-ZRP.md). MySQL 8.0 / MariaDB 10.4.
--
-- With the chain layer on, a supervisor's decision and an approved extension are user attestations (Path A):
-- the supervisor signs InvestigativeAccess.decide / extend with their own wallet, and the request row changes
-- only when ChainSyncService applies the CONFIRMED anchor (never on a posted hash). What the supervisor chose
-- in POTVMS that the chain does not carry (the written reason or note, which may name people and never goes
-- on chain) waits here, encrypted, keyed by the chain_anchors row it belongs to, until the effect applies it.
--
-- One row per prepared step. A newer prepare of the same step supersedes the older anchor (AnchorService), so
-- only the step whose anchor is confirmed is ever applied; the others stay as the history of what was offered.
CREATE TABLE investigative_chain_steps (
    id                CHAR(36)     NOT NULL,
    request_id        CHAR(36)     NOT NULL,
    anchor_id         CHAR(36)     NOT NULL,
    step              VARCHAR(16)  NOT NULL COMMENT 'decide | extend',
    extension_id      CHAR(36)     NULL     COMMENT 'the investigative_extensions row an extend step approves',
    decision          VARCHAR(8)   NULL     COMMENT 'decide: approve | deny',
    approved_scope    VARCHAR(100) NULL     COMMENT 'decide/approve: the scope the supervisor chose (comma list)',
    expires_at        DATETIME     NULL     COMMENT 'decide/approve and extend: the expiry the supervisor chose',
    note_encrypted    TEXT         NULL     COMMENT 'the decision reason or extension note, applied with the confirmed step',
    created_by        CHAR(36)     NOT NULL,
    created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    applied_at        DATETIME     NULL     COMMENT 'when the confirmed step was applied to the request',
    PRIMARY KEY (id),
    UNIQUE KEY uq_zrp_chain_step_anchor (anchor_id),
    KEY idx_zrp_chain_step_request (request_id, created_at),
    CONSTRAINT fk_zrp_chain_step_request FOREIGN KEY (request_id) REFERENCES investigative_access_requests (id),
    CONSTRAINT fk_zrp_chain_step_anchor FOREIGN KEY (anchor_id) REFERENCES chain_anchors (id),
    CONSTRAINT fk_zrp_chain_step_extension FOREIGN KEY (extension_id) REFERENCES investigative_extensions (id),
    CONSTRAINT fk_zrp_chain_step_user FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT chk_zrp_chain_step_kind CHECK (step IN ('decide', 'extend')),
    CONSTRAINT chk_zrp_chain_step_shape CHECK (
        (step = 'decide' AND decision IN ('approve', 'deny') AND extension_id IS NULL)
        OR (step = 'extend' AND decision IS NULL AND extension_id IS NOT NULL AND expires_at IS NOT NULL)),
    CONSTRAINT chk_zrp_chain_step_approval CHECK (
        decision IS NULL OR decision = 'deny' OR (approved_scope IS NOT NULL AND expires_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
