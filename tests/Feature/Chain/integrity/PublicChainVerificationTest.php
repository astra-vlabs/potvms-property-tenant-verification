<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\Integrity;

use App\Core\Container;
use App\Core\Crypto;
use App\Core\Hasher;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainReader;
use App\Services\Chain\ChainUnavailableException;
use App\Services\Chain\PublicChainVerification;
use Tests\Support\CertificateFactory;
use Tests\Support\ChainFake;
use Tests\Support\ChainFixtures;
use Tests\Support\FeatureTestCase;

/**
 * The public verify page's on-chain proof (TC31, TC34, TC35; docs/CHAIN-ARCHITECTURE.md §2 C2).
 *
 * The node is answered from tests/fixtures/chain-verify/public-verify.json, which ethers v6 encoded
 * (tests/js/generate-verify-fixture.mjs): the requests PHP sends must be exactly the fixture's eth_call bodies,
 * and PHP must read ethers' answers correctly. The page is opened by a guest: no session, no wallet, no bridge.
 */
final class PublicChainVerificationTest extends FeatureTestCase
{
    /** @var array<string, mixed> */
    private array $fixture;

    /** @var array<string, mixed> */
    private array $case;

    /** @var list<array<string, mixed>> JSON-RPC requests the node received */
    private array $received = [];

    /** What the fixture node answers: verify status, provenance, record. */
    private string $verifyAs = 'valid';
    private string $provenanceAs = 'two_party';
    private string $recordAs = 'known';
    private bool $nodeDown = false;

