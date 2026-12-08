<?php

declare(strict_types=1);

namespace App\Services\Chain;

/**
 * AnchorService::prepare() cannot create the anchor (docs/CHAIN-ARCHITECTURE.md §16). Nothing was written:
 * the caller's transaction may continue (or roll back) and the page shows the honest state, never an error
 * page. $reason is a stable code for the caller's branching; userMessage() says it in plain words.
 *
 *   chain_disabled        the chain layer is off (ChainMode::enabled() is false)
 *   deployment_missing    no usable deployment (storage/chain/deployment.json missing, other chain, guard)
 *   wallet_unbound        a Path A action, and the acting user has linked no wallet (/account/wallet)
 *   role_pending          the acting user's wallet has no role on chain yet (the grant is still settling)
 *   actor_required        a Path A action without an acting user
 *   counterparty_unbound  the other party a Path A call names (the tenant of a proposal) has no wallet
 *   counterparty_role_pending  that party's wallet does not hold the role the call needs on chain yet
 *   unencodable           the stored record breaks an RCS-1 rule (§3, §12): it cannot be committed as it is
 *   not_on_chain         the commitment this action pins is not confirmed on chain yet (a proposal, a
 *                         request, a property to endorse)
 *   record_changed        the stored record no longer hashes to the commitment it pins: it was edited since
 *                         (a legitimate edit needs a recommit first) or tampered with
 *   schema_superseded     the commitment it pins was made under an older record schema that does not pin what
 *                         POTVMS now requires (a zrp_request v1, before the people it covers were pinned, §18)
 *   proposal_mismatch     the digest POTVMS computes now differs from the one the proposer signed
 *   invalid_option        an $opts value is missing or out of range (a reason code, a scope, an address)
 *   unsupported           the action is not prepared here (audit batches: AuditBatchService)
 *   record_missing        the record does not exist
 */
final class AnchorRefusedException extends \RuntimeException
{
    public const MESSAGES = [
        'chain_disabled' => 'The blockchain layer is switched off on this installation.',
        'deployment_missing' => 'The blockchain contracts are not deployed, so nothing can be anchored right now. The record is saved as usual.',
        'wallet_unbound' => 'This step is signed with your own wallet. Link a wallet to your account first.',
        'role_pending' => 'Your wallet is linked, but its role is still being granted on chain. Try again in a minute.',
        'actor_required' => 'This step must be signed by a person.',
        'counterparty_unbound' => 'The other party has not linked a wallet yet, so this cannot be recorded on chain.',
        'counterparty_role_pending' => 'The other party\'s wallet is linked, but its role is not granted on chain yet. Try again later.',
        'unencodable' => 'This record has a value the chain format cannot commit to, so it cannot be anchored as it is.',
        'not_on_chain' => 'The record this step refers to is not confirmed on chain yet. Try again once it is.',
        'record_changed' => 'This record changed after it was anchored, so it no longer matches its commitment on chain.',
        'schema_superseded' => 'This record was put on chain in an older format that does not pin everything POTVMS now checks'
            . ' (for a police request, the people it covers). It has to be submitted again.',
        'proposal_mismatch' => 'The record no longer matches what was proposed on chain.',
        'invalid_option' => 'This chain step is missing a value it needs.',
        'unsupported' => 'This chain step is not available here.',
        'record_missing' => 'The record does not exist.',
    ];

    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : (self::MESSAGES[$reason] ?? 'The chain step cannot be prepared.'));
    }

    /**
     * Plain words for the page (never a key, a hash or a stack trace).
     */
    public function userMessage(): string
    {
        return self::MESSAGES[$this->reason] ?? 'The chain step cannot be prepared.';
    }
}
