<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancies;

use App\Core\Hasher;
use App\Core\RequestContext;
use App\Services\Dashboards\LandlordPropertyName;
use App\Services\TenancyService;
use Tests\Support\FeatureTestCase;
use Tests\Support\TenancyFactory;

/**
 * FR6 / O2 / §5.5 / §6.1 step 2 — a landlord creates a tenancy on a property (or unit) its
 * institution manages and invites the tenant by POTVMS reference or national ID; TC13-style
 * missing/invalid field validation; §4.2 separation (no tenancies on another institution's
 * property); §5.13 every create/invite audited in the same transaction.
 */
final class LandlordTenancyCreateTest extends FeatureTestCase
{
    private TenancyFactory $tenancies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenancies = new TenancyFactory($this->factory);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function form(string $propertyId, array $overrides = []): array
    {
        return $overrides + [
            'property_id' => $propertyId,
            'unit_id' => '',
            'identify_by' => 'reference',
            'tenant_identifier' => '',
            'start_date' => date('Y-m-d', strtotime('+7 days')),
            'end_date' => date('Y-m-d', strtotime('+372 days')),
            'intent' => 'send',
        ];
    }

    public function testCreateFormListsOnlyOwnPropertiesAndUnits(): void
    {
        $mine = $this->tenancies->landlord();
        $multi = $this->tenancies->multiProperty($mine['institution_id'], $mine['landlord_id']);
        $this->tenancies->unit($multi, $mine['landlord_id'], 'Flat 7');
        $other = $this->tenancies->landlord();
        $myStand = (string) $this->db->fetchValue('SELECT stand_number FROM properties WHERE id = ?', [$mine['property_id']]);
        $otherStand = (string) $this->db->fetchValue('SELECT stand_number FROM properties WHERE id = ?', [$other['property_id']]);

        $this->actingAs($mine['landlord_id'])->get('/landlord/tenancies/new')
            ->assertOk()
            // Stands read as names in the property list ("Stand 12AB, …"), never in registry capitals.
            ->assertSee(LandlordPropertyName::display($myStand))
            ->assertSee('Flat 7')
            ->assertDontSee(LandlordPropertyName::display($otherStand))
            ->assertDontSee($otherStand)
            ->assertSeeRaw('name="_token"');
        $this->assertAudited('tenancy.create_form', 'success');
    }

    public function testCreateAndSendByPotvmsReference(): void
    {
        $l = $this->tenancies->landlord();
        $tenant = $this->factory->tenant();

        $response = $this->actingAs($l['landlord_id'])
            ->post('/landlord/tenancies', $this->form($l['property_id'], ['tenant_identifier' => strtolower($tenant['tvms_reference'])]));

        $tenancy = $this->tenancies->latestOn($l['property_id']);
        $response->assertRedirect('/landlord/tenancies/' . $tenancy['id']);
        $this->assertSame('awaiting_tenant_confirmation', $tenancy['status']);
        $this->assertSame($tenant['profile_id'], $tenancy['tenant_profile_id']);
        $this->assertNull($tenancy['invited_national_id_hash']);
        $this->assertSame($l['institution_id'], $tenancy['landlord_institution_id']);
        $this->assertSame($l['landlord_id'], $tenancy['created_by']);
        $this->assertMatchesRegularExpression('/^TN-[A-Z2-9]{4}-[A-Z2-9]{4}$/', (string) $tenancy['reference']);
        $this->assertSame(
            [['from_status' => null, 'to_status' => 'draft'], ['from_status' => 'draft', 'to_status' => 'awaiting_tenant_confirmation']],
            array_map(
                static fn (array $h): array => ['from_status' => $h['from_status'], 'to_status' => $h['to_status']],
                $this->tenancies->history((string) $tenancy['id']),
            ),
        );
        $this->assertAudited('tenancy.create', 'success', (string) $tenancy['id']);
        $this->assertAudited('tenancy.invite', 'success', (string) $tenancy['id']);

        $response->follow()->assertOk()->assertSee((string) $tenancy['reference'])->assertSee('invitation sent');
    }

