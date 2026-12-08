-- Demo wallet mapping (docs/CHAIN-ARCHITECTURE.md §10): which Ganache `-d` account each demo POTVMS
-- account uses, and the POTVMSRegistry.Role it holds on chain.
--
-- These are Ganache's PUBLISHED deterministic test accounts (mnemonic "myth like bonus scare over problem
-- client lizard pioneer submit female collect", HD path m/44'/60'/0'/0/{index}). Every address and key is
-- known to the whole internet and holds no value: they are for the development chain (id 1337) only and
-- must never be bound in a production configuration. No private key is stored anywhere in this repository.
--
-- This file is DATA: one SELECT that returns the mapping, the single source of truth read by
-- database/seeds/90_chain.php (which binds the accounts in chain_accounts, source 'demo_seed'),
-- bin/chain-seed-plan.php and the "Demo wallets" panel (ChainAccountRepository::demoWalletMapping()).
-- Run it on its own to print the mapping:  mysql potvms < database/seeds/chain_accounts.sql
--
-- chain_role: 1 PLATFORM_ADMIN, 3 COUNCIL, 4 LANDLORD, 5 TENANT, 6 INSTITUTION, 7 ZRP_OFFICER,
-- 8 ZRP_SUPERVISOR, 9 AUDITOR (contracts/REASON-CODES.md). Addresses are lowercase, as chain_accounts stores them.
SELECT m.account_index, m.identifier, m.address, m.chain_role, m.label
  FROM (
            SELECT 0 AS account_index, 'admin@potvms.test' AS identifier,
                   '0x90f8bf6a479f320ead074411a4b0e7944ea8c9c1' AS address, 1 AS chain_role,
                   'Platform admin (deployer, registry owner, system issuer)' AS label
  UNION ALL SELECT 1, 'council@hararecity.test', '0xffcf8fdee72ac11b5c542428b35eef5769c409f0', 3,
                   'Council endorser (Harare City Council)'
  UNION ALL SELECT 2, 'landlord@kopje.test', '0x22d491bde2303f2f43325b2108d26f1eaba1e32b', 4,
                   'Landlord A (Kopje Property Managers)'
  UNION ALL SELECT 3, 'chipo.landlord@potvms.test', '0xe11ba2b4d45eaed5996cd0823791e0c93114882d', 4,
                   'Landlord B (Chipo Mutasa, individual landlord)'
  UNION ALL SELECT 4, 'tendai@potvms.test', '0xd03ea8624c8c5987235048901fb614fdca89b117', 5,
                   'Tenant A'
  UNION ALL SELECT 5, 'farai.mazarura@inbox.test', '0x95ced938f7991cd0dfcb48f0a06a40fa1af46ebc', 5,
                   'Tenant B'
  UNION ALL SELECT 6, 'verifier@cbz.test', '0x3e5e9111ae8eb78fe1cc3bb8915d5d461f3ef9a9', 6,
                   'Institution verifier (CBZ Bank, level 2)'
  UNION ALL SELECT 7, 'officer@zrp.test', '0x28a8746e75304c0780e011bed21c72cd78cd535e', 7,
                   'ZRP officer'
  UNION ALL SELECT 8, 'supervisor@zrp.test', '0xaca94ef8bd5ffee41947b4585a84bda5a3d3da6e', 8,
                   'ZRP supervisor'
  UNION ALL SELECT 9, 'auditor@oversight.test', '0x1df62f291b2e969fb0849d99d9ce41e2f137006e', 9,
                   'Auditor (oversight, read-only)'
       ) m
 ORDER BY m.account_index;
