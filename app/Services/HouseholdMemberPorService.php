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
use App\Repositories\HouseholdMemberPorRepository;
use App\Repositories\HouseholdRepository;
use App\Services\Guards\HouseholdGuard;

/**
 * Individual (member) proof of residence (new-upgrade/IMPLEMENTATION-NOTES.md §8; TC80–TC87).
 *
 * One person's proof that they reside at the household's address as <relationship> of the head of
 * household, beside the household proof (HouseholdPorService) that lists everyone.
 *
 * - generate(): for one ACTIVE member (the head included) of an ACTIVE (verified) household whose
 *   tenancy is still current. Allowed for the head (any member, people without an account included),
 *   a platform administrator, or the member's own linked tenant account (themself only); everyone
 *   else gets the guard's 403. A new reference (MPOR-YYYY-XXXXXX) and token each time; the member's
 *   name, relationship and dependant role, the head's name, the household and tenancy references, the
 *   address and the MASKED identity number are frozen in an encrypted snapshot. Valid for
 *   household_por_validity_days, never past the tenancy's end date. The PDF is stored under
 *   storage/household-por/members/<year>/ with its SHA-256. Audited as household.member_por.generate.
 * - download(): the same people, only while the proof is valid; every download (or inline print view)
 *   is counted and audited (household.member_por.download). A missing or altered file is re-rendered
 *   from the snapshot, never from the live household.
 * - lookup(): the public check by QR token (household_member_verify.lookup, anonymous, the token only
 *   as a keyed digest). It answers valid, expired, revoked or not found with the proof and household
 *   references, the dates and the relationship TYPE: never a name, an address or an identity number.
 *
 * Lifecycle (applied by HouseholdService and HouseholdLifecycleService in their own transactions):
 * delisting or transferring a member revokes that member's proofs; dissolving the household revokes
 * every proof left; suspending it archives them (they read expired). The audit context never holds a
 * name or a number.
 */
final class HouseholdMemberPorService
{
    /** Longest input worth hashing; anything longer cannot be a token. */
    private const MAX_TOKEN_LENGTH = 200;

    /** Relationship type labels the public check may show (no dependant role: that is free text). */
    public const RELATIONSHIP_TYPES = [
        'head_of_household' => 'Head of household',
        'spouse' => 'Spouse',
        'child' => 'Child',
        'extended_family' => 'Extended family',
        'dependent' => 'Dependant',
    ];

    public function __construct(
        private readonly HouseholdRepository $households,
        private readonly HouseholdMemberPorRepository $proofs,
        private readonly HouseholdGuard $guard,
        private readonly HouseholdPresenter $presenter,
        private readonly HouseholdMemberPorPdfBuilder $pdf,
        private readonly Storage $storage,
        private readonly Settings $settings,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly Crypto $crypto,
        private readonly Hasher $hasher,
    ) {
    }

