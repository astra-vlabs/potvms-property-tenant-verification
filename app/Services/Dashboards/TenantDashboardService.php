<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Repositories\Analytics\TenantAnalyticsRepository;
use App\Services\CertificateService;
use App\Services\Guards\TenancyGuard;
use App\Services\HouseholdPanelService;
use App\Services\TenancyService;

/**
 * The tenant workspace home (POTVMS.md §5.4, §7). Its focal point is the tenant's proof of
 * residence: the certificate that is valid now, or else the path to one (identity checked →
 * tenancy confirmed → certificate issued) with the tenant's real progress and the one next step.
 * Around it: where the tenant has lived, invitations to confirm, the trust tier and notices.
 *
 * TenancyService::tenantDashboard() keeps doing the authorisation and the `tenancy.dashboard`
 * audit entry. Everything added here is read afterwards, in the same transaction, for the
 * signed-in tenant's OWN profile only (resolved from the user by TenancyGuard, never from
 * input). Nothing about who checked the tenant's certificates is read: POTVMS.md gives tenants
 * no such view.
 */
final class TenantDashboardService
{
    /** Days of validity left below which the certificate is flagged for renewal. */
    public const RENEW_WITHIN_DAYS = 14;

    /** Places shown on the "where you've lived" rail (newest kept). */
    public const RAIL_PLACES = 5;

    public function __construct(
        private readonly TenancyService $tenancies,
        private readonly TenancyGuard $guard,
        private readonly TenantAnalyticsRepository $analytics,
        private readonly CertificateService $certificates,
        private readonly Crypto $crypto,
        private readonly Database $db,
        private readonly HouseholdPanelService $householdPanel,
    ) {
    }

    /**
     * @return array<string, mixed> the TenancyService::tenantDashboard() keys plus certificate,
     *     journey, places, trust, notices and certificate counts (see the view's docblock)
     */
    public function build(AuthUser $user): array
    {
        return $this->db->transaction(function () use ($user): array {
            // Guard + audit (tenancy.dashboard) first.
            $base = $this->tenancies->tenantDashboard($user);
            $profileId = $this->guard->tenantProfileId($user);
            if ($profileId === null || $base['profile'] === null) {
                return $base + [
                    'certificate' => null,
                    'certificateCounts' => ['valid' => 0, 'expired' => 0, 'revoked' => 0],
                    'journey' => null,
                    'places' => [],
                    'pastCount' => 0,
                    'trust' => null,
                    'notices' => ['sent' => 0, 'unread' => 0, 'latest' => null],
                    'household' => null,
                ];
            }
            $now = (string) $base['retrievedAt'];
            $tier = (string) $base['profile']['trust_tier'];

            $certificate = $this->presentCertificate($this->analytics->currentCertificate($profileId), $now, (string) $base['profile']['full_name']);
            $counts = $this->analytics->certificateCounts($profileId);
            $history = $this->analytics->residenceHistory($profileId);
            $review = $this->analytics->identityReview($profileId);
            $idDocuments = $this->analytics->identityDocumentCount($profileId);
            $openRequest = $this->analytics->openRequest($profileId);

            $places = self::places($history);
            $current = array_values(array_filter($places, static fn (array $p): bool => $p['state'] === 'current'));

            return $base + [
                'certificate' => $certificate,
                'certificateCounts' => $counts,
                'journey' => $certificate !== null
                    ? null
                    : self::journey($tier, $review, $idDocuments, $base['pending'], $current, $places, $openRequest, $counts),
                'places' => array_slice($places, -self::RAIL_PLACES),
                'pastCount' => count(array_filter($places, static fn (array $p): bool => $p['state'] === 'past')),
                'trust' => [
                    'tier' => $tier,
                    'checked_at' => $review['identity_checked_at'],
                    'review_note' => $tier === 'pending' ? $review['identity_review_note'] : null,
                    'id_documents' => $idDocuments,
                ],
                'notices' => $this->analytics->noticeSummary($profileId),
                // The tenant's own household, for the link under "Living now" (own data; HouseholdGuard view).
                'household' => $this->householdPanel->forTenant($user, $profileId),
            ];
        });
    }

    /**
     * The tenant's tenancy list (TenancyService::listForTenant: guard + `tenancy.list` audit) with
     * the places the tenant has lived, oldest first, for the timeline above the list. The places
     * are read afterwards, in the same transaction, for the signed-in tenant's own profile only.
     *
     * @return array<string, mixed> the listForTenant() keys plus `places` and `pastCount`
     */
    public function tenancies(AuthUser $user): array
    {
        return $this->db->transaction(function () use ($user): array {
            $base = $this->tenancies->listForTenant($user);
            $profileId = $this->guard->tenantProfileId($user);
            $places = $profileId === null ? [] : self::places($this->analytics->residenceHistory($profileId));

            return $base + [
                'places' => $places,
                'pastCount' => count(array_filter($places, static fn (array $p): bool => $p['state'] === 'past')),
            ];
        });
    }

