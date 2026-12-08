<?php

declare(strict_types=1);

namespace Tests\Unit\Chain;

use App\Core\Config;
use App\Services\Chain\ChainBridgeClient;
use PHPUnit\Framework\TestCase;

/**
 * Docker's chain profile (docs/setup-docker.md, CHAIN-ARCHITECTURE.md §19): the PHP containers reach the bridge by
 * its compose service name. That is allowed only with the explicit CHAIN_BRIDGE_PRIVATE_NETWORK flag, and only for
 * a name of one DNS label, which resolves on the private container network and never on the internet: never a
 * dotted name, an IP literal or https. Without the flag the rule stays "http on localhost".
 */
final class ChainBridgeClientPrivateNetworkTest extends TestCase
{
    private const SECRET = 'a-test-bridge-secret-of-at-least-32-characters';

    public function testAServiceNameNeedsThePrivateNetworkFlag(): void
    {
        $this->assertRefused('http://bridge:3001', false);
        $client = new ChainBridgeClient('http://bridge:3001', self::SECRET, 2000, $this->transport($seen), true);
        $client->health();
        $this->assertSame('http://bridge:3001/health', $seen);
    }

    public function testOnlyOneLabelHttpNamesPassEvenWithTheFlag(): void
    {
        $refused = [
            'http://bridge.example.com:3001',   // a dotted (internet) name
            'http://10.0.0.5:3001',              // an IP literal on some network
            'http://172.18.0.3:3001',
            'http://3001:3001',                  // all digits: not a name
            'https://bridge:3001',               // the bridge speaks http on the private network only
            'http://-bridge:3001',
            'http://br_idge:3001',
        ];
        foreach ($refused as $url) {
            $this->assertRefused($url, true);
        }
        foreach (['http://127.0.0.1:3001', 'http://localhost:3001', 'http://potvms-bridge-1:3001'] as $url) {
            $this->assertInstanceOf(ChainBridgeClient::class, new ChainBridgeClient($url, self::SECRET, 2000, null, true));
        }
    }

    public function testFromConfigReadsTheFlag(): void
    {
        $chain = ['bridge_url' => 'http://bridge:3001', 'bridge_secret' => self::SECRET];
        $this->assertInstanceOf(
            ChainBridgeClient::class,
            ChainBridgeClient::fromConfig(new Config(['chain' => $chain + ['bridge_private_network' => true]])),
        );
        $this->expectException(\InvalidArgumentException::class);
        ChainBridgeClient::fromConfig(new Config(['chain' => $chain]));
    }

    private function assertRefused(string $url, bool $privateNetwork): void
    {
        try {
            new ChainBridgeClient($url, self::SECRET, 2000, null, $privateNetwork);
            $this->fail($url . ' must be refused' . ($privateNetwork ? ' even on a private network' : ''));
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('localhost', $e->getMessage());
            $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
        }
    }

    /**
     * @return \Closure(string, string, list<string>, ?string, int): array{0: int, 1: string}
     */
    private function transport(?string &$seen): \Closure
    {
        return static function (string $method, string $url, array $headers, ?string $body, int $timeout) use (&$seen): array {
            $seen = $url;

            return [200, (string) json_encode(['ok' => true])];
        };
    }
}
