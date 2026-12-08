<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\Uuid;
use App\Services\Analytics\AreaReference;

require_once __DIR__ . '/DemoSeed.php';

/*
 * Analytics demo data (new-upgrade/ANALYTICS-IMPLEMENTATION-PLAN.md). Idempotent: wards and the district and
 * province are filled only where empty, the council's jurisdiction only where unset, and each household is found
 * by its stable reference and created once.
 *
 *  1. Wards on the demo properties by locality (fictitious ward numbers for the demo), with Mutare and Gweru left
 *     without one, so /admin/analytics shows a data-completeness gap.
 *  2. Harare City Council (HRE-CC) gets Harare as its jurisdiction (/council/insights).
 *  3. A verified household for every identity-checked tenant living in a current tenancy who does not head one
 *     yet: a deterministic mix (per tenancy reference) of people living alone, couples, families with children
 *     and extended families, with dates of birth for most members (a few left blank), some members added in the
 *     last year and some delisted, so turnover, growth and the age pyramid have real, non-suppressed figures.
 *     Bulawayo's Suburbs, Mutare and Gweru stay small, so suppression ("Fewer than 5") shows too.
 *
 * Names and identity numbers are fictitious, stored as the application stores them: encrypted, with HMAC lookup
 * hashes and one household_active_identities row per active membership.
 */

