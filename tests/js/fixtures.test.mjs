// The committed fixtures must be exactly what tests/js/generate-fixtures.mjs produces (expected values
// computed there independently of the code under test: the JCS reference construction, js-sha3 and a
// literal OpenZeppelin processProof port), and must meet the coverage the build order asks for.

import test from 'node:test';
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fixture, fixtureFiles, repoRoot } from './helpers.mjs';

test('committed fixtures are reproducible by the generator', () => {
    const run = spawnSync(process.execPath, [join(repoRoot, 'tests', 'js', 'generate-fixtures.mjs'), '--check'], { encoding: 'utf8' });
    assert.equal(run.status, 0, run.stdout + run.stderr);
});

// Review finding 4: the same manifest check as tests/Unit/Chain/FixtureManifestTest.php, so a deleted
// case or a truncated file fails both suites directly.
test('every fixture file matches manifest.json (sha256 and array lengths), and nothing else is there', () => {
    const manifest = fixture('manifest.json').files;
    const onDisk = [...fixtureFiles('canonical', /\.json$/).map((f) => 'canonical/' + f), ...fixtureFiles('merkle', /\.json$/).map((f) => 'merkle/' + f)].sort();
    assert.deepEqual(Object.keys(manifest).sort(), onDisk);
    for (const [file, entry] of Object.entries(manifest)) {
        const text = readFileSync(join(repoRoot, 'tests', 'fixtures', file), 'utf8').replace(/\r\n/g, '\n');
        assert.equal(createHash('sha256').update(text, 'utf8').digest('hex'), entry.sha256, `${file} is unchanged since it was generated`);
        const data = JSON.parse(text);
        const counts = Object.fromEntries(Object.entries(data).filter(([, v]) => Array.isArray(v)).map(([k, v]) => [k, v.length]));
        assert.deepEqual(counts, entry.counts, `${file} has every case`);
    }
});

test('fixture coverage: 40+ canonical cases, rejections, 8+ Merkle trees, key derivations', () => {
    const accepted = fixture('canonical/generic.json').cases.length + fixture('canonical/records.json').cases.length;
    assert.ok(accepted >= 40, `${accepted} accepted canonical cases`);
    assert.ok(fixture('canonical/reject.json').cases.length >= 20);
    assert.ok(fixtureFiles('merkle', /^tree-.*\.json$/).length >= 8);
    assert.ok(fixture('canonical/keys.json').cases.filter((c) => c.preimage !== undefined).length >= 3);
});

test('fixture case names are unique (PHPUnit keys its data providers by name)', () => {
    for (const file of ['generic', 'records', 'reject', 'keys', 'utf8']) {
        const names = fixture(`canonical/${file}.json`).cases.map((c) => c.name);
        assert.equal(new Set(names).size, names.length, file);
    }
    for (const list of ['cases', 'record_cases']) {
        const names = fixture('merkle/invalid.json')[list].map((c) => c.name);
        assert.equal(new Set(names).size, names.length, 'merkle/invalid ' + list);
    }
});
