'use strict';

/**
 * Docker healthcheck of the ganache service (docker/chain.Dockerfile): the guard answers eth_chainId as chain 1337
 * (0x539) on 127.0.0.1:8545, asked as a local program asks (no Origin header). Exit 0 healthy, 1 not.
 */

const http = require('http');

const body = JSON.stringify({ jsonrpc: '2.0', id: 1, method: 'eth_chainId', params: [] });
const req = http.request({
  host: '127.0.0.1',
  port: Number(process.env.GUARD_PORT || 8545),
  method: 'POST',
  path: '/',
  timeout: 4000,
  headers: { 'content-type': 'application/json', 'content-length': Buffer.byteLength(body) },
}, (res) => {
  let data = '';
  res.setEncoding('utf8');
  res.on('data', (chunk) => {
    data += chunk;
  });
  res.on('end', () => {
    try {
      process.exit(res.statusCode === 200 && JSON.parse(data).result === '0x539' ? 0 : 1);
    } catch {
      process.exit(1);
    }
  });
});
req.on('timeout', () => req.destroy());
req.on('error', () => process.exit(1));
req.end(body);
