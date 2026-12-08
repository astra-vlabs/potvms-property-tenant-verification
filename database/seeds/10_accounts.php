<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Uuid;

require_once __DIR__ . '/DemoSeed.php';

/*
 * Accounts, onboarding & identity demo data (Module A). Idempotent; skipped until
 * 00_base.php has created the institutions, the administrator and the tenants.
 *
 *   - Tendai Moyo (TV-TEND-AI01) has a pending identity change request (full name), shown
 *     on /admin/identity next to Rudo Chirwa's pending identity check.
 *   - dormant.verifier@cbz.test has not signed in for 200 days and is flagged for the access
 *     review (/admin/users/review), as FlagInactiveAccountsJob would have done.
 *   - former.agent@kopje.test is a deactivated landlord account with its reason recorded.
 *   - The seeded tenants are active accounts, as if they had followed their registration
 *     email link: email_verified_at is set to their creation time.
 */

return static function (Container $c): void {
    $db = $c->get(Database::class);
    $tendai = DemoSeed::idBy($db, 'tenant_profiles', 'tvms_reference', 'TV-TEND-AI01');
    $cbz = DemoSeed::idBy($db, 'institutions', 'code', 'CBZ');
    $kopje = DemoSeed::idBy($db, 'institutions', 'code', 'KOPJE');
    $admin = DemoSeed::idBy($db, 'users', 'identifier', 'admin@potvms.test');
    if ($tendai === null || $cbz === null || $kopje === null || $admin === null) {
        return;
    }

    // Seeded tenants count as having confirmed their email address (registration verification).
    $db->run(
        'UPDATE users SET email_verified_at = created_at
          WHERE role = ? AND status = ? AND email_verified_at IS NULL',
        ['tenant', 'active'],
    );

    // Pending identity change request for Tendai, submitted a few days ago (an earlier run's request,
    // stamped the moment it seeded, moves back to then).
    $submitted = DemoSeed::daysAgo(3, '18:25:00');
    $hasRequest = $db->fetchValue(
        'SELECT 1 FROM identity_change_requests WHERE tenant_profile_id = ? AND field = ?',
        [$tendai, 'full_name'],
    );
    if ($hasRequest === null) {
        $db->insert('identity_change_requests', [
            'id' => Uuid::v4(),
            'tenant_profile_id' => $tendai,
            'field' => 'full_name',
            'new_value_encrypted' => $c->get(Crypto::class)->encrypt('Tendai Rufaro Moyo'),
            'reason' => 'Middle name added on my re-issued national ID card',
            'status' => 'pending',
            'created_at' => $submitted,
            'updated_at' => $submitted,
        ]);
    } else {
        $db->run(
            'UPDATE identity_change_requests SET updated_at = updated_at, created_at = ?
              WHERE tenant_profile_id = ? AND field = ? AND status = ? AND created_at > ?',
            [$submitted, $tendai, 'full_name', 'pending', $submitted],
        );
    }

    // A dormant institution account, flagged for the periodic access review.
    $dormant = DemoSeed::user($db, 'dormant.verifier@cbz.test', 'Tapiwa Marufu', 'institution', $cbz, 'verifier');
    $db->run(
        'UPDATE users SET created_by = ?, created_at = ?, last_login_at = ?, review_flagged_at = ?
          WHERE id = ? AND last_login_at IS NULL',
        [
            $admin,
            date('Y-m-d H:i:s', strtotime('-300 days')),
            date('Y-m-d H:i:s', strtotime('-200 days')),
            date('Y-m-d H:i:s', strtotime('-2 days')),
            $dormant,
        ],
    );

    // A deactivated landlord account with its reason on record.
    // Simba joined Kopje in February 2024 (never "today": the reports would count him as a new account).
    $former = DemoSeed::user($db, 'former.agent@kopje.test', 'Simba Chuma', 'landlord', $kopje, createdAt: '2024-02-12 09:15:00');
    $db->run(
        'UPDATE users SET status = ?, status_reason = ?, created_by = ?, session_version = session_version + 1
          WHERE id = ? AND status = ?',
        ['deactivated', 'Left Kopje Property Managers in August 2026', $admin, $former, 'active'],
    );
};
