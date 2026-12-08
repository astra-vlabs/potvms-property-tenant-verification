<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Config;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\Password;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\EmailVerificationRepository;
use App\Repositories\InstitutionRepository;
use App\Repositories\MfaRepository;
use App\Repositories\PasswordResetRepository;
use App\Repositories\UserRepository;
use App\Services\Guards\AccountGuard;
use App\Services\Guards\InstitutionGuard;
use App\Services\Guards\MfaGuard;

/**
 * Account management by the platform administrator (FR2, §4.2, §5.2).
 *
 * - Accounts are created for an institution (landlord, or verifier/officer/supervisor/auditor)
 *   or as platform administrators. [Decision] Tenants are never created here: they
 *   self-register so that the identity data comes from the person it describes.
 * - The role must fit the institution (InstitutionService::roleFits). [Decision] An
 *   individual_landlord institution has at most one landlord account (§5.3: an individual
 *   landlord is a one-person institution); new accounts need an active institution.
 * - Credentials: an initial password shown once (must_change_password is set) or a reset
 *   link shown once. Neither is stored in clear anywhere.
 * - Suspend / deactivate / reactivate need a reason, take effect immediately and end every
 *   session (session_version bump). An administrator cannot change their own status.
 *   Reactivate never activates a self-registration whose email address was never confirmed:
 *   only the registrant's own verification link does that (RegistrationService).
 * - [Decision] Changing an institution role is a privilege change, so it also ends sessions.
 * - Access review: accounts flagged by FlagInactiveAccountsJob are confirmed (flag cleared)
 *   or suspended/deactivated from the account page.
 * - Two-step sign-in (§5.1 MFA): an administrator can reset another account's second factor
 *   (lost phone and recovery codes). The secret and recovery codes are removed, sessions end
 *   and the account sets up a new authenticator at its next sign-in. Never one's own.
 * - Every change is audited with who (the actor) and the length and keyed digest of the
 *   reason (the free text itself stays out of the audit log) — never tenant PII.
 * - Separation of duties (§4.2): nothing here creates or edits tenancies.
 */
final class UserAdminService
{
    public const PER_PAGE = 25;

    public const CREATABLE_ROLES = [
        'landlord' => 'Landlord / managing agent',
        'institution.verifier' => 'Institution verifier',
        'institution.officer' => 'ZRP officer',
        'institution.supervisor' => 'ZRP supervisor',
        'institution.auditor' => 'Auditor',
        // A council institution's endorser, who endorses properties on chain with the council's wallet (§2 C9, §18).
        'institution.endorser' => 'Council endorser',
        'platform_admin' => 'Platform administrator',
    ];

    public const INSTITUTION_ROLES = ['verifier', 'officer', 'supervisor', 'auditor', 'endorser'];

    /** Status transitions: action => [allowed from-statuses, to-status, audit action]. */
    public const TRANSITIONS = [
        'suspend' => [['active', 'pending'], 'suspended', 'account.suspend'],
        'deactivate' => [['active', 'pending', 'suspended'], 'deactivated', 'account.deactivate'],
        'reactivate' => [['suspended', 'deactivated', 'pending'], 'active', 'account.reactivate'],
    ];

    public function __construct(
        private readonly UserRepository $users,
        private readonly InstitutionRepository $institutions,
        private readonly PasswordResetRepository $resets,
        private readonly RecoveryService $recovery,
        private readonly AccountGuard $guard,
        private readonly InstitutionGuard $institutionGuard,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Hasher $hasher,
        private readonly MfaRepository $mfa,
        private readonly MfaGuard $mfaGuard,
        private readonly Mailer $mailer,
        private readonly Config $config,
        private readonly EmailVerificationRepository $verifications,
    ) {
    }

