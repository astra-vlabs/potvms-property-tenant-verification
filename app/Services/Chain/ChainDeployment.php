<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\Config;

/**
 * The deployed POTVMS contract suite, read from storage/chain/deployment.json (written by
 * contracts/scripts/deploy.js; CHAIN-ARCHITECTURE.md §5). The PHP app, the bridge and the indexer take
 * contract addresses and ABIs from that file and nowhere else.
 *
 *   $deployment = ChainDeployment::fromConfig($config);   // path, chain id and the guard from config('chain.*')
 *   $deployment->address('CertificateRegistry');           // lowercase 0x address
 *   $deployment->encodeCall('TenancyAttestation', 'confirmTenancy', [$key, $digest]);   // 0x calldata
 *   $deployment->decodeRevert($revertData);                 // any custom error of the suite
 *
 * Development-chain guard (§7, prompt "Security rule"): the published Ganache keys make chain 1337 the
 * only chain POTVMS talks to unless ALLOW_PRODUCTION_CHAIN is set. assertChainAllowed() is that check;
 * fromConfig() applies it to both the configured chain id and the deployment file's, and refuses a
 * deployment made on another chain than the one configured.
 *
 * Immutable; construct with fromFile()/fromArray() (validated) or fromConfig().
 */
final class ChainDeployment
{
    public const DEV_CHAIN_ID = 1337;

    /** Contract names in deployment order (contracts/scripts/deploy.js CONTRACT_NAMES). */
    public const CONTRACTS = [
        'POTVMSRegistry',
        'PropertyAnchor',
        'TenancyAttestation',
        'CertificateRegistry',
        'AuditAnchor',
        'InvestigativeAccess',
    ];

    /**
     * @param array<string, array{address: string, abi: list<array<string, mixed>>}> $contracts
     */
    private function __construct(
        private readonly int $chainId,
        private readonly string $genesisHash,
        private readonly int $deployBlock,
        private readonly string $deployer,
        private readonly ?string $deployedAt,
        private readonly array $contracts,
    ) {
    }

    /**
     * Refuses any chain id but the development chain (1337) unless $allowProduction.
     */
    public static function assertChainAllowed(int $chainId, bool $allowProduction): void
    {
        if ($chainId === self::DEV_CHAIN_ID || $allowProduction) {
            return;
        }

        throw new ChainDeploymentException(
            'Refusing chain id ' . $chainId . ': only the development chain (' . self::DEV_CHAIN_ID . ') is allowed. '
            . 'Set ALLOW_PRODUCTION_CHAIN in config/env.php to override, and never use the public Ganache keys outside chain 1337.',
        );
    }

    /**
     * The deployment named by config('chain.deployment_path'), checked against config('chain.chain_id')
     * and the development-chain guard (config('chain.allow_production_chain')).
     */
    public static function fromConfig(Config $config): self
    {
        $configured = (int) $config->get('chain.chain_id', self::DEV_CHAIN_ID);
        $allow = (bool) $config->get('chain.allow_production_chain', false);
        self::assertChainAllowed($configured, $allow);

        $deployment = self::fromFile((string) $config->get('chain.deployment_path', ''));
        self::assertChainAllowed($deployment->chainId, $allow);
        if ($deployment->chainId !== $configured) {
            throw new ChainDeploymentException(
                'The deployment file is for chain ' . $deployment->chainId . ' but CHAIN_ID is ' . $configured . '.',
            );
        }

        return $deployment;
    }

