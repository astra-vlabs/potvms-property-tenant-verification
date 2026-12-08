-- Chain module, stage 6 (chain-tenancy; docs/CHAIN-ARCHITECTURE.md §6, §7, §16.5). MySQL 8.0 / MariaDB 10.4.
--
-- With the chain layer on, a tenancy that is on chain is declined, withdrawn or ended by a Path A transaction
-- signed by the party's own wallet, and MySQL changes only when ChainSyncService applies the CONFIRMED anchor
-- (TC29: never on a posted hash). What the chain does not carry stays here until then: the free-text reason
-- (encrypted; the chain gets at most a reason code) and the move-out date the person entered. One row per
-- chain_anchors row that needs such details; App\Services\Chain\Effects\Tenancy*Effect reads it when it
-- applies the anchor, through TenancyService, so the tenancy row and its history look exactly as they would
-- after the same action with the layer off.
--
-- kind:  reject     the tenant declined the proposal        (rejectTenancy by the tenant)
--        withdraw   the landlord withdrew the proposal       (rejectTenancy by the manager)
--        move_out   a party recorded the move-out            (endTenancy, reason code 1 or 255)
--        terminate  the landlord ended it early              (endTenancy, reason code 2)
--        dispute_end  a disputed tenancy resolved as ended  (endTenancy, reason code 3)
CREATE TABLE chain_tenancy_intents (
    id                CHAR(36)          NOT NULL,
    anchor_id         CHAR(36)          NOT NULL,
    tenancy_id        CHAR(36)          NOT NULL,
    kind              VARCHAR(16)       NOT NULL,
    reason_code       TINYINT UNSIGNED  NULL COMMENT 'the uint8 code sent on chain (ReasonCodes::TENANCY_END), end kinds only',
    reason_encrypted  TEXT              NULL COMMENT 'the free-text reason or note (Crypto), never on chain',
    moved_out_on      DATE              NULL,
    created_by        CHAR(36)          NOT NULL,
    created_at        DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_chain_tenancy_intents_anchor (anchor_id),
    KEY idx_chain_tenancy_intents_tenancy (tenancy_id, created_at),
    CONSTRAINT fk_chain_tenancy_intents_anchor FOREIGN KEY (anchor_id) REFERENCES chain_anchors (id),
    CONSTRAINT fk_chain_tenancy_intents_tenancy FOREIGN KEY (tenancy_id) REFERENCES tenancies (id),
    CONSTRAINT fk_chain_tenancy_intents_user FOREIGN KEY (created_by) REFERENCES users (id),
    CONSTRAINT chk_chain_tenancy_intents_kind CHECK (kind IN ('reject', 'withdraw', 'move_out', 'terminate', 'dispute_end'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
