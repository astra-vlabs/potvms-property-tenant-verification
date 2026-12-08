<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\PropertyRepository;
use App\Repositories\UnitRepository;
use App\Services\Analytics\AreaReference;
use App\Services\Chain\ChainMode;
use App\Services\Guards\PropertyGuard;

/**
 * Property Registry (POTVMS.md §5.3; FR3, FR4, O1): registration, editing, units, council
 * endorsement (simulated by the platform administrator) and management transfer.
 *
 * Every public method authorises with PropertyGuard before it reads or writes a record, and
 * writes its audit entry inside the same transaction as the work. Business-rule refusals are
 * audited too (outcome "failed", with a reason code): the refusal and its audit entry commit
 * together while nothing else changes, then the caller gets a ValidationException.
 *
 * Decisions where the blueprint is silent ([Module B decision]):
 *  - Stand numbers are normalised (trim, uppercase, single internal spaces) and unique system-wide.
 *    The stand number can be corrected while endorsement is pending or rejected, and is locked once
 *    endorsed: the endorsement vouches for that stand.
 *  - Changing the address or city of an ENDORSED property returns it to "pending": the council
 *    endorsed a stand at an address, and certificates print that address. Locality and property
 *    type edits keep the endorsement.
 *  - Changing the address or city also revokes, in the same transaction, every valid certificate
 *    on any tenancy of the property (CertificateService::revokeForProperty): a certificate must
 *    never go on vouching for an address the register no longer holds.
 *  - A rejected property is resubmitted (back to "pending") by saving its edit form; the previous
 *    decision note is kept so the reviewer can see what was wrong.
 *  - Occupancy (single/multi) can only change while the property has no units and no tenancies.
 *  - "Open" tenancies are draft, awaiting_tenant_confirmation, active and disputed. A unit with an
 *    open tenancy cannot be deactivated, and a property with one cannot be transferred: tenancies
 *    are bound to the institution that created them (tenancies.landlord_institution_id), so moving
 *    the property would leave a live tenancy managed by an institution that no longer manages it.
 *  - Endorsement survives a management transfer: it concerns the stand, not the manager.
 *  - A landlord sees the names of other institutions in a property's management history only as
 *    their type (minimum necessary disclosure, §1.3.4); the administrator sees names.
 *
 * Chain mode (docs/CHAIN-ARCHITECTURE.md §2 C9, §7; off by default, and then nothing here changes): the
 * endorsement is the council's attestation, signed on chain by a council endorser's own wallet
 * (CouncilEndorsementService), so the administrator's endorse() is refused (audited, reason
 * chain_required) and the endorsement fields change only when ChainSyncService applies the confirmed
 * PropertyEndorsed anchor (applyChainEndorsement). Registration and edits still save in MySQL first; the
 * landlord then anchors or re-commits the content (PropertyChainService). Rejection stays with the
 * administrator: the chain has no rejection to sign.
 */
final class PropertyService
{
    public const PROPERTY_TYPES = ['residential', 'commercial'];
    public const OCCUPANCY_TYPES = ['single', 'multi'];
    public const UNIT_OCCUPANCY_TYPES = ['single', 'shared'];
    public const ENDORSEMENT_STATUSES = ['pending', 'endorsed', 'rejected'];

    /** Tenancy statuses that still bind a property or unit to the institution that created them. */
    public const OPEN_TENANCY_STATUSES = ['draft', 'awaiting_tenant_confirmation', 'active', 'disputed'];

    public const CHAIN_ENDORSEMENT_MESSAGE = 'With the blockchain layer on, a council endorser endorses properties on chain with their own '
        . 'wallet, so the endorsement cannot be recorded here. This property is awaiting council endorsement on chain.';

    private const RECENT_ACTIVITY_LIMIT = 8;

    public function __construct(
        private readonly PropertyRepository $properties,
        private readonly UnitRepository $units,
        private readonly PropertyGuard $guard,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
        private readonly CertificateService $certificates,
        private readonly ChainMode $chainMode,
    ) {
    }

    /**
     * Normalise a stand/cadastre number: trim, uppercase, collapse internal whitespace.
     * "  stand 4521   avondale " → "STAND 4521 AVONDALE".
     */
    public static function normaliseStandNumber(string $value): string
    {
        return mb_strtoupper(self::collapse($value), 'UTF-8');
    }

