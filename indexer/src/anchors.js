'use strict';

/**
 * Settling 'submitted' chain_anchors rows against what was mined (docs/CHAIN-ARCHITECTURE.md §6,
 * §12, §13, §15). A transaction hash posted by a browser proves nothing on its own: the anchor becomes
 * 'confirmed' only when the mined receipt succeeded, was sent by the expected wallet (for a user-signed
 * anchor: the wallet the acting user bound, always), called the expected function of the expected
 * contract with exactly the calldata PHP recorded (every anchor must record it), committed the anchor's
 * own content_hash, and emitted the expected event for the anchor's record key, as indexed into
 * chain_events.
 *
 * evaluateAnchor() is pure: it takes the anchor row, the receipt, the transaction and the indexed
 * events of that transaction, and returns the outcome. last_error only ever holds a fixed code or
 * a decoded revert name, never personal data.
 */

/** The event each state-changing function emits (one per call), per contract. */
const FUNCTION_EVENTS = {
  POTVMSRegistry: {
    grantRole: 'RoleGranted',
    revokeRole: 'RoleRevoked',
    commitInstitution: 'InstitutionCommitted',
    pause: 'RegistryPaused',
    unpause: 'RegistryUnpaused',
    sealImports: 'ImportsSealed',
    transferAdmin: 'AdminTransferStarted',
    acceptAdmin: 'AdminTransferred',
  },
  PropertyAnchor: {
    anchorProperty: 'PropertyAnchored',
    endorseProperty: 'PropertyEndorsed',
    importProperty: 'PropertyImported',
    recommit: 'PropertyRecommitted',
    transferManagement: 'ManagementTransferred',
  },
  TenancyAttestation: {
    proposeTenancy: 'TenancyProposed',
    confirmTenancy: 'TenancyConfirmed',
    rejectTenancy: 'TenancyRejected',
    endTenancy: 'TenancyEnded',
    recommit: 'TenancyRecommitted',
    importTenancy: 'TenancyImported',
  },
  CertificateRegistry: {
    issueCertificate: 'CertificateIssued',
    revokeCertificate: 'CertificateRevoked',
    importCertificate: 'CertificateImported',
  },
  AuditAnchor: {
    anchorBatch: 'BatchAnchored',
    voidBatch: 'BatchVoided',
  },
  InvestigativeAccess: {
    requestAccess: 'AccessRequested',
    decide: 'AccessDecided',
    extend: 'AccessExtended',
    revoke: 'AccessRevoked',
    expire: 'AccessExpired',
  },
};

/**
 * Functions whose event carries no record key of the anchor (the registry's account and admin
 * operations). Every other function's event must carry chain_anchors.record_key as its first
 * bytes32 argument (the record key, the audit batch root, or the institution key).
 */
const KEYLESS_FUNCTIONS = new Set([
  'POTVMSRegistry.grantRole',
  'POTVMSRegistry.revokeRole',
  'POTVMSRegistry.pause',
  'POTVMSRegistry.unpause',
  'POTVMSRegistry.sealImports',
  'POTVMSRegistry.transferAdmin',
  'POTVMSRegistry.acceptAdmin',
]);

/**
 * The argument through which each content-committing function puts the record's commitment on chain
 * ("r.contentHash" is a member of the tuple argument r). An anchor for one of these functions must hold
 * that very commitment in chain_anchors.content_hash (it is what the IntegrityChecker recomputes), so the
 * indexer compares the two: "confirmed" then means the chain holds the anchored commitment. Functions not
 * listed commit no content of their own (a confirmation pins it through its digest instead).
 */
const CONTENT_ARGUMENTS = {
  'POTVMSRegistry.commitInstitution': 'commitment',
  'PropertyAnchor.anchorProperty': 'contentHash',
  'PropertyAnchor.importProperty': 'contentHash',
  'PropertyAnchor.recommit': 'contentHash',
  'PropertyAnchor.endorseProperty': 'expectedContentHash',
  'TenancyAttestation.proposeTenancy': 'contentHash',
  'TenancyAttestation.recommit': 'contentHash',
  'TenancyAttestation.importTenancy': 'r.contentHash',
  'CertificateRegistry.issueCertificate': 'contentHash',
  'CertificateRegistry.importCertificate': 'contentHash',
  'AuditAnchor.anchorBatch': 'root',
  'InvestigativeAccess.requestAccess': 'docketHash',
};

