'use strict';

/**
 * The indexer tests' private MySQL database (potvms_test_indexer by default), created and migrated
 * by the PHP migration runner:
 *
 *   DB_TEST_NAME=potvms_test_indexer APP_ENV=testing php database/migrate.php --create-database
 *
 * If the chain tables are missing, the helper runs that command itself (php must be on PATH).
 * Connection settings: INDEXER_TEST_DB_HOST / _PORT / _USER / _PASSWORD / _NAME (XAMPP defaults).
 * The helper only ever clears the chain tables, and refuses any database not named potvms_test*.
 */

const { spawnSync } = require('child_process');
const path = require('path');
const mysql = require('mysql2/promise');
const { randomUUID } = require('crypto');

const REPO_ROOT = path.resolve(__dirname, '..', '..', '..');

const TEST_DB = {
  host: process.env.INDEXER_TEST_DB_HOST || '127.0.0.1',
  port: Number(process.env.INDEXER_TEST_DB_PORT || 3306),
  user: process.env.INDEXER_TEST_DB_USER || 'root',
  password: process.env.INDEXER_TEST_DB_PASSWORD || '',
  database: process.env.INDEXER_TEST_DB_NAME || 'potvms_test_indexer',
  timeZone: '+02:00',
};

if (!/^potvms_test/.test(TEST_DB.database)) {
  throw new Error(`Refusing to run the indexer tests against "${TEST_DB.database}": the name must start with potvms_test.`);
}

async function tablesPresent(pool) {
  const [rows] = await pool.query(
    "SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = ? AND table_name IN ('chain_state', 'chain_events', 'chain_anchors', 'chain_accounts')",
    [TEST_DB.database],
  );
  // Migration 172 (the review fixes) added these columns: an older test database is migrated again.
  const [columns] = await pool.query(
    "SELECT COUNT(*) AS n FROM information_schema.columns WHERE table_schema = ? AND ((table_name = 'chain_state' AND column_name IN ('last_indexed_hash', 'rpc_ok_at', 'rpc_error_since')) OR (table_name = 'chain_anchors' AND column_name = 'last_checked_at'))",
    [TEST_DB.database],
  );
  return Number(rows[0].n) === 4 && Number(columns[0].n) === 4;
}

function migrate() {
  const result = spawnSync('php', ['database/migrate.php', '--create-database'], {
    cwd: REPO_ROOT,
    env: { ...process.env, DB_TEST_NAME: TEST_DB.database, APP_ENV: 'testing' },
    encoding: 'utf8',
  });
  if (result.status !== 0) {
    throw new Error(`Could not migrate ${TEST_DB.database}: ${result.error ? result.error.message : result.stderr || result.stdout}\n`
      + `Run: DB_TEST_NAME=${TEST_DB.database} APP_ENV=testing php database/migrate.php --create-database`);
  }
}

/** A pool on the test database (migrated on first use). */
async function openTestPool() {
  let pool = mysql.createPool({
    host: TEST_DB.host,
    port: TEST_DB.port,
    user: TEST_DB.user,
    password: TEST_DB.password,
    database: TEST_DB.database,
    charset: 'utf8mb4',
    connectionLimit: 4,
    supportBigNumbers: true,
    bigNumberStrings: true,
    dateStrings: true,
  });
  let present = false;
  try {
    present = await tablesPresent(pool);
  } catch (error) {
    if (error.code !== 'ER_BAD_DB_ERROR') {
      throw error;
    }
  }
  if (!present) {
    await pool.end();
    migrate();
    pool = mysql.createPool({
      host: TEST_DB.host, port: TEST_DB.port, user: TEST_DB.user, password: TEST_DB.password, database: TEST_DB.database, supportBigNumbers: true, bigNumberStrings: true, dateStrings: true,
    });
  }
  pool.pool.on('connection', (conn) => conn.query("SET time_zone = '+02:00'", () => {}));
  return pool;
}

/** Empties the tables the indexer owns or reads (test database only). */
async function resetChainTables(pool) {
  await pool.query('DELETE FROM chain_events');
  await pool.query('DELETE FROM chain_anchors');
  await pool.query('DELETE FROM chain_state');
}

async function state(pool) {
  const [rows] = await pool.query('SELECT * FROM chain_state WHERE id = 1');
  return rows[0] || null;
}

async function events(pool) {
  const [rows] = await pool.query('SELECT * FROM chain_events ORDER BY block_number, log_index');
  return rows;
}

async function anchor(pool, id) {
  const [rows] = await pool.query('SELECT * FROM chain_anchors WHERE id = ?', [id]);
  return rows[0] || null;
}

/**
 * Inserts a chain_anchors row in 'submitted' state (what PHP does after a bridge call or a
 * MetaMask post-back). Fields not given get sensible defaults.
 */
async function insertAnchor(pool, fields) {
  const row = {
    id: randomUUID(),
    record_type: 'certificate',
    record_id: randomUUID(),
    action: 'issue',
    record_key: `0x${'00'.repeat(32)}`,
    content_hash: null,
    signing_path: 'B',
    contract_name: 'CertificateRegistry',
    function_name: 'issueCertificate',
    calldata: null,
    expected_digest: null,
    signer_address: null,
    actor_user_id: null,
    tx_hash: null,
    status: 'submitted',
    attempts: 1,
    ...fields,
  };
  const submittedAgo = fields.submitted_seconds_ago || 0;
  delete row.submitted_seconds_ago;
  const columns = Object.keys(row);
  await pool.query(
    `INSERT INTO chain_anchors (${columns.join(', ')}, submitted_at) VALUES (${columns.map(() => '?').join(', ')}, NOW() - INTERVAL ? SECOND)`,
    [...columns.map((c) => row[c]), submittedAgo],
  );
  return row.id;
}

const TEST_USER_ID = '0b1d7e57-0000-4000-8000-00000000000a';

/**
 * Binds `address` to a fixture tenant user in the TEST database (chain_accounts has a foreign key
 * on users). Only the tests write these rows; the indexer only reads chain_accounts.
 */
async function bindTestWallet(pool, address) {
  await pool.query(
    "INSERT INTO users (id, identifier, display_name, password_hash, role) VALUES (?, 'indexer-test@probe.invalid', 'Indexer test', 'x', 'tenant') "
      + 'ON DUPLICATE KEY UPDATE id = id',
    [TEST_USER_ID],
  );
  await pool.query('DELETE FROM chain_accounts WHERE user_id = ?', [TEST_USER_ID]);
  await pool.query(
    "INSERT INTO chain_accounts (id, user_id, address, source, binding_message, verified_at) VALUES (?, ?, ?, 'demo_seed', 'indexer-test', NOW())",
    [randomUUID(), TEST_USER_ID, address.toLowerCase()],
  );
  return TEST_USER_ID;
}

async function removeTestWallet(pool) {
  await pool.query('DELETE FROM chain_accounts WHERE user_id = ?', [TEST_USER_ID]);
  await pool.query('DELETE FROM users WHERE id = ?', [TEST_USER_ID]);
}

module.exports = {
  REPO_ROOT,
  TEST_DB,
  anchor,
  bindTestWallet,
  removeTestWallet,
  events,
  insertAnchor,
  openTestPool,
  resetChainTables,
  state,
};
