<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\InstitutionRepository;
use App\Repositories\UserRepository;
use App\Services\Guards\InstitutionGuard;

/**
 * Institution onboarding and lifecycle (FR2, §4.3, §5.2), platform administrators only.
 *
 * - Institutions are never self-registered. Landlord onboarding = create an
 *   individual_landlord or managing_agency institution, then attach landlord accounts.
 * - [Decision] Each type allows only the §4.3 access levels that make sense for it (see
 *   ACCESS_LEVELS_BY_TYPE): landlords have none, ZRP is investigative, audit bodies are
 *   oversight, receiving institutions are validity or confirmation.
 * - [Decision] A type or access-level change is refused while it would no longer fit an
 *   attached (not deactivated) account, e.g. turning a bank with verifiers into a ZRP unit.
 * - Suspension takes effect immediately: ActiveAccountMiddleware ends the session of every
 *   member on their next request, and sign-in is refused while suspended. A reason is mandatory
 *   for suspension and reactivation, and every change is audited with who and the reason's
 *   length and keyed digest (the text itself is kept in status_reason, not in the audit log).
 */
final class InstitutionService
{
    public const PER_PAGE = 25;

    public const TYPES = [
        'individual_landlord' => 'Individual landlord',
        'managing_agency' => 'Managing agency',
        'bank' => 'Bank',
        'zimra' => 'ZIMRA',
        'mno' => 'Mobile network operator',
        'school' => 'School',
        'council' => 'Council / local authority',
        'zrp' => 'Zimbabwe Republic Police',
        'audit_body' => 'Audit / oversight body',
        'government' => 'Government department',
        'other' => 'Other',
    ];

    public const ACCESS_LEVELS = [
        'none' => 'None (landlord / platform)',
        'validity' => 'Level 1 — Validity',
        'confirmation' => 'Level 2 — Confirmation',
        'investigative' => 'Level 3 — Investigative',
        'oversight' => 'Oversight',
    ];

    public const ACCESS_LEVELS_BY_TYPE = [
        'individual_landlord' => ['none'],
        'managing_agency' => ['none'],
        'bank' => ['validity', 'confirmation'],
        'zimra' => ['validity', 'confirmation'],
        'mno' => ['validity', 'confirmation'],
        'school' => ['validity', 'confirmation'],
        'council' => ['validity', 'confirmation'],
        'zrp' => ['investigative'],
        'audit_body' => ['oversight'],
        'government' => ['none', 'validity', 'confirmation', 'oversight'],
        'other' => ['none', 'validity', 'confirmation'],
    ];

    public const LANDLORD_TYPES = ['individual_landlord', 'managing_agency'];

    public function __construct(
        private readonly InstitutionRepository $institutions,
        private readonly UserRepository $users,
        private readonly InstitutionGuard $guard,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Hasher $hasher,
    ) {
    }

    /**
     * Whether an account's role shape fits an institution of this type and access level.
     *
     * landlord → a landlord institution; institution.verifier → validity/confirmation;
     * institution.officer/supervisor → investigative; institution.auditor → oversight; institution.endorser → a council.
     */
    public static function roleFits(string $role, ?string $institutionRole, string $type, string $accessLevel): bool
    {
        if ($role === AuthUser::ROLE_LANDLORD) {
            return in_array($type, self::LANDLORD_TYPES, true);
        }
        if ($role !== AuthUser::ROLE_INSTITUTION || in_array($type, self::LANDLORD_TYPES, true)) {
            return false;
        }

        return match ($institutionRole) {
            AuthUser::INSTITUTION_VERIFIER => in_array($accessLevel, ['validity', 'confirmation'], true),
            AuthUser::INSTITUTION_OFFICER, AuthUser::INSTITUTION_SUPERVISOR => $accessLevel === 'investigative',
            AuthUser::INSTITUTION_AUDITOR => $accessLevel === 'oversight',
            // A council's staff member who endorses properties on chain (CHAIN-ARCHITECTURE.md §2 C9, §18).
            AuthUser::INSTITUTION_ENDORSER => $type === 'council',
            default => false,
        };
    }