    /**
     * Confirmed tenancies (TenantAnalyticsRepository::residenceHistory rows) as places lived:
     * past, current or upcoming, with the last day of the stay.
     *
     * @param list<array<string, mixed>> $history
     * @return list<array{id: string, reference: string, stand_number: string, unit_label: string|null, city: string,
     *     start_date: string, until: string|null, state: string, status: string, endorsed: bool, landlord: string}>
     */
    private static function places(array $history): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'reference' => (string) $row['reference'],
            'stand_number' => (string) $row['stand_number'],
            'unit_label' => $row['unit_label'] !== null ? (string) $row['unit_label'] : null,
            'city' => (string) $row['city'],
            'start_date' => substr((string) $row['start_date'], 0, 10),
            'until' => self::until($row),
            'state' => match (true) {
                in_array($row['status'], ['ended', 'terminated'], true) => 'past',
                (int) $row['upcoming'] === 1 => 'upcoming',
                default => 'current',
            },
            'status' => (string) $row['status'],
            'endorsed' => $row['endorsement_status'] === 'endorsed',
            'landlord' => (string) $row['landlord_institution_name'],
        ], $history);
    }

    /**
     * The valid certificate as the focal block: what it certifies (decrypted from its frozen
     * columns), how much of its validity is left, and its QR code as module geometry (the verify
     * link the PDF carries, TenantCertificatePageService::qr), so the dashboard draws the
     * certificate as the PDF shows it. The token itself is not returned.
     *
     * @param array<string, mixed>|null $row
     * @return array<string, mixed>|null
     */
    private function presentCertificate(?array $row, string $now, string $holder): ?array
    {
        if ($row === null) {
            return null;
        }
        // Every certificate carries its frozen snapshot (migration 132 backfilled older ones); a row
        // without one is shown without an address rather than with a live, possibly changed one.
        $details = ($row['holder_name_encrypted'] ?? null) !== null && ($row['certified_address_encrypted'] ?? null) !== null
            ? $this->certificates->certifiedDetails($row)
            : ['holder_name' => $holder, 'address' => null, 'city' => (string) ($row['certified_city'] ?? ''), 'disclose_address' => false];
        $issued = strtotime((string) $row['issued_at']);
        $expires = strtotime((string) $row['expires_at']);
        $at = strtotime($now);
        $totalDays = max(1, (int) round(($expires - $issued) / 86400));
        $daysLeft = max(0, min($totalDays, (int) ceil(($expires - $at) / 86400)));

        $token = ($row['token_encrypted'] ?? null) !== null ? $this->crypto->decrypt((string) $row['token_encrypted']) : null;

        return [
            'id' => (string) $row['id'],
            'reference' => (string) $row['reference'],
            'qr' => $token !== null ? TenantCertificatePageService::qr($this->certificates->verifyUrl($token)) : null,
            'issued_at' => (string) $row['issued_at'],
            'expires_at' => (string) $row['expires_at'],
            'holder_name' => $details['holder_name'],
            'address' => $details['address'],
            'city' => $details['city'],
            'disclosed' => (bool) $details['disclose_address'],
            'tenancy_reference' => (string) $row['tenancy_reference'],
            'landlord' => (string) $row['landlord_institution_name'],
            'days_left' => $daysLeft,
            'days_total' => $totalDays,
            'renew_soon' => $daysLeft <= self::RENEW_WITHIN_DAYS,
        ];
    }

    /**
     * Where the tenant stands on the way to a certificate, and the one next step.
     *
     * Stages: fix_id (a review sent the ID back), upload_id, id_in_review, confirm_invitation,
     * find_tenancy (identity checked, nothing to confirm), await_start (confirmed, starts later),
     * answer_reviewer, request_in_review, await_endorsement, request_certificate.
     *
     * @param array{identity_checked_at: string|null, identity_review_note: string|null, identity_reviewed_at: string|null} $review
     * @param list<array<string, mixed>> $invitations
     * @param list<array<string, mixed>> $current
     * @param list<array<string, mixed>> $places
     * @param array{id: string, reference: string, status: string, created_at: string}|null $openRequest
     * @param array{valid: int, expired: int, revoked: int} $counts
     * @return array<string, mixed>
     */
    private static function journey(
        string $tier,
        array $review,
        int $idDocuments,
        array $invitations,
        array $current,
        array $places,
        ?array $openRequest,
        array $counts,
    ): array {
        $identityDone = $tier !== 'pending';
        $tenancyDone = $current !== [];
        $upcoming = array_values(array_filter($places, static fn (array $p): bool => $p['state'] === 'upcoming'));
        $endorsed = array_values(array_filter($current, static fn (array $p): bool => $p['endorsed']));

        $stage = match (true) {
            !$identityDone && $review['identity_review_note'] !== null => 'fix_id',
            !$identityDone && $idDocuments === 0 => 'upload_id',
            !$identityDone => 'id_in_review',
            !$tenancyDone && $invitations !== [] => 'confirm_invitation',
            !$tenancyDone && $upcoming !== [] => 'await_start',
            !$tenancyDone => 'find_tenancy',
            $openRequest !== null && $openRequest['status'] === 'more_info_requested' => 'answer_reviewer',
            $openRequest !== null => 'request_in_review',
            $endorsed === [] => 'await_endorsement',
            default => 'request_certificate',
        };

        return [
            'stage' => $stage,
            'steps' => [
                'identity' => $identityDone ? 'done' : 'current',
                'tenancy' => $tenancyDone ? 'done' : ($identityDone ? 'current' : 'todo'),
                'certificate' => $tenancyDone ? 'current' : 'todo',
            ],
            'invitation' => $invitations[0] ?? null,
            'upcoming' => $upcoming[0] ?? null,
            'request' => $openRequest,
            'had_certificate' => $counts['expired'] + $counts['revoked'] > 0,
        ];
    }

    /**
     * The last day of a stay: the recorded move-out, else the agreed end date (null while open-ended).
     *
     * @param array<string, mixed> $row
     */
    private static function until(array $row): ?string
    {
        foreach (['moved_out_on', 'end_date'] as $column) {
            if ($row[$column] !== null && $row[$column] !== '') {
                return substr((string) $row[$column], 0, 10);
            }
        }

        return null;
    }
}
