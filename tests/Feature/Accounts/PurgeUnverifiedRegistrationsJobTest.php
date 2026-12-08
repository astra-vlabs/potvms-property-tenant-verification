<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\Hasher;
use App\Core\RequestContext;
use App\Core\Uuid;
use App\Jobs\JobRunner;
use App\Jobs\PurgeUnverifiedRegistrationsJob;
use App\Services\Mailer;
use Tests\Support\AccountsFactory;
use Tests\Support\FeatureTestCase;

/**
 * Purge of unverified self-registrations — FR2 (§5.2), §8.5 scheduled jobs, §9.3 data
 * minimisation; part of closing "Registration duplicate check: the public registration form
 * can still reveal whether an ID number is already registered" [Blueprint decision,
 * RegistrationService]: a registration whose email was never confirmed within
 * `registration_verify_hours` is deleted (links, identity profile, account), audited as
 * tenant.registration_expired with IDs only, so the email and identity number can register
 * again. Accounts something else references are skipped and logged instead. Registrations
 * holding an identity-conflict claim are purged like any other, and purging a holder leaves
 * the claims on its number open for the administrator (registration oracle).
 */
final class PurgeUnverifiedRegistrationsJobTest extends FeatureTestCase
{
    private AccountsFactory $accounts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accounts = new AccountsFactory($this->factory);
    }

    private function runJob(): string
    {
        $container = $this->container();
        $container->get(RequestContext::class)->setCli('purge-unverified-registrations');

        return $container->get(PurgeUnverifiedRegistrationsJob::class)->run();
    }

    /**
     * A self-registration as RegistrationService leaves it: pending account, pending profile
     * and one verification link, all created $hoursAgo hours ago.
     *
     * @return array{user_id: string, profile_id: string, national_id: string}
     */
    private function unverified(int $hoursAgo, ?string $email = null, string $nationalId = '55-246810 R 13'): array
    {
        $created = date('Y-m-d H:i:s', time() - $hoursAgo * 3600);
        $userId = $this->factory->user('tenant', [
            'identifier' => $email ?? 'unverified-' . substr(Uuid::v4(), 0, 8) . '@example.test',
            'status' => 'pending',
            'created_at' => $created,
        ]);
        $profileId = Uuid::v4();
        $this->db->insert('tenant_profiles', [
            'id' => $profileId,
            'user_id' => $userId,
            'tvms_reference' => 'TV-' . Hasher::randomCode(4) . '-' . Hasher::randomCode(4),
            'full_name_encrypted' => $this->factory->crypto()->encrypt('Never Verified'),
            'national_id_encrypted' => $this->factory->crypto()->encrypt($nationalId),
            'national_id_hash' => $this->factory->hasher()->lookup($nationalId, Hasher::KIND_NATIONAL_ID),
            'trust_tier' => 'pending',
            'created_at' => $created,
        ]);
        $this->db->insert('email_verifications', [
            'id' => Uuid::v4(),
            'user_id' => $userId,
            'token_hash' => $this->factory->hasher()->lookup(Hasher::randomToken(), Hasher::KIND_TOKEN),
            'expires_at' => date('Y-m-d H:i:s', strtotime($created) + 48 * 3600),
            'created_at' => $created,
        ]);

        return ['user_id' => $userId, 'profile_id' => $profileId, 'national_id' => $nationalId];
    }

    private function exists(string $table, string $id): bool
    {
        return $this->db->fetchValue('SELECT 1 FROM ' . $table . ' WHERE id = ?', [$id]) !== null;
    }

    public function testExpiredUnverifiedRegistrationsAreDeletedAndAuditedWithIdsOnly(): void
    {
        $expired = $this->unverified(49);

        $summary = $this->runJob();

        $this->assertStringContainsString('purged 1 unverified registration(s) older than 48 hours', $summary);
        $this->assertFalse($this->exists('users', $expired['user_id']));
        $this->assertFalse($this->exists('tenant_profiles', $expired['profile_id']));
        $this->assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM email_verifications WHERE user_id = ?', [$expired['user_id']]));

        $this->assertAudited('tenant.registration_expired', 'success', $expired['user_id']);
        $entry = $this->auditEntries('tenant.registration_expired')[0];
        $this->assertSame('system', $entry['actor_role']);
        $this->assertSame(
            ['tenant_profile_id' => $expired['profile_id'], 'links_deleted' => 1, 'verify_hours' => 48],
            json_decode((string) $entry['context'], true),
        );
        $this->assertStringNotContainsString('246810', (string) $entry['context']);

        // Nothing left to do on the next run.
        $this->assertStringContainsString('purged 0', $this->runJob());
        $this->assertSame(1, $this->auditCount('tenant.registration_expired'));
    }

    public function testRecentVerifiedAdministratorCreatedAndResentRegistrationsAreKept(): void
    {
        $recent = $this->unverified(47, null, '56-246810 R 13');
        $verified = $this->unverified(100, null, '57-246810 R 13');
        $this->db->run("UPDATE users SET status = 'active', email_verified_at = NOW() WHERE id = ?", [$verified['user_id']]);
        $adminCreated = $this->unverified(100, null, '58-246810 R 13');
        $this->db->run('UPDATE users SET created_by = ? WHERE id = ?', [$this->factory->user('platform_admin'), $adminCreated['user_id']]);
        $resent = $this->unverified(60, null, '59-246810 R 13');
        $this->db->insert('email_verifications', [
            'id' => Uuid::v4(),
            'user_id' => $resent['user_id'],
            'token_hash' => $this->factory->hasher()->lookup(Hasher::randomToken(), Hasher::KIND_TOKEN),
            'expires_at' => date('Y-m-d H:i:s', time() + 36 * 3600),
        ]);
        $suspended = $this->unverified(100, null, '60-246810 R 13');
        $this->db->run("UPDATE users SET status = 'suspended' WHERE id = ?", [$suspended['user_id']]);

        $this->assertStringContainsString('purged 0', $this->runJob());
        foreach ([$recent, $verified, $adminCreated, $resent, $suspended] as $kept) {
            $this->assertTrue($this->exists('users', $kept['user_id']));
            $this->assertTrue($this->exists('tenant_profiles', $kept['profile_id']));
        }
        $this->assertSame(0, $this->auditCount('tenant.registration_expired'));
    }

    public function testTheWindowComesFromTheSettingsTable(): void
    {
        $registration = $this->unverified(3);
        $this->db->run("UPDATE settings SET value = '2' WHERE `key` = 'registration_verify_hours'");
        $this->db->run('UPDATE email_verifications SET expires_at = NOW() - INTERVAL 1 HOUR WHERE user_id = ?', [$registration['user_id']]);

        $this->assertStringContainsString('older than 2 hours', $this->runJob());
        $this->assertFalse($this->exists('users', $registration['user_id']));
    }

    public function testARegistrationSomethingReferencesIsSkippedAndLogged(): void
    {
        $withTenancy = $this->unverified(72, null, '61-246810 R 13');
        $scenario = $this->factory->activeTenancyScenario();
        $this->factory->tenancy($scenario['property_id'], $withTenancy['profile_id'], ['status' => 'awaiting_tenant_confirmation']);
        $withDocument = $this->unverified(72, null, '62-246810 R 13');
        $this->accounts->identityDocument($withDocument['profile_id'], $scenario['landlord_id']);
        $plain = $this->unverified(72, null, '63-246810 R 13');

        $summary = $this->runJob();

        $this->assertStringContainsString('purged 1', $summary);
        $this->assertStringContainsString('skipped 2 still referenced', $summary);
        $this->assertFalse($this->exists('users', $plain['user_id']));
        foreach ([$withTenancy, $withDocument] as $kept) {
            $this->assertTrue($this->exists('users', $kept['user_id']));
            $this->assertTrue($this->exists('tenant_profiles', $kept['profile_id']));
            $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM email_verifications WHERE user_id = ?', [$kept['user_id']]));
        }
        $this->assertSame(1, $this->auditCount('tenant.registration_expired'));
    }

    public function testAPurgedEmailAndIdentityNumberCanRegisterAgain(): void
    {
        $email = 'second.chance@example.test';
        $nationalId = '64-246810 R 13';
        $this->unverified(50, $email, $nationalId);
        $this->runJob();

        $this->post('/register', [
            'display_name' => 'Second',
            'identifier' => $email,
            'password' => 'Second-Chance-2026',
            'password_confirmation' => 'Second-Chance-2026',
            'full_name' => 'Second Chance Moyo',
            'id_type' => 'national_id',
            'national_id' => $nationalId,
            'passport' => '',
            'consent' => '1',
        ])->assertRedirect('/register/check-email');

        $this->assertSame('pending', $this->db->fetchValue('SELECT status FROM users WHERE identifier = ?', [$email]));
        $this->assertNotNull($this->lastContainer);
        $mail = $this->lastContainer->get(Mailer::class)->sent();
        $this->assertCount(1, $mail);
        $this->assertStringContainsString('/register/verify/', $mail[0]['body']);
    }

    /**
     * Turn a profile into an identity-conflict claim on $holderProfileId's number, as
     * RegistrationService stores case (b).
     */
    private function makeClaim(string $profileId, string $nationalId, string $holderProfileId): void
    {
        $this->db->run(
            'UPDATE tenant_profiles
                SET national_id_hash = NULL, claimed_identity_hash = ?, claimed_identity_kind = \'national_id\',
                    identity_conflict_profile_id = ?, identity_conflict_status = \'open\'
              WHERE id = ?',
            [$this->factory->hasher()->lookup($nationalId, Hasher::KIND_NATIONAL_ID), $holderProfileId, $profileId],
        );
    }

    /**
     * Registration oracle: a registration whose number was taken (an open claim) and never
     * verified is purged exactly like any other.
     */
    public function testAnUnverifiedConflictedRegistrationIsPurgedToo(): void
    {
        $holder = $this->factory->tenant('identity_checked', [], '65-246810 R 13');
        $claim = $this->unverified(50, null, '66-246810 R 13');
        $this->makeClaim($claim['profile_id'], '65-246810 R 13', $holder['profile_id']);

        $this->assertStringContainsString('purged 1', $this->runJob());
        $this->assertFalse($this->exists('users', $claim['user_id']));
        $this->assertFalse($this->exists('tenant_profiles', $claim['profile_id']));
        $this->assertTrue($this->exists('tenant_profiles', $holder['profile_id']));
    }

    /**
     * When the purged registration HELD a number that a confirmed registration claims, the
     * claim keeps pointing at it (no foreign key) and stays open for the administrator, who can
     * now resolve it (IdentityConflictReviewTest).
     */
    public function testPurgingAnUnverifiedHolderLeavesItsClaimantsOpenAndPointingAtIt(): void
    {
        $holder = $this->unverified(50, null, '67-246810 R 13');
        $claimant = $this->factory->tenant('pending', [], '68-246810 R 13');
        $this->makeClaim($claimant['profile_id'], '67-246810 R 13', $holder['profile_id']);

        $this->assertStringContainsString('purged 1', $this->runJob());

        $this->assertFalse($this->exists('tenant_profiles', $holder['profile_id']));
        $row = $this->db->fetchOne('SELECT * FROM tenant_profiles WHERE id = ?', [$claimant['profile_id']]);
        $this->assertNotNull($row);
        $this->assertSame($holder['profile_id'], $row['identity_conflict_profile_id']);
        $this->assertSame('open', $row['identity_conflict_status']);
        $this->assertNull($this->db->fetchValue(
            'SELECT id FROM tenant_profiles WHERE national_id_hash = ?',
            [$this->factory->hasher()->lookup('67-246810 R 13', Hasher::KIND_NATIONAL_ID)],
        ), 'nobody holds the number any more');
    }

    public function testTheSchedulerDiscoversAndAuditsTheJob(): void
    {
        $container = $this->container();
        $runner = new JobRunner($container, self::BASE_PATH . '/app/Jobs');
        $jobs = $runner->discover();
        $this->assertInstanceOf(PurgeUnverifiedRegistrationsJob::class, $jobs['purge-unverified-registrations'] ?? null);

        [$ok] = $runner->run($jobs['purge-unverified-registrations']);
        $this->assertTrue($ok);
        $this->assertAudited('cron.run', 'success', 'purge-unverified-registrations');
    }
}
