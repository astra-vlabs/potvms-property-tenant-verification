-- Chain module, Phase 5 (docs/CHAIN-ARCHITECTURE.md). Off-chain half of the blockchain integrity
-- layer. Nothing here is written to the chain; the chain holds only keys, salted commitments,
-- status codes, timestamps and addresses. MySQL 8.0 / MariaDB 10.4 compatible (no JSON type, no
-- functional indexes); JSON is stored as LONGTEXT.

-- Indexer cursor and chain identity (a single row, id = 1). The genesis hash detects a chain reset
-- (Ganache restarted): the indexer then clears chain_events and re-indexes from the deploy block.
CREATE TABLE chain_state (
    id                   TINYINT UNSIGNED NOT NULL DEFAULT 1,
    chain_id             BIGINT UNSIGNED  NULL,
    genesis_hash         CHAR(66)         NULL,
    deploy_block         BIGINT UNSIGNED  NULL,
    last_indexed_block   BIGINT UNSIGNED  NULL,
    head_block           BIGINT UNSIGNED  NULL,
    indexer_heartbeat_at DATETIME         NULL,
    reset_count          INT UNSIGNED     NOT NULL DEFAULT 0,
    updated_at           DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT chk_chain_state_single CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every decoded contract event (Path C). The source of truth for on-chain state as seen by POTVMS.
-- Idempotent on (tx_hash, log_index). record_key is the event's first bytes32 key argument.
CREATE TABLE chain_events (
    id                BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    chain_id          BIGINT UNSIGNED  NOT NULL,
    contract_name     VARCHAR(40)      NOT NULL,
    contract_address  CHAR(42)         NOT NULL COMMENT 'lowercase 0x hex',
    event_name        VARCHAR(40)      NOT NULL,
    tx_hash           CHAR(66)         NOT NULL,
    log_index         INT UNSIGNED     NOT NULL,
    block_number      BIGINT UNSIGNED  NOT NULL,
    block_hash        CHAR(66)         NOT NULL,
    block_timestamp   BIGINT UNSIGNED  NOT NULL,
    tx_from           CHAR(42)         NULL COMMENT 'lowercase sender of the transaction',
    record_key        CHAR(66)         NULL,
    args_json         LONGTEXT         NOT NULL COMMENT 'decoded args: bytes32/address as lowercase hex, uints as decimal strings',
    gas_used          BIGINT UNSIGNED  NULL,
    indexed_at        DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_chain_events_tx_log (tx_hash, log_index),
    KEY idx_chain_events_key (record_key, block_number),
    KEY idx_chain_events_block (block_number),
    KEY idx_chain_events_name (event_name, block_number),
    KEY idx_chain_events_from (tx_from, block_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per intended chain write about a POTVMS record (Path A user-signed or Path B system-signed).
-- Created 'pending' when the record changes in MySQL (the record always saves first); moved to
-- 'submitted' with a tx_hash; 'confirmed' only when the indexer has seen the matching event in a
-- mined block (never on a hash alone); 'reverted' / 'failed' otherwise; 'orphaned' when the chain
-- it was confirmed on was reset. salt + canonical_encrypted let IntegrityChecker recompute and diff.
CREATE TABLE chain_anchors (
    id                   CHAR(36)          NOT NULL,
    record_type          VARCHAR(24)       NOT NULL,
    record_id            CHAR(36)          NOT NULL COMMENT 'POTVMS row id (or audit batch id)',
    action               VARCHAR(24)       NOT NULL,
    record_key           CHAR(66)          NOT NULL,
    content_hash         CHAR(66)          NULL COMMENT 'RCS-1 commitment, for actions that commit content',
    salt                 CHAR(64)          NULL,
    canonical_encrypted  MEDIUMTEXT        NULL COMMENT 'the RCS-1 JSON at anchor time, Crypto-encrypted (advisory field diff)',
    schema_version       TINYINT UNSIGNED  NOT NULL DEFAULT 1,
    signing_path         CHAR(1)           NOT NULL COMMENT 'A = user wallet (MetaMask), B = system (bridge)',
    contract_name        VARCHAR(40)       NOT NULL,
    function_name        VARCHAR(40)       NOT NULL,
    calldata             MEDIUMTEXT        NULL COMMENT '0x ABI-encoded call data offered to the signer',
    expected_digest      CHAR(66)          NULL COMMENT 'digest the signer attests to (proposal/request digest)',
    signer_address       CHAR(42)          NULL COMMENT 'expected (Path A) or actual sender, lowercase',
    actor_user_id        CHAR(36)          NULL,
    tx_hash              CHAR(66)          NULL,
    chain_id             BIGINT UNSIGNED   NULL,
    genesis_hash         CHAR(66)          NULL,
    block_number         BIGINT UNSIGNED   NULL,
    block_timestamp      BIGINT UNSIGNED   NULL,
    gas_used             BIGINT UNSIGNED   NULL,
    event_id             BIGINT UNSIGNED   NULL,
    status               VARCHAR(16)       NOT NULL DEFAULT 'pending',
    attempts             SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at      DATETIME          NULL,
    last_error           VARCHAR(255)      NULL COMMENT 'fixed codes and decoded revert names only, never personal data',
    applied_at           DATETIME          NULL COMMENT 'when ChainSyncService applied the confirmed effect to the domain record',
    created_at           DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    submitted_at         DATETIME          NULL,
    confirmed_at         DATETIME          NULL,
    updated_at           DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_chain_anchors_tx (tx_hash),
    KEY idx_chain_anchors_record (record_type, record_id, created_at),
    KEY idx_chain_anchors_status (status, next_attempt_at),
    KEY idx_chain_anchors_key (record_key, action),
    KEY idx_chain_anchors_apply (status, applied_at),
    CONSTRAINT chk_chain_anchors_status CHECK (status IN ('pending', 'submitted', 'confirmed', 'failed', 'reverted', 'orphaned')),
    CONSTRAINT chk_chain_anchors_path CHECK (signing_path IN ('A', 'B')),
    CONSTRAINT chk_chain_anchors_type CHECK (record_type IN (
        'property', 'tenancy', 'certificate', 'zrp_request', 'institution', 'audit_batch', 'account'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A user's proven wallet (personal_sign challenge, signer recovered server-side by the bridge),
-- or a demo-seed binding of a public Ganache test key (source = 'demo_seed', chain 1337 only).
CREATE TABLE chain_accounts (
    id                CHAR(36)          NOT NULL,
    user_id           CHAR(36)          NOT NULL,
    address           CHAR(42)          NOT NULL COMMENT 'lowercase 0x hex',
    chain_role        TINYINT UNSIGNED  NULL COMMENT 'POTVMSRegistry.Role granted on chain',
    binding_message   TEXT              NULL,
    signature_proof   TEXT              NULL,
    source            VARCHAR(16)       NOT NULL DEFAULT 'signature',
    verified_at       DATETIME          NOT NULL,
    created_at        DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_chain_accounts_user (user_id),
    UNIQUE KEY uq_chain_accounts_address (address),
    CONSTRAINT fk_chain_accounts_user FOREIGN KEY (user_id) REFERENCES users (id),
    CONSTRAINT chk_chain_accounts_source CHECK (source IN ('signature', 'demo_seed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One-time personal_sign challenges for wallet binding.
CREATE TABLE chain_binding_nonces (
    id          CHAR(36)     NOT NULL,
    user_id     CHAR(36)     NOT NULL,
    nonce       CHAR(64)     NOT NULL,
    expires_at  DATETIME     NOT NULL,
    used_at     DATETIME     NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_chain_binding_nonce (nonce),
    KEY idx_chain_binding_user (user_id, expires_at),
    CONSTRAINT fk_chain_binding_user FOREIGN KEY (user_id) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Audit Merkle batches (§8, §12). audit_logs stays strictly append-only (its triggers reject every
-- UPDATE): batch membership, order and proofs live in audit_merkle_leaves instead (§2 C6/C7).
CREATE TABLE audit_merkle_batches (
    id            CHAR(36)         NOT NULL,
    merkle_root   CHAR(66)         NOT NULL,
    from_seq      BIGINT UNSIGNED  NOT NULL,
    to_seq        BIGINT UNSIGNED  NOT NULL,
    leaf_count    INT UNSIGNED     NOT NULL,
    anchor_id     CHAR(36)         NULL COMMENT 'chain_anchors row that anchors this root',
    status        VARCHAR(16)      NOT NULL DEFAULT 'built',
    built_at      DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    anchored_at   DATETIME         NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_audit_merkle_root (merkle_root),
    UNIQUE KEY uq_audit_merkle_range (from_seq, to_seq),
    CONSTRAINT chk_audit_merkle_status CHECK (status IN ('built', 'anchored', 'voided')),
    CONSTRAINT chk_audit_merkle_range CHECK (to_seq >= from_seq AND leaf_count = to_seq - from_seq + 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- seq is assigned when an audit row is collected for batching, in (created_at, id) order, so every
-- batch covers one contiguous seq range. proof_json (sibling hashes leaf → root) is filled in when
-- the batch is built; this table, not audit_logs, is the one that changes.
CREATE TABLE audit_merkle_leaves (
    seq           BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    audit_log_id  CHAR(36)         NOT NULL,
    leaf_hash     CHAR(66)         NOT NULL,
    batch_id      CHAR(36)         NULL,
    leaf_index    INT UNSIGNED     NULL,
    proof_json    MEDIUMTEXT       NULL,
    collected_at  DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (seq),
    UNIQUE KEY uq_audit_merkle_leaf_log (audit_log_id),
    KEY idx_audit_merkle_leaf_batch (batch_id, leaf_index),
    CONSTRAINT fk_audit_merkle_leaf_log FOREIGN KEY (audit_log_id) REFERENCES audit_logs (id),
    CONSTRAINT fk_audit_merkle_leaf_batch FOREIGN KEY (batch_id) REFERENCES audit_merkle_batches (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Nightly integrity heartbeat (§9): each run recomputes every anchored commitment and compares.
CREATE TABLE integrity_checks (
    id                CHAR(36)      NOT NULL,
    run_at            DATETIME      NOT NULL,
    finished_at       DATETIME      NULL,
    trigger_source    VARCHAR(16)   NOT NULL DEFAULT 'cron',
    records_checked   INT UNSIGNED  NOT NULL DEFAULT 0,
    mismatches_found  INT UNSIGNED  NOT NULL DEFAULT 0,
    pending_anchors   INT UNSIGNED  NOT NULL DEFAULT 0,
    status            VARCHAR(16)   NOT NULL DEFAULT 'running',
    report_json       LONGTEXT      NULL COMMENT 'record types, keys and field names only; never personal values',
    PRIMARY KEY (id),
    KEY idx_integrity_checks_run (run_at),
    CONSTRAINT chk_integrity_checks_status CHECK (status IN ('running', 'clean', 'pending', 'mismatch', 'error')),
    CONSTRAINT chk_integrity_checks_trigger CHECK (trigger_source IN ('cron', 'manual', 'demo'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
