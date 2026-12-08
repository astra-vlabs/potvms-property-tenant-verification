<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Services\Settings;
use Tests\Support\FeatureTestCase;

/**
 * Platform settings — §5.14 (reference data / certificate validity period editable by the
 * administrator), TC13 (server-side range validation), every change audited with old and
 * new values.
 */
final class AdminSettingsTest extends FeatureTestCase
{
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->factory->user('platform_admin');
    }

    /**
     * @return array<string, string>
     */
    private function current(): array
    {
        $values = [];
        foreach ($this->db->fetchAll('SELECT `key`, value FROM settings') as $row) {
            $values[(string) $row['key']] = (string) $row['value'];
        }

        return $values;
    }

    public function testSettingsPageShowsEveryEditableValue(): void
    {
        $this->actingAs($this->admin)->get('/admin/settings')->assertOk()
            ->assertSee('Certificate validity')->assertSee('Longest ZRP access grant')->assertSee('Rating retention')
            ->assertSee('Access review after')->assertSee('Consent code lifetime')->assertSeeRaw('name="_method" value="PUT"')
            ->assertSeeRaw('name="consent_token_hours"')->assertSeeRaw('name="zrp_max_access_days"');
        $this->assertAudited('settings.view', 'success');
    }

    /**
     * The limits sit in grouped cards with their unit beside each field, and one save bar saves the
     * whole page; the page copy carries no blueprint section numbers and no generated labels.
     */
    public function testSettingsAreGroupedWithUnitsAndOneSaveBar(): void
    {
        $body = $this->actingAs($this->admin)->get('/admin/settings')->assertOk()
            ->assertSee('Certificates and checks')->assertSee('ZRP investigative access')->assertSee('Ratings')
            ->assertDontSee('Zrp max access days')->assertSeeRaw('class="sr-only">Label for kyc</label>')
            ->body();
        $main = substr($body, (int) strpos($body, '<main'));

        $this->assertSame(1, substr_count($main, 'type="submit"'), 'one save button for the page');
        $this->assertStringContainsString('class="ws-admin-savebar"', $main);
        $this->assertMatchesRegularExpression('#name="zrp_max_access_days"[^>]*>\s*<span class="ws-admin-unit"[^>]*>days</span>#', $main);
        $this->assertStringNotContainsString('§', strip_tags($main));
    }

    public function testAdministratorChangesSettingsAndEachChangeIsAudited(): void
    {
        $values = $this->current();
        $old = $values['certificate_validity_days'];
        $new = $old === '60' ? '45' : '60';
        $values['certificate_validity_days'] = $new;
        $values['inactive_account_days'] = '120';

        $this->actingAs($this->admin);
        $this->put('/admin/settings', $values)->assertRedirect('/admin/settings')->follow()
            ->assertSee('Saved 2 changes: Certificate validity and Access review after.');

        $row = $this->db->fetchOne("SELECT value, updated_by FROM settings WHERE `key` = 'certificate_validity_days'");
        $this->assertSame($new, $row['value']);
        $this->assertSame($this->admin, $row['updated_by']);
        $this->assertAudited('settings.update', 'success', 'certificate_validity_days');
        $entry = array_values(array_filter(
            $this->auditEntries('settings.update'),
            static fn (array $e): bool => $e['subject_id'] === 'certificate_validity_days',
        ))[0];
        $this->assertSame(['old' => $old, 'new' => $new], json_decode((string) $entry['context'], true));

        $settings = $this->container()->get(Settings::class);
        $this->assertSame((int) $new, $settings->int('certificate_validity_days'));
        $this->assertSame(120, $settings->int('inactive_account_days'));
    }

    public function testValuesOutsideTheirRangesAreRejectedAndNothingChanges(): void
    {
        $before = $this->current();
        $cases = [
            ['certificate_validity_days', '0'],
            ['certificate_validity_days', '366'],
            ['zrp_max_access_days', '31'],
            ['rating_retention_months', '121'],
            ['inactive_account_days', '6'],
            ['consent_token_hours', '721'],
            ['consent_token_hours', 'twelve'],
            ['zrp_max_access_days', ''],
        ];
        $this->actingAs($this->admin);
        foreach ($cases as [$key, $bad]) {
            $values = $before;
            $values[$key] = $bad;
            $this->put('/admin/settings', $values)->assertRedirect('/admin/settings')->follow()->assertSee('Enter a whole number from');
        }
        $this->assertSame($before, $this->current());
        $this->assertSame(0, $this->auditCount('settings.update'));
    }

    /**
     * Current purposes as the form would submit them: code => [label, active ('1' or absent)].
     *
     * @return array<string, array<string, string>>
     */
    private function purposeForm(): array
    {
        $form = [];
        foreach ($this->db->fetchAll('SELECT code, label, active FROM verification_purposes') as $row) {
            $form[(string) $row['code']] = ['label' => (string) $row['label']] + ((int) $row['active'] === 1 ? ['active' => '1'] : []);
        }

        return $form;
    }

    /**
     * @return array<string, array{label: string, active: int, requires_text: int}>
     */
    private function purposes(): array
    {
        $rows = [];
        foreach ($this->db->fetchAll('SELECT code, label, active, requires_text FROM verification_purposes') as $row) {
            $rows[(string) $row['code']] = [
                'label' => (string) $row['label'],
                'active' => (int) $row['active'],
                'requires_text' => (int) $row['requires_text'],
            ];
        }

        return $rows;
    }

    /**
     * Gap §5.14 (reference data): the settings page lists every verification purpose and
     * documents that the three rating criteria are fixed by design [Blueprint decision].
     */
    public function testSettingsPageListsPurposesAndDocumentsTheFixedRatingCriteria(): void
    {
        $page = $this->actingAs($this->admin)->get('/admin/settings')->assertOk()
            ->assertSee('Verification purposes')
            ->assertSeeRaw('/admin/settings" class="form-wide ws-admin-settings"')->assertSeeRaw('role="switch"')
            ->assertSee('Rating criteria')->assertSee('Rent payment')->assertSee('Property care')->assertSee('Lease compliance')
            ->assertSee('fixed by design');
        foreach ($this->purposes() as $code => $purpose) {
            $page->assertSeeRaw('name="purposes[' . $code . '][label]"')->assertSee($purpose['label']);
        }
    }

    /**
     * Gap §5.14: the administrator renames and deactivates purposes; each change is audited as
     * settings.update with the code and old/new values, and a deactivated purpose disappears
     * from the institution verifier's form (§5.7).
     */
    public function testAdministratorRenamesAndDeactivatesPurposesAndEachChangeIsAudited(): void
    {
        $before = $this->purposes();
        $this->assertSame(1, $before['tax_compliance']['active']);
        $form = $this->purposeForm();
        $form['kyc'] = ['label' => '  Know your  customer checks ', 'active' => '1'];
        $form['tax_compliance'] = ['label' => $before['tax_compliance']['label']];

        $this->actingAs($this->admin);
        $this->put('/admin/settings/purposes', ['purposes' => $form])->assertRedirect('/admin/settings')->follow()
            ->assertSee('Saved 2 verification purpose(s)');

        $after = $this->purposes();
        $this->assertSame('Know your customer checks', $after['kyc']['label']);
        $this->assertSame(1, $after['kyc']['active']);
        $this->assertSame(0, $after['tax_compliance']['active']);
        $this->assertSame(1, $after['other']['requires_text']);
        $this->assertSame(2, $this->auditCount('settings.update'));
        $entries = [];
        foreach ($this->auditEntries('settings.update') as $entry) {
            $this->assertSame('verification_purpose', $entry['subject_type']);
            $entries[(string) $entry['subject_id']] = json_decode((string) $entry['context'], true);
        }
        $this->assertSame([
            'code' => 'kyc',
            'old' => ['label' => $before['kyc']['label'], 'active' => $before['kyc']['active'] === 1],
            'new' => ['label' => 'Know your customer checks', 'active' => true],
        ], $entries['kyc']);
        $taxLabel = $before['tax_compliance']['label'];
        $this->assertSame([
            'code' => 'tax_compliance',
            'old' => ['label' => $taxLabel, 'active' => true],
            'new' => ['label' => $taxLabel, 'active' => false],
        ], $entries['tax_compliance']);

        $verifier = $this->factory->user('institution.verifier');
        $this->asGuest()->actingAs($verifier)->get('/institution/verify')->assertOk()
            ->assertSee('Know your customer checks')
            ->assertSeeRaw('value="kyc"')
            ->assertDontSee($before['tax_compliance']['label']);
    }

    /**
     * Gap §5.14: at least one purpose stays active ("other" cannot be switched off when it is
     * the last one), labels are 3–100 characters, and a refused save changes nothing.
     */
    public function testPurposeRulesAreEnforcedAndNothingChangesOnError(): void
    {
        $before = $this->purposes();
        $this->actingAs($this->admin);

        $noneActive = [];
        foreach ($before as $code => $purpose) {
            $noneActive[$code] = ['label' => $purpose['label']];
        }
        $this->put('/admin/settings/purposes', ['purposes' => $noneActive])->assertRedirect('/admin/settings')->follow()
            ->assertSee('At least one verification purpose must stay active.');

        $onlyOther = $noneActive;
        $onlyOther['other']['active'] = '1';
        $this->put('/admin/settings/purposes', ['purposes' => $onlyOther])->assertRedirect('/admin/settings');
        $this->assertSame(1, $this->purposes()['other']['active']);
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM verification_purposes WHERE active = 1'));
        $onlyOther['other'] = ['label' => $before['other']['label']];
        $this->put('/admin/settings/purposes', ['purposes' => $onlyOther])->assertRedirect('/admin/settings')->follow()
            ->assertSee('At least one verification purpose must stay active.');
        $this->assertSame(1, $this->purposes()['other']['active']);
        $this->assertSame(1, $this->purposes()['other']['requires_text']);

        $snapshot = $this->purposes();
        $updates = $this->auditCount('settings.update');
        $bad = $this->purposeForm();
        $bad['kyc']['label'] = 'K';
        $bad['school_enrolment']['label'] = str_repeat('x', 101);
        $bad['tax_compliance'] = ['label' => 'Renamed but refused', 'active' => '1'];
        $this->put('/admin/settings/purposes', ['purposes' => $bad])->assertRedirect('/admin/settings')->follow()
            ->assertSee('Enter a label of 3 to 100 characters');
        $this->assertSame($snapshot, $this->purposes());
        $this->assertSame($updates, $this->auditCount('settings.update'));
    }

    public function testSavingPurposesWithoutChangesWritesNothing(): void
    {
        $this->actingAs($this->admin);
        $this->put('/admin/settings/purposes', ['purposes' => $this->purposeForm()])->assertRedirect('/admin/settings')->follow()
            ->assertSee('No verification purposes were changed.');
        $this->put('/admin/settings/purposes', [])->assertRedirect('/admin/settings')->follow()
            ->assertSee('No verification purposes were changed.');
        $this->assertSame(0, $this->auditCount('settings.update'));
    }

    public function testOnlyTheAdministratorManagesPurposes(): void
    {
        $before = $this->purposes();
        foreach (['institution.verifier', 'institution.auditor', 'tenant', 'landlord'] as $role) {
            $this->asGuest()->actingAs($this->factory->user($role));
            $this->put('/admin/settings/purposes', ['purposes' => ['kyc' => ['label' => 'Hijacked label']]])->assertForbidden();
        }
        $this->assertSame($before, $this->purposes());
        $this->assertSame(0, $this->auditCount('settings.update'));
    }

    /**
     * The settings added with migration 010 (registration verification window, ZRP tenant
     * notice delay and longest deferral) are editable within their ranges and audited; 0 is a
     * valid notice delay ("as soon as access ends").
     */
    public function testRegistrationAndNoticeSettingsAreEditableWithinTheirRanges(): void
    {
        $this->actingAs($this->admin)->get('/admin/settings')->assertOk()
            ->assertSee('Registration link lifetime')->assertSeeRaw('name="registration_verify_hours"')->assertSeeRaw('max="168"')
            ->assertSee('ZRP tenant notice after')->assertSeeRaw('name="zrp_tenant_notice_days"')->assertSeeRaw('min="0"')
            ->assertSee('Longest ZRP notice deferral')->assertSeeRaw('name="zrp_notice_max_deferral_days"');

        $before = $this->current();
        foreach (
            [
                ['registration_verify_hours', '0'],
                ['registration_verify_hours', '169'],
                ['zrp_tenant_notice_days', '-1'],
                ['zrp_tenant_notice_days', '366'],
                ['zrp_notice_max_deferral_days', '0'],
                ['zrp_notice_max_deferral_days', '366'],
            ] as [$key, $bad]
        ) {
            $values = $before;
            $values[$key] = $bad;
            $this->put('/admin/settings', $values)->assertRedirect('/admin/settings')->follow()->assertSee('Enter a whole number from');
        }
        $this->assertSame($before, $this->current());
        $this->assertSame(0, $this->auditCount('settings.update'));

        $values = $before;
        $values['registration_verify_hours'] = '72';
        $values['zrp_tenant_notice_days'] = '0';
        $values['zrp_notice_max_deferral_days'] = '365';
        $this->put('/admin/settings', $values)->assertRedirect('/admin/settings')->follow()->assertSee('Registration link lifetime');

        $settings = $this->container()->get(Settings::class);
        $this->assertSame(72, $settings->int('registration_verify_hours'));
        $this->assertSame(0, $settings->int('zrp_tenant_notice_days'));
        $this->assertSame(365, $settings->int('zrp_notice_max_deferral_days'));
        $this->assertAudited('settings.update', 'success', 'registration_verify_hours');
        $this->assertAudited('settings.update', 'success', 'zrp_tenant_notice_days');
        $this->assertAudited('settings.update', 'success', 'zrp_notice_max_deferral_days');
    }

    public function testSavingWithoutChangesWritesNothing(): void
    {
        $this->actingAs($this->admin);
        $this->put('/admin/settings', $this->current())->assertRedirect('/admin/settings')->follow()->assertSee('No settings were changed.');
        $this->assertSame(0, $this->auditCount('settings.update'));
    }

    /**
     * The settings page is one form: limits and purposes are saved together by PUT /admin/settings,
     * each change audited as before, and a refused value anywhere writes nothing at all.
     */
    public function testLimitsAndPurposesSaveTogetherOrNotAtAll(): void
    {
        $this->actingAs($this->admin);
        $before = $this->current();
        $purposesBefore = $this->purposes();

        $values = $before;
        $values['rating_retention_months'] = $before['rating_retention_months'] === '36' ? '30' : '36';
        $form = $this->purposeForm();
        $form['sim_registration']['label'] = 'SIM card registration';
        $this->put('/admin/settings', $values + ['purposes' => $form])->assertRedirect('/admin/settings')->follow()
            ->assertSee('Saved 2 changes: Rating retention and the sim_registration purpose.');
        $this->assertSame($values['rating_retention_months'], $this->current()['rating_retention_months']);
        $this->assertSame('SIM card registration', $this->purposes()['sim_registration']['label']);
        $this->assertAudited('settings.update', 'success', 'rating_retention_months');
        $this->assertAudited('settings.update', 'success', 'sim_registration');
        $this->assertSame(2, $this->auditCount('settings.update'));

        // A bad limit refuses the purpose change in the same request, and the reverse.
        $snapshot = [$this->current(), $this->purposes()];
        $bad = $values;
        $bad['certificate_validity_days'] = '0';
        $renamed = $this->purposeForm();
        $renamed['kyc']['label'] = 'Renamed but refused';
        $this->put('/admin/settings', $bad + ['purposes' => $renamed])->assertRedirect('/admin/settings')->follow()
            ->assertSee('Enter a whole number from 1 to 365.');
        $noneActive = [];
        foreach ($purposesBefore as $code => $purpose) {
            $noneActive[$code] = ['label' => $purpose['label']];
        }
        $changed = $values;
        $changed['certificate_validity_days'] = $values['certificate_validity_days'] === '45' ? '46' : '45';
        $this->put('/admin/settings', $changed + ['purposes' => $noneActive])->assertRedirect('/admin/settings')->follow()
            ->assertSee('At least one verification purpose must stay active.');
        $this->assertSame($snapshot, [$this->current(), $this->purposes()]);
        $this->assertSame(2, $this->auditCount('settings.update'));
    }
}
