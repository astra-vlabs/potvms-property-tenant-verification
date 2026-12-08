<?php

declare(strict_types=1);

namespace App\Services\Lookups;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\ValidationException;
use App\Repositories\PropertyHistoryRepository;
use App\Services\Guards\LookupGuard;
use App\Services\PropertyService;

/**
 * Property-level lookups (new-upgrade/LOOKUPS-PLAN.md):
 *
 * - **ZIMRA** ("Property / landlord lookup", /institution/lookup for a ZIMRA verifier), for presumptive rental
 *   income tax: a property by stand number (let and vacant periods of the property or each unit, tenancies and
 *   months let per year, changes of management) or a landlord entity by its POTVMS code (its portfolio and its
 *   lettings per year). **Property-level, never tenant-level:** no tenant, household or member data at all.
 * - **Council** ("Property lookup", /council/lookup): a stand in the council's own jurisdiction city only. A stand
 *   elsewhere is answered exactly like an unknown stand (no oracle about other councils' properties). Endorsement
 *   history, occupancy (let and vacant) history, household count and size per year (aggregate) and changes of
 *   management. No names: an individual landlord appears as "An individual landlord".
 *
 * Neither shows a street address: the stand, the city, the locality and the ward identify the property.
 * Every search is recorded and audited (lookup.zimra.search / lookup.council.search), matched or not.
 */
final class PropertyLookupService
{
    public const BY_STAND = 'stand_number';
    public const BY_ENTITY = 'landlord_entity';

    private const YEARS = 6;

    public function __construct(
        private readonly LookupRecorder $recorder,
        private readonly PropertyHistoryRepository $properties,
        private readonly Hasher $hasher,
        private readonly Database $db,
    ) {
    }

    /**
     * The ZIMRA form.
     *
     * @return array{purposes: list<array{code: string, label: string, requires_text: bool}>}
     */
    public function zimraForm(AuthUser $user): array
    {
        $this->recorder->authorize($user, LookupGuard::ZIMRA);

        return ['purposes' => $this->recorder->purposes('zimra')];
    }

    /**
     * The council form: the purposes and the jurisdiction (null when the council has none set).
     *
     * @return array{purposes: list<array{code: string, label: string, requires_text: bool}>, jurisdiction: string|null}
     */
    public function councilForm(AuthUser $user): array
    {
        $institution = $this->recorder->authorize($user, LookupGuard::COUNCIL);

        return ['purposes' => $this->recorder->purposes('council'), 'jurisdiction' => self::jurisdiction($institution)];
    }

    /**
     * A ZIMRA lookup by stand number or landlord entity code.
     *
     * @param array{by: string, query: string, purpose_code: string, lookup_reason: string|null} $input
     * @return array<string, mixed>
     */
    public function zimra(AuthUser $user, array $input): array
    {
        $this->recorder->authorize($user, LookupGuard::ZIMRA);
        $by = $input['by'] === self::BY_ENTITY ? self::BY_ENTITY : self::BY_STAND;
        $purpose = $this->recorder->purpose('zimra', $input['purpose_code'], $input['lookup_reason'], '/institution/lookup');
        $this->recorder->assertNotThrottled($user);
        $query = $by === self::BY_STAND ? PropertyService::normaliseStandNumber($input['query']) : strtoupper(trim($input['query']));
        $digest = $this->hasher->digest(['by' => $by, 'query' => $query]);

        return $this->db->transaction(function () use ($user, $by, $query, $digest, $purpose): array {
            $at = $this->db->now();
            $today = substr($at, 0, 10);
            $base = ['at' => $at, 'by' => $by, 'purpose' => $purpose['label'], 'property' => null, 'entity' => null];
            if ($by === self::BY_STAND) {
                $property = $this->properties->findByStand($query);
                if ($property === null) {
                    return ['found' => false, 'reference' => $this->recorder->record($user, 'zimra', $by, $purpose, 'no_match', $digest)] + $base;
                }
                $result = $this->propertyHistory($property, $today, true, null);
                $reference = $this->recorder->record($user, 'zimra', $by, $purpose, 'success', $digest, 'property', (string) $property['id']);

                return ['found' => true, 'reference' => $reference, 'property' => $result] + $base;
            }
            $entity = $this->properties->landlordEntity($query);
            if ($entity === null) {
                return ['found' => false, 'reference' => $this->recorder->record($user, 'zimra', $by, $purpose, 'no_match', $digest)] + $base;
            }
            $result = $this->entityHistory($entity, $today);
            $reference = $this->recorder->record($user, 'zimra', $by, $purpose, 'success', $digest, 'institution', (string) $entity['id'], [
                'properties' => count($result['portfolio']),
            ]);

            return ['found' => true, 'reference' => $reference, 'entity' => $result] + $base;
        });
    }

