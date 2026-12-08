-- Chain layer, fixes from the second security review (docs/CHAIN-ARCHITECTURE.md §18). MySQL 8.0 / MariaDB 10.4.
--
-- chain_secrets: installation secrets of the chain layer, encrypted with APP_KEY (Crypto; bin/rotate-keys.php
-- re-encrypts them like every *_encrypted column, the value itself never changes). One today: 'stand_hash', the
-- secret that blinds the stand hash put on chain (ChainKeys::blindedStandHash), so a stand number cannot be
-- recovered from public chain data by trying stands, nor tested for registration. Created once, on first use
-- (StandHasher), and never on chain, in a log or in an audit context.
CREATE TABLE chain_secrets (
    id                CHAR(36)     NOT NULL,
    name              VARCHAR(32)  NOT NULL,
    secret_encrypted  TEXT         NOT NULL COMMENT '32 random bytes as 64 lowercase hex, AES-256-GCM',
    created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_chain_secrets_name (name),
    CONSTRAINT chk_chain_secrets_name CHECK (name IN ('stand_hash'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A wallet-binding challenge is issued for one address, and only a binding of that address may use it
-- (WalletBindingService; review: a challenge could be signed for any wallet). NULL on challenges issued before.
ALTER TABLE chain_binding_nonces
    ADD COLUMN address CHAR(42) NULL COMMENT 'the wallet (lowercase 0x address) the challenge was issued for' AFTER nonce;
