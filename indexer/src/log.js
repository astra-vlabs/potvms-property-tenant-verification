'use strict';

/**
 * A small levelled logger. Lines go to stderr as
 *   2026-09-26T08:00:00.000Z indexer INFO message {"key":"value"}
 *
 * Nothing the indexer logs is personal: the chain holds only keys, commitments, codes and
 * addresses (docs/CHAIN-ARCHITECTURE.md §1), and the indexer never reads a domain table.
 */

const LEVELS = { debug: 10, info: 20, warn: 30, error: 40, silent: 100 };

/**
 * @param {{ level?: string, name?: string, write?: (line: string) => void }} [options]
 */
function createLogger(options = {}) {
  const threshold = LEVELS[options.level || 'info'] ?? LEVELS.info;
  const name = options.name || 'indexer';
  const write = options.write || ((line) => process.stderr.write(`${line}\n`));

  const emit = (level, message, fields) => {
    if (LEVELS[level] < threshold) {
      return;
    }
    let line = `${new Date().toISOString()} ${name} ${level.toUpperCase()} ${message}`;
    if (fields && Object.keys(fields).length > 0) {
      line += ` ${JSON.stringify(fields)}`;
    }
    write(line);
  };

  return {
    debug: (message, fields) => emit('debug', message, fields),
    info: (message, fields) => emit('info', message, fields),
    warn: (message, fields) => emit('warn', message, fields),
    error: (message, fields) => emit('error', message, fields),
  };
}

/** A logger that records lines in memory (tests). */
function createMemoryLogger() {
  const lines = [];
  const logger = createLogger({ level: 'debug', write: (line) => lines.push(line) });
  logger.lines = lines;
  return logger;
}

module.exports = { LEVELS, createLogger, createMemoryLogger };
