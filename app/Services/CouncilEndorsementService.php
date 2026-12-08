<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\CouncilEndorsementRepository;
use App\Repositories\PropertyRepository;
use App\Services\Chain\AnchorRefusedException;
use App\Services\Chain\AnchorRequest;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainRecordFacts;
use App\Services\Chain\ReasonCodes;
use App\Services\Chain\StandHasher;
use App\Services\Guards\PropertyGuard;

/**
 * The council endorser's workspace (docs/CHAIN-ARCHITECTURE.md §2 C9, §5.2, §12 F1): the queue of properties
 * awaiting endorsement, one property with exactly the facts the council attests, and the endorsement itself,
 * signed on chain by the endorser's own wallet (PropertyAnchor.endorseProperty, Path A, pinning the stand hash
 * and the content commitment the chain holds). MySQL records the endorsement only when ChainSyncService applies
 * the confirmed event (PropertyChainService::applyEndorsement).
 *
 * Minimum disclosure: the queue shows the stand, the place and the kind of property; the street address is read
 * for the one property the endorser opens (audited, property.view section council); the managing institution
 * appears by name only when it is an agency (an individual landlord's institution bears a person's name).
 *
 * With the layer off the workspace still lists the queue, and says the platform administrator endorses.
 */
final class CouncilEndorsementService
{
    public const PER_PAGE = 25;

    /** Pending properties whose chain readiness the dashboard counts. */
    private const READINESS_SCAN = 500;

    public function __construct(
        private readonly CouncilEndorsementRepository $council,
        private readonly PropertyRepository $properties,
        private readonly PropertyGuard $guard,
        private readonly AnchorService $anchors,
        private readonly ChainRecordFacts $facts,
        private readonly Crypto $crypto,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly StandHasher $stands,
    ) {
    }

    /**
     * The endorser's dashboard: the queue (oldest first) with each property's chain readiness, the counts that
     * matter, what this council endorsed lately and the endorser's wallet state. Audited as property.list.
     *
     * @return array<string, mixed>
     */
    public function dashboard(AuthUser $user, int $page): array
    {
        $this->guard->authorize($user, 'council_list', []);
        $page = max(1, $page);
        $institutionId = (string) $user->institutionId;
        // With the chain layer off the council has nothing to sign, so the workspace reads nothing from the register
        // (second review: a seeded council account was a register-wide reader even with the layer off).
        if (!$this->facts->enabled()) {
            return [
                'enabled' => false,
                'queue' => [],
                'total' => 0,
                'page' => 1,
                'per_page' => self::PER_PAGE,
                'counts' => ['ready' => 0, 'not_anchored' => 0, 'changed' => 0, 'in_progress' => 0, 'endorsed_changed' => 0],
                'endorsed' => [],
                'endorsed_total' => 0,
                'wallet' => null,
                'council_name' => (string) $user->institutionName,
                'retrieved_at' => $this->db->now(),
            ];
        }

        return $this->db->transaction(function () use ($user, $page, $institutionId): array {
            $total = $this->council->queueCount();
            $rows = $this->council->queue(self::PER_PAGE, ($page - 1) * self::PER_PAGE);
            $enabled = $this->facts->enabled();
            $stages = [];
            if ($enabled) {
                $scan = $this->council->queue(self::READINESS_SCAN, 0);
                foreach ($this->facts->properties(array_map(static fn (array $r): string => (string) $r['id'], $scan)) as $id => $facts) {
                    $stages[$id] = $facts;
                }
            }
            $counts = ['ready' => 0, 'not_anchored' => 0, 'changed' => 0, 'in_progress' => 0, 'endorsed_changed' => 0];
            foreach ($stages as $facts) {
                $counts[self::readiness($facts)]++;
            }
            $queue = array_map(fn (array $row): array => self::queueRow($row) + [
                'chain' => $enabled ? self::chainSummary($stages[(string) $row['id']] ?? $this->facts->property((string) $row['id'])) : null,
            ], $rows);
            $this->audit->record('property.list', 'institution', $institutionId, context: [
                'scope' => 'council',
                'page' => $page,
                'results' => count($rows),
                'total' => $total,
            ]);

            return [
                'enabled' => $enabled,
                'queue' => $queue,
                'total' => $total,
                'page' => $page,
                'per_page' => self::PER_PAGE,
                'counts' => $counts,
                'endorsed' => $this->council->endorsedBy($institutionId, 6),
                'endorsed_total' => $this->council->endorsedCount($institutionId),
                'wallet' => $enabled ? $this->facts->wallet($user->id, ReasonCodes::ROLE_COUNCIL) : null,
                'council_name' => (string) $user->institutionName,
                'retrieved_at' => $this->db->now(),
            ];
        });
    }

