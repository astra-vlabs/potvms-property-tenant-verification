<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\RequestContext;
use App\Repositories\HouseholdMemberPorRepository;
use App\Repositories\HouseholdPorRepository;
use App\Repositories\HouseholdRepository;

/**
 * What happens to households when something outside the Households module changes
 * (new-upgrade/IMPLEMENTATION-PLAN.md §3 rule 4). No web route and no AuthUser: these are
 * contracts other services call inside their own transaction, and the daily job.
 *
 * - suspendForTenancy(): CONTRACT for TenancyService::finish(), inside its transaction, on every
 *   end path (move-out, termination, a dispute resolved as ended, the lease-expiry job, the chain
 *   apply paths): a household living in the tenancy becomes suspended. Its proofs of residence
 *   are archived (household and individual proofs), so from that moment they read as expired; no new proof can be generated.
 * - suspendEnded(): the daily job (SuspendEndedHouseholdsJob) catches any household whose tenancy
 *   stopped being its head's current tenancy by another route. CLI only.
 * - linkCheckedProfile(): CONTRACT for IdentityReviewService when an administrator checks a
 *   tenant's identity (or approves a new identity number): people a head registered with that
 *   number are linked to the account, which then sees its limited membership view.
 *
 * Each suspension is audited as household.suspend (context: trigger, proofs archived; no PII).
 */
final class HouseholdLifecycleService
{
    public function __construct(
        private readonly HouseholdRepository $households,
        private readonly HouseholdPorRepository $proofs,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly RequestContext $context,
        private readonly HouseholdMemberPorRepository $memberProofs,
    ) {
    }

    /**
     * Suspend every pending or active household living in a tenancy that has just ended.
     *
     * @return int households suspended
     */
    public function suspendForTenancy(string $tenancyId, string $trigger = 'tenancy_ended'): int
    {
        return $this->db->transaction(function () use ($tenancyId, $trigger): int {
            $count = 0;
            foreach ($this->households->liveIdsForTenancy($tenancyId) as $householdId) {
                $count += $this->suspend($householdId, $trigger);
            }

            return $count;
        });
    }

    /**
     * Scheduled job path: suspend households whose tenancy is no longer their head's current
     * tenancy. One transaction per household. Refused outside the CLI.
     *
     * @return int households suspended
     */
    public function suspendEnded(): int
    {
        if ($this->context->channel() !== 'cli' || $this->context->user() !== null) {
            throw new \LogicException('suspendEnded() is a scheduled-job action and runs only from the CLI.');
        }
        $count = 0;
        foreach ($this->households->liveIdsWithEndedTenancy() as $householdId) {
            $count += $this->db->transaction(function () use ($householdId): int {
                $household = $this->households->findForUpdate($householdId);
                if (
                    $household === null || $this->households
                    ->tenancyIsCurrent((string) $household['tenancy_id'], (string) $household['head_tenant_profile_id'])
                ) {
                    return 0;
                }

                return $this->suspend($householdId, 'tenancy_not_current');
            });
        }

        return $count;
    }

    /**
     * Link household people registered with a checked identity number to that tenant account.
     *
     * @return int people linked
     */
    public function linkCheckedProfile(string $tenantProfileId, ?string $nationalIdHash, ?string $passportHash): int
    {
        $linked = 0;
        foreach (array_filter([$nationalIdHash, $passportHash]) as $hash) {
            $linked += $this->households->linkPersonsToProfile((string) $hash, $tenantProfileId);
        }
        if ($linked > 0) {
            $this->audit->record('household.person.link', 'tenant_profile', $tenantProfileId, context: ['people' => $linked]);
        }

        return $linked;
    }

    /**
     * Suspend one household (locked here) that is pending or active; archive its proofs.
     */
    private function suspend(string $householdId, string $trigger): int
    {
        $household = $this->households->findForUpdate($householdId);
        if ($household === null || !in_array($household['status'], ['pending_verification', 'active'], true)) {
            return 0;
        }
        $this->households->update($householdId, [
            'status' => 'suspended',
            'suspended_at' => $this->db->now(),
            'suspension_reason' => $trigger,
        ]);
        $archived = $this->proofs->archiveForHousehold($householdId);
        $memberArchived = $this->memberProofs->archiveForHousehold($householdId);
        $this->audit->record('household.suspend', 'household', $householdId, context: [
            'from' => $household['status'],
            'trigger' => $trigger,
            'tenancy_id' => $household['tenancy_id'],
            'proofs_archived' => $archived,
            'member_proofs_archived' => $memberArchived,
        ]);

        return 1;
    }
}
