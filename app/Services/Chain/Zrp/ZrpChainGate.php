<?php

declare(strict_types=1);

namespace App\Services\Chain\Zrp;

use App\Core\Database;
use App\Repositories\ChainAnchorRepository;
use App\Repositories\ChainRecordRepository;
use App\Services\Audit;
use App\Services\Chain\AbiException;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainClients;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainDeploymentException;
use App\Services\Chain\ChainEncodingException;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainMode;
use App\Services\Chain\ChainReader;
use App\Services\Chain\ChainRecordBuilder;
use App\Services\Chain\ChainRpcException;
use App\Services\Chain\ChainUnavailableException;
use App\Services\Chain\RecordCanonicaliser;
use App\Services\InvestigativeAccessService;

/**
 * The chain's say before any investigative case data reaches an officer (docs/CHAIN-ZRP.md; prompt contract 6:
 * "the PHP application calls isAccessActive before releasing any tenancy data to a ZRP officer").
 *
 * With the chain layer on, InvestigativeCaseService asks here AFTER its own checks passed (the officer's own,
 * approved, open, unexpired grant). This asks InvestigativeAccess.isAccessActive(key, requiredScope) with the
 * scope POTVMS is about to show, live, through ChainReader:
 *  - true: the data may be released (the caller audits the view as usual);
 *  - false: withheld, even though POTVMS says approved. The contract says no when the grant was revoked or
 *    expired on chain, was never approved there, the registry is paused, or the officer's wallet lost its
 *    role; a second, best-effort read (paused, statusOf, grantOf) says which, for the page;
 *  - no answer (node down, error, no deployment): withheld too. It FAILS CLOSED.
 *
 * WHO the grant covers is checked too (review finding, CHAIN-ARCHITECTURE.md §18): the request's commitment on
 * chain (zrp_request v2, the grant's docketHash) includes the people the officer asked about. After the chain
 * says yes, the request as POTVMS holds it NOW, subjects included, is recomputed with the confirmed request
 * anchor's salt and compared with that anchor AND with grantOf(key).docketHash read live. Any difference (a
 * subject added, removed or pointed at another person since the officer signed, by the app or by SQL) withholds
 * everything as 'record_changed'; a request committed under schema v1, which never pinned the subjects, is
 * withheld as 'subjects_unpinned'. Only the subject rows that were part of that verified commitment are
 * returned, so the case view releases nobody else.
 *
 * Every refusal is audited as zrp.access.denied_by_chain (reason, record key, the scope bits asked for; never
 * personal data) and thrown as ZrpAccessWithheldException (403).
 *
 * Why this differs from certificates, which degrade open to the POTVMS answer when the chain is unreachable
 * (§7): a certificate check tells a verifier yes or no about a document its holder chose to show them, and
 * refusing to answer would hurt the tenant it is meant to serve, while POTVMS's own answer stays correct and
 * audited. Releasing investigative data discloses a person's identity and address to the police without
 * their knowledge; a wrong release cannot be taken back, while a withheld one is only a delay. So access needs
 * both POTVMS and the chain to say yes, and either one saying no, or not answering, is enough to withhold it.
 */
final class ZrpChainGate
{
    public const AUDIT_ACTION = 'zrp.access.denied_by_chain';

    /** InvestigativeAccess.Status, by value. */
    private const STATUS_NAMES = ['NONE', 'PENDING', 'APPROVED', 'DENIED', 'REVOKED', 'EXPIRED'];

