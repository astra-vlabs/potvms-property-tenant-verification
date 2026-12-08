<?php

declare(strict_types=1);

namespace App\Services\Chain\Network;

use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainKeys;

/**
 * The attestation network as nodes and edges (prompt feature 6): who attested what about whom, on chain.
 *
 * NODES are the parties and the records that join them:
 *   platform  POTVMS itself: it issues certificates (Path B) and brought pre-chain history on chain (imports)
 *   council   the council institution whose endorser signed an endorsement (§2 C9)
 *   landlord  the institution that manages a property (a managing agency, or an individual landlord's own)
 *   property  a property record
 *   tenant    a tenant profile
 *
 * EDGES are confirmed on-chain attestations of the running chain instance, aggregated per pair of nodes, and
 * coloured by the record type they commit (property, tenancy, certificate):
 *   landlord → property   anchored, re-committed or transferred (PropertyAnchored, …, PropertyImported)
 *   council  → property   endorsed (PropertyEndorsed; an imported endorsement comes from the platform)
 *   property → tenant     a tenancy both parties attested (TenancyProposed + TenancyConfirmed), or an imported one
 *   platform → tenant     a certificate issued (or imported), and its revocation
 * An edge's count is the number of attestations on that pair; each attestation carries its effective date (the day
 * the fact it attests began: a property's registration, an endorsement, a tenancy's confirmation, a certificate's
 * issue), which the page uses to replay the register's growth. The block that carries it is kept too.
 *
 * HOW EACH ATTESTATION WAS MADE (docs/CHAIN-ARCHITECTURE.md §2 C10, §15 F1): 'attested' (signed by a wallet whose
 * holder proved the key), 'reenacted' (signed with a published development key the demo seed linked: a demo
 * re-enactment, labelled as such everywhere), 'system' (POTVMS's own issuer key, Path B), 'imported' (pre-chain
 * history the administrator imported; drawn dashed) or 'unattributed' (a wallet nobody in POTVMS is linked to).
 *
 * PRIVACY (§18.3, POTVMS.md §9). In MODE_NAMES (the platform administrator, whose register this is) nodes carry the
 * register's names and a link to the record's page. In MODE_ROLES (an oversight auditor) they carry role labels
 * only: "Tenant 12", "Property 4", "Individual landlord 1"; an organisation keeps its name (it is not a person), and
 * nothing links anywhere. Neither mode carries an identity number, an address or a raw id: node and edge ids are
 * graph-local ("n12", "e40").
 *
 * Pure and deterministic: the same rows give the same graph, whatever their order.
 */
final class AttestationGraphBuilder
{
    public const MODE_NAMES = 'names';
    public const MODE_ROLES = 'roles';

    /** Record type => [one, many, categorical slot]. Slots 2–4 pass the all-pairs check (see the view). */
    public const TYPES = [
        'property' => ['Property record', 'Property records', 's4'],
        'tenancy' => ['Tenancy', 'Tenancies', 's2'],
        'certificate' => ['Certificate', 'Certificates', 's3'],
    ];

    /** Node kinds in drawing order. */
    public const KINDS = ['platform', 'council', 'landlord', 'property', 'tenant'];

    public const ORIGINS = ['attested', 'reenacted', 'system', 'imported', 'unattributed'];

    private const PLATFORM = 'platform';
    private const HUB_KINDS = ['platform', 'council', 'landlord'];
    private const HUB_DEGREE = 6;

    private const PROPERTY_ACTIONS = [
        ChainActions::ANCHOR_PROPERTY, ChainActions::IMPORT_PROPERTY, ChainActions::RECOMMIT_PROPERTY,
        ChainActions::TRANSFER_MANAGEMENT, ChainActions::ENDORSE_PROPERTY,
    ];
    private const TENANCY_ACTIONS = [
        ChainActions::PROPOSE_TENANCY, ChainActions::CONFIRM_TENANCY, ChainActions::IMPORT_TENANCY,
        ChainActions::RENEW_TENANCY, ChainActions::END_TENANCY,
    ];
    private const CERTIFICATE_ACTIONS = [
        ChainActions::ISSUE_CERTIFICATE, ChainActions::IMPORT_CERTIFICATE, ChainActions::REVOKE_CERTIFICATE,
    ];

