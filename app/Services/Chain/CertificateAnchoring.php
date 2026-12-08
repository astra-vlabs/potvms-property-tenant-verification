<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\AuthUser;
use App\Repositories\ChainAnchorRepository;
use App\Services\Audit;

/**
 * Certificates on chain (docs/CHAIN-ARCHITECTURE.md §2 C2, C11, §6 Path B, §16). CertificateService calls these
 * hooks INSIDE its own transaction, after its guard and its database write, so a certificate always saves in
 * MySQL first and its chain write is queued with it or not at all (TC35). Everything here is a no-op while the
 * chain layer is off.
 *
 *   issued()   an admin approval issued a certificate: queue CertificateRegistry.issueCertificate (Path B, the
 *              system signer). Its key is keccak256("potvms:certificate:" ‖ verify token) (§2 C2), the one a
 *              bank officer can compute from the QR code alone; the commitment is the salted RCS-1 record of what
 *              the certificate froze at issue.
 *   revoked()  an EXPLICIT revocation: queue revokeCertificate with its reason code, ADMIN_REVOKED (3) for the
 *              administrator's revocation and ADDRESS_CHANGED (2) for a property address edit. Only a certificate
 *              that is on chain (or whose issue has been sent) gets one; one whose issue is still unsent has that
 *              issue withdrawn instead (failed 'superseded', audited chain.anchor.supersede), so the chain never
 *              holds it as valid.
 *
 * What is deliberately NOT queued:
 *   - a revocation because the tenancy ended, terminated or lapsed (CertificateService::revokeForTenancy): the
 *     chain derives it at view time (§2 C11). CertificateRegistry.verify reads REVOKED as soon as the tenancy is
 *     ENDED on chain (the tenancy's own end attestation) or past its end date, and EXPIRED instead when the
 *     certificate had expired first. No transaction and no job can forget it. Until the tenancy's end is on
 *     chain, POTVMS says revoked and the chain still says valid: the IntegrityChecker reports that as
 *     "status pending" while the end is unsettled, and the public page shows both answers honestly;
 *   - an expiry: the chain computes EXPIRED from block.timestamp.
 *
 * AnchorService refusals (no deployment, an unencodable row, …) never undo the certificate: the refusal is
 * audited as chain.anchor.refused with its fixed reason code, and the record stays "not anchored" in the
 * integrity views.
 */
final class CertificateAnchoring
{
    public function __construct(
        private readonly ChainMode $mode,
        private readonly AnchorService $anchors,
        private readonly ChainAnchorRepository $anchorRows,
        private readonly Audit $audit,
    ) {
    }

    /**
     * Queue the issue of a certificate POTVMS has just issued (call inside the issuing transaction).
     */
    public function issued(string $certificateId, ?AuthUser $admin): ?AnchorRequest
    {
        if (!$this->mode->enabled()) {
            return null;
        }

        return $this->prepare(ChainActions::ISSUE_CERTIFICATE, $certificateId, $admin, []);
    }

    /**
     * Queue the explicit revocation of a certificate POTVMS has just revoked, with a ReasonCodes::CERTIFICATE_*
     * code (call inside the revoking transaction). A certificate never anchored needs none.
     */
    public function revoked(string $certificateId, int $reasonCode, ?AuthUser $actor): ?AnchorRequest
    {
        if (!$this->mode->enabled()) {
            return null;
        }
        if (!ReasonCodes::isCertificateRevokeReason($reasonCode)) {
            throw new \InvalidArgumentException('Undefined certificate revocation reason code.');
        }
        $onChain = $this->anchorRows->latestCommitmentOf(
            'certificate',
            $certificateId,
            [ChainActions::ISSUE_CERTIFICATE, ChainActions::IMPORT_CERTIFICATE],
        );
        if ($onChain === null) {
            return null;
        }
        // Revoked before its issue ever left the queue (the chain was down, or it is the same moment): the issue is
        // withdrawn instead, so the chain never holds it as valid, and there is nothing to revoke. (Queuing both
        // would rely on their order, and two anchors made in the same second have no reliable order.)
        if ($onChain['status'] === 'pending' && $onChain['tx_hash'] === null) {
            $closed = $this->anchorRows->supersedeUnsentByKey((string) $onChain['record_key'], [ChainActions::ISSUE_CERTIFICATE]);
            if ($closed !== []) {
                $this->audit->record('chain.anchor.supersede', 'certificate', $certificateId, context: [
                    'action' => ChainActions::ISSUE_CERTIFICATE,
                    'reason' => 'revoked_before_anchoring',
                    'reason_code' => $reasonCode,
                    'anchors' => count($closed),
                ]);

                return null;
            }
        }

        return $this->prepare(ChainActions::REVOKE_CERTIFICATE, $certificateId, $actor, ['reason_code' => $reasonCode]);
    }

