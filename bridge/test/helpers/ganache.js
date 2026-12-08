'use strict';

/**
 * In-process Ganache 7.9.2 for the bridge tests, the same chain as `npx ganache@7.9.2 -d
 * --chain.chainId 1337 --chain.hardfork shanghai`, on port 8546 (BRIDGE_TEST_RPC_PORT overrides;
 * 8545 belongs to the demo chain). The keys are Ganache's published deterministic test keys, taken
 * from Ganache at run time, so no private key is written in this repository.
 */

const { ethers } = require('ethers');

const TEST_RPC_PORT = Number(process.env.BRIDGE_TEST_RPC_PORT || 8546);

/** docs/CHAIN-ARCHITECTURE.md §10: the ten demo wallets of `ganache -d`, in index order. */
const DEMO_ADDRESSES = [
  '0x90F8bf6A479f320ead074411a4B0e7944Ea8c9C1',
  '0xFFcf8FDEE72ac11b5c542428B35EEF5769C409f0',
  '0x22d491Bde2303f2f43325b2108D26f1eAbA1e32b',
  '0xE11BA2b4D45Eaed5996Cd0823791E0C93114882d',
  '0xd03ea8624C8C5987235048901fB614fDcA89b117',
  '0x95cED938F7991cd0dFcb48F0a06a40FA1aF46EBC',
  '0x3E5e9111Ae8eB78Fe1CC3bb8915d5D461F3Ef9A9',
  '0x28a8746e75304c0780E011BEd21C72cD78cd535E',
  '0xACa94ef8bD5ffEE41947b4585a84BdA5a3d3DA6E',
  '0x1dF62f291b2E969fB0849d99D9Ce41e2F137006e',
];

let ganacheModule = null;

/**
 * Loads Ganache once, muting its warning that µWS has no binary for this Node version (it then
 * falls back to Node's own HTTP server, which is all the tests need).
 * @returns {typeof import('ganache')}
 */
function loadGanache() {
  if (ganacheModule === null) {
    const saved = { log: console.log, warn: console.warn, error: console.error };
    console.log = () => {};
    console.warn = () => {};
    console.error = () => {};
    try {
      // eslint-disable-next-line global-require
      ganacheModule = require('ganache');
    } finally {
      Object.assign(console, saved);
    }
  }
  return ganacheModule;
}

/**
 * A JSON-RPC provider for test-side calls (no caching, no network auto-detection).
 * @param {string} url
 * @param {number} chainId
 * @returns {import('ethers').JsonRpcProvider}
 */
function testProvider(url, chainId) {
  return new ethers.JsonRpcProvider(url, ethers.Network.from(chainId), { staticNetwork: true, batchMaxCount: 1, cacheTimeout: -1 });
}

/**
 * Starts a Ganache server.
 * @param {{port?: number, chainId?: number}} [options]
 * @returns {Promise<{url: string, port: number, chainId: number, keys: string[], addresses: string[], provider: import('ethers').JsonRpcProvider, rpc: (method: string, params?: Array<*>) => Promise<*>, close: () => Promise<void>}>}
 */
async function startGanache({ port = TEST_RPC_PORT, chainId = 1337 } = {}) {
  const ganache = loadGanache();
  const server = ganache.server({
    wallet: { deterministic: true },
    chain: { chainId, hardfork: 'shanghai' },
    logging: { quiet: true },
  });
  await server.listen(port, '127.0.0.1');
  const initial = server.provider.getInitialAccounts();
  const addresses = Object.keys(initial).map((a) => ethers.getAddress(a));
  const keys = Object.values(initial).map((a) => a.secretKey);
  const url = `http://127.0.0.1:${port}`;
  const provider = testProvider(url, chainId);
  let closed = false;
  return {
    url,
    port,
    chainId,
    keys,
    addresses,
    provider,
    rpc: (method, params = []) => provider.send(method, params),
    close: async () => {
      if (closed) {
        return;
      }
      closed = true;
      provider.destroy();
      await server.close();
    },
  };
}

module.exports = { DEMO_ADDRESSES, TEST_RPC_PORT, loadGanache, startGanache, testProvider };