    /**
     * One property as the council attests it: the stand, the address and the kind of property, and on chain the
     * commitment the landlord anchored and the endorser's own step (with its lifecycle indicator). Audited as
     * property.view (section council).
     *
     * @return array<string, mixed>
     */
    public function property(AuthUser $user, string $propertyId): array
    {
        $this->assertLayerOn();
        $property = $this->find($propertyId);
        $this->guard->authorize($user, 'council_view', $property);

        return $this->db->transaction(function () use ($user, $property): array {
            $id = (string) $property['id'];
            $enabled = $this->facts->enabled();
            $onChain = null;
            if ($enabled) {
                $facts = $this->facts->property($id);
                $step = $this->facts->viewerStep('property', $id, [ChainActions::ENDORSE_PROPERTY], $user->id);
                $action = null;
                if ($step !== null && ($request = $this->anchors->request($step['id'])) !== null) {
                    $action = $this->anchors->viewData($request, [
                        'title' => 'Endorse on chain',
                        'lead' => 'Your council wallet signs the stand hash and the content commitment shown here. If the property '
                            . 'changes on chain before your transaction lands, the contract refuses it rather than vouch for unseen details.',
                        'button' => 'Sign the endorsement',
                        'done_url' => url('/council/properties/' . $id),
                        'return_url' => '/council/properties/' . $id,
                    ]);
                }
                $onChain = [
                    'facts' => $facts,
                    'readiness' => self::readiness($facts),
                    'wallet' => $this->facts->wallet($user->id, ReasonCodes::ROLE_COUNCIL),
                    'action' => $action,
                    'keys' => [
                        'property' => ChainKeys::propertyKey($id),
                        'stand' => $this->stands->of((string) $property['stand_number']),
                    ],
                    'post_url' => '/council/properties/' . $id . '/endorse',
                ];
            }
            $this->audit->record('property.view', 'property', $id, context: ['section' => 'council']);

            return [
                'property' => array_replace(self::queueRow($property), [
                    'active_units' => null,
                    'endorsed_at' => $property['endorsed_at'],
                    'manager' => $property['institution_type'] === 'managing_agency' ? (string) $property['institution_name'] : null,
                ]),
                'address' => $this->crypto->decrypt((string) $property['address_encrypted']),
                'enabled' => $enabled,
                'onChain' => $onChain,
                'retrieved_at' => $this->db->now(),
            ];
        });
    }

    /**
     * Prepares the endorser's on-chain endorsement (Path A) of a property that awaits it and whose anchored
     * commitment still matches the register. The property page then shows the step to sign.
     *
     * @throws ValidationException when the property is not ready, or the step cannot be prepared (no wallet …)
     */
    public function endorse(AuthUser $user, string $propertyId): AnchorRequest
    {
        $this->assertLayerOn();
        $property = $this->find($propertyId);
        $this->guard->authorize($user, 'council_endorse', $property);
        $back = '/council/properties/' . $propertyId;
        if (!$this->facts->enabled()) {
            throw ValidationException::withMessage('chain', AnchorRefusedException::MESSAGES['chain_disabled'], $back);
        }
        if ($property['endorsement_status'] !== 'pending') {
            throw ValidationException::withMessage('chain', 'Only a property awaiting endorsement can be endorsed.', $back);
        }
        $facts = $this->facts->property($propertyId);
        $refusal = match (self::readiness($facts)) {
            'not_anchored' => 'The landlord has not anchored this property on chain yet, so there is nothing to endorse there.',
            'changed' => 'The register changed after the landlord anchored this property. It can be endorsed once the landlord re-commits it.',
            'endorsed_changed' => 'This property was endorsed on chain in an earlier version. The platform administrator must re-commit it '
                . 'before it can be endorsed again.',
            'in_progress' => 'An endorsement of this property is already on its way to the chain.',
            default => null,
        };
        if ($refusal !== null) {
            throw ValidationException::withMessage('chain', $refusal, $back);
        }
        try {
            return $this->db->transaction(
                fn (): AnchorRequest => $this->anchors->prepare(ChainActions::ENDORSE_PROPERTY, ['id' => $propertyId], $user),
            );
        } catch (AnchorRefusedException $e) {
            throw ValidationException::withMessage('chain', $e->userMessage(), $back);
        }
    }

    /**
     * Where a pending property stands for the council: ready (anchored, unchanged, not endorsed on chain),
     * not_anchored, changed (edited since, not re-committed), endorsed_changed (endorsed on chain in an earlier
     * version) or in_progress (being anchored, re-committed or endorsed).
     *
     * @param array<string, mixed> $facts ChainRecordFacts::property()
     */
    public static function readiness(array $facts): string
    {
        // A step that was prepared but never sent changes nothing on chain yet.
        $sent = static fn (?array $anchor): bool => $anchor !== null && $anchor['tx_hash'] !== null;

        return match (true) {
            $facts['stage'] === 'endorsed_changed' => 'endorsed_changed',
            $sent($facts['endorsing']) || $sent($facts['committing']) => 'in_progress',
            in_array($facts['stage'], ['none', 'anchoring'], true) => 'not_anchored',
            $facts['stage'] === 'changed' => 'changed',
            $facts['anchored'] && $facts['matches'] === true && !$facts['endorsed'] => 'ready',
            default => 'in_progress',
        };
    }

    /**
     * @param array<string, mixed> $facts
     * @return array<string, mixed>
     */
    private static function chainSummary(array $facts): array
    {
        return [
            'readiness' => self::readiness($facts),
            'block' => $facts['commit']['block_number'] ?? null,
            'anchored_at' => $facts['commit']['block_time'] ?? null,
        ];
    }

    /**
     * A property as the council's lists show it (no address, the manager by type).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function queueRow(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'stand_number' => (string) $row['stand_number'],
            'city' => (string) $row['city'],
            'locality' => $row['locality'] ?? null,
            'property_type' => (string) $row['property_type'],
            'occupancy_type' => (string) $row['occupancy_type'],
            'endorsement_status' => (string) $row['endorsement_status'],
            'institution_type' => (string) $row['institution_type'],
            'active_units' => (int) ($row['active_units'] ?? 0),
            'submitted_at' => (string) $row['updated_at'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function find(string $propertyId): array
    {
        $property = Uuid::isValid($propertyId) ? $this->properties->find($propertyId) : null;

        return $property ?? throw HttpException::notFound('Property not found.');
    }

    /**
     * The council's property pages exist only while the chain layer is on (§18): with it off the administrator
     * endorses, and a council account reads no property of the register.
     */
    private function assertLayerOn(): void
    {
        if (!$this->facts->enabled()) {
            throw HttpException::notFound('The council endorses on chain only while the blockchain layer is on.');
        }
    }
}
