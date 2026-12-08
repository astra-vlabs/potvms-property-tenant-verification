<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

use App\Core\AuthUser;
use App\Repositories\UserRepository;

/**
 * Base for chain effects (ChainEffect): declare the actions an effect handles in ACTIONS, and load the
 * anchor's acting user with actor() to pass to the domain service (its guard decides as it would for a
 * request by that user).
 */
abstract class AbstractChainEffect implements ChainEffect
{
    /** @var list<string> the chain_anchors.action values this effect applies (ChainActions constants) */
    protected const ACTIONS = [];

    public function __construct(protected readonly UserRepository $users)
    {
    }

    public function supports(string $action): bool
    {
        return in_array($action, static::ACTIONS, true);
    }

    /**
     * The anchor's acting user, or null (a Path B anchor made by the system, or an account that is gone).
     *
     * @param array<string, mixed> $anchor
     */
    protected function actor(array $anchor): ?AuthUser
    {
        $id = $anchor['actor_user_id'] ?? null;
        $row = is_string($id) ? $this->users->findAuthRow($id) : null;

        return $row === null ? null : AuthUser::fromRow($row);
    }

    /**
     * An event argument as a lowercase string ('' when absent).
     *
     * @param array<string, mixed> $event
     */
    protected static function arg(array $event, string $name): string
    {
        $value = $event['args'][$name] ?? null;

        return is_scalar($value) ? strtolower((string) $value) : '';
    }
}
