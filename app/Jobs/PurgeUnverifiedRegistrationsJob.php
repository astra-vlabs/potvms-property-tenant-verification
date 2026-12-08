<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Core\Database;
use App\Core\Logger;
use App\Repositories\EmailVerificationRepository;
use App\Repositories\TenantProfileRepository;
use App\Repositories\UserRepository;
use App\Services\Audit;
use App\Services\RegistrationService;
use App\Services\Settings;

/**
 * Delete tenant self-registrations that were never verified (FR2, §5.2, §9.3 data
 * minimisation): accounts with status 'pending' and no email_verified_at, not created by an
 * administrator, older than Settings::int('registration_verify_hours') and holding no link
 * that can still be followed. Their verification links, identity profile (encrypted name and
 * identity number) and account row are deleted, so the email address and identity number can
 * be registered again. Each deletion is audited as tenant.registration_expired (IDs only).
 *
 * Registrations with an identity conflict (RegistrationService case b: the number is kept as
 * a claim) are purged exactly like the others. When the purged registration was the HOLDER of
 * a number that later registrations claim, those claims keep identity_conflict_profile_id
 * (there is no foreign key) and simply stop being blocked: the administrator's review page
 * says the holder registration no longer exists and can resolve the claim for the registrant.
 *
 * Such an account never signed in, so nothing should reference it. If anything does (e.g. a
 * document, or a tenancy a landlord attached by TVMS reference), the account is skipped and
 * logged for the administrator instead: every delete runs in its own transaction and the
 * database's foreign keys refuse a referenced row.
 */
final class PurgeUnverifiedRegistrationsJob implements Job
{
    /** Registrations handled per run (the scheduler runs again 15 minutes later). */
    private const BATCH = 500;

    private const PURGED = 'purged';
    private const SKIPPED = 'skipped';
    private const CHANGED = 'changed';

    public function __construct(
        private readonly EmailVerificationRepository $verifications,
        private readonly UserRepository $users,
        private readonly TenantProfileRepository $profiles,
        private readonly Settings $settings,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Logger $logger,
    ) {
    }

    /**
     * CLI name used by bin/cron.php.
     */
    public function name(): string
    {
        return 'purge-unverified-registrations';
    }

    /**
     * One-line description for `php bin/cron.php --list`.
     */
    public function description(): string
    {
        return 'Delete tenant self-registrations whose email was never verified within the verification window';
    }

    /**
     * Purge every expired unverified registration; one transaction and audit entry per account.
     */
    public function run(): string
    {
        $hours = $this->settings->int('registration_verify_hours');
        $counts = [self::PURGED => 0, self::SKIPPED => 0, self::CHANGED => 0];

        foreach ($this->verifications->expiredUnverifiedRegistrations($hours, self::BATCH) as $candidate) {
            $userId = (string) $candidate['user_id'];
            $profileId = $candidate['tenant_profile_id'] !== null ? (string) $candidate['tenant_profile_id'] : null;
            try {
                $result = $this->db->transaction(fn (): string => $this->purge($userId, $profileId, $hours));
            } catch (\PDOException $e) {
                // A foreign key refused the delete: something references the account or profile.
                if ((string) $e->getCode() !== '23000') {
                    throw $e;
                }
                $result = self::SKIPPED;
            }
            if ($result === self::SKIPPED) {
                $this->logger->warning('Unverified registration not purged: other records reference it', [
                    'user_id' => $userId,
                    'tenant_profile_id' => $profileId,
                ]);
            }
            $counts[$result]++;
        }

        return sprintf(
            'purged %d unverified registration(s) older than %d hours; skipped %d still referenced',
            $counts[self::PURGED],
            $hours,
            $counts[self::SKIPPED],
        );
    }

    /**
     * Delete one registration (call inside a transaction). Deletes nothing when the account
     * changed since it was selected (verified, suspended, given a new link) or documents point
     * at its profile (they have no foreign key, so they are checked here).
     *
     * @return string one of PURGED, SKIPPED, CHANGED
     */
    private function purge(string $userId, ?string $profileId, int $hours): string
    {
        // Account first, then its links: the same lock order as RegistrationService::verify.
        $account = $this->users->findForUpdate($userId);
        if ($account === null || !RegistrationService::awaitsVerification($account) || $this->verifications->hasUsableLink($userId)) {
            return self::CHANGED;
        }
        if ($profileId !== null && $this->profiles->identityDocuments($profileId) !== []) {
            return self::SKIPPED;
        }

        $links = $this->verifications->deleteForUser($userId);
        if ($profileId !== null) {
            $this->profiles->deleteUnverified($profileId);
        }
        $this->users->deleteUnverified($userId);
        $this->audit->record(
            'tenant.registration_expired',
            'user',
            $userId,
            context: ['tenant_profile_id' => $profileId, 'links_deleted' => $links, 'verify_hours' => $hours],
        );

        return self::PURGED;
    }
}
