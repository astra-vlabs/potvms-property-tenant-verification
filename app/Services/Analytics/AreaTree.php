<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * The location hierarchy the insight dashboards filter and drill through: platform → province → district → city
 * → ward or locality (a city has two parallel partitions). Built from a snapshot's areas (institutional pages) or
 * from a landlord's own properties (the landlord's page), with the same keys either way:
 *  - province and district: the name, or AreaTree::UNKNOWN for a city AreaReference does not know;
 *  - city: the city as properties.city stores it;
 *  - ward and locality: "City|Area" (AreaReference::key), so "Avondale" in two cities never merges.
 *
 * Nodes are areas only: no figure, no person. Ids are "level|key".
 */
final class AreaTree
{
    /** The key of a province or district a city's reference row does not give. */
    public const UNKNOWN = '~unknown';

    public const LEVELS = ['platform', 'province', 'district', 'city', 'ward', 'locality'];

    /** How a level reads in a sentence ("By ward"), singular and plural. */
    public const NOUNS = [
        'platform' => ['area', 'areas'],
        'province' => ['province', 'provinces'],
        'district' => ['district', 'districts'],
        'city' => ['city', 'cities'],
        'ward' => ['ward', 'wards'],
        'locality' => ['locality', 'localities'],
    ];

    public const ROOT = 'platform|all';

    /** @var array<string, array{id: string, level: string, key: string, label: string, parent: string|null}> */
    private array $nodes = [];

    /** @var array<string, array<string, list<string>>> parent id → child level → child ids */
    private array $children = [];

    private function __construct()
    {
        $this->add('platform', 'all', 'All areas', null);
    }

    /**
     * The tree of a snapshot's areas (every area the snapshot holds, at every level).
     */
    public static function fromSnapshot(SnapshotSet $set): self
    {
        $tree = new self();
        $order = ['province' => 0, 'district' => 1, 'city' => 2, 'ward' => 3, 'locality' => 4];
        $areas = array_values(array_filter($set->allAreas(), static fn (array $a): bool => isset($order[$a['level']])));
        usort($areas, static fn (array $a, array $b): int => [$order[$a['level']], $a['label']] <=> [$order[$b['level']], $b['label']]);
        foreach ($areas as $a) {
            $parent = match ($a['level']) {
                'province' => self::ROOT,
                'district' => 'province|' . ($a['parent'] !== '' ? $a['parent'] : self::UNKNOWN),
                'city' => 'district|' . ($a['parent'] !== '' ? $a['parent'] : self::UNKNOWN),
                default => 'city|' . $a['parent'],
            };
            $tree->add($a['level'], $a['key'], $a['label'], isset($tree->nodes[$parent]) ? $parent : self::ROOT);
        }

        return $tree;
    }

    /**
     * The tree of a set of properties' areas (a landlord's own portfolio).
     *
     * @param list<array{city: string, locality: string|null, ward: string|null, district: string|null, province: string|null}> $properties
     */
    public static function fromProperties(array $properties): self
    {
        $tree = new self();
        usort($properties, static fn (array $a, array $b): int => [$a['province'] ?? '~', $a['city']] <=> [$b['province'] ?? '~', $b['city']]);
        foreach ($properties as $p) {
            foreach (self::path($p) as $node) {
                $tree->add($node['level'], $node['key'], $node['label'], $node['parent']);
            }
        }

        return $tree;
    }

