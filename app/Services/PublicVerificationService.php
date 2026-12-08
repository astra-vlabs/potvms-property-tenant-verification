<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Hasher;
use App\Repositories\CertificateRepository;
use App\Services\Chain\PublicChainVerification;

/**
 * Public certificate verification by QR code or verify link (§5.8; O3, O4, TC22).
 *
 * - No login: the caller is anonymous, and the audit entry carries no requester identity:
 *   no user (even when a signed-in visitor opens the page), no IP address and no user agent
 *   (Audit::record anonymous: true, "hashed token only, no requester identity").
 * - The token is never searched or logged: the lookup uses its HMAC, and the audit
 *   query_digest is a keyed digest of that hash.
 * - The answer is only Valid / Expired / Revoked / Not found, the certificate reference and
 *   the validity dates, computed live (a valid certificate past its expiry shows Expired,
 *   and a revocation shows on the very next scan). Never a name, address or ID number.
 *
 * This is the one lookup that takes no AuthUser: it is public by design, rate-limited by the
 * `throttle:verify` route middleware and audited as `public_verify.lookup`.
 *
 * While the chain layer is on, the answer also carries the on-chain proof (PublicChainVerification,
 * TC31): the certificate key computed from the token, CertificateRegistry.verify read with a plain
 * eth_call (no session, no wallet), the anchoring block and transaction, and the exact call a sceptical
 * verifier can repeat. It is read after the register's answer is recorded, outside the transaction, and
 * never changes that answer: when the chain cannot be read the page says so, and the register still answers.
 */
final class PublicVerificationService
{
    /** Longest input worth hashing; anything longer cannot be a token. */
    private const MAX_TOKEN_LENGTH = 200;

    public function __construct(
        private readonly CertificateRepository $certificates,
        private readonly Hasher $hasher,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly PublicChainVerification $chain,
    ) {
    }

    /**
     * Verify a token (or a pasted verify link).
     *
     * @return array{status: string, reference: string|null, issued_at: string|null, expires_at: string|null, checked_at: string,
     *     chain: array<string, mixed>|null}
     */
    public function lookup(string $input): array
    {
        $token = CertificateService::extractToken($input);
        $tokenHash = $this->hasher->lookup($token, Hasher::KIND_TOKEN);

        $result = $this->db->transaction(function () use ($token, $tokenHash): array {
            $plausible = $token !== '' && strlen($token) <= self::MAX_TOKEN_LENGTH;
            $certificate = $plausible ? $this->certificates->findPublicByTokenHash($tokenHash) : null;
            $this->audit->record(
                'public_verify.lookup',
                $certificate === null ? null : 'certificate',
                $certificate === null ? null : $certificate['id'],
                $certificate === null ? Audit::OUTCOME_NO_MATCH : Audit::OUTCOME_SUCCESS,
                queryDigest: $this->hasher->digest($tokenHash),
                context: $certificate === null ? [] : ['status' => $certificate['live_status']],
                anonymous: true,
            );

            return [
                'status' => $certificate === null ? 'not_found' : $certificate['live_status'],
                'reference' => $certificate['reference'] ?? null,
                'issued_at' => $certificate['issued_at'] ?? null,
                'expires_at' => $certificate['expires_at'] ?? null,
                'checked_at' => date('Y-m-d H:i:s'),
            ];
        });
        $plausible = $token !== '' && strlen($token) <= self::MAX_TOKEN_LENGTH;
        $result['chain'] = $plausible ? $this->chain->forToken($token, $result['status']) : null;

        return $result;
    }
}
