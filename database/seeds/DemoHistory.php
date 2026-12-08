<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\Storage;
use App\Core\Uuid;
use App\Repositories\InvestigativeSubjectDataRepository;
use App\Services\CertificatePdfBuilder;
use App\Services\TenantProfileService;

/**
 * Demo history for the role dashboards (loaded by 80_history.php), generated relative to the
 * day the seed runs so every "last 30 days / 12 weeks / 12 months" chart has shape:
 *
 *   Institutions  +6: Zambezi Commercial Bank (ZCB, bank, L2), Mosi Mobile (MOSI, mno, L2),
 *                 Harare City Council (HRE-CC), Mazowe Valley University (MVU), Highveld
 *                 Electricity Distribution (HVED) and Mukuvisi Pension Fund (MUKUVISI-PF, suspended).
 *                 Verifiers verifier@zcb.test and verifier@mosimobile.test (demo password).
 *   Portfolio     Kopje: 10 properties / 35 units (Harare, Bulawayo, Gweru, Mutare); Chipo: 5 / 15.
 *                 Mostly endorsed; STAND 15530 MKOBA and STAND 961 MURAMBI pending; STAND 5120
 *                 KUWADZANA rejected. Occupancy about 82% for both landlords.
 *   Tenants       ~60 profiles (.test emails): mostly tenancy_confirmed, a few identity_checked,
 *                 5 pending (2 with a rejected review note) in the admin identity queue.
 *   Tenancies     ~77 over 18 months: active, disputed, ended, terminated, awaiting confirmation,
 *                 rejected, one draft and one confirmed-but-upcoming. Tendai gets an earlier ended
 *                 tenancy (STAND 1187 HIGHFIELD, 2023) and two older certificates.
 *   Certificates  ~50 requests over 12 months (approved ~38 with certificates, rejected, and 7 open:
 *                 4 requested + 1 under review in the admin queue, 2 waiting for more information).
 *   Verifications ~2,500 records over 180 days (CBZ, ZIMRA, Prince Edward heaviest; ZCB; Mosi Mobile
 *                 from its onboarding), weekday pattern, growth, month-end / term-start / tax-date
 *                 spikes; outcomes follow each certificate's real status at the time of the check.
 *   ZRP           13 more investigative requests over 6 months in every status, with subjects,
 *                 case notes, an extension, flags and tenant notices (sent, scheduled, deferred).
 *   Also          identity change requests, ratings (moderation and dispute queues), documents.
 *
 * Every row respects the schema and the modules' rules (one tenancy at a time per single space,
 * certificates capped by the tenancy and revoked when it ends, consent codes consumed by Level 2
 * checks, ZRP separation of duties). No audit_logs, mail_outbox or deferred_actions rows.
 */
final class DemoHistory
{
    /** Fixed PRNG seed; each section reseeds with SEED + its number so sections stay independent. */
    private const SEED = 20260925;
    private const DAY = 86400;
    private const HOUR = 3600;
    private const RECORD_TARGET = 2500;
    private const RECORD_DAYS = 180;

    private readonly Database $db;
    private readonly Crypto $crypto;
    private readonly Hasher $hasher;
    private readonly int $now;
    private readonly int $today;

    /** @var array<string, string> institution code => id */
    private array $inst = [];
    /** @var array<string, string> base account identifier => user id */
    private array $base = [];
    /** @var array<string, string> institution code => landlord user id */
    private array $landlords = [];
    /** @var array<string, string> institution code => verifier user id */
    private array $verifiers = [];
    /** @var array<string, array<string, mixed>> */
    private array $properties = [];
    /** @var array<string, array<string, mixed>> */
    private array $spaces = [];
    /** @var array<string, array<string, mixed>> */
    private array $tenancies = [];
    /** @var array<string, array<string, mixed>> */
    private array $tenants = [];
    /** @var list<array<string, mixed>> */
    private array $requests = [];
    /** @var array<string, int> */
    private array $added = [];
    /** @var array<string, true> normalised identity numbers already handed out */
    private array $usedIds = [];
    /** @var array<string, mixed>|null the space's previous occupant's tenancy while planning the next one */
    private ?array $prior = null;

    public function __construct(private readonly Container $c)
    {
        $this->db = $c->get(Database::class);
        $this->crypto = $c->get(Crypto::class);
        $this->hasher = $c->get(Hasher::class);
        $this->now = time();
        $this->today = (int) strtotime('today');
    }

    public function run(): void
    {
        if (!$this->loadBase()) {
            echo "  skipped  80_history.php (run the earlier seeds first: base accounts, properties, tenancies)\n";

            return;
        }
        try {
            $this->section(1);
            $this->institutions();
            $this->section(2);
            $this->portfolio();
            $this->section(3);
            $this->planTenancies();
            $this->section(4);
            $this->planTenants();
            $this->insertTenants();
            $this->insertTenancies();
            $this->section(5);
            $this->identityChanges();
            $this->section(6);
            $this->certificates();
            $this->section(7);
            $this->verificationRecords();
            $this->section(8);
            $this->zrp();
            $this->section(9);
            $this->ratings();
            $this->section(10);
            $this->documents();
        } finally {
            mt_srand();
        }
        $parts = [];
        foreach ($this->added as $what => $n) {
            if ($n > 0) {
                $parts[] = $what . ' +' . $n;
            }
        }
        echo '  history  ' . ($parts === [] ? 'already seeded, nothing added' : implode(', ', $parts)) . "\n";
    }

    // ================================================================== base

    private function loadBase(): bool
    {
        foreach (['KOPJE', 'LL-CHIPO', 'CBZ', 'ZIMRA', 'PRINCE-EDWARD', 'ZRP-HRE'] as $code) {
            $id = DemoSeed::idBy($this->db, 'institutions', 'code', $code);
            if ($id === null) {
                return false;
            }
            $this->inst[$code] = $id;
        }
        $accounts = [
            'admin@potvms.test', 'landlord@kopje.test', 'chipo.landlord@potvms.test', 'verifier@cbz.test',
            'verifier@zimra.test', 'verifier@school.test', 'officer@zrp.test', 'officer2@zrp.test',
            'supervisor@zrp.test', 'tendai@potvms.test',
        ];
        foreach ($accounts as $identifier) {
            $id = DemoSeed::idBy($this->db, 'users', 'identifier', $identifier);
            if ($id === null) {
                return false;
            }
            $this->base[$identifier] = $id;
        }
        $this->landlords = ['KOPJE' => $this->base['landlord@kopje.test'], 'LL-CHIPO' => $this->base['chipo.landlord@potvms.test']];
        $this->verifiers = [
            'CBZ' => $this->base['verifier@cbz.test'],
            'ZIMRA' => $this->base['verifier@zimra.test'],
            'PRINCE-EDWARD' => $this->base['verifier@school.test'],
        ];

        $tendai = $this->db->fetchOne(
            'SELECT id, full_name_encrypted, national_id_hash, identity_checked_at, created_at FROM tenant_profiles WHERE tvms_reference = ?',
            ['TV-TEND-AI01'],
        );
        $tn3 = DemoSeed::idBy($this->db, 'tenancies', 'reference', 'TN-DEMO-0003');
        if ($tendai === null || $tn3 === null) {
            return false;
        }
        $this->tenants['TENDAI'] = [
            'key' => 'TENDAI', 'kind' => 'demo', 'userId' => $this->base['tendai@potvms.test'], 'profileId' => (string) $tendai['id'],
            'nameEnc' => (string) $tendai['full_name_encrypted'], 'nidHash' => (string) $tendai['national_id_hash'],
            'idType' => 'national_id', 'checked' => $this->time((string) ($tendai['identity_checked_at'] ?? $tendai['created_at'])),
            'registered' => $this->time((string) $tendai['created_at']),
        ];

        foreach (['AVONDALE' => 'STAND 4521 AVONDALE', 'BELVEDERE' => 'STAND 889 BELVEDERE'] as $key => $stand) {
            $row = $this->db->fetchOne(
                'SELECT id, address_encrypted, city, endorsement_status, endorsed_at, created_at FROM properties WHERE stand_number = ?',
                [$stand],
            );
            if ($row === null) {
                return false;
            }
            $this->properties[$key] = [
                'key' => $key, 'id' => (string) $row['id'], 'inst' => 'KOPJE', 'stand' => $stand,
                'addressEnc' => (string) $row['address_encrypted'], 'city' => (string) $row['city'],
                'endorsement' => (string) $row['endorsement_status'],
                'endorsedAt' => $row['endorsed_at'] === null ? null : $this->time((string) $row['endorsed_at']),
                'created' => $this->time((string) $row['created_at']), 'units' => [],
            ];
        }
        $units = $this->db->fetchAll('SELECT id, label FROM units WHERE property_id = ? ORDER BY label', [$this->properties['BELVEDERE']['id']]);
        foreach ($units as $unit) {
            $label = (string) $unit['label'];
            $this->properties['BELVEDERE']['units'][$label] = (string) $unit['id'];
            $this->spaces['BELVEDERE/' . $label] = ['property' => 'BELVEDERE', 'label' => $label, 'unitId' => (string) $unit['id']];
        }

        foreach (['63-123456 A 42', '08-765432 B 17', '45-678901 D 23', '59-246810 F 07'] as $id) {
            $this->usedIds[Hasher::normalise($id, Hasher::KIND_NATIONAL_ID)] = true;
        }

        return true;
    }

    // ================================================================== institutions

    private function institutions(): void
    {
        $admin = $this->admin();
        // code, name, type, access level, status, status reason, onboarded (days ago), contact email
        $rows = [
            ['ZCB', 'Zambezi Commercial Bank', 'bank', 'confirmation', 'active', null, 242, 'verifications@zcb.test'],
            ['MOSI', 'Mosi Mobile', 'mno', 'confirmation', 'active', null, 152, 'kyc@mosimobile.test'],
            ['HRE-CC', 'Harare City Council', 'council', 'validity', 'active', null, 75, 'residents@hararecity.test'],
            ['MVU', 'Mazowe Valley University', 'school', 'validity', 'active', null, 45, 'admissions@mvu.test'],
            ['HVED', 'Highveld Electricity Distribution', 'other', 'validity', 'active', null, 20, null],
            [
                'MUKUVISI-PF', 'Mukuvisi Pension Fund', 'other', 'confirmation', 'suspended',
                'Data-sharing agreement under legal review; verification paused', 110, 'members@mukuvisipf.test',
            ],
        ];
        $n = 0;
        foreach ($rows as [$code, $name, $type, $level, $status, $reason, $daysAgo, $email]) {
            $created = $this->business($this->at($daysAgo, 9, 11));
            $updated = $status === 'suspended' ? $this->business($this->at(31, 10, 15)) : $created;
            $existing = DemoSeed::idBy($this->db, 'institutions', 'code', $code);
            if ($existing !== null) {
                $this->inst[$code] = $existing;
                continue;
            }
            $id = Uuid::v4();
            $this->db->insert('institutions', [
                'id' => $id, 'name' => $name, 'code' => $code, 'type' => $type, 'access_level' => $level,
                'status' => $status, 'status_reason' => $reason, 'contact_email' => $email, 'created_by' => $admin,
                'created_at' => $this->fmt($created), 'updated_at' => $this->fmt($updated),
            ]);
            $this->inst[$code] = $id;
            $n++;
        }
        $this->added['institutions'] = $n;

        $n = 0;
        foreach ([['verifier@zcb.test', 'Rumbidzai Chari', 'ZCB', 240], ['verifier@mosimobile.test', 'Tafadzwa Mpofu', 'MOSI', 150]] as $row) {
            [$identifier, $name, $code, $daysAgo] = $row;
            $created = $this->business($this->at($daysAgo, 10, 12));
            $existing = DemoSeed::idBy($this->db, 'users', 'identifier', $identifier);
            if ($existing !== null) {
                $this->verifiers[$code] = $existing;
                continue;
            }
            $id = Uuid::v4();
            $this->db->insert('users', [
                'id' => $id, 'identifier' => $identifier, 'display_name' => $name, 'password_hash' => DemoSeed::passwordHash(),
                'role' => 'institution', 'institution_id' => $this->inst[$code], 'institution_role' => 'verifier', 'status' => 'active',
                'created_by' => $admin, 'password_changed_at' => $this->fmt($created), 'created_at' => $this->fmt($created),
                'updated_at' => $this->fmt($created),
            ]);
            $this->verifiers[$code] = $id;
            $n++;
        }
        $this->added['verifier accounts'] = $n;
    }

    // ================================================================== properties and units

    /**
     * key => [institution, stand, address, city, locality, units|null, endorsement, registered (days ago or date),
     *         endorsement decided after (days), endorsement note]
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: list<string>|null, 6: string,
     *     7: int|string, 8: int|null, 9: string|null}>
     */
    private function portfolioData(): array
    {
        $labels = static fn (string $prefix, int $count): array => array_map(
            static fn (int $i): string => $prefix . ' ' . $i,
            range(1, $count),
        );
        $harare = 'Checked against the Harare City Council stand register';

        return [
            'HIGHFIELD' => [
                'KOPJE', 'STAND 1187 HIGHFIELD', '12 Gwanzura Road, Highfield', 'Harare', 'Highfield', null, 'endorsed', '2023-06-01', 5, $harare,
            ],
            'GREENDALE' => [
                'KOPJE', 'STAND 7719 GREENDALE', '5 Glenara Avenue South, Greendale', 'Harare', 'Greendale', null, 'endorsed', 505, 4, null,
            ],
            'BORROWDALE' => [
                'KOPJE', 'STAND 6310 BORROWDALE', '9 Hindhead Avenue, Borrowdale', 'Harare', 'Borrowdale',
                ['Cottage A', 'Cottage B', 'Cottage C'], 'endorsed', 565, 6, 'Council rates statement matches the stand number',
            ],
            'HATFIELD' => [
                'KOPJE', 'STAND 3342 HATFIELD', '41 Dieppe Road, Hatfield', 'Harare', 'Hatfield', $labels('Flat', 8), 'endorsed', 545, 3, $harare,
            ],
            'MBARE' => ['KOPJE', 'STAND 512 MBARE', '17 Chaminuka Street, Mbare', 'Harare', 'Mbare', $labels('Room', 10), 'endorsed', 525, 7, null],
            'HILLSIDE' => [
                'KOPJE', 'STAND 204 HILLSIDE', '28 Cecil Avenue, Hillside', 'Bulawayo', 'Hillside',
                ['Flat A1', 'Flat A2', 'Flat A3', 'Flat B1', 'Flat B2', 'Flat B3'], 'endorsed', 485, 5,
                'Checked against the Bulawayo City Council stand register',
            ],
            'MKOBA' => ['KOPJE', 'STAND 15530 MKOBA', '15530 Mkoba Village 12', 'Gweru', 'Mkoba', null, 'pending', 12, null, null],
            'MURAMBI' => ['KOPJE', 'STAND 961 MURAMBI', '6 Park Drive, Murambi', 'Mutare', 'Murambi', $labels('Flat', 4), 'pending', 40, null, null],
            'WARREN PARK' => [
                'LL-CHIPO', 'STAND 2417 WARREN PARK', '2417 Mukuvisi Road, Warren Park', 'Harare', 'Warren Park',
                $labels('Room', 6), 'endorsed', 505, 4, $harare,
            ],
            'SUBURBS' => [
                'LL-CHIPO', 'STAND 88 SUBURBS', '14 Park Road, Suburbs', 'Bulawayo', 'Suburbs', $labels('Flat', 4), 'endorsed', 435, 6,
                'Checked against the Bulawayo City Council stand register',
            ],
            'MARLBOROUGH' => [
                'LL-CHIPO', 'STAND 41 MARLBOROUGH', '41 Harare Drive, Marlborough', 'Harare', 'Marlborough',
                $labels('Garden Flat', 5), 'endorsed', 385, 3, null,
            ],
            'KUWADZANA' => [
                'LL-CHIPO', 'STAND 5120 KUWADZANA', '5120 Kuwadzana 5', 'Harare', 'Kuwadzana', null, 'rejected', 300, 10,
                'Council register lists a different stand number for this address. Correct the stand number or upload the council letter.',
            ],
        ];
    }