    /**
     * Filtered, paginated institution list. Audited as institution.list.
     *
     * @param array{type?: string|null, status?: string|null, term?: string|null} $filters
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function list(AuthUser $admin, array $filters, int $page): array
    {
        $this->guard->authorize($admin, 'view', []);
        $page = max(1, $page);

        return $this->db->transaction(function () use ($filters, $page): array {
            $total = $this->institutions->count($filters);
            $rows = $this->institutions->search($filters, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
            $this->audit->record(
                'institution.list',
                queryDigest: $this->hasher->digest($filters),
                context: ['results' => count($rows), 'page' => $page],
            );

            return ['rows' => $rows, 'total' => $total, 'page' => $page, 'perPage' => self::PER_PAGE];
        });
    }

    /**
     * One institution with its members and managed-property count. Audited as institution.view.
     *
     * @return array{institution: array<string, mixed>, members: list<array<string, mixed>>, properties: int}
     */
    public function show(AuthUser $user, string $id): array
    {
        $institution = $this->institutions->find($id) ?? throw HttpException::notFound();
        $this->guard->authorize($user, 'view', $institution);

        return $this->db->transaction(function () use ($institution, $id): array {
            $members = $this->users->forInstitution($id);
            $properties = $this->institutions->managedPropertyCount($id);
            $this->audit->record('institution.view', 'institution', $id, context: ['members' => count($members)]);

            return ['institution' => $institution, 'members' => $members, 'properties' => $properties];
        });
    }

    /**
     * The record for the edit form (guarded; not a disclosure beyond the list, so not audited twice).
     *
     * @return array<string, mixed>
     */
    public function forEdit(AuthUser $admin, string $id): array
    {
        $institution = $this->institutions->find($id) ?? throw HttpException::notFound();
        $this->guard->authorize($admin, 'update', $institution);

        return $this->db->transaction(function () use ($institution, $id): array {
            $this->audit->record('institution.view', 'institution', $id, context: ['for' => 'edit']);

            return $institution;
        });
    }

    /**
     * Onboard an institution. Audited as institution.create.
     *
     * @param array{name: string, code: string, type: string, access_level: string, contact_email: string|null, contact_phone: string|null,
     *     jurisdiction_city?: string|null} $data
     * @return array<string, mixed> the new row
     */
    public function create(AuthUser $admin, array $data): array
    {
        $this->guard->authorize($admin, 'create', []);
        $data['code'] = strtoupper($data['code']);
        $this->assertLevelFitsType($data['type'], $data['access_level'], '/admin/institutions/new');

        return $this->db->transaction(function () use ($admin, $data): array {
            if ($this->institutions->codeExists($data['code'])) {
                throw ValidationException::withMessage('code', 'Another institution already uses this code.', '/admin/institutions/new');
            }
            $id = Uuid::v4();
            $this->institutions->insert([
                'id' => $id,
                'name' => $data['name'],
                'code' => $data['code'],
                'type' => $data['type'],
                'access_level' => $data['access_level'],
                'status' => 'active',
                'contact_email' => $data['contact_email'],
                'contact_phone' => $data['contact_phone'],
                'jurisdiction_city' => $data['jurisdiction_city'] ?? null,
                'created_by' => $admin->id,
            ]);
            $this->audit->record(
                'institution.create',
                'institution',
                $id,
                context: ['code' => $data['code'], 'type' => $data['type'], 'access_level' => $data['access_level']],
            );

            return $this->institutions->find($id) ?? [];
        });
    }