    /**
     * Filtered, paginated account list. Audited as account.list (the search is digested).
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function list(AuthUser $admin, ?string $role, ?string $status, ?string $term, int $page): array
    {
        $this->guard->authorize($admin, 'view', []);
        $page = max(1, $page);

        return $this->db->transaction(function () use ($role, $status, $term, $page): array {
            $total = $this->users->count($role, $status, $term);
            $rows = $this->users->search($role, $status, $term, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
            $this->audit->record(
                'account.list',
                queryDigest: $this->hasher->digest(['role' => $role, 'status' => $status, 'term' => $term]),
                context: ['results' => count($rows), 'page' => $page],
            );

            return ['rows' => $rows, 'total' => $total, 'page' => $page, 'perPage' => self::PER_PAGE];
        });
    }

    /**
     * One account's administrative details, with its two-step sign-in status (mfa_enabled_at,
     * mfa_recovery_codes_left, mfa_required; never the secret). Audited as account.view.
     *
     * @return array<string, mixed>
     */
    public function show(AuthUser $admin, string $id): array
    {
        $account = $this->users->findDetailed($id) ?? throw HttpException::notFound();
        $this->guard->authorize($admin, 'view', $account);

        return $this->db->transaction(function () use ($account, $id): array {
            $state = $this->mfa->state($id);
            $enrolled = $state !== null && $state['mfa_secret_encrypted'] !== null;
            $roleKey = $account['role'] === AuthUser::ROLE_INSTITUTION
                ? AuthUser::ROLE_INSTITUTION . '.' . (string) $account['institution_role']
                : (string) $account['role'];
            $account['mfa_enabled_at'] = $enrolled ? $state['mfa_enabled_at'] : null;
            $account['mfa_recovery_codes_left'] = $enrolled ? $this->mfa->countUnusedRecoveryCodes($id) : 0;
            $account['mfa_required'] = in_array($roleKey, (array) $this->config->get('mfa.required_roles', []), true);
            $this->audit->record('account.view', 'user', $id);

            return $account;
        });
    }

    /**
     * Active institutions for the "new account" form. Audited as institution.list.
     *
     * @return list<array<string, mixed>>
     */
    public function institutionOptions(AuthUser $admin): array
    {
        $this->guard->authorize($admin, 'create', []);

        return $this->db->transaction(function (): array {
            $rows = $this->institutions->activeForSelect();
            $this->audit->record('institution.list', context: ['for' => 'account_form', 'results' => count($rows)]);

            return $rows;
        });
    }

