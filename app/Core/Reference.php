<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Human-facing references (internal UUIDs are never shown). Unambiguous alphabet, so they
 * can be read aloud or typed from paper. Uniqueness is enforced by the database.
 *
 *   Reference::make('TN')       → "TN-7K3Q-9XPA"   (tenancy)
 *   Reference::yearly('POR')    → "POR-2026-7K3Q9X" (certificate)
 */
final class Reference
{
    public static function make(string $prefix): string
    {
        return $prefix . '-' . Hasher::randomCode(4) . '-' . Hasher::randomCode(4);
    }

    public static function yearly(string $prefix, int $length = 6): string
    {
        return $prefix . '-' . date('Y') . '-' . Hasher::randomCode($length);
    }
}