    /**
     * Generate an individual proof of residence for one active member.
     *
     * @param string $back where a refusal sends the user (the household page they came from)
     * @return array{id: string, reference: string, name: string}
     * @throws ValidationException HOUSEHOLD_NOT_ACTIVE, MEMBER_NOT_FOUND_IN_HOUSEHOLD
     */
    public function generate(AuthUser $user, string $householdId, string $memberId, string $back = HouseholdService::PAGE): array
    {
        $household = (Uuid::isValid($householdId) ? $this->households->find($householdId) : null)
            ?? throw HttpException::notFound('Household not found.');
        $member = Uuid::isValid($memberId) ? $this->proofs->findMemberWithAccount($householdId, $memberId) : null;
        $this->guard->authorize($user, 'generate_member_por', $household + ['member_user_id' => $member['member_user_id'] ?? null]);
        if ($member === null) {
            throw HttpException::notFound('Member not found.');
        }
        $role = match (true) {
            $user->isPlatformAdmin() => 'admin',
            $household['head_user_id'] === $user->id => 'head',
            default => 'member',
        };

        return $this->db->transaction(function () use ($user, $householdId, $memberId, $role, $back): array {
            $locked = $this->households->findForUpdate($householdId) ?? throw HttpException::notFound();
            if ($locked['status'] !== 'active') {
                throw ValidationException::withMessage('household', 'An individual proof of residence can be generated only for a household '
                    . 'an administrator has verified, while its tenancy is current. (HOUSEHOLD_NOT_ACTIVE)', $back);
            }
            if (!$this->households->tenancyIsCurrent((string) $locked['tenancy_id'], (string) $locked['head_tenant_profile_id'])) {
                throw ValidationException::withMessage('household', 'The household\'s tenancy is no longer current, so no proof can be '
                    . 'generated. (HOUSEHOLD_NOT_ACTIVE)', $back);
            }
            $row = $this->households->findMemberForUpdate($memberId);
            if ($row === null || $row['household_id'] !== $householdId || $row['status'] !== 'active') {
                throw ValidationException::withMessage('member', 'This person is not an active member of this household. '
                    . '(MEMBER_NOT_FOUND_IN_HOUSEHOLD)', $back);
            }
            $detailed = $this->households->findDetailed($householdId) ?? throw HttpException::notFound();
            $house = $this->presenter->household($detailed);
            $person = $this->presenter->member($row);
            $today = new \DateTimeImmutable('today');
            $validTo = $today->modify('+' . $this->settings->int('household_por_validity_days') . ' days');
            if ($house['tenancy_end_date'] !== null && new \DateTimeImmutable((string) $house['tenancy_end_date']) < $validTo) {
                $validTo = new \DateTimeImmutable((string) $house['tenancy_end_date']);
            }
            $snapshot = [
                'name' => $person['name'],
                'relationship' => $person['relationship'],
                'relationship_label' => $person['relationship_label'],
                'dependent_role' => $person['dependent_role'],
                'id_type_label' => $person['id_type_label'],
                'id_masked' => $person['id_masked'],
                'member_since' => substr((string) $person['registered_at'], 0, 10),
                'head_name' => $house['head_name'],
                'household_reference' => $house['reference'],
                'tenancy_reference' => $house['tenancy_reference'],
                'address' => $house['address'],
                'city' => $house['city'],
            ];
            $id = Uuid::v4();
            $token = Hasher::randomToken(32);
            $reference = $this->newReference();
            $this->proofs->insert([
                'id' => $id,
                'reference' => $reference,
                'household_id' => $householdId,
                'member_id' => $memberId,
                'relationship' => $person['relationship'],
                'token_hash' => $this->hasher->lookup($token, Hasher::KIND_TOKEN),
                'token_encrypted' => $this->crypto->encrypt($token),
                'snapshot_encrypted' => $this->crypto->encrypt((string) json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
                'valid_from' => $today->format('Y-m-d'),
                'valid_to' => $validTo->format('Y-m-d'),
                'status' => 'generated',
                'issued_by' => $user->id,
                'issued_by_role' => $role,
                'issued_at' => $this->db->now(),
            ]);
            $proof = $this->proofs->findDetailed($id) ?? throw new \LogicException('Proof not stored.');
            $this->writePdf($proof, $snapshot, $token);
            $this->audit->record('household.member_por.generate', 'household_member_por', $id, context: [
                'household_id' => $householdId,
                'member_id' => $memberId,
                'relationship' => $person['relationship'],
                'by' => $role,
                'valid_to' => $validTo->format('Y-m-d'),
            ]);

            return ['id' => $id, 'reference' => $reference, 'name' => (string) $person['name']];
        });
    }

    /**
     * The PDF of a valid individual proof, counted and audited. $print serves it inline (the
     * browser's viewer prints it); a download is an attachment. Both count as one download.
     *
     * @return array{path: string, name: string}
     */
    public function download(AuthUser $user, string $porId, bool $print = false, string $back = HouseholdService::PAGE): array
    {
        $proof = (Uuid::isValid($porId) ? $this->proofs->findDetailed($porId) : null) ?? throw HttpException::notFound('Proof not found.');
        $this->guard->authorize($user, 'download_member_por', $proof);

        $outcome = $this->db->transaction(function () use ($porId, $proof, $print): array {
            $status = self::liveStatus($proof);
            if ($status !== 'valid') {
                $this->audit->record('household.member_por.download', 'household_member_por', $porId, Audit::OUTCOME_FAILED, context: [
                    'reason' => 'por_' . $status,
                ]);

                return ['error' => $status];
            }
            $relative = $this->ensurePdf($proof);
            $this->proofs->countDownload($porId);
            $this->audit->record('household.member_por.download', 'household_member_por', $porId, context: [
                'household_id' => $proof['household_id'],
                'member_id' => $proof['member_id'],
                'mode' => $print ? 'print' : 'download',
                'download' => (int) $proof['download_count'] + 1,
            ]);

            return ['path' => $this->storage->path($relative), 'name' => $proof['reference'] . '.pdf'];
        });
        if (isset($outcome['error'])) {
            throw ValidationException::withMessage('household', $outcome['error'] === 'revoked'
                ? 'This individual proof of residence was revoked: the person is no longer a member of the household.'
                : 'Only a valid proof of residence can be downloaded. This one has expired: generate a new one.', $back);
        }

        return $outcome;
    }

    /**
     * Public check by token (anonymous; no personal data in the answer or the audit entry).
     *
     * @return array{status: string, reference: string|null, household_reference: string|null, relationship: string|null,
     *     issued_at: string|null, valid_to: string|null, ends_on: string|null, checked_at: string}
     */
    public function lookup(string $input): array
    {
        $token = trim(rawurldecode($input));
        $tokenHash = $this->hasher->lookup($token, Hasher::KIND_TOKEN);

        return $this->db->transaction(function () use ($token, $tokenHash): array {
            $plausible = $token !== '' && strlen($token) <= self::MAX_TOKEN_LENGTH;
            $proof = $plausible ? $this->proofs->findPublicByTokenHash($tokenHash) : null;
            $shown = $proof !== null ? self::present($proof) : null;
            $this->audit->record(
                'household_member_verify.lookup',
                $proof === null ? null : 'household_member_por',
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
                'relationship' => $proof !== null ? (self::RELATIONSHIP_TYPES[(string) $proof['relationship']] ?? null) : null,
                'issued_at' => $shown['issued_at'] ?? null,
                'valid_to' => $shown['valid_to'] ?? null,
                'ends_on' => $shown['ends_on'] ?? null,
                'checked_at' => date('Y-m-d H:i:s'),
            ];
        });
    }

    /**
     * Every individual proof of a household for the head's or the administrator's page (the caller
     * has authorised the household view), with live status and the member's name.
     *
     * @return list<array<string, mixed>>
     */
    public function listForHousehold(string $householdId): array
    {
        return array_map(fn (array $p): array => self::present($p)
            + ['member_name' => $this->crypto->decrypt((string) $p['member_name_encrypted'])], $this->proofs->forHousehold($householdId));
    }

    /**
     * Every individual proof of one membership (a member's own page; the caller has authorised it).
     *
     * @return list<array<string, mixed>>
     */
    public function listForMember(string $memberId): array
    {
        return array_map(static fn (array $p): array => self::present($p), $this->proofs->forMember($memberId));
    }

    /**
     * A proof row as a view may show it (no ciphertext), with its live status.
     *
     * @param array<string, mixed> $proof household_member_por row with household_status and member_status
     * @return array<string, mixed>
     */
    public static function present(array $proof): array
    {
        $status = self::liveStatus($proof);
        $endedOn = match (true) {
            $status === 'revoked' && ($proof['revoked_at'] ?? null) !== null => substr((string) $proof['revoked_at'], 0, 10),
            ($proof['archived_at'] ?? null) !== null && substr((string) $proof['archived_at'], 0, 10) < (string) $proof['valid_to']
                => substr((string) $proof['archived_at'], 0, 10),
            default => (string) $proof['valid_to'],
        };

        return [
            'id' => (string) $proof['id'],
            'reference' => (string) $proof['reference'],
            'member_id' => (string) ($proof['member_id'] ?? ''),
            'relationship' => (string) $proof['relationship'],
            'relationship_label' => HouseholdPresenter::relationshipLabel((string) $proof['relationship'], $proof['dependent_role'] ?? null),
            'live_status' => $status,
            'valid_from' => (string) $proof['valid_from'],
            'valid_to' => (string) $proof['valid_to'],
            'ends_on' => $status === 'valid' ? (string) $proof['valid_to'] : $endedOn,
            'issued_at' => (string) $proof['issued_at'],
            'issued_by_role' => (string) ($proof['issued_by_role'] ?? ''),
            'revocation_reason' => $proof['revocation_reason'] ?? null,
            'download_count' => (int) ($proof['download_count'] ?? 0),
            'last_downloaded_at' => $proof['last_downloaded_at'] ?? null,
        ];
    }

    /**
     * valid while the proof is live, the member still active, the household active and the
     * validity not ended; revoked once the member left or the household was dissolved; expired
     * otherwise (the household was suspended, or the date passed).
     *
     * @param array<string, mixed> $proof
     */
    public static function liveStatus(array $proof): string
    {
        $householdStatus = (string) ($proof['household_status'] ?? 'active');
        if ($proof['status'] === 'revoked' || ($proof['member_status'] ?? 'active') !== 'active' || $householdStatus === 'dissolved') {
            return 'revoked';
        }
        if ($proof['status'] === 'archived' || $householdStatus !== 'active' || (string) $proof['valid_to'] < date('Y-m-d')) {
            return 'expired';
        }

        return 'valid';
    }

    /**
     * The decrypted snapshot of a proof (what it certifies; the masked identity number only).
     *
     * @param array<string, mixed> $proof household_member_por row
     * @return array<string, mixed>
     */
    public function snapshot(array $proof): array
    {
        return (array) json_decode($this->crypto->decrypt((string) $proof['snapshot_encrypted']), true, 8, JSON_THROW_ON_ERROR);
    }

    public function verifyUrl(string $token): string
    {
        return url('/verify/member/' . $token);
    }

    /**
     * What the PDF template receives for a proof and its snapshot.
     *
     * @param array<string, mixed> $proof
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    public function documentData(array $proof, array $snapshot, string $token): array
    {
        return [
            'reference' => (string) $proof['reference'],
            'valid_from' => (string) $proof['valid_from'],
            'valid_to' => (string) $proof['valid_to'],
            'issued_at' => (string) $proof['issued_at'],
            'verify_url' => $this->verifyUrl($token),
        ] + $snapshot;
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
        $this->audit->record('household.member_por.pdf_regenerated', 'household_member_por', (string) $proof['id'], context: ['reason' => $reason]);

        return $relative;
    }

    /**
     * @param array<string, mixed> $proof
     * @param array<string, mixed> $snapshot
     */
    private function writePdf(array $proof, array $snapshot, string $token): string
    {
        $bytes = $this->pdf->render($this->documentData($proof, $snapshot, $token));
        $relative = sprintf('household-por/members/%s/%s.pdf', substr((string) $proof['issued_at'], 0, 4), $proof['reference']);
        $this->storage->put($relative, $bytes);
        $this->proofs->setPdf((string) $proof['id'], $relative, hash('sha256', $bytes));

        return $relative;
    }

    private function newReference(): string
    {
        do {
            $reference = Reference::yearly('MPOR');
        } while ($this->proofs->referenceExists($reference));

        return $reference;
    }
}
