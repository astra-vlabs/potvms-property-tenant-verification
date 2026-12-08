<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Services\Audit;
use App\Services\AuditQueryService;
use Tests\Support\FeatureTestCase;
use Tests\Support\ReportsFactory;

/**
 * FR10 (audit views), POTVMS.md §5.13 "audit exports are themselves audited", §4.3 Oversight,
 * TC15: auditors and administrators search and export the audit log; searches and exports
 * are audited with a digest (never the searched values); UUIDs are never displayed.
 */
final class AuditLogViewTest extends FeatureTestCase
{
    private ReportsFactory $reports;
    private string $auditor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reports = new ReportsFactory($this->factory);
        $this->auditor = $this->factory->user('institution.auditor');
    }

    public function testEntriesShowHumanReferencesAndNeverUuids(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $reference = (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$s['tenancy_id']]);
        $this->reports->auditEntry('tenancy.testcreate', [
            'actor_user_id' => $s['landlord_id'],
            'actor_institution_id' => $s['institution_id'],
            'actor_role' => 'landlord',
            'subject_type' => 'tenancy',
            'subject_id' => $s['tenancy_id'],
            'context' => json_encode(['tenant_profile_id' => $s['tenant']['profile_id'], 'status' => 'active']),
        ]);

        $body = $this->actingAs($this->auditor)->get('/audit', ['action' => 'tenancy.testcreate'])
            ->assertOk()
            ->assertSee('1 matching entry')
            ->assertSee($reference)
            // The context reads as key/value chips: keys in words, UUIDs masked.
            ->assertSeeRaw('<div><dt>Tenant profile</dt><dd>[id]</dd></div>')
            ->assertSeeRaw('<div><dt>Status</dt><dd>active</dd></div>')
            ->body();

        foreach ([$s['tenancy_id'], $s['tenant']['profile_id'], $s['landlord_id'], $s['institution_id']] as $uuid) {
            $this->assertStringNotContainsString($uuid, $body, 'A UUID was displayed as text.');
        }
    }

    public function testFiltersByPrefixOutcomeActorInstitutionSubjectAndDate(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $landlordIdentifier = (string) $this->db->fetchValue('SELECT identifier FROM users WHERE id = ?', [$s['landlord_id']]);
        $code = (string) $this->db->fetchValue('SELECT code FROM institutions WHERE id = ?', [$s['institution_id']]);
        $reference = (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$s['tenancy_id']]);
        $actor = ['actor_user_id' => $s['landlord_id'], 'actor_institution_id' => $s['institution_id'], 'actor_role' => 'landlord'];
        $this->reports->auditEntry('rptfilter.one', $actor + ['subject_type' => 'tenancy', 'subject_id' => $s['tenancy_id']]);
        $this->reports->auditEntry('rptfilter.two', $actor + ['outcome' => 'denied']);
        $this->reports->auditEntry('rptfilter.three', ['created_at' => '2021-03-04 10:00:00']);
        $this->actingAs($this->auditor);

        $this->get('/audit', ['action' => 'rptfilter.', 'match' => 'prefix'])->assertSee('3 matching entries');
        $this->get('/audit', ['action' => 'rptfilter.', 'match' => 'exact'])->assertSee('0 matching entries');
        $this->get('/audit', ['action' => 'rptfilter.', 'match' => 'prefix', 'outcome' => 'denied'])->assertSee('1 matching entry');
        $this->get('/audit', ['action' => 'rptfilter.', 'match' => 'prefix', 'actor' => strtoupper($landlordIdentifier)])
            ->assertSee('2 matching entries');
        $this->get('/audit', ['action' => 'rptfilter.', 'match' => 'prefix', 'institution' => $code])->assertSee('2 matching entries');
        $this->get('/audit', ['subject_type' => 'tenancy', 'subject_reference' => strtolower($reference)])
            ->assertSee('1 matching entry')->assertSee('rptfilter.one');
        $this->get('/audit', ['action' => 'rptfilter.', 'match' => 'prefix', 'from' => '2021-03-01', 'to' => '2021-03-31'])
            ->assertSee('1 matching entry')->assertSee('rptfilter.three');
    }

    public function testSearchIsAuditedWithADigestAndNoPlaintextFilterValues(): void
    {
        $this->actingAs($this->auditor)->get('/audit', ['actor' => 'nobody-at-all@test.local'])->assertOk()->assertSee('0 matching entries');

        $entry = $this->auditEntries('audit.search')[0] ?? null;
        $this->assertNotNull($entry);
        $this->assertSame('no_match', $entry['outcome']);
        $this->assertSame($this->auditor, $entry['actor_user_id']);
        $this->assertSame(64, strlen((string) $entry['query_digest']));
        $this->assertStringNotContainsString('nobody-at-all', (string) $entry['context']);
        $this->assertStringContainsString('"results":0', (string) $entry['context']);
    }

    public function testEveryPageViewIsAuditedWithTheSameDigest(): void
    {
        $count = AuditQueryService::PER_PAGE + 5;
        for ($i = 0; $i < $count; $i++) {
            $this->reports->auditEntry('rptpage.event');
        }
        $this->actingAs($this->auditor);
        $this->get('/audit', ['action' => 'rptpage.event'])->assertSee($count . ' matching entries')->assertSee('Page 1 of 2');
        $this->get('/audit', ['action' => 'rptpage.event', 'page' => 2])->assertOk()->assertSee('Page 2 of 2');

        $entries = $this->auditEntries('audit.search');
        $this->assertCount(2, $entries);
        $this->assertSame($entries[0]['query_digest'], $entries[1]['query_digest']);
        $this->assertStringContainsString('"page":2', (string) $entries[1]['context']);
    }

    public function testExportIsACsvOfTheFilterAndIsAuditedWithTheSameDigest(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $reference = (string) $this->db->fetchValue('SELECT reference FROM tenancies WHERE id = ?', [$s['tenancy_id']]);
        $this->reports->auditEntry('rptexport.one', ['subject_type' => 'tenancy', 'subject_id' => $s['tenancy_id']]);
        $this->reports->auditEntry('rptexport.two');
        $this->reports->auditEntry('rptother.three');
        $this->actingAs($this->auditor);
        $filters = ['action' => 'rptexport.', 'match' => 'prefix'];

        $this->get('/audit', $filters)->assertOk();
        $response = $this->get('/audit/export', $filters)->assertOk();

        $this->assertStringStartsWith('text/csv', (string) $response->response->header('Content-Type'));
        $this->assertMatchesRegularExpression(
            '/filename="potvms-audit-log-\d{8}-\d{6}-RP-[A-Z0-9]{4}-[A-Z0-9]{4}\.csv"/',
            (string) $response->response->header('Content-Disposition'),
        );
        $rows = $this->csv($response->body());
        $this->assertSame('Timestamp', $rows[0][0]);
        $this->assertCount(3, $rows, 'header + the two matching entries');
        $this->assertStringContainsString($reference, $response->body());
        $this->assertStringNotContainsString('rptother.three', $response->body());
        $this->assertStringNotContainsString($s['tenancy_id'], $response->body());

        $export = $this->auditEntries('audit.export')[0] ?? null;
        $this->assertNotNull($export);
        $this->assertSame($this->auditEntries('audit.search')[0]['query_digest'], $export['query_digest']);
        $this->assertStringContainsString('"rows":2', (string) $export['context']);
        $this->assertStringContainsString('"format":"csv"', (string) $export['context']);
    }

    public function testExportNeutralisesSpreadsheetFormulas(): void
    {
        $this->reports->auditEntry('rptformula.event', ['purpose' => '=HYPERLINK("http://evil.test","x")']);
        $response = $this->actingAs($this->auditor)->get('/audit/export', ['action' => 'rptformula.event'])->assertOk();
        $rows = $this->csv($response->body());
        $this->assertSame('\'=HYPERLINK("http://evil.test","x")', $rows[1][9]);
    }

    /**
     * Review finding: anonymous entries (public verification, Audit::record(anonymous: true),
     * migration 009) have NULL ip_address / user_agent; the log and the CSV show "—" for them
     * instead of a blank, and entries with a network identity still show it.
     */
    public function testAnonymousEntriesWithoutNetworkIdentityShowADash(): void
    {
        $container = $this->container();
        $this->db->transaction(fn () => $container->get(Audit::class)
            ->record('rptanon.lookup', outcome: Audit::OUTCOME_NO_MATCH, anonymous: true));
        $this->reports->auditEntry('rptanon.named', ['ip_address' => '203.0.113.7', 'user_agent' => 'Named Agent']);
        $anonymous = $this->auditEntries('rptanon.lookup')[0] ?? null;
        $this->assertNotNull($anonymous);
        $this->assertNull($anonymous['ip_address']);
        $this->assertNull($anonymous['user_agent']);
        $this->actingAs($this->auditor);
        $filters = ['action' => 'rptanon.', 'match' => 'prefix'];

        $this->get('/audit', $filters)->assertOk()
            ->assertSee('2 matching entries')
            ->assertSeeRaw('<dt>IP address</dt><dd>' . AuditQueryService::NOT_RECORDED . '</dd>')
            ->assertSeeRaw('<dt>IP address</dt><dd>203.0.113.7</dd>');

        $rows = $this->csv($this->get('/audit/export', $filters)->assertOk()->body());
        $this->assertSame(['IP address', 'User agent'], [$rows[0][11], $rows[0][12]]);
        $byAction = array_column(array_slice($rows, 1), null, 5);
        $this->assertSame([AuditQueryService::NOT_RECORDED, AuditQueryService::NOT_RECORDED], [
            $byAction['rptanon.lookup'][11], $byAction['rptanon.lookup'][12],
        ]);
        $this->assertSame(['203.0.113.7', 'Named Agent'], [$byAction['rptanon.named'][11], $byAction['rptanon.named'][12]]);
    }

    public function testPlatformAdministratorCanSearch(): void
    {
        $this->reports->auditEntry('rptadmin.event');
        $admin = $this->factory->user('platform_admin');
        $this->actingAs($admin)->get('/audit', ['action' => 'rptadmin.event'])->assertOk()->assertSee('1 matching entry');
        $this->assertAudited('audit.search', 'success');
    }

    public function testAuditorOfAnInstitutionWithoutOversightLevelIsDenied(): void
    {
        $bank = $this->factory->institution('bank', 'confirmation');
        $bankAuditor = $this->factory->user('institution.auditor', ['institution_id' => $bank]);

        $this->actingAs($bankAuditor)->get('/audit')->assertForbidden();
        $this->get('/audit/export')->assertForbidden();
        $this->get('/audit/reports')->assertForbidden();

        $this->assertSame(3, $this->auditCount('security.access_denied'));
        $this->assertSame(0, $this->auditCount('audit.search'));
        $this->assertSame(0, $this->auditCount('audit.export'));
    }

    public function testInvalidFiltersRedirectBackWithMessages(): void
    {
        $this->actingAs($this->auditor);
        $this->get('/audit', ['from' => '2026-09-10', 'to' => '2026-09-01'])
            ->assertRedirect('/audit')->follow()->assertSee('End date must not be before from.');
        $this->get('/audit', ['subject_reference' => 'TN-AAAA-BBBB'])
            ->assertRedirect('/audit')->follow()->assertSee('Choose the record type of the reference you entered.');
        $this->get('/audit', ['outcome' => 'deleted'])->assertRedirect('/audit');
        $this->assertSame(2, $this->auditCount('audit.search'), 'rejected filters run no search; only the two followed pages are audited');
    }

    public function testUnknownReferenceMatchesNothing(): void
    {
        $this->reports->auditEntry('rptunknown.event', ['subject_type' => 'tenancy', 'subject_id' => '00000000-0000-4000-8000-000000000001']);
        $this->actingAs($this->auditor)->get('/audit', ['subject_type' => 'tenancy', 'subject_reference' => 'TN-NOPE-NOPE'])
            ->assertOk()->assertSee('0 matching entries');
        $this->assertAudited('audit.search', 'no_match');
    }

    /**
     * @return list<list<string>>
     */
    private function csv(string $content): array
    {
        $content = (string) preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $handle = fopen('php://temp', 'w+');
        $this->assertNotFalse($handle);
        fwrite($handle, $content);
        rewind($handle);
        $rows = [];
        while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $rows[] = array_map('strval', $row);
        }
        fclose($handle);

        return $rows;
    }
}
