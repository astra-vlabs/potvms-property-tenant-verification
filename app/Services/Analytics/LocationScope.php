<?php

declare(strict_types=1);

namespace App\Services\Analytics;

/**
 * A dashboard's location filter, resolved against the areas the viewer may see (TC56).
 *
 * The filter is a GET query: province, district, city and then ward OR locality (names as the pages show them),
 * plus "by" (a city's partition: ward or locality). Parameters are applied from the top down; one that does not
 * name an area inside the current one is ignored, so a stale district left over after the province changed, an
 * area outside the viewer's scope (another council's ward, a landlord's competitor's city) or an invented name
 * simply leaves the filter at the last valid level. Nothing outside $root can ever be selected.
 *
 * Beside the selected area it says what the "By location" section compares: the next level down that has more
 * than one area (a province with one district and one city goes straight to the city's wards), or, at a ward or
 * locality, its siblings in the same city.
 */
final class LocationScope
{
    /** The query parameters, in hierarchy order (ward and locality are alternatives under a city). */
    public const PARAMS = ['province', 'district', 'city', 'ward', 'locality'];

    /** Validation rules for the controllers (every insight page accepts the same filter). */
    public const RULES = [
        'province' => 'nullable|string|max:80',
        'district' => 'nullable|string|max:80',
        'city' => 'nullable|string|max:80',
        'ward' => 'nullable|string|max:80',
        'locality' => 'nullable|string|max:120',
        'area' => 'nullable|string|max:130',
        'by' => 'nullable|in:ward,locality',
        'rank' => 'nullable|string|max:40',
        'trend' => 'nullable|string|max:40',
    ];

    /** @var array{id: string, level: string, key: string, label: string, parent: string|null} */
    public readonly array $node;

    /** 'children' (the next level down), 'siblings' (a ward or locality among its city's others) or 'none'. */
    public readonly string $mode;

    /** The level the section compares ('ward', 'city', ...), or null when there is nothing to compare. */
    public readonly ?string $level;

    /** The area the compared areas belong to (the scope, or a ward's city in siblings mode). */
    public readonly string $parentId;

    /** @var list<array{id: string, level: string, key: string, label: string, parent: string|null}> */
    public readonly array $areas;

    /** The partition chosen at a city ('ward' or 'locality'), or null when not at a city. */
    public readonly ?string $partition;

    /** @var list<string> the partitions available at that city */
    public readonly array $partitions;

    /**
     * @param array<string, mixed> $params validated GET input
     */
    public function __construct(public readonly AreaTree $tree, array $params, public readonly string $root = AreaTree::ROOT)
    {
        // The filter form's last select names a ward or a locality in one value ("ward:Ward 17").
        $area = (string) ($params['area'] ?? '');
        if (preg_match('/^(ward|locality):(.+)$/', $area, $m) === 1) {
            $params['ward'] = $m[1] === 'ward' ? $m[2] : null;
            $params['locality'] = $m[1] === 'locality' ? $m[2] : null;
        }
        $current = $root;
        foreach (self::PARAMS as $param) {
            $value = trim((string) ($params[$param] ?? ''));
            if ($value === '') {
                continue;
            }
            $key = $param === 'ward' || $param === 'locality'
                ? AreaReference::key((string) ($tree->cityOf($current) ?? ''), $value)
                : $value;
            $id = $param . '|' . $key;
            if ($tree->has($id) && $tree->within($id, $current) && $id !== $current) {
                $current = $id;
            }
            if ($param === 'ward' && str_starts_with($current, 'ward|')) {
                break; // a ward and a locality are alternatives; the ward wins
            }
        }
        $this->node = (array) $tree->node($current);

        // What the section compares: the next level down with more than one area (single-child levels skipped).
        $by = in_array($params['by'] ?? null, ['ward', 'locality'], true) ? (string) $params['by'] : null;
        $parent = $current;
        $partition = null;
        $partitions = [];
        while (true) {
            $levels = $tree->childLevels($parent);
            if ($levels === []) {
                break;
            }
            $level = $levels[0];
            if (count($levels) > 1 || ($tree->node($parent)['level'] ?? '') === 'city') {
                $partitions = array_values(array_intersect(['ward', 'locality'], $levels));
                $level = $by !== null && in_array($by, $partitions, true) ? $by : self::defaultPartition($tree, $parent, $partitions);
                $partition = $level;
            }
            $children = $tree->children($parent, $level);
            if (count($children) === 1 && $tree->childLevels($children[0]['id']) !== [] && $partition === null) {
                $parent = $children[0]['id'];
                continue;
            }
            break;
        }
        $children = isset($level) && $tree->childLevels($parent) !== [] ? $tree->children($parent, $level) : [];

        if ($children !== []) {
            $this->mode = 'children';
            $this->level = $children[0]['level'];
            $this->parentId = $parent;
            $this->areas = $children;
        } elseif ($current !== $root && $this->node['parent'] !== null) {
            // A ward or locality (or a city with no recorded areas): its siblings, the selected one among them.
            $this->mode = 'siblings';
            $this->level = $this->node['level'];
            $this->parentId = (string) $this->node['parent'];
            $this->areas = $tree->children($this->parentId, $this->node['level']);
        } else {
            $this->mode = 'none';
            $this->level = null;
            $this->parentId = $current;
            $this->areas = [];
        }
        $this->partition = $partition;
        $this->partitions = $partitions;
    }