    private const MESSAGES = [
        'unreachable' => 'POTVMS could not reach the blockchain to confirm that this grant is still active, so no case data is'
            . ' shown. Investigative access fails closed: data is released only while the chain confirms the grant. Try'
            . ' again in a moment.',
        'not_on_chain' => 'The blockchain holds no grant for this request, so no case data is shown. With the blockchain layer'
            . ' on, investigative data is released only for grants the InvestigativeAccess contract holds as active.',
        'pending' => 'The blockchain still holds this request as awaiting a decision, so no case data is shown.',
        'denied' => 'The blockchain holds this request as denied, so no case data is shown.',
        'revoked' => 'The blockchain says this grant was revoked, so no case data is shown, whatever POTVMS records.',
        'expired' => 'The blockchain says this grant has expired, so no case data is shown.',
        'paused' => 'The register is paused (an emergency stop), and the contract withholds all investigative access while'
            . ' it is. No case data is shown.',
        'officer_inactive' => 'The contract no longer counts this grant as active: your wallet no longer holds the officer role'
            . ' in your institution on chain. No case data is shown.',
        'scope' => 'The grant on chain does not cover the scope POTVMS would show, so no case data is shown.',
        'record_changed' => 'The request as POTVMS holds it now, including the people it covers, is not the request the officer'
            . ' signed and the chain holds, so no case data is shown. With the blockchain layer on, a grant covers exactly the'
            . ' people recorded on chain with the request; to look up anyone else, submit a new request.',
        'subjects_unpinned' => 'This grant was recorded on chain before POTVMS pinned the people a request covers, so the chain'
            . ' cannot confirm who it is about and no case data is shown. Submit the request again: a new request records its'
            . ' people on chain with it.',
        'inactive' => 'The blockchain does not confirm this grant as active, so no case data is shown.',
    ];

    public function __construct(
        private readonly ChainMode $mode,
        private readonly ChainClients $clients,
        private readonly Audit $audit,
        private readonly Database $db,
        private readonly ChainAnchorRepository $anchors,
        private readonly ChainRecordRepository $records,
        private readonly ChainRecordBuilder $builder,
    ) {
    }

    public function enabled(): bool
    {
        return $this->mode->enabled();
    }

    /**
     * Asks the chain whether the grant is active for the scope about to be shown. Null when the chain layer is
     * off (nothing is asked, nothing changes).
     *
     * @param array<string, mixed> $row the investigative_access_requests row (id, approved_scope)
     * @return array{record_key: string, required_scope: int, subject_ids: list<string>}|null subject_ids: the subject
     *     rows the verified on-chain commitment covers (only these may be shown)
     * @throws ZrpAccessWithheldException
     */
    public function assertActive(array $row): ?array
    {
        if (!$this->mode->enabled()) {
            return null;
        }
        $id = (string) $row['id'];
        try {
            $key = ChainKeys::zrpRequestKey($id);
            $mask = ChainKeys::scopeMask((string) ($row['approved_scope'] ?? ''));
        } catch (ChainEncodingException) {
            $this->withhold($id, 'inactive', '', 0, null);
        }
        try {
            $deployment = $this->clients->deployment();
            $reader = $this->clients->reader();
            $answer = $reader->view($deployment, 'InvestigativeAccess', 'isAccessActive', [$key, $mask]);
        } catch (ChainUnavailableException | ChainRpcException | ChainDeploymentException | AbiException) {
            $this->withhold($id, 'unreachable', $key, $mask, null);
        }
        if (($answer[0] ?? null) !== true) {
            [$reason, $status] = $this->explain($reader, $deployment, $key, $mask);
            $this->withhold($id, $reason, $key, $mask, $status);
        }

        return ['record_key' => $key, 'required_scope' => $mask, 'subject_ids' => $this->pinnedSubjects($reader, $deployment, $id, $key, $mask)];
    }

