<?php

declare(strict_types=1);

namespace Tests\Feature\KeyRotation;

use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\Uuid;
use App\Repositories\CertificateRepository;
use App\Repositories\InvestigativeAccessRepository;
use App\Repositories\TenancyRepository;
use App\Repositories\TenantProfileRepository;
use App\Services\DeferredActions;
use App\Services\KeyRotationService;
use App\Services\Mailer;
use Tests\Support\AccountsFactory;
use Tests\Support\CertificateFactory;
use Tests\Support\FeatureTestCase;
use Tests\Support\TenancyFactory;
use Tests\Support\ZrpFactory;

/**
 * FR12 / POTVMS.md §5.15 "Encryption key backup and rotation procedure", §12.1 "key rotation
 * plan" (open item "a tool to rotate encryption keys"): App\Services\KeyRotationService, the
 * engine of bin/rotate-keys.php, run inside the test's rolled-back transaction.
 *
 * - A key rotation re-encrypts every *_encrypted value of every table (legacy v1 values too):
 *   afterwards the old key alone reads nothing and the new key alone reads everything.
 * - A pepper rotation recomputes every lookup hash from its encrypted source with the right
 *   Hasher kind, so national ID, passport, certificate token, docket, invitation and ZRP
 *   subject lookups match with the new pepper and not the old one — and identity-conflict
 *   claims (claimed_identity_hash, by claimed_identity_kind) too. Queued mail (mail_outbox) and
 *   deferred action payloads (deferred_actions) are re-encrypted by the generic *_encrypted walk.
 * - Secrets stored only as a pepper hash are invalidated (reset and verification links,
 *   consent codes, rate-limit counters); a key-only rotation leaves them alone.
 * - Legacy hashes (no encrypted source) block a pepper rotation unless allowed.
 * - A dry run writes nothing; an undecryptable value aborts the whole rotation.
 * - Audited as security.key_rotation with key/pepper ids and counts, never secrets.
 */
final class KeyRotationServiceTest extends FeatureTestCase
{
    use RotatesKeys;

