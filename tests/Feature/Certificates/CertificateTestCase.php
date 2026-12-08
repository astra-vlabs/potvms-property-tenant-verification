<?php

declare(strict_types=1);

namespace Tests\Feature\Certificates;

use Tests\Support\CertificateFactory;
use Tests\Support\FeatureTestCase;

/**
 * Shared setup for the Certificates module's feature tests: the module factory, and removal
 * of the PDF files a test generated (the database rows roll back, files on disk would not).
 */
abstract class CertificateTestCase extends FeatureTestCase
{
    protected CertificateFactory $certs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->certs = new CertificateFactory($this->factory);
    }

    protected function tearDown(): void
    {
        if ($this->db->pdo()->inTransaction()) {
            $paths = $this->db->fetchAll(
                'SELECT pdf_path FROM certificates WHERE pdf_path IS NOT NULL AND created_at >= ? - INTERVAL 2 SECOND',
                [$this->testStartedAt],
            );
            foreach ($paths as $row) {
                $file = self::BASE_PATH . '/storage/' . $row['pdf_path'];
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
        parent::tearDown();
    }
}
