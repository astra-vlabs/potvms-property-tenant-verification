// SPDX-License-Identifier: UNLICENSED
pragma solidity ^0.8.20;

import {MerkleProof} from "@openzeppelin/contracts/utils/cryptography/MerkleProof.sol";
import {POTVMSRegistry} from "./POTVMSRegistry.sol";
import {RegistryClient} from "./base/RegistryClient.sol";

/**
 * @title AuditAnchor
 * @author POTVMS
 * @notice Merkle-batched anchoring of the POTVMS audit trail (docs/CHAIN-ARCHITECTURE.md §5.5, §8).
 *
 * @dev Anchoring every audit row would be absurdly expensive, so rows are batched. A job assigns
 *      each new `audit_logs` row a contiguous sequence number in `audit_merkle_leaves.seq` (§2 C6, C7;
 *      the first is 1), builds a Merkle tree of the leaves and anchors only the root here.
 *
 *      - Leaf = `keccak256(RCS-1 bytes of the audit_entry record)`.
 *      - Tree = OpenZeppelin {MerkleProof} convention: each pair is sorted and hashed as
 *        `keccak256(min(a, b) ‖ max(a, b))`; an odd node is promoted unchanged; a one-leaf tree's
 *        root is the leaf.
 *
 *      SECURITY CLAIM (state it exactly this way): an administrator with full database access can
 *      still alter or delete an audit row, but cannot do so without breaking its Merkle proof
 *      against a root already written to a chain they do not control. Tampering becomes
 *      DETECTABLE (tamper-evident), not impossible (not tamper-proof).
 *
 *      A verifier must compute the leaf itself from a parsed, schema-valid audit_entry record
 *      (`merkle.leafOf` / `MerkleTree` in PHP and JS). {verifyEntry} proves that a 32-byte value is a
 *      node on a path to an anchored root; given a precomputed "leaf" it cannot tell an entry hash
 *      from an inner node (leaves are hashed once, §8), so never accept a leaf, or raw bytes to hash,
 *      from the party being checked.
 *
 *      INCIDENT RESPONSE. Anchored roots are permanent, and a sequence range is never anchored
 *      twice: nothing here lets anyone, the admin included, re-anchor history. If an ISSUER key is
 *      compromised, its batches are bounded by {MAX_BATCH_SIZE}; once the admin has revoked the key,
 *      {voidBatch} flags each rogue batch so that {verifyEntry} refuses it (the flag, the batch and
 *      its {BatchVoided} event stay on chain for good). The sequence simply continues after the
 *      voided range: the batching job numbers new leaves from {nextSeq}. A batch anchored by a key
 *      that still holds issuer rights can never be voided.
 */
