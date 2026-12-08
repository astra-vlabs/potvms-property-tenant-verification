<?php

declare(strict_types=1);

namespace Tests\Feature\Certificates;

use App\Core\RequestContext;
use App\Jobs\ExpireCertificatesJob;
use App\Jobs\JobRunner;
use App\Services\CertificateService;

/**
 * §5.6 certificate lifecycle and §8.5 scheduled expiry (FR8, FR11):
 *   issued (valid) → expired (job) | revoked (tenancy ended, fraud, admin action)
 * "A revoked or expired certificate can never become valid again — a new one must be issued":
 * no application path does it, and the database refuses it (migration 131).
 */
final class CertificateLifecycleTest extends CertificateTestCase
{
    public function testJobExpiresOnlyValidCertificatesPastTheirExpiry(): void
    {
        $s = $this->certs->scenario();
        $due = $this->certs->certificate($s, [
            'issued_at' => date('Y-m-d H:i:s', strtotime('-91 days')),
            'expires_at' => date('Y-m-d H:i:s', strtotime('-1 hour')),
        ]);
        $current = $this->certs->certificate($s);
        $revokedPast = $this->certs->certificate($s, [
            'status' => 'revoked',
            'issued_at' => date('Y-m-d H:i:s', strtotime('-91 days')),
            'expires_at' => date('Y-m-d H:i:s', strtotime('-1 hour')),
        ]);

        [$ok, $summary] = $this->runJob();

        $this->assertTrue($ok);
        $this->assertStringContainsString('expired', $summary);
        $this->assertSame('expired', $this->certificateStatus($due['id']));
        $this->assertSame('valid', $this->certificateStatus($current['id']));
        $this->assertSame('revoked', $this->certificateStatus($revokedPast['id']));
        $this->assertAudited('certificate.expire', 'success', $due['id']);
        $this->assertAudited('cron.run', 'success', 'expire-certificates');
        $entry = $this->auditEntries('certificate.expire')[0];
        $this->assertSame('system', $entry['actor_role']);

        // Running again changes nothing.
        $this->runJob();
        $this->assertSame(1, count(array_filter(
            $this->auditEntries('certificate.expire'),
            static fn (array $e): bool => $e['subject_id'] === $due['id'],
        )));
    }

    public function testJobIsDiscoveredByTheScheduler(): void
    {
        $runner = new JobRunner($this->container(), self::BASE_PATH . '/app/Jobs');
        $this->assertArrayHasKey('expire-certificates', $runner->discover());
    }

    public function testRevokedOrExpiredNeverBecomesValidAgainInTheDatabase(): void
    {
        $s = $this->certs->scenario();
        foreach (['revoked', 'expired'] as $status) {
            $certificate = $this->certs->certificate($s, ['status' => $status]);
            try {
                $this->db->run("UPDATE certificates SET status = 'valid' WHERE id = ?", [$certificate['id']]);
                $this->fail("A {$status} certificate was made valid again.");
            } catch (\PDOException $e) {
                $this->assertStringContainsString('can never change status again', $e->getMessage());
            }
            $this->assertSame($status, $this->certificateStatus($certificate['id']));
        }
        // A revoked certificate cannot be relabelled expired either (its revocation is kept).
        $revoked = $this->certs->certificate($s, ['status' => 'revoked']);
        $this->expectException(\PDOException::class);
        $this->db->run("UPDATE certificates SET status = 'expired' WHERE id = ?", [$revoked['id']]);
    }