    private ChainFake $chain;
    private CertificateFactory $certs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixture = (array) json_decode((string) file_get_contents(ChainFixtures::path('chain-verify/public-verify.json')), true);
        $this->case = $this->fixture['cases'][0];
        $this->certs = new CertificateFactory($this->factory);
    }

    /**
     * The chain layer on, with a node that answers from the ethers fixture.
     */
    private function chainOn(): void
    {
        $this->chain = ChainFake::install($this, $this->db);
        $case = $this->case;
        $reader = new ChainReader('http://127.0.0.1:8545', 2000, function (string $url, string $body) use ($case): string {
            if ($this->nodeDown) {
                throw new ChainUnavailableException('The chain node at 127.0.0.1:8545 is unreachable (curl error 7).');
            }
            $request = (array) json_decode($body, true);
            $this->received[] = $request;
            $data = (string) ($request['params'][0]['data'] ?? '');
            $result = match ($data) {
                $case['calls']['verify']['data'] => $case['results']['verify'][$this->verifyAs],
                $case['calls']['provenanceOf']['data'] => $case['results']['provenanceOf'][$this->provenanceAs],
                $case['calls']['recordOf']['data'] => $case['results']['recordOf'][$this->recordAs],
                default => null,
            };

            return (string) json_encode($result === null
                ? ['jsonrpc' => '2.0', 'id' => $request['id'], 'error' => ['code' => -32000, 'message' => 'unexpected call']]
                : ['jsonrpc' => '2.0', 'id' => $request['id'], 'result' => $result]);
        });
        $this->onEachContainer(static function (Container $c) use ($reader): void {
            $c->instance(ChainReader::class, $reader);
        });
    }

    /**
     * A certificate whose verify token is the fixture's.
     *
     * @param array<string, mixed> $overrides
     * @return array{id: string, token: string, reference: string, request_id: string}
     */
    private function certificate(array $overrides = []): array
    {
        $token = (string) $this->case['token'];
        $crypto = $this->container()->get(Crypto::class);

        return $this->certs->certificate($this->certs->scenario(), $overrides + [
            'token_encrypted' => $crypto->encrypt($token),
            'token_hash' => $this->factory->hasher()->lookup($token, Hasher::KIND_TOKEN),
        ]);
    }

    /**
     * The indexed event that anchored the fixture's certificate (as the indexer would store it).
     */
    private function indexEvent(string $event, array $args, int $block): string
    {
        $tx = '0x' . bin2hex(random_bytes(32));
        $this->db->insert('chain_events', [
            'chain_id' => 1337,
            'contract_name' => 'CertificateRegistry',
            'contract_address' => $this->case['contract'],
            'event_name' => $event,
            'tx_hash' => $tx,
            'log_index' => 0,
            'block_number' => $block,
            'block_hash' => '0x' . bin2hex(random_bytes(32)),
            'block_timestamp' => (int) $this->fixture['expected']['issued_at'],
            'tx_from' => ChainFake::SYSTEM_SIGNER,
            'record_key' => $this->case['key'],
            'args_json' => (string) json_encode($args),
            'gas_used' => 91234,
        ]);

        return $tx;
    }

    /**
     * @return list<array<string, mixed>> the received requests without their id
     */
    private function receivedCalls(): array
    {
        return array_map(static function (array $r): array {
            unset($r['id']);

            return $r;
        }, $this->received);
    }

    public function testTc31AGuestChecksTheCertificateOnChainWithNoSessionAndNoWallet(): void
    {
        $this->chainOn();
        $this->certificate();
        $tx = $this->indexEvent('CertificateIssued', ['key' => $this->case['key']], 1288);

        $response = $this->asGuest()->get('/verify/' . $this->case['token'])->assertOk();

        // The key is the one anyone computes from the code alone (C2).
        $this->assertSame(ChainKeys::certificateKey((string) $this->case['token']), $this->case['key']);
        // Exactly the calls ethers encodes, sent to the node with a plain eth_call.
        $expected = [];
        foreach (['verify', 'provenanceOf', 'recordOf'] as $function) {
            $call = (array) json_decode((string) $this->case['calls'][$function]['request'], true);
            unset($call['id']);
            $expected[] = $call;
        }
        $this->assertSame($expected, $this->receivedCalls());
        $this->assertSame([], $this->chain->bridgeRequests, 'no signer, no transaction');

        $response->assertSee('On-chain proof')
            ->assertSee('Verify independently')
            ->assertSee('Chain: Valid')
            ->assertSee('1,288')
            ->assertSee($tx)
            ->assertSee($this->case['key'])
            ->assertSee($this->case['contract'])
            ->assertSee((string) $this->case['calls']['verify']['request'])
            ->assertSee('Two-party attested')
            ->assertSee('The chain agrees with the register.')
            ->assertSee('verify(bytes32)');
        // Still the anonymous public check (§5.8): no user, no IP, no user agent.
        $entry = $this->auditEntries('public_verify.lookup')[0];
        $this->assertSame([null, null, null], [$entry['actor_user_id'], $entry['ip_address'], $entry['user_agent']]);
    }

    public function testTc31TheProofNeedsNoAccountAndCarriesNoPersonalData(): void
    {
        $this->chainOn();
        $certificate = $this->certificate();
        $crypto = $this->container()->get(Crypto::class);
        $row = (array) $this->db->fetchOne('SELECT * FROM certificates WHERE id = ?', [$certificate['id']]);

        $proof = $this->container()->get(PublicChainVerification::class)->forToken((string) $this->case['token'], 'valid');

        $this->assertTrue($proof['available']);
        $this->assertSame(['valid', 1288, 'two_party'], [$proof['status'], $proof['block_number'], $proof['provenance']]);
        $this->assertSame(ChainKeys::chainToDatetime((int) $this->fixture['expected']['issued_at']), $proof['issued_at']);
        $this->assertSame(ChainKeys::chainToDatetime((int) $this->fixture['expected']['expires_at']), $proof['expires_at']);
        $expected = $this->fixture['expected'];
        $this->assertSame($expected['content_hash'], $proof['content_hash']);
        // Feature 8: the answer a verifier should get back, word by word, is exactly what the node (ethers) encoded.
        $this->assertSame((string) $this->case['results']['verify']['valid'], $proof['raw_result']);
        $this->assertSame(['status', 'issuedAt', 'expiresAt', 'blockNumber'], array_column($proof['answer'], 'name'));
        $this->assertSame(['1', (string) $expected['issued_at'], (string) $expected['expires_at'], '1288'], array_column($proof['answer'], 'value'));
        $json = (string) json_encode($proof);
        // Second review (linkage): the page does not lead a verifier from the QR code to the tenancy and its parties.
        $this->assertArrayNotHasKey('tenancy_key', $proof);
        $this->assertArrayNotHasKey('recordOf', $proof['calls']);
        $this->assertStringNotContainsString(substr((string) $expected['tenancy_key'], 2), $json, 'no tenancy key anywhere in the proof');
        $private = [
            $crypto->decrypt((string) $row['holder_name_encrypted']),
            $crypto->decrypt((string) $row['certified_address_encrypted']),
            (string) $this->case['token'],
            (string) $row['reference'],
        ];
        foreach ($private as $value) {
            $this->assertStringNotContainsString($value, $json);
        }
    }

    public function testTc34RevokedAndExpiredStatusesReadBackFromTheChain(): void
    {
        $this->chainOn();
        $this->certificate(['status' => 'revoked', 'revoked_at' => date('Y-m-d H:i:s', strtotime('-1 hour'))]);
        $this->indexEvent('CertificateIssued', ['key' => $this->case['key']], 1288);
        $revokeTx = $this->indexEvent(
            'CertificateRevoked',
            ['key' => $this->case['key'], 'reasonCode' => '3', 'by' => ChainFake::SYSTEM_SIGNER],
            1301,
        );
        $service = fn (): PublicChainVerification => $this->container()->get(PublicChainVerification::class);

        $this->verifyAs = 'revoked';
        $revoked = $service()->forToken((string) $this->case['token'], 'revoked');
        $this->assertSame(['revoked', true, null], [$revoked['status'], $revoked['agrees'], $revoked['stricter']]);
        $this->assertSame(
            ['tx_hash' => $revokeTx, 'block_number' => 1301, 'reason' => 'ADMIN_REVOKED'],
            array_diff_key($revoked['revocation'], ['revoked_at' => 1]),
        );
        $this->asGuest()->get('/verify/' . $this->case['token'])->assertOk()
            ->assertSee('Chain: Revoked')->assertSee('ADMIN_REVOKED')->assertSee('The chain agrees with the register.');

        $this->verifyAs = 'expired';
        $expired = $service()->forToken((string) $this->case['token'], 'expired');
        $this->assertSame(['expired', true], [$expired['status'], $expired['agrees']]);

        // The register says valid, the chain says revoked (e.g. its tenancy ended on chain): the stricter answer.
        $this->verifyAs = 'revoked';
        $disagree = $service()->forToken((string) $this->case['token'], 'valid');
        $this->assertSame([false, 'revoked'], [$disagree['agrees'], $disagree['stricter']]);

        $this->verifyAs = 'unknown';
        $this->provenanceAs = 'unknown';
        $this->recordAs = 'unknown';
        $unknown = $service()->forToken((string) $this->case['token'], 'not_found');
        $this->assertSame(['unknown', 'unknown', null, null, true], [
            $unknown['status'], $unknown['provenance'], $unknown['block_number'], $unknown['content_hash'], $unknown['agrees'],
        ]);

        $this->provenanceAs = 'imported';
        $this->verifyAs = 'valid';
        $this->assertSame('imported', $service()->forToken((string) $this->case['token'])['provenance']);
    }

    public function testTc35ThePageStaysHonestWhenTheChainIsDown(): void
    {
        $this->chainOn();
        $this->certificate();
        $this->nodeDown = true;

        $this->asGuest()->get('/verify/' . $this->case['token'])->assertOk()
            ->assertSee('Valid')
            ->assertSee('On-chain check unavailable')
            ->assertSee('The answer above comes from the POTVMS register')
            ->assertSee((string) $this->case['calls']['verify']['request'])
            ->assertDontSee('The chain agrees');

        // When the indexer already knows the node is down, the page does not wait on it at all.
        $this->nodeDown = false;
        $this->db->run(
            'INSERT INTO chain_state (id, chain_id, rpc_error_since, indexer_heartbeat_at) VALUES (1, 1337, NOW(), NOW())
             ON DUPLICATE KEY UPDATE rpc_error_since = NOW(), indexer_heartbeat_at = NOW()',
        );
        $this->received = [];
        $proof = $this->container()->get(PublicChainVerification::class)->forToken((string) $this->case['token'], 'valid');
        $this->assertSame([false, 'chain_unreachable'], [$proof['available'], $proof['reason']]);
        $this->assertSame([], $this->received);
    }

    public function testAnUnknownCodeIsUnknownOnChainToo(): void
    {
        $this->chainOn();
        $this->verifyAs = 'unknown';
        $this->provenanceAs = 'unknown';
        $this->recordAs = 'unknown';

        $this->asGuest()->get('/verify/' . $this->case['token'])->assertOk()
            ->assertSee('Not found')
            ->assertSee('The chain holds no certificate under this code either.');
    }

    public function testWithTheChainLayerOffThePageShowsTheRegisterOnly(): void
    {
        $this->certificate();

        $this->asGuest()->get('/verify/' . $this->case['token'])->assertOk()
            ->assertSee('Valid')
            ->assertDontSee('On-chain proof');
    }
}
