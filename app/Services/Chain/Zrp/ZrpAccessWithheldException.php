<?php

declare(strict_types=1);

namespace App\Services\Chain\Zrp;

use App\Core\HttpException;

/**
 * The chain did not confirm that an investigative grant is active, so no case data is released
 * (ZrpChainGate; docs/CHAIN-ZRP.md). A 403: any caller that does not catch it still fails closed through the
 * kernel's error page. CaseController catches it to show the honest reason on the case page's own layout.
 *
 * $reason: not_on_chain, pending, denied, revoked, expired, paused, officer_inactive (the contract answers
 * APPROVED but not active: the officer's role or the scope), inactive (not explained), unreachable; and, with the
 * chain saying active, record_changed (the request as stored, its people included, is not the one committed on
 * chain) or subjects_unpinned (committed under zrp_request v1, before the people were pinned; §18).
 */
final class ZrpAccessWithheldException extends HttpException
{
    /** @var array<string, mixed>|null the presented request the page may show (the officer's own request) */
    public ?array $request = null;

    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly string $recordKey,
        public readonly int $requiredScope,
    ) {
        parent::__construct(403, $message);
    }

    /**
     * @param array<string, mixed> $request InvestigativeAccessService::presentRequest
     */
    public function withRequest(array $request): self
    {
        $this->request = $request;

        return $this;
    }

    public function unreachable(): bool
    {
        return $this->reason === 'unreachable';
    }
}
