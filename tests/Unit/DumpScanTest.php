<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\BackupService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The backup scanner counts rows per table so a restore can be verified (TC10). MariaDB 10.4 and
 * MySQL write an extended INSERT on one line; newer mariadb-dump (e.g. 10.11 in Docker) writes the
 * header on its own line and one tuple per line. Both must give the same counts and sample keys.
 */
final class DumpScanTest extends TestCase
{
    /**
     * @return array{first: string|null, last: string, tables: array<string, array{rows: int, sample_keys: list<string>}>}
     */
    private static function scanDump(string $sql): array
    {
        $service = (new ReflectionClass(BackupService::class))->newInstanceWithoutConstructor();
        $scan = ['buffer' => '', 'first' => null, 'last' => '', 'tables' => [], 'triggers' => 0, 'insert' => null];
        $method = new \ReflectionMethod(BackupService::class, 'scan');
        // Feed it in awkward chunks, as the stream does.
        foreach (str_split($sql, 7) as $chunk) {
            $method->invokeArgs($service, [&$scan, $chunk]);
        }
        $method->invokeArgs($service, [&$scan, "\n"]);

        return $scan;
    }

    public function testOneLineExtendedInsert(): void
    {
        $scan = self::scanDump(
            "-- MySQL dump 10.17  Distrib 10.4.32-MariaDB\n"
            . "CREATE TABLE `users` (\n  `id` char(36)\n);\n"
            . "INSERT INTO `users` VALUES ('a1','x'),('b2','it''s, (tricky)'),('c3','z');\n"
            . "-- Dump completed on 2026-09-25\n",
        );

        self::assertSame(3, $scan['tables']['users']['rows']);
        self::assertSame(['a1', 'c3'], $scan['tables']['users']['sample_keys']);
        self::assertSame('-- MySQL dump 10.17  Distrib 10.4.32-MariaDB', $scan['first']);
        self::assertSame('-- Dump completed on 2026-09-25', $scan['last']);
    }

    public function testMultiLineExtendedInsertWithTheSandboxLine(): void
    {
        $scan = self::scanDump(
            "/*M!999999\\- enable the sandbox mode */ \n"
            . "-- MariaDB dump 10.19  Distrib 10.11.18-MariaDB\n"
            . "CREATE TABLE `users` (\n  `id` char(36)\n);\n"
            . "INSERT INTO `users` VALUES\n"
            . "('a1','x'),\n"
            . "('b2','it''s, (tricky);'),\n"
            . "('c3','z');\n"
            . "INSERT INTO `roles` VALUES\n"
            . "('r1');\n"
            . "-- Dump completed on 2026-09-25 14:44:11\n",
        );

        self::assertSame(3, $scan['tables']['users']['rows']);
        self::assertSame(['a1', 'c3'], $scan['tables']['users']['sample_keys']);
        self::assertSame(1, $scan['tables']['roles']['rows']);
        self::assertNull($scan['insert']);
        self::assertTrue(BackupService::isDumpHeader((string) $scan['first']));
        self::assertSame('-- Dump completed on 2026-09-25 14:44:11', $scan['last']);
    }
}
