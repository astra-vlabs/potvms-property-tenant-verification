<?php

declare(strict_types=1);

namespace Tests\Unit\Chain;

use App\Core\Config;
use App\Services\Chain\Abi;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainDeploymentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ChainTestDeployment;

/**
 * storage/chain/deployment.json loading and the development-chain guard (CHAIN-ARCHITECTURE.md §5, §7):
 * any chain id other than 1337 is refused unless ALLOW_PRODUCTION_CHAIN is set, and a deployment made on
 * another chain than the configured one is refused.
 */
final class ChainDeploymentTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testTheGuardAllowsOnlyTheDevelopmentChainByDefault(): void
    {
        ChainDeployment::assertChainAllowed(1337, false);
        ChainDeployment::assertChainAllowed(1, true);
        ChainDeployment::assertChainAllowed(11155111, true);

        $this->expectException(ChainDeploymentException::class);
        $this->expectExceptionMessage('ALLOW_PRODUCTION_CHAIN');
        ChainDeployment::assertChainAllowed(1, false);
    }

    public function testLoadsAValidDeployment(): void
    {
        $deployment = ChainTestDeployment::make();

        $this->assertSame(1337, $deployment->chainId());
        $this->assertTrue($deployment->isDevelopmentChain());
        $this->assertSame(ChainTestDeployment::GENESIS, $deployment->genesisHash());
        $this->assertSame(ChainTestDeployment::DEPLOYER, $deployment->deployer());
        $this->assertSame(ChainDeployment::CONTRACTS, array_keys($deployment->addresses()));
        foreach ($deployment->addresses() as $name => $address) {
            $this->assertSame(strtolower($address), $address);
            $this->assertSame($name, $deployment->contractAt(strtoupper($address)));
        }
        $this->assertNull($deployment->contractAt('0x' . str_repeat('0', 40)));
    }

    public function testEncodesCallsAndDecodesRevertsFromTheDeployedAbis(): void
    {
        $deployment = ChainTestDeployment::make();
        $key = '0x' . str_repeat('ab', 32);
        $digest = '0x' . str_repeat('cd', 32);

        $this->assertSame(
            Abi::encodeCall('confirmTenancy(bytes32,bytes32)', [$key, $digest]),
            $deployment->encodeCall('TenancyAttestation', 'confirmTenancy', [$key, $digest]),
        );
        $revert = $deployment->decodeRevert(Abi::encodeCall('ProposalMismatch(bytes32,bytes32)', [$key, $digest]));
        $this->assertSame('ProposalMismatch', $revert['name'] ?? null);
        $this->assertSame(['key' => $key, 'digest' => $digest], $revert['args']);

        $signatures = array_map([Abi::class, 'signature'], $deployment->errors());
        $this->assertSame(count($signatures), count(array_unique($signatures)), 'errors are deduplicated');
        $this->assertContains('Paused()', $signatures);

        $data = Abi::encode(['uint8', 'uint64', 'uint64', 'uint256'], [1, 1700000000, 1800000000, 42]);
        $this->assertSame(
            ['status' => 1, 'issuedAt' => 1700000000, 'expiresAt' => 1800000000, 'blockNumber' => 42],
            $deployment->decodeResult('CertificateRegistry', 'verify', $data),
        );
    }

    public function testUnknownContractsAndFunctionsAreRefused(): void
    {
        $deployment = ChainTestDeployment::make();
        try {
            $deployment->address('Nope');
            $this->fail('unknown contract accepted');
        } catch (ChainDeploymentException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(ChainDeploymentException::class);
        $deployment->function('POTVMSRegistry', 'noSuchFunction');
    }

    /**
     * @return array<string, array{0: callable(array<string, mixed>): array<string, mixed>}>
     */
    public static function malformed(): array
    {
        return [
            'chain id string' => [static fn (array $d): array => ['chainId' => '1337'] + $d],
            'chain id zero' => [static fn (array $d): array => ['chainId' => 0] + $d],
            'genesis short' => [static fn (array $d): array => ['genesisHash' => '0x1234'] + $d],
            'deploy block negative' => [static fn (array $d): array => ['deployBlock' => -1] + $d],
            'deployer invalid' => [static fn (array $d): array => ['deployer' => 'admin'] + $d],
            'contract missing' => [static function (array $d): array {
                unset($d['contracts']['AuditAnchor']);

                return $d;
            }],
            'zero address' => [static function (array $d): array {
                $d['contracts']['AuditAnchor']['address'] = '0x' . str_repeat('0', 40);

                return $d;
            }],
            'duplicate address' => [static function (array $d): array {
                $d['contracts']['AuditAnchor']['address'] = $d['contracts']['PropertyAnchor']['address'];

                return $d;
            }],
            'abi missing' => [static function (array $d): array {
                $d['contracts']['AuditAnchor']['abi'] = [];

                return $d;
            }],
            'abi item malformed' => [static function (array $d): array {
                $d['contracts']['AuditAnchor']['abi'][] = 'x';

                return $d;
            }],
        ];
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $mutate
     */
    #[DataProvider('malformed')]
    public function testMalformedDeploymentsAreRefused(callable $mutate): void
    {
        $this->expectException(ChainDeploymentException::class);
        ChainDeployment::fromArray($mutate(ChainTestDeployment::data()));
    }

    public function testFromConfigAppliesTheGuardToTheConfiguredAndTheDeployedChain(): void
    {
        $dev = $this->write(ChainTestDeployment::data());
        $this->assertSame(1337, ChainDeployment::fromConfig($this->config($dev))->chainId());

        // A configured production chain id is refused before the file is even read.
        try {
            ChainDeployment::fromConfig($this->config($dev, 1));
            $this->fail('chain id 1 accepted without ALLOW_PRODUCTION_CHAIN');
        } catch (ChainDeploymentException $e) {
            $this->assertStringContainsString('ALLOW_PRODUCTION_CHAIN', $e->getMessage());
        }

        // A deployment file for another chain is refused even when the config says 1337.
        $mainnet = $this->write(ChainTestDeployment::data(['chainId' => 1]));
        try {
            ChainDeployment::fromConfig($this->config($mainnet));
            $this->fail('a chain 1 deployment accepted');
        } catch (ChainDeploymentException $e) {
            $this->assertStringContainsString('ALLOW_PRODUCTION_CHAIN', $e->getMessage());
        }

        // With the override, the ids must still agree.
        $this->assertSame(1, ChainDeployment::fromConfig($this->config($mainnet, 1, true))->chainId());
        $this->expectException(ChainDeploymentException::class);
        $this->expectExceptionMessage('CHAIN_ID');
        ChainDeployment::fromConfig($this->config($mainnet, 1337, true));
    }

    public function testMissingOrInvalidFilesAreReportedClearly(): void
    {
        try {
            ChainDeployment::fromFile(sys_get_temp_dir() . '/potvms-no-such-deployment-' . bin2hex(random_bytes(4)) . '.json');
            $this->fail('missing file accepted');
        } catch (ChainDeploymentException $e) {
            $this->assertStringContainsString('deploy.js', $e->getMessage());
        }
        $bad = tempnam(sys_get_temp_dir(), 'potvms-deploy');
        $this->assertIsString($bad);
        $this->files[] = $bad;
        file_put_contents($bad, '{not json');
        $this->expectException(ChainDeploymentException::class);
        ChainDeployment::fromFile($bad);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function write(array $data): string
    {
        $file = tempnam(sys_get_temp_dir(), 'potvms-deploy');
        $this->assertIsString($file);
        file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR));
        $this->files[] = $file;

        return $file;
    }

    private function config(string $path, int $chainId = 1337, bool $allowProduction = false): Config
    {
        return new Config(['chain' => [
            'chain_id' => $chainId,
            'allow_production_chain' => $allowProduction,
            'deployment_path' => $path,
        ]]);
    }
}