contract AuditAnchor is RegistryClient {
    /// @notice One anchored batch.
    /// @param fromSeq First audit sequence number in the batch.
    /// @param toSeq Last audit sequence number in the batch.
    /// @param count Number of leaves (`toSeq - fromSeq + 1`).
    /// @param index Position of the batch in anchoring order (0-based).
    /// @param anchoredAt Block time of the anchor.
    /// @param blockNumber Block number of the anchor.
    /// @param anchoredBy The ISSUER or admin address that anchored it.
    /// @param voided True once {voidBatch} flagged it as rogue ({verifyEntry} then refuses it).
    struct Batch {
        uint64 fromSeq;
        uint64 toSeq;
        uint32 count;
        uint32 index;
        uint64 anchoredAt;
        uint64 blockNumber;
        address anchoredBy;
        bool voided;
    }

    /// @notice Largest number of audit entries one batch may cover (bounds a rogue batch's reach).
    uint32 public constant MAX_BATCH_SIZE = 10_000;

    /// @notice The sequence number the next batch must start at (contiguity; starts at 1).
    uint64 public nextSeq = 1;

    mapping(bytes32 root => Batch batch) private _batches;
    bytes32[] private _roots;

    /// @notice A batch root was anchored.
    /// @param root The Merkle root.
    /// @param index The batch's position in anchoring order (0-based).
    /// @param fromSeq First sequence number covered.
    /// @param toSeq Last sequence number covered.
    /// @param count Number of leaves.
    event BatchAnchored(bytes32 indexed root, uint256 indexed index, uint64 fromSeq, uint64 toSeq, uint32 count);

    /// @notice The admin flagged a batch anchored by a since-revoked key as rogue.
    /// @param root The Merkle root.
    /// @param anchoredBy The key that anchored it.
    /// @param by The admin that voided it.
    event BatchVoided(bytes32 indexed root, address indexed anchoredBy, address indexed by);

    /// @notice The root is already anchored.
    /// @param root The Merkle root.
    error RootAlreadyAnchored(bytes32 root);

    /// @notice The batch does not start where the previous one ended.
    /// @param expectedFromSeq The sequence number the batch must start at.
    /// @param fromSeq The sequence number given.
    error NonContiguousBatch(uint64 expectedFromSeq, uint64 fromSeq);

    /// @notice The range is empty or reversed, `count` does not equal `toSeq - fromSeq + 1`, or it
    ///         exceeds {MAX_BATCH_SIZE}.
    /// @param fromSeq First sequence number given.
    /// @param toSeq Last sequence number given.
    /// @param count Leaf count given.
    error InvalidBatchRange(uint64 fromSeq, uint64 toSeq, uint32 count);

    /// @notice No batch is anchored under this root.
    /// @param root The Merkle root.
    error UnknownBatch(bytes32 root);

    /// @notice The batch is already voided.
    /// @param root The Merkle root.
    error BatchAlreadyVoided(bytes32 root);

    /// @notice The key that anchored the batch still holds issuer rights; revoke it before voiding.
    /// @param root The Merkle root.
    /// @param anchoredBy The anchoring key.
    error AnchorerStillIssuer(bytes32 root, address anchoredBy);

    /// @notice Binds the contract to the registry.
    /// @param registry_ The deployed {POTVMSRegistry}.
    constructor(POTVMSRegistry registry_) RegistryClient(registry_) {}

    /**
     * @notice Anchors the Merkle root of audit entries `fromSeq..toSeq`. ISSUER or PLATFORM_ADMIN;
     *         blocked while paused. Batches must be contiguous: `fromSeq` must equal {nextSeq}.
     * @param root The Merkle root; non-zero and not anchored before.
     * @param fromSeq First sequence number in the batch.
     * @param toSeq Last sequence number in the batch.
     * @param count Number of leaves; must equal `toSeq - fromSeq + 1` and not exceed {MAX_BATCH_SIZE}.
     */
    function anchorBatch(bytes32 root, uint64 fromSeq, uint64 toSeq, uint32 count)
        external
        whenNotPaused
        onlyIssuer
    {
        _requireNonZero(root);
        if (_batches[root].blockNumber != 0) revert RootAlreadyAnchored(root);
        if (fromSeq != nextSeq) revert NonContiguousBatch(nextSeq, fromSeq);
        if (toSeq < fromSeq || uint256(toSeq) - fromSeq + 1 != count || count > MAX_BATCH_SIZE) {
            revert InvalidBatchRange(fromSeq, toSeq, count);
        }

        uint256 index = _roots.length;
        _batches[root] = Batch({
            fromSeq: fromSeq,
            toSeq: toSeq,
            count: count,
            index: uint32(index),
            anchoredAt: uint64(block.timestamp),
            blockNumber: uint64(block.number),
            anchoredBy: msg.sender,
            voided: false
        });
        _roots.push(root);
        nextSeq = toSeq + 1;

        emit BatchAnchored(root, index, fromSeq, toSeq, count);
    }

    /**
     * @notice Flags a batch anchored by a since-revoked key as rogue, so that {verifyEntry} refuses it.
     *         Admin only; allowed while paused (incident response). The batch, its sequence range and
     *         its root stay recorded for good and can never be anchored again; {nextSeq} is unchanged.
     * @param root The Merkle root; its anchoring key must no longer hold issuer rights.
     */
    function voidBatch(bytes32 root) external onlyAdmin {
        Batch storage b = _batches[root];
        if (b.blockNumber == 0) revert UnknownBatch(root);
        if (b.voided) revert BatchAlreadyVoided(root);
        if (registry.isIssuer(b.anchoredBy)) revert AnchorerStillIssuer(root, b.anchoredBy);
        b.voided = true;
        emit BatchVoided(root, b.anchoredBy, msg.sender);
    }

    /**
     * @notice Proves that `leaf` belongs to the anchored batch `root` (TC33). A free view call.
     * @param leaf The audit entry's leaf hash, computed by the caller from its parsed canonical record.
     * @param proof Sibling hashes from the leaf up to the root (sorted-pair convention).
     * @param root The batch root.
     * @return True if `root` was anchored, is not voided, and the proof is valid; false otherwise
     *         (including an unanchored root).
     */
    function verifyEntry(bytes32 leaf, bytes32[] calldata proof, bytes32 root) external view returns (bool) {
        Batch storage b = _batches[root];
        if (b.blockNumber == 0 || b.voided) return false;
        return MerkleProof.verifyCalldata(proof, root, leaf);
    }

    /// @notice Whether `root` has been anchored (a voided batch stays anchored; see {batchOf}).
    /// @param root The Merkle root.
    /// @return True if anchored.
    function isAnchored(bytes32 root) external view returns (bool) {
        return _batches[root].blockNumber != 0;
    }

    /// @notice The anchored batch for `root` (all zero if not anchored).
    /// @param root The Merkle root.
    /// @return The batch record.
    function batchOf(bytes32 root) external view returns (Batch memory) {
        return _batches[root];
    }

    /// @notice Number of batches anchored so far.
    /// @return The batch count.
    function batchCount() external view returns (uint256) {
        return _roots.length;
    }

    /// @notice The root of the batch at `index` in anchoring order.
    /// @param index The 0-based batch index; must be below {batchCount}.
    /// @return The Merkle root.
    function rootAt(uint256 index) external view returns (bytes32) {
        return _roots[index];
    }
}
