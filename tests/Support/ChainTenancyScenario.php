<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\AuthUser;
use App\Core\Container;
use App\Repositories\UserRepository;
use App\Services\Chain\AnchorService;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainSyncService;
use App\Services\Chain\ReasonCodes;

/**
 * Builders for the chain-tenancy tests (tests/Feature/Chain/tenancy): a landlord, a council endorser and a tenant
 * with wallets that hold their roles on chain, a property and a tenancy, and the on-chain steps as the indexer
 * would confirm them (ChainFake) and ChainSyncService would apply them.
 *
 *   $s = (new ChainTenancyScenario($this->factory, $chain, fn () => $this->container()))->build();
 *   $scenario->onChain($s);                 // the property anchored and endorsed on chain
 *   $scenario->step(ChainActions::PROPOSE_TENANCY, $s['tenancy'], $s['landlord']);   // prepared, confirmed, applied
 */
final class ChainTenancyScenario
{
    /**
     * @param \Closure(): Container $container a request-like container of the running test
     */
    public function __construct(
        private readonly Factory $factory,
        private readonly ChainFake $chain,
        private readonly \Closure $container,
    ) {
    }

    /**
     * @param array{property?: array<string, mixed>, tenancy?: array<string, mixed>, tenant_wallet?: bool, landlord_wallet?: bool} $opts
     * @return array<string, mixed> institution, landlord, council, tenant (user_id, profile_id, …), property, tenancy
     */
    public function build(array $opts = []): array
    {
        $f = $this->factory;
        $institution = $f->institution('managing_agency');
        $landlord = $f->user('landlord', ['institution_id' => $institution]);
        $councilInstitution = $f->institution('council', 'validity');
        $council = $f->user('institution.endorser', ['institution_id' => $councilInstitution]);
        $tenant = $f->tenant('identity_checked');
        $property = $f->property($institution, $landlord, ($opts['property'] ?? []) + [
            'address_encrypted' => $f->crypto()->encrypt('21 Chain Handshake Close, Belgravia'),
        ]);
        $tenancy = $f->tenancy($property, $tenant['profile_id'], ($opts['tenancy'] ?? []) + [
            'status' => 'awaiting_tenant_confirmation',
            'start_date' => date('Y-m-d', strtotime('+3 days')),
            'end_date' => date('Y-m-d', strtotime('+368 days')),
        ]);
        if ($opts['landlord_wallet'] ?? true) {
            $this->chain->bindWallet($landlord, ChainFactory::WALLETS['landlord'], ReasonCodes::ROLE_LANDLORD);
        }
        $this->chain->bindWallet($council, ChainFactory::WALLETS['council'], ReasonCodes::ROLE_COUNCIL);
        if ($opts['tenant_wallet'] ?? true) {
            $this->chain->bindWallet($tenant['user_id'], ChainFactory::WALLETS['tenant'], ReasonCodes::ROLE_TENANT);
        }

        return [
            'institution' => $institution,
            'landlord' => $landlord,
            'council_institution' => $councilInstitution,
            'council' => $council,
            'tenant' => $tenant,
            'property' => $property,
            'tenancy' => $tenancy,
        ];
    }

    /**
     * The property anchored by its landlord and endorsed by the council on chain (both applied).
     *
     * @param array<string, mixed> $s
     */
    public function onChain(array $s): void
    {
        $this->step(ChainActions::ANCHOR_PROPERTY, (string) $s['property'], (string) $s['landlord']);
        $this->step(ChainActions::ENDORSE_PROPERTY, (string) $s['property'], (string) $s['council']);
    }

    /**
     * The tenancy proposed by the landlord and confirmed by the tenant on chain (both applied): active on chain.
     *
     * @param array<string, mixed> $s
     */
    public function attested(array $s): void
    {
        $this->onChain($s);
        $this->step(ChainActions::PROPOSE_TENANCY, (string) $s['tenancy'], (string) $s['landlord']);
        $this->step(ChainActions::CONFIRM_TENANCY, (string) $s['tenancy'], (string) $s['tenant']['user_id']);
    }

    /**
     * Prepares an action on a record as $userId, has the indexer confirm it and applies it. Returns the anchor id.
     *
     * @param array<string, mixed> $opts
     */
    public function step(string $action, string $recordId, string $userId, array $opts = []): string
    {
        $request = $this->prepare($action, $recordId, $userId, $opts);
        $this->chain->confirm($request);
        $this->sync();

        return $request;
    }

    /**
     * @param array<string, mixed> $opts
     */
    public function prepare(string $action, string $recordId, string $userId, array $opts = []): string
    {
        $c = ($this->container)();

        return $c->get(AnchorService::class)->prepare($action, ['id' => $recordId], $this->user($userId, $c), $opts)->id;
    }

    /**
     * @return array{applied: int, unchanged: int, retrying: int, failed: int}
     */
    public function sync(): array
    {
        $c = ($this->container)();

        return $c->get(ChainSyncService::class)->run();
    }

    public function user(string $userId, ?Container $c = null): AuthUser
    {
        $c ??= ($this->container)();

        return AuthUser::fromRow((array) $c->get(UserRepository::class)->findAuthRow($userId));
    }
}