    /**
     * @param list<array<string, mixed>> $anchors AttestationNetworkRepository::confirmedAnchors()
     * @param array{
     *     properties: array<string, array<string, mixed>>,
     *     tenancies: array<string, array<string, mixed>>,
     *     certificates: array<string, array<string, mixed>>,
     *     tenants: array<string, array{user_id?: string|null, name?: string|null}>,
     *     institutions: array<string, array<string, mixed>>,
     *     bindings: array<string, string>
     * } $rows the register rows the anchors are about; tenants[..]['name'] is read only in MODE_NAMES
     * @param (callable(string, string, array<string, mixed>): ?string)|null $link kind, register id, node => href (MODE_NAMES)
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    public static function build(array $anchors, array $rows, string $mode, ?callable $link = null): array
    {
        $names = $mode === self::MODE_NAMES;
        $link = $names ? $link : null;
        // Chain order (block, event, id), whatever order the rows came in: a tenant joins the cluster of the first
        // property the chain linked them to.
        usort($anchors, static fn (array $a, array $b): int => [(int) ($a['block_number'] ?? 0), (int) ($a['log_index'] ?? 0), (string) $a['id']]
            <=> [(int) ($b['block_number'] ?? 0), (int) ($b['log_index'] ?? 0), (string) $b['id']]);

        // Which tenancies both parties (or the import) attested: a proposal alone is one side's claim, not a
        // relationship, and a rejected proposal never became one.
        $attestedTenancies = [];
        foreach ($anchors as $anchor) {
            $attests = in_array($anchor['action'], [ChainActions::CONFIRM_TENANCY, ChainActions::IMPORT_TENANCY], true);
            if ($anchor['record_type'] === 'tenancy' && $attests) {
                $attestedTenancies[(string) $anchor['record_id']] = true;
            }
        }

        /** @var array<string, array<string, mixed>> $nodes key => node */
        $nodes = [];
        /** @var array<string, array<string, mixed>> $edges "type|source|target" => edge */
        $edges = [];
        $twoParty = [];
        foreach ($anchors as $anchor) {
            $action = (string) $anchor['action'];
            $origin = self::originOf($anchor, $rows['bindings'] ?? []);
            $blockDate = self::blockDate($anchor);
            $attestation = [
                'action' => $action,
                'origin' => $origin,
                'block' => isset($anchor['block_number']) ? (int) $anchor['block_number'] : null,
                'tx' => isset($anchor['tx_hash']) ? strtolower((string) $anchor['tx_hash']) : null,
            ];

            switch ($anchor['record_type']) {
                case 'property':
                    if (!in_array($action, self::PROPERTY_ACTIONS, true)) {
                        break;
                    }
                    $property = $rows['properties'][(string) $anchor['record_id']] ?? null;
                    if ($property === null) {
                        break;
                    }
                    $propertyKey = self::propertyNode($nodes, $property, $rows);
                    $created = self::day($property['created_at'] ?? null) ?? $blockDate;
                    if ($action === ChainActions::ENDORSE_PROPERTY) {
                        $council = self::councilNode($nodes, $anchor, $rows);
                        self::attest($edges, 'property', 'endorsed', $council, $propertyKey, $attestation + [
                            'date' => self::day($property['endorsed_at'] ?? null) ?? $blockDate,
                        ]);
                        break;
                    }
                    $landlord = self::institutionNode($nodes, (string) $property['managed_by_institution_id'], 'landlord', $rows);
                    $date = match ($action) {
                        ChainActions::ANCHOR_PROPERTY, ChainActions::IMPORT_PROPERTY => $created,
                        default => max((string) $created, (string) $blockDate),
                    };
                    self::attest($edges, 'property', 'managed', $landlord, $propertyKey, $attestation + ['date' => $date]);
                    if ($action === ChainActions::IMPORT_PROPERTY && self::importedEndorsed($anchor)) {
                        // Endorsed in POTVMS before the chain layer (by the administrator, the blueprint's stand-in):
                        // the import vouches for it, so the edge comes from the platform, dashed.
                        self::platformNode($nodes);
                        self::attest($edges, 'property', 'endorsed', self::PLATFORM, $propertyKey, $attestation + [
                            'date' => self::day($property['endorsed_at'] ?? null) ?? $created,
                        ]);
                    }
                    break;

                case 'tenancy':
                    $tenancyId = (string) $anchor['record_id'];
                    $tenancy = $rows['tenancies'][$tenancyId] ?? null;
                    if (
                        !in_array($action, self::TENANCY_ACTIONS, true) || $tenancy === null || !isset($attestedTenancies[$tenancyId])
                        || ($tenancy['tenant_profile_id'] ?? null) === null
                    ) {
                        break;
                    }
                    $property = $rows['properties'][(string) $tenancy['property_id']] ?? null;
                    if ($property === null) {
                        break;
                    }
                    $propertyKey = self::propertyNode($nodes, $property, $rows);
                    $tenantKey = self::tenantNode($nodes, (string) $tenancy['tenant_profile_id'], $rows, $property);
                    $attested = self::day($tenancy['confirmed_at'] ?? null) ?? self::day($tenancy['start_date'] ?? null) ?? $blockDate;
                    $date = match ($action) {
                        ChainActions::PROPOSE_TENANCY => min((string) (self::day($tenancy['created_at'] ?? null) ?? $attested), (string) $attested),
                        ChainActions::END_TENANCY => self::day($tenancy['ended_at'] ?? null) ?? $blockDate,
                        ChainActions::RENEW_TENANCY => $blockDate,
                        default => $attested,
                    };
                    $edgeKey = self::attest($edges, 'tenancy', 'tenancy', $propertyKey, $tenantKey, $attestation + ['date' => $date]);
                    if (in_array($action, [ChainActions::PROPOSE_TENANCY, ChainActions::CONFIRM_TENANCY], true)) {
                        $twoParty[$edgeKey][$tenancyId][$action] = true;
                    }
                    $edges[$edgeKey]['records'][$tenancyId] = (string) ($tenancy['reference'] ?? '');
                    break;

                case 'certificate':
                    $certificate = $rows['certificates'][(string) $anchor['record_id']] ?? null;
                    if (!in_array($action, self::CERTIFICATE_ACTIONS, true) || $certificate === null) {
                        break;
                    }
                    $tenancy = $rows['tenancies'][(string) ($certificate['tenancy_id'] ?? '')] ?? null;
                    $profile = $certificate['tenant_profile_id'] ?? ($tenancy['tenant_profile_id'] ?? null);
                    if ($profile === null) {
                        break;
                    }
                    $property = $tenancy === null ? null : ($rows['properties'][(string) $tenancy['property_id']] ?? null);
                    self::platformNode($nodes);
                    $tenantKey = self::tenantNode($nodes, (string) $profile, $rows, $property);
                    $date = $action === ChainActions::REVOKE_CERTIFICATE
                        ? (self::day($certificate['revoked_at'] ?? null) ?? $blockDate)
                        : (self::day($certificate['issued_at'] ?? null) ?? $blockDate);
                    $edgeKey = self::attest($edges, 'certificate', 'certificate', self::PLATFORM, $tenantKey, $attestation + ['date' => $date]);
                    $edges[$edgeKey]['records'][(string) $certificate['id']] = (string) ($certificate['reference'] ?? '');
                    // The tenant's latest certificate: its page carries the provenance timeline the node opens.
                    $issued = (string) ($certificate['issued_at'] ?? '');
                    $latest = $nodes[$tenantKey]['certificate'] ?? null;
                    if (isset($certificate['verification_request_id']) && ($latest === null || $issued > $latest['issued_at'])) {
                        $nodes[$tenantKey]['certificate'] = [
                            'issued_at' => $issued,
                            'request_id' => (string) $certificate['verification_request_id'],
                        ];
                    }
                    break;
            }
        }