    /**
     * The nodes a property belongs to, root first (excluding the root): province, district, city, then its ward
     * and its locality when recorded.
     *
     * @param array{city: string, locality: string|null, ward: string|null, district: string|null, province: string|null} $p
     * @return list<array{level: string, key: string, label: string, parent: string}>
     */
    public static function path(array $p): array
    {
        $province = $p['province'] ?? null;
        $district = $p['district'] ?? null;
        $city = (string) $p['city'];
        $provinceKey = $province ?? self::UNKNOWN;
        $districtKey = $district ?? self::UNKNOWN;
        $out = [
            ['level' => 'province', 'key' => $provinceKey, 'label' => $province ?? 'Province not recorded', 'parent' => self::ROOT],
            ['level' => 'district', 'key' => $districtKey, 'label' => $district ?? 'District not recorded', 'parent' => 'province|' . $provinceKey],
            ['level' => 'city', 'key' => $city, 'label' => $city, 'parent' => 'district|' . $districtKey],
        ];
        if (($p['ward'] ?? null) !== null) {
            $out[] = ['level' => 'ward', 'key' => AreaReference::key($city, (string) $p['ward']), 'label' => (string) $p['ward'],
                'parent' => 'city|' . $city];
        }
        if (($p['locality'] ?? null) !== null) {
            $out[] = ['level' => 'locality', 'key' => AreaReference::key($city, (string) $p['locality']), 'label' => (string) $p['locality'],
                'parent' => 'city|' . $city];
        }

        return $out;
    }

    /**
     * @return array{id: string, level: string, key: string, label: string, parent: string|null}|null
     */
    public function node(string $id): ?array
    {
        return $this->nodes[$id] ?? null;
    }

    public function has(string $id): bool
    {
        return isset($this->nodes[$id]);
    }

    /**
     * The direct children of a node at one level (a city's 'ward' or 'locality'; every other node has one child
     * level), in label order.
     *
     * @return list<array{id: string, level: string, key: string, label: string, parent: string|null}>
     */
    public function children(string $id, ?string $level = null): array
    {
        $byLevel = $this->children[$id] ?? [];
        $ids = $level !== null ? ($byLevel[$level] ?? []) : array_merge(...array_values($byLevel ?: [[]]));

        $out = array_map(fn (string $c): array => $this->nodes[$c], $ids);
        usort($out, static fn (array $a, array $b): int => [$a['key'] === self::UNKNOWN, $a['label']] <=> [$b['key'] === self::UNKNOWN, $b['label']]);

        return $out;
    }

    /**
     * The child levels a node has (a city may have both wards and localities).
     *
     * @return list<string>
     */
    public function childLevels(string $id): array
    {
        return array_keys($this->children[$id] ?? []);
    }

    /**
     * The node and its ancestors, root first.
     *
     * @return list<array{id: string, level: string, key: string, label: string, parent: string|null}>
     */
    public function lineage(string $id): array
    {
        $out = [];
        for ($node = $this->nodes[$id] ?? null; $node !== null; $node = $node['parent'] !== null ? $this->nodes[$node['parent']] ?? null : null) {
            array_unshift($out, $node);
        }

        return $out;
    }

    /**
     * Whether $id is $ancestor or lies under it.
     */
    public function within(string $id, string $ancestor): bool
    {
        return in_array($ancestor, array_column($this->lineage($id), 'id'), true);
    }

    /**
     * Every node of one level under $ancestor (default the root), in label order.
     *
     * @return list<array{id: string, level: string, key: string, label: string, parent: string|null}>
     */
    public function descendants(string $level, string $ancestor = self::ROOT): array
    {
        $out = array_values(array_filter(
            $this->nodes,
            fn (array $n): bool => $n['level'] === $level && $this->within($n['id'], $ancestor),
        ));
        usort($out, static fn (array $a, array $b): int => strcmp($a['label'], $b['label']));

        return $out;
    }

    /**
     * The city a node is in (itself for a city, its city for a ward or locality), or null above city level.
     */
    public function cityOf(string $id): ?string
    {
        foreach ($this->lineage($id) as $node) {
            if ($node['level'] === 'city') {
                return $node['key'];
            }
        }

        return null;
    }

    private function add(string $level, string $key, string $label, ?string $parent): void
    {
        $id = $level . '|' . $key;
        if (isset($this->nodes[$id])) {
            return;
        }
        $this->nodes[$id] = ['id' => $id, 'level' => $level, 'key' => $key, 'label' => $label, 'parent' => $parent];
        if ($parent !== null) {
            $this->children[$parent][$level][] = $id;
        }
    }
}