/** Fixed last_error codes written by the indexer. */
const Codes = {
  UNKNOWN_CONTRACT: 'unknown_contract',
  REVERTED: 'reverted',
  OUT_OF_GAS: 'out_of_gas',
  SENDER_UNBOUND: 'sender_unbound',
  SENDER_MISMATCH: 'sender_mismatch',
  CONTRACT_MISMATCH: 'contract_mismatch',
  FUNCTION_MISMATCH: 'function_mismatch',
  CALLDATA_MISSING: 'calldata_missing',
  CALLDATA_MISMATCH: 'calldata_mismatch',
  CONTENT_MISSING: 'content_missing',
  CONTENT_MISMATCH: 'content_mismatch',
  DIGEST_MISMATCH: 'digest_mismatch',
  EVENT_MISSING: 'event_missing',
  KEY_MISMATCH: 'key_mismatch',
  TX_DROPPED: 'tx_dropped',
  CHAIN_RESET: 'chain_reset',
  CHAIN_REDEPLOYED: 'chain_redeployed',
  CHAIN_REORG: 'chain_reorg',
};

/**
 * Codes that mean the mined transaction is not the anchor's own (another wallet's, another contract's or another
 * call's). A user-signed anchor failed with one of them gives the hash up (store.settleAnchor clears tx_hash), so
 * the step whose transaction it really is can still record it, and the user can send their own (review:
 * transaction-hash squatting; CHAIN-ARCHITECTURE.md §18).
 */
const FOREIGN_TX_CODES = new Set([
  Codes.SENDER_UNBOUND,
  Codes.SENDER_MISMATCH,
  Codes.CONTRACT_MISMATCH,
  Codes.FUNCTION_MISMATCH,
  Codes.CALLDATA_MISMATCH,
]);

const lowerOrNull = (v) => (v ? String(v).toLowerCase() : null);

/**
 * Why the transaction's sender is not acceptable for the anchor, as a fixed code, or null when it is.
 *
 * Path A (user-signed): the sender must be the wallet the acting user (actor_user_id) bound in
 * chain_accounts, ALWAYS (§12 F3). signer_address never replaces that lookup: a row whose
 * signer_address names another wallet than the binding is itself a disagreement (sender_mismatch), and
 * no binding at all is sender_unbound. So a submitter who manages to store a "claimed sender" gains
 * nothing.
 * Path B (system): the sender must be signer_address when PHP recorded it (the bridge's or the seed's
 * signer); without it any sender is accepted, since the contract's own role checks decide who may call.
 * @param {object} anchor normalised chain_anchors row
 * @param {string} sender the mined transaction's sender
 * @param {string|null} boundAddress the acting user's bound wallet (Path A), or null
 * @returns {string|null}
 */
function senderProblem(anchor, sender, boundAddress) {
  const from = lowerOrNull(sender);
  const signer = lowerOrNull(anchor.signerAddress);
  if (anchor.signingPath === 'A') {
    const bound = lowerOrNull(boundAddress);
    if (!bound) {
      return Codes.SENDER_UNBOUND;
    }
    if ((signer && signer !== bound) || from !== bound) {
      return Codes.SENDER_MISMATCH;
    }
    return null;
  }
  if (signer && from !== signer) {
    return Codes.SENDER_MISMATCH;
  }
  return null;
}

/**
 * The commitment a parsed call puts on chain (lowercase hex), or undefined when the function commits
 * no content of its own (CONTENT_ARGUMENTS).
 * @param {string} contractName
 * @param {import('ethers').TransactionDescription} call
 * @returns {string|undefined}
 */
function committedContentOf(contractName, call) {
  const path = CONTENT_ARGUMENTS[`${contractName}.${call.name}`];
  if (!path) {
    return undefined;
  }
  const [name, member] = path.split('.');
  const index = call.fragment.inputs.findIndex((input) => input.name === name);
  if (index === -1) {
    return null;
  }
  let value = call.args[index];
  if (member !== undefined) {
    const inner = call.fragment.inputs[index].components.findIndex((c) => c.name === member);
    value = inner === -1 ? null : value[inner];
  }
  return value === null || value === undefined ? null : String(value).toLowerCase();
}

/**
 * @param {object} anchor normalised chain_anchors row (store.normaliseAnchor)
 * @param {object} p
 * @param {object} p.deployment parsed deployment (deployment.parseDeployment)
 * @param {number} p.chainId
 * @param {string} p.genesisHash
 * @param {{ status: number, from: string, to: string|null, blockNumber: number, gasUsed: number }} p.receipt
 * @param {{ from: string, to: string|null, input: string, gas: number }|null} p.tx
 * @param {number} p.blockTimestamp
 * @param {object[]} p.events chain_events rows of the transaction (store.eventsForTx)
 * @param {string|null} p.boundAddress the wallet the acting user bound (chain_accounts); used for Path A
 * @param {string|null} p.revertName decoded revert reason for a failed receipt
 * @returns {{ status: 'confirmed'|'reverted'|'failed', lastError: string|null, eventId: number|null,
 *   blockNumber: number, blockTimestamp: number, gasUsed: number, chainId: number, genesisHash: string }}
 */