    /**
     * A council lookup by stand number, within the council's jurisdiction city.
     *
     * @param array{query: string, purpose_code: string, lookup_reason: string|null} $input
     * @return array<string, mixed>
     */
    public function council(AuthUser $user, array $input): array
    {
        $institution = $this->recorder->authorize($user, LookupGuard::COUNCIL);
        $jurisdiction = self::jurisdiction($institution);
        if ($jurisdiction === null) {
            throw ValidationException::withMessage(
                'query',
                'Your council has no jurisdiction city on record yet. Ask the platform administrator to set it.',
                '/council/lookup',
            );
        }
        $purpose = $this->recorder->purpose('council', $input['purpose_code'], $input['lookup_reason'], '/council/lookup');
        $this->recorder->assertNotThrottled($user);
        $query = PropertyService::normaliseStandNumber($input['query']);
        $digest = $this->hasher->digest(['by' => self::BY_STAND, 'query' => $query]);

        return $this->db->transaction(function () use ($user, $institution, $jurisdiction, $query, $digest, $purpose): array {
            $at = $this->db->now();
            $base = ['at' => $at, 'by' => self::BY_STAND, 'purpose' => $purpose['label'], 'jurisdiction' => $jurisdiction, 'property' => null];
            $property = $this->properties->findByStand($query);
            $inside = $property !== null && mb_strtolower(trim((string) $property['city'])) === mb_strtolower($jurisdiction);
            if (!$inside) {
                // A stand elsewhere reads exactly like an unknown one; the record tells them apart for oversight only.
                $outcome = $property === null ? 'no_match' : 'denied';
                $reference = $this->recorder->record($user, 'council', self::BY_STAND, $purpose, $outcome, $digest, context: [
                    'reason' => $property === null ? 'unknown_stand' : 'outside_jurisdiction',
                ]);

                return ['found' => false, 'reference' => $reference] + $base;
            }
            /** @var array<string, mixed> $property */
            $result = $this->propertyHistory($property, substr($at, 0, 10), false, (string) $institution['id']);
            $reference = $this->recorder->record(
                $user,
                'council',
                self::BY_STAND,
                $purpose,
                'success',
                $digest,
                'property',
                (string) $property['id'],
            );

            return ['found' => true, 'reference' => $reference, 'property' => $result] + $base;
        });
    }

    /**
     * @param array<string, mixed> $institution
     */
    public static function jurisdiction(array $institution): ?string
    {
        $city = trim((string) ($institution['jurisdiction_city'] ?? ''));

        return $city === '' ? null : $city;
    }

