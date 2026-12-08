<?php

declare(strict_types=1);

namespace Tests\Unit\Chain;

use App\Services\Chain\ChainBridgeClient;
use App\Services\Chain\ChainBridgeException;
use App\Services\Chain\ChainUnavailableException;
use PHPUnit\Framework\TestCase;

/**
 * The PHP side of the Path B bridge contract (bridge/README.md) against a stub transport: what every
 * request carries (the secret, JSON, never an Origin header), the success shapes, the error codes with
 * the bridge's retry guidance (transient 5xx and Paused vs permanent reverts), and that the secret never
 * reaches a message.
 */
final class ChainBridgeClientTest extends TestCase
{
    private const SECRET = 'test-bridge-secret-0123456789abcdef0123456789';
    private const TX = '0x1069593b3a26cf254c6dac89a81f153b63e2be90d00932bc241d10fa672282c5';
    private const ROOT = '0x568dcf097f9953bb8b7a31f29ca7df754b69b2d6d0c0d6d744de412d625705ea';

    /** @var list<array{method: string, url: string, headers: list<string>, body: array<string, mixed>|null}> */
    private array $sent = [];

    /**
     * A hash with upper-case hex digits (the 0x prefix stays lower case).
     */
    private static function upper(string $hex): string
    {
        return '0x' . strtoupper(substr($hex, 2));
    }

    /**
     * @param list<array{0: int, 1: mixed}|\Throwable> $answers [status, body (array → JSON, string → raw)]
     */
    private function client(array $answers): ChainBridgeClient
    {
        return new ChainBridgeClient('http://127.0.0.1:3001/', self::SECRET, 2000, function (
            string $method,
            string $url,
            array $headers,
            ?string $body,
            int $timeout,
        ) use (&$answers): array {
            $this->sent[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body === null ? null : json_decode($body, true)];
            $answer = array_shift($answers);
            if ($answer instanceof \Throwable) {
                throw $answer;
            }

            return [$answer[0], is_string($answer[1]) ? $answer[1] : (string) json_encode($answer[1])];
        });
    }

    public function testAnchorBatchSendsTheSecretAndJsonAndReturnsTheSubmission(): void
    {
        $submitted = ['txHash' => self::TX, 'nonce' => 163, 'from' => '0x90F8bf6A479f320ead074411a4B0e7944Ea8c9C1', 'status' => 'submitted'];
        $confirmed = ['status' => 'confirmed', 'blockNumber' => 198, 'gasUsed' => '130520'] + $submitted;
        $client = $this->client([[202, $submitted], [200, $confirmed]]);

        $this->assertSame($submitted, $client->anchorBatch(self::ROOT, 1, 4, 4));
        $this->assertSame($confirmed, $client->anchorBatch(self::ROOT, 1, 4, 4, true));

        $this->assertSame('POST', $this->sent[0]['method']);
        $this->assertSame('http://127.0.0.1:3001/anchor/batch', $this->sent[0]['url']);
        $this->assertSame('http://127.0.0.1:3001/anchor/batch?wait=1', $this->sent[1]['url']);
        $this->assertSame(['root' => self::ROOT, 'fromSeq' => 1, 'toSeq' => 4, 'count' => 4], $this->sent[0]['body']);
        $this->assertContains('X-Bridge-Secret: ' . self::SECRET, $this->sent[0]['headers']);
        $this->assertContains('Content-Type: application/json', $this->sent[0]['headers']);
        foreach ($this->sent as $request) {
            foreach ($request['headers'] as $header) {
                $this->assertStringStartsNotWith('origin:', strtolower($header), 'the bridge refuses any Origin header');
            }
        }
    }

