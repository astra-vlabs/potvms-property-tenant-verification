<?php

declare(strict_types=1);

namespace Tests\Unit\Chain;

use App\Services\Chain\MerklePathLayout;
use App\Services\Chain\MerkleVisualiserService;
use App\Services\Chain\ProofService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ChainFixtures;

/**
 * The Merkle visualiser's geometry and words (docs/CHAIN-INTEGRITY.md §7; TC33), on the shared Merkle fixtures
 * (tests/fixtures/merkle, also held by tests/js/merkle-viz.test.mjs): for every leaf of every fixture tree, the drawn
 * path has the leaf, one recomputed node per level and the root on its spine, a sibling for every proof hash on the
 * side the tree puts it, every parent joined to both children, and the siblings plus the leaf covering the whole
 * batch exactly once. The verdict and the masked entry fields are pure too.
 */
final class MerklePathLayoutTest extends TestCase
{
    /**
     * @return array<string, array{0: \stdClass}>
     */
    public static function trees(): array
    {
        $out = [];
        foreach (glob(ChainFixtures::path('merkle/tree-*.json')) ?: [] as $path) {
            $out[basename($path)] = [ChainFixtures::load('merkle/' . basename($path))];
        }

        return $out;
    }

    #[DataProvider('trees')]
    public function testThePathIsATreeFragmentThatCoversTheWholeBatch(\stdClass $case): void
    {
        $count = count($case->leaves);
        foreach ($case->leaves as $i => $leaf) {
            $steps = ProofService::steps($leaf, $case->proofs[$i], $i, $count);
            $tree = MerklePathLayout::build($steps, $leaf, $i, $count);
            $levels = count($steps);
            $this->assertSame($levels, $tree['levels']);

            $spine = array_values(array_filter($tree['nodes'], static fn (array $n): bool => $n['role'] !== 'sibling'));
            $siblings = array_values(array_filter($tree['nodes'], static fn (array $n): bool => $n['role'] === 'sibling'));
            $this->assertCount($levels + 1, $spine);
            $this->assertSame($levels === 0 ? 'root' : 'leaf', $spine[0]['role']);
            $this->assertSame('root', $spine[$levels]['role']);
            $this->assertSame($case->root, $spine[$levels]['hash'], "leaf {$i}: the spine ends at the root");
            $this->assertSame(strtolower($leaf), $spine[0]['hash']);
            $this->assertSame($case->proofs[$i], array_column($siblings, 'hash'), "leaf {$i}: one sibling per proof hash, in order");

            // Root on top, leaf at the bottom, one row per level.
            $this->assertSame(MerklePathLayout::TOP, $spine[$levels]['y']);
            $this->assertSame(MerklePathLayout::TOP + $levels * MerklePathLayout::ROW, $spine[0]['y']);
            foreach ($siblings as $sibling) {
                $this->assertSame($spine[$sibling['level']]['y'], $sibling['y'], 'a sibling sits beside the node it pairs with');
                $step = $steps[$sibling['level']];
                $this->assertSame($step['position'] === 'left' ? 'right' : 'left', $sibling['side']);
                $this->assertContains($sibling['x'], [MerklePathLayout::LEFT, MerklePathLayout::RIGHT]);
            }

            // Every level's edges join its node (and its sibling) to the parent's bottom edge.
            foreach ($steps as $k => $step) {
                $into = array_values(array_filter($tree['edges'], static fn (array $e): bool => $e['level'] === $step['level']));
                $this->assertCount($step['sibling'] === null ? 1 : 2, $into);
                foreach ($into as $edge) {
                    $this->assertSame($k + 1, $edge['step']);
                    $this->assertSame((float) MerklePathLayout::SPINE, (float) $edge['x2']);
                    $this->assertSame($spine[$k + 1]['y'] + $spine[$k + 1]['h'], $edge['y2']);
                    $this->assertSame($spine[$k]['y'], $edge['y1']);
                }
            }

            // The leaf and the siblings' subtrees partition the batch: every entry exactly once.
            $covered = [$i + 1 => 1];
            foreach ($siblings as $sibling) {
                for ($p = $sibling['covers'][0]; $p <= $sibling['covers'][1]; $p++) {
                    $covered[$p] = ($covered[$p] ?? 0) + 1;
                }
            }
            ksort($covered);
            $this->assertSame(range(1, $count), array_keys($covered), "leaf {$i}: every entry of the batch is under the path");
            $this->assertSame([1], array_values(array_unique($covered)), "leaf {$i}: and only once");
            $bottomBox = $levels === 0 ? MerklePathLayout::ROOT_BOX : MerklePathLayout::BOX;
            $this->assertSame(MerklePathLayout::TOP + $levels * MerklePathLayout::ROW + $bottomBox + MerklePathLayout::BOTTOM, $tree['height']);
        }
    }