    /**
     * One property's history. $named: management entities by name (ZIMRA) or agencies only (council).
     * $councilId: the viewing council (households per year and the endorsement's author are council-only).
     *
     * @param array<string, mixed> $property
     * @return array<string, mixed>
     */
    private function propertyHistory(array $property, string $today, bool $named, ?string $councilId): array
    {
        $id = (string) $property['id'];
        $registered = substr((string) $property['created_at'], 0, 10);
        $units = $this->properties->units($id);
        $lettings = $this->properties->lettings([$id]);
        $multi = $property['occupancy_type'] === 'multi' && $units !== [];
        $earliest = $registered;
        foreach ($lettings as $letting) {
            $earliest = min($earliest, (string) $letting['start_date']);
        }

        // Spaces: each unit of a multi-occupancy property, or the whole property.
        $spaces = [];
        if ($multi) {
            foreach ($units as $unit) {
                $spaces[(string) $unit['id']] = ['label' => (string) $unit['label'], 'status' => (string) $unit['status'], 'periods' => []];
            }
        }
        $spaces[''] ??= ['label' => 'Whole property', 'status' => 'active', 'periods' => []];
        $started = [];
        foreach ($lettings as $letting) {
            if ($letting['status'] === 'upcoming') {
                continue;
            }
            $key = $multi && $letting['unit_id'] !== null && isset($spaces[(string) $letting['unit_id']]) ? (string) $letting['unit_id'] : '';
            $spaces[$key]['periods'][] = [(string) $letting['start_date'], Periods::endOf($letting, $today)];
            $year = (int) substr((string) $letting['start_date'], 0, 4);
            $started[$year] = ($started[$year] ?? 0) + 1;
        }
        if ($multi && $spaces['']['periods'] === []) {
            unset($spaces['']);
        }
        $years = Periods::years($earliest, $today, self::YEARS);
        $perYear = [];
        foreach ($years as $year) {
            $perYear[$year] = ['year' => $year, 'tenancies_started' => $started[$year] ?? 0, 'months_let' => 0, 'months_possible' => 0];
        }
        $spaceRows = [];
        foreach ($spaces as $space) {
            $periods = Periods::letAndVacant($space['periods'], $earliest, $today);
            foreach (Periods::monthsLetPerYear($space['periods'], $years, $today) as $year => $months) {
                $perYear[$year]['months_let'] += $months;
                $perYear[$year]['months_possible'] += self::monthsElapsed($year, $today, $earliest);
            }
            $last = $periods === [] ? null : $periods[count($periods) - 1];
            $spaceRows[] = [
                'label' => $space['label'],
                'unit_status' => $space['status'],
                'now' => $last === null || $last['to'] !== null ? 'vacant' : $last['state'],
                'since' => $last['from'] ?? $earliest,
                'periods' => $periods,
                'tenancies' => count($space['periods']),
            ];
        }

        // The timeline: registration, endorsement, changes of management and, for one space, let and vacant periods.
        $events = [Timeline::event([
            'kind' => 'registered', 'icon' => 'building', 'label' => 'Registered', 'title' => 'Property registered in POTVMS',
            'from' => $registered, 'point' => true,
        ])];
        if ($property['endorsed_at'] !== null) {
            $events[] = Timeline::event([
                'kind' => 'endorsement', 'icon' => 'shield-check', 'label' => 'Endorsement',
                'title' => 'Endorsed ' . $this->endorsedBy($property),
                'from' => substr((string) $property['endorsed_at'], 0, 10), 'point' => true,
                'badge' => ['endorsement', (string) $property['endorsement_status'], null],
            ]);
        }
        $management = [];
        foreach ($this->properties->management($id) as $row) {
            $name = $named || $row['type'] === 'managing_agency' ? (string) $row['name'] : 'An individual landlord';
            $to = $row['to_date'] === null ? null : (string) $row['to_date'];
            $management[] = ['name' => $name, 'type' => (string) $row['type'], 'from' => (string) $row['from_date'], 'to' => $to];
            $events[] = Timeline::event([
                'kind' => 'management', 'icon' => 'institution', 'label' => 'Management',
                'title' => 'Managed by ' . $name,
                'from' => (string) $row['from_date'], 'to' => $to,
                'state' => $to === null ? 'current' : 'past',
                'duration' => Periods::words(Periods::months((string) $row['from_date'], $to, $today)),
                'facts' => [['Kind', $row['type'] === 'managing_agency' ? 'Managing agency' : 'Individual landlord']],
            ]);
        }
        if (count($spaceRows) === 1) {
            foreach ($spaceRows[0]['periods'] as $period) {
                $events[] = Timeline::event([
                    'kind' => $period['state'], 'icon' => $period['state'] === 'let' ? 'key' : 'minus',
                    'label' => $period['state'] === 'let' ? 'Let' : 'Vacant',
                    'title' => $period['state'] === 'let' ? 'Let under a confirmed tenancy' : 'No confirmed tenancy',
                    'from' => $period['from'], 'to' => $period['to'],
                    'state' => $period['to'] === null ? 'current' : 'past',
                    'duration' => Periods::words($period['months']),
                ]);
            }
        }

        return [
            'stand_number' => (string) $property['stand_number'],
            'city' => (string) $property['city'],
            'locality' => $property['locality'] === null ? null : (string) $property['locality'],
            'ward' => $property['ward'] === null ? null : (string) $property['ward'],
            'property_type' => (string) $property['property_type'],
            'occupancy_type' => (string) $property['occupancy_type'],
            'endorsement_status' => (string) $property['endorsement_status'],
            'endorsed_at' => $property['endorsed_at'],
            'registered' => $registered,
            'manager' => $named || $property['manager_type'] === 'managing_agency' ? (string) $property['manager_name'] : 'An individual landlord',
            'manager_type' => (string) $property['manager_type'],
            'spaces' => $spaceRows,
            'per_year' => array_values($perYear),
            'management' => $management,
            'households' => $councilId === null ? null : $this->householdsPerYear($id, $years, $today),
            'timeline' => Timeline::sort($events),
        ];
    }

