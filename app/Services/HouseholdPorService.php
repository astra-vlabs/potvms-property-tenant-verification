<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Hasher;
use App\Core\HttpException;
use App\Core\Reference;
use App\Core\Storage;
use App\Core\Uuid;
use App\Core\ValidationException;
use App\Repositories\HouseholdPorRepository;
use App\Repositories\HouseholdRepository;
use App\Services\Guards\HouseholdGuard;

/**
 * Household proof of residence (plan §3 rule 5; TC41–TC43).
 *
 * - generate(): the head of an ACTIVE (verified) household whose tenancy is still current, with
 *   at least one member besides the head (spec §4.5), gets a new proof: a new reference and
 *   token each time; the active members are frozen into an encrypted snapshot (names,
 *   relationships, MASKED identity numbers); valid for household_por_validity_days, never past
 *   the tenancy's end date. The PDF is rendered, stored under storage/household-por/<year>/ and
 *   its SHA-256 kept. Audited as household.por.generate.
 * - download(): the head or an administrator, only while the proof is valid; every download is
 *   counted and audited (household.por.download). A missing or altered file is re-rendered
 *   from the snapshot, never from the live household.
 * - lookup(): the public check by QR token. No login, rate-limited, audited anonymously
 *   (household_verify.lookup: the token only as a keyed digest). It answers valid or expired,
 *   the proof and household references, the dates and the member count: never a name, an
 *   address or an identity number (plan §1 A8).
 */
final class HouseholdPorService
{
    /** Longest input worth hashing; anything longer cannot be a token. */
    private const MAX_TOKEN_LENGTH = 200;

    public function __construct(
        private readonly HouseholdRepository $households,
        private readonly HouseholdPorRepository $proofs,
        private readonly HouseholdGuard $guard,
        private readonly HouseholdPresenter $presenter,
        private readonly HouseholdPorPdfBuilder $pdf,
        private readonly Storage $storage,
        private readonly Settings $settings,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
    ) {
    }

