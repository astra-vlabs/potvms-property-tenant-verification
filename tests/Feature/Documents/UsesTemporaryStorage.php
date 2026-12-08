<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Core\Container;
use App\Core\Storage;
use Tests\Support\RatingFactory;

/**
 * Points every request's Storage at a throw-away directory, so uploads made by a test never
 * touch the real storage/ tree and are removed afterwards (the DB rows roll back as usual).
 *
 * The directory is created lazily; a class using this trait that overrides tearDown() must
 * call removeTemporaryStorage().
 */
trait UsesTemporaryStorage
{
    private ?string $storageRoot = null;

    protected function tearDown(): void
    {
        $this->removeTemporaryStorage();
        parent::tearDown();
    }

    protected function container(): Container
    {
        $container = parent::container();
        $container->instance(Storage::class, $this->storage());

        return $container;
    }

    protected function storage(): Storage
    {
        return new Storage($this->storageRoot());
    }

    /**
     * Directory for simulated upload temp files.
     */
    protected function incomingDir(): string
    {
        $dir = $this->storageRoot() . '/incoming';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        return $dir;
    }

    /**
     * A simulated upload whose temp file lives in the temporary storage tree.
     *
     * @return array{name: string, type: string, tmp_name: string, error: int, size: int}
     */
    protected function fakeFile(string $clientName, string $contents = RatingFactory::PDF, string $clientType = 'application/pdf'): array
    {
        return RatingFactory::upload($this->incomingDir(), $clientName, $contents, $clientType);
    }

    /**
     * Number of stored files under documents/ (to prove rejected uploads stored nothing).
     */
    protected function storedFileCount(): int
    {
        $dir = $this->storageRoot() . '/documents';
        if (!is_dir($dir)) {
            return 0;
        }
        $count = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $count += $file->isFile() ? 1 : 0;
        }

        return $count;
    }

    protected function removeTemporaryStorage(): void
    {
        $dir = $this->storageRoot;
        $this->storageRoot = null;
        if ($dir === null || !is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }

    private function storageRoot(): string
    {
        if ($this->storageRoot === null) {
            $this->storageRoot = str_replace('\\', '/', sys_get_temp_dir()) . '/potvms-docs-' . bin2hex(random_bytes(6));
            mkdir($this->storageRoot, 0777, true);
        }

        return $this->storageRoot;
    }
}
