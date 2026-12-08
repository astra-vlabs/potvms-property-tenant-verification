-- Chain module: fixes from the stage 3-4 review (docs/CHAIN-ARCHITECTURE.md §15). MySQL 8.0 / MariaDB 10.4.

-- chain_state gains two things the indexer writes:
--  * last_indexed_hash: the hash of the cursor block. A fresh indexer process compares it with the node's
--    block at that height, so a rewind under the same genesis (evm_revert, a reorg) is noticed even when
--    the rewound blocks held no events.
--  * rpc_ok_at / rpc_error_since: the last successful node probe and the start of the current outage.
--    The heartbeat alone cannot tell "indexer alive, chain down" from "caught up": while the node is
--    unreachable the head is not updated, so head - cursor would read 0. PHP reports the lag as unknown
--    whenever the last successful probe is not recent.
ALTER TABLE chain_state
    ADD COLUMN last_indexed_hash CHAR(66) NULL AFTER last_indexed_block,
    ADD COLUMN rpc_ok_at DATETIME NULL AFTER indexer_heartbeat_at,
    ADD COLUMN rpc_error_since DATETIME NULL AFTER rpc_ok_at;

-- When the indexer last looked at a submitted anchor it could not settle yet (not mined, or not yet
-- indexed). Settlement takes anchors whose transaction already has indexed events first, then rotates
-- through the rest by this column, so a pile of unknown transaction hashes never blocks newer anchors.
ALTER TABLE chain_anchors
    ADD COLUMN last_checked_at DATETIME NULL AFTER submitted_at,
    ADD KEY idx_chain_anchors_checked (status, last_checked_at);
