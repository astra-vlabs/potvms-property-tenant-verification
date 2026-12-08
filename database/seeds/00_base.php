<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Database;

require_once __DIR__ . '/DemoSeed.php';

/*
 * Base demo data: one institution of each kind and one account per role.
 * Accounts (password DemoSeed::PASSWORD):
 *   admin@potvms.test            platform_admin
 *   landlord@kopje.test          landlord (Kopje Property Managers — managing agency)
 *   chipo.landlord@potvms.test   landlord (individual landlord)
 *   verifier@cbz.test            institution.verifier (bank, Level 2)
 *   verifier@zimra.test          institution.verifier (ZIMRA, Level 2)
 *   verifier@school.test         institution.verifier (school, Level 1)
 *   officer@zrp.test             institution.officer
 *   officer2@zrp.test            institution.officer
 *   supervisor@zrp.test          institution.supervisor
 *   auditor@oversight.test       institution.auditor
 *   tendai@potvms.test           tenant (identity checked)
 *   rudo@potvms.test             tenant (pending identity check)
 *
 * Every row is dated to when it would have been created, never to the day the seed runs, so the
 * dashboards and reports do not count long-standing institutions and staff as new:
 *   - the platform, Kopje, its agent and Tendai date from the 2023 launch, before Kopje's first
 *     property (1 Jun 2023) and Tendai's first tenancy; Chipo from before her first property (May 2025);
 *   - the checking institutions, ZRP Harare Central and the audit unit, and their staff, are dated in
 *     days before today, because the check history (the last 180 days) and the ZRP cases (the last
 *     150 days) that 50_zrp.php and DemoHistory.php generate are too; CBZ predates its dormant
 *     verifier (300 days, 10_accounts.php);
 *   - Rudo registered a few days before Kopje's invitation (18 Sep 2026, 30_tenancies.php);
 *   - the business limits no administrator has changed (settings.updated_by IS NULL) were installed
 *     with the platform, so their updated_at is the platform's installation, not the migration run:
 *     /admin/settings then says "never changed since 15 May 2023" instead of "changed today".
 * Re-running moves rows an older seed created "today" back to these dates, and changes nothing else.
 */

return static function (Container $c): void {
    $db = $c->get(Database::class);
    $ago = DemoSeed::daysAgo(...);
    $installed = '2023-05-15 08:30:00';

    $platform = DemoSeed::institution($db, 'POTVMS', 'POTVMS Platform Operations', 'government', 'none', $installed);
    unset($platform); // platform admins belong to no institution; kept as a reference record

    // Dates only, and only backwards: a limit an administrator saved keeps its real change date.
    $db->run('UPDATE settings SET updated_at = ? WHERE updated_by IS NULL AND updated_at > ?', [$installed, $installed]);

    $kopje = DemoSeed::institution($db, 'KOPJE', 'Kopje Property Managers', 'managing_agency', 'none', '2023-05-22 10:05:00');
    $chipo = DemoSeed::institution(
        $db,
        'LL-CHIPO',
        'Chipo Mutasa (individual landlord)',
        'individual_landlord',
        'none',
        '2025-04-24 09:40:00',
    );
    $cbz = DemoSeed::institution($db, 'CBZ', 'CBZ Bank', 'bank', 'confirmation', $ago(330, '10:15:00'));
    $zimra = DemoSeed::institution($db, 'ZIMRA', 'Zimbabwe Revenue Authority', 'zimra', 'confirmation', $ago(262, '09:20:00'));
    $school = DemoSeed::institution($db, 'PRINCE-EDWARD', 'Prince Edward School', 'school', 'validity', $ago(275, '11:05:00'));
    $zrp = DemoSeed::institution($db, 'ZRP-HRE', 'ZRP Harare Central', 'zrp', 'investigative', $ago(205, '08:50:00'));
    $audit = DemoSeed::institution($db, 'OVERSIGHT', 'POTVMS Internal Audit Unit', 'audit_body', 'oversight', $ago(250, '14:10:00'));

    DemoSeed::user($db, 'admin@potvms.test', 'Platform Administrator', 'platform_admin', createdAt: '2023-05-15 08:45:00');
    DemoSeed::user($db, 'landlord@kopje.test', 'Farai Ncube', 'landlord', $kopje, createdAt: '2023-05-22 10:20:00');
    DemoSeed::user($db, 'chipo.landlord@potvms.test', 'Chipo Mutasa', 'landlord', $chipo, createdAt: '2025-04-24 09:55:00');
    DemoSeed::user($db, 'verifier@cbz.test', 'Nyasha Dube', 'institution', $cbz, 'verifier', createdAt: $ago(236, '10:40:00'));
    DemoSeed::user($db, 'verifier@zimra.test', 'Tatenda Sibanda', 'institution', $zimra, 'verifier', createdAt: $ago(258, '09:45:00'));
    DemoSeed::user($db, 'verifier@school.test', 'Grace Mhlanga', 'institution', $school, 'verifier', createdAt: $ago(271, '11:30:00'));
    DemoSeed::user($db, 'officer@zrp.test', 'Sgt. Blessing Chikomo', 'institution', $zrp, 'officer', 'ZRP-0421', $ago(201, '09:10:00'));
    DemoSeed::user($db, 'officer2@zrp.test', 'Cst. Takudzwa Banda', 'institution', $zrp, 'officer', 'ZRP-0877', $ago(131, '09:25:00'));
    DemoSeed::user($db, 'supervisor@zrp.test', 'Insp. Ruvimbo Gumbo', 'institution', $zrp, 'supervisor', 'ZRP-0102', $ago(203, '09:00:00'));
    DemoSeed::user($db, 'auditor@oversight.test', 'Kudakwashe Moyo', 'institution', $audit, 'auditor', createdAt: $ago(248, '14:35:00'));

    DemoSeed::tenant(
        $c,
        'tendai@potvms.test',
        'Tendai Moyo',
        '63-123456 A 42',
        'TV-TEND-AI01',
        'identity_checked',
        registeredAt: '2023-05-29 18:40:00',
        checkedAt: '2023-05-31 11:05:00',
    );
    DemoSeed::tenant($c, 'rudo@potvms.test', 'Rudo Chirwa', '08-765432 B 17', 'TV-RUDO-CH02', 'pending', registeredAt: '2026-09-14 19:20:00');
};