    private function portfolio(): void
    {
        $admin = $this->admin();
        $plan = [];
        foreach ($this->portfolioData() as $key => [$inst, $stand, $address, $city, $locality, $units, $endorsement, $when, $after, $note]) {
            $created = is_string($when)
                ? (int) strtotime($when . ' 09:00:00')
                : $this->business($this->at($when, 9, 12));
            $decided = $after === null ? null : $this->business($created + $after * self::DAY + $this->rnd(1, 5) * self::HOUR);
            $plan[$key] = compact('inst', 'stand', 'address', 'city', 'locality', 'units', 'endorsement', 'created', 'decided', 'note');
        }

        $existing = DemoSeed::existing($this->db, 'properties', 'stand_number', array_column($plan, 'stand'));
        $properties = 0;
        $units = 0;
        foreach ($plan as $key => $p) {
            $landlord = $this->landlords[$p['inst']];
            if (isset($existing[$p['stand']])) {
                $row = $this->db->fetchOne(
                    'SELECT id, address_encrypted, endorsement_status, endorsed_at, created_at FROM properties WHERE id = ?',
                    [$existing[$p['stand']]],
                );
                $id = (string) $row['id'];
                $addressEnc = (string) $row['address_encrypted'];
                $p['endorsement'] = (string) $row['endorsement_status'];
                $p['decided'] = $row['endorsed_at'] === null ? null : $this->time((string) $row['endorsed_at']);
                $p['created'] = $this->time((string) $row['created_at']);
            } else {
                $id = Uuid::v4();
                $addressEnc = $this->crypto->encrypt($p['address']);
                $this->db->insert('properties', [
                    'id' => $id, 'stand_number' => $p['stand'], 'address_encrypted' => $addressEnc, 'city' => $p['city'],
                    'locality' => $p['locality'], 'property_type' => 'residential',
                    'occupancy_type' => $p['units'] === null ? 'single' : 'multi', 'endorsement_status' => $p['endorsement'],
                    'endorsement_note' => $p['endorsement'] === 'pending' ? null : $p['note'],
                    'endorsed_by' => $p['decided'] === null ? null : $admin,
                    'endorsed_at' => $p['decided'] === null ? null : $this->fmt($p['decided']),
                    'managed_by_institution_id' => $this->inst[$p['inst']], 'created_by' => $landlord,
                    'created_at' => $this->fmt($p['created']), 'updated_at' => $this->fmt($p['decided'] ?? $p['created']),
                ]);
                $this->db->insert('property_management_history', [
                    'id' => Uuid::v4(), 'property_id' => $id, 'institution_id' => $this->inst[$p['inst']],
                    'from_date' => date('Y-m-d', $p['created']), 'changed_by' => $landlord, 'reason' => 'Registered on POTVMS',
                    'created_at' => $this->fmt($p['created']),
                ]);
                $properties++;
            }
            $unitIds = [];
            foreach ($p['units'] ?? [] as $i => $label) {
                $unitId = $this->db->fetchValue('SELECT id FROM units WHERE property_id = ? AND label = ?', [$id, $label]);
                if ($unitId === null) {
                    $unitId = Uuid::v4();
                    $at = $this->fmt($p['created'] + 600 + 60 * $i);
                    $this->db->insert('units', [
                        'id' => $unitId, 'property_id' => $id, 'label' => $label, 'occupancy_type' => 'single', 'status' => 'active',
                        'created_by' => $landlord, 'created_at' => $at, 'updated_at' => $at,
                    ]);
                    $units++;
                }
                $unitIds[$label] = (string) $unitId;
                $this->spaces[$key . '/' . $label] = ['property' => $key, 'label' => $label, 'unitId' => (string) $unitId];
            }
            if ($p['units'] === null) {
                $this->spaces[$key] = ['property' => $key, 'label' => null, 'unitId' => null];
            }
            $this->properties[$key] = [
                'key' => $key, 'id' => $id, 'inst' => $p['inst'], 'stand' => $p['stand'], 'addressEnc' => $addressEnc,
                'address' => $p['address'], 'city' => $p['city'], 'endorsement' => $p['endorsement'],
                'endorsedAt' => $p['endorsement'] === 'endorsed' ? $p['decided'] : null, 'created' => $p['created'], 'units' => $unitIds,
            ];
        }
        $this->added['properties'] = $properties;
        $this->added['units'] = $units;
    }

    // ================================================================== tenancies (plan)

    /**
     * What happened in each lettable space. Numbers are days ago (or "In" = days from today).
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function scenarios(): array
    {
        return [
            'BELVEDERE/Flat 1' => ['cur' => ['since' => '2025-07-01']],
            'BELVEDERE/Flat 2' => ['prev' => ['start' => '2025-03-01', 'end' => '2026-08-31', 'how' => 'lease']],
            'BELVEDERE/Flat 3' => ['prev' => ['start' => '2025-04-01', 'end' => '2026-09-12', 'how' => 'landlord']],
            'BELVEDERE/Flat 4' => ['cur' => ['since' => '2025-11-01']],
            'HIGHFIELD' => [
                'tendai' => ['start' => '2023-06-01', 'end' => '2023-12-31'],
                'prev' => ['start' => '2024-01-15', 'end' => '2025-03-31', 'how' => 'lease'],
                'cur' => ['since' => '2025-04-15'],
            ],
            'GREENDALE' => ['prev' => ['end' => 300, 'how' => 'landlord'], 'cur' => ['since' => 270]],
            'MKOBA' => ['draft' => ['created' => 3, 'startIn' => 14]],
            'BORROWDALE/Cottage A' => ['cur' => ['since' => 500]],
            'BORROWDALE/Cottage B' => ['prev' => ['end' => 200, 'how' => 'tenant'], 'cur' => ['since' => 180, 'disputed' => true]],
            'BORROWDALE/Cottage C' => ['prev' => ['end' => 40, 'how' => 'landlord'], 'invite' => ['sent' => 6, 'startIn' => 10, 'to' => 'checked']],
            'HATFIELD/Flat 1' => ['cur' => ['since' => 520]],
            'HATFIELD/Flat 2' => ['prev' => ['end' => 260, 'how' => 'terminated'], 'cur' => ['since' => 240]],
            'HATFIELD/Flat 3' => ['cur' => ['since' => 400]],
            'HATFIELD/Flat 4' => ['cur' => ['since' => 350, 'resolved' => true]],
            'HATFIELD/Flat 5' => ['cur' => ['since' => 330, 'endIn' => 20], 'invite' => ['sent' => 4, 'startIn' => 21, 'to' => 'national_id']],
            'HATFIELD/Flat 6' => ['prev' => ['end' => 150, 'how' => 'lease'], 'cur' => ['since' => 120]],
            'HATFIELD/Flat 7' => [
                'prev' => ['end' => 20, 'how' => 'lease'],
                'declined' => ['sent' => 15, 'by' => 'landlord'],
                'invite' => ['sent' => 3, 'startIn' => 12, 'to' => 'national_id'],
            ],
            'HATFIELD/Flat 8' => ['cur' => ['since' => 60]],
            'MBARE/Room 1' => ['cur' => ['since' => 480]],
            'MBARE/Room 2' => ['prev' => ['end' => 330, 'how' => 'landlord'], 'cur' => ['since' => 300]],
            'MBARE/Room 3' => ['cur' => ['since' => 420, 'disputed' => true]],
            'MBARE/Room 4' => ['cur' => ['since' => 250]],
            'MBARE/Room 5' => ['prev' => ['end' => 100, 'how' => 'tenant'], 'cur' => ['since' => 85]],
            'MBARE/Room 6' => ['cur' => ['since' => 200]],
            'MBARE/Room 7' => [
                'prev' => ['end' => 70, 'how' => 'terminated'],
                'declined' => ['sent' => 55, 'by' => 'tenant'],
                'invite' => ['sent' => 9, 'startIn' => -2, 'to' => 'pending'],
            ],
            'MBARE/Room 8' => ['cur' => ['since' => 30]],
            'MBARE/Room 9' => ['cur' => ['since' => 365, 'resolved' => true]],
            'MBARE/Room 10' => ['prev' => ['end' => 210, 'how' => 'landlord'], 'cur' => ['since' => 180]],
            'HILLSIDE/Flat A1' => ['cur' => ['since' => 470]],
            'HILLSIDE/Flat A2' => ['cur' => ['since' => 440]],
            'HILLSIDE/Flat A3' => ['prev' => ['end' => 260, 'how' => 'lease'], 'cur' => ['since' => 230]],
            'HILLSIDE/Flat B1' => ['cur' => ['since' => 150]],
            'HILLSIDE/Flat B2' => ['prev' => ['end' => 15, 'how' => 'landlord'], 'invite' => ['sent' => 5, 'startIn' => 5, 'to' => 'checked']],
            'HILLSIDE/Flat B3' => ['cur' => ['since' => 300, 'disputed' => true]],
            'MURAMBI/Flat 1' => ['cur' => ['since' => 300]],
            'MURAMBI/Flat 2' => ['cur' => ['since' => 120]],
            'MURAMBI/Flat 3' => ['cur' => ['since' => 20]],
            'MURAMBI/Flat 4' => ['cur' => ['since' => 200]],
            'WARREN PARK/Room 1' => ['cur' => ['since' => 470]],
            'WARREN PARK/Room 2' => ['prev' => ['end' => 300, 'how' => 'landlord'], 'cur' => ['since' => 290]],
            'WARREN PARK/Room 3' => ['cur' => ['since' => 410]],
            'WARREN PARK/Room 4' => ['cur' => ['since' => 150, 'disputed' => true]],
            'WARREN PARK/Room 5' => [
                'prev' => ['end' => 45, 'how' => 'lease'],
                'declined' => ['sent' => 35, 'by' => 'tenant'],
                'invite' => ['sent' => 6, 'startIn' => -1, 'to' => 'pending'],
            ],
            'WARREN PARK/Room 6' => ['cur' => ['since' => 90]],
            'SUBURBS/Flat 1' => ['cur' => ['since' => 400]],
            'SUBURBS/Flat 2' => ['prev' => ['end' => 220, 'how' => 'tenant'], 'cur' => ['since' => 200]],
            'SUBURBS/Flat 3' => ['cur' => ['since' => 330]],
            'SUBURBS/Flat 4' => ['prev' => ['end' => 60, 'how' => 'landlord', 'revokes' => true], 'upcoming' => ['confirmed' => 3, 'startIn' => 6]],
            'MARLBOROUGH/Garden Flat 1' => ['cur' => ['since' => 350]],
            'MARLBOROUGH/Garden Flat 2' => ['cur' => ['since' => 310]],
            'MARLBOROUGH/Garden Flat 3' => ['prev' => ['end' => 180, 'how' => 'terminated'], 'cur' => ['since' => 160]],
            'MARLBOROUGH/Garden Flat 4' => ['cur' => ['since' => 100]],
            'MARLBOROUGH/Garden Flat 5' => ['cur' => ['since' => 40]],
            'KUWADZANA' => ['cur' => ['since' => 280]],
        ];
    }

    private function planTenancies(): void
    {
        foreach ($this->scenarios() as $spaceKey => $scenario) {
            if (!isset($this->spaces[$spaceKey])) {
                throw new LogicException("80_history: unknown space {$spaceKey}");
            }
            $this->prior = null;
            foreach (['tendai', 'prev', 'cur', 'upcoming', 'declined', 'invite', 'draft'] as $role) {
                if (!isset($scenario[$role])) {
                    continue;
                }
                $t = $this->newTenancy($spaceKey, $role);
                $spec = $scenario[$role];
                match ($role) {
                    'tendai' => $this->planTendai($t, $spec),
                    'prev' => $this->planPrevious($t, $spec),
                    'cur' => $this->planCurrent($t, $spec),
                    'upcoming' => $this->planUpcoming($t, $spec),
                    'declined' => $this->planDeclined($t, $spec),
                    'invite' => $this->planInvite($t, $spec),
                    'draft' => $this->planDraft($t, $spec),
                };
                $this->tenancies[$t['key']] = $t;
                if ($role === 'tendai' || $role === 'prev') {
                    $this->prior = $t;
                }
            }
        }
        $this->prior = null;
    }

    /**
     * @return array<string, mixed>
     */
    private function newTenancy(string $spaceKey, string $role): array
    {
        $space = $this->spaces[$spaceKey];
        $key = $spaceKey . '#' . $role;

        return [
            'key' => $key, 'id' => null, 'ref' => DemoSeed::stableReference('TN', 'history|' . $key), 'space' => $spaceKey,
            'property' => $space['property'], 'label' => $space['label'], 'unitId' => $space['unitId'],
            'inst' => $this->properties[$space['property']]['inst'], 'role' => $role, 'status' => null,
            'start' => null, 'end' => null, 'initialEnd' => null, 'created' => null, 'sent' => null, 'confirmed' => null,
            'rejectedAt' => null, 'rejectionReason' => null, 'endedAt' => null, 'endedBy' => null, 'endReason' => null,
            'movedOut' => null, 'tenant' => null, 'inviteId' => null, 'inviteKind' => null, 'history' => [], 'renewals' => [],
            'disputes' => [], 'revokes' => false,
        ];
    }

    /**
     * created → invitation sent → confirmed by the tenant, around a start date (a sitting tenant is
     * recorded when the landlord registers the property, so its tenancy is created after it began).
     *
     * @param array<string, mixed> $t
     */
    private function openTimeline(array &$t, int $start, bool $confirm): void
    {
        $propertyCreated = (int) $this->properties[$t['property']]['created'];
        if ($start - 25 * self::DAY > $propertyCreated) {
            $created = $this->business($start - $this->rnd(4, 21) * self::DAY + $this->rnd(0, 6) * self::HOUR);
        } else {
            $created = $this->business(max($propertyCreated + self::HOUR, $start - $this->rnd(4, 21) * self::DAY) + $this->rnd(0, 3) * self::DAY);
        }
        // TC14: while the previous tenancy of this space was still active, a new one could only be
        // sent if the previous lease ended before the new start date.
        $prior = $this->prior;
        if ($prior !== null && !($prior['end'] !== null && $prior['end'] < date('Y-m-d', $start))) {
            $created = max($created, $this->business((int) $prior['endedAt'] + $this->rnd(2, 48) * self::HOUR));
        }
        $created = min($created, $this->now - 3 * self::HOUR);
        $sent = $created + $this->rnd(2, 45) * 60;
        $t['created'] = $created;
        $t['sent'] = $sent;
        $t['history'][] = [null, 'draft', 'landlord', 'Tenancy created', $created];
        $t['history'][] = ['draft', 'awaiting_tenant_confirmation', 'landlord', 'Invitation sent to tenant', $sent];
        if ($confirm) {
            $confirmed = min($sent + $this->rnd(3, 90) * self::HOUR + $this->rnd(0, 59) * 60, $this->now - $this->rnd(20, 90) * 60);
            $t['confirmed'] = $confirmed;
            $t['history'][] = ['awaiting_tenant_confirmation', 'active', 'tenant', 'Confirmed by tenant', $confirmed];
        }
    }

    /**
     * @param array<string, mixed> $t
     * @param array<string, mixed> $spec
     */
    private function planTendai(array &$t, array $spec): void
    {
        $t['tenant'] = 'TENDAI';
        $t['status'] = 'ended';
        $t['start'] = $spec['start'];
        $t['end'] = '2024-05-31';
        $t['initialEnd'] = '2024-05-31';
        $t['created'] = (int) strtotime('2023-06-02 10:10:00');
        $t['sent'] = (int) strtotime('2023-06-02 10:12:00');
        $t['confirmed'] = (int) strtotime('2023-06-04 19:15:00');
        $t['endedAt'] = (int) strtotime($spec['end'] . ' 16:20:00');
        $t['endedBy'] = 'landlord';
        $t['endReason'] = 'Tenant moved to a flat in Belvedere; keys returned';
        $t['movedOut'] = $spec['end'];
        $t['history'] = [
            [null, 'draft', 'landlord', 'Tenancy created', $t['created']],
            ['draft', 'awaiting_tenant_confirmation', 'landlord', 'Invitation sent to tenant', $t['sent']],
            ['awaiting_tenant_confirmation', 'active', 'tenant', 'Confirmed by tenant', $t['confirmed']],
            ['active', 'ended', 'landlord', $t['endReason'], $t['endedAt']],
        ];
    }

