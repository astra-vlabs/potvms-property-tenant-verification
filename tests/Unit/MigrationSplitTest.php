<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\MigrationRunner;
use PHPUnit\Framework\TestCase;

final class MigrationSplitTest extends TestCase
{
    public function testSplitsOnSemicolonsOutsideQuotesAndComments(): void
    {
        $sql = "-- a comment; with a semicolon\nCREATE TABLE a (x VARCHAR(10) COMMENT 'semi;colon');\n"
            . "/* block; comment */ INSERT INTO a VALUES ('it''s; fine');\nINSERT INTO a VALUES (\"q;\");";
        $statements = MigrationRunner::split($sql);
        $this->assertCount(3, $statements);
        $this->assertStringContainsString("'semi;colon'", $statements[0]);
        $this->assertStringContainsString("'it''s; fine'", $statements[1]);
    }

    public function testHonoursDelimiterDirective(): void
    {
        $sql = "CREATE TABLE t (id INT);\nDELIMITER \$\$\n"
            . "CREATE TRIGGER x BEFORE UPDATE ON t FOR EACH ROW\nBEGIN\n  SIGNAL SQLSTATE '45000';\nEND\$\$\n"
            . "DELIMITER ;\nSELECT 1;";
        $statements = MigrationRunner::split($sql);
        $this->assertCount(3, $statements);
        $this->assertStringStartsWith('CREATE TRIGGER', $statements[1]);
        $this->assertStringContainsString("SIGNAL SQLSTATE '45000';", $statements[1]);
        $this->assertSame('SELECT 1', $statements[2]);
    }

    public function testEveryShippedMigrationSplitsIntoStatements(): void
    {
        foreach (glob(__DIR__ . '/../../database/migrations/*.sql') ?: [] as $file) {
            $statements = MigrationRunner::split((string) file_get_contents($file));
            $this->assertNotEmpty($statements, basename($file));
            foreach ($statements as $statement) {
                $this->assertStringNotContainsString('DELIMITER', $statement, basename($file));
            }
        }
    }
}
