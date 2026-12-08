<?php

declare(strict_types=1);

namespace App\Services\Chain;

/**
 * Plain words for why a chain write did not go through (docs/CHAIN-ARCHITECTURE.md §16): the contracts' custom
 * error names (decoded reverts, contracts/REASON-CODES.md), the indexer's fixed codes (indexer/src/anchors.js
 * Codes) and the anchor-chain job's own codes. The lifecycle indicator shows this text, never a stack trace;
 * the code itself stays visible next to it for support.
 */
final class ChainErrorText
{
    private const TEXT = [
        // The registry and its clients.
        'Paused' => 'The register is paused for maintenance. Nothing was changed; try again later.',
        'NotAdmin' => 'Only the platform administrator\'s wallet may do this.',
        'NotIssuer' => 'Only the POTVMS issuer may do this.',
        'RoleAlreadyAssigned' => 'This wallet already holds a role on chain.',
        'NoRoleAssigned' => 'This wallet holds no role on chain.',
        'ImportsSealed' => 'Pre-chain history can no longer be imported.',
        'MissingRole' => 'Your wallet does not hold the role this step needs on chain.',
        // Properties.
        'PropertyExists' => 'This property is already on chain.',
        'PropertyNotFound' => 'This property is not on chain yet.',
        'StandAlreadyRegistered' => 'Another property with this stand number is already on chain.',
        'NotManager' => 'Only the property\'s managing landlord may do this.',
        'AlreadyEndorsed' => 'This property is already endorsed on chain.',
        'EndorsementMismatch' => 'The property changed since the page was shown, so the endorsement was refused.',
        // Tenancies.
        'TenancyExists' => 'This tenancy is already on chain.',
        'UnknownProperty' => 'The property is not on chain yet.',
        'NotPropertyManager' => 'Only the property\'s managing landlord may propose a tenancy.',
        'PropertyNotEndorsed' => 'The property is not endorsed by the council on chain yet.',
        'InvalidTenant' => 'The tenant\'s wallet does not hold the tenant role on chain.',
        'InvalidDateRange' => 'The tenancy\'s end date is not after its start date.',
        'TenancyNotProposed' => 'There is no open proposal for this tenancy on chain.',
        'TenancyNotActive' => 'The tenancy is not active on chain.',
        'NotTenancyTenant' => 'Only the tenant named in the proposal can confirm it. Check the account selected in MetaMask.',
        'NotTenancyParty' => 'Only the landlord or the tenant of this tenancy may do this.',
        'ProposalMismatch' => 'The tenancy changed since it was proposed, so the confirmation was refused.',
        'ProposerNotManager' => 'The landlord who proposed this no longer manages the property.',
        'TenancyLapsed' => 'The tenancy\'s term has already ended.',
        'TenancyOverlap' => 'Another active tenancy already occupies this space for these dates.',
        'SpaceFull' => 'This space already holds the most tenancies the register allows.',
        'InvalidRenewal' => 'A renewal can only keep or extend a fixed term that has not lapsed.',
        // Certificates.
        'CertificateExists' => 'This certificate is already on chain.',
        'CertificateNotValid' => 'The certificate is not valid on chain any more.',
        'CertificateOutlivesTenancy' => 'The certificate would outlive the tenancy it certifies.',
        // ZRP access.
        'RequestExists' => 'This request is already on chain.',
        'NotPending' => 'This request has already been decided.',
        'SelfDecision' => 'A supervisor cannot decide a request they made themselves.',
        'WrongInstitution' => 'Only a supervisor of the requesting officer\'s institution may do this.',
        'RequestMismatch' => 'The request changed since it was made, so the decision was refused.',
        'OfficerNotActive' => 'The requesting officer no longer holds the officer role.',
        'AccessNotActive' => 'This access grant is not active.',
        'InvalidExpiry' => 'The expiry is outside what the register allows (at most 30 days).',
        'InvalidScope' => 'The scope is not a part of what was requested.',
        // The indexer (settlement of a mined transaction).
        'reverted' => 'The transaction was mined but the contract refused it. Nothing was changed.',
        'out_of_gas' => 'The transaction ran out of gas. Nothing was changed; try again.',
        'sender_unbound' => 'The account that should sign this has no linked wallet.',
        'sender_mismatch' => 'The transaction was sent from another wallet than the one linked to the account.',
        'contract_mismatch' => 'The transaction went to another contract than the one prepared.',
        'function_mismatch' => 'The transaction called another function than the one prepared.',
        'calldata_mismatch' => 'The transaction carried other data than the page prepared.',
        'calldata_missing' => 'The prepared call was not recorded, so the transaction cannot be checked.',
        'content_missing' => 'The commitment was not recorded, so the transaction cannot be checked.',
        'content_mismatch' => 'The transaction committed another record than the one prepared.',
        'digest_mismatch' => 'The transaction pinned other terms than the page showed.',
        'event_missing' => 'The transaction did not emit the expected event.',
        'key_mismatch' => 'The transaction concerned another record.',
        'tx_dropped' => 'The chain never received this transaction. Send it again.',
        'chain_reset' => 'The development chain was reset since this was sent. Prepare it again.',
        'chain_redeployed' => 'The contracts were redeployed since this was sent. Prepare it again.',
        'chain_reorg' => 'The block with this transaction was replaced. Prepare it again.',
        // POTVMS itself.
        'superseded' => 'A newer attempt replaced this one.',
        'bridge_unavailable' => 'The chain service is not reachable right now; this is queued and will be retried.',
        'chain_unavailable' => 'The chain is not reachable right now; this is queued and will be retried.',
        'binding_missing' => 'The wallet has no signed binding, so no role can be granted to it.',
        'binding_changed' => 'The wallet was unlinked or replaced before this went out.',
        'already_done_untraced' => 'The chain already shows this change, but not the transaction that made it.',
        'already_anchored' => 'Another record of POTVMS already holds this transaction.',
        'role_mismatch' => 'The wallet holds another role on chain than the one to grant.',
        'record_mismatch' => 'The chain holds another version of this record.',
        'stale_chain' => 'This was prepared for an earlier instance of the chain. Prepare it again.',
        'user_rejected' => 'You declined the request in your wallet. Nothing was sent.',
        // CHAIN-ARCHITECTURE.md §18.
        'tx_unknown' => 'The chain does not know this transaction (yet). If your wallet has just sent it, try again in a moment.',
        'tx_mismatch' => 'That transaction is not this step\'s: it was not sent from your linked wallet to this contract with this exact call.',
        'tx_released' => 'The transaction recorded here belonged to another step. Send this step from your own wallet again.',
        'sender_mismatch' => 'The transaction was not sent from the wallet linked to the account. Send it again from that wallet.',
        'sender_unbound' => 'The account has no linked wallet any more, so the transaction cannot be attributed to it.',
        'calldata_mismatch' => 'The transaction did not carry exactly this step\'s call. Send it again as offered.',
        'tenancy_term_behind' => 'The certificate runs past the end date the chain holds for its tenancy. It waits until the'
            . ' landlord signs the tenancy\'s renewal on chain, then goes out by itself.',
    ];

    /**
     * The sentence for a revert name or a fixed code (null for none).
     */
    public static function for(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }
        if (isset(self::TEXT[$code])) {
            return self::TEXT[$code];
        }

        return preg_match('/^[A-Z][A-Za-z0-9]*$/D', $code) === 1
            ? 'The contract refused this (' . $code . '). Nothing was changed.'
            : 'This did not go through (' . $code . ').';
    }

    /**
     * selector => {name, text} for every custom error of one contract, so wallet.js can decode a revert the
     * wallet reports before anything is sent (a preflight eth_call) without a server round trip.
     *
     * @return array<string, array{name: string, text: string}>
     */
    public static function selectorMap(ChainDeployment $deployment, string $contract): array
    {
        $out = [];
        foreach ($deployment->abi($contract) as $item) {
            if (($item['type'] ?? '') !== 'error' || !is_string($item['name'] ?? null)) {
                continue;
            }
            $out[Abi::selector(Abi::signature($item))] = ['name' => $item['name'], 'text' => (string) self::for($item['name'])];
        }
        ksort($out);

        return $out;
    }
}