    public function filtered(): bool
    {
        return $this->node['id'] !== $this->root;
    }

    /**
     * The query string of an area (and the extra parameters to keep), for links and the export.
     *
     * @param array<string, string|null> $keep  e.g. rank, trend
     * @return array<string, string>
     */
    public function query(string $id, array $keep = []): array
    {
        $out = [];
        foreach ($this->tree->lineage($id) as $node) {
            if (!in_array($node['level'], self::PARAMS, true)) {
                continue;
            }
            if ($this->root !== AreaTree::ROOT && !$this->tree->within($node['id'], $this->root)) {
                continue; // a council's page never carries its own city in the query
            }
            if ($node['id'] === $this->root) {
                continue;
            }
            $out[$node['level']] = $node['level'] === 'ward' || $node['level'] === 'locality'
                ? (string) substr($node['key'], strpos($node['key'], '|') + 1)
                : $node['key'];
        }

        return $out + array_filter($keep, static fn (?string $v): bool => $v !== null && $v !== '');
    }

    /**
     * The breadcrumb from the root to the selected area.
     *
     * @return list<array{id: string, level: string, label: string}>
     */
    public function crumbs(): array
    {
        $out = [];
        $inside = false;
        foreach ($this->tree->lineage($this->node['id']) as $node) {
            $inside = $inside || $node['id'] === $this->root;
            if ($inside) {
                $out[] = ['id' => $node['id'], 'level' => $node['level'], 'label' => $node['label']];
            }
        }

        return $out;
    }

    /**
     * The options of the filter's selects: each level's areas under the selection above it (all of them when
     * nothing above is chosen), and which one is selected.
     *
     * @return array<string, array{selected: string, options: list<array{value: string, label: string}>}>
     */
    public function selects(): array
    {
        $lineage = [];
        foreach ($this->tree->lineage($this->node['id']) as $node) {
            $lineage[$node['level']] = $node;
        }
        $out = [];
        $anchor = $this->root;
        $rootLevel = (string) ($this->tree->node($this->root)['level'] ?? 'platform');
        $levels = $rootLevel === 'city' ? ['area'] : ['province', 'district', 'city', 'area'];
        foreach ($levels as $level) {
            if ($level === 'area') {
                $city = isset($lineage['city']) ? 'city|' . $lineage['city']['key'] : null;
                $options = [];
                if ($city !== null) {
                    foreach (['ward' => 'Ward', 'locality' => 'Locality'] as $sub => $word) {
                        foreach ($this->tree->children($city, $sub) as $n) {
                            $options[] = ['value' => $sub . ':' . substr($n['key'], strpos($n['key'], '|') + 1), 'label' => $n['label'],
                                'group' => $word === 'Ward' ? 'Wards' : 'Localities'];
                        }
                    }
                }
                $selected = isset($lineage['ward']) ? 'ward:' . substr($lineage['ward']['key'], strpos($lineage['ward']['key'], '|') + 1)
                    : (isset($lineage['locality']) ? 'locality:' . substr($lineage['locality']['key'], strpos(
                        $lineage['locality']['key'],
                        '|'
                    ) + 1) : '');
                $out['area'] = ['selected' => $selected, 'options' => $options, 'enabled' => $city !== null];
                continue;
            }
            $options = array_map(
                static fn (array $n): array => ['value' => $n['key'], 'label' => $n['label']],
                $this->tree->descendants($level, $anchor),
            );
            $out[$level] = ['selected' => isset($lineage[$level]) ? $lineage[$level]['key'] : '', 'options' => $options, 'enabled' => true];
            if (isset($lineage[$level])) {
                $anchor = $lineage[$level]['id'];
            }
        }

        return $out;
    }

    /**
     * Whether $id is the selected area (siblings mode highlights it).
     */
    public function isSelected(string $id): bool
    {
        return $id === $this->node['id'];
    }

    /**
     * What goes into the audit digest: the resolved filter, never written in clear (TC49, TC57).
     *
     * @return array<string, string>
     */
    public function digestInput(): array
    {
        return ['area' => $this->node['id'], 'by' => (string) $this->partition];
    }

    /**
     * @param list<string> $partitions
     */
    private static function defaultPartition(AreaTree $tree, string $city, array $partitions): string
    {
        if (count($partitions) < 2) {
            return $partitions[0] ?? 'locality';
        }
        // The partition that splits the city into more areas reads better; wards win a tie.
        return count($tree->children($city, 'ward')) >= count($tree->children($city, 'locality')) ? 'ward' : 'locality';
    }
}
