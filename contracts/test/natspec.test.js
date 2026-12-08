const { expect } = require('chai');
const { artifacts } = require('hardhat');

const SOURCES = [
  'contracts/POTVMSRegistry.sol:POTVMSRegistry',
  'contracts/PropertyAnchor.sol:PropertyAnchor',
  'contracts/TenancyAttestation.sol:TenancyAttestation',
  'contracts/CertificateRegistry.sol:CertificateRegistry',
  'contracts/AuditAnchor.sol:AuditAnchor',
  'contracts/InvestigativeAccess.sol:InvestigativeAccess',
  'contracts/base/RegistryClient.sol:RegistryClient',
];

const typeOf = (p) => (p.type.startsWith('tuple') ? `(${p.components.map(typeOf).join(',')})${p.type.slice(5)}` : p.type);
const signature = (item) => `${item.name}(${item.inputs.map(typeOf).join(',')})`;

async function docsOf(fqn) {
  const [source, name] = fqn.split(':');
  const buildInfo = await artifacts.getBuildInfo(fqn);
  const compiled = buildInfo.output.contracts[source][name];
  const metadata = JSON.parse(compiled.metadata);
  return { abi: compiled.abi, userdoc: metadata.output.userdoc || {}, devdoc: metadata.output.devdoc || {} };
}

describe('Documentation and privacy invariants of the contract interfaces', () => {
  it('every contract, function, event and error carries NatSpec, with every parameter and named return documented', async () => {
    const missing = [];
    for (const fqn of SOURCES) {
      const { abi, userdoc, devdoc } = await docsOf(fqn);
      const name = fqn.split(':')[1];
      if (!userdoc.notice) missing.push(`${name}: contract @notice`);
      for (const item of abi) {
        if (!['function', 'event', 'error'].includes(item.type)) continue;
        const sig = signature(item);
        if (item.type === 'function') {
          const notice = (userdoc.methods || {})[sig];
          const stateVariable = (devdoc.stateVariables || {})[item.name];
          if (!(notice && notice.notice) && !stateVariable) missing.push(`${name}.${sig}: @notice`);
          const dev = (devdoc.methods || {})[sig] || {};
          for (const p of item.inputs) if (!(dev.params || {})[p.name]) missing.push(`${name}.${sig}: @param ${p.name}`);
          for (const o of item.outputs.filter((x) => x.name)) if (!(dev.returns || {})[o.name]) missing.push(`${name}.${sig}: @return ${o.name}`);
        } else {
          const bucket = item.type === 'event' ? 'events' : 'errors';
          const user = (userdoc[bucket] || {})[sig];
          const dev = (devdoc[bucket] || {})[sig];
          const u = Array.isArray(user) ? user[0] : user;
          const d = (Array.isArray(dev) ? dev[0] : dev) || {};
          if (!(u && u.notice)) missing.push(`${name}.${sig}: ${item.type} @notice`);
          for (const p of item.inputs) if (!(d.params || {})[p.name]) missing.push(`${name}.${sig}: ${item.type} @param ${p.name}`);
        }
      }
    }
    expect(missing).to.deep.equal([]);
  });

  it('no function, event or error takes or returns a string or dynamic bytes (no personal data on chain)', async () => {
    const strings = [];
    const scan = (where, params) => params.forEach((p) => {
      // Only fixed 32-byte values (keys, commitments) may carry data: no string, no dynamic bytes.
      if (p.type.startsWith('string') || (p.type.startsWith('bytes') && !/^bytes32(\[\])?$/.test(p.type))) {
        strings.push(`${where}: ${p.name} ${p.type}`);
      }
      if (p.components) scan(where, p.components);
    });
    for (const fqn of SOURCES) {
      const { abi } = await docsOf(fqn);
      for (const item of abi) {
        if (item.inputs) scan(`${fqn} ${item.name}`, item.inputs);
        if (item.outputs) scan(`${fqn} ${item.name}`, item.outputs);
      }
    }
    expect(strings).to.deep.equal([]);
  });

  it('every revert is a custom error (no revert strings in the deployed bytecode)', async () => {
    for (const fqn of SOURCES.slice(0, 6)) {
      const { deployedBytecode } = await artifacts.readArtifact(fqn);
      // Error(string) selector 0x08c379a0 appears only when a revert string or require message is compiled in.
      expect(deployedBytecode.toLowerCase(), fqn).to.not.include('08c379a0');
    }
  });
});