function evaluateAnchor(anchor, p) {
  const base = {
    blockNumber: p.receipt.blockNumber,
    blockTimestamp: p.blockTimestamp,
    gasUsed: p.receipt.gasUsed,
    chainId: p.chainId,
    genesisHash: p.genesisHash,
    eventId: null,
  };
  const fail = (lastError) => ({ ...base, status: 'failed', lastError });

  const contract = p.deployment.byName.get(anchor.contractName);
  if (!contract) {
    return fail(Codes.UNKNOWN_CONTRACT);
  }

  // A reverted transaction changed nothing; the record must never become active on it.
  if (p.receipt.status !== 1) {
    return { ...base, status: 'reverted', lastError: p.revertName || Codes.REVERTED };
  }

  const sender = String(p.receipt.from || (p.tx && p.tx.from) || '').toLowerCase();
  const senderCode = senderProblem(anchor, sender, p.boundAddress);
  if (senderCode !== null) {
    return fail(senderCode);
  }

  const to = String((p.tx && p.tx.to) || p.receipt.to || '').toLowerCase();
  if (to !== contract.address) {
    return fail(Codes.CONTRACT_MISMATCH);
  }

  const input = String((p.tx && p.tx.input) || '0x').toLowerCase();
  let call = null;
  try {
    call = contract.iface.parseTransaction({ data: input });
  } catch (error) {
    call = null;
  }
  if (!call || call.name !== anchor.functionName) {
    return fail(Codes.FUNCTION_MISMATCH);
  }

  // Every anchor records the calldata PHP meant (§15): Path A, what the page rendered for the wallet
  // (digest-pinned, §12); Path B, what PHP encoded before calling the bridge or the seed script. The mined
  // input must be exactly that: ABI encoding is canonical, so PHP's Abi and the bridge's ethers agree byte
  // for byte, and no argument (a commitment, a reason code, a role, an access level) can have been changed
  // on the way. An anchor without calldata cannot show what it meant, so it never confirms.
  if (!anchor.calldata) {
    return fail(Codes.CALLDATA_MISSING);
  }
  if (input !== anchor.calldata.toLowerCase()) {
    return fail(Codes.CALLDATA_MISMATCH);
  }
  // The commitment on chain must be the anchor's own content_hash (what the IntegrityChecker recomputes).
  const committed = committedContentOf(contract.name, call);
  if (committed !== undefined) {
    if (!anchor.contentHash) {
      return fail(Codes.CONTENT_MISSING);
    }
    if (committed !== anchor.contentHash.toLowerCase()) {
      return fail(Codes.CONTENT_MISMATCH);
    }
  }
  if (anchor.expectedDigest) {
    const index = call.fragment.inputs.findIndex((i) => i.type === 'bytes32' && /^expected\w*Digest$/.test(i.name));
    if (index !== -1 && String(call.args[index]).toLowerCase() !== anchor.expectedDigest.toLowerCase()) {
      return fail(Codes.DIGEST_MISMATCH);
    }
  }

  const expectedEvent = (FUNCTION_EVENTS[contract.name] || {})[call.name];
  const candidates = p.events.filter(
    (e) => e.contractAddress === contract.address && (!expectedEvent || e.eventName === expectedEvent),
  );
  if (candidates.length === 0) {
    return fail(Codes.EVENT_MISSING);
  }
  let event = candidates[0];
  if (!KEYLESS_FUNCTIONS.has(`${contract.name}.${call.name}`)) {
    event = candidates.find((e) => e.recordKey && anchor.recordKey && e.recordKey === anchor.recordKey.toLowerCase());
    if (!event) {
      return fail(Codes.KEY_MISMATCH);
    }
  }

  return {
    ...base,
    status: 'confirmed',
    lastError: null,
    eventId: event.id,
    blockTimestamp: event.blockTimestamp,
  };
}

module.exports = {
  CONTENT_ARGUMENTS,
  Codes,
  FOREIGN_TX_CODES,
  FUNCTION_EVENTS,
  KEYLESS_FUNCTIONS,
  committedContentOf,
  evaluateAnchor,
  senderProblem,
};
