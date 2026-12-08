<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\zrp;

use App\Core\AuthUser;
use App\Core\Container;
use App\Repositories\UserRepository;
use App\Services\Chain\Abi;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainRpcException;
use App\Services\Chain\ChainSyncService;
use App\Services\Chain\ReasonCodes;
use App\Services\Chain\Zrp\ZrpChainService;
use Tests\Support\ChainFactory;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;
use Tests\Support\ZrpFactory;

/**
 * Shared scenario for the ZRP chain tests (docs/CHAIN-ZRP.md): the chain layer ON through ChainFake, a ZRP team
 * whose officer and first supervisor hold demo wallets with their roles on chain, and a node that accepts every
 * preflight of an InvestigativeAccess write and answers isAccessActive with true until a test says otherwise.
 *
 * The fake indexer (ChainFake::confirm) writes an event decoded from the anchor's calldata; the helpers here add
 * the arguments the contract computes itself (the officer, the approved scope and expiry, the supervisor), as
 * the real indexer would read them from the mined log.
 */
abstract class ZrpChainTestCase extends FeatureTestCase
{
    protected const OFFICER_WALLET = ChainFactory::WALLETS['officer'];
    protected const SUPERVISOR_WALLET = ChainFactory::WALLETS['supervisor'];

    protected ChainFake $chain;
    protected ZrpFactory $zrp;

    /** @var array{institution_id: string, officer_id: string, officer2_id: string, supervisor_id: string, supervisor2_id: string} */
    protected array $team;

    /** @var list<array<string, mixed>> the decoded args of every isAccessActive call */
    protected array $activeCalls = [];