    /**
     * The landlord's own portfolio, one page at a time (audited as property.list).
     *
     * @param array{status?: string|null, q?: string|null} $filters
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, retrieved_at: string}
     */
    public function portfolio(AuthUser $user, array $filters, int $page, int $perPage): array
    {
        $institutionId = $this->ownInstitution($user);
        $this->guard->authorize($user, 'list', ['managed_by_institution_id' => $institutionId]);
        $status = $filters['status'] ?? null;
        $term = $filters['q'] ?? null;

        return $this->db->transaction(function () use ($institutionId, $status, $term, $page, $perPage): array {
            $total = $this->properties->countForInstitution($institutionId, $status, $term);
            $rows = $this->properties->forInstitution($institutionId, $status, $term, $perPage, ($page - 1) * $perPage);
            $this->audit->record(
                'property.list',
                'institution',
                $institutionId,
                queryDigest: $this->hasher->digest(['status' => $status, 'q' => $term]),
                context: ['scope' => 'landlord', 'page' => $page, 'results' => count($rows), 'total' => $total],
            );

            return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'retrieved_at' => $this->db->now()];
        });
    }

    /**
     * Register a property for the landlord's institution (FR3). It starts "pending" endorsement
     * and opens its first management-history period today.
     *
     * @param array{stand_number: string, address: string, city: string, locality?: string|null, ward?: string|null,
     *              property_type: string, occupancy_type: string} $data validated input
     * @return array{id: string, stand_number: string, created_at: string}
     * @throws ValidationException duplicate stand number (audited as a failed property.create)
     */
    public function register(AuthUser $user, array $data): array
    {
        $institutionId = $this->ownInstitution($user);
        $this->guard->authorize($user, 'create', ['managed_by_institution_id' => $institutionId]);
        $standNumber = self::normaliseStandNumber($data['stand_number']);
        $redirect = '/landlord/properties/new';

        return $this->commit(function () use ($user, $institutionId, $standNumber, $data, $redirect): array|ValidationException {
            if ($this->properties->standNumberExists($standNumber)) {
                return $this->refuse('property.create', null, 'duplicate_stand_number', 'stand_number', self::duplicateStandMessage(), $redirect, [
                    'institution_id' => $institutionId,
                ], $this->standDigest($standNumber));
            }
            $id = Uuid::v4();
            $city = self::collapse($data['city']);
            $area = AreaReference::forCity($city);
            $this->properties->insert([
                'id' => $id,
                'stand_number' => $standNumber,
                'address_encrypted' => $this->crypto->encrypt(self::collapse($data['address'])),
                'city' => $city,
                'locality' => isset($data['locality']) ? self::collapse($data['locality']) : null,
                'ward' => AreaReference::normaliseWard($data['ward'] ?? null),
                'district' => $area['district'],
                'province' => $area['province'],
                'property_type' => $data['property_type'],
                'occupancy_type' => $data['occupancy_type'],
                'endorsement_status' => 'pending',
                'managed_by_institution_id' => $institutionId,
                'created_by' => $user->id,
            ]);
            $this->properties->insertHistory([
                'id' => Uuid::v4(),
                'property_id' => $id,
                'institution_id' => $institutionId,
                'from_date' => $this->today(),
                'changed_by' => $user->id,
                'reason' => 'Registered on POTVMS',
            ]);
            $this->audit->record('property.create', 'property', $id, context: [
                'institution_id' => $institutionId,
                'property_type' => $data['property_type'],
                'occupancy_type' => $data['occupancy_type'],
                'endorsement_status' => 'pending',
            ]);

            return ['id' => $id, 'stand_number' => $standNumber, 'created_at' => $this->db->now()];
        }, 'stand_number', $redirect);
    }

    /**
     * Full detail of one property for its managing landlord (decrypted address, units,
     * management history, tenancy summary). Audited as property.view.
     *
     * @return array<string, mixed>
     */
    public function show(AuthUser $user, string $propertyId): array
    {
        return $this->detail($user, $propertyId, 'view', 'detail');
    }

    /**
     * The property as the edit form needs it (decrypted address and which fields are locked).
     * Showing the address is a data-returning request, so it is audited as property.view.
     *
     * @return array<string, mixed>
     */
    public function editForm(AuthUser $user, string $propertyId): array
    {
        return $this->db->transaction(function () use ($user, $propertyId): array {
            $property = $this->findOrFail($propertyId);
            $this->guard->authorize($user, 'update', $property);
            $address = $this->crypto->decrypt((string) $property['address_encrypted']);
            unset($property['address_encrypted']);
            $this->audit->record('property.view', 'property', $propertyId, context: ['section' => 'edit']);

            return [
                'property' => $property,
                'address' => $address,
                'stand_locked' => $property['endorsement_status'] === 'endorsed',
                'occupancy_locked' => $this->occupancyLocked($propertyId),
                'retrieved_at' => $this->db->now(),
            ];
        });
    }

    /**
     * Update a property's details (managing landlord only). See the class notes for which
     * fields lock and when an edit affects endorsement.
     *
     * @param array{stand_number?: string|null, address: string, city: string, locality?: string|null, ward?: string|null,
     *              property_type: string, occupancy_type?: string|null} $data validated input
     * @return array{stand_number: string, changed: list<string>, endorsement_status: string,
     *               resubmitted: bool, endorsement_reset: bool, certificates_revoked: int, updated_at: string}
     * @throws ValidationException when a locked field is changed or the stand number is taken
     */
    public function update(AuthUser $user, string $propertyId, array $data): array
    {
        $redirect = '/landlord/properties/' . $propertyId . '/edit';

        return $this->commit(function () use ($user, $propertyId, $data, $redirect): array|ValidationException {
            $property = $this->findForUpdateOrFail($propertyId);
            $this->guard->authorize($user, 'update', $property);

            $changes = [];
            $changed = [];
            $standNumber = (string) $property['stand_number'];
            if (($data['stand_number'] ?? null) !== null) {
                $requested = self::normaliseStandNumber((string) $data['stand_number']);
                if ($requested !== $standNumber) {
                    if ($property['endorsement_status'] === 'endorsed') {
                        return $this->refuse(
                            'property.update',
                            $propertyId,
                            'stand_number_locked',
                            'stand_number',
                            'The stand number of an endorsed property cannot be changed: the endorsement vouches for that stand.',
                            $redirect,
                        );
                    }
                    if ($this->properties->standNumberExists($requested, $propertyId)) {
                        return $this->refuse(
                            'property.update',
                            $propertyId,
                            'duplicate_stand_number',
                            'stand_number',
                            self::duplicateStandMessage(),
                            $redirect,
                            [],
                            $this->standDigest($requested),
                        );
                    }
                    $changes['stand_number'] = $standNumber = $requested;
                    $changed[] = 'stand_number';
                }
            }

            $occupancy = $data['occupancy_type'] ?? null;
            if ($occupancy !== null && $occupancy !== $property['occupancy_type']) {
                if ($this->occupancyLocked($propertyId)) {
                    return $this->refuse(
                        'property.update',
                        $propertyId,
                        'occupancy_locked',
                        'occupancy_type',
                        'Occupancy can only be changed while the property has no units and no tenancies.',
                        $redirect,
                    );
                }
                $changes['occupancy_type'] = $occupancy;
                $changed[] = 'occupancy_type';
            }

            $address = self::collapse($data['address']);
            if ($address !== $this->crypto->decrypt((string) $property['address_encrypted'])) {
                $changes['address_encrypted'] = $this->crypto->encrypt($address);
                $changed[] = 'address';
            }
            $plain = [
                'city' => self::collapse($data['city']),
                'locality' => isset($data['locality']) ? self::collapse($data['locality']) : null,
                'ward' => AreaReference::normaliseWard($data['ward'] ?? null),
                'property_type' => $data['property_type'],
            ];
            foreach ($plain as $column => $value) {
                if ($value !== $property[$column]) {
                    $changes[$column] = $value;
                    $changed[] = $column;
                }
            }

            if (in_array('city', $changed, true)) {
                // The district and province follow the city (analytics hierarchy; migration 191).
                $area = AreaReference::forCity($plain['city']);
                $changes['district'] = $area['district'];
                $changes['province'] = $area['province'];
            }

            $from = (string) $property['endorsement_status'];
            $resubmitted = $from === 'rejected';
            $reset = $from === 'endorsed' && array_intersect(['address', 'city'], $changed) !== [];
            if ($resubmitted || $reset) {
                $changes += ['endorsement_status' => 'pending', 'endorsed_by' => null, 'endorsed_at' => null];
                if ($reset) {
                    $changes['endorsement_note'] = null;
                }
            }
            if ($changes !== []) {
                $this->properties->update($propertyId, $changes);
            }
            $revoked = array_intersect(['address', 'city'], $changed) === []
                ? 0
                : $this->certificates->revokeForProperty($propertyId, 'Property address changed', $user->id);
            $to = $resubmitted || $reset ? 'pending' : $from;
            $this->audit->record('property.update', 'property', $propertyId, context: [
                'changed' => $changed,
                'endorsement_from' => $from,
                'endorsement_to' => $to,
                'resubmitted' => $resubmitted,
                'endorsement_reset' => $reset,
                'certificates_revoked' => $revoked,
            ]);

            return [
                'stand_number' => $standNumber,
                'changed' => $changed,
                'endorsement_status' => $to,
                'resubmitted' => $resubmitted,
                'endorsement_reset' => $reset,
                'certificates_revoked' => $revoked,
                'updated_at' => $this->db->now(),
            ];
        }, 'stand_number', $redirect);
    }

    /**
     * Units of a property for its managing landlord (audited as property.unit_list).
     *
     * @return array{property: array<string, mixed>, units: list<array<string, mixed>>, retrieved_at: string}
     */
    public function units(AuthUser $user, string $propertyId): array
    {
        return $this->db->transaction(function () use ($user, $propertyId): array {
            $property = $this->findOrFail($propertyId);
            $this->guard->authorize($user, 'manage_units', $property);
            unset($property['address_encrypted']);
            $units = $this->units->forProperty($propertyId, self::OPEN_TENANCY_STATUSES);
            $this->audit->record('property.unit_list', 'property', $propertyId, context: ['results' => count($units)]);

            return ['property' => $property, 'units' => $units, 'retrieved_at' => $this->db->now()];
        });
    }

    /**
     * Add a unit (flat, room, cottage) to a multi-occupancy property. Labels are unique per property.
     *
     * @param array{label: string, occupancy_type: string} $data validated input
     * @return array{id: string, label: string, stand_number: string, created_at: string}
     * @throws ValidationException single-occupancy property or duplicate label (audited)
     */
    public function addUnit(AuthUser $user, string $propertyId, array $data): array
    {
        $redirect = '/landlord/properties/' . $propertyId . '/units';

        return $this->commit(function () use ($user, $propertyId, $data, $redirect): array|ValidationException {
            $property = $this->findForUpdateOrFail($propertyId);
            $this->guard->authorize($user, 'manage_units', $property);
            if ($property['occupancy_type'] !== 'multi') {
                return $this->refuse(
                    'property.unit_create',
                    $propertyId,
                    'not_multi_occupancy',
                    'label',
                    'Units can only be added to a multi-occupancy property.',
                    $redirect,
                );
            }
            $label = self::collapse($data['label']);
            if ($this->units->labelExists($propertyId, $label)) {
                return $this->refuse(
                    'property.unit_create',
                    $propertyId,
                    'duplicate_unit_label',
                    'label',
                    'This property already has a unit with that label.',
                    $redirect,
                );
            }
            $id = Uuid::v4();
            $this->units->insert([
                'id' => $id,
                'property_id' => $propertyId,
                'label' => $label,
                'occupancy_type' => $data['occupancy_type'],
                'status' => 'active',
                'created_by' => $user->id,
            ]);
            $this->audit->record('property.unit_create', 'unit', $id, context: [
                'property_id' => $propertyId,
                'occupancy_type' => $data['occupancy_type'],
            ]);

            return ['id' => $id, 'label' => $label, 'stand_number' => (string) $property['stand_number'], 'created_at' => $this->db->now()];
        }, 'label', $redirect);
    }

    /**
     * Deactivate ("inactive") or reactivate ("active") a unit. A unit holding an open tenancy
     * cannot be deactivated.
     *
     * @return array{label: string, status: string, stand_number: string, changed_at: string}
     * @throws ValidationException same status, or open tenancies on the unit (audited)
     */
    public function setUnitStatus(AuthUser $user, string $propertyId, string $unitId, string $status): array
    {
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw new \InvalidArgumentException('Unit status must be active or inactive.');
        }
        $redirect = '/landlord/properties/' . $propertyId . '/units';

        return $this->commit(function () use ($user, $propertyId, $unitId, $status, $redirect): array|ValidationException {
            if (!Uuid::isValid($unitId) || !Uuid::isValid($propertyId)) {
                throw HttpException::notFound('Unit not found.');
            }
            $unit = $this->units->findForUpdate($unitId) ?? throw HttpException::notFound('Unit not found.');
            // Authorise against the unit's real property first, so another institution's unit is
            // a 403 whatever property ID the URL carries.
            $property = $this->findForUpdateOrFail((string) $unit['property_id']);
            $this->guard->authorize($user, 'manage_units', $property);
            if ($unit['property_id'] !== $propertyId) {
                throw HttpException::notFound('Unit not found.');
            }
            $from = (string) $unit['status'];
            if ($from === $status) {
                return $this->refuse(
                    'property.unit_status',
                    $unitId,
                    'status_unchanged',
                    'unit',
                    'This unit is already ' . $status . '.',
                    $redirect,
                    ['property_id' => $propertyId, 'status' => $from],
                    subjectType: 'unit',
                );
            }
            if ($status === 'inactive') {
                $open = $this->units->tenancyCount($unitId, self::OPEN_TENANCY_STATUSES);
                if ($open > 0) {
                    return $this->refuse(
                        'property.unit_status',
                        $unitId,
                        'open_tenancies',
                        'unit',
                        'This unit has an active or pending tenancy and cannot be deactivated until it ends.',
                        $redirect,
                        ['property_id' => $propertyId, 'open_tenancies' => $open],
                        subjectType: 'unit',
                    );
                }
            }
            $this->units->setStatus($unitId, $status);
            $this->audit->record('property.unit_status', 'unit', $unitId, context: [
                'property_id' => $propertyId,
                'from' => $from,
                'to' => $status,
            ]);

            return [
                'label' => (string) $unit['label'],
                'status' => $status,
                'stand_number' => (string) $property['stand_number'],
                'changed_at' => $this->db->now(),
            ];
        }, 'unit', $redirect);
    }

    /**
     * Landlord dashboard: portfolio and tenancy counts for the user's own institution and its
     * most recent tenancy activity (references, stand numbers and statuses only; no PII).
     *
     * @return array{properties: int, pending_endorsement: int, rejected: int, active_tenancies: int,
     *               awaiting_confirmation: int, disputed: int, recent: list<array<string, mixed>>, retrieved_at: string}
     */
    public function dashboard(AuthUser $user): array
    {
        $institutionId = $this->ownInstitution($user);
        $this->guard->authorize($user, 'list', ['managed_by_institution_id' => $institutionId]);

        return $this->db->transaction(function () use ($institutionId): array {
            $endorsement = $this->properties->endorsementCountsForInstitution($institutionId);
            $tenancies = $this->properties->institutionTenancyCounts($institutionId);
            $recent = $this->properties->recentTenancies($institutionId, self::RECENT_ACTIVITY_LIMIT);
            $this->audit->record('landlord.dashboard', 'institution', $institutionId, context: ['recent' => count($recent)]);

            return [
                'properties' => array_sum($endorsement),
                'pending_endorsement' => $endorsement['pending'] ?? 0,
                'rejected' => $endorsement['rejected'] ?? 0,
                'active_tenancies' => $tenancies['active'] ?? 0,
                'awaiting_confirmation' => $tenancies['awaiting_tenant_confirmation'] ?? 0,
                'disputed' => $tenancies['disputed'] ?? 0,
                'recent' => $recent,
                'retrieved_at' => $this->db->now(),
            ];
        });
    }

    /**
     * The platform-wide endorsement queue for the administrator: pending first, with filters.
     *
     * @param array{status?: string|null, city?: string|null, q?: string|null} $filters
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int,
     *               counts: array<string, int>, retrieved_at: string}
     */
    public function reviewQueue(AuthUser $user, array $filters, int $page, int $perPage): array
    {
        $this->guard->authorize($user, 'review', []);
        $status = $filters['status'] ?? null;
        $city = isset($filters['city']) ? self::collapse((string) $filters['city']) : null;
        $term = $filters['q'] ?? null;

        return $this->db->transaction(function () use ($status, $city, $term, $page, $perPage): array {
            $total = $this->properties->adminCount($status, $city, $term);
            $rows = $this->properties->adminSearch($status, $city, $term, $perPage, ($page - 1) * $perPage);
            $counts = $this->properties->endorsementCounts();
            $this->audit->record(
                'property.list',
                queryDigest: $this->hasher->digest(['status' => $status, 'city' => $city, 'q' => $term]),
                context: ['scope' => 'admin', 'page' => $page, 'results' => count($rows), 'total' => $total],
            );

            return [
                'rows' => $rows,
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'counts' => $counts,
                'retrieved_at' => $this->db->now(),
            ];
        });
    }

    /**
     * Full detail for the administrator's review screen, including the institutions the
     * property could be transferred to. Audited as property.view.
     *
     * @return array<string, mixed>
     */
    public function reviewDetail(AuthUser $user, string $propertyId): array
    {
        return $this->detail($user, $propertyId, 'review', 'review');
    }

    /**
     * Endorse a pending property (prototype stand-in for council endorsement, §5.3).
     *
     * @return array{stand_number: string, status: string, decided_at: string}
     * @throws ValidationException when the property is not pending (audited)
     */
    public function endorse(AuthUser $user, string $propertyId, ?string $note): array
    {
        return $this->decide($user, $propertyId, 'endorsed', $note);
    }

    /**
     * Reject a pending property with a note the landlord will see; the landlord can correct
     * and resubmit it.
     *
     * @return array{stand_number: string, status: string, decided_at: string}
     * @throws ValidationException when the property is not pending (audited)
     */
    public function reject(AuthUser $user, string $propertyId, string $note): array
    {
        return $this->decide($user, $propertyId, 'rejected', $note);
    }

    /**
     * Move management of a property to another landlord institution. The open history period
     * is closed today and a new one opened; history is never overwritten (§1.3.5).
     *
     * @param string $institutionCode the target institution's unique code (codes, not UUIDs, travel in forms)
     * @return array{stand_number: string, institution_name: string, transferred_at: string}
     * @throws ValidationException invalid target, same institution, or open tenancies (audited)
     */
    public function transfer(AuthUser $user, string $propertyId, string $institutionCode, string $reason): array
    {
        $redirect = '/admin/properties/' . $propertyId;

        return $this->commit(function () use ($user, $propertyId, $institutionCode, $reason, $redirect): array|ValidationException {
            $property = $this->findForUpdateOrFail($propertyId);
            $this->guard->authorize($user, 'transfer', $property);
            $current = (string) $property['managed_by_institution_id'];

            $target = $this->properties->findInstitutionByCode(mb_strtoupper(trim($institutionCode), 'UTF-8'));
            if (
                $target === null
                || $target['status'] !== 'active'
                || !in_array($target['type'], PropertyRepository::LANDLORD_INSTITUTION_TYPES, true)
            ) {
                return $this->refuse(
                    'property.transfer',
                    $propertyId,
                    'invalid_target',
                    'institution_code',
                    'Choose an active individual landlord or managing agency.',
                    $redirect,
                    ['from_institution_id' => $current, 'to_institution_id' => $target['id'] ?? null],
                );
            }
            $institutionId = (string) $target['id'];
            $context = ['from_institution_id' => $current, 'to_institution_id' => $institutionId];
            if ($institutionId === $current) {
                return $this->refuse(
                    'property.transfer',
                    $propertyId,
                    'same_institution',
                    'institution_code',
                    'The property is already managed by that institution.',
                    $redirect,
                    $context,
                );
            }
            $open = $this->properties->tenancyCount($propertyId, self::OPEN_TENANCY_STATUSES);
            if ($open > 0) {
                return $this->refuse(
                    'property.transfer',
                    $propertyId,
                    'open_tenancies',
                    'institution_code',
                    'Management cannot move while the property has open tenancies (' . $open . '). '
                        . 'Tenancies are bound to the institution that created them, so they must end first.',
                    $redirect,
                    $context + ['open_tenancies' => $open],
                );
            }

            $today = $this->today();
            $periods = $this->properties->openHistoryForUpdate($propertyId);
            foreach ($periods as $period) {
                $this->properties->closeHistory((string) $period['id'], max($today, (string) $period['from_date']));
            }
            $this->properties->insertHistory([
                'id' => Uuid::v4(),
                'property_id' => $propertyId,
                'institution_id' => $institutionId,
                'from_date' => $today,
                'changed_by' => $user->id,
                'reason' => self::collapse($reason),
            ]);
            $this->properties->update($propertyId, ['managed_by_institution_id' => $institutionId]);
            $this->audit->record('property.transfer', 'property', $propertyId, context: $context + ['closed_periods' => count($periods)]);

            return [
                'stand_number' => (string) $property['stand_number'],
                'institution_name' => (string) $target['name'],
                'transferred_at' => $this->db->now(),
            ];
        }, 'institution_code', $redirect);
    }

    /**
     * CONTRACT (the PropertyEndorsed chain effect, inside ChainSyncService's transaction): a council endorser's
     * endorsement is CONFIRMED on chain, so record it as endorse() would: pending → endorsed, endorsed_by the
     * endorser, endorsed_at now, audit property.endorse (via chain). The caller has checked that the stored row
     * still hashes to the commitment the council pinned.
     *
     * @return bool false when the property is already endorsed (idempotent: the demo seed re-enacts history)
     * @throws ValidationException when the property is no longer pending (the effect records a conflict)
     */
    public function applyChainEndorsement(AuthUser $endorser, string $propertyId, string $anchorId): bool
    {
        return $this->db->transaction(function () use ($endorser, $propertyId, $anchorId): bool {
            $property = $this->findForUpdateOrFail($propertyId);
            $this->guard->authorize($endorser, 'council_endorse', $property);
            $from = (string) $property['endorsement_status'];
            if ($from === 'endorsed') {
                return false;
            }
            if ($from !== 'pending') {
                throw ValidationException::withMessage('note', 'The property is no longer awaiting endorsement.');
            }
            $this->properties->update($propertyId, [
                'endorsement_status' => 'endorsed',
                'endorsement_note' => null,
                'endorsed_by' => $endorser->id,
                'endorsed_at' => $this->db->now(),
            ]);
            $this->audit->record('property.endorse', 'property', $propertyId, context: [
                'from' => $from,
                'to' => 'endorsed',
                'institution_id' => $property['managed_by_institution_id'],
                'note_given' => false,
                'via' => 'chain',
                'anchor_id' => $anchorId,
            ]);

            return true;
        });
    }

    /**
     * Shared by endorse() and reject(): only a pending property can be decided.
     *
     * @return array{stand_number: string, status: string, decided_at: string}
     */
    private function decide(AuthUser $user, string $propertyId, string $decision, ?string $note): array
    {
        $action = $decision === 'endorsed' ? 'property.endorse' : 'property.reject';
        $ability = $decision === 'endorsed' ? 'endorse' : 'reject';
        $redirect = '/admin/properties/' . $propertyId;

        return $this->commit(function () use ($user, $propertyId, $decision, $note, $action, $ability, $redirect): array|ValidationException {
            $property = $this->findForUpdateOrFail($propertyId);
            $this->guard->authorize($user, $ability, $property);
            $from = (string) $property['endorsement_status'];
            if ($from !== 'pending') {
                return $this->refuse(
                    $action,
                    $propertyId,
                    'not_pending',
                    'note',
                    'Only a property awaiting endorsement can be decided. This property is ' . $from . '.',
                    $redirect,
                    ['status' => $from],
                );
            }
            if ($decision === 'endorsed' && $this->chainMode->enabled()) {
                return $this->refuse($action, $propertyId, 'chain_required', 'note', self::CHAIN_ENDORSEMENT_MESSAGE, $redirect, ['status' => $from]);
            }
            $now = $this->db->now();
            $this->properties->update($propertyId, [
                'endorsement_status' => $decision,
                'endorsement_note' => $note !== null ? self::collapse($note) : null,
                'endorsed_by' => $user->id,
                'endorsed_at' => $now,
            ]);
            $this->audit->record($action, 'property', $propertyId, context: [
                'from' => $from,
                'to' => $decision,
                'institution_id' => $property['managed_by_institution_id'],
                'note_given' => $note !== null,
            ]);

            return ['stand_number' => (string) $property['stand_number'], 'status' => $decision, 'decided_at' => $now];
        }, 'note', $redirect);
    }

    /**
     * Detail view shared by the landlord and administrator screens.
     *
     * @return array<string, mixed>
     */
    private function detail(AuthUser $user, string $propertyId, string $ability, string $section): array
    {
        return $this->db->transaction(function () use ($user, $propertyId, $ability, $section): array {
            $property = $this->findOrFail($propertyId);
            $this->guard->authorize($user, $ability, $property);
            $address = $this->crypto->decrypt((string) $property['address_encrypted']);
            unset($property['address_encrypted']);

            $counts = $this->properties->tenancyStatusCounts($propertyId);
            $open = 0;
            foreach (self::OPEN_TENANCY_STATUSES as $status) {
                $open += $counts[$status] ?? 0;
            }
            $data = [
                'property' => $property,
                'address' => $address,
                'units' => $this->units->forProperty($propertyId, self::OPEN_TENANCY_STATUSES),
                'history' => $this->shapeHistory($user, $this->properties->history($propertyId)),
                'tenancy_counts' => $counts,
                'open_tenancies' => $open,
                'retrieved_at' => $this->db->now(),
            ];
            if ($ability === 'review') {
                $data['transfer_targets'] = array_values(array_filter(
                    $this->properties->landlordInstitutions(),
                    static fn (array $i): bool => $i['id'] !== $property['managed_by_institution_id'],
                ));
            }
            $this->audit->record('property.view', 'property', $propertyId, context: ['section' => $section]);

            return $data;
        });
    }

    /**
     * Landlords see other institutions in the history only by type; the administrator sees names.
     *
     * @param list<array<string, mixed>> $history
     * @return list<array<string, mixed>>
     */
    private function shapeHistory(AuthUser $user, array $history): array
    {
        return array_map(static function (array $row) use ($user): array {
            $own = $user->institutionId !== null && $row['institution_id'] === $user->institutionId;
            $row['is_current_user_institution'] = $own;
            if (!$user->isPlatformAdmin()) {
                $row['changed_by_name'] = null;
                if (!$own) {
                    $row['institution_name'] = null;
                }
            }
            unset($row['institution_id']);

            return $row;
        }, $history);
    }

    /**
     * Run a unit of work in a transaction. The callback returns a ValidationException to refuse
     * (its failed-audit entry commits); a unique-key race on the same column becomes a
     * validation error on $field.
     *
     * @template T
     * @param callable(): (T|ValidationException) $work
     * @return T
     */
    private function commit(callable $work, string $field, string $redirect): mixed
    {
        try {
            $result = $this->db->transaction($work);
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw ValidationException::withMessage($field, 'That value is already in use. Please choose another.', $redirect);
            }
            throw $e;
        }
        if ($result instanceof ValidationException) {
            throw $result;
        }

        return $result;
    }

    /**
     * Record a refused action (outcome "failed") and build the error to show the user.
     *
     * @param array<string, scalar|null> $context
     */
    private function refuse(
        string $action,
        ?string $subjectId,
        string $reason,
        string $field,
        string $message,
        string $redirect,
        array $context = [],
        ?string $digest = null,
        string $subjectType = 'property',
    ): ValidationException {
        $this->audit->record(
            $action,
            $subjectId !== null ? $subjectType : null,
            $subjectId,
            Audit::OUTCOME_FAILED,
            queryDigest: $digest,
            context: ['reason' => $reason] + $context,
        );

        return ValidationException::withMessage($field, $message, $redirect);
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(string $propertyId): array
    {
        if (!Uuid::isValid($propertyId)) {
            throw HttpException::notFound('Property not found.');
        }

        return $this->properties->find($propertyId) ?? throw HttpException::notFound('Property not found.');
    }

    /**
     * @return array<string, mixed>
     */
    private function findForUpdateOrFail(string $propertyId): array
    {
        if (!Uuid::isValid($propertyId)) {
            throw HttpException::notFound('Property not found.');
        }

        return $this->properties->findForUpdate($propertyId) ?? throw HttpException::notFound('Property not found.');
    }

    /**
     * The landlord's managing institution. Landlords always have one (chk_users_role_shape).
     */
    private function ownInstitution(AuthUser $user): string
    {
        if (!$user->isLandlord() || $user->institutionId === null) {
            throw HttpException::forbidden();
        }

        return $user->institutionId;
    }

    private function occupancyLocked(string $propertyId): bool
    {
        return $this->units->countForProperty($propertyId) > 0 || $this->properties->tenancyTotal($propertyId) > 0;
    }

    private function standDigest(string $standNumber): string
    {
        return $this->hasher->digest(['stand_number' => $standNumber]);
    }

    private function today(): string
    {
        return substr($this->db->now(), 0, 10);
    }

    private static function duplicateStandMessage(): string
    {
        return 'A property with this stand/cadastre number is already registered. Stand numbers are unique system-wide.';
    }

    private static function collapse(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }
}
