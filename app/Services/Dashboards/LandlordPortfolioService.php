<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Core\AuthUser;
use App\Core\Database;
use App\Repositories\Analytics\LandlordAnalyticsRepository;
use App\Services\PropertyService;
use App\Services\TenancyService;

/**
 * Landlord portfolio screens (POTVMS.md §5.3, §5.5): the property list with an occupancy meter
 * per property, the property page's unit map and tenancy list, and the tenancy list's status
 * counts.
 *
 * Each method first calls the module service that already authorises and audits the screen
 * (PropertyService::portfolio / show, TenancyService::listForLandlord), then adds read-only
 * figures from LandlordAnalyticsRepository in the same transaction, bound to the landlord's own
 * institution. No new record becomes visible: the figures summarise the institution's own
 * properties and tenancies.
 */
final class LandlordPortfolioService
{
    /** Tenancies listed on a property page (the tenancy list has them all). */
    public const PROPERTY_TENANCIES = 8;

    public function __construct(
        private readonly PropertyService $properties,
        private readonly TenancyService $tenancies,
        private readonly LandlordAnalyticsRepository $analytics,
        private readonly Database $db,
    ) {
    }

    /**
     * One page of the portfolio (audited property.list) with each row's spaces and occupied
     * spaces, and the institution's endorsement counts for the filter chips.
     *
     * @param array{status?: string|null, q?: string|null} $filters
     * @return array<string, mixed>
     */
    public function portfolio(AuthUser $user, array $filters, int $page, int $perPage): array
    {
        return $this->db->transaction(function () use ($user, $filters, $page, $perPage): array {
            $result = $this->properties->portfolio($user, $filters, $page, $perPage);
            $institutionId = (string) $user->institutionId;
            $occupancy = $this->analytics->occupancyForProperties($institutionId, array_map(
                static fn (array $row): string => (string) $row['id'],
                $result['rows'],
            ));
            $result['rows'] = array_map(static function (array $row) use ($occupancy): array {
                $figures = $occupancy[(string) $row['id']] ?? ['spaces' => 0, 'occupied' => 0, 'units_total' => 0];

                return $row + $figures;
            }, $result['rows']);
            $result['endorsement_counts'] = $this->analytics->endorsementCounts($institutionId);

            return $result;
        });
    }

    /**
     * The property page (audited property.view): its details plus the state of every lettable
     * space (occupied, disputed, starting later, invitation open, vacant, inactive) and its
     * newest tenancies.
     *
     * @return array<string, mixed>
     */
    public function property(AuthUser $user, string $propertyId): array
    {
        return $this->db->transaction(function () use ($user, $propertyId): array {
            $data = $this->properties->show($user, $propertyId);
            $institutionId = (string) $user->institutionId;
            $states = $this->analytics->spaceStates($institutionId, $propertyId);
            $isMulti = $data['property']['occupancy_type'] === 'multi';

            $spaces = [];
            if ($isMulti) {
                foreach ($data['units'] as $unit) {
                    $spaces[] = self::space(
                        (string) $unit['label'],
                        (string) $unit['occupancy_type'],
                        $unit['status'] === 'active',
                        $states[(string) $unit['id']] ?? null,
                    );
                }
            } else {
                $spaces[] = self::space('Whole property', 'single', true, $states[''] ?? null);
            }
            // Room 2 before Room 10.
            usort($spaces, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
            $lettable = array_values(array_filter($spaces, static fn (array $s): bool => $s['state'] !== 'inactive'));
            $data['spaces'] = $spaces;
            $data['space_summary'] = [
                'lettable' => count($lettable),
                'occupied' => count(array_filter($lettable, static fn (array $s): bool => in_array($s['state'], ['occupied', 'disputed'], true))),
            ];
            $data['tenancies'] = $this->analytics->tenanciesForProperty($institutionId, $propertyId, self::PROPERTY_TENANCIES);

            return $data;
        });
    }

    /**
     * The tenancy list (audited tenancy.list) with the institution's count per status.
     *
     * @return array<string, mixed>
     */
    public function tenancies(AuthUser $user, ?string $status, ?string $propertyId, int $page): array
    {
        return $this->db->transaction(function () use ($user, $status, $propertyId, $page): array {
            $result = $this->tenancies->listForLandlord($user, $status, $propertyId, $page);
            $result['statusCounts'] = $this->analytics->tenancyStatusCounts((string) $user->institutionId);

            return $result;
        });
    }

    /**
     * One lettable space and its state. Precedence: inactive, disputed, occupied, starting later,
     * invitation open, vacant.
     *
     * @param array{current: int, disputed: int, upcoming: int, awaiting: int, next_start: string|null}|null $state
     * @return array{label: string, kind: string, state: string, next_start: string|null, tenancies: int}
     */
    private static function space(string $label, string $kind, bool $active, ?array $state): array
    {
        $state ??= ['current' => 0, 'disputed' => 0, 'upcoming' => 0, 'awaiting' => 0, 'next_start' => null];

        return [
            'label' => $label,
            'kind' => $kind,
            'state' => match (true) {
                !$active => 'inactive',
                $state['disputed'] > 0 => 'disputed',
                $state['current'] > 0 => 'occupied',
                $state['upcoming'] > 0 => 'upcoming',
                $state['awaiting'] > 0 => 'invited',
                default => 'vacant',
            },
            'next_start' => $state['next_start'],
            'tenancies' => $state['current'] + $state['upcoming'] + $state['awaiting'],
        ];
    }
}