    /**
     * Create an account and its first credential (shown once). Audited as account.create (and
     * account.reset_link_issued when a link is chosen).
     *
     * @param array{display_name: string, identifier: string, role_key: string, institution_code: string|null,
     *              registry_number: string|null, delivery: string} $data
     * @return array{id: string, display_name: string, identifier: string, role_key: string, institution: string|null,
     *               password: string|null, link: array{url: string, expires_at: string}|null, created_at: string}
     */
    public function create(AuthUser $admin, array $data): array
    {
        $this->guard->authorize($admin, 'create', []);
        $back = '/admin/users/new';
        if (!isset(self::CREATABLE_ROLES[$data['role_key']])) {
            throw ValidationException::withMessage('role_key', 'Choose a role for the account.', $back);
        }
        [$role, $institutionRole] = array_pad(explode('.', $data['role_key'], 2), 2, null);
        $identifier = RegistrationService::normaliseIdentifier($data['identifier']);
        if ($identifier === null) {
            throw ValidationException::withMessage('identifier', 'Enter a valid email address or phone number.', $back);
        }
        $registry = $data['registry_number'] !== null ? strtoupper($data['registry_number']) : null;

        $institution = null;
        if ($role !== AuthUser::ROLE_PLATFORM_ADMIN) {
            $institution = $data['institution_code'] !== null ? $this->institutions->findByCode($data['institution_code']) : null;
            if ($institution === null) {
                throw ValidationException::withMessage('institution_code', 'Choose the institution this account acts for.', $back);
            }
            $this->institutionGuard->authorize($admin, 'manage_users', $institution);
            if ($institution['status'] !== 'active') {
                throw ValidationException::withMessage('institution_code', 'This institution is suspended. Reactivate it first.', $back);
            }
            if (!InstitutionService::roleFits($role, $institutionRole, (string) $institution['type'], (string) $institution['access_level'])) {
                throw ValidationException::withMessage(
                    'role_key',
                    'This role does not fit a ' . (InstitutionService::TYPES[$institution['type']] ?? $institution['type'])
                    . ' institution with access level "' . $institution['access_level'] . '".',
                    $back,
                );
            }
        }

        return $this->db->transaction(function () use ($admin, $data, $role, $institutionRole, $identifier, $registry, $institution, $back): array {
            if ($this->users->identifierExists($identifier)) {
                throw ValidationException::withMessage('identifier', 'Another account already uses this email or phone number.', $back);
            }
            if ($registry !== null && $this->users->registryNumberExists($registry)) {
                throw ValidationException::withMessage('registry_number', 'Another account already uses this registry number.', $back);
            }
            if (
                $institution !== null && $institution['type'] === 'individual_landlord'
                && $this->institutions->landlordCount((string) $institution['id']) > 0
            ) {
                throw ValidationException::withMessage(
                    'institution_code',
                    'An individual landlord institution has one landlord account. Create a managing agency for several users.',
                    $back,
                );
            }

            $password = $data['delivery'] === 'password' ? self::generatePassword() : null;
            $id = Uuid::v4();
            $this->users->insert([
                'id' => $id,
                'identifier' => $identifier,
                'registry_number' => $registry,
                'display_name' => $data['display_name'],
                // With a reset link, the account starts with an unusable random password.
                'password_hash' => Password::hash($password ?? Hasher::randomToken()),
                'role' => $role,
                'institution_id' => $institution['id'] ?? null,
                'institution_role' => $institutionRole,
                'status' => 'active',
                'must_change_password' => $password !== null ? 1 : 0,
                'password_changed_at' => $this->db->now(),
                'created_by' => $admin->id,
            ]);
            $this->audit->record('account.create', 'user', $id, context: [
                'role' => $data['role_key'],
                'institution_id' => $institution['id'] ?? null,
                'delivery' => $data['delivery'],
            ]);
            $link = $data['delivery'] === 'reset_link'
                ? $this->recovery->issueByAdmin($admin, $id, 'New account')
                : null;

            return [
                'id' => $id,
                'display_name' => $data['display_name'],
                'identifier' => $identifier,
                'role_key' => $data['role_key'],
                'institution' => $institution['name'] ?? null,
                'password' => $password,
                'link' => $link !== null ? ['url' => $link['url'], 'expires_at' => $link['expires_at']] : null,
                'created_at' => $this->db->now(),
            ];
        });
    }

    /**
     * Change an institution user's role within their institution. Audited as account.role_change.
     */
    public function changeInstitutionRole(AuthUser $admin, string $id, string $newRole, string $reason): void
    {
        $account = $this->users->findDetailed($id) ?? throw HttpException::notFound();
        $this->guard->authorize($admin, 'change_role', $account);
        $back = '/admin/users/' . $id;

        $this->db->transaction(function () use ($id, $newRole, $reason, $back): void {
            $account = $this->users->findForUpdate($id) ?? throw HttpException::notFound();
            if ($account['role'] !== AuthUser::ROLE_INSTITUTION) {
                throw ValidationException::withMessage('institution_role', 'Only institution accounts have an institution role.', $back);
            }
            if ($account['institution_role'] === $newRole) {
                throw ValidationException::withMessage('institution_role', 'The account already has this role.', $back);
            }
            $fits = InstitutionService::roleFits(
                AuthUser::ROLE_INSTITUTION,
                $newRole,
                (string) $account['institution_type'],
                (string) $account['access_level'],
            );
            if (!$fits) {
                throw ValidationException::withMessage(
                    'institution_role',
                    'This role does not fit the account\'s institution (access level "' . $account['access_level'] . '").',
                    $back,
                );
            }
            $this->users->setInstitutionRole($id, $newRole);
            $this->users->bumpSessionVersion($id);
            $this->audit->record('account.role_change', 'user', $id, context: [
                'from' => $account['institution_role'],
                'to' => $newRole,
            ] + $this->reasonContext($reason));
        });
    }

