<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use Tests\Support\AccountsFactory;
use Tests\Support\FeatureTestCase;

/**
 * The tenant's own identity profile — FR5 (§5.4: view own profile and trust tier; a verified
 * identity field is never edited directly, only through a review request), TC15 (record
 * level: another tenant's change request is refused and audited).
 */
final class TenantProfileTest extends FeatureTestCase
{
    private AccountsFactory $accounts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accounts = new AccountsFactory($this->factory);
    }

    public function testTenantSeesOwnProfileWithMaskedIdentityAndTierExplanation(): void
    {
        $tenant = $this->factory->tenant('identity_checked', [], '63-654321 T 77');
        $page = $this->actingAs($tenant['user_id'])->get('/tenant/profile')->assertOk()
            ->assertSee($tenant['tvms_reference'])
            ->assertSee('••••••••T77')
            ->assertDontSee('63654321T77')
            ->assertDontSee('63-654321 T 77')
            ->assertSee('Identity checked')
            ->assertSee('Tenancy confirmed')
            ->assertSee('Biometric verified')
            ->assertSee('Ask for an identity change');
        $this->assertStringContainsString('Test Tenant', $page->body());
        $this->assertAudited('tenant.profile.view', 'success', $tenant['profile_id']);
    }

    public function testIdentityFieldsCannotBeEditedDirectly(): void
    {
        $tenant = $this->factory->tenant('identity_checked');
        $this->actingAs($tenant['user_id']);
        $this->put('/tenant/profile', ['full_name' => 'Changed Directly'])->assertStatus(405);
        $this->post('/tenant/profile', ['full_name' => 'Changed Directly'])->assertStatus(405);
    }

    public function testTenantSubmitsAChangeRequestThatIsStoredEncrypted(): void
    {
        $tenant = $this->factory->tenant('identity_checked');
        $this->actingAs($tenant['user_id']);
        $this->post('/tenant/profile/change-requests', [
            'field' => 'full_name',
            'new_value' => 'Tendai   Rufaro Moyo',
            'reason' => 'Middle name added on my new ID card',
        ])->assertRedirect('/tenant/profile')->follow()
            ->assertSee('Change request for your full name submitted')->assertSee($tenant['tvms_reference']);

        $row = $this->db->fetchOne('SELECT * FROM identity_change_requests WHERE tenant_profile_id = ?', [$tenant['profile_id']]);
        $this->assertSame('pending', $row['status']);
        $this->assertStringNotContainsString('Rufaro', (string) $row['new_value_encrypted']);
        $this->assertSame('Tendai Rufaro Moyo', $this->factory->crypto()->decrypt((string) $row['new_value_encrypted']));
        $this->assertAudited('identity.change.request', 'success', (string) $row['id']);
        $this->assertStringNotContainsString('Rufaro', (string) $this->auditEntries('identity.change.request')[0]['context']);

        // The profile itself is unchanged until an administrator approves.
        $name = $this->db->fetchValue('SELECT full_name_encrypted FROM tenant_profiles WHERE id = ?', [$tenant['profile_id']]);
        $this->assertStringStartsWith('Test Tenant', $this->factory->crypto()->decrypt((string) $name));

        // One pending request per field.
        $this->post('/tenant/profile/change-requests', [
            'field' => 'full_name',
            'new_value' => 'Another Name Again',
            'reason' => 'Changed my mind about it',
        ])->assertRedirect('/tenant/profile')->follow()->assertSee('already have a pending request');
    }

    public function testChangeRequestsAreValidated(): void
    {
        $tenant = $this->factory->tenant('identity_checked', [], '44-444444 D 44');
        $this->actingAs($tenant['user_id']);
        $cases = [
            [['field' => 'national_id', 'new_value' => 'abc', 'reason' => 'New ID card issued'], 'format 63-123456 A 42'],
            [['field' => 'national_id', 'new_value' => '44 444444 d 44', 'reason' => 'New ID card issued'], 'same as the one on your profile'],
            [['field' => 'passport', 'new_value' => '!!', 'reason' => 'New passport issued'], '6 to 12 letters'],
            [['field' => 'full_name', 'new_value' => 'Ok New Name', 'reason' => 'short'], 'Reason must be at least 10 characters.'],
            [
                ['field' => 'date_of_birth', 'new_value' => '1990-01-01', 'reason' => 'Not an identity field'],
                'Detail to change has an invalid value.',
            ],
        ];
        foreach ($cases as [$input, $message]) {
            $this->post('/tenant/profile/change-requests', $input)->assertRedirect('/tenant/profile')->follow()->assertSee($message);
        }
        $count = $this->db->fetchValue('SELECT COUNT(*) FROM identity_change_requests WHERE tenant_profile_id = ?', [$tenant['profile_id']]);
        $this->assertSame(0, (int) $count);
    }

    /**
     * Review finding [MEDIUM] "identity change request is an existence oracle": the tenant was
     * told a proposed number was "already registered to another POTVMS profile". Now a
     * well-formed number is accepted the same way whether or not another profile holds it;
     * the clash is found at administrator review (IdentityReviewTest).
     */
    public function testATakenIdentityNumberIsAcceptedExactlyLikeAFreeOne(): void
    {
        $this->factory->tenant('identity_checked', [], '55-555555 E 55');
        $asker = $this->factory->tenant('identity_checked', [], '44-444444 D 44');
        $control = $this->factory->tenant('identity_checked', [], '77-777777 G 77');
        $answers = [];
        foreach ([[$asker, '55-555555 E 55'], [$control, '88-888888 H 88']] as [$tenant, $number]) {
            $page = $this->asGuest()->actingAs($tenant['user_id'])->post('/tenant/profile/change-requests', [
                'field' => 'national_id',
                'new_value' => $number,
                'reason' => 'New ID card issued last month',
            ])->assertRedirect('/tenant/profile')->follow()
                ->assertSee('Change request for your national id number submitted')
                ->assertDontSee('already registered')
                ->assertDontSee('another POTVMS profile')
                ->assertDontSee('alert-error')->body();
            $this->assertSame('pending', $this->db->fetchValue(
                'SELECT status FROM identity_change_requests WHERE tenant_profile_id = ? AND field = ?',
                [$tenant['profile_id'], 'national_id'],
            ));
            // Same answer apart from the tenant's own reference and the submission time.
            $this->assertSame(1, preg_match('#<div class="alert alert-success" role="status">(.*?)</div>#s', $page, $m));
            $answers[] = (string) preg_replace('/submitted on .+? \(profile [^)]+\)/', 'submitted on T (profile R)', $m[1]);
        }
        $this->assertSame($answers[0], $answers[1]);
        $this->assertSame(2, $this->auditCount('identity.change.request'));
    }

    public function testTenantViewsOwnRequestButNotAnotherTenants(): void
    {
        $alice = $this->factory->tenant('identity_checked');
        $bob = $this->factory->tenant('identity_checked');
        $request = $this->accounts->changeRequest($alice['profile_id'], 'national_id', '66-123456 F 66');

        $this->actingAs($alice['user_id'])->get('/tenant/profile/change-requests/' . $request)->assertOk()
            ->assertSee('••••••••F66')->assertDontSee('66-123456 F 66');
        $this->assertAudited('identity.change.view', 'success', $request);

        $this->asGuest()->actingAs($bob['user_id'])->get('/tenant/profile/change-requests/' . $request)->assertForbidden();
        $this->assertAudited('security.access_denied', 'denied');
    }

    public function testDecisionsAppearInTheTenantsHistory(): void
    {
        $tenant = $this->factory->tenant('identity_checked');
        $this->accounts->changeRequest($tenant['profile_id'], 'passport', 'FN998877', 'rejected');
        $this->actingAs($tenant['user_id'])->get('/tenant/profile')->assertOk()->assertSee('Passport number')->assertSee('Rejected');
    }
}
