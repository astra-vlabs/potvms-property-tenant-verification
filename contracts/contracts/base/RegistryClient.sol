// SPDX-License-Identifier: UNLICENSED
pragma solidity ^0.8.20;

import {POTVMSRegistry} from "../POTVMSRegistry.sol";

/**
 * @title RegistryClient
 * @author POTVMS
 * @notice Shared access-control plumbing for every POTVMS contract that reads its roles and its
 *         emergency pause from {POTVMSRegistry}. It is abstract and never deployed on its own.
 * @dev Modifier order matters and is the same everywhere: `whenNotPaused` is always listed first,
 *      so a paused system answers every write with {Paused} whoever the caller is. The protective
 *      writes that must work during an incident (revocations, ends, voiding) simply omit it.
 */
abstract contract RegistryClient {
    /// @notice The role registry this contract takes its roles and its pause state from.
    POTVMSRegistry public immutable registry;

    /// @notice The registry is paused; every state-changing function is blocked until it is unpaused.
    error Paused();

    /// @notice The caller is not the registry admin (PLATFORM_ADMIN).
    /// @param caller The address that attempted the call.
    error NotAdmin(address caller);

    /// @notice The caller does not hold the role this function requires.
    /// @param caller The address that attempted the call.
    /// @param required The role the function requires.
    error MissingRole(address caller, POTVMSRegistry.Role required);

    /// @notice The caller is neither an ISSUER nor the PLATFORM_ADMIN.
    /// @param caller The address that attempted the call.
    error NotIssuer(address caller);

    /// @notice A key, hash or commitment argument was zero; zero is reserved for "absent".
    error ZeroValue();

    /// @notice The admin import functions were closed for good by `POTVMSRegistry.sealImports`.
    error ImportsSealed();

    /// @notice A constructor dependency was the zero address.
    error ZeroAddress();

    /// @notice A constructor dependency is wired to a different registry than this contract.
    /// @param dependency The dependency whose registry differs.
    error RegistryMismatch(address dependency);

    /// @notice Blocks the function while the registry is paused.
    modifier whenNotPaused() {
        if (registry.paused()) revert Paused();
        _;
    }

    /// @notice Blocks an admin import function once the registry has sealed imports (§2 C10).
    modifier whenImportsOpen() {
        if (registry.importsSealed()) revert ImportsSealed();
        _;
    }

    /// @notice Restricts the function to the registry admin.
    modifier onlyAdmin() {
        if (!registry.isAdmin(msg.sender)) revert NotAdmin(msg.sender);
        _;
    }

    /// @notice Restricts the function to an ISSUER or the PLATFORM_ADMIN (the system signer).
    modifier onlyIssuer() {
        if (!registry.isIssuer(msg.sender)) revert NotIssuer(msg.sender);
        _;
    }

    /// @notice Restricts the function to holders of one role.
    /// @param role The role the caller must hold.
    modifier onlyRole(POTVMSRegistry.Role role) {
        if (registry.roleOf(msg.sender) != role) revert MissingRole(msg.sender, role);
        _;
    }

    /// @notice Binds the contract to its registry.
    /// @param registry_ The deployed {POTVMSRegistry}.
    constructor(POTVMSRegistry registry_) {
        if (address(registry_) == address(0)) revert ZeroAddress();
        registry = registry_;
    }

    /// @notice Reverts with {ZeroValue} when `value` is zero.
    /// @param value The key or hash to check.
    function _requireNonZero(bytes32 value) internal pure {
        if (value == bytes32(0)) revert ZeroValue();
    }
}