    /**
     * Households that lived in the property, per year: how many, and how many people at the year's end (or today).
     * Aggregates only; no household reference or member is returned.
     *
     * @param list<int> $years
     * @return list<array{year: int, households: int, people: int}>
     */
    private function householdsPerYear(string $propertyId, array $years, string $today): array
    {
        $households = [];
        foreach ($this->properties->householdPeriods($propertyId) as $row) {
            $hid = (string) $row['household_id'];
            $households[$hid] ??= [
                'from' => substr((string) ($row['verified_at'] ?? $row['created_at']), 0, 10),
                'to' => $row['dissolved_at'] === null ? null : substr((string) $row['dissolved_at'], 0, 10),
                'members' => [],
            ];
            $households[$hid]['members'][] = [
                substr((string) $row['registered_at'], 0, 10),
                $row['delisted_at'] === null ? null : substr((string) $row['delisted_at'], 0, 10),
            ];
        }
        $out = [];
        foreach ($years as $year) {
            $first = sprintf('%04d-01-01', $year);
            $last = min(sprintf('%04d-12-31', $year), $today);
            $count = 0;
            $people = 0;
            foreach ($households as $household) {
                if ($household['from'] > $last || ($household['to'] !== null && $household['to'] < $first)) {
                    continue;
                }
                $count++;
                if ($household['to'] !== null && $household['to'] < $last) {
                    continue;
                }
                foreach ($household['members'] as [$from, $to]) {
                    if ($from <= $last && ($to === null || $to >= $last)) {
                        $people++;
                    }
                }
            }
            $out[] = ['year' => $year, 'households' => $count, 'people' => $people];
        }

        return $out;
    }

    /**
     * A landlord entity's portfolio and lettings per year (ZIMRA).
     *
     * @param array<string, mixed> $entity
     * @return array<string, mixed>
     */
    private function entityHistory(array $entity, string $today): array
    {
        $portfolio = $this->properties->portfolio((string) $entity['id']);
        $lettings = $this->properties->entityLettings((string) $entity['id']);
        $earliest = substr((string) $entity['created_at'], 0, 10);
        foreach ($lettings as $letting) {
            $earliest = min($earliest, (string) $letting['start_date']);
        }
        $years = Periods::years($earliest, $today, self::YEARS);
        $spaces = [];
        $started = [];
        $letNow = [];
        foreach ($lettings as $letting) {
            if ($letting['status'] === 'upcoming') {
                continue;
            }
            $end = Periods::endOf($letting, $today);
            $spaces[$letting['property_id'] . '|' . ($letting['unit_id'] ?? '')][] = [(string) $letting['start_date'], $end];
            $year = (int) substr((string) $letting['start_date'], 0, 4);
            $started[$year] = ($started[$year] ?? 0) + 1;
            if ($end === null) {
                $letNow[(string) $letting['property_id']] = ($letNow[(string) $letting['property_id']] ?? 0) + 1;
            }
        }
        $perYear = [];
        foreach ($years as $year) {
            $perYear[$year] = ['year' => $year, 'tenancies_started' => $started[$year] ?? 0, 'months_let' => 0];
        }
        foreach ($spaces as $periods) {
            foreach (Periods::monthsLetPerYear($periods, $years, $today) as $year => $months) {
                $perYear[$year]['months_let'] += $months;
            }
        }

        return [
            'name' => (string) $entity['name'],
            'code' => (string) $entity['code'],
            'type' => (string) $entity['type'],
            'status' => (string) $entity['status'],
            'registered' => substr((string) $entity['created_at'], 0, 10),
            'portfolio' => array_map(static fn (array $p): array => [
                'stand_number' => (string) $p['stand_number'],
                'city' => (string) $p['city'],
                'locality' => $p['locality'] === null ? null : (string) $p['locality'],
                'property_type' => (string) $p['property_type'],
                'occupancy_type' => (string) $p['occupancy_type'],
                'active_units' => (int) $p['active_units'],
                'managed_now' => (int) $p['managed_now'] === 1,
                'managed_from' => (string) $p['managed_from'],
                'managed_to' => (string) $p['managed_to'] === '9999-12-31' ? null : (string) $p['managed_to'],
                'let_now' => $letNow[(string) $p['id']] ?? 0,
            ], $portfolio),
            'per_year' => array_values($perYear),
            'tenancies' => array_sum($started),
        ];
    }

    /**
     * @param array<string, mixed> $property
     */
    private function endorsedBy(array $property): string
    {
        if ($property['endorser_role'] === 'platform_admin') {
            return 'by the platform administrator';
        }
        if ($property['endorser_institution_type'] === 'council') {
            return 'by ' . (string) $property['endorser_institution'];
        }

        return '';
    }

    /**
     * Months of $year a space could have been let: from the start of the record (or the year) to today.
     */
    private static function monthsElapsed(int $year, string $today, string $earliest): int
    {
        $startMonth = (int) substr($earliest, 0, 4) === $year ? (int) substr($earliest, 5, 2) : 1;
        $endMonth = (int) substr($today, 0, 4) === $year ? (int) substr($today, 5, 2) : 12;

        return max(0, $endMonth - $startMonth + 1);
    }
}