    public function testSaveAsDraftDoesNotInvite(): void
    {
        $l = $this->tenancies->landlord();
        $tenant = $this->factory->tenant();

        $this->actingAs($l['landlord_id'])
            ->post('/landlord/tenancies', $this->form($l['property_id'], [
                'tenant_identifier' => $tenant['tvms_reference'],
                'intent' => 'draft',
                'end_date' => '',
            ]))
            ->assertRedirect();

        $tenancy = $this->tenancies->latestOn($l['property_id']);
        $this->assertSame('draft', $tenancy['status']);
        $this->assertNull($tenancy['end_date']);
        $this->assertCount(1, $this->tenancies->history((string) $tenancy['id']));
        $this->assertAudited('tenancy.create', 'success', (string) $tenancy['id']);
        $this->assertSame(0, $this->auditCount('tenancy.invite'));
    }

    public function testInviteByNationalIdMatchesRegisteredTenantWhateverTheFormatting(): void
    {
        $l = $this->tenancies->landlord();
        $tenant = $this->factory->tenant('identity_checked', [], '42-555666 K 17');

        $this->actingAs($l['landlord_id'])
            ->post('/landlord/tenancies', $this->form($l['property_id'], ['identify_by' => 'national_id', 'tenant_identifier' => '42555666k17']))
            ->assertRedirect();

        $tenancy = $this->tenancies->latestOn($l['property_id']);
        $this->assertSame($tenant['profile_id'], $tenancy['tenant_profile_id']);
        $this->assertNull($tenancy['invited_national_id_hash']);
    }

    public function testInviteByUnregisteredNationalIdStoresOnlyTheHash(): void
    {
        $l = $this->tenancies->landlord();

        $this->actingAs($l['landlord_id'])
            ->post('/landlord/tenancies', $this->form($l['property_id'], ['identify_by' => 'national_id', 'tenant_identifier' => '45-678901 D 23']))
            ->assertRedirect();

        $tenancy = $this->tenancies->latestOn($l['property_id']);
        $this->assertSame('awaiting_tenant_confirmation', $tenancy['status']);
        $this->assertNull($tenancy['tenant_profile_id']);
        $this->assertSame($this->factory->hasher()->lookup('45 678901 D 23', Hasher::KIND_NATIONAL_ID), $tenancy['invited_national_id_hash']);
        $this->assertStringNotContainsString('678901', (string) json_encode($this->auditEntries('tenancy.create')));

        $this->get('/landlord/tenancies/' . $tenancy['id'])->assertOk()->assertSee('not yet registered');
    }

    public function testInvitationToUnregisteredIdIsLinkedByTheContractMethod(): void
    {
        $l = $this->tenancies->landlord();
        $this->actingAs($l['landlord_id'])
            ->post('/landlord/tenancies', $this->form($l['property_id'], ['identify_by' => 'national_id', 'tenant_identifier' => '45-678901 D 23']));
        $tenancy = $this->tenancies->latestOn($l['property_id']);
        $this->assertSame('45678901D23', $this->factory->crypto()->decrypt((string) $tenancy['invited_national_id_encrypted']));

        $newTenant = $this->factory->tenant('pending', [], '45-678901 D 23');
        $container = $this->container();
        $container->get(RequestContext::class)->setCli('registration-test');
        $linked = $container->get(TenancyService::class)
            ->linkInvitesForNewTenant($newTenant['profile_id'], (string) $tenancy['invited_national_id_hash']);

        $this->assertSame(1, $linked);
        // A pending identity (e.g. linked by a change approval) sees the invitation and may
        // decline it, but §12.3 can confirm only after an administrator checks their identity.
        $this->actingAs($newTenant['user_id'])->get('/tenant/tenancies/' . $tenancy['id'])
            ->assertOk()
            ->assertSee('Decline tenancy')
            ->assertSee('must be checked by an administrator')
            ->assertDontSee('Confirm tenancy');
    }

    /**
     * The invitation is linked when an administrator checks the new tenant's identity — the
     * only place a new registration receives invitations (registration oracle [Blueprint
     * decision, RegistrationService]) — and the tenant can then confirm it.
     */
    public function testInvitationToUnregisteredIdIsLinkedWhenTheTenantsIdentityIsChecked(): void
    {
        $l = $this->tenancies->landlord();
        $this->actingAs($l['landlord_id'])
            ->post('/landlord/tenancies', $this->form($l['property_id'], ['identify_by' => 'national_id', 'tenant_identifier' => '45-678901 D 23']));
        $tenancy = $this->tenancies->latestOn($l['property_id']);
        $newTenant = $this->factory->tenant('pending', [], '45-678901 D 23');
        $this->assertNull($this->tenancies->latestOn($l['property_id'])['tenant_profile_id']);

        $this->asGuest()->actingAs($this->factory->user('platform_admin'))
            ->post('/admin/identity/' . $newTenant['profile_id'] . '/check')->assertRedirect();

        $this->assertSame($newTenant['profile_id'], $this->tenancies->latestOn($l['property_id'])['tenant_profile_id']);
        $this->asGuest()->actingAs($newTenant['user_id'])->get('/tenant/tenancies/' . $tenancy['id'])
            ->assertOk()
            ->assertSee('Confirm tenancy');
    }

