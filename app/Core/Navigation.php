<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Per-role workspace menus (POTVMS.md §7), loaded from config/navigation.php.
 *
 * Hiding a menu item is not an access control; RoleMiddleware and the record guards are.
 * The menu only shows what the role is allowed to reach. An item with 'institution_types' is shown only
 * to a user whose institution is one of those types (e.g. the verifier's "Insights" for a bank or ZIMRA,
 * not a school: AnalyticsGuard refuses the others anyway).
 */
final class Navigation
{
    /**
     * @param array<string, list<array{label: string, path: string, icon?: string, disabled?: bool, group?: string,
     *     institution_types?: list<string>}>> $menus keyed by role key
     */
    public function __construct(private readonly array $menus)
    {
    }

    /**
     * Menu items for a user's role key (e.g. "institution.supervisor").
     *
     * @return list<array{label: string, path: string, icon?: string, disabled?: bool, group?: string}>
     */
    public function for(AuthUser $user): array
    {
        $items = array_filter(
            $this->menus[$user->roleKey()] ?? [],
            static fn (array $item): bool => !isset($item['institution_types'])
                || in_array($user->institutionType, $item['institution_types'], true),
        );

        return array_values(array_map(static function (array $item): array {
            unset($item['institution_types']);

            return $item;
        }, $items));
    }
}
