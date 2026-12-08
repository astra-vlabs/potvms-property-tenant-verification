<?php

declare(strict_types=1);

namespace Tests\Unit\Chain;

use App\Services\Chain\ChainReader;
use App\Services\Chain\ChainRpcException;
use App\Services\Chain\ChainUnavailableException;
use PHPUnit\Framework\TestCase;
use Tests\Support\ChainTestDeployment;

/**
 * The read-only JSON-RPC client (CHAIN-ARCHITECTURE.md §6/§7) against a stub transport: request shape,
 * result and error handling (revert data kept for decoding), typed failures for degradation, and no RPC
 * URL (which may carry an API key) in any message.
 */
final class ChainReaderTest extends TestCase
{
    /** @var list<array{url: string, body: array<string, mixed>, timeout: int}> */
    private array $sent = [];

    /**
     * @param list<mixed> $answers results (wrapped in a JSON-RPC reply), raw bodies (self::raw()) or exceptions to throw
     */
    private function reader(array $answers, string $url = 'http://127.0.0.1:8545'): ChainReader
    {
        return new ChainReader($url, 1234, function (string $url, string $body, int $timeout) use (&$answers): string {
            $request = json_decode($body, true);
            $this->sent[] = ['url' => $url, 'body' => $request, 'timeout' => $timeout];
            $answer = array_shift($answers);
            if ($answer instanceof \Throwable) {
                throw $answer;
            }

            return $answer instanceof \Closure
                ? $answer()
                : (string) json_encode(['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => $answer]);
        });
    }

    /**
     * A response body sent as is.
     */
    private static function raw(string $body): \Closure
    {
        return static fn (): string => $body;
    }

    public function testSendsJsonRpcAndReturnsTheResult(): void
    {
        $reader = $this->reader(['0x539', '0xc6']);

        $this->assertSame(1337, $reader->chainId());
        $this->assertSame(198, $reader->blockNumber());
        $this->assertSame(
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'eth_chainId', 'params' => []],
            $this->sent[0]['body'],
        );
        $this->assertSame(2, $this->sent[1]['body']['id']);
        $this->assertSame('http://127.0.0.1:8545', $this->sent[0]['url']);
        $this->assertSame(1234, $this->sent[0]['timeout']);
    }

    public function testGenesisHashIsBlockZeroLowercased(): void
    {
        $hash = '0x' . str_repeat('AB', 32);
        $reader = $this->reader([['number' => '0x0', 'hash' => $hash]]);

        $this->assertSame(strtolower($hash), $reader->genesisHash());
        $this->assertSame(['0x0', false], $this->sent[0]['body']['params']);

        $this->expectException(ChainUnavailableException::class);
        $this->reader([null])->genesisHash();
    }

    public function testNodeErrorsCarryTheirRevertData(): void
    {
        $error = static fn (mixed $data): \Closure => self::raw((string) json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'error' => ['code' => -32000, 'message' => 'VM Exception while processing transaction: revert', 'data' => $data],
        ]));
        foreach (['0x4E487B71' . str_repeat('0', 64) => '0x4e487b71' . str_repeat('0', 64), 'not hex' => null] as $data => $expected) {
            try {
                $this->reader([$error($data)])->call('0x' . str_repeat('a', 40), '0x12345678');
                $this->fail('A reverted eth_call must throw.');
            } catch (ChainRpcException $e) {
                $this->assertSame(-32000, $e->rpcCode);
                $this->assertSame($expected, $e->data);
                $this->assertStringStartsWith('eth_call: VM Exception', $e->getMessage());
            }
        }
        // Some nodes nest the revert data one level down.
        try {
            $this->reader([$error(['data' => '0xdeadbeef'])])->call('0x' . str_repeat('a', 40), '0x');
            $this->fail('A reverted eth_call must throw.');
        } catch (ChainRpcException $e) {
            $this->assertSame('0xdeadbeef', $e->data);
        }
    }

    public function testCallNormalisesTheTargetAndChecksTheReturnData(): void
    {
        $reader = $this->reader(['0x' . str_repeat('00', 31) . '01', '0xnothex']);

        $this->assertSame('0x' . str_repeat('00', 31) . '01', $reader->call('0x' . str_repeat('AB', 20), '0x01'));
        $this->assertSame([['to' => '0x' . str_repeat('ab', 20), 'data' => '0x01'], 'latest'], $this->sent[0]['body']['params']);

        $this->expectException(ChainUnavailableException::class);
        $reader->call('0x' . str_repeat('ab', 20), '0x01');
    }

    public function testViewEncodesTheCallAndDecodesTheResultByName(): void
    {
        $deployment = ChainTestDeployment::make();
        $word = static fn (int $n): string => str_pad(dechex($n), 64, '0', STR_PAD_LEFT);
        $reader = $this->reader(['0x' . $word(5), '0x' . $word(1)]);

        $this->assertSame([0 => 5], $reader->view($deployment, 'AuditAnchor', 'nextSeq'));
        $leaf = '0x' . str_repeat('11', 32);
        $this->assertSame([0 => true], $reader->view($deployment, 'AuditAnchor', 'verifyEntry', [$leaf, [], $leaf]));
        $this->assertSame($deployment->address('AuditAnchor'), $this->sent[0]['body']['params'][0]['to']);
        $this->assertSame($deployment->encodeCall('AuditAnchor', 'nextSeq', []), $this->sent[0]['body']['params'][0]['data']);
    }

    public function testMalformedAnswersAreUnavailableNotCrashes(): void
    {
        $cases = [
            'not json' => fn () => $this->reader([self::raw('<html>proxy error</html>')])->blockNumber(),
            'no result' => fn () => $this->reader([self::raw('{"jsonrpc":"2.0","id":1}')])->blockNumber(),
            'bad quantity' => fn () => $this->reader(['12'])->blockNumber(),
            'transport' => fn () => $this->reader([new ChainUnavailableException('The chain node at 127.0.0.1 is unreachable.')])->chainId(),
        ];
        foreach ($cases as $name => $case) {
            try {
                $case();
                $this->fail($name . ' must throw');
            } catch (ChainUnavailableException $e) {
                $this->assertNotSame('', $e->getMessage(), $name);
            }
        }
    }

    public function testMessagesNameTheHostButNeverTheUrlOrItsCredentials(): void
    {
        $url = 'https://user:s3cret@node.example.com:8443/v3/0123456789abcdef';
        try {
            $this->reader([self::raw('garbage')], $url)->blockNumber();
            $this->fail('garbage must throw');
        } catch (ChainUnavailableException $e) {
            $this->assertStringContainsString('node.example.com:8443', $e->getMessage());
            $this->assertStringNotContainsString('s3cret', $e->getMessage());
            $this->assertStringNotContainsString('0123456789abcdef', $e->getMessage());
        }
        $this->assertSame('node.example.com:8443', $this->reader([], $url)->host());
    }

    public function testRefusesAnythingButAnHttpUrl(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ChainReader('file:///etc/passwd');
    }
}