return static function (Container $c): void {
    $db = $c->get(Database::class);
    $crypto = $c->get(Crypto::class);
    $hasher = $c->get(Hasher::class);

    // ------------------------------------------------------------------ 1. wards, districts, provinces
    $wards = [
        'Harare' => [
            'Mbare' => 'Ward 3', 'Belvedere' => 'Ward 6', 'Harare' => 'Ward 1', 'Marlborough' => 'Ward 16', 'Mabelreign' => 'Ward 16',
            'Avondale' => 'Ward 17', 'Belgravia' => 'Ward 17', 'Borrowdale' => 'Ward 18', 'Greendale' => 'Ward 20', 'Hatfield' => 'Ward 23',
            'Highfield' => 'Ward 26', 'Warren Park' => 'Ward 42', 'Kuwadzana' => 'Ward 44',
        ],
        'Bulawayo' => ['Hillside' => 'Ward 5', 'Suburbs' => 'Ward 1'],
    ];
    foreach ($wards as $city => $localities) {
        foreach ($localities as $locality => $ward) {
            $db->run('UPDATE properties SET ward = ? WHERE city = ? AND locality = ? AND ward IS NULL', [$ward, $city, $locality]);
        }
    }
    foreach ($db->fetchAll('SELECT DISTINCT city FROM properties WHERE district IS NULL') as $row) {
        $area = AreaReference::forCity((string) $row['city']);
        if ($area['district'] !== null) {
            $db->run(
                'UPDATE properties SET district = ?, province = ? WHERE city = ? AND district IS NULL',
                [$area['district'], $area['province'], $row['city']],
            );
        }
    }

    // ------------------------------------------------------------------ 2. the council's jurisdiction
    $db->run('UPDATE institutions SET jurisdiction_city = ? WHERE code = ? AND jurisdiction_city IS NULL', ['Harare', 'HRE-CC']);

    // ------------------------------------------------------------------ 3. households
    $admin = DemoSeed::idBy($db, 'users', 'identifier', 'admin@potvms.test');
    if ($admin === null) {
        echo "  skipped  86_analytics_demo.php households: the base accounts are not seeded yet\n";

        return;
    }
    // One current tenancy per identity-checked head (the earliest), not heading a household yet.
    $candidates = $db->fetchAll(
        'SELECT t.id AS tenancy_id, t.reference, t.start_date, tp.id AS profile_id, tp.user_id, tp.full_name_encrypted,
                tp.national_id_encrypted, tp.national_id_hash
           FROM tenancies t
           JOIN tenant_profiles tp ON tp.id = t.tenant_profile_id
           JOIN users u ON u.id = tp.user_id
          WHERE t.status IN (\'active\', \'disputed\') AND t.start_date <= CURDATE()
            AND tp.trust_tier <> \'pending\' AND tp.national_id_hash IS NOT NULL AND u.status = \'active\'
          ORDER BY t.start_date, t.reference',
    );

    $firstNames = ['Tatenda', 'Rutendo', 'Tafadzwa', 'Chipo', 'Kudzai', 'Nyasha', 'Tinashe', 'Fadzai', 'Takudzwa', 'Ruvimbo', 'Farai',
        'Tendai', 'Simbarashe', 'Vimbai', 'Tapiwa', 'Nokuthula', 'Sipho', 'Thandiwe', 'Themba', 'Busisiwe', 'Mandla', 'Ropafadzo',
        'Anesu', 'Munashe', 'Chiedza', 'Tanatswa', 'Kupakwashe', 'Rumbidzai', 'Blessing', 'Precious', 'Tawanda', 'Shingai'];
    $today = new DateTimeImmutable('today');
    $created = 0;
    $members = 0;
    $seen = [];

    foreach ($candidates as $t) {
        if (isset($seen[$t['profile_id']])) {
            continue;
        }
        $seen[$t['profile_id']] = true;
        $reference = DemoSeed::stableReference('HH', 'analytics|' . $t['reference']);
        if ($db->fetchValue('SELECT 1 FROM households WHERE reference = ?', [$reference]) !== null) {
            continue;
        }
        $headHash = (string) $t['national_id_hash'];
        if (
            $db->fetchValue('SELECT 1 FROM households WHERE head_tenant_profile_id = ? AND status <> \'dissolved\'', [$t['profile_id']]) !== null
            || $db->fetchValue('SELECT 1 FROM household_active_identities WHERE identity_hash = ?', [$headHash]) !== null
        ) {
            continue;
        }

        mt_srand(crc32('potvms-analytics|' . $t['reference']));
        $words = preg_split('/\s+/', trim($crypto->decrypt((string) $t['full_name_encrypted']))) ?: [];
        $surname = $words !== [] ? (string) end($words) : 'Moyo';
        $start = new DateTimeImmutable((string) $t['start_date']);
        $earliest = max($start, $today->modify('-20 months'));
        $span = max(1, (int) $earliest->diff($today->modify('-4 days'))->days);
        $createdAt = $earliest->modify('+' . mt_rand(0, $span) . ' days')->setTime(mt_rand(8, 20), mt_rand(0, 59));
        $verifiedAt = $createdAt->modify('+' . mt_rand(1, 3) . ' days')->setTime(mt_rand(9, 16), mt_rand(0, 59));
        if ($verifiedAt > $today) {
            $verifiedAt = $today->modify('-1 day')->setTime(10, 0);
        }

        $roll = mt_rand(1, 100);
        $kind = match (true) {
            $roll <= 18 => 'single',
            $roll <= 36 => 'couple',
            $roll <= 76 => 'with_children',
            default => 'extended',
        };
        $people = [];
        $dob = static function (int $minAge, int $maxAge) use ($today): string {
            $age = mt_rand($minAge, $maxAge);

            return $today->modify('-' . $age . ' years')->modify('-' . mt_rand(0, 360) . ' days')->format('Y-m-d');
        };
        $name = static fn (): string => $firstNames[mt_rand(0, count($firstNames) - 1)] . ' ' . $surname;
        if ($kind !== 'single') {
            $people[] = ['relationship' => 'spouse', 'dob' => $dob(24, 58)];
        }
        if ($kind === 'with_children' || ($kind === 'extended' && mt_rand(0, 1) === 1)) {
            $children = mt_rand(1, 4);
            for ($i = 0; $i < $children; $i++) {
                $people[] = ['relationship' => 'child', 'dob' => $dob(0, 22)];
            }
        }
        if ($kind === 'extended') {
            $people[] = mt_rand(1, 3) === 1
                ? ['relationship' => 'extended_family', 'dob' => $dob(66, 84)]
                : ['relationship' => 'extended_family', 'dob' => $dob(15, 40)];
            if (mt_rand(1, 3) === 1) {
                $people[] = ['relationship' => 'dependent', 'role' => 'Maid', 'dob' => $dob(22, 50)];
            }
        }

        $id = Uuid::v4();
        $db->insert('households', [
            'id' => $id,
            'reference' => $reference,
            'head_tenant_profile_id' => $t['profile_id'],
            'tenancy_id' => $t['tenancy_id'],
            'status' => 'active',
            'verified_by' => $admin,
            'verified_at' => $verifiedAt->format('Y-m-d H:i:s'),
            'created_by' => $t['user_id'],
            'created_at' => $createdAt->format('Y-m-d H:i:s'),
            'updated_at' => $verifiedAt->format('Y-m-d H:i:s'),
        ]);
        $headMember = Uuid::v4();
        $db->insert('household_members', [
            'id' => $headMember,
            'household_id' => $id,
            'person_type' => 'tenant_profile',
            'tenant_profile_id' => $t['profile_id'],
            'relationship' => 'head_of_household',
            'full_name_encrypted' => (string) $t['full_name_encrypted'],
            'identity_kind' => 'national_id',
            'identity_number_encrypted' => (string) $t['national_id_encrypted'],
            'identity_hash' => $headHash,
            'status' => 'active',
            'registered_at' => $createdAt->format('Y-m-d H:i:s'),
            'registered_by' => $t['user_id'],
        ]);
        $db->insert('household_active_identities', ['identity_hash' => $headHash, 'household_id' => $id, 'member_id' => $headMember]);

        // A former member for about a quarter of households (moved out in the last year), and a few late additions.
        if (mt_rand(1, 4) === 1) {
            $people[] = ['relationship' => 'extended_family', 'dob' => $dob(17, 30), 'left' => true];
        }
        foreach ($people as $n => $p) {
            $age = (int) (new DateTimeImmutable($p['dob']))->diff($today)->y;
            $isChild = $age < 16;
            $idType = $isChild ? 'birth_certificate' : 'national_id';
            $number = $isChild
                ? sprintf('BC %d/%05d', (int) substr($p['dob'], 0, 4), mt_rand(10000, 99999))
                : sprintf('%02d-%06d %s %02d', mt_rand(1, 89), mt_rand(100000, 999999), chr(mt_rand(65, 90)), mt_rand(10, 89));
            $kindKey = $isChild ? Hasher::KIND_BIRTH_CERTIFICATE : Hasher::KIND_NATIONAL_ID;
            $normalised = Hasher::normalise($number, $kindKey);
            $hash = $hasher->lookup($normalised, $kindKey);
            if ($db->fetchValue('SELECT 1 FROM household_persons WHERE id_hash = ?', [$hash]) !== null) {
                continue;
            }
            $late = !isset($p['left']) && $n > 0 && mt_rand(1, 6) === 1;
            $registered = $late
                ? min($today->modify('-2 days'), $createdAt->modify('+' . mt_rand(20, 200) . ' days'))->setTime(mt_rand(8, 20), mt_rand(0, 59))
                : $createdAt->modify('+' . (2 + $n) . ' minutes');
            $recordDob = mt_rand(1, 10) !== 1; // a few members were registered without a date of birth
            $full = $name();
            $personId = Uuid::v4();
            $db->insert('household_persons', [
                'id' => $personId,
                'full_name_encrypted' => $crypto->encrypt($full),
                'date_of_birth_encrypted' => $recordDob ? $crypto->encrypt($p['dob']) : null,
                'id_type' => $idType,
                'id_number_encrypted' => $crypto->encrypt($normalised),
                'id_hash' => $hash,
                'created_by' => $t['user_id'],
                'created_at' => $registered->format('Y-m-d H:i:s'),
                'updated_at' => $registered->format('Y-m-d H:i:s'),
            ]);
            $left = isset($p['left']);
            $leftAt = $left
                ? max($registered->modify('+1 day'), $today->modify('-' . mt_rand(10, 330) . ' days'))->setTime(mt_rand(8, 19), mt_rand(0, 59))
                : null;
            if ($leftAt !== null && $leftAt > $today) {
                $leftAt = $today->modify('-1 day')->setTime(12, 0);
            }
            $memberId = Uuid::v4();
            $db->insert('household_members', [
                'id' => $memberId,
                'household_id' => $id,
                'person_type' => 'household_person',
                'household_person_id' => $personId,
                'relationship' => $p['relationship'],
                'dependent_role' => $p['role'] ?? null,
                'full_name_encrypted' => $crypto->encrypt($full),
                'date_of_birth_encrypted' => $recordDob ? $crypto->encrypt($p['dob']) : null,
                'identity_kind' => $idType,
                'identity_number_encrypted' => $crypto->encrypt($normalised),
                'identity_hash' => $hash,
                'status' => $left ? 'delisted' : 'active',
                'registered_at' => $registered->format('Y-m-d H:i:s'),
                'registered_by' => $t['user_id'],
                'delisted_at' => $leftAt?->format('Y-m-d H:i:s'),
                'delisted_by' => $left ? $t['user_id'] : null,
                'delisted_by_role' => $left ? 'head' : null,
                'delisting_reason_encrypted' => $left ? $crypto->encrypt('Moved out to live on their own.') : null,
            ]);
            if (!$left) {
                $db->insert('household_active_identities', ['identity_hash' => $hash, 'household_id' => $id, 'member_id' => $memberId]);
            }
            $members++;
        }
        $created++;
    }
    mt_srand();

    echo '  analytics demo: ' . $created . ' household(s) and ' . $members . ' member(s) added; wards set on '
        . (int) $db->fetchValue('SELECT COUNT(*) FROM properties WHERE ward IS NOT NULL') . ' propert(ies)' . "\n";
};