    /**
     * A national ID resolves only to a registration that confirmed its email: an unconfirmed
     * one (the purge job may delete it) or a number held only as an identity-conflict claim
     * never receives the invitation, which waits unclaimed for the identity check.
     */
    public function testInviteByNationalIdNeverAttachesToAnUnconfirmedOrConflictedRegistration(): void
    {
        $l = $this->tenancies->landlord();
        $unconfirmed = $this->factory->tenant('pending', [], '46-678901 D 23');
        $this->db->run("UPDATE users SET status = 'pending', email_verified_at = NULL WHERE id = ?", [$unconfirmed['user_id']]);
        $holder = $this->factory->tenant('identity_checked');
        $claimant = $this->factory->tenant('pending', [
            'national_id_hash' => null,
            'national_id_encrypted' => $this->factory->crypto()->encrypt('47-678901 D 23'),
            'claimed_identity_hash' => $this->factory->hasher()->lookup('47-678901 D 23', Hasher::KIND_NATIONAL_ID),
            'claimed_identity_kind' => 'national_id',
            'identity_conflict_profile_id' => $holder['profile_id'],
            'identity_conflict_status' => 'open',
        ]);

        foreach (['46-678901 D 23', '47-678901 D 23'] as $number) {
            $this->actingAs($l['landlord_id'])
                ->post('/landlord/tenancies', $this->form($l['property_id'], [
                    'identify_by' => 'national_id',
                    'tenant_identifier' => $number,
                    'start_date' => date('Y-m-d', strtotime($number === '46-678901 D 23' ? '+7 days' : '+400 days')),
                    'end_date' => date('Y-m-d', strtotime($number === '46-678901 D 23' ? '+100 days' : '+500 days')),
                ]))
                ->assertRedirect();
            $tenancy = $this->db->fetchOne(
                'SELECT tenant_profile_id FROM tenancies WHERE property_id = ? AND invited_national_id_hash = ?',
                [$l['property_id'], $this->factory->hasher()->lookup($number, Hasher::KIND_NATIONAL_ID)],
            );
            $this->assertNotNull($tenancy, "an invitation by national ID {$number}");
            $this->assertNull($tenancy['tenant_profile_id'], $number);
        }
        $this->assertSame(0, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM tenancies WHERE tenant_profile_id IN (?, ?)',
            [$unconfirmed['profile_id'], $claimant['profile_id']],
        ));
    }

    /**
     * Registration oracle: an email-confirmed self-registration whose identity no administrator
     * has checked yet is treated like an unknown number. The invitation waits by hash (so an
     * impostor who registered someone else's free number never sees that person's tenancies) and
     * is linked only when an administrator checks the identity.
     */
    public function testInviteByNationalIdWaitsForTheIdentityCheckOfAConfirmedRegistrant(): void
    {
        $l = $this->tenancies->landlord();
        $registrant = $this->factory->tenant('pending', [], '48-678901 D 23');
        $this->db->run("UPDATE users SET status = 'active', email_verified_at = NOW() WHERE id = ?", [$registrant['user_id']]);

        $this->actingAs($l['landlord_id'])
            ->post('/landlord/tenancies', $this->form($l['property_id'], ['identify_by' => 'national_id', 'tenant_identifier' => '48-678901 D 23']))
            ->assertRedirect();
        $hash = $this->factory->hasher()->lookup('48-678901 D 23', Hasher::KIND_NATIONAL_ID);
        $tenancy = $this->db->fetchOne('SELECT id, tenant_profile_id FROM tenancies WHERE invited_national_id_hash = ?', [$hash]);
        $this->assertNotNull($tenancy);
        $this->assertNull($tenancy['tenant_profile_id'], 'not attached before the identity check');

        $this->actingAs($registrant['user_id'])->get('/tenant/tenancies')->assertOk()->assertDontSee('12 Test Avenue');

        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin)->post('/admin/identity/' . $registrant['profile_id'] . '/check')->assertRedirect();
        $this->assertSame(
            $registrant['profile_id'],
            $this->db->fetchValue('SELECT tenant_profile_id FROM tenancies WHERE id = ?', [$tenancy['id']]),
            'linked at the identity check',
        );
    }

    /**
     * Review finding [GAP] "The property page's New tenancy link cannot pre-select the
     * property": ?property=<id> pre-selects one of the institution's own properties and is
     * ignored for anything else (another institution's property, a malformed value).
     */
    public function testPropertyQueryPreselectsOnlyAnOwnProperty(): void
    {
        $mine = $this->tenancies->landlord();
        $second = $this->factory->property($mine['institution_id'], $mine['landlord_id']);
        $other = $this->tenancies->landlord();
        $otherStand = (string) $this->db->fetchValue('SELECT stand_number FROM properties WHERE id = ?', [$other['property_id']]);
        $this->actingAs($mine['landlord_id']);

        $body = $this->get('/landlord/tenancies/new', ['property' => $second])->assertOk()->body();
        $this->assertStringContainsString('value="' . $second . '" selected', $body);
        $this->assertSame(1, substr_count($body, '" selected>'));
        $entries = $this->auditEntries('tenancy.create_form');
        $this->assertSame($second, json_decode((string) end($entries)['context'], true)['preselected_property_id']);

        $ignored = [$other['property_id'], 'not-a-uuid', null];
        foreach ($ignored as $value) {
            $body = $this->get('/landlord/tenancies/new', $value === null ? [] : ['property' => $value])->assertOk()
                ->assertDontSee($otherStand)
                ->assertDontSee($other['property_id'])
                ->body();
            $this->assertStringNotContainsString('" selected>', $body, (string) $value);
        }
        $entries = $this->auditEntries('tenancy.create_form');
        $this->assertNull(json_decode((string) end($entries)['context'], true)['preselected_property_id']);
    }

    /**
     * Review finding [GAP]: the property page's "New tenancy" link carries the property.
     */
    public function testPropertyPageLinksToTheFormWithThePropertyPreselected(): void
    {
        $l = $this->tenancies->landlord();

        $this->actingAs($l['landlord_id'])->get('/landlord/properties/' . $l['property_id'])->assertOk()
            ->assertSeeRaw('/landlord/tenancies/new?property=' . $l['property_id'] . '">New tenancy</a>');
    }

    public function testUnknownReferenceIsRejected(): void
    {
        $l = $this->tenancies->landlord();

        $this->actingAs($l['landlord_id'])
            ->get('/landlord/tenancies/new');
        $this->post('/landlord/tenancies', $this->form($l['property_id'], ['tenant_identifier' => 'TV-ZZZZ-ZZZZ']))
            ->assertRedirect()
            ->follow()
            ->assertSee('No tenant has that POTVMS reference');
        $this->assertSame([], $this->tenancies->latestOn($l['property_id']));
    }

    public function testMalformedNationalIdIsRejected(): void
    {
        $l = $this->tenancies->landlord();

        $this->actingAs($l['landlord_id'])
            ->post('/landlord/tenancies', $this->form($l['property_id'], ['identify_by' => 'national_id', 'tenant_identifier' => 'not-an-id']));

        $this->assertSame([], $this->tenancies->latestOn($l['property_id']));
    }

    public function testMissingFieldsAndEndBeforeStartAreRejected(): void
    {
        $l = $this->tenancies->landlord();
        $tenant = $this->factory->tenant();
        $this->actingAs($l['landlord_id']);

        $this->post('/landlord/tenancies', ['intent' => 'send'])
            ->assertRedirect('/landlord/tenancies/new')
            ->follow()
            ->assertSee('Property is required.')
            ->assertSee('Start date is required.');

        $this->post('/landlord/tenancies', $this->form($l['property_id'], [
            'tenant_identifier' => $tenant['tvms_reference'],
            'start_date' => '2026-10-01',
            'end_date' => '2026-09-30',
        ]))->assertRedirect('/landlord/tenancies/new')->follow()->assertSee('End date must not be before start date.');

        $this->assertSame([], $this->tenancies->latestOn($l['property_id']));
        $this->assertSame(0, $this->auditCount('tenancy.create'));
    }

    public function testUnitIsRequiredForMultiPropertyAndForbiddenForSingle(): void
    {
        $l = $this->tenancies->landlord();
        $tenant = $this->factory->tenant();
        $multi = $this->tenancies->multiProperty($l['institution_id'], $l['landlord_id']);
        $unit = $this->tenancies->unit($multi, $l['landlord_id'], 'Flat 2');
        $inactive = $this->tenancies->unit($multi, $l['landlord_id'], 'Flat 9', 'single', 'inactive');
        $otherMulti = $this->tenancies->multiProperty($l['institution_id'], $l['landlord_id']);
        $foreignUnit = $this->tenancies->unit($otherMulti, $l['landlord_id'], 'Flat 1');
        $this->actingAs($l['landlord_id'])->get('/landlord/tenancies/new');
        $ref = ['tenant_identifier' => $tenant['tvms_reference']];

        $this->post('/landlord/tenancies', $this->form($multi, $ref))->follow()->assertSee('let per unit');
        $this->post('/landlord/tenancies', $this->form($multi, $ref + ['unit_id' => $foreignUnit]))->follow()->assertSee('Choose an active unit');
        $this->post('/landlord/tenancies', $this->form($multi, $ref + ['unit_id' => $inactive]))->follow()->assertSee('Choose an active unit');
        $this->post('/landlord/tenancies', $this->form($l['property_id'], $ref + ['unit_id' => $unit]))->follow()->assertSee('let as a whole');
        $this->assertSame([], $this->tenancies->latestOn($multi));
        $this->assertSame([], $this->tenancies->latestOn($l['property_id']));

        $this->post('/landlord/tenancies', $this->form($multi, $ref + ['unit_id' => $unit]))->assertRedirect();
        $this->assertSame($unit, $this->tenancies->latestOn($multi)['unit_id']);
    }

    public function testTenanciesMayBeRecordedOnNonEndorsedProperties(): void
    {
        $l = $this->tenancies->landlord(['endorsement_status' => 'pending']);
        $tenant = $this->factory->tenant();

        $this->actingAs($l['landlord_id'])
            ->post('/landlord/tenancies', $this->form($l['property_id'], ['tenant_identifier' => $tenant['tvms_reference']]))
            ->assertRedirect();

        $this->assertSame('awaiting_tenant_confirmation', $this->tenancies->latestOn($l['property_id'])['status']);
    }

    public function testCannotCreateOnAnotherInstitutionsPropertyEvenWithItsId(): void
    {
        $mine = $this->tenancies->landlord();
        $other = $this->tenancies->landlord();
        $tenant = $this->factory->tenant();

        $this->actingAs($mine['landlord_id'])
            ->post('/landlord/tenancies', $this->form($other['property_id'], ['tenant_identifier' => $tenant['tvms_reference']]))
            ->assertForbidden();

        $this->assertSame([], $this->tenancies->latestOn($other['property_id']));
        $this->assertAudited('security.access_denied', 'denied');
        $this->assertSame(0, $this->auditCount('tenancy.create'));
    }

    public function testDraftCanBeEditedUntilSent(): void
    {
        $l = $this->tenancies->landlord();
        $tenant = $this->factory->tenant();
        $draft = $this->tenancies->tenancy($l['property_id'], $tenant['profile_id'], ['status' => 'draft', 'start_date' => '2026-11-01']);
        $this->actingAs($l['landlord_id']);

        $this->get('/landlord/tenancies/' . $draft . '/edit')->assertOk()->assertSee('Save draft');
        $this->assertAudited('tenancy.view', 'success', $draft);
        $this->put('/landlord/tenancies/' . $draft, ['start_date' => '2026-12-01', 'end_date' => '2027-11-30', 'unit_id' => ''])
            ->assertRedirect('/landlord/tenancies/' . $draft);
        $row = $this->tenancies->row($draft);
        $this->assertSame('2026-12-01', $row['start_date']);
        $this->assertSame('2027-11-30', $row['end_date']);
        $this->assertAudited('tenancy.update', 'success', $draft);

        $this->put('/landlord/tenancies/' . $draft, ['start_date' => '2026-12-01', 'end_date' => '2026-11-01'])
            ->assertRedirect('/landlord/tenancies/' . $draft . '/edit');

        $active = $this->tenancies->tenancy($l['property_id'], $this->factory->tenant()['profile_id'], [
            'start_date' => '2020-01-01',
            'end_date' => '2020-12-31',
            'status' => 'ended',
        ]);
        $this->get('/landlord/tenancies/' . $active . '/edit')->assertRedirect();
        $this->put('/landlord/tenancies/' . $active, ['start_date' => '2020-02-01', 'end_date' => ''])->assertRedirect();
        $this->assertSame('2020-01-01', $this->tenancies->row($active)['start_date']);
    }
}
