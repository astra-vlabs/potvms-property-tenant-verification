<?php

declare(strict_types=1);

namespace App\Services\Dashboards;

use App\Core\AuthUser;
use App\Core\Database;
use App\Repositories\Analytics\TenantAnalyticsRepository;
use App\Services\CertificateService;
use App\Services\Guards\TenancyGuard;
use Endroid\QrCode\Bacon\MatrixFactory;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;

/**
 * The tenant's certificate page (POTVMS.md §5.6): the certificate as a record with its QR code.
 *
 * CertificateService::tenantCertificate() authorises (CertificateGuard 'view') and audits
 * `certificate.view` exactly as before. This adds the QR code of the verify link that page
 * already shows, as module geometry (a quiet zone of four modules around the code) so the view
 * draws it as inline SVG coloured by the design tokens. The QR is drawn only while the
 * certificate is valid: it is the thing a tenant shows to be checked.
 */
final class TenantCertificatePageService
{
    /** Modules of white space around the code (the QR specification's quiet zone). */
    private const QUIET_ZONE = 4;

    public function __construct(
        private readonly CertificateService $certificates,
        private readonly TenancyGuard $guard,
        private readonly TenantAnalyticsRepository $analytics,
        private readonly Database $db,
    ) {
    }

    /**
     * The tenant's certificates page (CertificateService::tenantOverview: guard + `certificate.list`
     * audit) plus, read afterwards for the signed-in tenant's OWN profile only:
     * - `current`: the certificate valid now with how much of its validity is left, shown as the
     *   page's record (the rest are history);
     * - `request_block`: why a new request cannot be made yet, so the page explains it and links to
     *   the next step instead of offering a button that cannot work: 'identity' (the identity is not
     *   checked yet, §12.3), 'tenancy' (no confirmed tenancy has started), or null;
     * - `id_documents`: identity documents uploaded (for the wording of the identity step).
     *
     * @return array<string, mixed>
     */
    public function overview(AuthUser $user): array
    {
        return $this->db->transaction(function () use ($user): array {
            $data = $this->certificates->tenantOverview($user);
            $profileId = $data['has_profile'] ? $this->guard->tenantProfileId($user) : null;
            $current = null;
            foreach ($data['certificates'] as $certificate) {
                if ($certificate['live_status'] === 'valid') {
                    $current = $certificate + self::validity((string) $certificate['issued_at'], (string) $certificate['expires_at'], time());
                    break;
                }
            }
            $block = null;
            $idDocuments = 0;
            if ($profileId !== null) {
                $idDocuments = $this->analytics->identityDocumentCount($profileId);
                $living = array_filter(
                    $this->analytics->residenceHistory($profileId),
                    static fn (array $row): bool => in_array($row['status'], ['active', 'disputed'], true) && (int) $row['upcoming'] === 0,
                );
                $block = match (true) {
                    $this->analytics->trustTier($profileId) === 'pending' => 'identity',
                    $living === [] => 'tenancy',
                    default => null,
                };
            }

            return $data + ['current' => $current, 'request_block' => $block, 'id_documents' => $idDocuments];
        });
    }

    /**
     * @return array<string, mixed> the CertificateService::tenantCertificate() keys plus `qr`
     *     (array{size: int, path: string}|null) and `validity` (array{days_left: int, days_total: int}|null),
     *     both only while the certificate is valid
     */
    public function show(AuthUser $user, string $certificateId): array
    {
        $data = $this->certificates->tenantCertificate($user, $certificateId);
        $valid = $data['certificate']['live_status'] === 'valid';
        $data['qr'] = $valid ? self::qr((string) $data['verify_url']) : null;
        $data['validity'] = $valid
            ? self::validity((string) $data['certificate']['issued_at'], (string) $data['certificate']['expires_at'], time())
            : null;

        return $data;
    }

    /**
     * How much of a certificate's validity is left at $now: whole days left (rounded up) and the
     * validity period in days.
     *
     * @return array{days_left: int, days_total: int}
     */
    public static function validity(string $issuedAt, string $expiresAt, int $now): array
    {
        $issued = (int) strtotime($issuedAt);
        $expires = (int) strtotime($expiresAt);
        $total = max(1, (int) round(($expires - $issued) / 86400));

        return ['days_left' => max(0, min($total, (int) ceil(($expires - $now) / 86400))), 'days_total' => $total];
    }

    /**
     * QR geometry for a URL: the side length in modules (quiet zone included) and one SVG path
     * of the dark modules, horizontal runs merged.
     *
     * @return array{size: int, path: string}
     */
    public static function qr(string $url): array
    {
        $matrix = (new MatrixFactory())->create(new QrCode(data: $url, errorCorrectionLevel: ErrorCorrectionLevel::Medium));
        $count = $matrix->getBlockCount();
        $path = '';
        for ($row = 0; $row < $count; $row++) {
            $col = 0;
            while ($col < $count) {
                if ($matrix->getBlockValue($row, $col) !== 1) {
                    $col++;
                    continue;
                }
                $start = $col;
                while ($col < $count && $matrix->getBlockValue($row, $col) === 1) {
                    $col++;
                }
                $path .= 'M' . ($start + self::QUIET_ZONE) . ' ' . ($row + self::QUIET_ZONE) . 'h' . ($col - $start) . 'v1h-' . ($col - $start) . 'z';
            }
        }

        return ['size' => $count + 2 * self::QUIET_ZONE, 'path' => $path];
    }
}
