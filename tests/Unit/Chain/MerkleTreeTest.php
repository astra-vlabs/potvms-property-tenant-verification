<?php

declare(strict_types=1);

namespace Tests\Unit\Chain;

use App\Core\Keccak;
use App\Services\Chain\ChainEncodingException;
use App\Services\Chain\MerkleTree;
use App\Services\Chain\RecordCanonicaliser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ChainFixtures;

/**
 * Audit-batch Merkle trees (CHAIN-ARCHITECTURE.md §8): sorted-pair keccak parents, odd nodes promoted,
 * proofs as OpenZeppelin MerkleProof.verify expects them. tests/fixtures/merkle is shared with
 * tests/js/merkle.test.mjs.
 *
 * TC33 (off-chain half): an audit entry's proof validates against its batch root, and a tampered entry,
 * sibling, proof or root does not (merkle/invalid.json). The on-chain half is AuditAnchor.verifyEntry.
 */
final class MerkleTreeTest extends TestCase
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
    public function testTreeMatchesFixture(\stdClass $case): void
    {
        $tree = MerkleTree::fromLeaves($case->leaves);
        $this->assertSame(count($case->leaves), $tree->leafCount());
        $this->assertSame($case->root, $tree->root());
        $this->assertSame($case->levels, $tree->levels());
        $this->assertSame($case->leaves, $tree->leaves());
        foreach ($case->leaves as $i => $leaf) {
            $this->assertSame($case->proofs[$i], $tree->proof($i), 'proof ' . $i);
            $this->assertTrue(MerkleTree::verify($leaf, $case->proofs[$i], $case->root), 'verify ' . $i);
        }
    }

    #[DataProvider('trees')]
    public function testStepsReplayTheProofForTheVisualiser(\stdClass $case): void
    {
        $tree = MerkleTree::fromLeaves($case->leaves);
        foreach ($case->leaves as $i => $leaf) {
            $steps = $tree->steps($i);
            $this->assertCount(count($case->levels) - 1, $steps);
            $node = $leaf;
            $siblings = [];
            foreach ($steps as $level => $step) {
                $this->assertSame($level, $step['level']);
                $this->assertSame($node, $step['node']);
                $this->assertSame($case->levels[$level][$step['index']], $step['node']);
                if ($step['sibling'] === null) {
                    $this->assertNull($step['sibling_index']);
                    $this->assertNull($step['position']);
                    $this->assertSame($node, $step['parent'], 'a promoted node is unchanged');
                } else {
                    $this->assertSame($case->levels[$level][$step['sibling_index']], $step['sibling']);
                    $this->assertSame($step['index'] % 2 === 0 ? 'left' : 'right', $step['position']);
                    $this->assertSame(MerkleTree::hashPair($node, $step['sibling']), $step['parent']);
                    $siblings[] = $step['sibling'];
                }
                $this->assertSame($case->levels[$level + 1][intdiv($step['index'], 2)], $step['parent']);
                $node = $step['parent'];
            }
            $this->assertSame($case->root, $node);
            $this->assertSame($case->proofs[$i], $siblings);
        }
    }

    /**
     * @return array<string, array{0: \stdClass}>
     */
    public static function auditTrees(): array
    {
        return array_filter(self::trees(), static fn (array $c): bool => isset($c[0]->entries));
    }

    /**
     * tree-06 holds stored bytes that are not UTF-8 as {"bytes": hex} (review finding 1): such rows no
     * longer stall their batch.
     */
    #[DataProvider('auditTrees')]
    public function testAuditLeavesAreKeccakOfTheCanonicalAuditEntry(\stdClass $case): void
    {
        foreach ($case->entries as $i => $entry) {
            $record = ChainFixtures::toArray($entry);
            $this->assertSame($case->leaves[$i], RecordCanonicaliser::hashRecord($record));
            $this->assertSame($case->leaves[$i], MerkleTree::leafOf($record));
            $this->assertTrue(MerkleTree::verifyRecord($record, $case->proofs[$i], $case->root));
        }
    }

    public function testAuditTreeFixturesIncludeStoredBytes(): void
    {
        $this->assertArrayHasKey('tree-06-audit-stored-bytes.json', self::auditTrees());
    }

    /**
     * @return array<string, array{0: \stdClass}>
     */
    public static function recordProofChecks(): array
    {
        return ChainFixtures::cases('merkle/invalid.json', 'record_cases');
    }

    /**
     * TC33 with the leaf computed from the entry: an edited entry, or the right entry with the wrong
     * proof, fails; so does a stored-bytes entry after a lossy UTF-8 decode.
     */
    #[DataProvider('recordProofChecks')]
    public function testRecordProofCheck(\stdClass $case): void
    {
        $this->assertSame($case->valid, MerkleTree::verifyRecord(ChainFixtures::toArray($case->entry), $case->proof, $case->root));
    }

    public function testOnlyAuditEntriesAreLeaves(): void
    {
        $institution = RecordCanonicaliser::forInstitution(
            ['id' => '0b8f7c1e-2d3a-4b5c-8d6e-7f8091a2b3c4', 'code' => 'CBZ', 'type' => 'bank', 'access_level' => 'confirmation'],
            str_repeat('ab', 32),
        );
        $this->assertRejected('schema_type', static fn () => MerkleTree::leafOf($institution));
        $this->assertRejected('schema_type', static fn () => MerkleTree::verifyRecord([], [], '0x' . str_repeat('0', 64)));
    }

    /**
     * Review finding 8 pins what a proof does NOT show, so later stages rely on the right checks: an
     * inner node passes verify() (hence verifyRecord), sibling order is not committed, and deleting a row
     * leaves the other proofs valid while the recomputed batch root and count change.
     */
    public function testProofsShowMembershipNotPositionOrCompleteness(): void
    {
        $case = ChainFixtures::load('merkle/tree-07.json');
        $tree = MerkleTree::fromLeaves($case->leaves);
        $inner = $tree->levels()[1][0];
        $this->assertTrue(MerkleTree::verify($inner, array_slice($tree->proof(0), 1), $tree->root()));

        $swapped = $case->leaves;
        [$swapped[0], $swapped[1]] = [$swapped[1], $swapped[0]];
        $this->assertSame($tree->root(), MerkleTree::fromLeaves($swapped)->root());

        $remaining = $case->leaves;
        array_splice($remaining, 5, 1);
        $this->assertTrue(MerkleTree::verify($case->leaves[0], $case->proofs[0], $case->root), 'other proofs stay valid');
        $recomputed = MerkleTree::fromLeaves($remaining);
        $this->assertNotSame($case->root, $recomputed->root(), 'the batch root recomputed from the remaining rows differs');
        $this->assertSame(count($case->leaves) - 1, $recomputed->leafCount());
    }

    /**
     * @return array<string, array{0: \stdClass}>
     */
    public static function proofChecks(): array
    {
        return ChainFixtures::cases('merkle/invalid.json');
    }

    #[DataProvider('proofChecks')]
    public function testProofCheck(\stdClass $case): void
    {
        $this->assertSame($case->valid, MerkleTree::verify($case->leaf, $case->proof, $case->root));
    }

    public function testFixturesCoverTheRequiredTreeSizes(): void
    {
        $sizes = array_map(static fn (array $c): int => count($c[0]->leaves), self::trees());
        foreach ([1, 2, 3, 4, 5, 6, 7, 8, 33] as $n) {
            $this->assertContains($n, $sizes, $n . '-leaf tree');
        }
    }

    public function testOneLeafTreeHasTheLeafAsRootAndAnEmptyProof(): void
    {
        $leaf = '0x' . Keccak::hash('only');
        $tree = MerkleTree::fromLeaves([$leaf]);
        $this->assertSame($leaf, $tree->root());
        $this->assertSame([], $tree->proof(0));
        $this->assertSame([], $tree->steps(0));
        $this->assertTrue(MerkleTree::verify($leaf, [], $leaf));
    }

    public function testHashPairSortsItsInputs(): void
    {
        $a = '0x' . Keccak::hash('a');
        $b = '0x' . Keccak::hash('b');
        $this->assertSame(MerkleTree::hashPair($a, $b), MerkleTree::hashPair($b, $a));
        [$lo, $hi] = strcmp($a, $b) < 0 ? [$a, $b] : [$b, $a];
        $this->assertSame('0x' . Keccak::hash(hex2bin(substr($lo, 2)) . hex2bin(substr($hi, 2))), MerkleTree::hashPair($a, $b));
    }

    public function testUpperCaseHexIsAcceptedAndNormalised(): void
    {
        $case = ChainFixtures::load('merkle/tree-03.json');
        $upper = array_map(static fn (string $h): string => '0x' . strtoupper(substr($h, 2)), $case->leaves);
        $this->assertSame($case->root, MerkleTree::fromLeaves($upper)->root());
        $this->assertTrue(MerkleTree::verify($upper[1], $case->proofs[1], '0x' . strtoupper(substr($case->root, 2))));
        $this->assertRejected('hex', static fn () => MerkleTree::verify($case->leaves[1], $case->proofs[1], strtoupper($case->root)));
    }

    public function testEmptyBatchIsRejected(): void
    {
        $this->assertRejected('empty', static fn () => MerkleTree::fromLeaves([]));
    }

    public function testMalformedHashesAreRejected(): void
    {
        $good = '0x' . Keccak::hash('x');
        $this->assertRejected('hex', static fn () => MerkleTree::fromLeaves(['0x1234']));
        $this->assertRejected('hex', static fn () => MerkleTree::fromLeaves([substr($good, 2)]));
        $this->assertRejected('hex', static fn () => MerkleTree::fromLeaves([$good, 'zz' . substr($good, 2)]));
        $this->assertRejected('hex', static fn () => MerkleTree::verify($good, ['0xabc'], $good));
        $this->assertRejected('hex', static fn () => MerkleTree::fromLeaves([42]));
    }

    public function testProofIndexOutOfRangeIsRejected(): void
    {
        $tree = MerkleTree::fromLeaves(['0x' . Keccak::hash('a'), '0x' . Keccak::hash('b')]);
        $this->assertRejected('index', static fn () => $tree->proof(2));
        $this->assertRejected('index', static fn () => $tree->steps(-1));
    }

    private function assertRejected(string $reason, callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected rejection: ' . $reason);
        } catch (ChainEncodingException $e) {
            $this->assertSame($reason, $e->reason, $e->getMessage());
        }
    }
}
