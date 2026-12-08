<?php

declare(strict_types=1);

namespace App\Services\Chain\Zrp;

use App\Services\Chain\AnchorRefusedException;
use App\Services\Chain\ChainErrorText;

/**
 * A ZRP step cannot be offered for signing on chain (docs/CHAIN-ZRP.md). Nothing was written for it: the
 * anchor and the step row were rolled back with the exception. $reason is a stable code (an AnchorService
 * refusal, a decoded contract error such as SelfDecision, or one of this module's own), $message the plain
 * words the page shows, $outcome the audit outcome of the refusal (denied for a rule, failed for an outage).
 *
 * Own codes:
 *   self_decision      the supervisor's linked wallet is the wallet that made the request on chain (TC32)
 *   not_on_chain       the step needs the request (or the grant) on chain, and the chain does not hold it
 *   chain_unreachable  the node did not answer the preflight, so nothing can be signed now
 *   chain_error        the node answered the preflight with an error that is not a revert
 *   reverted           the contract would refuse the call, without saying why
 */
final class ZrpChainRefusedException extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly string $outcome = 'denied',
    ) {
        parent::__construct($message);
    }

    public static function fromAnchor(AnchorRefusedException $e): self
    {
        return new self($e->reason, $e->userMessage(), in_array($e->reason, ['deployment_missing'], true) ? 'failed' : 'denied');
    }

    /**
     * The contract would revert the prepared call: $name is the decoded custom error (null when the node
     * gave no revert data).
     */
    public static function reverted(?string $name): self
    {
        $code = $name ?? 'reverted';

        return new self(
            $code,
            'The contract would refuse this transaction, so nothing was prepared: ' . ChainErrorText::for($code === 'reverted' ? 'reverted' : $code),
        );
    }

    public static function unreachable(): self
    {
        return new self(
            'chain_unreachable',
            'The blockchain is not reachable right now, so this step cannot be signed. Nothing was changed; try again in a moment.',
            'failed',
        );
    }

    public static function chainError(): self
    {
        return new self(
            'chain_error',
            'The blockchain node answered with an error, so this step cannot be signed now. Nothing was changed; try again in a moment.',
            'failed',
        );
    }

    public static function selfDecision(): self
    {
        return new self(
            'self_decision',
            'Your linked wallet is the wallet that made this request on chain. The contract refuses any decision, extension'
            . ' or revocation by the requesting officer\'s wallet (SelfDecision), so separation of duties holds on chain'
            . ' as well as in POTVMS. Another supervisor must act.',
        );
    }

    public static function notOnChain(string $message): self
    {
        return new self('not_on_chain', $message);
    }
}