    /**
     * Edit name, code, type, access level and contacts. Audited as institution.update with the
     * names of the changed fields and old/new type and access level.
     *
     * @param array{name: string, code: string, type: string, access_level: string, contact_email: string|null, contact_phone: string|null,
     *     jurisdiction_city?: string|null} $data
     */
    public function update(AuthUser $admin, string $id, array $data): void
    {
        $current = $this->institutions->find($id) ?? throw HttpException::notFound();
        $this->guard->authorize($admin, 'update', $current);
        $back = '/admin/institutions/' . $id . '/edit';
        $data['code'] = strtoupper($data['code']);
        $this->assertLevelFitsType($data['type'], $data['access_level'], $back);

        $this->db->transaction(function () use ($id, $data, $back): void {
            $current = $this->institutions->findForUpdate($id) ?? throw HttpException::notFound();
            if ($this->institutions->codeExists($data['code'], $id)) {
                throw ValidationException::withMessage('code', 'Another institution already uses this code.', $back);
            }
            if ($data['type'] !== $current['type'] || $data['access_level'] !== $current['access_level']) {
                foreach ($this->institutions->memberRoles($id) as $member) {
                    if (!self::roleFits((string) $member['role'], $member['institution_role'], $data['type'], $data['access_level'])) {
                        $roleKey = $member['role'] . ($member['institution_role'] !== null ? ' ' . $member['institution_role'] : '');
                        throw ValidationException::withMessage(
                            'type',
                            "This type or access level no longer fits the institution's {$roleKey} account(s). "
                            . 'Change or deactivate those accounts first.',
                            $back,
                        );
                    }
                }
            }
            $changes = [];
            $data['jurisdiction_city'] ??= null;
            foreach (['name', 'code', 'type', 'access_level', 'contact_email', 'contact_phone', 'jurisdiction_city'] as $column) {
                if ($data[$column] !== $current[$column]) {
                    $changes[$column] = $data[$column];
                }
            }
            if ($changes === []) {
                return;
            }
            $this->institutions->update($id, $changes);
            $this->audit->record('institution.update', 'institution', $id, context: [
                'changed' => array_keys($changes),
                'type' => [$current['type'], $data['type']],
                'access_level' => [$current['access_level'], $data['access_level']],
            ]);
        });
    }

    /**
     * Suspend an institution (its users are blocked immediately). Reason is mandatory.
     */
    public function suspend(AuthUser $admin, string $id, string $reason): void
    {
        $this->changeStatus($admin, $id, 'suspended', 'suspend', $reason);
    }

    /**
     * Reactivate a suspended institution. Reason is mandatory.
     */
    public function reactivate(AuthUser $admin, string $id, string $reason): void
    {
        $this->changeStatus($admin, $id, 'active', 'reactivate', $reason);
    }

    private function changeStatus(AuthUser $admin, string $id, string $to, string $ability, string $reason): void
    {
        $institution = $this->institutions->find($id) ?? throw HttpException::notFound();
        $this->guard->authorize($admin, $ability, $institution);

        $this->db->transaction(function () use ($id, $to, $ability, $reason): void {
            $current = $this->institutions->findForUpdate($id) ?? throw HttpException::notFound();
            if ($current['status'] === $to) {
                throw ValidationException::withMessage(
                    'reason',
                    $to === 'active' ? 'This institution is already active.' : 'This institution is already suspended.',
                    '/admin/institutions/' . $id,
                );
            }
            $reason = mb_substr($reason, 0, 255);
            $this->institutions->update($id, ['status' => $to, 'status_reason' => $reason]);
            // The reason is free text: it stays in institutions.status_reason; the append-only
            // audit log gets only its length and keyed digest.
            $this->audit->record('institution.' . $ability, 'institution', $id, context: [
                'from' => $current['status'],
                'to' => $to,
                'reason_length' => mb_strlen($reason),
                'reason_digest' => $this->hasher->digest(['reason' => $reason]),
                'members' => count($this->users->forInstitution($id)),
            ]);
        });
    }

    private function assertLevelFitsType(string $type, string $accessLevel, string $back): void
    {
        if (!in_array($accessLevel, self::ACCESS_LEVELS_BY_TYPE[$type] ?? [], true)) {
            $allowed = array_map(static fn (string $l): string => self::ACCESS_LEVELS[$l], self::ACCESS_LEVELS_BY_TYPE[$type] ?? []);
            throw ValidationException::withMessage(
                'access_level',
                'A ' . (self::TYPES[$type] ?? $type) . ' institution may only have access level: ' . implode(', ', $allowed) . '.',
                $back,
            );
        }
    }
}
