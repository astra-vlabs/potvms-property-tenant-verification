#!/usr/bin/env node
'use strict';

/**
 * POTVMS event indexer (Path C). Usage:
 *
 *   node src/index.js              follow the chain head until Ctrl+C / SIGTERM
 *   node src/index.js --once       index up to the head (minus confirmations), settle anchors, exit
 *   node src/index.js --status     print chain_state and the lag as JSON, exit
 *   node src/index.js --env=PATH   read PATH instead of indexer/.env
 *
 * Exit codes: 0 done; 1 failed (node or database unreachable, or another error); 2 refused by
 * configuration (bad variable, or a chain other than 1337 without ALLOW_PRODUCTION_CHAIN=1);
 * 3 (--once) the node's chain has no matching deployment.json yet (redeploy the contracts).
 */

const { ConfigError, buildConfig, loadEnv } = require('./config');
const { Indexer } = require('./indexer');
const { createLogger } = require('./log');

const USAGE = 'Usage: node src/index.js [--once | --status] [--env=PATH]';

function parseArgs(argv) {
  const args = { once: false, status: false, envFile: null, help: false };
  for (let i = 0; i < argv.length; i += 1) {
    const arg = argv[i];
    if (arg === '--once') {
      args.once = true;
    } else if (arg === '--status') {
      args.status = true;
    } else if (arg === '--help' || arg === '-h') {
      args.help = true;
    } else if (arg.startsWith('--env=')) {
      args.envFile = arg.slice('--env='.length);
    } else if (arg === '--env' && argv[i + 1]) {
      args.envFile = argv[i + 1];
      i += 1;
    } else {
      throw new ConfigError(`Unknown argument "${arg}". ${USAGE}`);
    }
  }
  if (args.once && args.status) {
    throw new ConfigError(`--once and --status cannot be combined. ${USAGE}`);
  }
  return args;
}

async function main(argv = process.argv.slice(2)) {
  let args;
  let config;
  try {
    args = parseArgs(argv);
    if (args.help) {
      process.stdout.write(`${USAGE}\n`);
      return 0;
    }
    const { vars, envFile, fileFound } = loadEnv({ envFile: args.envFile || undefined });
    config = buildConfig(vars);
    if (!fileFound) {
      createLogger({ level: config.logLevel }).warn(`no env file at ${envFile}; using the environment and defaults`);
    }
  } catch (error) {
    process.stderr.write(`indexer: ${error.message}\n`);
    return 2;
  }

  const logger = createLogger({ level: config.logLevel });
  const indexer = new Indexer({ config, logger });

  try {
    if (args.status) {
      const status = await indexer.status();
      process.stdout.write(`${JSON.stringify(status, null, 2)}\n`);
      return 0;
    }
    if (args.once) {
      const result = await indexer.runOnce();
      if (!result.ok) {
        logger.warn('nothing indexed: the node\'s chain has no matching deployment.json', { reason: result.reason });
        return 3;
      }
      const status = await indexer.status();
      logger.info('caught up', { lastIndexedBlock: status.lastIndexedBlock, head: status.headBlock, lag: status.lag, events: status.events });
      return 0;
    }

    const stop = () => indexer.stop();
    process.once('SIGINT', stop);
    process.once('SIGTERM', stop);
    await indexer.run();
    return 0;
  } catch (error) {
    if (error instanceof ConfigError) {
      logger.error(error.message);
      return 2;
    }
    logger.error('indexer failed', { error: error.message });
    return 1;
  } finally {
    await indexer.close();
  }
}

if (require.main === module) {
  main().then((code) => {
    process.exitCode = code;
  });
}

module.exports = { main, parseArgs };
