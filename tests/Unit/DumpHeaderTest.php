<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\BackupService;
use PHPUnit\Framework\TestCase;

/**
 * Backups verify the dump header (TC10). Current MariaDB clients (as shipped in Docker images)
 * write a sandbox-mode directive line before the header; both forms must verify.
 */
final class DumpHeaderTest extends TestCase
{
    public function testAcceptsClassicHeaders(): void
    {
        self::assertTrue(BackupService::isDumpHeader('-- MySQL dump 10.17  Distrib 10.4.32-MariaDB, for Win64'));
        self::assertTrue(BackupService::isDumpHeader('-- MariaDB dump 10.19  Distrib 10.11.8-MariaDB, for debian'));
    }

    public function testAcceptsTheSandboxLineBeforeTheHeader(): void
    {
        self::assertTrue(BackupService::isDumpHeader("/*M!999999\\- enable the sandbox mode */\n-- MariaDB dump 10.19"));
        self::assertTrue(BackupService::isDumpHeader("/*M!999999\\- enable the sandbox mode */\r\n-- MariaDB dump 10.19"));
        // mariadb-dump 10.11.18 (Debian) writes the directive with a trailing space.
        self::assertTrue(BackupService::isDumpHeader("/*M!999999\\- enable the sandbox mode */ \n-- MariaDB dump 10.19"));
    }

    public function testRejectsAnythingElse(): void
    {
        self::assertFalse(BackupService::isDumpHeader('/*M!999999\\- enable the sandbox mode */'));
        self::assertFalse(BackupService::isDumpHeader('CREATE TABLE `users`'));
        self::assertFalse(BackupService::isDumpHeader(''));
    }
}