    /**
     * A tenancy that has ended (lease end passed, move-out recorded) or was terminated.
     *
     * @param array<string, mixed> $t
     * @param array<string, mixed> $spec
     */
    private function planPrevious(array &$t, array $spec): void
    {
        $end = is_string($spec['end']) ? $this->dayTs($spec['end']) : $this->today - ($spec['end'] + $this->rnd(0, 5)) * self::DAY;
        $start = isset($spec['start'])
            ? $this->dayTs((string) $spec['start'])
            : $this->snap($end - $this->rnd(270, 720) * self::DAY);
        $t['start'] = date('Y-m-d', $start);
        $how = (string) $spec['how'];
        $t['revokes'] = (bool) ($spec['revokes'] ?? false);
        $this->openTimeline($t, $start, true);
        $t['movedOut'] = date('Y-m-d', $end);
        if ($how === 'lease') {
            $t['end'] = date('Y-m-d', $end);
            $t['endedAt'] = min($end + self::DAY + $this->rnd(5, 20) * 60, $this->now - 600);
            $t['endedBy'] = 'system';
            $t['endReason'] = 'Lease end date passed';
            $t['status'] = 'ended';
        } else {
            $lease = $this->leaseEnd($t['start']);
            $t['end'] = $this->chance(0.5) && $lease >= $t['movedOut'] ? $lease : null;
            $t['endedAt'] = min($end + $this->rnd(0, 2) * self::DAY + $this->rnd(15, 17) * self::HOUR + $this->rnd(0, 59) * 60, $this->now - 900);
            $t['endedBy'] = $how === 'tenant' ? 'tenant' : 'landlord';
            $t['status'] = $how === 'terminated' ? 'terminated' : 'ended';
            $t['endReason'] = match ($how) {
                'tenant' => 'Move-out recorded by tenant',
                'terminated' => 'Terminated early: ' . $this->pick([
                    'Rent arrears of three months after two written warnings',
                    'Unauthorised subletting of the room',
                    'Repeated breaches of the lease after written notice',
                ]),
                default => $this->pick([
                    'Lease ended; keys returned and flat inspected',
                    'Tenant relocated for work; deposit refunded',
                    'Moved out at the end of the lease',
                    'Tenant bought a house; keys returned early by agreement',
                ]),
            };
        }
        $t['initialEnd'] = $t['end'];
        $t['endedAt'] = max($t['endedAt'], (int) $t['confirmed'] + self::DAY);
        $t['history'][] = ['active', $t['status'], $t['endedBy'], $t['endReason'], $t['endedAt']];
    }

    /**
     * The tenancy of the person living in the space now (active or disputed).
     *
     * @param array<string, mixed> $t
     * @param array<string, mixed> $spec
     */
    private function planCurrent(array &$t, array $spec): void
    {
        $start = is_string($spec['since'])
            ? $this->dayTs($spec['since'])
            : $this->snap($this->today - ($spec['since'] + $this->rnd(0, 5)) * self::DAY);
        if ($this->prior !== null) {
            $start = max($start, $this->dayTs((string) $this->prior['movedOut']) + $this->rnd(1, 10) * self::DAY);
        }
        $t['start'] = date('Y-m-d', $start);
        $t['status'] = 'active';
        $this->openTimeline($t, $start, true);
        if (isset($spec['endIn'])) {
            $t['end'] = date('Y-m-d', $this->today + (int) $spec['endIn'] * self::DAY);
            $t['initialEnd'] = $t['end'];
        } elseif ($this->chance(0.5)) {
            $t['end'] = null;
            $t['initialEnd'] = null;
        } else {
            $end = $this->leaseEnd($t['start']);
            $t['initialEnd'] = $end;
            while ($end !== null && $this->dayTs($end) < $this->today + 15 * self::DAY) {
                $at = $this->business($this->dayTs($end) - $this->rnd(10, 35) * self::DAY);
                $new = $this->chance(0.25) ? null : $this->leaseEnd(date('Y-m-d', $this->dayTs($end) + self::DAY));
                if ($at <= (int) $t['confirmed']) {
                    $t['initialEnd'] = $new; // renewed before the tenancy was recorded on POTVMS
                } else {
                    $at = min($at, $this->now - 2 * self::HOUR);
                    $t['renewals'][] = [$at, $end, $new];
                    $t['history'][] = ['active', 'active', 'landlord', 'Renewed: end date ' . $end . ' → ' . ($new ?? 'open-ended'), $at];
                }
                $end = $new;
            }
            $t['end'] = $end;
        }
        $reasons = [
            'Tenant disputes the rent arrears claimed for the last two months',
            'Disagreement over the cost of repairs deducted from the deposit',
            'Tenant disputes the notice to vacate',
            'Rent increase not accepted by the tenant',
        ];
        if (!empty($spec['resolved'])) {
            $from = (int) $t['confirmed'] + 60 * self::DAY;
            $until = $this->now - 40 * self::DAY;
            $at = $this->business($from + $this->rnd(0, max(1, intdiv($until - $from, self::DAY))) * self::DAY);
            $resolved = $this->business($at + $this->rnd(5, 21) * self::DAY);
            $t['disputes'][] = [$at, $resolved];
            $t['history'][] = ['active', 'disputed', 'landlord', 'Disputed: ' . $this->pick($reasons), $at];
            $t['history'][] = ['disputed', 'active', 'landlord', 'Dispute resolved: ' . $this->pick([
                'Arrears settled in full',
                'Repair costs agreed with the tenant',
                'Both parties agreed a payment plan',
            ]), $resolved];
        }
        if (!empty($spec['disputed'])) {
            $at = min($this->business($this->now - $this->rnd(4, 45) * self::DAY), $this->now - 3 * self::HOUR);
            $at = max($at, (int) $t['confirmed'] + 20 * self::DAY);
            $t['disputes'][] = [$at, null];
            $t['history'][] = ['active', 'disputed', 'landlord', 'Disputed: ' . $this->pick($reasons), $at];
            $t['status'] = 'disputed';
        }
        usort($t['history'], static fn (array $a, array $b): int => $a[4] <=> $b[4]);
    }

    /**
     * Confirmed by both sides but starting in a few days: not current residence yet.
     *
     * @param array<string, mixed> $t
     * @param array<string, mixed> $spec
     */
    private function planUpcoming(array &$t, array $spec): void
    {
        $start = $this->today + (int) $spec['startIn'] * self::DAY;
        $t['start'] = date('Y-m-d', $start);
        $t['end'] = $this->leaseEnd($t['start']);
        $t['initialEnd'] = $t['end'];
        $t['status'] = 'active';
        $created = $this->business($this->now - ((int) $spec['confirmed'] + $this->rnd(2, 5)) * self::DAY);
        $t['created'] = $created;
        $t['sent'] = $created + $this->rnd(3, 30) * 60;
        $t['confirmed'] = min($this->at((int) $spec['confirmed'], 18, 21), $this->now - 3600);
        $t['history'] = [
            [null, 'draft', 'landlord', 'Tenancy created', $t['created']],
            ['draft', 'awaiting_tenant_confirmation', 'landlord', 'Invitation sent to tenant', $t['sent']],
            ['awaiting_tenant_confirmation', 'active', 'tenant', 'Confirmed by tenant', $t['confirmed']],
        ];
    }

    /**
     * An invitation the tenant declined, or the landlord withdrew.
     *
     * @param array<string, mixed> $t
     * @param array<string, mixed> $spec
     */
    private function planDeclined(array &$t, array $spec): void
    {
        $created = min($this->business($this->at((int) $spec['sent'], 9, 15)), $this->now - self::DAY);
        $t['created'] = $created;
        $t['sent'] = $created + $this->rnd(2, 30) * 60;
        $t['start'] = date('Y-m-d', $this->today - ((int) $spec['sent'] - $this->rnd(7, 14)) * self::DAY);
        $t['status'] = 'rejected';
        $t['inviteKind'] = $spec['by'] === 'landlord' ? 'national_id' : 'tenant';
        if ($spec['by'] === 'landlord') {
            $at = min($this->business($t['sent'] + $this->rnd(3, 6) * self::DAY), $this->now - self::HOUR);
            $reason = 'Withdrawn by landlord: '
                . $this->pick(['The tenant did not sign the lease.', 'The tenant withdrew before paying the deposit.']);
            $by = 'landlord';
        } else {
            $at = min($t['sent'] + $this->rnd(1, 3) * self::DAY + $this->rnd(2, 8) * self::HOUR, $this->now - self::HOUR);
            $reason = $this->pick([
                'I have decided to stay where I live now.', 'I found a place closer to my work.', 'The start date does not suit me.',
            ]);
            $by = 'tenant';
        }
        $t['rejectedAt'] = $at;
        $t['rejectionReason'] = $reason;
        $t['history'] = [
            [null, 'draft', 'landlord', 'Tenancy created', $t['created']],
            ['draft', 'awaiting_tenant_confirmation', 'landlord', 'Invitation sent to tenant', $t['sent']],
            ['awaiting_tenant_confirmation', 'rejected', $by, $reason, $at],
        ];
    }

    /**
     * An invitation waiting for the tenant (a registered tenant, a tenant whose identity is still
     * pending — blocked by §12.3 — or a person invited by national ID who has not registered).
     *
     * @param array<string, mixed> $t
     * @param array<string, mixed> $spec
     */
    private function planInvite(array &$t, array $spec): void
    {
        $created = min($this->business($this->at((int) $spec['sent'], 9, 16)), $this->now - 2 * self::HOUR);
        $t['created'] = $created;
        $t['sent'] = $created + $this->rnd(2, 25) * 60;
        $t['start'] = date('Y-m-d', $this->today + (int) $spec['startIn'] * self::DAY);
        $t['end'] = $this->chance(0.5) ? null : $this->leaseEnd($t['start']);
        $t['initialEnd'] = $t['end'];
        $t['status'] = 'awaiting_tenant_confirmation';
        $t['inviteKind'] = (string) $spec['to'];
        $t['history'] = [
            [null, 'draft', 'landlord', 'Tenancy created', $t['created']],
            ['draft', 'awaiting_tenant_confirmation', 'landlord', 'Invitation sent to tenant', $t['sent']],
        ];
    }

    /**
     * @param array<string, mixed> $t
     * @param array<string, mixed> $spec
     */
    private function planDraft(array &$t, array $spec): void
    {
        $t['created'] = min($this->business($this->at((int) $spec['created'], 9, 16)), $this->now - self::HOUR);
        $t['start'] = date('Y-m-d', $this->today + (int) $spec['startIn'] * self::DAY);
        $t['status'] = 'draft';
        $t['inviteKind'] = 'checked';
        $t['history'] = [[null, 'draft', 'landlord', 'Tenancy created', $t['created']]];
    }

    // ================================================================== tenants (plan)

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function names(): array
    {
        $list = 'Rutendo Chigumba,Tinashe Mushonga,Nyasha Gwatidzo,Farai Mazarura,Kudzai Nhamo,Chiedza Machingura,'
            . 'Tapiwa Rusike,Tsitsi Mandaza,Takudzwa Chiweshe,Nokutenda Magaya,Munyaradzi Hove,Fadzai Munyoro,'
            . 'Simbarashe Chitando,Vimbai Kaseke,Ruvimbo Mhere,Tanaka Madziva,Anesu Mlambo,Ropafadzo Chibanda,'
            . 'Kudakwashe Zhou,Panashe Mazambani,Mufaro Musonza,Shingai Matare,Tariro Shumba,Tawanda Marufu,'
            . 'Memory Gumbo,Precious Nyoni,Tonderai Mukanya,Kundai Chikore,Nyarai Mapuranga,Rufaro Zvidzai,'
            . 'Makanaka Chinembiri,Tinotenda Mupfumira,Chengetai Mutandwa,Batsirai Chirume,Sipho Ndlovu,'
            . 'Thandiwe Nyathi,Nkosana Tshuma,Sibongile Mathe,Themba Sibanda,Nomvula Masuku,Bongani Mpofu,'
            . 'Zanele Dube,Lindiwe Mhlanga,Mthokozisi Ncube,Sithabile Moyo,Busisiwe Sithole,Thulani Nkala,'
            . 'Nqobile Maphosa,Blessing Chakanyuka,Kelvin Chidembo,Tafara Gondo,Gamuchirai Nyamayaro,'
            . 'Ratidzo Mashava,Tatenda Manyika,Ngonidzashe Dzvova,Loveness Ruzvidzo,Kuda Mavhunga,'
            . 'Yeukai Chimombe,Tendekai Mandizvidza,Ashley Kanengoni,Prosper Nyakudya,Gugulethu Ngwenya,'
            . 'Mandla Dlodlo,Nokuthula Bhebhe,Tapiwanashe Mhaka,Ntombizodwa Mguni';

        return array_map(static fn (string $n): array => explode(' ', $n, 2), explode(',', $list));
    }

    private function newTenant(string $kind): string
    {
        $index = count($this->tenants); // TENDAI is entry 0
        $names = $this->names();
        if (!isset($names[$index - 1])) {
            throw new LogicException('80_history: add more tenant names');
        }
        [$first, $last] = $names[$index - 1];
        $key = 'T' . str_pad((string) $index, 2, '0', STR_PAD_LEFT);
        $domains = ['mail.test', 'inbox.test', 'webmail.test'];
        $this->tenants[$key] = [
            'key' => $key, 'kind' => $kind, 'first' => $first, 'last' => $last, 'name' => $first . ' ' . $last,
            'email' => strtolower($first . '.' . $last) . '@' . $domains[$index % 3],
            'ref' => DemoSeed::stableReference('TV', 'history|tenant|' . $key),
            'idType' => 'national_id', 'idValue' => $this->nationalId(), 'reviewNote' => null,
        ];

        return $key;
    }

    private function planTenants(): void
    {
        // Everyone living somewhere now (or about to move in) is a different person.
        foreach ($this->tenancies as $k => $t) {
            if (in_array($t['role'], ['cur', 'upcoming'], true)) {
                $this->tenancies[$k]['tenant'] = $this->newTenant('current');
            }
        }
        // Previous occupants: many moved within the portfolio, the rest left it.
        $previous = array_filter($this->tenancies, static fn (array $t): bool => $t['role'] === 'prev');
        uasort($previous, static fn (array $a, array $b): int => $a['endedAt'] <=> $b['endedAt']);
        $hasPrevious = [];
        foreach ($previous as $k => $prev) {
            $end = $this->dayTs((string) $prev['movedOut']);
            $movers = [];
            foreach ($this->tenancies as $t) {
                if (!in_array($t['role'], ['cur', 'upcoming'], true) || $t['space'] === $prev['space'] || isset($hasPrevious[$t['tenant']])) {
                    continue;
                }
                $start = $this->dayTs((string) $t['start']);
                if ($start > $end && $start <= $end + 75 * self::DAY && (int) $t['created'] > (int) $prev['confirmed']) {
                    $movers[] = (string) $t['tenant'];
                }
            }
            if ($movers !== [] && $this->chance(0.85)) {
                $tenant = $this->pick($movers);
                $hasPrevious[$tenant] = true;
                $this->tenancies[$k]['tenant'] = $tenant;
            } else {
                $this->tenancies[$k]['tenant'] = $this->newTenant('former');
            }
        }
        // Declined invitations were declined by people who stayed where they live.
        foreach ($this->tenancies as $k => $t) {
            if ($t['role'] !== 'declined') {
                continue;
            }
            if ($t['inviteKind'] === 'national_id') {
                $this->tenancies[$k]['inviteId'] = $this->nationalId();
                continue;
            }
            $stayers = [];
            foreach ($this->tenancies as $other) {
                if ($other['role'] === 'cur' && $other['space'] !== $t['space'] && (int) $other['confirmed'] < (int) $t['created'] - 20 * self::DAY) {
                    $stayers[] = (string) $other['tenant'];
                }
            }
            $this->tenancies[$k]['tenant'] = $this->pick($stayers);
        }
        foreach ($this->tenancies as $k => $t) {
            if ($t['role'] === 'invite') {
                if ($t['inviteKind'] === 'national_id') {
                    $this->tenancies[$k]['inviteId'] = $this->nationalId();
                } else {
                    $this->tenancies[$k]['tenant'] = $this->newTenant($t['inviteKind'] === 'pending' ? 'pending' : 'checked');
                }
            } elseif ($t['role'] === 'draft') {
                $this->tenancies[$k]['tenant'] = $this->newTenant('checked');
            }
        }
        // Registrations still waiting for the identity check (two of them already reviewed once).
        $notes = [
            'The ID copy is cut off at the bottom, so the identity number cannot be read. Upload a full, clear scan of the card.',
            'The name on the ID card does not match the name on your profile. Upload the correct document or request a name change.',
        ];
        foreach ([null, $notes[0], $notes[1]] as $note) {
            $key = $this->newTenant('pending');
            $this->tenants[$key]['reviewNote'] = $note;
        }
        // Two tenants registered with a passport (foreign nationals).
        $current = array_keys(array_filter($this->tenants, static fn (array $p): bool => $p['kind'] === 'current'));
        foreach ([$current[7], $current[29]] as $i => $key) {
            unset($this->usedIds[Hasher::normalise((string) $this->tenants[$key]['idValue'], Hasher::KIND_NATIONAL_ID)]);
            $this->tenants[$key]['idType'] = 'passport';
            $this->tenants[$key]['idValue'] = ($i === 0 ? 'ZN' : 'MW') . $this->rnd(1000000, 9999999);
        }
        $this->planTenantDates();
    }

