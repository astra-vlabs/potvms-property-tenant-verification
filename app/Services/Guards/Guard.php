<?php

declare(strict_types=1);

namespace App\Services\Guards;

use App\Core\AuthUser;
use App\Core\HttpException;

/**
 * Record-level authorisation (POTVMS.md §8.3, layer 2). One guard class per entity
 * (PropertyGuard, TenancyGuard, TenantProfileGuard, ...), each with a can() method that
 * answers "may this user perform this ability on this record?".
 *
 * Services call authorize() BEFORE every read or write of a record. RoleMiddleware only
 * proves the role class is right; the guard proves it is the right record.
 */
abstract class Guard
{
    /**
     * @param array<string, mixed> $record the database row being accessed
     */
    abstract public function can(AuthUser $user, string $ability, array $record): bool;

    /**
     * @param array<string, mixed> $record
     * @throws HttpException 403 (audited by the kernel)
     */
    public function authorize(AuthUser $user, string $ability, array $record): void
    {
        if (!$this->can($user, $ability, $record)) {
            throw HttpException::forbidden();
        }
    }
}