    /**
     * A tenancy's renewal is now on chain (the RENEW_TENANCY anchor is being applied): every certificate of it that
     * POTVMS holds valid and whose issue failed because it ran past the term the chain held then
     * (CertificateOutlivesTenancy, e.g. issued after a MySQL-first renewal and failed before the anchor-chain job
     * waited for the renewal, CHAIN-ARCHITECTURE.md §18) is queued for issue again, with a fresh commitment. Call
     * inside the effect's transaction. Returns how many were queued.
     */
    public function requeueAfterRenewal(string $tenancyId, string $genesisHash, ?AuthUser $actor): int
    {
        if (!$this->mode->enabled()) {
            return 0;
        }
        $queued = 0;
        foreach ($this->anchorRows->certificatesWithFailedIssue($tenancyId, $genesisHash, 'CertificateOutlivesTenancy') as $certificateId) {
            $request = $this->prepare(ChainActions::ISSUE_CERTIFICATE, $certificateId, $actor, []);
            if ($request === null) {
                continue;
            }
            $queued++;
            $this->audit->record('chain.anchor.requeue', 'certificate', $certificateId, context: [
                'action' => ChainActions::ISSUE_CERTIFICATE,
                'reason' => 'tenancy_renewed',
                'anchor_id' => $request->id,
            ]);
        }

        return $queued;
    }

    /**
     * The newest chain write about a certificate, for its pages: stage (queued, pending, confirmed, applied,
     * failed), block, transaction and a plain-words error. Null while the layer is off or nothing was anchored.
     *
     * @return array{action: string, stage: string, status: string, tx_hash: string|null, block_number: int|null,
     *     error: string|null, error_text: string|null, created_at: string, confirmed_at: string|null}|null
     */
    public function statusFor(string $certificateId): ?array
    {
        if (!$this->mode->enabled()) {
            return null;
        }
        $anchor = $this->anchorRows->latestFor('certificate', $certificateId);
        if ($anchor === null) {
            return null;
        }
        $error = is_string($anchor['last_error']) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $anchor['last_error']) === 1
            ? $anchor['last_error'] : null;

        return [
            'action' => (string) $anchor['action'],
            'stage' => AnchorLifecycleService::stageOf($anchor),
            'status' => (string) $anchor['status'],
            'tx_hash' => $anchor['tx_hash'] === null ? null : strtolower((string) $anchor['tx_hash']),
            'block_number' => $anchor['block_number'] === null ? null : (int) $anchor['block_number'],
            'error' => $error,
            'error_text' => ChainErrorText::for($error),
            'created_at' => (string) $anchor['created_at'],
            'confirmed_at' => $anchor['confirmed_at'] === null ? null : (string) $anchor['confirmed_at'],
        ];
    }

    /**
     * The certificate's newest system-signed (Path B) chain write as partials/chain-action.php renders it: the page an
     * issue or a revocation saved to follows it live, queued → sent → confirmed, while the worker sends it (§20).
     * Null while the layer is off, or when the certificate has no chain write.
     *
     * @return array<string, mixed>|null AnchorService::viewData()
     */
    public function lifecycle(string $certificateId): ?array
    {
        if (!$this->mode->enabled()) {
            return null;
        }
        // A revocation always follows its issue; created_at has one-second resolution, so a same-second issue and
        // revoke would otherwise tie and the tie-break (a random id) could show the issue.
        $anchor = $this->anchorRows->latestFor('certificate', $certificateId, ChainActions::REVOKE_CERTIFICATE)
            ?? $this->anchorRows->latestFor('certificate', $certificateId);
        $request = $anchor === null ? null : $this->anchors->request((string) $anchor['id']);
        if ($request === null || $request->isUserSigned()) {
            return null;
        }
        $revoke = $request->action === ChainActions::REVOKE_CERTIFICATE;

        return $this->anchors->viewData($request, [
            'title' => $revoke ? 'Revocation on chain' : 'Certificate on chain',
            'lead' => ($revoke
                ? 'POTVMS records the revocation in CertificateRegistry with its own system key.'
                : 'POTVMS anchors the certificate in CertificateRegistry with its own system key: a salted commitment and the '
                    . 'key a verifier computes from the QR code, never personal data.')
                . ' No wallet is needed; this follows it until the chain has confirmed it.',
        ]);
    }

    /**
     * @param array<string, mixed> $opts
     */
    private function prepare(string $action, string $certificateId, ?AuthUser $actor, array $opts): ?AnchorRequest
    {
        try {
            return $this->anchors->prepare($action, ['id' => $certificateId], $actor, $opts);
        } catch (AnchorRefusedException | ChainDeploymentException | AbiException | ChainEncodingException $e) {
            // The certificate is saved whatever the chain does (TC35); why it was not queued is on record.
            $this->audit->record('chain.anchor.refused', 'certificate', $certificateId, Audit::OUTCOME_FAILED, context: [
                'action' => $action,
                'reason' => $e instanceof AnchorRefusedException ? $e->reason : 'unencodable',
            ]);

            return null;
        }
    }
}