    /**
     * Registration, identity check and last sign-in of each planned tenant, consistent with
     * their tenancies (registered before being invited, checked before confirming).
     */
    private function planTenantDates(): void
    {
        $byTenant = [];
        foreach ($this->tenancies as $t) {
            if ($t['tenant'] !== null && $t['tenant'] !== 'TENDAI') {
                $byTenant[$t['tenant']][] = $t;
            }
        }
        foreach ($this->tenants as $key => $p) {
            if ($key === 'TENDAI') {
                continue;
            }
            $own = $byTenant[$key] ?? [];
            $firstCreated = $own === [] ? null : min(array_map(static fn (array $t): int => (int) $t['created'], $own));
            $confirms = array_filter(array_map(static fn (array $t): ?int => $t['confirmed'], $own));
            $firstConfirmed = $confirms === [] ? null : min($confirms);
            if ($firstCreated === null) {
                $registered = $this->now - $this->rnd(1, 14) * self::DAY - $this->rnd(1, 10) * self::HOUR;
            } else {
                $registered = $firstCreated - $this->rnd(2, 25) * self::DAY + $this->rnd(-3, 5) * self::HOUR;
            }
            $registered = min($registered, $this->now - 3 * self::HOUR);
            $checked = null;
            $reviewedAt = null;
            if ($p['kind'] !== 'pending') {
                $checked = $this->business($registered + $this->rnd(2, 40) * self::HOUR);
                if ($firstConfirmed !== null && $checked >= $firstConfirmed - 1800) {
                    $checked = $registered + intdiv($firstConfirmed - $registered, 2);
                }
                $checked = min($checked, $this->now - 1800);
                $reviewedAt = $checked;
            } elseif ($p['reviewNote'] !== null) {
                $reviewedAt = min($this->business($registered + $this->rnd(4, 30) * self::HOUR), $this->now - 600);
            }
            $lastEvent = max([$registered, ...array_map(static fn (array $t): int => (int) ($t['confirmed'] ?? $t['created']), $own)]);
            $lastLogin = match ($p['kind']) {
                'current' => max($lastEvent + 600, $this->now - $this->rnd(1, 40 * 24) * self::HOUR),
                'former' => $this->formerLastLogin($own, $lastEvent),
                'checked' => max($registered + 900, $this->now - $this->rnd(1, 72) * self::HOUR),
                default => max($registered + $this->rnd(2, 30) * 60, $reviewedAt === null ? 0 : $reviewedAt + $this->rnd(1, 20) * self::HOUR),
            };
            $this->tenants[$key] += [
                'registered' => $registered,
                'verifiedEmail' => $registered + $this->rnd(2, 30) * 60,
                'checked' => $checked,
                'reviewedAt' => $reviewedAt,
                'trust' => match ($p['kind']) {
                    'current', 'former' => 'tenancy_confirmed',
                    'checked' => 'identity_checked',
                    default => 'pending',
                },
                'lastLogin' => min($lastLogin, $this->now - 300),
            ];
        }
    }

    /**
     * @param list<array<string, mixed>> $own
     */
    private function formerLastLogin(array $own, int $lastEvent): int
    {
        $ended = array_filter(array_map(static fn (array $t): ?int => $t['endedAt'], $own));

        return ($ended === [] ? $lastEvent : max($ended)) + $this->rnd(0, 10) * self::DAY + $this->rnd(1, 12) * self::HOUR;
    }

    /**
     * A fictional identity number in the national format (63-1234567 A 42), never handed out twice.
     */
    private function nationalId(): string
    {
        $districts = ['63', '08', '29', '42', '58', '70', '75', '13', '22', '47', '03', '18'];
        $letters = 'ABCDEFGHJKLMNPQRSTVWXYZ';
        do {
            $id = $this->pick($districts) . '-' . $this->rnd(100000, 9999999) . ' ' . $letters[$this->rnd(0, 22)]
                . ' ' . str_pad((string) $this->rnd(1, 86), 2, '0', STR_PAD_LEFT);
            $normalised = Hasher::normalise($id, Hasher::KIND_NATIONAL_ID);
        } while (isset($this->usedIds[$normalised]) || !TenantProfileService::isValidNationalId($id));
        $this->usedIds[$normalised] = true;

        return $id;
    }

    // ================================================================== tenants and tenancies (insert)

    private function insertTenants(): void
    {
        $planned = array_filter($this->tenants, static fn (array $p): bool => $p['key'] !== 'TENDAI');
        $profiles = DemoSeed::existing($this->db, 'tenant_profiles', 'tvms_reference', array_column($planned, 'ref'));
        $users = DemoSeed::existing($this->db, 'users', 'identifier', array_column($planned, 'email'));
        $this->avoidIdentityClashes($planned, $profiles);
        $planned = array_filter($this->tenants, static fn (array $p): bool => $p['key'] !== 'TENDAI');
        $admin = $this->admin();
        $userRows = [];
        $profileRows = [];
        foreach ($planned as $key => $p) {
            if (isset($profiles[$p['ref']])) {
                $row = (array) $this->db->fetchOne(
                    'SELECT id, user_id, full_name_encrypted, national_id_hash FROM tenant_profiles WHERE id = ?',
                    [$profiles[$p['ref']]],
                );
                $this->tenants[$key]['profileId'] = (string) $row['id'];
                $this->tenants[$key]['userId'] = (string) $row['user_id'];
                $this->tenants[$key]['nameEnc'] = (string) $row['full_name_encrypted'];
                $this->tenants[$key]['nidHash'] = $row['national_id_hash'] === null ? null : (string) $row['national_id_hash'];
                continue;
            }
            if (isset($users[$p['email']])) {
                throw new LogicException("80_history: {$p['email']} exists without its demo profile {$p['ref']}");
            }
            $userId = Uuid::v4();
            $profileId = Uuid::v4();
            $nameEnc = $this->crypto->encrypt($p['name']);
            $isPassport = $p['idType'] === 'passport';
            $kind = $isPassport ? Hasher::KIND_PASSPORT : Hasher::KIND_NATIONAL_ID;
            $idHash = $this->hasher->lookup((string) $p['idValue'], $kind);
            $idEnc = $this->crypto->encrypt((string) $p['idValue']);
            $userRows[] = [
                'id' => $userId, 'identifier' => $p['email'], 'display_name' => $p['name'], 'password_hash' => DemoSeed::passwordHash(),
                'role' => 'tenant', 'status' => 'active', 'last_login_at' => $this->fmt($p['lastLogin']),
                'password_changed_at' => $this->fmt($p['registered']), 'email_verified_at' => $this->fmt($p['verifiedEmail']),
                'created_at' => $this->fmt($p['registered']), 'updated_at' => $this->fmt($p['lastLogin']),
            ];
            $profileRows[] = [
                'id' => $profileId, 'user_id' => $userId, 'tvms_reference' => $p['ref'], 'full_name_encrypted' => $nameEnc,
                'national_id_encrypted' => $isPassport ? null : $idEnc, 'national_id_hash' => $isPassport ? null : $idHash,
                'passport_encrypted' => $isPassport ? $idEnc : null, 'passport_hash' => $isPassport ? $idHash : null,
                'trust_tier' => $p['trust'], 'identity_checked_by' => $p['checked'] === null ? null : $admin,
                'identity_checked_at' => $p['checked'] === null ? null : $this->fmt($p['checked']),
                'identity_review_note' => $p['reviewNote'],
                'identity_reviewed_at' => $p['reviewedAt'] === null ? null : $this->fmt($p['reviewedAt']),
                'created_at' => $this->fmt($p['registered']),
                'updated_at' => $this->fmt($p['reviewedAt'] ?? $p['registered']),
            ];
            $this->tenants[$key]['profileId'] = $profileId;
            $this->tenants[$key]['userId'] = $userId;
            $this->tenants[$key]['nameEnc'] = $nameEnc;
            $this->tenants[$key]['nidHash'] = $isPassport ? null : $idHash;
        }
        DemoSeed::insertMany($this->db, 'users', $userRows);
        $this->added['tenants'] = DemoSeed::insertMany($this->db, 'tenant_profiles', $profileRows);
    }

    /**
     * A generated identity number that happens to belong to someone else in this database (for
     * example a registration made while testing) is replaced, deterministically, before insert.
     *
     * @param array<string, array<string, mixed>> $planned
     * @param array<string, string> $existingProfiles tvms_reference => id
     */
    private function avoidIdentityClashes(array $planned, array $existingProfiles): void
    {
        $hashes = [];
        foreach ($planned as $key => $p) {
            if (!isset($existingProfiles[$p['ref']]) && $p['idType'] === 'national_id') {
                $hashes[$this->hasher->lookup((string) $p['idValue'], Hasher::KIND_NATIONAL_ID)] = $key;
            }
        }
        if ($hashes === []) {
            return;
        }
        $taken = $this->db->fetchAll(
            'SELECT national_id_hash FROM tenant_profiles WHERE national_id_hash IN (' . Database::placeholders(array_keys($hashes)) . ')',
            array_keys($hashes),
        );
        foreach ($taken as $row) {
            $key = $hashes[(string) $row['national_id_hash']];
            $digits = substr((string) hexdec(substr(hash('sha256', 'clash|' . $key), 0, 12)), 0, 7);
            $this->tenants[$key]['idValue'] = '63-' . str_pad($digits, 7, '1') . ' K 99';
        }
    }

    private function insertTenancies(): void
    {
        $planned = array_filter($this->tenancies, static fn (array $t): bool => empty($t['existingDemo']));
        $existing = DemoSeed::existing($this->db, 'tenancies', 'reference', array_column($planned, 'ref'));
        $rows = [];
        $history = [];
        foreach ($planned as $key => $t) {
            if (isset($existing[$t['ref']])) {
                $this->tenancies[$key]['id'] = $existing[$t['ref']];
                continue;
            }
            $id = Uuid::v4();
            $this->tenancies[$key]['id'] = $id;
            $landlord = $this->landlords[$t['inst']];
            $tenantUser = $t['tenant'] === null ? null : (string) $this->tenants[$t['tenant']]['userId'];
            $inviteHash = null;
            $inviteEnc = null;
            if ($t['inviteId'] !== null) {
                $normalised = Hasher::normalise((string) $t['inviteId'], Hasher::KIND_NATIONAL_ID);
                $inviteHash = $this->hasher->lookup($normalised, Hasher::KIND_NATIONAL_ID);
                $inviteEnc = $this->crypto->encrypt($normalised);
            }
            $last = max(array_map(static fn (array $h): int => (int) $h[4], $t['history']));
            $rows[] = [
                'id' => $id, 'reference' => $t['ref'], 'property_id' => $this->properties[$t['property']]['id'], 'unit_id' => $t['unitId'],
                'tenant_profile_id' => $t['tenant'] === null ? null : (string) $this->tenants[$t['tenant']]['profileId'],
                'invited_national_id_hash' => $inviteHash, 'invited_national_id_encrypted' => $inviteEnc,
                'landlord_institution_id' => $this->inst[$t['inst']], 'created_by' => $landlord,
                'start_date' => $t['start'], 'end_date' => $t['end'], 'status' => $t['status'],
                'confirmed_at' => $t['confirmed'] === null ? null : $this->fmt($t['confirmed']),
                'rejected_at' => $t['rejectedAt'] === null ? null : $this->fmt($t['rejectedAt']),
                'rejection_reason' => $t['rejectionReason'],
                'ended_at' => $t['endedAt'] === null ? null : $this->fmt($t['endedAt']),
                'ended_by' => match ($t['endedBy']) {
                    'landlord' => $landlord,
                    'tenant' => $tenantUser,
                    default => null,
                },
                'end_reason' => $t['endReason'], 'moved_out_on' => $t['movedOut'],
                'created_at' => $this->fmt($t['created']), 'updated_at' => $this->fmt($last),
            ];
            foreach ($t['history'] as [$from, $to, $by, $reason, $at]) {
                $history[] = [
                    'id' => Uuid::v4(), 'tenancy_id' => $id, 'from_status' => $from, 'to_status' => $to,
                    'changed_by' => match ($by) {
                        'landlord' => $landlord,
                        'tenant' => $tenantUser,
                        default => null,
                    },
                    'reason' => mb_substr($reason, 0, 255), 'created_at' => $this->fmt($at),
                ];
            }
        }
        $this->added['tenancies'] = DemoSeed::insertMany($this->db, 'tenancies', $rows);
        DemoSeed::insertMany($this->db, 'tenancy_status_history', $history);
    }

    // ================================================================== identity change requests

    private function identityChanges(): void
    {
        $current = array_values(array_filter(
            $this->tenants,
            static fn (array $p): bool => $p['kind'] === 'current' && $p['idType'] === 'national_id',
        ));
        $pick = function () use (&$current): array {
            $i = $this->rnd(0, count($current) - 1);
            $p = $current[$i];
            array_splice($current, $i, 1);

            return $p;
        };
        $admin = $this->admin();
        $plans = [];
        // Waiting in the admin queue.
        $p = $pick();
        $plans[] = [$p, 'full_name', $p['first'] . ' ' . $this->pick(['Mhlanga-', 'Chiweshe-', 'Ncube-']) . $p['last'],
            'Married in August; my new surname is on my re-issued ID card', 'pending', 2, null];
        $p = $pick();
        $plans[] = [
            $p, 'national_id', $this->nationalId(), 'The Registrar General corrected a digit in my ID number; new card attached', 'pending', 5, null,
        ];
        // Decided over the last six months (an approved name change is the profile's name now).
        $approvals = [
            [150, 'Middle name added on my new ID card'],
            [95, 'Spelling of my surname corrected by the Registrar'],
            [40, 'Name changed after marriage'],
        ];
        foreach ($approvals as [$ago, $reason]) {
            $p = $pick();
            $plans[] = [$p, 'full_name', $p['name'], $reason, 'approved', $ago, null];
        }
        $rejections = [
            [
                120, 'full_name', 'I want my nickname on my profile',
                'The document you uploaded does not show the new name. Upload the marriage certificate or your new ID card.',
            ],
            [70, 'national_id', 'Typing mistake in my ID number', 'The new identity number could not be confirmed from the document provided.'],
            [18, 'full_name', 'Please add my clan name', 'Only the name printed on your identity document can be recorded.'],
        ];
        foreach ($rejections as [$ago, $field, $reason, $note]) {
            $p = $pick();
            $value = $field === 'national_id' ? $this->nationalId() : $p['first'] . ' ' . $this->pick(['Shumba', 'Soko', 'Moyo']) . ' ' . $p['last'];
            $plans[] = [$p, $field, $value, $reason, 'rejected', $ago, $note];
        }

        $n = 0;
        foreach ($plans as [$p, $field, $value, $reason, $status, $ago, $note]) {
            $created = min($this->at($ago, 8, 21), $this->now - 2 * self::HOUR);
            $reviewed = $status === 'pending' ? null : min($this->business($created + $this->rnd(20, 90) * self::HOUR), $this->now - self::HOUR);
            $exists = $this->db->fetchValue(
                'SELECT 1 FROM identity_change_requests WHERE tenant_profile_id = ? AND field = ? AND reason = ?',
                [$p['profileId'], $field, $reason],
            );
            if ($exists !== null) {
                continue;
            }
            $this->db->insert('identity_change_requests', [
                'id' => Uuid::v4(), 'tenant_profile_id' => $p['profileId'], 'field' => $field,
                'new_value_encrypted' => $this->crypto->encrypt($value), 'reason' => $reason, 'status' => $status,
                'reviewed_by' => $reviewed === null ? null : $admin, 'reviewed_at' => $reviewed === null ? null : $this->fmt($reviewed),
                'review_note' => $note, 'created_at' => $this->fmt($created), 'updated_at' => $this->fmt($reviewed ?? $created),
            ]);
            $n++;
        }
        $this->added['identity change requests'] = $n;
    }