    /**
     * Generate a proof of residence for the household (head only).
     *
     * @return array{id: string, reference: string, member_count: int}
     * @throws ValidationException HOUSEHOLD_NOT_ACTIVE, or fewer than two members
     */
    public function generate(AuthUser $head, string $householdId): array
    {
        $household = (Uuid::isValid($householdId) ? $this->households->find($householdId) : null) ?? throw HttpException::notFound();
        $this->guard->authorize($head, 'manage', $household);
        $back = HouseholdService::PAGE;

        return $this->db->transaction(function () use ($head, $householdId, $back): array {
            $locked = $this->households->findForUpdate($householdId) ?? throw HttpException::notFound();
            if ($locked['status'] !== 'active') {
                throw ValidationException::withMessage('household', 'A household proof of residence can be generated only for a household '
                    . 'an administrator has verified, while its tenancy is current. (HOUSEHOLD_NOT_ACTIVE)', $back);
            }
            if (!$this->households->tenancyIsCurrent((string) $locked['tenancy_id'], (string) $locked['head_tenant_profile_id'])) {
                throw ValidationException::withMessage('household', 'Your tenancy is no longer current, so no proof can be generated. '
                    . '(HOUSEHOLD_NOT_ACTIVE)', $back);
            }
            $detailed = $this->households->findDetailed($householdId) ?? throw HttpException::notFound();
            $members = $this->presenter->members($this->households->members($householdId, 'active'));
            if (count($members) < 2) {
                throw ValidationException::withMessage('household', 'Register at least one member besides yourself first. For yourself '
                    . 'alone, request a certificate instead.', $back);
            }
            $house = $this->presenter->household($detailed);
            $today = new \DateTimeImmutable('today');
            $validTo = $today->modify('+' . $this->settings->int('household_por_validity_days') . ' days');
            if ($house['tenancy_end_date'] !== null && new \DateTimeImmutable((string) $house['tenancy_end_date']) < $validTo) {
                $validTo = new \DateTimeImmutable((string) $house['tenancy_end_date']);
            }
            $snapshot = [
                'household_reference' => $house['reference'],
                'head_name' => $house['head_name'],
                'address' => $house['address'],
                'city' => $house['city'],
                'members' => array_map(static fn (array $m): array => [
                    'name' => $m['name'],
                    'relationship_label' => $m['relationship_label'],
                    'id_type_label' => $m['id_type_label'],
                    'id_masked' => $m['id_masked'],
                    'registered_at' => substr((string) $m['registered_at'], 0, 10),
                ], $members),
            ];
            $id = Uuid::v4();
            $token = Hasher::randomToken(32);
            $reference = $this->newReference();
            $issuedAt = $this->db->now();
            $this->proofs->insert([
                'id' => $id,
                'reference' => $reference,
                'household_id' => $householdId,
                'token_hash' => $this->hasher->lookup($token, Hasher::KIND_TOKEN),
                'token_encrypted' => $this->crypto->encrypt($token),
                'member_snapshot_encrypted' => $this->crypto->encrypt((string) json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
                'member_count' => count($members),
                'valid_from' => $today->format('Y-m-d'),
                'valid_to' => $validTo->format('Y-m-d'),
                'status' => 'generated',
                'issued_by' => $head->id,
                'issued_at' => $issuedAt,
            ]);
            $proof = $this->proofs->findDetailed($id) ?? throw new \LogicException('Proof not stored.');
            $this->writePdf($proof, $snapshot, $token);
            $this->audit->record('household.por.generate', 'household_por', $id, context: [
                'household_id' => $householdId,
                'member_count' => count($members),
                'valid_to' => $validTo->format('Y-m-d'),
            ]);

            return ['id' => $id, 'reference' => $reference, 'member_count' => count($members)];
        });
    }

    /**
     * The PDF of a valid proof, counted and audited (TC41).
     *
     * @return array{path: string, name: string}
     */
    public function download(AuthUser $user, string $porId): array
    {
        $proof = (Uuid::isValid($porId) ? $this->proofs->findDetailed($porId) : null) ?? throw HttpException::notFound('Proof not found.');
        $this->guard->authorize($user, 'download_por', $proof);

        $outcome = $this->db->transaction(function () use ($porId, $proof): array {
            $status = HouseholdPresenter::liveStatus($proof, (string) $proof['household_status']);
            if ($status !== 'valid') {
                $this->audit
                    ->record('household.por.download', 'household_por', $porId, Audit::OUTCOME_FAILED, context: ['reason' => 'por_' . $status]);

                return ['error' => $status];
            }
            $relative = $this->ensurePdf($proof);
            $this->proofs->countDownload($porId);
            $this->audit->record('household.por.download', 'household_por', $porId, context: [
                'household_id' => $proof['household_id'],
                'download' => (int) $proof['download_count'] + 1,
            ]);

            return ['path' => $this->storage->path($relative), 'name' => $proof['reference'] . '.pdf'];
        });
        if (isset($outcome['error'])) {
            throw ValidationException::withMessage(
                'household',
                'Only a valid proof of residence can be downloaded. This one has expired: generate a new one.',
                HouseholdService::PAGE,
            );
        }

        return $outcome;
    }

    /**
     * Public check by token (anonymous; no personal data in the answer or the audit entry).
     *
     * @return array{status: string, reference: string|null, household_reference: string|null, issued_at: string|null,
     *     valid_to: string|null, ends_on: string|null, member_count: int|null, checked_at: string}
     */
    public function lookup(string $input): array
    {
        $token = trim(rawurldecode($input));
        $tokenHash = $this->hasher->lookup($token, Hasher::KIND_TOKEN);

        return $this->db->transaction(function () use ($token, $tokenHash): array {
            $plausible = $token !== '' && strlen($token) <= self::MAX_TOKEN_LENGTH;
            $proof = $plausible ? $this->proofs->findPublicByTokenHash($tokenHash) : null;
            $shown = $proof !== null ? HouseholdPresenter::proof($proof) : null;
            $this->audit->record(
                'household_verify.lookup',
                $proof === null ? null : 'household_por',
                $proof === null ? null : (string) $proof['id'],
                $proof === null ? Audit::OUTCOME_NO_MATCH : Audit::OUTCOME_SUCCESS,
                queryDigest: $this->hasher->digest($tokenHash),
                context: $shown === null ? [] : ['status' => $shown['live_status']],
                anonymous: true,
            );

            return [
                'status' => $shown['live_status'] ?? 'not_found',
                'reference' => $shown['reference'] ?? null,
                'household_reference' => $proof['household_reference'] ?? null,
                'issued_at' => $shown['issued_at'] ?? null,
                'valid_to' => $shown['valid_to'] ?? null,
                'ends_on' => $shown['ends_on'] ?? null,
                'member_count' => $shown['member_count'] ?? null,
                'checked_at' => date('Y-m-d H:i:s'),
            ];
        });
    }

    /**
     * The decrypted snapshot of a proof (what it certifies; masked identity numbers only).
     *
     * @param array<string, mixed> $proof household_por row
     * @return array<string, mixed>
     */
    public function snapshot(array $proof): array
    {
        return (array) json_decode($this->crypto->decrypt((string) $proof['member_snapshot_encrypted']), true, 16, JSON_THROW_ON_ERROR);
    }

    public function verifyUrl(string $token): string
    {
        return url('/verify/household/' . $token);
    }

    /**
     * The stored PDF, re-rendered from the frozen snapshot when missing or altered.
     *
     * @param array<string, mixed> $proof
     */
    private function ensurePdf(array $proof): string
    {
        $relative = $proof['pdf_path'] ?? null;
        $reason = 'not_generated';
        if (is_string($relative) && $relative !== '') {
            if ($this->storage->exists($relative)) {
                if (hash_equals((string) $proof['document_sha256'], (string) hash_file('sha256', $this->storage->path($relative)))) {
                    return $relative;
                }
                $reason = 'checksum_mismatch';
            } else {
                $reason = 'file_missing';
            }
        }
        $relative = $this->writePdf($proof, $this->snapshot($proof), $this->crypto->decrypt((string) $proof['token_encrypted']));
        $this->audit->record('household.por.pdf_regenerated', 'household_por', (string) $proof['id'], context: ['reason' => $reason]);

        return $relative;
    }

    /**
     * @param array<string, mixed> $proof
     * @param array<string, mixed> $snapshot
     */
    private function writePdf(array $proof, array $snapshot, string $token): string
    {
        $bytes = $this->pdf->render([
            'reference' => (string) $proof['reference'],
            'household_reference' => (string) $snapshot['household_reference'],
            'head_name' => (string) $snapshot['head_name'],
            'address' => (string) $snapshot['address'],
            'city' => (string) $snapshot['city'],
            'members' => (array) $snapshot['members'],
            'valid_from' => (string) $proof['valid_from'],
            'valid_to' => (string) $proof['valid_to'],
            'issued_at' => (string) $proof['issued_at'],
            'verify_url' => $this->verifyUrl($token),
        ]);
        $relative = sprintf('household-por/%s/%s.pdf', substr((string) $proof['issued_at'], 0, 4), $proof['reference']);
        $this->storage->put($relative, $bytes);
        $this->proofs->setPdf((string) $proof['id'], $relative, hash('sha256', $bytes));

        return $relative;
    }

    private function newReference(): string
    {
        do {
            $reference = Reference::yearly('HPOR');
        } while ($this->proofs->referenceExists($reference));

        return $reference;
    }
}