    /**
     * The subject rows the chain pinned for this request (§18): its confirmed requestAccess anchor on the running
     * chain instance must hold the grant's docketHash as read live, and the request as stored now, subjects
     * included, must recompute to it with that anchor's salt. Withholds ('record_changed', or 'unreachable' when
     * the grant cannot be read) otherwise.
     *
     * @return list<string> subject row ids
     */
    private function pinnedSubjects(ChainReader $reader, ChainDeployment $deployment, string $id, string $key, int $mask): array
    {
        $anchor = $this->anchors->latestCommitmentOf('zrp_request', $id, [ChainActions::REQUEST_ACCESS]);
        if (
            $anchor === null || $anchor['status'] !== 'confirmed'
            || strtolower((string) $anchor['genesis_hash']) !== $deployment->genesisHash()
        ) {
            $this->withhold($id, 'record_changed', $key, $mask, 'APPROVED');
        }
        if ((int) ($anchor['schema_version'] ?? 1) < RecordCanonicaliser::versionOf(RecordCanonicaliser::TYPE_ZRP_REQUEST)) {
            $this->withhold($id, 'subjects_unpinned', $key, $mask, 'APPROVED');
        }
        try {
            $grant = $reader->view($deployment, 'InvestigativeAccess', 'grantOf', [$key])[0] ?? [];
        } catch (ChainUnavailableException | ChainRpcException | AbiException) {
            $this->withhold($id, 'unreachable', $key, $mask, null);
        }
        $committed = strtolower((string) $anchor['content_hash']);
        $docket = is_array($grant) ? strtolower((string) ($grant['docketHash'] ?? '')) : '';
        $row = $this->records->zrpRequest($id);
        try {
            $recomputed = $row === null ? null
                : ChainRecordBuilder::commit($this->builder->zrpRequest($row, (string) $anchor['salt']))['content_hash'];
        } catch (ChainEncodingException | \RuntimeException) {
            // An unencodable row, or a stored value that no longer decrypts: not the request the chain holds.
            $recomputed = null;
        }
        if ($docket !== $committed || $recomputed !== $committed) {
            $this->withhold($id, 'record_changed', $key, $mask, 'APPROVED');
        }

        /** @var array<string, mixed> $row */
        return array_values(array_map(static fn (array $s): string => (string) $s['id'], (array) $row['subjects']));
    }

    /**
     * The message shown for a reason code.
     */
    public static function message(string $reason): string
    {
        return self::MESSAGES[$reason] ?? self::MESSAGES['inactive'];
    }

    /**
     * Why the contract said no, best effort: [reason, statusOf name]. Any failure here leaves the refusal
     * standing with the generic reason.
     *
     * @return array{0: string, 1: string|null}
     */
    private function explain(ChainReader $reader, ChainDeployment $deployment, string $key, int $mask): array
    {
        try {
            if (($reader->view($deployment, 'POTVMSRegistry', 'paused')[0] ?? false) === true) {
                return ['paused', null];
            }
            $status = (int) ($reader->view($deployment, 'InvestigativeAccess', 'statusOf', [$key])[0] ?? 0);
            $name = self::STATUS_NAMES[$status] ?? null;
            if ($name !== 'APPROVED') {
                return [match ($name) {
                    'NONE' => 'not_on_chain',
                    'PENDING' => 'pending',
                    'DENIED' => 'denied',
                    'REVOKED' => 'revoked',
                    'EXPIRED' => 'expired',
                    default => 'inactive',
                }, $name];
            }
            $grant = $reader->view($deployment, 'InvestigativeAccess', 'grantOf', [$key])[0] ?? [];
            $scope = is_array($grant) ? (int) ($grant['scope'] ?? 0) : 0;

            return [$mask !== 0 && ($scope & $mask) !== $mask ? 'scope' : 'officer_inactive', $name];
        } catch (\Throwable) {
            return ['inactive', null];
        }
    }

    /**
     * Audits the refusal (its own transaction: it stands whatever the caller does next) and throws it.
     */
    private function withhold(string $requestId, string $reason, string $key, int $mask, ?string $status): never
    {
        $this->db->transaction(fn () => $this->audit->record(
            self::AUDIT_ACTION,
            InvestigativeAccessService::AUDIT_SUBJECT,
            $requestId,
            Audit::OUTCOME_DENIED,
            InvestigativeAccessService::AUDIT_PURPOSE,
            context: [
                'reason' => $reason,
                'record_key' => $key === '' ? null : $key,
                'required_scope' => $mask,
                'chain_status' => $status,
            ],
        ));

        throw new ZrpAccessWithheldException($reason, self::message($reason), $key, $mask);
    }
}
