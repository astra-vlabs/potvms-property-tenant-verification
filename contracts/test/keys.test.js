const fs = require('fs');
const path = require('path');
const { expect } = require('chai');
const { ethers } = require('hardhat');
const {
  certificateKey, harareMidnight, institutionKey, normaliseStand, propertyKey, recordKey, spaceKey, standHash, tenancyKey,
  zrpRequestKey,
} = require('./helpers');

const KEYS_FIXTURE = path.join(__dirname, '..', '..', 'tests', 'fixtures', 'canonical', 'keys.json');

/**
 * The contracts only ever see 32-byte keys and unix times. These checks tie the test helpers (and so
 * every contract test) to the shared RCS-1 fixtures that the PHP and JS serialisers are held to.
 */
describe('Keys and on-chain times agree with tests/fixtures/canonical/keys.json', () => {
  const fixture = fs.existsSync(KEYS_FIXTURE) ? JSON.parse(fs.readFileSync(KEYS_FIXTURE, 'utf8')) : { cases: [] };
  const ok = (fn) => fixture.cases.filter((c) => c.fn === fn && c.error === undefined);

  it('the fixture file is present', () => {
    expect(fixture.cases.length).to.be.greaterThan(0);
  });

  it('every key preimage hashes to the expected key (keccak256 of UTF-8, §2 C1, C2, C4, C5)', () => {
    const hashed = fixture.cases.filter((c) => c.preimage !== undefined && c.error === undefined);
    expect(hashed.length).to.be.greaterThan(0);
    for (const c of hashed) {
      expect(ethers.keccak256(ethers.toUtf8Bytes(c.preimage)), c.name).to.equal(c.expected);
    }
  });

  it('the helper key functions match', () => {
    const helpers = {
      certificateKey: (token) => certificateKey(token),
      propertyKey: (id) => propertyKey(id),
      tenancyKey: (id) => tenancyKey(id),
      zrpRequestKey: (id) => zrpRequestKey(id),
      institutionKey: (id) => institutionKey(id),
      recordKey: (type, id) => recordKey(type, id),
      spaceKey: (propertyId, unitId) => spaceKey(propertyId, unitId),
    };
    for (const [fn, impl] of Object.entries(helpers)) {
      for (const c of ok(fn)) {
        expect(impl(...c.args), c.name).to.equal(c.expected);
      }
    }
  });

  it('the stand hash and normalisation match for ASCII input', () => {
    for (const c of ok('standHash').filter((x) => /^[\x20-\x7e\t\n\r]*$/.test(x.args[0]))) {
      expect(standHash(c.args[0]), c.name).to.equal(c.expected);
    }
    for (const c of ok('normaliseStand').filter((x) => /^[\x20-\x7e\t\n\r]*$/.test(x.args[0]))) {
      expect(normaliseStand(c.args[0]), c.name).to.equal(c.expected);
    }
  });

  it('a DATE on chain is 00:00 Africa/Harare, which the tests use for tenancy dates (§4)', () => {
    const cases = ok('dateToChain').filter((c) => c.args[0] !== null && typeof c.expected === 'number');
    expect(cases.length).to.be.greaterThan(0);
    for (const c of cases) {
      expect(harareMidnight(c.expected), c.name).to.equal(c.expected);
      expect(harareMidnight(c.expected + 86399), c.name).to.equal(c.expected);
    }
  });

  it('scope masks use the contract bits 1, 2 and 4', () => {
    for (const c of ok('scopeMask')) {
      expect(c.expected & ~7, c.name).to.equal(0);
      expect(c.expected, c.name).to.be.greaterThan(0);
    }
  });
});
