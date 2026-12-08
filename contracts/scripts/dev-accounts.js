/**
 * The Ganache `-d` development accounts (docs/CHAIN-ARCHITECTURE.md §10), derived from the PUBLISHED
 * Ganache mnemonic along m/44'/60'/0'/0/{index}.
 *
 * SECURITY: every key derived here is known to the whole internet and holds no value. They exist for the
 * development chain (id 1337) only; nothing in this module returns a key for any other chain, and the
 * repository never contains a private key (the mnemonic below is Ganache's published test phrase, the
 * same one hardhat.config.js uses).
 *
 *   node contracts/scripts/dev-accounts.js                 list the ten demo addresses
 *   node contracts/scripts/dev-accounts.js --private-key=0 print account 0's key (bin/chain-env.php writes it
 *                                                          to the git-ignored bridge/.env as BRIDGE_SIGNER_KEY)
 */
const { ethers } = require('ethers');

/** Ganache `-d` public test mnemonic: development chain 1337 only. */
const GANACHE_PUBLIC_MNEMONIC = 'myth like bonus scare over problem client lizard pioneer submit female collect';

/** HD path of the account list; account i is this path plus "/i". */
const DEV_HD_PATH = "m/44'/60'/0'/0";

const DEV_CHAIN_ID = 1337n;

/**
 * The first `count` development wallets (HDNodeWallet), optionally connected to a provider.
 * @param {number} [count]
 * @param {import('ethers').Provider|null} [provider]
 * @returns {import('ethers').HDNodeWallet[]}
 */
function devWallets(count = 10, provider = null) {
  const root = ethers.HDNodeWallet.fromPhrase(GANACHE_PUBLIC_MNEMONIC, undefined, DEV_HD_PATH);
  const wallets = [];
  for (let i = 0; i < count; i += 1) {
    const wallet = root.deriveChild(i);
    wallets.push(provider ? wallet.connect(provider) : wallet);
  }
  return wallets;
}

function main() {
  const arg = process.argv.find((a) => a.startsWith('--private-key='));
  if (arg) {
    const index = Number(arg.slice('--private-key='.length));
    if (!Number.isInteger(index) || index < 0 || index > 9) {
      console.error('--private-key takes a development account index 0-9');
      process.exitCode = 1;
      return;
    }
    // Public Ganache test key (chain 1337 only); printed for bin/chain-env.php, never stored in the repository.
    process.stdout.write(`${devWallets(index + 1)[index].privateKey}\n`);
    return;
  }
  devWallets(10).forEach((w, i) => console.log(`${i}  ${w.address}`));
}

if (require.main === module) {
  main();
}

module.exports = { DEV_CHAIN_ID, DEV_HD_PATH, GANACHE_PUBLIC_MNEMONIC, devWallets };
