<?php

declare(strict_types=1);

namespace Tests\Feature\KeyRotation;

use App\Core\Hasher;
use App\Repositories\TenancyRepository;
use Tests\Support\AccountsFactory;
use Tests\Support\CertificateFactory;
use Tests\Support\FeatureTestCase;
use Tests\Support\TenancyFactory;

/**
 * FR12 / POTVMS.md §5.15 key rotation (open item "a tool to rotate encryption keys"), end to
 * end through the real kernel: after KeyRotationService has rotated APP_KEY and HASH_PEPPER,
 * the application running with the new keys (as it does once bin/rotate-keys.php has rewritten
 * env.php) still verifies a certificate by its QR token (§5.8), finds a tenant by national ID
 * (§5.5 lookup, TC25), shows the tenant their own decrypted profile and links an invitation by
 * national ID; open password reset links no longer work. With the old keys nothing matches.
 * Also: an invitation made through the landlord flow now stores its national ID encrypted
 * (tenancies.invited_national_id_encrypted), which is what lets the rotation recompute its hash.
 */
final class RotatedApplicationTest extends FeatureTestCase
{
    use RotatesKeys;

    public function testTheApplicationWorksWithTheRotatedKeysAndNotWithTheOldOnes(): void
    {
        if ($this->rotationService()->legacyHashes() !== []) {
            $this->markTestSkipped('The shared test database holds committed legacy hashes; a pepper rotation would be refused.');
        }
        $certificates = new CertificateFactory($this->factory);
        $scenario = $certificates->scenario();
        $certificate = $certificates->certificate($scenario);
        $tenant = $scenario['tenant'];
        $name = $this->factory->crypto()->decrypt((string) $this->db->fetchValue(
            'SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?',
            [$tenant['profile_id']],
        ));
        $tenancies = new TenancyFactory($this->factory);
        $landlord = $tenancies->landlord();
        $this->actingAs($landlord['landlord_id'])->post('/landlord/tenancies', [
            'property_id' => $landlord['property_id'],
            'unit_id' => '',
            'identify_by' => 'national_id',
            'tenant_identifier' => '45-678901 d 23',
            'start_date' => date('Y-m-d', strtotime('+7 days')),
            'end_date' => date('Y-m-d', strtotime('+372 days')),
            'intent' => 'send',
        ])->assertRedirect();
        $invite = $tenancies->latestOn($landlord['property_id']);
        $this->assertNull($invite['tenant_profile_id']);
        $this->assertSame('45678901D23', $this->factory->crypto()->decrypt((string) $invite['invited_national_id_encrypted']));
        $resetToken = (new AccountsFactory($this->factory))->resetToken($tenant['user_id']);

        [$newKeyring] = $this->freshKeyring();
        $newHasher = new Hasher(Hasher::generatePepper());
        $this->rotationService()->rotate($this->installedKeyring(), $newKeyring, $this->installedHasher(), $newHasher);

        $this->asGuest()->get('/verify/' . $certificate['token'])->assertOk()->assertSee('Not found');

        $this->useKeys($newKeyring, $newHasher);
        $this->asGuest()->get('/verify/' . $certificate['token'])->assertOk()->assertSee('Valid')->assertSee($certificate['reference']);
        $this->actingAs($landlord['landlord_id'])
            ->post('/landlord/tenant-lookup', ['by' => 'national_id', 'query' => $tenant['national_id']])
            ->assertOk()
            ->assertSee('Tenant found')
            ->assertSee($tenant['tvms_reference']);
        $this->actingAs($tenant['user_id'])->get('/tenant/profile')->assertOk()->assertSee($tenant['tvms_reference'])->assertSee($name);
        $this->asGuest()->get('/recover/' . $resetToken)->assertOk()->assertSee('Link not valid');

        $invites = $this->factory->container->get(TenancyRepository::class);
        $this->assertSame(
            [$invite['id']],
            array_column($invites->unclaimedInvitesForNationalIdHash($newHasher->lookup('45-678901 D 23', Hasher::KIND_NATIONAL_ID)), 'id'),
            'Registering with that national ID still finds the invitation.',
        );
    }
}