    // ================================================================== certificate requests and certificates

    private function certificates(): void
    {
        $windows = $this->certificateWindows();
        $planned = [];
        $open = [];

        // Open requests now: 4 requested and 1 under review (the admin queue), 2 waiting for the tenant.
        $openPlan = [
            ['requested', 1], ['requested', 2], ['requested', 4], ['requested', 6], ['under_review', 3],
            ['more_info_requested', 5], ['more_info_requested', 8],
        ];
        $currentWindows = array_filter($windows, static fn (array $w): bool => $w['role'] === 'cur' && $w['open']);
        $keys = array_keys($currentWindows);
        foreach ($openPlan as [$status, $ago]) {
            $i = $this->rnd(0, count($keys) - 1);
            $key = $keys[$i];
            array_splice($keys, $i, 1);
            $open[$key] = true;
            $created = min($this->at($ago, 7, 21), $this->now - 2 * self::HOUR);
            $decided = $status === 'more_info_requested'
                ? min($this->business($created + $this->rnd(3, 30) * self::HOUR), $this->now - self::HOUR)
                : null;
            $planned[] = ['tenancy' => $key, 'status' => $status, 'created' => $created, 'decided' => $decided];
        }

        // Decided requests over twelve months, busier recently.
        $buckets = [2, 2, 3, 3, 3, 3, 4, 4, 4, 5, 5, 4];
        $times = [];
        foreach ($buckets as $b => $count) {
            for ($i = 0; $i < $count; $i++) {
                $times[] = $this->now - (365 - 30 * $b) * self::DAY + $this->rnd(0, 29 * 24) * self::HOUR + $this->rnd(0, 59) * 60;
            }
        }
        sort($times);
        $rejected = [];
        while (count($rejected) < 5) {
            $rejected[$this->rnd(3, count($times) - 1)] = true;
        }
        $special = null;
        foreach ($windows as $key => $w) {
            if ($w['revokes']) {
                $special = $key;
            }
        }
        $byTenancy = [];
        foreach ($times as $i => $t) {
            $candidates = [];
            foreach ($windows as $key => $w) {
                if ((isset($open[$key]) && $t > $this->now - 30 * self::DAY) || $key === $special || $t < $w['from'] || $t > $w['to'] - self::DAY) {
                    continue;
                }
                foreach ($this->tenancies[$key]['disputes'] as [$from, $until]) {
                    if ($t >= $from - 2 * self::DAY && ($until === null || $t <= $until + self::DAY)) {
                        continue 2; // a disputed tenancy is not active: no certificate request
                    }
                }
                if ($w['role'] !== 'cur' && $t > $w['to'] - 93 * self::DAY) {
                    continue; // certificates on tenancies that later ended expired before the move-out
                }
                $recent = false;
                $valid = false;
                foreach ($byTenancy[$key] ?? [] as $earlier) {
                    $recent = $recent || abs($earlier - $t) < 12 * self::DAY;
                    $valid = $valid || ($t > $earlier && $t < $earlier + 88 * self::DAY);
                }
                if (!$recent) {
                    $candidates[$key] = $valid ? 0.12 : 1.0;
                }
            }
            if ($candidates === []) {
                continue;
            }
            $key = (string) $this->weighted($candidates);
            $byTenancy[$key][] = $t;
            $planned[] = ['tenancy' => $key, 'status' => isset($rejected[$i]) ? 'rejected' : 'approved', 'created' => $t, 'decided' => null];
        }
        if ($special !== null) {
            $t = (int) $windows[$special]['to'] - 35 * self::DAY + $this->rnd(9, 15) * self::HOUR;
            $planned[] = ['tenancy' => $special, 'status' => 'approved', 'created' => $t, 'decided' => null];
        }
        foreach ($planned as $i => $r) {
            if ($r['status'] === 'approved' || $r['status'] === 'rejected') {
                $planned[$i]['decided'] = $this->turnaround((int) $r['created'], (int) $windows[$r['tenancy']]['to']);
            }
        }
        $planned = array_values(array_filter($planned, static fn (array $r): bool => $r['decided'] !== false));
        usort($planned, static fn (array $a, array $b): int => $a['created'] <=> $b['created']);

        // Tendai's older certificates (2023 Highfield, 2024 and 2025 Belvedere Flat 1).
        $tendai = [
            ['HIGHFIELD#tendai', '2023-09-12 10:20:00', '2023-09-13 09:40:00', 'Needed for my SIM card registration.'],
            ['DEMO3', '2024-03-04 19:05:00', '2024-03-05 10:15:00', 'For my bank account (KYC).'],
            ['DEMO3', '2025-04-22 20:30:00', '2025-04-23 11:05:00', 'School enrolment for my younger brother.'],
        ];
        $this->insertRequests($planned, $tendai, $windows);
    }

    /**
     * When each tenancy could hold a certificate: active and started, property endorsed, tenant
     * identity checked; until it ended, was disputed, or now.
     *
     * @return array<string, array{from: int, to: int, role: string, open: bool, revokes: bool}>
     */
    private function certificateWindows(): array
    {
        $windows = [];
        foreach ($this->tenancies as $key => $t) {
            if (!in_array($t['role'], ['cur', 'prev'], true) || $t['tenant'] === null) {
                continue;
            }
            $property = $this->properties[$t['property']];
            $tenant = $this->tenants[$t['tenant']];
            if ($property['endorsement'] !== 'endorsed' || $property['endorsedAt'] === null || $tenant['checked'] === null) {
                continue;
            }
            $from = self::DAY + max(
                $this->dayTs((string) $t['start']) + 9 * self::HOUR,
                (int) $t['confirmed'],
                (int) $property['endorsedAt'],
                (int) $tenant['checked'],
            );
            $to = $t['role'] === 'prev' ? (int) $t['endedAt'] : $this->now - 2 * self::HOUR;
            foreach ($t['disputes'] as [$start, $end]) {
                if ($end === null) {
                    $to = min($to, $start);
                }
            }
            if ($to - $from < 3 * self::DAY) {
                continue;
            }
            $windows[$key] = [
                'from' => $from, 'to' => $to, 'role' => $t['role'],
                'open' => $t['status'] === 'active' && $to > $this->now - self::DAY && $from < $this->now - 10 * self::DAY,
                'revokes' => (bool) $t['revokes'],
            ];
        }

        return $windows;
    }

    /**
     * When the administrator decided: mostly within a working day, sometimes a few days.
     *
     * @return int|false false when the tenancy stopped being eligible first
     */
    private function turnaround(int $created, int $until): int|false
    {
        $roll = $this->rnd(1, 100);
        $hours = $roll <= 65 ? $this->rnd(2, 20) : ($roll <= 92 ? $this->rnd(20, 60) : $this->rnd(60, 120));
        $decided = $this->business($created + $hours * self::HOUR + $this->rnd(0, 59) * 60);
        if ($decided >= $until || $decided > $this->now - self::HOUR) {
            $decided = $created + $this->rnd(1, 3) * self::HOUR;
        }

        return $decided >= $until || $decided > $this->now - 600 ? false : $decided;
    }

    /**
     * @param list<array<string, mixed>> $planned
     * @param list<array{0: string, 1: string, 2: string, 3: string}> $tendai
     * @param array<string, array<string, mixed>> $windows
     */
    private function insertRequests(array $planned, array $tendai, array $windows): void
    {
        $admin = $this->admin();
        $notes = [
            'Needed for my bank account (KYC).', 'For my ZIMRA taxpayer registration.', 'School enrolment for my son.',
            'SIM card registration.', 'Housing allowance claim at work.', 'Opening a mobile money account.',
        ];
        $rejections = [
            'The lease agreement you uploaded is not signed by the landlord. Upload the signed copy and request again.',
            'The name on the uploaded ID copy does not match your profile. Request an identity change first.',
            'The uploaded ID copy was unreadable. Please upload a clearer scan and request again.',
            'The tenancy start date on your lease does not match the POTVMS record. Ask your landlord to correct it first.',
        ];
        $moreInfo = [
            'Please upload a recent utility bill or the signed lease for this unit.',
            'Please upload the first page of your lease showing the unit and the start date.',
        ];
        $adminRevocations = [
            'Revoked at the holder\'s request: the certificate was on a phone that was stolen.',
            'Issued with the wrong unit on the lease; a corrected certificate was requested.',
        ];
        $rows = [];
        foreach ($planned as $i => $r) {
            $t = $this->tenancies[$r['tenancy']];
            $status = (string) $r['status'];
            $note = $this->chance(0.6) ? $this->pick($notes) : null;
            if ($status === 'approved' && $this->chance(0.08)) {
                $note = trim(($note ?? '') . "\n\nResponse: I have uploaded the signed lease.");
            }
            $rows[] = [
                'key' => 'history|' . $i . '|' . $r['tenancy'], 'tenancy' => $t, 'status' => $status, 'created' => (int) $r['created'],
                'decided' => $r['decided'], 'note' => $note, 'disclose' => $this->chance(0.85),
                'reason' => match ($status) {
                    'rejected' => $this->pick($rejections),
                    'more_info_requested' => $this->pick($moreInfo),
                    default => null,
                },
            ];
        }
        foreach ($tendai as $j => [$tenancyKey, $created, $decided, $note]) {
            $tenancy = $tenancyKey === 'DEMO3' ? $this->demo3() : $this->tenancies[$tenancyKey];
            $rows[] = [
                'key' => 'tendai|' . $j, 'tenancy' => $tenancy, 'status' => 'approved', 'created' => (int) strtotime($created),
                'decided' => (int) strtotime($decided), 'note' => $note, 'disclose' => true, 'reason' => null,
            ];
        }

        // Two administrator revocations among recent certificates.
        $revocable = [];
        foreach ($rows as $i => $r) {
            if (
                $r['status'] === 'approved' && str_starts_with($r['key'], 'history|') && $r['decided'] > $this->now - 160 * self::DAY
                && $r['decided'] < $this->now - 30 * self::DAY && $r['tenancy']['role'] === 'cur'
            ) {
                $revocable[] = $i;
            }
        }
        $adminRevoked = [];
        foreach ($adminRevocations as $reason) {
            if ($revocable === []) {
                break;
            }
            $pos = $this->rnd(0, count($revocable) - 1);
            $adminRevoked[$revocable[$pos]] = $reason;
            array_splice($revocable, $pos, 1);
        }

        $refs = array_map(static fn (array $r): string => DemoSeed::stableReference('VR', (string) $r['key']), $rows);
        $existing = DemoSeed::existing($this->db, 'verification_requests', 'reference', $refs);
        $requestRows = [];
        $certificateRows = [];
        $pdfs = [];
        foreach ($rows as $i => $r) {
            $t = $r['tenancy'];
            $tenant = $this->tenants[$t['tenant']];
            $revokeAt = isset($adminRevoked[$i]) ? $this->business((int) $r['decided'] + $this->rnd(6, 20) * self::DAY) : null;
            if (isset($existing[$refs[$i]])) {
                continue;
            }
            $id = Uuid::v4();
            $decided = $r['decided'] === null ? null : (int) $r['decided'];
            $requestRows[] = [
                'id' => $id, 'reference' => $refs[$i], 'tenancy_id' => $t['id'], 'tenant_profile_id' => $tenant['profileId'],
                'requested_by' => $tenant['userId'], 'disclose_address' => $r['disclose'] ? 1 : 0, 'tenant_note' => $r['note'],
                'status' => $r['status'], 'decided_by' => $decided === null ? null : $admin,
                'decided_at' => $decided === null ? null : $this->fmt($decided), 'decision_reason' => $r['reason'],
                'created_at' => $this->fmt($r['created']), 'updated_at' => $this->fmt($decided ?? $r['created']),
            ];
            $this->requests[] = ['id' => $id, 'status' => $r['status'], 'tenancy' => $t['key'], 'created' => $r['created']];
            if ($r['status'] !== 'approved') {
                continue;
            }
            $certificate = $this->certificateRow($id, $t, $tenant, (int) $decided, (bool) $r['disclose'], $revokeAt, $adminRevoked[$i] ?? null);
            $certificateRows[] = $certificate['row'];
            if ($certificate['row']['status'] === 'valid') {
                $pdfs[] = $certificate;
            }
        }
        $this->added['certificate requests'] = DemoSeed::insertMany($this->db, 'verification_requests', $requestRows);
        $this->added['certificates'] = DemoSeed::insertMany($this->db, 'certificates', $certificateRows);
        foreach ($pdfs as $certificate) {
            $this->writePdf($certificate);
        }
    }

    /**
     * @param array<string, mixed> $t
     * @param array<string, mixed> $tenant
     * @return array{row: array<string, mixed>, token: string, address: string, name: string}
     */
    private function certificateRow(
        string $requestId,
        array $t,
        array $tenant,
        int $issued,
        bool $disclose,
        ?int $adminRevokeAt,
        ?string $adminReason,
    ): array {
        $property = $this->properties[$t['property']];
        $cap = $issued + 90 * self::DAY;
        $endDate = $this->endDateAt($t, $issued);
        $expires = $endDate !== null ? min($cap, (int) strtotime($endDate . ' 23:59:59')) : $cap;
        $status = $expires <= $this->now ? 'expired' : 'valid';
        $revokedAt = null;
        $revokedBy = null;
        $reason = null;
        if (in_array($t['status'], ['ended', 'terminated'], true) && $t['endedAt'] !== null && (int) $t['endedAt'] < $expires) {
            $status = 'revoked';
            $revokedAt = (int) $t['endedAt'];
            $revokedBy = match ($t['endedBy']) {
                'landlord' => $this->landlords[$t['inst']] ?? null,
                'tenant' => $tenant['userId'],
                default => null,
            };
            $reason = $t['status'] === 'terminated' ? 'Tenancy terminated' : 'Tenancy ended';
        } elseif ($adminRevokeAt !== null && $adminRevokeAt < $expires && $adminRevokeAt < $this->now) {
            $status = 'revoked';
            $revokedAt = $adminRevokeAt;
            $revokedBy = $this->admin();
            $reason = $adminReason;
        }
        $token = Hasher::randomToken(32);
        $reference = DemoSeed::stableYearlyReference('POR', date('Y', $issued), 'history|' . $t['key'] . '|' . $issued);
        $updated = match ($status) {
            'revoked' => $revokedAt,
            'expired' => $expires + $this->rnd(1, 15) * 60,
            default => $issued,
        };

        return [
            'row' => [
                'id' => Uuid::v4(), 'reference' => $reference, 'verification_request_id' => $requestId, 'tenancy_id' => $t['id'],
                'tenant_profile_id' => $tenant['profileId'], 'token_encrypted' => $this->crypto->encrypt($token),
                'token_hash' => $this->hasher->lookup($token, Hasher::KIND_TOKEN), 'disclose_address' => $disclose ? 1 : 0,
                'certified_address_encrypted' => $property['addressEnc'], 'certified_city' => $property['city'],
                'certified_unit_label' => $t['label'], 'holder_name_encrypted' => $tenant['nameEnc'], 'issued_by' => $this->admin(),
                'issued_at' => $this->fmt($issued), 'expires_at' => $this->fmt($expires), 'status' => $status,
                'revoked_at' => $revokedAt === null ? null : $this->fmt($revokedAt), 'revoked_by' => $revokedBy,
                'revoked_reason' => $reason, 'created_at' => $this->fmt($issued), 'updated_at' => $this->fmt($updated),
            ],
            'token' => $token,
            'address' => ($t['label'] !== null ? $t['label'] . ', ' : '') . $this->crypto->decrypt((string) $property['addressEnc']),
            'name' => $this->crypto->decrypt((string) $tenant['nameEnc']),
        ];
    }