    public static function fromFile(string $path): self
    {
        if ($path === '' || !is_file($path)) {
            throw new ChainDeploymentException(
                'No chain deployment at ' . ($path === '' ? '(empty CHAIN_DEPLOYMENT_PATH)' : $path)
                . '. Deploy the contracts first: cd contracts && npx hardhat run scripts/deploy.js --network ganache',
            );
        }
        $text = file_get_contents($path);
        try {
            $data = json_decode((string) $text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new ChainDeploymentException('The chain deployment file is not valid JSON: ' . $path);
        }
        if (!is_array($data)) {
            throw new ChainDeploymentException('The chain deployment file is not a JSON object: ' . $path);
        }

        return self::fromArray($data);
    }

    /**
     * @param array<array-key, mixed> $data the decoded deployment.json
     */
    public static function fromArray(array $data): self
    {
        $chainId = $data['chainId'] ?? null;
        if (!is_int($chainId) || $chainId <= 0) {
            throw new ChainDeploymentException('deployment.json: chainId must be a positive integer.');
        }
        $genesis = $data['genesisHash'] ?? null;
        if (!is_string($genesis) || !Abi::isBytes32($genesis)) {
            throw new ChainDeploymentException('deployment.json: genesisHash must be 0x-prefixed 32-byte hex.');
        }
        $deployBlock = $data['deployBlock'] ?? null;
        if (!is_int($deployBlock) || $deployBlock < 0) {
            throw new ChainDeploymentException('deployment.json: deployBlock must be a non-negative integer.');
        }
        $deployer = $data['deployer'] ?? null;
        if (!is_string($deployer) || !Abi::isAddress($deployer)) {
            throw new ChainDeploymentException('deployment.json: deployer must be an address.');
        }
        $deployedAt = isset($data['deployedAt']) && is_string($data['deployedAt']) ? $data['deployedAt'] : null;

        $contracts = [];
        $addresses = [];
        foreach (self::CONTRACTS as $name) {
            $entry = $data['contracts'][$name] ?? null;
            if (!is_array($entry)) {
                throw new ChainDeploymentException('deployment.json: contract ' . $name . ' is missing.');
            }
            $address = $entry['address'] ?? null;
            if (!is_string($address) || !Abi::isAddress($address) || strtolower($address) === '0x' . str_repeat('0', 40)) {
                throw new ChainDeploymentException('deployment.json: ' . $name . ' has no valid address.');
            }
            $address = strtolower($address);
            if (isset($addresses[$address])) {
                throw new ChainDeploymentException('deployment.json: ' . $name . ' shares its address with ' . $addresses[$address] . '.');
            }
            $addresses[$address] = $name;
            $abi = $entry['abi'] ?? null;
            if (!is_array($abi) || !array_is_list($abi) || $abi === []) {
                throw new ChainDeploymentException('deployment.json: ' . $name . ' has no ABI.');
            }
            foreach ($abi as $item) {
                if (!is_array($item) || !is_string($item['type'] ?? null)) {
                    throw new ChainDeploymentException('deployment.json: the ABI of ' . $name . ' is malformed.');
                }
            }
            $contracts[$name] = ['address' => $address, 'abi' => $abi];
        }

        return new self($chainId, strtolower($genesis), $deployBlock, strtolower($deployer), $deployedAt, $contracts);
    }

    public function chainId(): int
    {
        return $this->chainId;
    }

    public function isDevelopmentChain(): bool
    {
        return $this->chainId === self::DEV_CHAIN_ID;
    }

    /** Lowercase 0x hash of block 0: identifies this chain instance (a Ganache restart changes it). */
    public function genesisHash(): string
    {
        return $this->genesisHash;
    }

    public function deployBlock(): int
    {
        return $this->deployBlock;
    }

    /** Lowercase address of the deployer: the registry's first PLATFORM_ADMIN. */
    public function deployer(): string
    {
        return $this->deployer;
    }

    public function deployedAt(): ?string
    {
        return $this->deployedAt;
    }

    /**
     * Lowercase address of a contract.
     */
    public function address(string $contract): string
    {
        return $this->contract($contract)['address'];
    }

    /**
     * @return array<string, string> contract name => lowercase address
     */
    public function addresses(): array
    {
        return array_map(static fn (array $c): string => $c['address'], $this->contracts);
    }

    /**
     * The contract deployed at $address, or null.
     */
    public function contractAt(string $address): ?string
    {
        $address = strtolower($address);
        foreach ($this->contracts as $name => $contract) {
            if ($contract['address'] === $address) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function abi(string $contract): array
    {
        return $this->contract($contract)['abi'];
    }

    /**
     * The ABI item of one function (functions are not overloaded in the POTVMS contracts).
     *
     * @return array<string, mixed>
     */
    public function function(string $contract, string $name): array
    {
        return $this->item($contract, 'function', $name);
    }

    /**
     * @return array<string, mixed>
     */
    public function event(string $contract, string $name): array
    {
        return $this->item($contract, 'event', $name);
    }

    /**
     * Calldata for $contract.$function($args) (tuple arguments as lists or maps by component name).
     *
     * @param array<array-key, mixed> $args
     */
    public function encodeCall(string $contract, string $function, array $args): string
    {
        return Abi::encodeFunctionCall($this->function($contract, $function), $args);
    }

    /**
     * Decodes the return data of a view call by output name.
     *
     * @return array<array-key, mixed>
     */
    public function decodeResult(string $contract, string $function, string $data): array
    {
        return Abi::decodeParams((array) ($this->function($contract, $function)['outputs'] ?? []), $data);
    }

    /**
     * Every custom error of the suite, deduplicated by signature (RegistryClient's errors appear in
     * several contracts).
     *
     * @return list<array<string, mixed>>
     */
    public function errors(): array
    {
        $errors = [];
        foreach ($this->contracts as $contract) {
            foreach ($contract['abi'] as $item) {
                if ($item['type'] === 'error') {
                    $errors[Abi::signature($item)] = $item;
                }
            }
        }

        return array_values($errors);
    }

    /**
     * Revert data decoded against every error of the suite (see Abi::decodeRevert).
     *
     * @return array{name: string|null, signature: string|null, selector: string, args: array<array-key, mixed>}|null
     */
    public function decodeRevert(string $data): ?array
    {
        return Abi::decodeRevert($data, $this->errors());
    }

    /**
     * @return array{address: string, abi: list<array<string, mixed>>}
     */
    private function contract(string $name): array
    {
        if (!isset($this->contracts[$name])) {
            throw new ChainDeploymentException('Unknown contract ' . $name . '.');
        }

        return $this->contracts[$name];
    }

    /**
     * @return array<string, mixed>
     */
    private function item(string $contract, string $type, string $name): array
    {
        $found = null;
        foreach ($this->contract($contract)['abi'] as $item) {
            if ($item['type'] === $type && ($item['name'] ?? null) === $name) {
                if ($found !== null) {
                    throw new ChainDeploymentException($contract . '.' . $name . ' is overloaded; select it by signature.');
                }
                $found = $item;
            }
        }
        if ($found === null) {
            throw new ChainDeploymentException($contract . ' has no ' . $type . ' ' . $name . '.');
        }

        return $found;
    }
}
