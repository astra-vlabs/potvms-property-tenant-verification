<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Uuid;

/*
 * Module B demo properties (§5.3). Later seeds look these up by stand number:
 *   KOPJE     STAND 4521 AVONDALE   single, residential, endorsed   14 King George Road, Avondale (Harare)
 *   KOPJE     STAND 889 BELVEDERE   multi, residential, endorsed    3 Tongogara Avenue, Belvedere (Harare); Flat 1 .. Flat 4
 *   LL-CHIPO  STAND 77 MABELREIGN   single, residential, pending    7 Bishop Gaul Avenue, Mabelreign (Harare)
 *
 * Idempotent: existing properties and units are left untouched. Skips quietly if the base seed
 * (institutions and users) has not run yet.
 */

return static function (Container $c): void {
    $db = $c->get(Database::class);
    $crypto = $c->get(Crypto::class);

    $kopje = DemoSeed::idBy($db, 'institutions', 'code', 'KOPJE');
    $chipo = DemoSeed::idBy($db, 'institutions', 'code', 'LL-CHIPO');
    $kopjeLandlord = DemoSeed::idBy($db, 'users', 'identifier', 'landlord@kopje.test');
    $chipoLandlord = DemoSeed::idBy($db, 'users', 'identifier', 'chipo.landlord@potvms.test');
    $admin = DemoSeed::idBy($db, 'users', 'identifier', 'admin@potvms.test');
    if ($kopje === null || $chipo === null || $kopjeLandlord === null || $chipoLandlord === null || $admin === null) {
        echo "  skipped  20_properties.php (base institutions/users missing)\n";

        return;
    }

    $property = static function (array $p) use ($db, $crypto): string {
        $existing = DemoSeed::idBy($db, 'properties', 'stand_number', $p['stand_number']);
        if ($existing !== null) {
            return $existing;
        }
        $id = Uuid::v4();
        $endorsed = $p['endorsement_status'] === 'endorsed';
        $db->insert('properties', [
            'id' => $id,
            'stand_number' => $p['stand_number'],
            'address_encrypted' => $crypto->encrypt($p['address']),
            'city' => 'Harare',
            'locality' => $p['locality'],
            'property_type' => 'residential',
            'occupancy_type' => $p['occupancy_type'],
            'endorsement_status' => $p['endorsement_status'],
            'endorsement_note' => $endorsed ? 'Harare City Council stand register checked (demo data)' : null,
            'endorsed_by' => $endorsed ? $p['admin'] : null,
            'endorsed_at' => $endorsed ? $p['since'] . ' 11:30:00' : null,
            'managed_by_institution_id' => $p['institution'],
            'created_by' => $p['created_by'],
            'created_at' => $p['since'] . ' 09:00:00',
        ]);
        $db->insert('property_management_history', [
            'id' => Uuid::v4(),
            'property_id' => $id,
            'institution_id' => $p['institution'],
            'from_date' => $p['since'],
            'changed_by' => $p['created_by'],
            'reason' => 'Registered on POTVMS',
        ]);

        return $id;
    };

    $property([
        'stand_number' => 'STAND 4521 AVONDALE',
        'address' => '14 King George Road, Avondale',
        'locality' => 'Avondale',
        'occupancy_type' => 'single',
        'endorsement_status' => 'endorsed',
        'institution' => $kopje,
        'created_by' => $kopjeLandlord,
        'admin' => $admin,
        'since' => '2023-06-01',
    ]);

    $belvedere = $property([
        'stand_number' => 'STAND 889 BELVEDERE',
        'address' => '3 Tongogara Avenue, Belvedere',
        'locality' => 'Belvedere',
        'occupancy_type' => 'multi',
        'endorsement_status' => 'endorsed',
        'institution' => $kopje,
        'created_by' => $kopjeLandlord,
        'admin' => $admin,
        'since' => '2023-06-01',
    ]);
    foreach (['Flat 1', 'Flat 2', 'Flat 3', 'Flat 4'] as $label) {
        $exists = $db->fetchValue('SELECT 1 FROM units WHERE property_id = ? AND label = ?', [$belvedere, $label]);
        if ($exists === null) {
            $db->insert('units', [
                'id' => Uuid::v4(),
                'property_id' => $belvedere,
                'label' => $label,
                'occupancy_type' => 'single',
                'status' => 'active',
                'created_by' => $kopjeLandlord,
            ]);
        }
    }

    $property([
        'stand_number' => 'STAND 77 MABELREIGN',
        'address' => '7 Bishop Gaul Avenue, Mabelreign',
        'locality' => 'Mabelreign',
        'occupancy_type' => 'single',
        'endorsement_status' => 'pending',
        'institution' => $chipo,
        'created_by' => $chipoLandlord,
        'admin' => $admin,
        'since' => date('Y-m-d'),
    ]);
};