    public function testEveryWriteEndpointHasItsBridgeShape(): void
    {
        $ok = [202, ['txHash' => self::TX, 'status' => 'submitted']];
        $client = $this->client([$ok, $ok, $ok, $ok]);
        $key = '0x' . str_repeat('01', 32);

        $binding = "POTVMS wallet binding\nAddress: 0x" . str_repeat('ab', 20) . "\nChain ID: 1337\nNonce: " . str_repeat('5a', 32);
        $client->issueCertificate($key, $key, $key, 100, 200);
        $client->revokeCertificate($key, 3);
        $client->grantRole('0x' . str_repeat('ab', 20), 5, '0x' . str_repeat('00', 32), 0, $binding, '0x' . str_repeat('11', 65));
        $client->call('InvestigativeAccess', 'expire', [$key]);

        $this->assertSame(
            ['/anchor/certificate', '/revoke/certificate', '/grant-role', '/call/InvestigativeAccess/expire'],
            array_map(static fn (array $r): string => (string) parse_url($r['url'], PHP_URL_PATH), $this->sent),
        );
        $this->assertSame(
            ['key' => $key, 'tenancyKey' => $key, 'contentHash' => $key, 'issuedAt' => 100, 'expiresAt' => 200],
            $this->sent[0]['body'],
        );
        $this->assertSame(['key' => $key, 'reasonCode' => 3], $this->sent[1]['body']);
        $this->assertSame(
            [
                'address' => '0x' . str_repeat('ab', 20), 'role' => 5, 'institutionKey' => '0x' . str_repeat('00', 32), 'accessLevel' => 0,
                'binding' => ['message' => $binding, 'signature' => '0x' . str_repeat('11', 65)],
            ],
            $this->sent[2]['body'],
            'a role grant carries the enrolled address\'s own signed binding (review F1)',
        );
        $this->assertSame(['args' => [$key]], $this->sent[3]['body']);
    }

    public function testErrorsCarryTheBridgeCodeRevertNameAndRetryGuidance(): void
    {
        $revert = static fn (string $name): array => [
            409,
            ['error' => 'CONTRACT_REVERT', 'message' => 'The contract reverted.', 'revert' => ['name' => $name]],
        ];
        $cases = [
            'permanent revert' => [$revert('NonContiguousBatch'), 409, 'CONTRACT_REVERT', 'NonContiguousBatch', false],
            'paused' => [$revert('Paused'), 409, 'CONTRACT_REVERT', 'Paused', true],
            'chain down' => [[503, ['error' => 'CHAIN_UNREACHABLE', 'message' => 'retry later']], 503, 'CHAIN_UNREACHABLE', null, true],
            'bad request' => [[400, ['error' => 'INVALID_BYTES32', 'message' => 'root', 'field' => 'root']], 400, 'INVALID_BYTES32', null, false],
            'wrong secret' => [[401, ['error' => 'UNAUTHORIZED', 'message' => 'Missing or invalid secret.']], 401, 'UNAUTHORIZED', null, false],
            'accepted without hash' => [[202, ['status' => 'submitted']], 202, 'UNEXPECTED_RESPONSE', null, false],
        ];
        foreach ($cases as $name => [$answer, $status, $code, $revertName, $transient]) {
            try {
                $this->client([$answer])->anchorBatch(self::ROOT, 1, 4, 4);
                $this->fail($name . ' must throw');
            } catch (ChainBridgeException $e) {
                $actual = [$e->httpStatus, $e->errorCode, $e->revertName, $e->isTransient()];
                $this->assertSame([$status, $code, $revertName, $transient], $actual, $name);
                $this->assertStringNotContainsString(self::SECRET, $e->getMessage(), $name);
            }
        }
        try {
            $this->client([[504, [
                'error' => 'SUBMIT_UNCERTAIN',
                'message' => 'poll /status',
                'txHash' => self::upper(self::TX),
                'from' => '0x90F8bf6A479f320ead074411a4B0e7944Ea8c9C1',
            ]]])->revokeCertificate('0x' . str_repeat('01', 32), 1);
            $this->fail('504 must throw');
        } catch (ChainBridgeException $e) {
            // Review F2: the node may have the transaction, so it is recorded as submitted, never resent.
            $this->assertTrue($e->mayBeMined());
            $this->assertFalse($e->isTransient(), 'not "retry as a new transaction"');
            $this->assertSame(self::TX, $e->txHash);
            $this->assertSame('0x90f8bf6a479f320ead074411a4b0e7944ea8c9c1', $e->from);
        }
    }

