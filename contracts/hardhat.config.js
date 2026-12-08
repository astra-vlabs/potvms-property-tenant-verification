/**
 * Hardhat 2 configuration for the POTVMS chain layer (docs/CHAIN-ARCHITECTURE.md §5).
 *
 * Networks:
 *  - hardhat: the in-process test chain. Its chain id is 1337 (not Hardhat's 31337) so the
 *    deploy script's development-chain guard behaves the same in tests as against Ganache.
 *  - ganache: `npx ganache@7.9.2 -d --chain.chainId 1337 --chain.hardfork shanghai`.
 *
 * SECURITY: the only key material in this repository is Ganache's PUBLISHED deterministic
 * mnemonic (docs/CHAIN-ARCHITECTURE.md §10). Every address derived from it is known to the
 * whole internet. It is configured for chain id 1337 only; Hardhat refuses to use a network
 * whose node reports a different chain id, and scripts/deploy.js additionally refuses any
 * chain id other than 1337 unless ALLOW_PRODUCTION_CHAIN=1. Never add a private key or a
 * mnemonic for any other network to this file or anywhere in the repository.
 */
require('@nomicfoundation/hardhat-toolbox');

const path = require('path');

/** Ganache `-d` public test mnemonic: development chain 1337 only. */
const GANACHE_PUBLIC_MNEMONIC = 'myth like bonus scare over problem client lizard pioneer submit female collect';

const DEV_CHAIN_ID = 1337;

module.exports = {
  solidity: {
    version: '0.8.24',
    settings: {
      optimizer: { enabled: true, runs: 200 },
      // Ganache 7.9 supports up to "shanghai" (PUSH0); Cancun opcodes (MCOPY, TSTORE) must not be emitted.
      evmVersion: 'shanghai',
    },
  },
  defaultNetwork: 'hardhat',
  networks: {
    hardhat: {
      chainId: DEV_CHAIN_ID,
      hardfork: 'shanghai',
      accounts: {
        mnemonic: GANACHE_PUBLIC_MNEMONIC,
        path: "m/44'/60'/0'/0",
        count: 12,
      },
    },
    ganache: {
      url: process.env.GANACHE_URL || 'http://127.0.0.1:8545',
      chainId: DEV_CHAIN_ID,
      accounts: {
        mnemonic: GANACHE_PUBLIC_MNEMONIC,
        path: "m/44'/60'/0'/0",
        count: 10,
      },
    },
  },
  gasReporter: {
    enabled: process.env.REPORT_GAS === '1',
    currency: 'USD',
    noColors: true,
    outputFile: process.env.REPORT_GAS_FILE || path.join(__dirname, '..', 'docs', 'evidence', 'contract-gas.txt'),
    showTimeSpent: false,
    excludeContracts: [],
  },
  mocha: {
    timeout: 120000,
  },
};