        foreach ($twoParty as $edgeKey => $tenancies) {
            $edges[$edgeKey]['two_party'] = count(array_filter(
                $tenancies,
                static fn (array $actions): bool => isset($actions[ChainActions::PROPOSE_TENANCY], $actions[ChainActions::CONFIRM_TENANCY]),
            ));
        }

        return self::finish($nodes, $edges, $names, $link);
    }

    /**
     * How one confirmed attestation was made (see the class comment).
     *
     * @param array<string, mixed> $anchor
     * @param array<string, string> $bindings address => binding source
     */
    public static function originOf(array $anchor, array $bindings): string
    {
        $action = (string) $anchor['action'];
        if (str_starts_with($action, 'import_')) {
            return 'imported';
        }
        if (($anchor['signing_path'] ?? 'A') === 'B') {
            return 'system';
        }
        $sender = strtolower((string) ($anchor['tx_from'] ?? ''));

        return match ($bindings[$sender] ?? null) {
            'signature' => 'attested',
            'demo_seed' => 'reenacted',
            default => 'unattributed',
        };
    }

    /**
     * Sort, number, label, measure and link the nodes; freeze the edges.
     *
     * @param array<string, array<string, mixed>> $nodes
     * @param array<string, array<string, mixed>> $edges
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    private static function finish(array $nodes, array $edges, bool $names, ?callable $link): array
    {
        // Edges: attestation dates sorted, origins counted, the style decided.
        foreach ($edges as $key => $edge) {
            $dates = array_map(static fn (array $a): string => (string) $a['date'], $edge['attestations']);
            sort($dates, SORT_STRING);
            $origins = array_fill_keys(self::ORIGINS, 0);
            $blocks = [];
            foreach ($edge['attestations'] as $a) {
                $origins[$a['origin']]++;
                if ($a['block'] !== null) {
                    $blocks[] = $a['block'];
                }
            }
            $edges[$key]['dates'] = $dates;
            $edges[$key]['count'] = count($dates);
            $edges[$key]['first'] = $dates[0] ?? null;
            $edges[$key]['origins'] = array_filter($origins);
            $edges[$key]['imported'] = $origins['imported'] === count($dates);
            $edges[$key]['blocks'] = $blocks === [] ? null : [min($blocks), max($blocks)];
            $edges[$key]['two_party'] ??= 0;
            $edges[$key]['records'] ??= [];
            ksort($edges[$key]['records'], SORT_STRING);
        }

        // Degree (distinct neighbours), per-type counts and the first date of every node.
        foreach ($nodes as $key => $node) {
            $nodes[$key] += ['neighbours' => [], 'counts' => array_fill_keys(array_keys(self::TYPES), 0), 'first' => null];
        }
        foreach ($edges as $edge) {
            foreach ([[$edge['source'], $edge['target']], [$edge['target'], $edge['source']]] as [$a, $b]) {
                $nodes[$a]['neighbours'][$b] = true;
                $nodes[$a]['counts'][$edge['type']] += $edge['count'];
                $nodes[$a]['first'] = $nodes[$a]['first'] === null ? $edge['first'] : min((string) $nodes[$a]['first'], (string) $edge['first']);
            }
        }
        $nodes = array_filter($nodes, static fn (array $n): bool => $n['neighbours'] !== []);

        // Canonical order: kind, then first attested, then the stable key.
        uasort($nodes, static fn (array $a, array $b): int => [array_search($a['kind'], self::KINDS, true), (string) $a['first'], $a['key']]
            <=> [array_search($b['kind'], self::KINDS, true), (string) $b['first'], $b['key']]);

        $number = array_fill_keys(self::KINDS, 0);
        $individual = 0;
        $ids = [];
        $out = [];
        foreach ($nodes as $key => $node) {
            $id = 'n' . (count($out) + 1);
            $ids[$key] = $id;
            $number[$node['kind']]++;
            $degree = count($node['neighbours']);
            $label = $node['label'];
            if (!$names) {
                $label = match ($node['kind']) {
                    'property' => 'Property ' . $number['property'],
                    'tenant' => 'Tenant ' . $number['tenant'],
                    'landlord' => $node['individual'] ? 'Individual landlord ' . (++$individual) : $label,
                    default => $label,
                };
            }
            $out[] = [
                'id' => $id,
                'key' => $key,
                'kind' => $node['kind'],
                'label' => $label,
                'group' => $node['group'],
                'degree' => $degree,
                'counts' => $node['counts'],
                'first' => $node['first'],
                'hub' => in_array($node['kind'], self::HUB_KINDS, true) || $degree >= self::HUB_DEGREE,
                'major' => in_array($node['kind'], self::HUB_KINDS, true),
                'radius' => self::radius($degree),
                'href' => $link === null || $node['ref'] === null ? null : $link($node['kind'], $node['ref'], $node),
                'context' => $names ? $node['context'] : null,
            ];
        }

        $typeOrder = array_flip(array_keys(self::TYPES));
        uasort($edges, static fn (array $a, array $b): int => [$typeOrder[$a['type']], $ids[$a['source']], $ids[$a['target']]]
            <=> [$typeOrder[$b['type']], $ids[$b['source']], $ids[$b['target']]]);
        $frozen = [];
        foreach ($edges as $edge) {
            $frozen[] = [
                'id' => 'e' . (count($frozen) + 1),
                'type' => $edge['type'],
                'kind' => $edge['kind'],
                'source' => $ids[$edge['source']],
                'target' => $ids[$edge['target']],
                'count' => $edge['count'],
                'dates' => $edge['dates'],
                'first' => $edge['first'],
                'origins' => $edge['origins'],
                'imported' => $edge['imported'],
                'two_party' => $edge['two_party'],
                'blocks' => $edge['blocks'],
                // Record references are the administrator's own register; an auditor sees counts only.
                'records' => $names ? array_values(array_filter($edge['records'])) : [],
            ];
        }

        return ['nodes' => $out, 'edges' => $frozen];
    }

    /**
     * The glyph radius (SVG units) for a node of this degree: area grows with the degree, capped for hubs.
     */
    public static function radius(int $degree): float
    {
        return round(min(21.0, 4.5 + 1.9 * sqrt(max(1, $degree))), 1);
    }

    /**
     * Adds one attestation to the edge of that type between two nodes, creating it; returns the edge key.
     *
     * @param array<string, array<string, mixed>> $edges
     * @param array<string, mixed> $attestation
     */
    private static function attest(array &$edges, string $type, string $kind, string $source, string $target, array $attestation): string
    {
        $key = $type . '|' . $kind . '|' . $source . '|' . $target;
        $edges[$key] ??= ['type' => $type, 'kind' => $kind, 'source' => $source, 'target' => $target, 'attestations' => []];
        $edges[$key]['attestations'][] = $attestation;

        return $key;
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     */
    private static function platformNode(array &$nodes): void
    {
        $nodes[self::PLATFORM] ??= [
            'key' => self::PLATFORM, 'kind' => 'platform', 'label' => 'POTVMS platform', 'group' => null, 'ref' => 'platform',
            'individual' => false, 'context' => 'Issues certificates and imported the pre-chain history',
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param array<string, mixed> $rows
     */
    private static function institutionNode(array &$nodes, string $institutionId, string $kind, array $rows): string
    {
        $key = 'inst:' . $institutionId;
        if (!isset($nodes[$key])) {
            $row = $rows['institutions'][$institutionId] ?? null;
            $individual = ($row['type'] ?? null) === 'individual_landlord';
            $nodes[$key] = [
                'key' => $key,
                'kind' => $kind,
                'label' => $row === null ? ($kind === 'council' ? 'Council' : 'Managing institution') : (string) $row['name'],
                // A landlord is the centre of its own portfolio's cluster; a council spans them all.
                'group' => $kind === 'landlord' ? $key : null,
                'ref' => $row === null ? null : $institutionId,
                'individual' => $individual,
                'context' => match (true) {
                    $kind === 'council' => 'Council: endorses properties on chain',
                    $individual => 'Individual landlord',
                    default => 'Managing institution',
                },
            ];
        }

        return $key;
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param array<string, mixed> $anchor
     * @param array<string, mixed> $rows
     */
    private static function councilNode(array &$nodes, array $anchor, array $rows): string
    {
        $institution = $anchor['actor_institution_id'] ?? null;
        if (is_string($institution) && $institution !== '') {
            return self::institutionNode($nodes, $institution, 'council', $rows);
        }
        $nodes['council'] ??= [
            'key' => 'council', 'kind' => 'council', 'label' => 'Council', 'group' => null, 'ref' => null,
            'individual' => false, 'context' => 'Council: endorses properties on chain',
        ];

        return 'council';
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param array<string, mixed> $property
     * @param array<string, mixed> $rows
     */
    private static function propertyNode(array &$nodes, array $property, array $rows): string
    {
        $key = 'property:' . $property['id'];
        if (!isset($nodes[$key])) {
            $stand = ucwords(strtolower(trim((string) ($property['stand_number'] ?? ''))));
            $nodes[$key] = [
                'key' => $key,
                'kind' => 'property',
                'label' => $stand !== '' ? $stand : 'Property',
                'group' => 'inst:' . $property['managed_by_institution_id'],
                'ref' => (string) $property['id'],
                'individual' => false,
                'context' => trim(implode(', ', array_filter([(string) ($property['locality'] ?? ''), (string) ($property['city'] ?? '')]))),
            ];
        }

        return $key;
    }

    /**
     * @param array<string, array<string, mixed>> $nodes
     * @param array<string, mixed> $rows
     * @param array<string, mixed>|null $property the property of the tenancy that brings the tenant in (their cluster)
     */
    private static function tenantNode(array &$nodes, string $profileId, array $rows, ?array $property): string
    {
        $key = 'tenant:' . $profileId;
        $group = $property === null ? null : 'inst:' . $property['managed_by_institution_id'];
        if (!isset($nodes[$key])) {
            $tenant = $rows['tenants'][$profileId] ?? [];
            $name = trim((string) ($tenant['name'] ?? ''));
            $nodes[$key] = [
                'key' => $key,
                'kind' => 'tenant',
                'label' => $name !== '' ? $name : 'Tenant',
                'group' => $group,
                'ref' => isset($tenant['user_id']) ? (string) $tenant['user_id'] : null,
                'individual' => false,
                'context' => 'Tenant',
            ];
        } elseif ($nodes[$key]['group'] === null && $group !== null) {
            $nodes[$key]['group'] = $group;
        }

        return $key;
    }

    /**
     * @param array<string, mixed> $anchor
     */
    private static function importedEndorsed(array $anchor): bool
    {
        $args = is_string($anchor['args_json'] ?? null) ? json_decode((string) $anchor['args_json'], true) : null;
        $flag = is_array($args) ? ($args['endorsed'] ?? null) : null;

        return $flag === true || $flag === 'true' || $flag === '1' || $flag === 1;
    }

    /**
     * The Harare calendar day of the anchor's block, or null.
     *
     * @param array<string, mixed> $anchor
     */
    private static function blockDate(array $anchor): ?string
    {
        $timestamp = (int) ($anchor['block_timestamp'] ?? 0);
        if ($timestamp <= 0) {
            return null;
        }
        try {
            return substr((string) ChainKeys::chainToDatetime($timestamp), 0, 10);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function day(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? substr($value, 0, 10) : null;
    }
}
