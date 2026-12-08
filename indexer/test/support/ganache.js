'use strict';

/**
 * Starts and stops a private Ganache for the indexer tests (port 8547 by default, so the seed
 * (8545) and bridge (8546) chains are never touched). The pinned devDependency ganache@7.9.2 is
 * run directly with node (no npx shim), so killing the child really stops the chain.
 *
 *   npx ganache@7.9.2 -d --chain.chainId 1337 --chain.hardfork shanghai --server.port 8547
 */

const { spawn } = require('child_process');
const net = require('net');
const path = require('path');

const DEFAULT_PORT = Number(process.env.INDEXER_TEST_GANACHE_PORT || 8547);

function ganacheCli() {
  return require.resolve('ganache/dist/node/cli.js', { paths: [path.join(__dirname, '..', '..')] });
}

function portInUse(port) {
  return new Promise((resolve) => {
    const socket = net.connect({ port, host: '127.0.0.1' });
    socket.once('connect', () => {
      socket.destroy();
      resolve(true);
    });
    socket.once('error', () => resolve(false));
  });
}

async function rpc(url, method, params = []) {
  const response = await fetch(url, {
    method: 'POST',
    headers: { 'content-type': 'application/json' },
    body: JSON.stringify({ jsonrpc: '2.0', id: 1, method, params }),
    signal: AbortSignal.timeout(2000),
  });
  const body = await response.json();
  if (body.error) {
    throw new Error(`${method}: ${body.error.message}`);
  }
  return body.result;
}

const running = new Set();
process.on('exit', () => {
  for (const child of running) {
    try {
      child.kill();
    } catch (error) {
      // already gone
    }
  }
});

/**
 * @param {{ port?: number, args?: string[] }} [options]
 * @returns {Promise<{ url: string, port: number, stop: () => Promise<void>, rpc: (m: string, p?: unknown[]) => Promise<any> }>}
 */
async function startGanache(options = {}) {
  const port = options.port || DEFAULT_PORT;
  if (await portInUse(port)) {
    throw new Error(`Port ${port} is already in use: stop the process listening there (a stray Ganache?) before running the indexer tests.`);
  }
  const args = [
    ganacheCli(),
    '-d',
    '--chain.chainId', '1337',
    '--chain.hardfork', 'shanghai',
    '--server.host', '127.0.0.1',
    '--server.port', String(port),
    '--logging.quiet',
    ...(options.args || []),
  ];
  const child = spawn(process.execPath, args, { stdio: ['ignore', 'ignore', 'pipe'], windowsHide: true });
  running.add(child);
  let stderr = '';
  child.stderr.on('data', (d) => {
    stderr += d.toString();
  });
  const exited = new Promise((resolve) => child.once('exit', resolve));
  const url = `http://127.0.0.1:${port}`;

  const deadline = Date.now() + 30000;
  for (;;) {
    if (child.exitCode !== null) {
      running.delete(child);
      throw new Error(`Ganache exited early (${child.exitCode}): ${stderr}`);
    }
    try {
      // eslint-disable-next-line no-await-in-loop
      await rpc(url, 'eth_blockNumber');
      break;
    } catch (error) {
      if (Date.now() > deadline) {
        child.kill();
        running.delete(child);
        throw new Error(`Ganache did not answer on ${url}: ${stderr}`);
      }
      // eslint-disable-next-line no-await-in-loop
      await new Promise((r) => setTimeout(r, 150));
    }
  }

  return {
    url,
    port,
    rpc: (method, params) => rpc(url, method, params),
    async stop() {
      if (child.exitCode === null) {
        child.kill();
        await exited;
      }
      running.delete(child);
      // Wait until the port is released so a restart can bind it again.
      for (let i = 0; i < 100 && (await portInUse(port)); i += 1) {
        // eslint-disable-next-line no-await-in-loop
        await new Promise((r) => setTimeout(r, 100));
      }
    },
  };
}

module.exports = { DEFAULT_PORT, portInUse, startGanache };
