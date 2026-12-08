<?php

declare(strict_types=1);

namespace Tests\Feature\KeyRotation;

use App\Core\Config;
use App\Core\Crypto;
use App\Core\RequestContext;
use App\Core\Storage;
use App\Services\BackupService;
use Tests\Support\FeatureTestCase;

/**
 * FR12 / POTVMS.md §5.15 key rotation (open item "a tool to rotate encryption keys"), TC10 /
 * TC17 across a rotation: a backup encrypted under the old APP_KEY still verifies and restores
 * once bin/rotate-keys.php has moved that key to APP_PREVIOUS_KEYS (its manifest key_id is
 * accepted and the Crypto keyring decrypts its chunks), new backups name the new key, and
 * without the retired key the old backup is refused with the key_id it needs.
 *
 * Uses a file backup of a temporary storage root (no mysqldump needed); the database backup
 * shares the same key_id check and chunk encryption.
 */
final class BackupAfterRotationTest extends FeatureTestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = str_replace('\\', '/', sys_get_temp_dir()) . '/potvms-rotation-backup-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/storage/documents/2026/09', 0700, true);
        mkdir($this->root . '/storage/certificates', 0700, true);
        file_put_contents($this->root . '/storage/documents/2026/09/lease.pdf', '%PDF-1.4 lease ' . random_bytes(512));
        file_put_contents($this->root . '/storage/certificates/POR-2026-ROTATE.pdf', '%PDF-1.4 certificate');
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
        parent::tearDown();
    }

    /**
     * BackupService configured with this APP_KEY / APP_PREVIOUS_KEYS, as bin/cron.php and
     * bin/restore.php would build it from env.php.
     *
     * @param list<string> $previous
     */
    private function backups(string $key, array $previous): BackupService
    {
        $container = $this->container();
        /** @var array<string, mixed> $items */
        $items = require self::BASE_PATH . '/config/config.php';
        $items['app']['key'] = $key;
        $items['app']['previous_keys'] = $previous;
        $items['backup']['directory'] = $this->root . '/backups';
        $container->instance(Config::class, new Config($items));
        $container->instance(Crypto::class, Crypto::fromConfig($key, $previous));
        $container->instance(Storage::class, new Storage($this->root . '/storage'));
        $container->get(RequestContext::class)->setCli('key-rotation-backup-test');

        return $container->get(BackupService::class);
    }

    public function testABackupTakenBeforeARotationStillVerifiesAndRestoresWithTheRetiredKey(): void
    {
        $oldKey = Crypto::generateConfigKey();
        $newKey = Crypto::generateConfigKey();
        $backup = $this->backups($oldKey, [])->backupFiles();
        $manifest = (array) json_decode((string) file_get_contents($backup['manifest']), true);
        $this->assertSame(BackupService::keyFingerprint($oldKey), $manifest['key_id']);

        $rotated = $this->backups($newKey, [$oldKey]);
        $this->assertTrue($rotated->keyInstalled((string) $manifest['key_id']));
        $this->assertSame(2, $rotated->verifyFiles($backup['file'])['files']);
        $result = $rotated->restoreFiles($backup['file'], $this->root . '/restored');
        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['restored']);
        $this->assertFileEquals($this->root . '/storage/documents/2026/09/lease.pdf', $this->root . '/restored/documents/2026/09/lease.pdf');
        $this->assertAudited('backup.restore_files', 'success');

        $fresh = $rotated->backupFiles();
        $freshManifest = (array) json_decode((string) file_get_contents($fresh['manifest']), true);
        $this->assertSame(BackupService::keyFingerprint($newKey), $freshManifest['key_id'], 'New backups name the new key.');
        $this->assertStringContainsString("\n" . Crypto::fromConfig($newKey)->currentPrefix(), (string) file_get_contents($fresh['file']));

        $newKeyOnly = $this->backups($newKey, []);
        $this->assertFalse($newKeyOnly->keyInstalled((string) $manifest['key_id']));
        $this->assertFalse($newKeyOnly->keyInstalled(null));
        try {
            $newKeyOnly->restoreFiles($backup['file'], $this->root . '/refused');
            $this->fail('A backup was restored although its key is not installed.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('different APP_KEY (key id ' . $manifest['key_id'], $e->getMessage());
            $this->assertStringContainsString('APP_PREVIOUS_KEYS', $e->getMessage());
        }
        $this->expectException(\RuntimeException::class);
        $newKeyOnly->verifyFiles($backup['file']);
    }
}
