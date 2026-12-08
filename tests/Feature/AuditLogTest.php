<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\RequestContext;
use App\Services\Audit;
use Tests\Support\FeatureTestCase;

/**
 * FR10 — the audit log is append-only and written in the same transaction as the action.
 */
final class AuditLogTest extends FeatureTestCase
{
    private function audit(): Audit
    {
        $container = $this->container();
        $container->get(RequestContext::class)->setCli('test');

        return $container->get(Audit::class);
    }

    public function testEntriesCannotBeUpdatedEvenWithDirectSql(): void
    {
        $this->audit()->record('test.event', 'thing', 'abc');
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessageMatches('/append-only/');
        $this->db->run("UPDATE audit_logs SET outcome = 'failed' WHERE action = 'test.event' AND created_at >= ?", [$this->testStartedAt]);
    }

    public function testEntriesCannotBeDeletedEvenWithDirectSql(): void
    {
        $this->audit()->record('test.event', 'thing', 'abc');
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessageMatches('/append-only/');
        $this->db->run("DELETE FROM audit_logs WHERE action = 'test.event' AND created_at >= ?", [$this->testStartedAt]);
    }

    public function testAuditEntryRollsBackWithItsAction(): void
    {
        $audit = $this->audit();
        $db = $this->db;
        try {
            $db->transaction(static function () use ($audit, $db): void {
                $audit->record('test.rolled_back', 'thing', 'x');
                $db->run('INSERT INTO nonexistent_table VALUES (1)');
            });
            $this->fail('Expected the transaction to fail.');
        } catch (\PDOException) {
            // expected
        }
        $this->assertSame(0, $this->auditCount('test.rolled_back'));
    }

    public function testEntryRecordsActorContextAndDigest(): void
    {
        $userId = $this->factory->user('institution.verifier');
        $this->actingAs($userId)->get('/dashboard');
        $container = $this->lastContainer;
        $this->assertNotNull($container);
        $container->get(Audit::class)->record('test.lookup', purpose: 'kyc', queryDigest: str_repeat('a', 64), context: ['n' => 1]);

        $row = $this->auditEntries('test.lookup')[0] ?? null;
        $this->assertNotNull($row);
        $this->assertSame($userId, $row['actor_user_id']);
        $this->assertNotNull($row['actor_institution_id']);
        $this->assertSame('institution.verifier', $row['actor_role']);
        $this->assertSame('kyc', $row['purpose']);
        $this->assertSame($this->ip, $row['ip_address']);
        $this->assertSame('PHPUnit', $row['user_agent']);
        $this->assertSame('{"n":1}', $row['context']);
        $this->assertSame(1, $this->auditCount('test.lookup'));
    }
}