    /**
     * The PDF of a certificate that can still be downloaded, exactly as CertificateService writes it.
     * Expired and revoked certificates can never be downloaded, so they get no file.
     *
     * @param array{row: array<string, mixed>, token: string, address: string, name: string} $certificate
     */
    private function writePdf(array $certificate): void
    {
        $row = $certificate['row'];
        $bytes = $this->c->get(CertificatePdfBuilder::class)->render([
            'reference' => $row['reference'], 'holder_name' => $certificate['name'], 'disclose_address' => (bool) $row['disclose_address'],
            'address' => $certificate['address'], 'city' => $row['certified_city'], 'issued_at' => $row['issued_at'],
            'expires_at' => $row['expires_at'], 'verify_url' => url('/verify/' . $certificate['token']),
        ]);
        $relative = sprintf('certificates/%s/%s.pdf', substr((string) $row['issued_at'], 0, 4), $row['reference']);
        $this->c->get(Storage::class)->put($relative, $bytes);
        $this->db->run(
            'UPDATE certificates SET pdf_path = ?, pdf_sha256 = ?, updated_at = updated_at WHERE id = ?',
            [$relative, hash('sha256', $bytes), $row['id']],
        );
    }

    /**
     * The lease end date in force at a moment (renewals change it).
     *
     * @param array<string, mixed> $t
     */
    private function endDateAt(array $t, int $at): ?string
    {
        $end = $t['initialEnd'];
        foreach ($t['renewals'] as [$when, , $new]) {
            if ($when <= $at) {
                $end = $new;
            }
        }

        return $end;
    }

    /**
     * TN-DEMO-0003 (Tendai, Belvedere Flat 1, ended 31 May 2025 by the landlord) in plan form.
     *
     * @return array<string, mixed>
     */
    private function demo3(): array
    {
        $row = (array) $this->db->fetchOne('SELECT id, start_date, end_date, status, ended_at FROM tenancies WHERE reference = ?', ['TN-DEMO-0003']);

        return [
            'key' => 'DEMO3', 'id' => (string) $row['id'], 'property' => 'BELVEDERE', 'label' => 'Flat 1', 'inst' => 'KOPJE',
            'tenant' => 'TENDAI', 'role' => 'prev', 'status' => (string) $row['status'], 'initialEnd' => $row['end_date'], 'renewals' => [],
            'endedAt' => $row['ended_at'] === null ? null : $this->time((string) $row['ended_at']), 'endedBy' => 'landlord',
        ];
    }

    // ================================================================== institutional verifications

