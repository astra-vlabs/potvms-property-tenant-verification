<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * POTVMS.md §7 landlord workspace "audit activity", FR10 views, TC15: a landlord sees the
 * audit entries of their own institution's staff only, read-only, and the view is audited.
 */
final class LandlordActivityTest extends FeatureTestCase
{
    public function testShowsOnlyOwnInstitutionActivity(): void
    {
        $reports = new ReportsFactory($this->factory);
        $mine = $this->factory->activeTenancyScenario();
        $colleague = $this->factory->user('landlord', ['institution_id' => $mine['institution_id'], 'display_name' => 'Colleague Chiedza']);
        $other = $this->factory->activeTenancyScenario();
        $this->db->run("UPDATE users SET display_name = 'Outsider Obert' WHERE id = ?", [$other['landlord_id']]);
        $myReference = (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$mine['tenancy_id']]);
        $otherReference = (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$other['tenancy_id']]);

        $reports->auditEntry('tenancy.create', [
            'actor_user_id' => $mine['landlord_id'], 'actor_institution_id' => $mine['institution_id'], 'actor_role' => 'landlord',
            'subject_type' => 'tenancy', 'subject_id' => $mine['tenancy_id'],
        ]);
        $reports->auditEntry('property.update', [
            'actor_user_id' => $colleague, 'actor_institution_id' => $mine['institution_id'], 'actor_role' => 'landlord',
        ]);
        $reports->auditEntry('tenancy.create', [
            'actor_user_id' => $other['landlord_id'], 'actor_institution_id' => $other['institution_id'], 'actor_role' => 'landlord',
            'subject_type' => 'tenancy', 'subject_id' => $other['tenancy_id'],
        ]);

        $body = $this->actingAs($mine['landlord_id'])->get('/landlord/activity')->assertOk()
            ->assertSee('2 recorded actions')
            ->assertSee($myReference)
            ->assertSee('Colleague Chiedza')
            ->assertDontSee($otherReference)
            ->assertDontSee('Outsider Obert')
            ->body();
        $this->assertStringNotContainsString($mine['tenancy_id'], $body);

        $this->get('/landlord/activity', ['action' => 'property.'])->assertSee('1 recorded action');
    }

    public function testViewIsAuditedAgainstTheInstitution(): void
    {
        $landlord = $this->factory->user('landlord');
        $institution = (string) $this->db->fetchValue('SELECT institution_id FROM users WHERE id = ?', [$landlord]);
        $this->actingAs($landlord)->get('/landlord/activity', ['from' => '2026-01-01'])->assertOk();

        $entry = $this->auditEntries('audit.search')[0] ?? null;
        $this->assertNotNull($entry);
        $this->assertSame('institution', $entry['subject_type']);
        $this->assertSame($institution, $entry['subject_id']);
        $this->assertStringContainsString('"scope":"own_institution"', (string) $entry['context']);
        $this->assertSame(64, strlen((string) $entry['query_digest']));
    }

    public function testInvalidDatesRedirectBack(): void
    {
        $landlord = $this->factory->user('landlord');
        $this->actingAs($landlord)->get('/landlord/activity', ['from' => '2026-05-01', 'to' => '2026-04-01'])
            ->assertRedirect('/landlord/activity')->follow()->assertSee('End date must not be before from.');
    }
}
