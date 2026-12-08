<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Core\Crypto;
use App\Repositories\InvestigativeChainRepository;
use App\Repositories\UserRepository;
use App\Services\Chain\ChainActions;
use App\Services\InvestigativeAccessService;

/**
 * AccessExtended confirmed (extend_access): the grant's expiry becomes the one the chain holds, and the
 * officer's extension request it was prepared for is approved, as the supervisor who signed it, with their
 * note (docs/CHAIN-ZRP.md; InvestigativeAccessService::applyChainExtension). Idempotent: an extension already
 * recorded (or a grant already that long, e.g. re-enacted history) is left as it is.
 */
final class ExtendAccessEffect extends AbstractChainEffect
{
    use ZrpEffectSupport;

    protected const ACTIONS = [ChainActions::EXTEND_ACCESS];

    public function __construct(
        UserRepository $users,
        private readonly InvestigativeAccessService $access,
        private readonly InvestigativeChainRepository $steps,
        private readonly Crypto $crypto,
    ) {
        parent::__construct($users);
    }

    public function apply(array $anchor, array $event): void
    {
        $expiresAt = self::chainTime(self::uintArg($event, 'expiresAt'));
        $actor = $this->actor($anchor) ?? throw new ChainEffectException('actor_missing', 'The extending supervisor is gone.');
        $step = $this->steps->stepForAnchor((string) $anchor['id']);

        $result = $this->access->applyChainExtension(
            $actor,
            (string) $anchor['record_id'],
            $step === null || $step['extension_id'] === null ? null : (string) $step['extension_id'],
            $expiresAt,
            $step === null ? null : $this->crypto->decryptNullable($step['note_encrypted']),
            self::chainMeta($anchor),
        );
        self::settle($result);
        if ($step !== null && $result === 'applied') {
            $this->steps->markStepApplied((string) $step['id']);
        }
    }
}