    private function verificationRecords(): void
    {
        if (DemoSeed::existing($this->db, 'verification_records', 'reference', [DemoSeed::stableReference('VF', 'history|1')]) !== []) {
            $this->added['verification records'] = 0;

            return;
        }
        $certs = $this->certificateFacts();
        $institutions = [
            'CBZ' => ['share' => 0.28, 'from' => 999, 'level2' => true, 'consent' => 0.10, 'qr' => 0.45, 'kind' => 'bank'],
            'ZIMRA' => ['share' => 0.22, 'from' => 999, 'level2' => true, 'consent' => 0.06, 'qr' => 0.30, 'kind' => 'tax'],
            'PRINCE-EDWARD' => ['share' => 0.20, 'from' => 999, 'level2' => false, 'consent' => 0.0, 'qr' => 0.60, 'kind' => 'school'],
            'ZCB' => ['share' => 0.17, 'from' => 238, 'level2' => true, 'consent' => 0.12, 'qr' => 0.50, 'kind' => 'bank'],
            'MOSI' => ['share' => 0.13, 'from' => 148, 'level2' => true, 'consent' => 0.14, 'qr' => 0.62, 'kind' => 'mno'],
        ];
        $weekday = [1 => 1.08, 2 => 1.0, 3 => 1.0, 4 => 0.98, 5 => 0.94, 6 => 0.40, 7 => 0.30];
        $todayShare = max(0.0, min(1.0, (($this->now - $this->today) / self::HOUR - 8.0) / 9.0));

        $weights = [];
        $total = 0.0;
        for ($d = self::RECORD_DAYS; $d >= 0; $d--) {
            $day = $this->today - $d * self::DAY;
            $trend = 1 + 0.03 * (self::RECORD_DAYS - $d) / self::RECORD_DAYS;
            foreach ($institutions as $code => $inst) {
                $active = $d >= $inst['from'] ? 0.0 : min(1.0, ($inst['from'] - $d) / 30);
                $w = $trend * $weekday[(int) date('N', $day)] * $inst['share'] * $active * $this->spike($inst['kind'], $day);
                if ($d === 0) {
                    $w *= $todayShare;
                }
                $weights[$d][$code] = $w;
                $total += $w;
            }
        }
        $scale = self::RECORD_TARGET / $total;

        $records = [];
        for ($d = self::RECORD_DAYS; $d >= 0; $d--) {
            $day = $this->today - $d * self::DAY;
            $weekend = (int) date('N', $day) >= 6;
            foreach ($institutions as $code => $inst) {
                $expected = $weights[$d][$code] * $scale * (0.85 + 0.3 * $this->unit());
                $count = (int) floor($expected) + ($this->unit() < $expected - floor($expected) ? 1 : 0);
                for ($i = 0; $i < $count; $i++) {
                    $at = $day + $this->checkSecond($weekend);
                    if ($at > $this->now - 120) {
                        continue;
                    }
                    $records[] = $this->record($code, $inst, $at, $certs);
                }
            }
        }
        foreach ($this->historicalChecks($certs) as $record) {
            $records[] = $record;
        }
        usort($records, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        $recordRows = [];
        $consentRows = [];
        foreach ($records as $i => $r) {
            $consentHash = null;
            if ($r['consent'] !== null) {
                $consentHash = $this->hasher->lookup(Hasher::randomCode(8), Hasher::KIND_TOKEN);
                $consentRows[] = [
                    'id' => Uuid::v4(), 'tenant_profile_id' => $r['cert']['profile'], 'certificate_id' => $r['cert']['id'],
                    'token_hash' => $consentHash, 'institution_id' => $r['consent']['bound'] ? $this->inst[$r['inst']] : null,
                    'expires_at' => $this->fmt($r['consent']['created'] + 72 * self::HOUR), 'max_uses' => 1, 'used_count' => 1,
                    'revoked_at' => null, 'created_at' => $this->fmt($r['consent']['created']),
                ];
            }
            $recordRows[] = [
                'id' => Uuid::v4(), 'reference' => DemoSeed::stableReference('VF', 'history|' . ($i + 1)),
                'certificate_id' => $r['cert']['id'] ?? null, 'tenant_profile_id' => $r['cert']['profile'] ?? null,
                'requester_user_id' => $this->verifiers[$r['inst']], 'institution_id' => $this->inst[$r['inst']],
                'purpose_code' => $r['purpose'], 'purpose_text' => $r['purposeText'], 'lookup_type' => $r['lookup'],
                'query_digest' => $this->digest($r, $consentHash), 'outcome' => $r['outcome'], 'created_at' => $this->fmt($r['at']),
            ];
        }
        DemoSeed::insertMany($this->db, 'consent_tokens', $consentRows);
        $this->added['verification records'] = DemoSeed::insertMany($this->db, 'verification_records', $recordRows, 250);
        $this->added['consent codes (used)'] = count($consentRows);

        // Verifiers who made checks have signed in: record the last sign-in where none is known.
        $last = [];
        foreach ($records as $r) {
            $last[$r['inst']] = max($last[$r['inst']] ?? 0, $r['at']);
        }
        foreach ($last as $code => $at) {
            $login = $this->fmt($at - $this->rnd(5, 90) * 60);
            $this->db->run(
                'UPDATE users SET last_login_at = ?, updated_at = updated_at WHERE id = ? AND last_login_at IS NULL AND created_at <= ?',
                [$login, $this->verifiers[$code], $login],
            );
        }
    }

    /**
     * Day-level demand spikes: month-end for banks, tax payment dates for ZIMRA, term starts for schools.
     */
    private function spike(string $kind, int $day): float
    {
        $month = (int) date('n', $day);
        $dom = (int) date('j', $day);
        switch ($kind) {
            case 'bank':
                return $dom >= 25 ? 1.45 : ($dom <= 2 ? 1.2 : 1.0);
            case 'tax':
                foreach ([3 => 25, 6 => 25, 9 => 25, 12 => 20] as $m => $qpd) {
                    if ($month === $m && $dom <= $qpd && $dom >= $qpd - 6) {
                        return 1.8;
                    }
                }

                return $month === 4 && $dom >= 20 ? 1.4 : 1.0;
            case 'school':
                // Holidays: early April to mid May, early August to early September, December to mid January.
                $mmdd = (int) date('md', $day);
                $holiday = ($mmdd >= 403 && $mmdd <= 511) || ($mmdd >= 808 && $mmdd <= 907) || $mmdd >= 1205 || $mmdd <= 112;
                $rush = ($mmdd >= 501 && $mmdd <= 511) || ($mmdd >= 828 && $mmdd <= 907) || ($mmdd >= 103 && $mmdd <= 112);
                $firstWeek = ($mmdd >= 512 && $mmdd <= 519) || ($mmdd >= 908 && $mmdd <= 915) || ($mmdd >= 113 && $mmdd <= 120);

                return $rush ? 2.2 : ($firstWeek ? 1.4 : ($holiday ? 0.6 : 0.95));
            default:
                return 1.0;
        }
    }

    /**
     * Seconds after midnight of one check: office hours on weekdays, mornings at weekends.
     */
    private function checkSecond(bool $weekend): int
    {
        $hours = $weekend
            ? [8 => 0.5, 9 => 1.2, 10 => 1.2, 11 => 1.0, 12 => 0.6]
            : [8 => 0.8, 9 => 1.2, 10 => 1.4, 11 => 1.3, 12 => 0.9, 13 => 0.8, 14 => 1.2, 15 => 1.2, 16 => 0.9, 17 => 0.3];
        $hour = (int) $this->weighted($hours);

        return $hour * self::HOUR + $this->rnd(0, 59) * 60 + $this->rnd(0, 59);
    }

    /**
     * One check: lookup type, purpose and an outcome that matches the certificate's real status
     * at that moment.
     *
     * @param array<string, mixed> $inst
     * @param list<array<string, mixed>> $certs
     * @return array<string, mixed>
     */
    private function record(string $code, array $inst, int $at, array $certs): array
    {
        $roll = $this->unit();
        $lookup = $inst['level2'] && $roll < $inst['consent'] ? 'consent'
            : ($this->unit() < $inst['qr'] ? 'qr_token' : 'certificate_reference');
        [$purpose, $text] = $this->purpose($code);
        $record = [
            'inst' => $code, 'at' => $at, 'lookup' => $lookup, 'purpose' => $purpose, 'purposeText' => $text, 'cert' => null, 'consent' => null,
        ];
        $r = $this->unit();
        if ($lookup === 'consent') {
            if ($r < 0.02) {
                return $record + ['outcome' => 'no_match'];
            }
            $pool = array_filter($certs, fn (array $c): bool => $this->validAt($c, $at) && $c['nid'] !== null && $this->activeAt($c, $at));
            if ($pool === []) {
                return $record + ['outcome' => 'no_match'];
            }
            $cert = $this->recent($pool, $at, 'issued', 45, 0.5);
            if ($r < 0.09) {
                return ['cert' => $cert] + $record + ['outcome' => 'not_verified'];
            }
            $created = max($at - $this->rnd(10, 36 * 60) * 60, $cert['issued'] + 3600);

            $consent = ['created' => $created, 'bound' => $this->chance(0.6)];

            return ['cert' => $cert, 'consent' => $consent] + $record + ['outcome' => 'verified_current'];
        }
        if ($r < 0.042) {
            return $record + ['outcome' => 'no_match'];
        }
        if ($r < 0.10) {
            // Someone presents a certificate that ran out recently (not one from years ago).
            $pool = array_filter($certs, static fn (array $c): bool => $c['expires'] <= $at && $c['expires'] > $at - 150 * self::DAY
                && ($c['revoked'] === null || $c['revoked'] >= $c['expires']));
            if ($pool !== []) {
                return ['cert' => $this->recent($pool, $at, 'expires', 25, 0.02)] + $record + ['outcome' => 'certificate_expired'];
            }
        } elseif ($r < 0.118) {
            $pool = array_filter($certs, static fn (array $c): bool => $c['revoked'] !== null && $c['revoked'] <= $at
                && $c['revoked'] > $at - 120 * self::DAY && $c['revoked'] < $c['expires']);
            if ($pool !== []) {
                return ['cert' => $this->recent($pool, $at, 'revoked', 30, 0.05)] + $record + ['outcome' => 'certificate_revoked'];
            }
        }
        $pool = array_filter($certs, fn (array $c): bool => $this->validAt($c, $at));
        if ($pool === []) {
            return $record + ['outcome' => 'no_match'];
        }

        return ['cert' => $this->recent($pool, $at, 'issued', 45, 0.5)] + $record + ['outcome' => 'verified_current'];
    }

    /**
     * Level 2 checks made just after a tenant moved out, with a consent code issued the day before:
     * the residence is confirmed as historical (the certificate itself was revoked by the move-out).
     *
     * @param list<array<string, mixed>> $certs
     * @return list<array<string, mixed>>
     */
    private function historicalChecks(array $certs): array
    {
        $records = [];
        foreach ($certs as $c) {
            if (
                $c['revoked'] === null || $c['ended'] === null || abs($c['revoked'] - $c['ended']) > 5 || $c['nid'] === null
                || $c['revoked'] < $this->now - 175 * self::DAY || $c['revoked'] > $this->now - 3 * self::DAY
            ) {
                continue;
            }
            $created = max($c['revoked'] - $this->rnd(10, 30) * self::HOUR, $c['issued'] + self::HOUR);
            $at = $c['revoked'] + $this->rnd(3, 40) * self::HOUR;
            $records[] = [
                'inst' => 'ZCB', 'at' => $at, 'lookup' => 'consent', 'purpose' => 'kyc', 'purposeText' => null, 'cert' => $c,
                'consent' => ['created' => $created, 'bound' => true], 'outcome' => 'verified_historical',
            ];
        }

        return $records;
    }

    /**
     * @return array{0: string, 1: string|null} [purpose code, purpose text for "other"]
     */
    private function purpose(string $code): array
    {
        $other = [
            'CBZ' => ['Mortgage application: proof of address', 'Account address update'],
            'ZCB' => ['Home loan application', 'Account address update'],
            'ZIMRA' => ['Taxpayer registration: physical address', 'Customs clearing agent licence application'],
            'PRINCE-EDWARD' => ['Boarding hostel allocation', 'School bus route allocation'],
        ];
        $main = ['CBZ' => 'kyc', 'ZCB' => 'kyc', 'ZIMRA' => 'tax_compliance', 'PRINCE-EDWARD' => 'school_enrolment', 'MOSI' => 'sim_registration'];
        $roll = $this->unit();
        if ($code === 'MOSI') {
            return [$roll < 0.93 ? 'sim_registration' : 'kyc', null];
        }
        $otherShare = ['CBZ' => 0.08, 'ZCB' => 0.05, 'ZIMRA' => 0.10, 'PRINCE-EDWARD' => 0.05][$code];

        return $roll < $otherShare ? ['other', $this->pick($other[$code])] : [$main[$code], null];
    }

    /**
     * @param array<string, mixed> $c
     */
    private function validAt(array $c, int $at): bool
    {
        return $c['issued'] + 600 <= $at && $at < $c['expires'] && ($c['revoked'] === null || $at < $c['revoked']);
    }

    /**
     * The tenancy is current and not disputed at that moment (a Level 2 confirmation would say so).
     *
     * @param array<string, mixed> $c
     */
    private function activeAt(array $c, int $at): bool
    {
        if ($c['ended'] !== null && $at >= $c['ended']) {
            return false;
        }
        foreach ($c['disputes'] as [$from, $until]) {
            if ($at >= $from && ($until === null || $at < $until)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Pick a certificate, favouring ones whose event (issue, expiry, revocation) was recent:
     * people present a certificate soon after they asked for it.
     *
     * @param array<int, array<string, mixed>> $pool
     * @return array<string, mixed>
     */
    private function recent(array $pool, int $at, string $field, int $days, float $floor): array
    {
        $weights = [];
        foreach ($pool as $i => $c) {
            $weights[$i] = exp(-max(0, $at - (int) $c[$field]) / ($days * self::DAY)) + $floor;
        }

        return $pool[(int) $this->weighted($weights)];
    }

    /**
     * Keyed digest of what was searched, built like InstitutionVerificationService does.
     *
     * @param array<string, mixed> $r
     */
    private function digest(array $r, ?string $consentHash): string
    {
        $cert = $r['cert'];
        if ($cert === null) {
            $value = $r['lookup'] === 'qr_token'
                ? $this->hasher->lookup(DemoSeed::stableCode('nomatch-token|' . $r['at'], 43), Hasher::KIND_TOKEN)
                : 'POR-' . date('Y', (int) $r['at']) . '-' . DemoSeed::stableCode('nomatch|' . $r['at'], 6);
        } else {
            $value = $r['lookup'] === 'qr_token' ? $cert['tokenHash'] : $cert['reference'];
        }
        $query = ['lookup' => $r['lookup'] === 'consent' ? 'certificate_reference' : $r['lookup'], 'value' => $value];
        if ($r['lookup'] === 'consent') {
            $query['national_id_hash'] = $r['outcome'] === 'not_verified' || $cert === null
                ? $this->hasher->lookup(DemoSeed::stableCode('other-id|' . $r['at'], 11), Hasher::KIND_NATIONAL_ID)
                : $cert['nid'];
            $query['consent_hash'] = $consentHash ?? $this->hasher->lookup(DemoSeed::stableCode('code|' . $r['at'], 8), Hasher::KIND_TOKEN);
        }

        return $this->hasher->digest($query);
    }

    /**
     * Every certificate in the database (except the scripted demo one) with the facts a check depends on.
     *
     * @return list<array<string, mixed>>
     */
    private function certificateFacts(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT c.id, c.reference, c.token_hash, c.tenant_profile_id, c.tenancy_id, c.issued_at, c.expires_at, c.revoked_at,
                    t.ended_at, tp.national_id_hash
               FROM certificates c
               JOIN tenancies t ON t.id = c.tenancy_id
               JOIN tenant_profiles tp ON tp.id = c.tenant_profile_id
              WHERE c.reference NOT LIKE ?',
            ['%-DEMO%'], // the scripted demo certificate keeps only its scripted checks (70_reports.php)
        );
        $disputes = [];
        foreach ($this->db->fetchAll('SELECT tenancy_id, from_status, to_status, created_at FROM tenancy_status_history ORDER BY created_at') as $h) {
            $tenancy = (string) $h['tenancy_id'];
            if ($h['to_status'] === 'disputed') {
                $disputes[$tenancy][] = [$this->time((string) $h['created_at']), null];
            } elseif ($h['from_status'] === 'disputed' && isset($disputes[$tenancy])) {
                $last = count($disputes[$tenancy]) - 1;
                $disputes[$tenancy][$last][1] = $this->time((string) $h['created_at']);
            }
        }

        return array_map(fn (array $r): array => [
            'id' => (string) $r['id'], 'reference' => (string) $r['reference'], 'tokenHash' => (string) $r['token_hash'],
            'profile' => (string) $r['tenant_profile_id'], 'issued' => $this->time((string) $r['issued_at']),
            'expires' => $this->time((string) $r['expires_at']),
            'revoked' => $r['revoked_at'] === null ? null : $this->time((string) $r['revoked_at']),
            'ended' => $r['ended_at'] === null ? null : $this->time((string) $r['ended_at']),
            'nid' => $r['national_id_hash'] === null ? null : (string) $r['national_id_hash'],
            'disputes' => $disputes[(string) $r['tenancy_id']] ?? [],
        ], $rows);
    }

    // ================================================================== ZRP investigative access

    private function zrp(): void
    {
        $officer = $this->base['officer@zrp.test'];
        $officer2 = $this->base['officer2@zrp.test'];
        $supervisor = $this->base['supervisor@zrp.test'];
        $pool = array_values(array_filter($this->tenants, static fn (array $p): bool => $p['kind'] === 'current' && $p['idType'] === 'national_id'));
        $take = function (int $before) use (&$pool): array {
            foreach ($pool as $i => $p) {
                if ($p['registered'] < $before - self::DAY && $this->chance(0.5)) {
                    array_splice($pool, $i, 1);

                    return $p;
                }
            }
            foreach ($pool as $i => $p) {
                if ($p['registered'] < $before - self::DAY) {
                    array_splice($pool, $i, 1);

                    return $p;
                }
            }
            throw new LogicException('80_history: no tenant for a ZRP subject');
        };

        // [key, officer, created (days ago), status, requested scope, approved scope, requested days, granted days,
        //  closed (days ago) | revoked (days ago), subjects, lawful purpose, authorisation basis, decision reason]
        $specs = [
            ['P1', $officer2, 1, 'pending', 'current_residence,tenancy_history', null, 14, null, null, ['tenant:Suspect', 'id:Associate'],
                'Locate a suspect in a housebreaking at a Hatfield residence reported this week, to execute a warrant of arrest.',
                'Criminal Procedure and Evidence Act [Chapter 9:07], s.50; warrant of arrest W-2026-311', null],
            ['P2', $officer, 2, 'pending', 'identity_summary', null, 10, null, null, ['passport:Complainant (foreign national)'],
                'Confirm the identity of a complainant in a fraud case who gave a passport number and no fixed address.',
                'Police Act [Chapter 11:10], s.13; docket opened at ZRP Harare Central', null],
            ['A1', $officer, 9, 'approved', 'identity_summary,current_residence', 'identity_summary,current_residence', 14, 14, null,
                ['tenant:Suspect', 'tenant:Witness'],
                'Trace two people linked to a stolen vehicle recovered in Mbare so that statements can be recorded.',
                'Criminal Procedure and Evidence Act [Chapter 9:07], s.50', 'Approved as requested.'],
            ['A2', $officer2, 27, 'approved', 'current_residence', 'current_residence', 30, 29, null, ['tenant:Witness'],
                'Locate a key witness to an assault at Warren Park shopping centre who has moved since the incident.',
                'Police Act [Chapter 11:10], s.13; magistrate\'s directive MD-2026-044', null],
            ['A3', $officer, 4, 'approved', 'identity_summary,current_residence,tenancy_history', 'identity_summary,current_residence', 21, 14, null,
                ['tenant:Suspect'],
                'Locate a suspect in a mobile money fraud reported by a bank, to serve a warning and caution statement.',
                'Criminal Procedure and Evidence Act [Chapter 9:07], s.50; bank fraud report FR-2026-0917',
                'Approved without tenancy history: the current address is enough for this stage.'],
            ['C1', $officer2, 70, 'expired', 'current_residence', 'current_residence', 21, 21, 58, ['tenant:Witness'],
                'Serve a witness summons for a stock-theft trial at Harare Magistrates Court.',
                'Criminal Procedure and Evidence Act [Chapter 9:07], s.229 (witness summons)', null],
            ['C2', $officer, 25, 'approved', 'identity_summary,current_residence', 'current_residence', 30, 30, 12, ['tenant:Complainant'],
                'Return recovered property to a complainant in a theft case who has changed address.',
                'Police Act [Chapter 11:10], s.13', 'Approved with current residence only: identity is not in question.'],
            ['E1', $officer, 150, 'expired', 'current_residence,tenancy_history', 'current_residence,tenancy_history', 14, 14, null,
                ['tenant:Suspect'],
                'Locate a suspect in an armed robbery at a Borrowdale supermarket to execute a warrant of arrest.',
                'Criminal Procedure and Evidence Act [Chapter 9:07], s.50; warrant of arrest W-2026-102', null],
            ['E2', $officer2, 110, 'expired', 'current_residence', 'current_residence', 14, 14, null, ['id:Witness'],
                'Trace a witness to a road traffic accident on Julius Nyerere Way to record a statement.',
                'Police Act [Chapter 11:10], s.13', null],
            ['E3', $officer2, 60, 'expired', 'identity_summary,current_residence', 'identity_summary,current_residence', 20, 20, null,
                ['tenant:Suspect'],
                'Locate a suspect in a gold smuggling investigation who is believed to rent a flat in Bulawayo.',
                'Criminal Procedure and Evidence Act [Chapter 9:07], s.50; warrant of arrest W-2026-187', null],
            ['D1', $officer, 130, 'denied', 'identity_summary,current_residence,tenancy_history', null, 30, null, null,
                ['tenant:Person of interest', 'id:Associate'],
                'Background check on a person seen near the scene of a burglary in Greendale.',
                'Police Act [Chapter 11:10], s.13',
                'Denied: the purpose does not show why residence data is necessary; no docket links this person to the offence.'],
            ['D2', $officer2, 35, 'denied', 'tenancy_history', null, 30, null, null, ['id:Subject'],
                'Obtain the tenancy history of a person in a civil dispute between a landlord and a tenant.',
                'Police Act [Chapter 11:10], s.13',
                'Denied: a civil tenancy dispute is not a police investigation; refer the parties to the courts.'],
            ['R1', $officer, 45, 'revoked', 'current_residence', 'current_residence', 30, 30, 33, ['tenant:Suspect'],
                'Locate a suspect in a cattle rustling case in Marlborough to execute a warrant of arrest.',
                'Criminal Procedure and Evidence Act [Chapter 9:07], s.50; warrant of arrest W-2026-233', null],
        ];

        $subjects = $this->c->get(InvestigativeSubjectDataRepository::class);
        $n = 0;
        foreach ($specs as $spec) {
            [$key, $by, $ago, $status, $scope, $approved, $reqDays, $grantDays, $endAgo, $subjectSpecs, $purpose, $basis, $decision] = $spec;
            $created = min($this->at($ago, 7, 19), $this->now - 3 * self::HOUR);
            $decided = $status === 'pending' ? null : min($created + $this->rnd(2, 20) * self::HOUR, $this->now - 2 * self::HOUR);
            $expires = $decided === null || $grantDays === null ? null : $this->minute($decided + $grantDays * self::DAY);
            if ($key === 'A2') {
                $expires = $this->minute($this->now + 2 * self::DAY + 5 * self::HOUR);
            }
            if ($key === 'E1') {
                $expires = $this->minute((int) $decided + 30 * self::DAY); // 14 days, then extended by 16
            }
            $closed = in_array($key, ['C1', 'C2'], true) ? min($this->at((int) $endAgo, 9, 17), $this->now - self::HOUR) : null;
            $revoked = $key === 'R1' ? min($this->at((int) $endAgo, 9, 17), $this->now - self::HOUR) : null;
            $people = [];
            foreach ($subjectSpecs as $s) {
                [$type, $label] = explode(':', $s, 2);
                $people[] = match ($type) {
                    'tenant' => ['national_id', (string) $take($created)['idValue'], $label],
                    'passport' => ['passport', 'ZA' . $this->rnd(10000000, 99999999), $label],
                    default => ['national_id', $this->nationalId(), $label],
                };
            }
            $docket = 'CR ' . $this->rnd(101, 989) . '/' . date('m/Y', $created);
            $reference = DemoSeed::stableYearlyReference('IA', date('Y', $created), 'history|' . $key);
            if (DemoSeed::existing($this->db, 'investigative_access_requests', 'reference', [$reference]) !== []) {
                continue;
            }
            $id = Uuid::v4();
            $this->db->insert('investigative_access_requests', [
                'id' => $id, 'reference' => $reference, 'officer_user_id' => $by, 'institution_id' => $this->inst['ZRP-HRE'],
                'docket_reference_encrypted' => $this->crypto->encrypt($docket),
                'docket_reference_hash' => $this->hasher->lookup($docket, Hasher::KIND_DOCKET),
                'lawful_purpose_encrypted' => $this->crypto->encrypt($purpose),
                'authorisation_basis_encrypted' => $this->crypto->encrypt($basis),
                'requested_scope' => $scope, 'approved_scope' => $approved,
                'requested_expires_at' => $this->minute($created + $reqDays * self::DAY), 'expires_at' => $expires === null ? null : $expires,
                'status' => $status, 'decided_by' => $decided === null ? null : $supervisor,
                'decided_at' => $decided === null ? null : $this->fmt($decided),
                'decision_reason_encrypted' => $decision === null ? null : $this->crypto->encrypt($decision),
                'revoked_by' => $revoked === null ? null : $supervisor, 'revoked_at' => $revoked === null ? null : $this->fmt($revoked),
                'revoke_reason_encrypted' => $revoked === null ? null
                    : $this->crypto->encrypt('Suspect arrested and in custody; continued access is no longer necessary.'),
                'closed_at' => $closed === null ? null : $this->fmt($closed), 'created_at' => $this->fmt($created),
                'updated_at' => $this->fmt(max($created, $decided ?? 0, $closed ?? 0, $revoked ?? 0)),
            ]);
            $subjectIds = [];
            foreach ($people as [$type, $value, $label]) {
                $kind = $type === 'passport' ? Hasher::KIND_PASSPORT : Hasher::KIND_NATIONAL_ID;
                $hash = $this->hasher->lookup($value, $kind);
                $subjectId = Uuid::v4();
                $subjectStatus = match ($status) {
                    'pending' => 'pending',
                    'denied' => 'denied',
                    default => 'approved',
                };
                $this->db->insert('investigative_access_subjects', [
                    'id' => $subjectId, 'request_id' => $id,
                    'tenant_profile_id' => $type === 'passport'
                        ? $subjects->profileIdByPassportHash($hash)
                        : $subjects->profileIdByNationalIdHash($hash),
                    'subject_national_id_hash' => $type === 'passport' ? null : $hash,
                    'subject_passport_hash' => $type === 'passport' ? $hash : null,
                    'subject_identifier_encrypted' => $this->crypto->encrypt(Hasher::normalise($value, $kind)),
                    'subject_label_encrypted' => $this->crypto->encrypt($label), 'status' => $subjectStatus, 'added_by' => $by,
                    'decided_by' => $decided === null ? null : $supervisor, 'decided_at' => $decided === null ? null : $this->fmt($decided),
                    'created_at' => $this->fmt($created),
                ]);
                $subjectIds[] = ['id' => $subjectId, 'value' => $value, 'type' => $type];
            }
            $this->zrpCase($key, $id, $by, $supervisor, (int) $created, $decided, $closed, $revoked, $expires, $subjectIds);
            $n++;
        }
        $this->added['ZRP requests'] = $n;
    }

    /**
     * Case notes, an extension, flags, a later subject and the tenant notices of one request.
     *
     * @param list<array{id: string, value: string, type: string}> $subjects
     */
    private function zrpCase(
        string $key,
        string $requestId,
        string $officer,
        string $supervisor,
        int $created,
        ?int $decided,
        ?int $closed,
        ?int $revoked,
        ?string $expires,
        array $subjects,
    ): void {
        $notes = [
            'A1' => [
                'Visited the address; the suspect was not home. Neighbour confirms he still lives there.',
                'Witness statement recorded at the station.',
            ],
            'A2' => ['Witness works night shifts; appointment made for Saturday morning.'],
            'C1' => ['Summons served at the address on record.', 'Witness attended court; case closed.'],
            'C2' => ['Property returned to the complainant; case closed.'],
            'E1' => ['Address confirmed with the landlord; surveillance arranged.'],
            'R1' => ['Suspect traced to the address and arrested.'],
        ];
        foreach ($notes[$key] ?? [] as $i => $text) {
            $at = min((int) $decided + ($i + 1) * $this->rnd(20, 70) * self::HOUR, $closed ?? $revoked ?? $this->now - self::HOUR);
            $this->db->insert('investigative_case_notes', [
                'id' => Uuid::v4(), 'request_id' => $requestId, 'author_user_id' => $officer,
                'note_encrypted' => $this->crypto->encrypt($text), 'created_at' => $this->fmt($at),
            ]);
        }
        if ($key === 'A2') {
            $this->db->insert('investigative_extensions', [
                'id' => Uuid::v4(), 'request_id' => $requestId, 'requested_by' => $officer,
                'requested_expires_at' => $this->minute($this->now + 16 * self::DAY),
                'reason_encrypted' => $this->crypto->encrypt(
                    'The witness has moved to Bulawayo; two more weeks are needed to confirm the new address with ZRP Bulawayo Central.'
                ),
                'status' => 'pending', 'created_at' => $this->fmt($this->now - $this->rnd(5, 20) * self::HOUR),
            ]);
        }
        if ($key === 'E1') {
            $asked = (int) $decided + 11 * self::DAY;
            $this->db->insert('investigative_extensions', [
                'id' => Uuid::v4(), 'request_id' => $requestId, 'requested_by' => $officer,
                'requested_expires_at' => (string) $expires,
                'reason_encrypted' => $this->crypto->encrypt('The suspect has not returned to the address yet; surveillance continues.'),
                'status' => 'approved', 'decided_by' => $supervisor, 'decided_at' => $this->fmt($asked + 6 * self::HOUR),
                'decision_note_encrypted' => $this->crypto->encrypt('Extended once; no further extension without new information.'),
                'created_at' => $this->fmt($asked),
            ]);
        }
        if ($key === 'A1') {
            $this->db->insert('investigative_flags', [
                'id' => Uuid::v4(), 'request_id' => $requestId, 'raised_by' => $officer, 'flag_type' => 'urgent',
                'note_encrypted' => $this->crypto->encrypt('The suspect may leave for South Africa this week.'),
                'status' => 'open', 'created_at' => $this->fmt(min((int) $decided + 3 * self::DAY, $this->now - 3 * self::HOUR)),
            ]);
        }
        if ($key === 'E2') {
            $raised = (int) $decided + 2 * self::DAY;
            $this->db->insert('investigative_flags', [
                'id' => Uuid::v4(), 'request_id' => $requestId, 'raised_by' => $officer, 'flag_type' => 'data_quality',
                'note_encrypted' => $this->crypto->encrypt('No POTVMS record for this identity number; the witness may not be registered.'),
                'status' => 'resolved', 'resolved_by' => $supervisor, 'resolved_at' => $this->fmt($raised + 20 * self::HOUR),
                'created_at' => $this->fmt($raised),
            ]);
        }
        if ($key === 'A3') {
            $value = $this->nationalId();
            $hash = $this->hasher->lookup($value, Hasher::KIND_NATIONAL_ID);
            $this->db->insert('investigative_access_subjects', [
                'id' => Uuid::v4(), 'request_id' => $requestId, 'tenant_profile_id' => null, 'subject_national_id_hash' => $hash,
                'subject_passport_hash' => null,
                'subject_identifier_encrypted' => $this->crypto->encrypt(Hasher::normalise($value, Hasher::KIND_NATIONAL_ID)),
                'subject_label_encrypted' => $this->crypto->encrypt('Accomplice named in the bank\'s report'), 'status' => 'pending',
                'added_by' => $officer, 'created_at' => $this->fmt($this->now - $this->rnd(6, 26) * self::HOUR),
            ]);
        }

        // Tenant notices (§5.9): due zrp_tenant_notice_days (30) after access ended.
        $ended = match ($key) {
            'C1', 'C2' => $closed,
            'R1' => $revoked,
            'E1', 'E3' => $this->time((string) $expires),
            default => null,
        };
        if ($ended === null) {
            return;
        }
        foreach ($subjects as $subject) {
            $profile = $this->c->get(InvestigativeSubjectDataRepository::class)
                ->profileIdByNationalIdHash($this->hasher->lookup($subject['value'], Hasher::KIND_NATIONAL_ID));
            if ($profile === null || $subject['type'] !== 'national_id') {
                continue;
            }
            $due = $ended + 30 * self::DAY;
            $row = [
                'id' => Uuid::v4(), 'request_id' => $requestId, 'subject_id' => $subject['id'], 'tenant_profile_id' => $profile,
                'status' => 'scheduled', 'due_at' => $this->fmt($due), 'created_at' => $this->fmt($ended), 'updated_at' => $this->fmt($ended),
            ];
            if ($key === 'E3') {
                $deferredAt = $due - 3 * self::DAY;
                $row = [
                    'status' => 'deferred', 'deferred_until' => $this->fmt($this->now + 40 * self::DAY),
                    'deferral_reason_encrypted' => $this->crypto->encrypt(
                        'The suspect is still at large; telling the tenant now could alert the suspect before the arrest.'
                    ),
                    'deferred_by' => $supervisor, 'deferred_at' => $this->fmt($deferredAt), 'deferral_count' => 1,
                    'updated_at' => $this->fmt($deferredAt),
                ] + $row;
            } elseif ($due < $this->now) {
                $sent = $due + $this->rnd(5, 40) * 60;
                $row = [
                    'status' => 'sent', 'sent_at' => $this->fmt($sent), 'email_status' => 'suppressed',
                    'read_at' => $key === 'R1' ? null : $this->fmt(min($sent + $this->rnd(4, 70) * self::HOUR, $this->now - self::HOUR)),
                    'updated_at' => $this->fmt($sent),
                ] + $row;
            }
            $this->db->insert('investigative_access_notices', $row);
        }
    }

    // ================================================================== ratings

    private function ratings(): void
    {
        $admin = $this->admin();
        $good = [
            'Paid rent on time every month and kept the flat spotless.',
            'Left the room clean and returned the keys on the agreed date.',
            'Respectful neighbour; reported maintenance issues promptly.',
            'Reliable tenant; minor delays with rent during the holidays.',
        ];
        $poor = ['Rent was often late and we had to send several reminders.', 'Three months of rent arrears before the lease was terminated.'];
        $plans = [];
        foreach ($this->tenancies as $t) {
            if ($t['role'] === 'prev' && $t['tenant'] !== null && $this->chance(0.8)) {
                $plans[] = [$t, min((int) $t['endedAt'] + $this->rnd(1, 12) * self::DAY, $this->now - 2 * self::HOUR)];
            }
        }
        $long = array_filter($this->tenancies, fn (array $t): bool => $t['role'] === 'cur' && (int) $t['confirmed'] < $this->now - 200 * self::DAY);
        foreach (array_slice(array_values($long), 0, 3) as $t) {
            $plans[] = [$t, $this->business($this->now - $this->rnd(20, 120) * self::DAY)];
        }
        usort($plans, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
        $commented = [];
        foreach ($plans as $i => [$t, $at]) {
            if ($this->chance(0.65)) {
                $commented[] = $i;
            }
        }
        $pendingModeration = array_slice($commented, -2);
        $removed = $commented[intdiv(count($commented), 2)] ?? null;
        // Tenants disputed the low ratings after terminations: the latest dispute is still open.
        $lowRatings = array_keys(array_filter($plans, static fn (array $p): bool => $p[0]['status'] === 'terminated'));
        $openDispute = $lowRatings === [] ? null : max($lowRatings);

        $n = 0;
        foreach ($plans as $i => [$t, $at]) {
            $low = $t['status'] === 'terminated';
            $scores = $low
                ? [$this->pick([1, 2]), $this->pick([2, 3]), $this->pick([1, 2])]
                : [$this->pick([3, 4, 4, 5, 5]), $this->pick([3, 4, 5, 5]), $this->pick([4, 4, 5, 5])];
            $comment = null;
            $status = 'none';
            $moderatedAt = null;
            if (in_array($i, $commented, true)) {
                $comment = $low ? $this->pick($poor) : $this->pick($good);
                $status = in_array($i, $pendingModeration, true) ? 'pending' : 'approved';
                if ($i === $removed) {
                    $comment = 'This tenant cannot be trusted and should never be given a lease again.';
                    $status = 'removed';
                }
                if ($status !== 'pending') {
                    $moderatedAt = min($this->business($at + $this->rnd(4, 60) * self::HOUR), $this->now - self::HOUR);
                }
            }
            $reply = null;
            $dispute = 'none';
            $disputed = null;
            $resolved = null;
            if ($low) {
                $reply = 'The arrears were settled in full before I moved out; I have the receipts.';
                $disputed = min($at + $this->rnd(1, 5) * self::DAY, $this->now - self::HOUR);
                $dispute = $i === $openDispute ? 'disputed' : 'upheld';
                $resolved = $dispute === 'upheld' ? min($this->business($disputed + $this->rnd(2, 9) * self::DAY), $this->now - self::HOUR) : null;
            }
            $exists = $this->db->fetchValue(
                'SELECT 1 FROM ratings WHERE tenancy_id = ? AND landlord_institution_id = ?',
                [$t['id'], $this->inst[$t['inst']]],
            );
            if ($exists !== null) {
                continue;
            }
            $this->db->insert('ratings', [
                'id' => Uuid::v4(), 'tenancy_id' => $t['id'], 'landlord_institution_id' => $this->inst[$t['inst']],
                'tenant_profile_id' => $this->tenants[$t['tenant']]['profileId'], 'rated_by' => $this->landlords[$t['inst']],
                'rent_payment' => $scores[0], 'property_care' => $scores[1], 'lease_compliance' => $scores[2],
                'comment' => $comment, 'comment_status' => $status, 'moderated_by' => $moderatedAt === null ? null : $admin,
                'moderated_at' => $moderatedAt === null ? null : $this->fmt($moderatedAt),
                'tenant_reply' => $reply, 'tenant_replied_at' => $reply === null ? null : $this->fmt((int) $disputed - 600),
                'dispute_status' => $dispute,
                'dispute_reason' => $disputed === null ? null : 'The scores ignore that I paid all arrears before leaving.',
                'disputed_at' => $disputed === null ? null : $this->fmt($disputed),
                'dispute_resolved_by' => $resolved === null ? null : $admin,
                'dispute_resolved_at' => $resolved === null ? null : $this->fmt($resolved),
                'dispute_resolution_note' => $resolved === null ? null : 'The landlord\'s payment records support the scores; the rating stands.',
                'created_at' => $this->fmt($at), 'updated_at' => $this->fmt(max($at, $moderatedAt ?? 0, $disputed ?? 0, $resolved ?? 0)),
            ]);
            $n++;
        }
        $this->added['ratings'] = $n;
    }

    // ================================================================== documents

    private function documents(): void
    {
        $docs = [];
        foreach ($this->tenants as $p) {
            if ($p['key'] === 'TENDAI') {
                continue;
            }
            if ($p['kind'] === 'pending' || $this->chance(0.15)) {
                $type = $p['idType'] === 'passport' ? 'passport' : 'national_id';
                $docs[] = ['tenant_profile', $p['profileId'], $type, ($type === 'passport' ? 'Passport - ' : 'National ID - ') . $p['name'] . '.pdf',
                    $p['userId'], $p['registered'] + $this->rnd(5, 90) * 60,
                    'SAMPLE - ' . ($type === 'passport' ? 'Passport copy' : 'National ID copy'),
                    ['Demo data for the POTVMS prototype. Not a real identity document.', 'Holder: ' . $p['name'] . ' (' . $p['ref'] . ')']];
            }
        }
        foreach ($this->tenancies as $t) {
            if (in_array($t['role'], ['cur', 'prev', 'invite'], true) && $t['id'] !== null && $this->chance(0.14)) {
                $property = $this->properties[$t['property']];
                $docs[] = ['tenancy', $t['id'], 'lease_agreement', 'Lease agreement ' . $t['ref'] . '.pdf', $this->landlords[$t['inst']],
                    (int) $t['created'] + $this->rnd(5, 60) * 60, 'SAMPLE - Lease agreement ' . $t['ref'],
                    [
                        'Demo data for the POTVMS prototype. Not a real lease.',
                        'Property: ' . $property['stand'] . ($t['label'] !== null ? ', ' . $t['label'] : ''),
                        'Term: from ' . $t['start'] . ($t['end'] !== null ? ' to ' . $t['end'] : ', open-ended'),
                    ]];
            }
        }
        foreach (['MKOBA', 'MURAMBI'] as $key) {
            $property = $this->properties[$key];
            $docs[] = ['property', $property['id'], 'council_endorsement', 'Council letter ' . $property['stand'] . '.pdf',
                $this->landlords[$property['inst']],
                (int) $property['created'] + $this->rnd(10, 90) * 60, 'SAMPLE - Council stand confirmation',
                ['Demo data for the POTVMS prototype. Not a real council letter.', 'Stand: ' . $property['stand']]];
        }
        foreach ($this->requests as $r) {
            if (in_array($r['status'], ['requested', 'under_review'], true) && $this->chance(0.5)) {
                $t = $this->tenancies[$r['tenancy']];
                $docs[] = ['verification_request', $r['id'], 'utility_bill', 'Utility bill.pdf', $this->tenants[$t['tenant']]['userId'],
                    (int) $r['created'] + $this->rnd(1, 10) * 60, 'SAMPLE - Utility bill',
                    ['Demo data for the POTVMS prototype. Not a real bill.', 'Property: ' . $this->properties[$t['property']]['stand']]];
            }
        }

        $storage = $this->c->get(Storage::class);
        $n = 0;
        foreach ($docs as [$ownerType, $ownerId, $type, $name, $by, $at, $title, $lines]) {
            $exists = $this->db->fetchValue(
                'SELECT 1 FROM documents WHERE owner_type = ? AND owner_id = ? AND document_type = ?',
                [$ownerType, $ownerId, $type],
            );
            if ($exists !== null) {
                continue;
            }
            $at = min((int) $at, $this->now - 300);
            $bytes = DemoSeed::samplePdf($title, $lines);
            $id = Uuid::v4();
            $relative = 'documents/' . date('Y', $at) . '/' . date('m', $at) . '/' . $id . '.pdf';
            $storage->put($relative, $bytes);
            $this->db->insert('documents', [
                'id' => $id, 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'document_type' => $type, 'original_name' => $name,
                'storage_path' => $relative, 'mime_type' => 'application/pdf', 'size_bytes' => strlen($bytes),
                'sha256' => hash('sha256', $bytes), 'uploaded_by' => $by, 'created_at' => $this->fmt($at),
            ]);
            $n++;
        }
        $this->added['documents'] = $n;
    }

    // ================================================================== time and randomness helpers

    private function section(int $n): void
    {
        mt_srand(self::SEED + $n);
    }

    private function admin(): string
    {
        return $this->base['admin@potvms.test'];
    }

    private function rnd(int $min, int $max): int
    {
        return $max <= $min ? $min : mt_rand($min, $max);
    }

    private function unit(): float
    {
        return mt_rand(0, 1_000_000) / 1_000_000;
    }

    private function chance(float $p): bool
    {
        return $this->unit() < $p;
    }

    /**
     * @template T
     * @param list<T> $items
     * @return T
     */
    private function pick(array $items): mixed
    {
        return $items[$this->rnd(0, count($items) - 1)];
    }

    /**
     * A key drawn with the given relative weights.
     *
     * @param array<int|string, float|int> $weights
     */
    private function weighted(array $weights): int|string
    {
        $roll = $this->unit() * array_sum($weights);
        foreach ($weights as $key => $w) {
            $roll -= $w;
            if ($roll <= 0) {
                return $key;
            }
        }

        return array_key_last($weights);
    }

    /**
     * A moment $daysAgo days ago between two hours of that day.
     */
    private function at(int $daysAgo, int $fromHour, int $toHour): int
    {
        return $this->today - $daysAgo * self::DAY + $this->rnd($fromHour * 60, $toHour * 60 - 1) * 60 + $this->rnd(0, 59);
    }

    /**
     * The same moment or the next office-hours moment (Monday to Friday, 08:00–17:00).
     */
    private function business(int $ts): int
    {
        for ($i = 0; $i < 8; $i++) {
            $dow = (int) date('N', $ts);
            $hour = (int) date('G', $ts);
            if ($dow <= 5 && $hour >= 8 && $hour < 17) {
                return $ts;
            }
            $midnight = (int) strtotime(date('Y-m-d', $ts) . ' 00:00:00');
            $ts = ($dow <= 5 && $hour < 8 ? $midnight : $midnight + self::DAY) + 8 * self::HOUR + $this->rnd(5, 110) * 60;
        }

        return $ts;
    }

    /**
     * Start of a lease: half of them on the first of the month.
     */
    private function snap(int $ts): int
    {
        return $this->dayTs(date($this->chance(0.5) ? 'Y-m-01' : 'Y-m-d', $ts));
    }

    private function leaseEnd(string $start): string
    {
        return (new DateTimeImmutable($start))->modify('+12 months -1 day')->format('Y-m-d');
    }

    private function dayTs(string $date): int
    {
        return (int) strtotime($date . ' 00:00:00');
    }

    private function time(string $datetime): int
    {
        return (int) strtotime($datetime);
    }

    private function fmt(int $ts): string
    {
        return date('Y-m-d H:i:s', $ts);
    }

    private function minute(int $ts): string
    {
        return date('Y-m-d H:i:00', $ts);
    }
}