    /** The container of the services a test uses directly: kept alive, since chain clients hold it weakly. */
    protected ?Container $c = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chain = ChainFake::install($this, $this->db);
        $this->zrp = new ZrpFactory($this->factory);
        $this->team = $this->zrp->team();
        $this->chain->bindWallet($this->team['officer_id'], self::OFFICER_WALLET, ReasonCodes::ROLE_ZRP_OFFICER);
        $this->chain->bindWallet($this->team['supervisor_id'], self::SUPERVISOR_WALLET, ReasonCodes::ROLE_ZRP_SUPERVISOR);
        $this->chain->onView('InvestigativeAccess', 'requestAccess', static fn (array $args): array => []);
        foreach (['decide', 'extend', 'revoke'] as $write) {
            $this->chain->onView('InvestigativeAccess', $write, $this->contractRule(...));
        }
        $this->chainAnswersActive(true);
        $this->chain->onView('InvestigativeAccess', 'grantOf', $this->grantAsIndexed(...));
    }

    /**
     * grantOf(key) as the contract answers it for a request the indexer confirmed: its docketHash is the request's
     * anchored commitment (what ZrpChainGate compares the stored request with, CHAIN-ARCHITECTURE.md §18); an
     * approved grant of the full scope. A key the chain never saw answers all zeros.
     *
     * @param array<array-key, mixed> $args
     * @return array<int, mixed>
     */
    protected function grantAsIndexed(array $args): array
    {
        $zero = '0x' . str_repeat('0', 64);
        $docket = $this->db->fetchValue(
            "SELECT content_hash FROM chain_anchors WHERE action = 'request_access' AND status = 'confirmed' AND record_key = ?
              ORDER BY created_at DESC LIMIT 1",
            [strtolower((string) ($args['key'] ?? ''))],
        );
        $known = is_string($docket);

        return [[
            $known ? $docket : $zero, $zero, $known ? self::OFFICER_WALLET : '0x' . str_repeat('0', 40), 0,
            '0x' . str_repeat('0', 40), 0, 0, 0, 0, $known ? 7 : 0, $known ? 7 : 0, $known ? 2 : 0, false,
        ]];
    }

    /**
     * The preflight of decide / extend / revoke as the contract answers it on the sender alone: the wallet that
     * made the request on chain is refused with SelfDecision (TC32), whoever holds that wallet now; any other
     * sender passes (the fake has no other state).
     *
     * @param array<array-key, mixed> $args
     * @return array<int, mixed>
     */
    protected function contractRule(array $args, string $from = ''): array
    {
        $key = strtolower((string) ($args['key'] ?? ''));
        $officer = $this->officerOnChain($key);
        if ($from !== '' && $officer !== null && $from === $officer) {
            throw new ChainRpcException('eth_call: execution reverted', 3, self::revertData('SelfDecision', $key));
        }

        return [];
    }

    /**
     * The officer the indexed AccessRequested event names for a request key, or null.
     */
    protected function officerOnChain(string $key): ?string
    {
        $args = $this->db->fetchValue(
            "SELECT args_json FROM chain_events WHERE event_name = 'AccessRequested' AND record_key = ? ORDER BY id DESC LIMIT 1",
            [$key],
        );
        $decoded = is_string($args) ? json_decode($args, true) : null;

        return is_array($decoded) && is_string($decoded['officer'] ?? null) ? strtolower($decoded['officer']) : null;
    }

    /**
     * Revert data of an InvestigativeAccess custom error that takes the request key.
     */
    protected static function revertData(string $name, string $key): string
    {
        return Abi::selector($name . '(bytes32)') . substr(Abi::encode(['bytes32'], [$key]), 2);
    }

    protected function user(string $id): AuthUser
    {
        return AuthUser::fromRow((array) $this->app()->get(UserRepository::class)->findAuthRow($id));
    }

    protected function service(): ZrpChainService
    {
        return $this->app()->get(ZrpChainService::class);
    }

    /**
     * A fresh container (as a new request would get), held until the next call.
     */
    protected function app(): Container
    {
        $this->c = $this->container();

        return $this->c;
    }

    /**
     * isAccessActive answers $active (and every call's arguments are recorded).
     */
    protected function chainAnswersActive(bool $active): void
    {
        $this->chain->onView('InvestigativeAccess', 'isAccessActive', function (array $args) use ($active): array {
            $this->activeCalls[] = $args;

            return [$active];
        });
    }

    /**
     * The next preflight of $function reverts with the contract's custom error $name (its arguments: the key).
     */
    protected function preflightReverts(string $function, string $name, string $key): void
    {
        $data = self::revertData($name, $key);
        $this->chain->onView('InvestigativeAccess', $function, static function () use ($data): array {
            throw new ChainRpcException('eth_call: execution reverted', 3, $data);
        });
    }

    /**
     * @return array<string, mixed>
     */
    protected function requestRow(string $id): array
    {
        return (array) $this->db->fetchOne('SELECT * FROM investigative_access_requests WHERE id = ?', [$id]);
    }

    /**
     * The request's anchors of one action, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    protected function anchorsOf(string $requestId, ?string $action = null): array
    {
        $sql = 'SELECT * FROM chain_anchors WHERE record_type = ? AND record_id = ?';
        $params = ['zrp_request', $requestId];
        if ($action !== null) {
            $sql .= ' AND action = ?';
            $params[] = $action;
        }

        return $this->db->fetchAll($sql . ' ORDER BY created_at, id', $params);
    }

    /**
     * @return array<string, mixed>
     */
    protected function latestAnchor(string $requestId, string $action): array
    {
        $anchors = $this->anchorsOf($requestId, $action);
        $this->assertNotSame([], $anchors, 'an anchor ' . $action . ' exists');

        return $anchors[count($anchors) - 1];
    }

    /**
     * @return array{applied: int, unchanged: int, retrying: int, failed: int}
     */
    protected function sync(): array
    {
        return $this->app()->get(ChainSyncService::class)->run();
    }

    /**
     * "The indexer confirmed the officer's requestAccess" with the event the contract emits.
     */
    protected function confirmRequest(string $anchorId): int
    {
        return $this->chain->confirm($anchorId, [
            'officer' => $this->walletOfActor($anchorId),
            'institutionKey' => ChainKeys::institutionKey($this->team['institution_id']),
        ]);
    }

    /**
     * "The indexer confirmed a decision": AccessDecided as the contract emits it (an approval without a narrowed
     * expiry keeps the requested one).
     */
    protected function confirmDecision(string $anchorId): int
    {
        $anchor = (array) $this->db->fetchOne('SELECT * FROM chain_anchors WHERE id = ?', [$anchorId]);
        $call = Abi::decodeFunctionCall($this->chain->deployment->function('InvestigativeAccess', 'decide'), (string) $anchor['calldata']);
        $approved = (bool) $call['approved'];
        $requested = ChainKeys::datetimeToChain((string) $this->requestRow((string) $anchor['record_id'])['requested_expires_at']);

        return $this->chain->confirm($anchorId, [
            'supervisor' => $this->walletOfActor($anchorId),
            'scopeMask' => $approved ? (int) $call['narrowedScopeMask'] : 0,
            'expiresAt' => $approved ? ((int) $call['narrowedExpiresAt'] !== 0 ? (int) $call['narrowedExpiresAt'] : $requested) : 0,
        ]);
    }

    /**
     * "The indexer confirmed an extension".
     */
    protected function confirmExtension(string $anchorId, int $previous): int
    {
        $anchor = (array) $this->db->fetchOne('SELECT * FROM chain_anchors WHERE id = ?', [$anchorId]);
        $call = Abi::decodeFunctionCall($this->chain->deployment->function('InvestigativeAccess', 'extend'), (string) $anchor['calldata']);

        return $this->chain->confirm($anchorId, [
            'supervisor' => $this->walletOfActor($anchorId),
            'previousExpiresAt' => $previous,
            'expiresAt' => (int) $call['newExpiresAt'],
        ]);
    }

    /**
     * "The indexer confirmed a revocation".
     */
    protected function confirmRevocation(string $anchorId): int
    {
        return $this->chain->confirm($anchorId, ['by' => $this->walletOfActor($anchorId)]);
    }

    /**
     * A pending request whose requestAccess the officer prepared, the chain confirmed and POTVMS applied.
     *
     * @param array<string, mixed> $overrides
     * @param list<array<string, mixed>> $subjects
     */
    protected function requestOnChain(array $overrides = [], array $subjects = []): string
    {
        $id = $this->zrp->request($this->team['officer_id'], $overrides, $subjects);
        $officer = $this->user($this->team['officer_id']);
        $prepared = $this->db->transaction(fn (): array => $this->service()->attachRequest($officer, $id));
        $this->assertTrue($prepared['prepared'], 'the request is prepared for signing: ' . ($prepared['message'] ?? ''));
        $this->confirmRequest((string) $prepared['anchor_id']);
        $this->sync();

        return $id;
    }

    /**
     * An approved request whose whole history the chain holds: requested, and approved by the first supervisor.
     *
     * @param list<array<string, mixed>> $subjects
     */
    protected function grantOnChain(array $subjects = [], string $scope = 'identity_summary,current_residence,tenancy_history'): string
    {
        $id = $this->requestOnChain(['requested_scope' => $scope], $subjects);
        $this->actingAs($this->team['supervisor_id'])->post('/zrp/review/' . $id, ['decision' => 'approve']
            + array_fill_keys(array_map(static fn (string $s): string => 'approve_' . $s, explode(',', $scope)), '1'))
            ->assertRedirect('/zrp/review/' . $id);
        $this->confirmDecision((string) $this->latestAnchor($id, ChainActions::DECIDE_ACCESS)['id']);
        $this->sync();
        $this->assertSame('approved', $this->requestRow($id)['status']);

        return $id;
    }

    private function walletOfActor(string $anchorId): string
    {
        return (string) $this->db->fetchValue(
            'SELECT c.address FROM chain_anchors a JOIN chain_accounts c ON c.user_id = a.actor_user_id WHERE a.id = ?',
            [$anchorId],
        );
    }
}
