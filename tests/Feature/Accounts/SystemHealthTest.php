<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Core\Config;
use App\Core\Container;
use App\Core\Uuid;
use App\Services\BackupService;
use Tests\Support\FeatureTestCase;

/**
 * Administrator dashboard and system health — §5.14 (system health view: migration status,
 * backup status), §8.5 (scheduled jobs are accountable through cron.run entries). Every page
 * that returns data is audited (§10 auditability).
 */
final class SystemHealthTest extends FeatureTestCase
{
    private string $admin;

    /** Backup directory the next requests use (null: the configured storage/backups). */
    private ?string $backupDir = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->factory->user('platform_admin');
    }

    public function testDashboardShowsLiveCountsFromTheDatabase(): void
    {
        $this->factory->tenant('pending');
        // The dashboard's population (AdminStatsRepository::queueSummaries, the /admin/identity queue):
        // unconfirmed self-registrations are not waiting for a check yet. Other runs commit such
        // registrations to the shared test database, so counting every pending profile would not do.
        $pending = (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM tenant_profiles p JOIN users u ON u.id = p.user_id
              WHERE p.trust_tier = 'pending' AND NOT (u.status = 'pending' AND u.email_verified_at IS NULL)",
        );
        $this->assertGreaterThan(0, $pending, 'the pending tenant made here counts');
        $this->factory->user('landlord', ['review_flagged_at' => date('Y-m-d H:i:s')]);
        $flaggedCount = (int) $this->db->fetchValue("SELECT COUNT(*) FROM users WHERE status = 'active' AND review_flagged_at IS NOT NULL");

        $page = $this->actingAs($this->admin)->get('/admin')->assertOk()
            ->assertSee('Work waiting for you')
            ->assertSee('Identity checks')
            ->assertSee('Certificate requests')
            ->assertSee('Property endorsement')
            ->assertSee('Rating disputes')
            ->assertSee('Accounts by role')
            ->assertSee('Platform administrators');
        // Each queue row: label, hint, then its live count (the dashboard's work list, §5.14).
        $queue = static fn (int $n, string $label): string
            => '#<strong>' . $label . '</strong><span class="queue-hint">[^<]*</span></span>\s*<span class="queue-count">' . $n . '</span>#';
        $this->assertMatchesRegularExpression($queue($pending, 'Identity checks'), $page->body());
        $this->assertMatchesRegularExpression($queue($flaggedCount, 'Access review'), $page->body());
        $this->assertAudited('admin.dashboard.view', 'success');
    }

    public function testSystemHealthReportsDatabaseMigrationsEncryptionAndJobs(): void
    {
        $this->db->transaction(fn () => $this->db->insert('audit_logs', [
            'id' => Uuid::v4(),
            'actor_role' => 'system',
            'action' => 'cron.run',
            'subject_type' => 'job',
            'subject_id' => 'flag-inactive-accounts',
            'outcome' => 'success',
            'ip_address' => '127.0.0.1',
            'context' => json_encode(['summary' => 'flagged 2 account(s) inactive for 90+ days']),
            'created_at' => '2099-01-01 00:00:00.000000',
        ]));
        $version = (string) $this->db->fetchValue('SELECT VERSION()');

        $this->actingAs($this->admin)->get('/admin/system')->assertOk()
            ->assertSee($version)
            ->assertSee('001_create_institutions_and_users.sql')
            ->assertSee('101_add_identity_review_note.sql')
            ->assertSee('round trip succeeded')
            ->assertSee('flag-inactive-accounts')
            ->assertSee('prune-login-attempts')
            ->assertSee('flagged 2 account(s) inactive for 90+ days');
        $this->assertAudited('system.health.view', 'success');
    }

    /**
     * Review finding [LOW] "/admin/system 'latest backup' shows the manifest JSON instead of
     * the dump": the page now uses BackupService::latestBackup(), which reports the newest
     * encrypted dump with its manifest's verified flag and row counts (§5.15, FR12).
     */
    public function testLatestBackupIsTheEncryptedDumpWithItsVerification(): void
    {
        $this->backupDir = $this->makeBackupDirectory();
        $older = $this->backupDir . '/potvms-20260101-010000.sql.gz.enc';
        $latest = $this->backupDir . '/potvms-20260102-010000.sql.gz.enc';
        file_put_contents($older, str_repeat('o', 1024));
        file_put_contents($latest, str_repeat('x', 2048));
        $manifest = BackupService::manifestPath($latest);
        file_put_contents($manifest, json_encode(['verified' => true, 'table_count' => 31, 'total_rows' => 1234]));
        // The manifest (and any stray file) is written after the dump: the old directory scan
        // reported whichever file was modified last.
        touch($manifest, time() + 3600);
        file_put_contents($this->backupDir . '/notes.txt', 'operator notes');
        touch($this->backupDir . '/notes.txt', time() + 7200);

        $this->actingAs($this->admin)->get('/admin/system')->assertOk()
            ->assertSee(basename($latest))
            ->assertSee('2 KB · taken')
            ->assertSee('Verified after writing: 31 tables, 1,234 rows')
            ->assertDontSee('.manifest.json')
            ->assertDontSee('notes.txt')
            ->assertDontSee(basename($older));
        $context = (string) $this->auditEntries('system.health.view')[0]['context'];
        $this->assertStringContainsString('"backup_found":true,"backup_verified":true', $context);
    }

    public function testABackupWithoutAVerifiedManifestIsFlagged(): void
    {
        $this->backupDir = $this->makeBackupDirectory();
        file_put_contents($this->backupDir . '/potvms-20260103-010000.sql.gz.enc', str_repeat('x', 512));

        $this->actingAs($this->admin)->get('/admin/system')->assertOk()
            ->assertSee('potvms-20260103-010000.sql.gz.enc')
            ->assertSee('Not verified');
    }

    public function testNoBackupIsReportedWhenTheDirectoryHasNoDump(): void
    {
        $this->backupDir = $this->makeBackupDirectory();
        file_put_contents($this->backupDir . '/potvms-20260104-010000.manifest.json', '{"verified":true}');

        $this->actingAs($this->admin)->get('/admin/system')->assertOk()
            ->assertSee('No encrypted backup found')
            ->assertDontSee('potvms-20260104');
    }

    /**
     * Requests read backups from this test's own directory instead of storage/backups.
     */
    protected function container(): Container
    {
        $container = parent::container();
        if ($this->backupDir !== null) {
            /** @var array<string, mixed> $items */
            $items = require self::BASE_PATH . '/config/config.php';
            $items['backup']['directory'] = $this->backupDir;
            $container->instance(Config::class, new Config($items));
        }

        return $container;
    }

    private function makeBackupDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/potvms-health-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700, true);

        return $directory;
    }

    protected function tearDown(): void
    {
        if ($this->backupDir !== null && is_dir($this->backupDir)) {
            foreach (glob($this->backupDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->backupDir);
        }
        parent::tearDown();
    }
}
