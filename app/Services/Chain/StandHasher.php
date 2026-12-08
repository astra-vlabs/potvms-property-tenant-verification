<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\Crypto;
use App\Core\Uuid;
use App\Repositories\ChainSecretRepository;

/**
 * The stand hash POTVMS puts on chain (docs/CHAIN-ARCHITECTURE.md §18, amending §2 C4): ChainKeys::blindedStandHash
 * of the stored stand number with the installation's stand-hash secret.
 *
 * Why blinded: C4 kept the stand hash unsalted for on-chain duplicate detection, and documented that anyone could
 * test whether a given stand is registered. The second review showed worse: from a certificate's QR code alone,
 * public chain data leads (certificate key → recordOf → tenancy key → TenancyProposed → property key →
 * PropertyAnchored) to the stand hash, and a stand number has so little entropy ("STAND 4521 AVONDALE") that
 * enumerating it recovers the land parcel in milliseconds, defeating a certificate issued with the address hidden.
 * With a secret only POTVMS holds the hash stays deterministic, so PropertyAnchor still refuses a stand registered
 * twice, but it can be neither inverted nor tested by anyone else. It also means a landlord's wallet cannot
 * pre-register another landlord's stand on chain: only POTVMS can compute the hash, and it encodes it only for
 * a property its own register accepted.
 *
 * The secret: 32 random bytes as 64 lowercase hex in chain_secrets ('stand_hash'), encrypted with APP_KEY, created
 * on first use and never changed (a key rotation re-encrypts it; its value stays, so no stand hash changes). It is
 * never cached across calls: a first use inside a transaction that rolls back leaves no secret behind, and the
 * next call creates the one that stays.
 */
final class StandHasher
{
    public const SECRET_NAME = 'stand_hash';

    public function __construct(
        private readonly ChainSecretRepository $secrets,
        private readonly Crypto $crypto,
    ) {
    }

    /**
     * The on-chain stand hash of a stand number (normalised first, as ChainKeys::normaliseStand).
     */
    public function of(string $standNumber): string
    {
        return ChainKeys::blindedStandHash($standNumber, $this->secret());
    }

    /**
     * The on-chain stand hash of a property row.
     *
     * @param array<string, mixed> $row properties: stand_number
     */
    public function forRow(array $row): string
    {
        if (!array_key_exists('stand_number', $row)) {
            throw new ChainEncodingException('missing_field', 'The row has no column "stand_number".');
        }

        return $this->of((string) $row['stand_number']);
    }

    /**
     * The installation's stand-hash secret (64 lowercase hex), created on first use.
     */
    public function secret(): string
    {
        $row = $this->secrets->find(self::SECRET_NAME);
        if ($row === null) {
            $this->secrets->insertIfMissing([
                'id' => Uuid::v4(),
                'name' => self::SECRET_NAME,
                'secret_encrypted' => $this->crypto->encrypt(bin2hex(random_bytes(32))),
            ]);
            $row = $this->secrets->findCommitted(self::SECRET_NAME) ?? throw new \RuntimeException('The stand-hash secret could not be stored.');
        }
        $secret = $this->crypto->decrypt((string) $row['secret_encrypted']);
        if (preg_match('/^[0-9a-f]{64}$/D', $secret) !== 1) {
            throw new \RuntimeException('The stored stand-hash secret is malformed.');
        }

        return $secret;
    }
}
