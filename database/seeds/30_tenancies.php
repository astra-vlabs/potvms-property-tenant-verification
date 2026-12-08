<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\Uuid;
use App\Services\TenantProfileService;

/*
 * Module C demo tenancies (§5.5), on top of 00_base and 20_properties:
 *   TN-DEMO-0001  Tendai Moyo @ STAND 4521 AVONDALE            active since 2025-06-01, open-ended
 *   TN-DEMO-0002  Rudo Chirwa @ STAND 889 BELVEDERE, Flat 2    awaiting tenant confirmation, from 2026-10-01.
 *                 Rudo's identity is still pending (00_base), so this demonstrates §12.3: she
 *                 cannot confirm until an administrator checks her ID (she may still decline)
 *   TN-DEMO-0003  Tendai Moyo @ STAND 889 BELVEDERE, Flat 1    ended (2024-01-01 → 2025-05-31)
 *   TN-DEMO-0004  national ID 45-678901 D 23 (not registered) @ STAND 889 BELVEDERE, Flat 3
 *                 awaiting tenant confirmation; linked when that person registers. Like a real
 *                 invitation it stores the normalised ID encrypted next to its hash, so
 *                 bin/rotate-keys.php can recompute the hash (backfilled if seeded earlier)
 * Each tenancy gets a realistic status history. Tendai's trust tier is raised through the
 * real contract (TenantProfileService::markTenancyConfirmed) when TN-DEMO-0001 is created.
 * Idempotent: existing references are skipped. Skips quietly if earlier seeds are missing.
 */

