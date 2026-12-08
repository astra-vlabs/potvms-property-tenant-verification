'use strict';

/**
 * MySQL / MariaDB access (mysql2). Every value is a bound parameter; nothing is interpolated into
 * SQL. Each pooled connection sets the session time zone PHP's Database uses (+02:00, Africa/Harare)
 * so NOW() and stored DATETIMEs mean the same thing to PHP and to the indexer.
 */

const mysql = require('mysql2/promise');

class DatabaseUnavailableError extends Error {
  constructor(message, cause) {
    super(message);
    this.name = 'DatabaseUnavailableError';
    if (cause) {
      this.cause = cause;
    }
  }
}

/** Error codes that mean "the server is not reachable / the connection died", not "bad SQL". */
const CONNECTION_CODES = new Set([
  'ECONNREFUSED',
  'ECONNRESET',
  'ETIMEDOUT',
  'EPIPE',
  'ENOTFOUND',
  'EHOSTUNREACH',
  'ENETUNREACH',
  'EAI_AGAIN',
  'PROTOCOL_CONNECTION_LOST',
  'PROTOCOL_SEQUENCE_TIMEOUT',
  'ER_CON_COUNT_ERROR',
  'ER_SERVER_SHUTDOWN',
  'CR_SERVER_GONE_ERROR',
  'CR_SERVER_LOST',
  'CR_CONNECTION_ERROR',
  'CR_CONN_HOST_ERROR',
]);

function isConnectionError(error) {
  if (!error) {
    return false;
  }
  if (error instanceof DatabaseUnavailableError) {
    return true;
  }
  if (error.fatal === true) {
    return true;
  }
  if (CONNECTION_CODES.has(error.code)) {
    return true;
  }
  return /connection|closed state|socket/i.test(String(error.message)) && !error.sqlState;
}

/**
 * @param {{ host: string, port: number, database: string, user: string, password: string, timeZone: string }} config
 */
function createPool(config) {
  const pool = mysql.createPool({
    host: config.host,
    port: config.port,
    user: config.user,
    password: config.password,
    database: config.database,
    charset: 'utf8mb4',
    connectionLimit: 4,
    waitForConnections: true,
    queueLimit: 0,
    connectTimeout: 5000,
    supportBigNumbers: true,
    bigNumberStrings: true,
    dateStrings: true,
    enableKeepAlive: true,
    multipleStatements: false,
    // Report rows actually changed, not rows matched: an INSERT ... ON DUPLICATE KEY UPDATE that
    // meets an identical row then counts 0, so "inserted" counts are exact.
    flags: ['-FOUND_ROWS'],
  });
  pool.pool.on('connection', (connection) => {
    connection.query('SET time_zone = ?', [config.timeZone], () => {});
  });
  return pool;
}

/**
 * Runs fn(conn) inside a transaction on one pooled connection. A connection that died is destroyed
 * rather than returned to the pool.
 * @template T
 * @param {import('mysql2/promise').Pool} pool
 * @param {(conn: import('mysql2/promise').PoolConnection) => Promise<T>} fn
 * @returns {Promise<T>}
 */
async function withTransaction(pool, fn) {
  let conn;
  try {
    conn = await pool.getConnection();
  } catch (error) {
    throw new DatabaseUnavailableError(`database unreachable: ${error.code || error.message}`, error);
  }
  let broken = false;
  try {
    await conn.beginTransaction();
    const result = await fn(conn);
    await conn.commit();
    return result;
  } catch (error) {
    broken = isConnectionError(error);
    if (!broken) {
      try {
        await conn.rollback();
      } catch (rollbackError) {
        broken = true;
      }
    }
    throw error;
  } finally {
    if (broken) {
      conn.destroy();
    } else {
      conn.release();
    }
  }
}

/**
 * Runs one statement on the pool and returns its rows (SELECT) or result header (writes).
 * @param {import('mysql2/promise').Pool | import('mysql2/promise').PoolConnection} db
 * @param {string} sql
 * @param {unknown[]} [params]
 */
async function run(db, sql, params = []) {
  const [result] = await db.query(sql, params);
  return result;
}

module.exports = {
  DatabaseUnavailableError,
  createPool,
  isConnectionError,
  run,
  withTransaction,
};