    public function testNoApplicationCodePathSetsACertificateBackToValid(): void
    {
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::BASE_PATH . '/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            // Only the SET clause matters: "WHERE ... status = 'valid'" (the revoke/expire guards) is fine.
            if (preg_match("/UPDATE\\s+certificates\\s+SET(?:(?!WHERE).)*?\\bstatus\\s*=\\s*'valid'/is", $source) === 1) {
                $offenders[] = $file->getFilename();
            }
            if (preg_match("/updateById\\(\\s*'certificates'[^;]*'status'\\s*=>\\s*'valid'/is", $source) === 1) {
                $offenders[] = $file->getFilename();
            }
        }
        $this->assertSame([], $offenders);
    }

    public function testRevokedCertificateStaysRevokedAndANewRequestIssuesANewCertificate(): void
    {
        $s = $this->certs->scenario();
        $old = $this->certs->certificate($s, ['status' => 'revoked']);
        $requestId = $this->certs->request($s, ['status' => 'under_review']);

        $this->actingAs($s['admin_id'])->post('/admin/verification-requests/' . $requestId . '/approve')->assertRedirect();

        $new = $this->db->fetchOne('SELECT id, reference, token_hash FROM certificates WHERE verification_request_id = ?', [$requestId]);
        $this->assertNotSame($old['id'], $new['id']);
        $this->assertNotSame($old['reference'], $new['reference']);
        $this->assertSame('revoked', $this->certificateStatus($old['id']));
        $this->asGuest()->get('/verify/' . $old['token'])->assertSee('Revoked');
    }

    public function testRevokeForTenancyLeavesRevokedAndExpiredCertificatesAlone(): void
    {
        $s = $this->certs->scenario();
        $expired = $this->certs->certificate($s, ['status' => 'expired']);
        $revoked = $this->certs->certificate($s, ['status' => 'revoked']);
        $valid = $this->certs->certificate($s);
        $container = $this->container();
        $container->get(RequestContext::class)->setCli('test');

        $this->assertSame(1, $container->get(CertificateService::class)->revokeForTenancy($s['tenancy_id'], 'Tenancy ended'));
        $this->assertSame('expired', $this->certificateStatus($expired['id']));
        $this->assertSame('revoked', $this->certificateStatus($revoked['id']));
        $this->assertSame('revoked', $this->certificateStatus($valid['id']));
        $this->assertSame(0, $container->get(CertificateService::class)->revokeForTenancy($s['tenancy_id'], 'Again'));
    }

    /**
     * Review finding [LOW] "revokeForTenancy turns naturally expired certificates into revoked":
     * a certificate still stored as 'valid' but past its expiry (the job has not run yet) is
     * marked expired — audited certificate.expire as the job would — and is neither revoked nor
     * counted; only the unexpired one is revoked.
     */
    public function testRevokeForTenancyExpiresPastExpiryCertificatesInsteadOfRevokingThem(): void
    {
        $s = $this->certs->scenario();
        $pastExpiry = $this->certs->certificate($s, [
            'issued_at' => date('Y-m-d H:i:s', strtotime('-91 days')),
            'expires_at' => date('Y-m-d H:i:s', strtotime('-1 hour')),
        ]);
        $current = $this->certs->certificate($s);
        $container = $this->container();
        $container->get(RequestContext::class)->setCli('test');

        $this->assertSame(1, $container->get(CertificateService::class)->revokeForTenancy($s['tenancy_id'], 'Tenancy ended'));

        $expired = (array) $this->db->fetchOne('SELECT status, revoked_at, revoked_reason FROM certificates WHERE id = ?', [$pastExpiry['id']]);
        $this->assertSame('expired', $expired['status']);
        $this->assertNull($expired['revoked_at']);
        $this->assertNull($expired['revoked_reason']);
        $this->assertSame('revoked', $this->certificateStatus($current['id']));
        $this->assertAudited('certificate.expire', 'success', $pastExpiry['id']);
        $this->assertSame(
            ['tenancy_id' => $s['tenancy_id']],
            json_decode((string) $this->auditEntries('certificate.expire')[0]['context'], true),
        );
        $revocations = array_column($this->auditEntries('certificate.revoke'), 'subject_id');
        $this->assertSame([$current['id']], $revocations);
        $this->asGuest()->get('/verify/' . $pastExpiry['token'])->assertOk()->assertSee('Expired')->assertDontSee('Revoked');
    }

    /**
     * @return array{0: bool, 1: string}
     */
    private function runJob(): array
    {
        $container = $this->container();
        $runner = new JobRunner($container, self::BASE_PATH . '/app/Jobs');

        return $runner->run($container->get(ExpireCertificatesJob::class));
    }

    private function certificateStatus(string $id): string
    {
        return (string) $this->db->fetchValue('SELECT status FROM certificates WHERE id = ?', [$id]);
    }
}