    public function testShortFormsAndCoverWords(): void
    {
        $hash = '0x' . str_repeat('ab', 32);
        $this->assertSame('0xabab…abab', MerklePathLayout::short($hash, 6, 4));
        $this->assertSame('entry 58', MerklePathLayout::coversText([58, 58]));
        $this->assertSame('entries 1,025–2,000', MerklePathLayout::coversText([1025, 2000]));
        $this->assertSame([1025, 2000], MerklePathLayout::covers(1, 10, 2000));
    }

    public function testTheVerdictFollowsTheProof(): void
    {
        $proof = [
            'batched' => true, 'leaf' => '0x' . str_repeat('1', 64), 'verified' => true, 'problems' => [],
            'batch' => ['status' => 'anchored'], 'anchor' => ['status' => 'confirmed'],
            'on_chain' => ['checked' => true, 'verified' => true],
        ];
        $state = static fn (array $over): string => MerkleVisualiserService::state($over + $proof);
        $this->assertSame(MerkleVisualiserService::PROVEN, $state([]));
        $this->assertSame(MerkleVisualiserService::PROVEN, $state(['on_chain' => ['checked' => false, 'verified' => null]]));
        $this->assertSame(MerkleVisualiserService::CHAIN_REJECTS, $state(['on_chain' => ['checked' => true, 'verified' => false]]));
        $this->assertSame(MerkleVisualiserService::AWAITING_ANCHOR, $state(['anchor' => ['status' => 'submitted']]));
        $this->assertSame(MerkleVisualiserService::AWAITING_ANCHOR, $state(['batch' => ['status' => 'built'], 'anchor' => null]));
        $this->assertSame(MerkleVisualiserService::INVALID, $state(['verified' => false, 'problems' => ['root_mismatch']]));
        $this->assertSame(MerkleVisualiserService::ALTERED, $state(['verified' => false, 'problems' => ['leaf_mismatch', 'root_mismatch']]));
        $this->assertSame(MerkleVisualiserService::ALTERED, $state(['leaf' => null]));
        $this->assertSame(MerkleVisualiserService::NOT_BATCHED, $state(['batched' => false, 'batch' => null, 'anchor' => null]));
    }

    public function testTheEntryFieldsAreInCanonicalOrderWithIdentifiersMasked(): void
    {
        $fields = MerkleVisualiserService::fields([
            't' => 'audit_entry', 'v' => 1,
            'id' => '6abed0c1-4c5d-41af-8eb3-0b8395c7c125',
            'action' => 'tenancy.create',
            'context' => '{"tenancy_id":"bfaa4aa4-bd67-488e-9b18-6f12f0a14550","status":"active"}',
            'user_agent' => ['bytes' => 'ff00'],
            'purpose' => null,
        ]);

        $this->assertSame(['action', 'context', 'id', 'purpose', 't', 'user_agent', 'v'], array_column($fields, 'field'));
        $byField = array_column($fields, null, 'field');
        $this->assertSame(['Internal identifier', 'id'], [$byField['id']['value'], $byField['id']['kind']]);
        $this->assertSame('{"tenancy_id":"[id]","status":"active"}', $byField['context']['value']);
        $this->assertSame(
            ['2 stored bytes that are not UTF-8, committed as hex', 'bytes'],
            [$byField['user_agent']['value'], $byField['user_agent']['kind']],
        );
        $this->assertSame(['null', 'null'], [$byField['purpose']['value'], $byField['purpose']['kind']]);
        $this->assertSame(['1', 'number'], [$byField['v']['value'], $byField['v']['kind']]);
    }
}