return static function (Container $c): void {
    $db = $c->get(Database::class);

    $kopje = DemoSeed::idBy($db, 'institutions', 'code', 'KOPJE');
    $landlord = DemoSeed::idBy($db, 'users', 'identifier', 'landlord@kopje.test');
    $tendaiUser = DemoSeed::idBy($db, 'users', 'identifier', 'tendai@potvms.test');
    $rudoUser = DemoSeed::idBy($db, 'users', 'identifier', 'rudo@potvms.test');
    $tendai = DemoSeed::idBy($db, 'tenant_profiles', 'tvms_reference', 'TV-TEND-AI01');
    $rudo = DemoSeed::idBy($db, 'tenant_profiles', 'tvms_reference', 'TV-RUDO-CH02');
    $avondale = DemoSeed::idBy($db, 'properties', 'stand_number', 'STAND 4521 AVONDALE');
    $belvedere = DemoSeed::idBy($db, 'properties', 'stand_number', 'STAND 889 BELVEDERE');
    $unit = static function (string $label) use ($db, $belvedere): ?string {
        $id = $belvedere === null ? null : $db->fetchValue('SELECT id FROM units WHERE property_id = ? AND label = ?', [$belvedere, $label]);

        return $id === null ? null : (string) $id;
    };
    $flat1 = $unit('Flat 1');
    $flat2 = $unit('Flat 2');
    $flat3 = $unit('Flat 3');
    $required = [$kopje, $landlord, $tendaiUser, $rudoUser, $tendai, $rudo, $avondale, $belvedere, $flat1, $flat2, $flat3];
    if (in_array(null, $required, true)) {
        echo "  skipped  30_tenancies.php (base users/tenants or 20_properties not seeded yet)\n";

        return;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array{0: ?string, 1: string, 2: ?string, 3: string, 4: string}> $history [from, to, by, reason, at]
     */
    $tenancy = static function (array $row, array $history) use ($db, $kopje, $landlord): bool {
        if (DemoSeed::idBy($db, 'tenancies', 'reference', (string) $row['reference']) !== null) {
            return false;
        }
        $id = Uuid::v4();
        $db->insert('tenancies', $row + [
            'id' => $id,
            'landlord_institution_id' => $kopje,
            'created_by' => $landlord,
            'unit_id' => null,
            'tenant_profile_id' => null,
            'invited_national_id_hash' => null,
            'invited_national_id_encrypted' => null,
            'end_date' => null,
        ]);
        foreach ($history as [$from, $to, $by, $reason, $at]) {
            $db->insert('tenancy_status_history', [
                'id' => Uuid::v4(),
                'tenancy_id' => $id,
                'from_status' => $from,
                'to_status' => $to,
                'changed_by' => $by,
                'reason' => $reason,
                'created_at' => $at,
            ]);
        }

        return true;
    };

    $created = $tenancy([
        'reference' => 'TN-DEMO-0001',
        'property_id' => $avondale,
        'tenant_profile_id' => $tendai,
        'start_date' => '2025-06-01',
        'status' => 'active',
        'confirmed_at' => '2025-05-28 18:42:00',
        'created_at' => '2025-05-20 10:15:00',
    ], [
        [null, 'draft', $landlord, 'Tenancy created', '2025-05-20 10:15:00'],
        ['draft', 'awaiting_tenant_confirmation', $landlord, 'Invitation sent to tenant', '2025-05-20 10:16:00'],
        ['awaiting_tenant_confirmation', 'active', $tendaiUser, 'Confirmed by tenant', '2025-05-28 18:42:00'],
    ]);
    if ($created) {
        $c->get(TenantProfileService::class)->markTenancyConfirmed($tendai);
    }

    $tenancy([
        'reference' => 'TN-DEMO-0002',
        'property_id' => $belvedere,
        'unit_id' => $flat2,
        'tenant_profile_id' => $rudo,
        'start_date' => '2026-10-01',
        'end_date' => '2027-09-30',
        'status' => 'awaiting_tenant_confirmation',
        'created_at' => '2026-09-18 09:05:00',
    ], [
        [null, 'draft', $landlord, 'Tenancy created', '2026-09-18 09:05:00'],
        ['draft', 'awaiting_tenant_confirmation', $landlord, 'Invitation sent to tenant', '2026-09-18 09:20:00'],
    ]);

    $tenancy([
        'reference' => 'TN-DEMO-0003',
        'property_id' => $belvedere,
        'unit_id' => $flat1,
        'tenant_profile_id' => $tendai,
        'start_date' => '2024-01-01',
        'end_date' => '2025-05-31',
        'status' => 'ended',
        'confirmed_at' => '2023-12-19 16:05:00',
        'ended_at' => '2025-05-31 17:30:00',
        'ended_by' => $landlord,
        'end_reason' => 'Lease ended; keys returned and flat inspected',
        'moved_out_on' => '2025-05-31',
        'created_at' => '2023-12-15 11:00:00',
    ], [
        [null, 'draft', $landlord, 'Tenancy created', '2023-12-15 11:00:00'],
        ['draft', 'awaiting_tenant_confirmation', $landlord, 'Invitation sent to tenant', '2023-12-15 11:02:00'],
        ['awaiting_tenant_confirmation', 'active', $tendaiUser, 'Confirmed by tenant', '2023-12-19 16:05:00'],
        ['active', 'ended', $landlord, 'Lease ended; keys returned and flat inspected', '2025-05-31 17:30:00'],
    ]);

    $invitedId = Hasher::normalise('45-678901 D 23', Hasher::KIND_NATIONAL_ID);
    $invitedHash = $c->get(Hasher::class)->lookup($invitedId, Hasher::KIND_NATIONAL_ID);
    $invitedEncrypted = $c->get(Crypto::class)->encrypt($invitedId);
    $inserted = $tenancy([
        'reference' => 'TN-DEMO-0004',
        'property_id' => $belvedere,
        'unit_id' => $flat3,
        'invited_national_id_hash' => $invitedHash,
        'invited_national_id_encrypted' => $invitedEncrypted,
        'start_date' => '2026-10-01',
        'status' => 'awaiting_tenant_confirmation',
        'created_at' => '2026-09-20 14:40:00',
    ], [
        [null, 'draft', $landlord, 'Tenancy created', '2026-09-20 14:40:00'],
        ['draft', 'awaiting_tenant_confirmation', $landlord, 'Invitation sent to tenant', '2026-09-20 14:41:00'],
    ]);
    if (!$inserted) {
        // Seeded before migration 010: add the encrypted copy (only where the hash still matches).
        $db->run(
            'UPDATE tenancies SET invited_national_id_encrypted = ?, updated_at = updated_at
              WHERE reference = ? AND invited_national_id_encrypted IS NULL AND invited_national_id_hash = ?',
            [$invitedEncrypted, 'TN-DEMO-0004', $invitedHash],
        );
    }
};