    /** @var array<string, list<string>> legacy hashes already committed in the shared test database */
    private array $sharedLegacy = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sharedLegacy = $this->rotationService()->legacyHashes();
    }

    /**
     * A pepper rotation without allowLegacy needs a database without legacy hashes; rows other
     * test runs committed to the shared test database are outside this test's control.
     */
    private function requireNoSharedLegacyHashes(): void
    {
        if ($this->sharedLegacy !== []) {
            $this->markTestSkipped('The shared test database holds committed legacy hashes: ' . implode(', ', array_keys($this->sharedLegacy)));
        }
    }

    /**
     * Every *_encrypted column of the database.
     *
     * @return list<array{table: string, column: string}>
     */
    private function encryptedColumns(): array
    {
        $columns = $this->db->fetchAll(
            'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME LIKE ? ORDER BY 1, 2',
            ['%\_encrypted'],
        );

        return array_map(static fn (array $c): array => ['table' => (string) $c['t'], 'column' => (string) $c['c']], $columns);
    }

    /**
     * Number of non-null values in each *_encrypted column ("table.column" => count), optionally
     * only those NOT stored under $prefix (a keyring's currentPrefix()).
     *
     * @return array<string, int>
     */
    private function encryptedCounts(?string $notUnderPrefix = null): array
    {
        $counts = [];
        foreach ($this->encryptedColumns() as ['table' => $table, 'column' => $column]) {
            $sql = sprintf('SELECT COUNT(*) FROM `%s` WHERE `%s` IS NOT NULL', $table, $column);
            $params = [];
            if ($notUnderPrefix !== null) {
                $sql .= sprintf(' AND `%s` NOT LIKE ?', $column);
                $params[] = addcslashes($notUnderPrefix, '%_\\') . '%';
            }
            $counts[$table . '.' . $column] = (int) $this->db->fetchValue($sql, $params);
        }

        return $counts;
    }

    /**
     * Ids of the rows holding a value in each *_encrypted column ("table.column" => id => true).
     * Ids only, nothing decrypted: cheap however many rows earlier runs committed.
     *
     * @return array<string, array<string, true>>
     */
    private function encryptedIds(): array
    {
        $ids = [];
        foreach ($this->encryptedColumns() as ['table' => $table, 'column' => $column]) {
            $rows = $this->db->fetchAll(sprintf('SELECT id FROM `%s` WHERE `%s` IS NOT NULL', $table, $column));
            $ids[$table . '.' . $column] = array_fill_keys(array_map(static fn (array $r): string => (string) $r['id'], $rows), true);
        }

        return $ids;
    }

    /**
     * The non-null *_encrypted values of the rows this test wrote — every row except those in
     * $before (encryptedIds() taken before the test's data) — decrypted with the installed keyring.
     *
     * @param array<string, array<string, true>> $before
     * @return array<string, array{table: string, column: string, id: string, plain: string}>
     */
    private function encryptedValuesOfThisTest(array $before): array
    {
        $keyring = $this->installedKeyring();
        $values = [];
        foreach ($this->encryptedIds() as $key => $ids) {
            $mine = array_keys(array_diff_key($ids, $before[$key] ?? []));
            if ($mine === []) {
                continue;
            }
            [$table, $column] = explode('.', $key, 2);
            $rows = $this->db->fetchAll(
                sprintf('SELECT id, `%s` AS v FROM `%s` WHERE id IN (%s)', $column, $table, Database::placeholders($mine)),
                $mine,
            );
            foreach ($rows as $row) {
                $values[$key . '#' . $row['id']] = [
                    'table' => $table,
                    'column' => $column,
                    'id' => (string) $row['id'],
                    'plain' => $keyring->decrypt((string) $row['v']),
                ];
            }
        }

        return $values;
    }

    /**
     * A value in the pre-keyring format ("v1:", no key id), as the old Crypto wrote it.
     */
    private function legacyV1(string $plaintext): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = (string) openssl_encrypt($plaintext, 'aes-256-gcm', $this->installedRawKey(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);

        return 'v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    private function valueOf(string $table, string $column, string $id): ?string
    {
        $value = $this->db->fetchValue(sprintf('SELECT `%s` FROM `%s` WHERE id = ?', $column, $table), [$id]);

        return $value === null ? null : (string) $value;
    }

    /**
     * Rows in (nearly) every table with encrypted columns, plus ZRP subjects that carry the
     * encrypted identifier and an invitation with its encrypted national ID.
     *
     * @return array<string, mixed>
     */
    private function richData(): array
    {
        $crypto = $this->factory->crypto();
        $certificates = new CertificateFactory($this->factory);
        $scenario = $certificates->scenario();
        $certificate = $certificates->certificate($scenario);
        $consent = $certificates->consent($certificate['id'], $scenario['tenant']['profile_id']);
        $passportTenant = $this->factory->tenant('identity_checked', [
            'national_id_encrypted' => null,
            'national_id_hash' => null,
            'passport_encrypted' => $crypto->encrypt('FN 123456'),
            'passport_hash' => $this->factory->hasher()->lookup('FN 123456', Hasher::KIND_PASSPORT),
        ]);
        (new AccountsFactory($this->factory))->changeRequest($scenario['tenant']['profile_id'], 'full_name', 'Tendai R. Moyo');
        $this->factory->user('platform_admin', ['mfa_secret_encrypted' => $crypto->encrypt('JBSWY3DPEHPK3PXP')]);

        $zrp = new ZrpFactory($this->factory);
        $team = $zrp->team();
        $requestId = $zrp->approvedRequest($team['officer_id'], $team['supervisor_id'], ['docket' => 'CR 777/09/2026']);
        $nationalSubject = $zrp->subject($requestId, $team['officer_id'], [
            'national_id' => $scenario['tenant']['national_id'],
            'label' => 'Main suspect',
        ]);
        $passportSubject = $zrp->subject($requestId, $team['officer_id'], ['passport' => 'FN 123456']);
        $this->db->run('UPDATE investigative_access_subjects SET subject_identifier_encrypted = ? WHERE id = ?', [
            $crypto->encrypt(Hasher::normalise($scenario['tenant']['national_id'], Hasher::KIND_NATIONAL_ID)),
            $nationalSubject,
        ]);
        $this->db->run('UPDATE investigative_access_subjects SET subject_identifier_encrypted = ? WHERE id = ?', [
            $crypto->encrypt('FN123456'),
            $passportSubject,
        ]);
        $zrp->extension($requestId, $team['officer_id'], date('Y-m-d H:i:s', strtotime('+20 days')));
        $zrp->flag($requestId, $team['officer_id']);

        $landlord = (new TenancyFactory($this->factory))->landlord();
        $inviteId = (new TenancyFactory($this->factory))->tenancy($landlord['property_id'], null, [
            'status' => 'awaiting_tenant_confirmation',
            'invited_national_id_hash' => $this->factory->hasher()->lookup('45-678901 D 23', Hasher::KIND_NATIONAL_ID),
            'invited_national_id_encrypted' => $crypto->encrypt('45678901D23'),
        ]);
        // A value in the pre-keyring v1 format: it must be upgraded too.
        $legacyProperty = $this->factory->property($landlord['institution_id'], $landlord['landlord_id'], [
            'address_encrypted' => $this->legacyV1('7 Legacy Lane, Avondale'),
        ]);

        return [
            'scenario' => $scenario,
            'certificate' => $certificate,
            'consent' => $consent,
            'passport_tenant' => $passportTenant,
            'team' => $team,
            'request_id' => $requestId,
            'national_subject' => $nationalSubject,
            'passport_subject' => $passportSubject,
            'invite_id' => $inviteId,
            'legacy_property' => $legacyProperty,
        ];
    }

    /**
     * The whole database is checked in aggregate (every value counted, none left under another
     * key id); the values themselves — decrypted before and after — only for the rows this test
     * wrote, so the runtime does not grow with what earlier runs committed to the shared database.
     */
    public function testKeyRotationReEncryptsEveryEncryptedColumnSoOnlyTheNewKeyReadsThem(): void
    {
        $committed = $this->encryptedIds();
        $data = $this->richData();
        $legacyValue = (string) $this->valueOf('properties', 'address_encrypted', $data['legacy_property']);
        $this->assertStringStartsWith('v1:', $legacyValue);
        $this->assertSame('7 Legacy Lane, Avondale', $this->installedKeyring()->decrypt($legacyValue));
        $before = $this->encryptedValuesOfThisTest($committed);
        $countsBefore = $this->encryptedCounts();
        $certificateUpdatedAt = $this->db->fetchValue('SELECT updated_at FROM certificates WHERE id = ?', [$data['certificate']['id']]);
        [$newKeyring, $newRaw] = $this->freshKeyring();

        $report = $this->rotationService()->rotate($this->installedKeyring(), $newKeyring, $this->installedHasher(), $this->installedHasher());

        $this->assertTrue($report['key_rotated']);
        $this->assertFalse($report['pepper_rotated']);
        foreach (array_keys(array_filter($countsBefore)) as $column) {
            $this->assertArrayHasKey($column, $report['re_encrypted'], "{$column} was not walked");
        }
        $this->assertSame(array_sum($countsBefore), array_sum($report['re_encrypted']), 'Every stored value is re-encrypted exactly once.');
        $this->assertSame($countsBefore, $this->encryptedCounts(), 'No value appears or disappears.');
        $this->assertSame(
            array_fill_keys(array_keys($countsBefore), 0),
            $this->encryptedCounts($newKeyring->currentPrefix()),
            'Across the whole database, no value is left under another key id.',
        );
        $this->assertGreaterThan(20, count($before), "This test's own rows, checked value by value.");
        $mine = [
            'tenant_profiles.full_name_encrypted', 'tenant_profiles.national_id_encrypted', 'tenant_profiles.passport_encrypted',
            'properties.address_encrypted', 'certificates.token_encrypted', 'certificates.holder_name_encrypted',
            'certificates.certified_address_encrypted', 'identity_change_requests.new_value_encrypted', 'users.mfa_secret_encrypted',
            'investigative_access_requests.docket_reference_encrypted', 'investigative_access_requests.lawful_purpose_encrypted',
            'investigative_access_subjects.subject_identifier_encrypted', 'investigative_access_subjects.subject_label_encrypted',
            'investigative_extensions.reason_encrypted', 'investigative_flags.note_encrypted', 'tenancies.invited_national_id_encrypted',
        ];
        foreach ($mine as $column) {
            $this->assertGreaterThanOrEqual(1, $report['re_encrypted'][$column] ?? 0, $column);
        }

        $installedKeyOnly = new Crypto($this->installedRawKey());
        $newKeyOnly = new Crypto($newRaw);
        foreach ($before as $value) {
            $stored = (string) $this->valueOf($value['table'], $value['column'], $value['id']);
            $this->assertStringStartsWith($newKeyring->currentPrefix(), $stored);
            $this->assertSame($value['plain'], $newKeyOnly->decrypt($stored), 'The new key alone reads every value.');
            try {
                $installedKeyOnly->decrypt($stored);
                $this->fail("The old key still decrypts {$value['table']}.{$value['column']}.");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Unknown encryption key id', $e->getMessage());
            }
        }
        $this->assertSame(
            $certificateUpdatedAt,
            $this->db->fetchValue('SELECT updated_at FROM certificates WHERE id = ?', [$data['certificate']['id']]),
            'Re-encryption does not make a row look edited.',
        );

        $entries = $this->auditEntries('security.key_rotation');
        $this->assertCount(1, $entries);
        $this->assertSame('success', $entries[0]['outcome']);
        $this->assertSame($newKeyring->keyId(), $entries[0]['subject_id']);
        $context = (array) json_decode((string) $entries[0]['context'], true);
        $this->assertSame(['key'], $context['rotated']);
        $this->assertSame($this->installedKeyring()->keyId(), $context['old_key_id']);
        $this->assertSame($newKeyring->keyId(), $context['new_key_id']);
        $secrets = [base64_encode($newRaw), base64_encode($this->installedRawKey()), (string) $this->config()->get('app.hash_pepper'), '45678901D23'];
        foreach ([...$secrets, 'FN123456'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $entries[0]['context']);
        }
    }

    public function testPepperRotationRecomputesEveryLookupHashSoLookupsMatchOnlyTheNewPepper(): void
    {
        $this->requireNoSharedLegacyHashes();
        $data = $this->richData();
        $old = $this->installedHasher();
        $new = new Hasher(Hasher::generatePepper());
        $nationalId = $data['scenario']['tenant']['national_id'];
        $tokenHashBefore = $this->db->fetchValue('SELECT token_hash FROM certificates WHERE id = ?', [$data['certificate']['id']]);
        $encryptedBefore = $this->valueOf('certificates', 'token_encrypted', $data['certificate']['id']);

        $report = $this->rotationService()->rotate($this->installedKeyring(), $this->installedKeyring(), $old, $new);

        $this->assertFalse($report['key_rotated']);
        $this->assertTrue($report['pepper_rotated']);
        $this->assertSame([], $report['re_encrypted'], 'A pepper-only rotation does not re-encrypt.');
        $this->assertSame($encryptedBefore, $this->valueOf('certificates', 'token_encrypted', $data['certificate']['id']));
        $this->assertNotSame($tokenHashBefore, $this->valueOf('certificates', 'token_hash', $data['certificate']['id']));
        foreach (array_merge(...array_map('array_keys', array_values(KeyRotationService::HASH_SOURCES))) as $hashColumn) {
            $this->assertNotEmpty(array_filter(
                $report['rehashed'],
                static fn (int $n, string $k): bool => str_ends_with($k, '.' . $hashColumn) && $n > 0,
                ARRAY_FILTER_USE_BOTH,
            ), "No {$hashColumn} was recomputed");
        }

        $profiles = $this->factory->container->get(TenantProfileRepository::class);
        $found = $profiles->findCheckedByNationalIdHash($new->lookup($nationalId, Hasher::KIND_NATIONAL_ID));
        $this->assertSame($data['scenario']['tenant']['profile_id'], $found['id'] ?? null);
        $this->assertNull($profiles->findCheckedByNationalIdHash($old->lookup($nationalId, Hasher::KIND_NATIONAL_ID)));
        $this->assertSame(
            $new->lookup('fn-123456', Hasher::KIND_PASSPORT),
            $this->db->fetchValue('SELECT passport_hash FROM tenant_profiles WHERE id = ?', [$data['passport_tenant']['profile_id']]),
        );

        $certificates = $this->factory->container->get(CertificateRepository::class);
        $this->assertNotNull($certificates->findPublicByTokenHash($new->lookup($data['certificate']['token'], Hasher::KIND_TOKEN)));
        $this->assertNull($certificates->findPublicByTokenHash($old->lookup($data['certificate']['token'], Hasher::KIND_TOKEN)));

        $requests = $this->factory->container->get(InvestigativeAccessRepository::class);
        $institution = $data['team']['institution_id'];
        $this->assertSame(1, $requests->countByDocketHash($institution, $new->lookup('cr 777 09 2026', Hasher::KIND_DOCKET), Uuid::v4()));
        $this->assertSame(0, $requests->countByDocketHash($institution, $old->lookup('CR 777/09/2026', Hasher::KIND_DOCKET), Uuid::v4()));

        $subjects = $this->db->fetchAll(
            'SELECT id, subject_national_id_hash, subject_passport_hash FROM investigative_access_subjects WHERE request_id = ? ORDER BY id',
            [$data['request_id']],
        );
        foreach ($subjects as $subject) {
            if ($subject['id'] === $data['national_subject']) {
                $this->assertSame($new->lookup($nationalId, Hasher::KIND_NATIONAL_ID), $subject['subject_national_id_hash']);
                $this->assertNull($subject['subject_passport_hash']);
            } else {
                $this->assertSame($new->lookup('FN 123456', Hasher::KIND_PASSPORT), $subject['subject_passport_hash']);
                $this->assertNull($subject['subject_national_id_hash']);
            }
        }

        $invites = $this->factory->container->get(TenancyRepository::class);
        $matched = $invites->unclaimedInvitesForNationalIdHash($new->lookup('45 678901 d 23', Hasher::KIND_NATIONAL_ID));
        $this->assertSame([$data['invite_id']], array_column($matched, 'id'));
        $this->assertSame([], $invites->unclaimedInvitesForNationalIdHash($old->lookup('45-678901 D 23', Hasher::KIND_NATIONAL_ID)));

        $context = (array) json_decode((string) $this->auditEntries('security.key_rotation')[0]['context'], true);
        $this->assertSame(['pepper'], $context['rotated']);
        $this->assertSame($old->pepperId(), $context['old_pepper_id']);
        $this->assertSame($new->pepperId(), $context['new_pepper_id']);
    }

    public function testPepperRotationInvalidatesSecretsThatCannotBeRecomputed(): void
    {
        $this->requireNoSharedLegacyHashes();
        $certificates = new CertificateFactory($this->factory);
        $scenario = $certificates->scenario();
        $certificate = $certificates->certificate($scenario);
        $active = $certificates->consent($certificate['id'], $scenario['tenant']['profile_id']);
        $usedUp = $certificates->consent($certificate['id'], $scenario['tenant']['profile_id'], ['used_count' => 1]);
        $accounts = new AccountsFactory($this->factory);
        $accounts->resetToken($scenario['tenant']['user_id']);
        $accounts->resetToken($scenario['landlord_id'], -60);
        $verificationId = Uuid::v4();
        $this->db->insert('email_verifications', [
            'id' => $verificationId,
            'user_id' => $scenario['tenant']['user_id'],
            'token_hash' => $this->factory->hasher()->lookup(Hasher::randomToken(), Hasher::KIND_TOKEN),
            'expires_at' => date('Y-m-d H:i:s', strtotime('+48 hours')),
        ]);
        $this->db->insert('login_attempts', [
            'bucket' => 'login',
            'key_hash' => $this->factory->hasher()->lookup('someone|203.0.113.10', Hasher::KIND_GENERIC),
            'ip_address' => '203.0.113.10',
            'attempted_at' => date('Y-m-d H:i:s'),
        ]);
        $attemptId = (string) $this->db->pdo()->lastInsertId();

        $report = $this->rotationService()->rotate(
            $this->installedKeyring(),
            $this->installedKeyring(),
            $this->installedHasher(),
            new Hasher(Hasher::generatePepper()),
        );

        foreach (['password_resets', 'email_verifications', 'consent_tokens', 'login_attempts'] as $kind) {
            $this->assertGreaterThanOrEqual(1, $report['invalidated'][$kind], $kind);
        }
        $this->assertNotNull($this->valueOf('consent_tokens', 'revoked_at', $active['id']), 'Active consent code revoked.');
        $this->assertNull($this->valueOf('consent_tokens', 'revoked_at', $usedUp['id']), 'A used-up code keeps its state.');
        $this->assertNotNull($this->db->fetchValue('SELECT used_at FROM password_resets WHERE user_id = ?', [$scenario['tenant']['user_id']]));
        $this->assertNull(
            $this->db->fetchValue('SELECT used_at FROM password_resets WHERE user_id = ?', [$scenario['landlord_id']]),
            'An already expired link is left as it was.',
        );
        $verification = (array) $this->db->fetchOne(
            'SELECT used_at, expires_at <= NOW() AS expired FROM email_verifications WHERE id = ?',
            [$verificationId],
        );
        $this->assertNull($verification['used_at'], 'An unfollowed verification link is expired, not marked used.');
        $this->assertSame(1, (int) $verification['expired']);
        $this->assertNull($this->db->fetchValue('SELECT id FROM login_attempts WHERE id = ?', [$attemptId]));
        $context = (array) json_decode((string) $this->auditEntries('security.key_rotation')[0]['context'], true);
        $this->assertSame($report['invalidated'], $context['invalidated']);
    }

    public function testKeyOnlyRotationLeavesHashesAndTheirSecretsAlone(): void
    {
        $certificates = new CertificateFactory($this->factory);
        $scenario = $certificates->scenario();
        $certificate = $certificates->certificate($scenario);
        $consent = $certificates->consent($certificate['id'], $scenario['tenant']['profile_id']);
        (new AccountsFactory($this->factory))->resetToken($scenario['tenant']['user_id']);
        $hash = $this->db->fetchValue('SELECT token_hash FROM certificates WHERE id = ?', [$certificate['id']]);

        $hasher = $this->installedHasher();
        $report = $this->rotationService()->rotate($this->installedKeyring(), $this->freshKeyring()[0], $hasher, $hasher);

        $this->assertSame([], $report['rehashed']);
        $this->assertSame([], $report['invalidated']);
        $this->assertSame($hash, $this->db->fetchValue('SELECT token_hash FROM certificates WHERE id = ?', [$certificate['id']]));
        $this->assertNull($this->db->fetchValue('SELECT revoked_at FROM consent_tokens WHERE id = ?', [$consent['id']]));
        $this->assertNull($this->db->fetchValue('SELECT used_at FROM password_resets WHERE user_id = ?', [$scenario['tenant']['user_id']]));
    }

    public function testLegacyHashesBlockAPepperRotationUnlessExplicitlyAllowed(): void
    {
        $certificates = new CertificateFactory($this->factory);
        $scenario = $certificates->scenario();
        $certificate = $certificates->certificate($scenario);
        $invite = (new AccountsFactory($this->factory))->inviteByNationalId('33-111222 Q 44');
        $zrp = new ZrpFactory($this->factory);
        $team = $zrp->team();
        $requestId = $zrp->request($team['officer_id']);
        $legacySubject = $zrp->subject($requestId, $team['officer_id'], ['national_id' => '33-111222 Q 44']);
        // Both as stored before migration 010 added the encrypted copies.
        $this->db->run('UPDATE tenancies SET invited_national_id_encrypted = NULL WHERE id = ?', [$invite['tenancy_id']]);
        $this->db->run('UPDATE investigative_access_subjects SET subject_identifier_encrypted = NULL WHERE id = ?', [$legacySubject]);
        $inviteHash = $this->db->fetchValue('SELECT invited_national_id_hash FROM tenancies WHERE id = ?', [$invite['tenancy_id']]);
        $tokenHash = $this->db->fetchValue('SELECT token_hash FROM certificates WHERE id = ?', [$certificate['id']]);
        $service = $this->rotationService();
        $newPepper = new Hasher(Hasher::generatePepper());

        $legacy = $service->legacyHashes();
        $this->assertContains($invite['tenancy_id'], $legacy['tenancies.invited_national_id_hash'] ?? []);
        $this->assertContains($legacySubject, $legacy['investigative_access_subjects.subject_national_id_hash|subject_passport_hash'] ?? []);

        try {
            $service->rotate($this->installedKeyring(), $this->installedKeyring(), $this->installedHasher(), $newPepper);
            $this->fail('A pepper rotation ran although legacy hashes exist.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Pepper rotation refused', $e->getMessage());
            $this->assertStringContainsString('tenancies.invited_national_id_hash', $e->getMessage());
            $this->assertStringContainsString('--allow-legacy', $e->getMessage());
        }
        $this->assertSame($tokenHash, $this->valueOf('certificates', 'token_hash', $certificate['id']), 'Nothing changed.');
        $this->assertSame(0, $this->auditCount('security.key_rotation'));

        $dry = $service->rotate($this->installedKeyring(), $this->installedKeyring(), $this->installedHasher(), $newPepper, dryRun: true);
        $this->assertTrue($dry['blocked_by_legacy']);
        $this->assertGreaterThanOrEqual(2, $dry['legacy_count']);

        $report = $service->rotate($this->installedKeyring(), $this->installedKeyring(), $this->installedHasher(), $newPepper, allowLegacy: true);
        $this->assertContains($invite['tenancy_id'], $report['legacy']['tenancies.invited_national_id_hash']);
        $this->assertSame($inviteHash, $this->valueOf('tenancies', 'invited_national_id_hash', $invite['tenancy_id']), 'Left unchanged.');
        $this->assertSame(
            $newPepper->lookup($certificate['token'], Hasher::KIND_TOKEN),
            $this->db->fetchValue('SELECT token_hash FROM certificates WHERE id = ?', [$certificate['id']]),
        );
        $entry = $this->auditEntries('security.key_rotation')[0];
        $context = (array) json_decode((string) $entry['context'], true);
        $this->assertGreaterThanOrEqual(1, $context['legacy_hashes_left']['tenancies.invited_national_id_hash']);
        $this->assertStringNotContainsString($invite['tenancy_id'], (string) $entry['context'], 'The audit entry holds counts, not the list.');

        $keyOnly = $service->rotate($this->installedKeyring(), $this->freshKeyring()[0], $newPepper, $newPepper);
        $this->assertSame([], $keyOnly['legacy'], 'Legacy hashes do not block a rotation that keeps the pepper.');
        $this->assertSame(2, $this->auditCount('security.key_rotation'));
    }

    public function testDryRunDecryptsAndCountsButWritesNothing(): void
    {
        $certificates = new CertificateFactory($this->factory);
        $scenario = $certificates->scenario();
        $certificate = $certificates->certificate($scenario);
        $consent = $certificates->consent($certificate['id'], $scenario['tenant']['profile_id']);
        (new AccountsFactory($this->factory))->resetToken($scenario['tenant']['user_id']);
        $snapshot = fn (): array => [
            $this->db->fetchOne('SELECT * FROM certificates WHERE id = ?', [$certificate['id']]),
            $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE id = ?', [$scenario['tenant']['profile_id']]),
            $this->db->fetchOne('SELECT * FROM consent_tokens WHERE id = ?', [$consent['id']]),
            $this->db->fetchAll('SELECT * FROM password_resets WHERE user_id = ?', [$scenario['tenant']['user_id']]),
            $this->db->fetchValue('SELECT COUNT(*) FROM login_attempts'),
        ];
        $before = $snapshot();

        $report = $this->rotationService()->rotate(
            $this->installedKeyring(),
            $this->freshKeyring()[0],
            $this->installedHasher(),
            new Hasher(Hasher::generatePepper()),
            allowLegacy: true,
            dryRun: true,
        );

        $this->assertTrue($report['dry_run']);
        $this->assertGreaterThanOrEqual(1, $report['re_encrypted']['tenant_profiles.full_name_encrypted']);
        $this->assertGreaterThanOrEqual(1, $report['rehashed']['certificates.token_hash']);
        $this->assertGreaterThanOrEqual(1, $report['invalidated']['consent_tokens']);
        $this->assertGreaterThanOrEqual(1, $report['invalidated']['password_resets']);
        $this->assertSame([], $report['undecryptable']);
        $this->assertSame($before, $snapshot(), 'A dry run changes nothing.');
        $this->assertSame(0, $this->auditCount('security.key_rotation'), 'A dry run writes no audit entry.');
    }

    public function testAValueTheKeyringCannotDecryptAbortsTheWholeRotation(): void
    {
        $tenant = $this->factory->tenant();
        $landlord = (new TenancyFactory($this->factory))->landlord([
            'address_encrypted' => (new Crypto(random_bytes(32)))->encrypt('Encrypted with a key nobody kept'),
        ]);
        $nameBefore = $this->valueOf('tenant_profiles', 'full_name_encrypted', $tenant['profile_id']);
        $service = $this->rotationService();

        $hasher = $this->installedHasher();
        $dry = $service->rotate($this->installedKeyring(), $this->freshKeyring()[0], $hasher, $hasher, dryRun: true);
        $this->assertSame([$landlord['property_id']], $dry['undecryptable']['properties.address_encrypted'] ?? null);

        try {
            $service->rotate($this->installedKeyring(), $this->freshKeyring()[0], $this->installedHasher(), $this->installedHasher());
            $this->fail('The rotation ran over an undecryptable value.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('nothing was changed', $e->getMessage());
            $this->assertStringContainsString('properties.address_encrypted (1)', $e->getMessage());
            $this->assertStringNotContainsString('nobody kept', $e->getMessage());
        }
        $this->assertSame($nameBefore, $this->valueOf('tenant_profiles', 'full_name_encrypted', $tenant['profile_id']), 'Rolled back.');
        $this->assertSame(0, $this->auditCount('security.key_rotation'));
    }

    /**
     * Identity-conflict claims (registration oracle, migration 011): profiles whose number is
     * kept as claimed_identity_hash, one national ID claim that ALSO holds a passport (two hash
     * columns set, so the kind must come from claimed_identity_kind), one passport claim.
     *
     * @return array{national: string, passport: string}
     */
    private function claims(): array
    {
        $crypto = $this->factory->crypto();
        $hasher = $this->factory->hasher();
        $holder = $this->factory->tenant('identity_checked', [], '84-313131 C 45');
        $national = $this->factory->tenant('pending', [
            'national_id_encrypted' => $crypto->encrypt('84-313131 C 45'),
            'national_id_hash' => null,
            'passport_encrypted' => $crypto->encrypt('FZ313145'),
            'passport_hash' => $hasher->lookup('FZ313145', Hasher::KIND_PASSPORT),
            'claimed_identity_hash' => $hasher->lookup('84-313131 C 45', Hasher::KIND_NATIONAL_ID),
            'claimed_identity_kind' => 'national_id',
            'identity_conflict_profile_id' => $holder['profile_id'],
            'identity_conflict_status' => 'open',
        ]);
        $passport = $this->factory->tenant('pending', [
            'national_id_encrypted' => null,
            'national_id_hash' => null,
            'passport_encrypted' => $crypto->encrypt('FN 123456'),
            'claimed_identity_hash' => $hasher->lookup('FN 123456', Hasher::KIND_PASSPORT),
            'claimed_identity_kind' => 'passport',
            'identity_conflict_profile_id' => $holder['profile_id'],
            'identity_conflict_status' => 'open',
        ]);

        return ['national' => $national['profile_id'], 'passport' => $passport['profile_id']];
    }

    public function testPepperRotationRecomputesClaimedIdentityHashesByTheirClaimedKind(): void
    {
        $this->requireNoSharedLegacyHashes();
        $claims = $this->claims();
        $this->assertSame([], array_intersect($claims, $this->rotationService()->legacyHashes()['tenant_profiles.claimed_identity_hash'] ?? []));
        $new = new Hasher(Hasher::generatePepper());

        $report = $this->rotationService()->rotate($this->installedKeyring(), $this->installedKeyring(), $this->installedHasher(), $new);

        $this->assertGreaterThanOrEqual(2, $report['rehashed']['tenant_profiles.claimed_identity_hash'] ?? 0);
        $national = $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE id = ?', [$claims['national']]);
        $this->assertSame($new->lookup('84313131c45', Hasher::KIND_NATIONAL_ID), $national['claimed_identity_hash']);
        $this->assertSame($new->lookup('FZ313145', Hasher::KIND_PASSPORT), $national['passport_hash'], 'the held passport is rehashed too');
        $this->assertNull($national['national_id_hash']);
        $passport = $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE id = ?', [$claims['passport']]);
        $this->assertSame($new->lookup('fn-123456', Hasher::KIND_PASSPORT), $passport['claimed_identity_hash']);
        $this->assertNull($passport['passport_hash']);

        // Registration still finds the open claim under the new pepper.
        $profiles = $this->factory->container->get(TenantProfileRepository::class);
        $claim = $profiles->findOpenClaimOfIdentity('passport', $new->lookup('FN123456', Hasher::KIND_PASSPORT));
        $this->assertSame($claims['passport'], $claim['id'] ?? null);
        $context = (array) json_decode((string) $this->auditEntries('security.key_rotation')[0]['context'], true);
        $this->assertArrayHasKey('tenant_profiles.claimed_identity_hash', $context['rehashed']);
    }

    public function testAClaimWhoseSourceIsMissingIsReportedAsLegacy(): void
    {
        $claims = $this->claims();
        // The claimed kind names a column that holds nothing: the hash cannot be recomputed.
        $this->db->run("UPDATE tenant_profiles SET claimed_identity_kind = 'national_id' WHERE id = ?", [$claims['passport']]);

        $legacy = $this->rotationService()->legacyHashes();

        $this->assertContains($claims['passport'], $legacy['tenant_profiles.claimed_identity_hash'] ?? []);
        $this->assertNotContains($claims['national'], $legacy['tenant_profiles.claimed_identity_hash'] ?? []);
    }

    /**
     * mail_outbox (migration 011) holds the recipient and both bodies encrypted; the generic
     * re-encryption walks every *_encrypted column, so a key rotation covers it without code.
     */
    public function testKeyRotationReEncryptsQueuedMail(): void
    {
        $id = $this->factory->container->get(Mailer::class)->queue(
            'registration.holder_alert',
            'holder.rotation@example.test',
            'Someone registered with your identity number',
            'Registration with your identity number',
            ['A paragraph for the holder.'],
            'https://potvms.test/login',
            'Sign in',
        );
        $before = (array) $this->db->fetchOne('SELECT * FROM mail_outbox WHERE id = ?', [$id]);
        $installed = $this->installedKeyring();
        [$newKeyring, $newRaw] = $this->freshKeyring();

        $report = $this->rotationService()->rotate($installed, $newKeyring, $this->installedHasher(), $this->installedHasher());

        $after = (array) $this->db->fetchOne('SELECT * FROM mail_outbox WHERE id = ?', [$id]);
        $newKeyOnly = new Crypto($newRaw);
        foreach (['recipient_encrypted', 'text_encrypted', 'html_encrypted'] as $column) {
            $this->assertGreaterThanOrEqual(1, $report['re_encrypted']['mail_outbox.' . $column] ?? 0, $column);
            $this->assertStringStartsWith($newKeyring->currentPrefix(), (string) $after[$column]);
            $this->assertSame($installed->decrypt((string) $before[$column]), $newKeyOnly->decrypt((string) $after[$column]), $column);
        }
        $this->assertSame('holder.rotation@example.test', $newKeyOnly->decrypt((string) $after['recipient_encrypted']));
        $this->assertSame($before['updated_at'], $after['updated_at'], 'Re-encryption does not make the row look edited.');
    }

    /**
     * deferred_actions (migration 012) holds each payload (an identifier, an IP address)
     * encrypted; the generic *_encrypted walk re-encrypts it too, so a queued recovery request
     * still runs after a key rotation.
     */
    public function testKeyRotationReEncryptsDeferredActionPayloads(): void
    {
        $actions = $this->factory->container->get(DeferredActions::class);
        $id = $actions->enqueue(DeferredActions::KIND_RECOVERY, [
            'identifier' => 'rotation.person@example.test',
            'ip' => '203.0.113.77',
            'requested_at' => date('Y-m-d H:i:s'),
        ]);
        $before = (array) $this->db->fetchOne('SELECT * FROM deferred_actions WHERE id = ?', [$id]);
        $installed = $this->installedKeyring();
        [$newKeyring, $newRaw] = $this->freshKeyring();

        $report = $this->rotationService()->rotate($installed, $newKeyring, $this->installedHasher(), $this->installedHasher());

        $after = (array) $this->db->fetchOne('SELECT * FROM deferred_actions WHERE id = ?', [$id]);
        $this->assertGreaterThanOrEqual(1, $report['re_encrypted']['deferred_actions.payload_encrypted'] ?? 0);
        $this->assertStringStartsWith($newKeyring->currentPrefix(), (string) $after['payload_encrypted']);
        $plain = (new Crypto($newRaw))->decrypt((string) $after['payload_encrypted']);
        $this->assertSame('rotation.person@example.test', json_decode($plain, true)['identifier']);
        $this->assertSame($installed->decrypt((string) $before['payload_encrypted']), $plain);
        $this->assertSame($before['updated_at'], $after['updated_at'], 'Re-encryption does not make the row look edited.');
    }

    public function testNothingToRotateIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->rotationService()->rotate($this->installedKeyring(), $this->installedKeyring(), $this->installedHasher(), $this->installedHasher());
    }
}