    public function testAlreadyDoneRevertsAreToldApartFromRealFailures(): void
    {
        $revert = static fn (string $name): array => [409, ['error' => 'CONTRACT_REVERT', 'message' => 'reverted', 'revert' => ['name' => $name]]];
        $cases = ['RootAlreadyAnchored' => true, 'CertificateExists' => true, 'NonContiguousBatch' => false, 'Paused' => false];
        foreach ($cases as $name => $alreadyDone) {
            try {
                $this->client([$revert($name)])->anchorBatch(self::ROOT, 1, 4, 4);
                $this->fail($name . ' must throw');
            } catch (ChainBridgeException $e) {
                $this->assertSame($alreadyDone, $e->isAlreadyDone(), $name);
                $this->assertFalse($e->mayBeMined(), $name);
            }
        }
    }

    public function testHealthReportsANotReadyBridgeInsteadOfThrowing(): void
    {
        $down = ['ok' => false, 'chainId' => 1337, 'problems' => ['CHAIN_UNREACHABLE']];
        $client = $this->client([[200, ['ok' => true, 'chainId' => 1337]], [503, $down], [401, ['error' => 'UNAUTHORIZED', 'message' => 'no']]]);

        $this->assertTrue($client->health()['ok']);
        $this->assertSame($down, $client->health());
        $this->assertSame('GET', $this->sent[0]['method']);
        $this->assertNull($this->sent[0]['body']);
        $this->expectException(ChainBridgeException::class);
        $client->health();
    }

    public function testRecoverAndStatus(): void
    {
        $client = $this->client([
            [200, ['address' => '0xFFcf8FDEE72ac11b5c542428B35EEF5769C409f0']],
            [200, ['txHash' => self::TX, 'status' => 'confirmed', 'blockNumber' => 198]],
            [400, ['error' => 'INVALID_SIGNATURE', 'message' => 'bad']],
        ]);

        $recovered = $client->recover('POTVMS wallet binding nonce 1', '0x' . str_repeat('11', 65));
        $this->assertSame('0xffcf8fdee72ac11b5c542428b35eef5769c409f0', $recovered);
        $this->assertSame('confirmed', $client->status(self::upper(self::TX))['status']);
        $this->assertSame('http://127.0.0.1:3001/status/' . self::TX, $this->sent[1]['url']);
        $this->expectException(ChainBridgeException::class);
        $client->recover('x', '0x00');
    }

    public function testUnreachableOrNonJsonBridgeIsUnavailable(): void
    {
        foreach ([new ChainUnavailableException('The chain bridge is unreachable (curl error 7).'), [502, '<html>Bad gateway</html>']] as $answer) {
            try {
                $this->client([$answer])->anchorBatch(self::ROOT, 1, 4, 4);
                $this->fail('must throw');
            } catch (ChainUnavailableException $e) {
                $this->assertStringNotContainsString(self::SECRET, $e->getMessage());
            }
        }
    }

    public function testRefusesANonLocalBridgeAShortSecretAndOddNames(): void
    {
        foreach (['http://bridge.example.com:3001', 'https://127.0.0.1:3001', 'ftp://127.0.0.1'] as $url) {
            try {
                new ChainBridgeClient($url, self::SECRET);
                $this->fail($url . ' must be refused');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('localhost', $e->getMessage());
            }
        }
        try {
            new ChainBridgeClient('http://127.0.0.1:3001', 'tooshort-XYZ');
            $this->fail('a short secret must be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('32 characters', $e->getMessage());
            $this->assertStringNotContainsString('tooshort-XYZ', $e->getMessage());
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->client([])->call('../admin', 'x');
    }
}