    /**
     * Suspend, deactivate or reactivate an account. Reason mandatory; sessions end at once.
     */
    public function changeStatus(AuthUser $admin, string $id, string $action, string $reason): void
    {
        if (!isset(self::TRANSITIONS[$action])) {
            throw HttpException::notFound();
        }
        $account = $this->users->findDetailed($id) ?? throw HttpException::notFound();
        $this->guard->authorize($admin, 'change_status', $account);
        [$from, $to, $auditAction] = self::TRANSITIONS[$action];
        $back = '/admin/users/' . $id;

        $this->db->transaction(function () use ($id, $from, $to, $auditAction, $reason, $back, $action): void {
            $account = $this->users->findForUpdate($id) ?? throw HttpException::notFound();
            if (!in_array($account['status'], $from, true)) {
                throw ValidationException::withMessage(
                    'reason',
                    'An account that is ' . (string) $account['status'] . ' cannot be '
                    . ['suspend' => 'suspended', 'deactivate' => 'deactivated', 'reactivate' => 'reactivated'][$action] . '.',
                    $back,
                );
            }
            if ($action === 'reactivate' && $this->isUnverifiedSelfRegistration($account)) {
                throw ValidationException::withMessage(
                    'reason',
                    'This self-registration has not confirmed its email address, so it cannot be activated here: it becomes '
                    . 'active only when the registrant follows the link emailed to them (they can ask for a new link).',
                    $back,
                );
            }
            if (
                $to === 'active' && $account['role'] === AuthUser::ROLE_LANDLORD && $account['institution_type'] === 'individual_landlord'
                && $this->institutions->landlordCount((string) $account['institution_id'], $id) > 0
            ) {
                throw ValidationException::withMessage(
                    'reason',
                    'This individual landlord institution already has an active landlord account.',
                    $back,
                );
            }
            $reason = mb_substr($reason, 0, 255);
            $this->users->setStatus($id, $to, $reason);
            $this->users->bumpSessionVersion($id);
            $closed = $to !== 'active' ? $this->resets->closeOutstanding($id) : 0;
            $this->audit->record($auditAction, 'user', $id, context: [
                'from' => $account['status'],
                'to' => $to,
                'reset_links_closed' => $closed,
            ] + $this->reasonContext($reason));
        });
    }

    /**
     * Accounts flagged for the periodic access review. Audited as account.review_list.
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function reviewQueue(AuthUser $admin, int $page): array
    {
        $this->guard->authorize($admin, 'view', []);
        $page = max(1, $page);

        return $this->db->transaction(function () use ($page): array {
            $total = $this->users->countFlagged();
            $rows = $this->users->flaggedForReview(self::PER_PAGE, ($page - 1) * self::PER_PAGE);
            $this->audit->record('account.review_list', context: ['results' => count($rows), 'page' => $page]);

            return ['rows' => $rows, 'total' => $total, 'page' => $page, 'perPage' => self::PER_PAGE];
        });
    }

    /**
     * Confirm a flagged account is still needed (clears the flag). Audited as account.access_confirmed.
     */
    public function confirmAccess(AuthUser $admin, string $id, string $reason): void
    {
        $account = $this->users->findDetailed($id) ?? throw HttpException::notFound();
        $this->guard->authorize($admin, 'confirm_access', $account);

        $this->db->transaction(function () use ($id, $reason): void {
            $account = $this->users->findForUpdate($id) ?? throw HttpException::notFound();
            if ($account['review_flagged_at'] === null) {
                throw ValidationException::withMessage('reason', 'This account is not flagged for review.', '/admin/users/review');
            }
            $this->users->clearReviewFlag($id);
            $this->audit->record('account.access_confirmed', 'user', $id, context: [
                'flagged_at' => $account['review_flagged_at'],
            ] + $this->reasonContext($reason));
        });
    }

    /**
     * Reset another account's second factor: remove the TOTP secret and every recovery code,
     * end its sessions (session_version bump) and send it a security notice. It sets up a new
     * authenticator at its next sign-in. Audited as account.mfa_reset (reason length/digest only).
     */
    public function resetMfa(AuthUser $admin, string $id, string $reason): void
    {
        $account = $this->users->findDetailed($id) ?? throw HttpException::notFound();
        $this->mfaGuard->authorize($admin, 'reset', $account);
        $back = '/admin/users/' . $id;

        $this->db->transaction(function () use ($id, $reason, $back): void {
            $this->users->findForUpdate($id) ?? throw HttpException::notFound();
            $state = $this->mfa->stateForUpdate($id);
            $codesLeft = $this->mfa->countUnusedRecoveryCodes($id);
            if (($state['mfa_secret_encrypted'] ?? null) === null && $codesLeft === 0) {
                throw ValidationException::withMessage(
                    'reason',
                    'This account has not set up two-step sign-in, so there is nothing to reset.',
                    $back,
                );
            }
            $removed = $this->mfa->deleteRecoveryCodes($id);
            $this->mfa->disable($id);
            $this->users->bumpSessionVersion($id);
            $this->audit->record('account.mfa_reset', 'user', $id, context: [
                'had_secret' => ($state['mfa_secret_encrypted'] ?? null) !== null,
                'recovery_codes_removed' => $removed,
            ] + $this->reasonContext($reason));
        });

        $this->mailer->sendTemplate(
            (string) $account['identifier'],
            'Two-step sign-in was reset on your POTVMS account',
            'Your two-step sign-in was reset',
            [
                'A platform administrator reset the two-step sign-in on your POTVMS account. Your authenticator app entry '
                    . 'and your recovery codes no longer work, and any open sessions have been ended.',
                'The next time you sign in you will be asked to link an authenticator app again.',
                'If you did not ask for this, contact your administrator straight away.',
            ],
            rtrim((string) $this->config->get('app.url', ''), '/') . '/login',
            'Sign in',
        );
    }

    /**
     * Audit context for an administrator's free-text reason: its length and keyed digest, never
     * the text (house rule: no free text in audit context, which oversight auditors read and
     * which can never be corrected). Status reasons stay readable in users.status_reason.
     *
     * @return array{reason_length: int, reason_digest: string}
     */
    private function reasonContext(string $reason): array
    {
        return ['reason_length' => mb_strlen($reason), 'reason_digest' => $this->hasher->digest(['reason' => $reason])];
    }

    /**
     * Whether an account is a self-registration whose email address was never confirmed: not
     * created by an administrator, no email_verified_at, and either still 'pending' or issued a
     * verification link at some point (so a suspended or deactivated unconfirmed registration
     * counts too, while tenants registered before email verification existed do not).
     * Reactivating one would skip the email check and put an unconfirmed registration — maybe
     * one with an open identity conflict — into the identity review queue.
     *
     * @param array<string, mixed> $account users row
     */
    private function isUnverifiedSelfRegistration(array $account): bool
    {
        if ($account['created_by'] !== null || $account['email_verified_at'] !== null) {
            return false;
        }

        return $account['status'] === 'pending' || $this->verifications->everIssuedFor((string) $account['id']);
    }

    /**
     * Initial password shown once: three groups of four unambiguous characters, e.g.
     * "K7QX-M4TA-9PZR", which always satisfies Password::policyErrors().
     */
    public static function generatePassword(): string
    {
        do {
            $password = Hasher::randomCode(4) . '-' . Hasher::randomCode(4) . '-' . Hasher::randomCode(4);
        } while (Password::policyErrors($password) !== []);

        return $password;
    }
}
