<?php

declare(strict_types=1);

namespace Tests\Feature\Chain;

use App\Repositories\ChainAccountRepository;
use App\Services\Chain\AnchorCalls;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ReasonCodes;
use App\Services\Chain\WalletBindingService;
use Tests\Support\ChainFactory;
use Tests\Support\ChainFake;
use Tests\Support\FeatureTestCase;

/**
 * Wallet binding for every role (docs/CHAIN-ARCHITECTURE.md §2 C8, §15 F1, §16): a one-time challenge in the
 * §15 format, the signer recovered by the bridge and compared with the claimed address (never trusted), the
 * binding in chain_accounts, and the role grant queued as a Path B anchor carrying that binding; forged
 * signatures, replayed or expired challenges and other users' wallets are refused and audited; rebinding and
 * unbinding revoke the old wallet's role; rate limits per user.
 */
final class WalletBindingTest extends FeatureTestCase
{
    private const WALLET = '0x4b0897b0513fdc7c541b6d9d7e929c4e5364d2db';
    private const OTHER = '0x583031d1113ad414f02576bd6afabfb302140225';

    private ChainFake $chain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chain = ChainFake::install($this, $this->db);
        $this->withHeaders(['Accept' => 'application/json']);
    }

    /**
     * @return array{nonce: string, message: string, expires_at: string}
     */
    private function challenge(string $address): array
    {
        $response = $this->post('/account/wallet/nonce', ['address' => $address])->assertOk();

        return $response->json();
    }

    /**
     * @return array<string, mixed> the bind JSON
     */
    private function link(string $userId, string $address): array
    {
        $this->actingAs($userId);
        $challenge = $this->challenge($address);

        return $this->post('/account/wallet', [
            'address' => $address,
            'nonce' => $challenge['nonce'],
            'signature' => $this->chain->signature($address, $challenge['message']),
        ])->assertOk()->json();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function roleAnchors(string $address): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM chain_anchors WHERE record_key = ? AND action IN (?, ?) ORDER BY created_at, id',
            [ChainActions::addressKey($address), ChainActions::GRANT_ROLE, ChainActions::REVOKE_ROLE],
        );
    }

    public function testEveryRoleCanOpenTheWalletPage(): void
    {
        $endorserInstitution = $this->factory->institution('council', 'validity');
        foreach (
            [
            'tenant',
            'landlord',
            'platform_admin',
            'institution.verifier',
            'institution.officer',
            'institution.supervisor',
            'institution.auditor',
            ] as $role
        ) {
            $this->withHeaders([]);
            $this->actingAs($this->factory->user($role))->get('/account/wallet')->assertOk()->assertSee('What a wallet binding is')
                ->assertSeeRaw('data-wallet-bind');
        }
        $endorser = $this->factory->user('institution.endorser', ['institution_id' => $endorserInstitution]);
        $this->actingAs($endorser)->get('/account/wallet')->assertOk()->assertSee('Not linked');
        $this->asGuest()->get('/account/wallet')->assertRedirect('/login');
    }

    public function testTheChallengeHasTheSection15FormatAndIsTheUsersOwn(): void
    {
        $tenant = $this->factory->tenant();
        $this->actingAs($tenant['user_id']);
        $challenge = $this->challenge(self::WALLET);

        $lines = explode("\n", $challenge['message']);
        $this->assertSame('POTVMS wallet binding', $lines[0]);
        $this->assertSame('Address: ' . self::WALLET, $lines[1]);
        $this->assertSame('Chain ID: 1337', $lines[2]);
        $this->assertSame('Nonce: ' . $challenge['nonce'], $lines[3]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $challenge['nonce']);
        $row = $this->db->fetchOne('SELECT * FROM chain_binding_nonces WHERE nonce = ?', [$challenge['nonce']]);
        $this->assertSame($tenant['user_id'], $row['user_id']);
        $this->assertNull($row['used_at']);
        $this->assertSame(600, strtotime((string) $row['expires_at']) - strtotime((string) $row['created_at']));
        $this->assertAudited('chain.wallet.challenge', 'success', $tenant['user_id']);

        $this->post('/account/wallet/nonce', ['address' => '0x1234'])->assertStatus(422);
    }

    public function testATenantLinksAWalletAndItsTenantRoleIsQueuedWithTheBinding(): void
    {
        $tenant = $this->factory->tenant('identity_checked');
        $result = $this->link($tenant['user_id'], self::WALLET);

        $this->assertTrue($result['ok']);
        $this->assertSame('bound', $result['outcome']);
        $binding = $this->db->fetchOne('SELECT * FROM chain_accounts WHERE user_id = ?', [$tenant['user_id']]);
        $this->assertSame(
            [self::WALLET, ChainAccountRepository::SOURCE_SIGNATURE, null],
            [$binding['address'], $binding['source'], $binding['chain_role']],
        );
        $this->assertStringStartsWith("POTVMS wallet binding\nAddress: " . self::WALLET, (string) $binding['binding_message']);
        $recover = $this->chain->requestsTo('/recover');
        $this->assertCount(1, $recover);
        $this->assertSame($binding['binding_message'], $recover[0]['body']['message'], 'the server checks exactly the message it issued');
        $this->assertSame(
            0,
            (int) $this->db->fetchValue('SELECT COUNT(*) FROM chain_binding_nonces WHERE user_id = ? AND used_at IS NULL', [$tenant['user_id']]),
        );

        [$grant] = $this->roleAnchors(self::WALLET);
        $this->assertSame(['grant_role', 'B', 'account', $binding['id'], 'pending', $tenant['user_id']], [
            $grant['action'], $grant['signing_path'], $grant['record_type'], $grant['record_id'], $grant['status'], $grant['actor_user_id'],
        ]);
        $this->assertNotNull($grant['next_attempt_at'], 'Path B anchors are queued for the anchor-chain job');
        $this->assertSame(
            $this->chain->deployment->encodeCall(
                'POTVMSRegistry',
                'grantRole',
                [self::WALLET, ReasonCodes::ROLE_TENANT, AnchorCalls::ZERO_BYTES32, 0],
            ),
            $grant['calldata'],
        );
        $this->assertAudited('chain.wallet.bind', 'success', $tenant['user_id']);
        $this->assertAudited('chain.anchor.prepare', 'success', $grant['id']);

        // The page shows the linked wallet and the role being granted.
        $this->withHeaders([]);
        $this->get('/account/wallet')->assertOk()->assertSee(self::WALLET)->assertSee('Proven by signature')->assertSee('Being granted');
    }

    public function testRolesFollowThePotvmsRoleAndTheAdminGetsNone(): void
    {
        $bank = $this->factory->institution('bank', 'confirmation');
        $verifier = $this->factory->user('institution.verifier', ['institution_id' => $bank]);
        $this->link($verifier, self::WALLET);
        [$grant] = $this->roleAnchors(self::WALLET);
        $this->assertSame(
            $this->chain->deployment->encodeCall(
                'POTVMSRegistry',
                'grantRole',
                [self::WALLET, ReasonCodes::ROLE_INSTITUTION, ChainKeys::institutionKey($bank), 2],
            ),
            $grant['calldata'],
        );

        $officer = $this->factory->user('institution.officer');
        $this->link($officer, self::OTHER);
        $institution = (string) $this->db->fetchValue('SELECT institution_id FROM users WHERE id = ?', [$officer]);
        $this->assertSame(
            $this->chain->deployment->encodeCall(
                'POTVMSRegistry',
                'grantRole',
                [self::OTHER, ReasonCodes::ROLE_ZRP_OFFICER, ChainKeys::institutionKey($institution), 3],
            ),
            $this->roleAnchors(self::OTHER)[0]['calldata'],
        );

        $admin = $this->factory->user('platform_admin');
        $this->link($admin, ChainFake::SYSTEM_SIGNER);
        $this->assertSame([], $this->roleAnchors(ChainFake::SYSTEM_SIGNER), 'the admin acts on chain through the deployer wallet');
        $this->withHeaders([]);
        $this->get('/account/wallet')->assertOk()->assertSee('Deployer (platform administrator)');
    }

    public function testAForgedSignatureIsRefusedAuditedAndUsesTheChallengeUp(): void
    {
        $tenant = $this->factory->tenant();
        $this->actingAs($tenant['user_id']);
        $challenge = $this->challenge(self::WALLET);
        $forged = $this->chain->forgedSignature($challenge['message'], self::OTHER);

        $response = $this->post('/account/wallet', ['address' => self::WALLET, 'nonce' => $challenge['nonce'], 'signature' => $forged]);

        $response->assertStatus(422);
        $this->assertSame('signer_mismatch', $response->json()['error']);
        $this->assertNull($this->db->fetchOne('SELECT id FROM chain_accounts WHERE user_id = ?', [$tenant['user_id']]), 'the claim is never trusted');
        $this->assertSame([], $this->roleAnchors(self::WALLET));
        $this->assertAudited('chain.wallet.bind', 'denied', $tenant['user_id']);
        $this->assertStringNotContainsString(
            $forged,
            (string) $this->auditEntries('chain.wallet.bind')[0]['context'],
            'no signature in the audit trail',
        );

        // The same challenge cannot be tried again, even with a genuine signature.
        $genuine = $this->chain->signature(self::WALLET, $challenge['message']);
        $retry = $this->post('/account/wallet', ['address' => self::WALLET, 'nonce' => $challenge['nonce'], 'signature' => $genuine]);
        $retry->assertStatus(409);
        $this->assertSame('nonce_invalid', $retry->json()['error']);
    }

    public function testAChallengeCannotBeReplayedOrUsedByAnotherUserOrAfterItExpires(): void
    {
        $tenant = $this->factory->tenant();
        $this->actingAs($tenant['user_id']);
        $challenge = $this->challenge(self::WALLET);
        $signature = $this->chain->signature(self::WALLET, $challenge['message']);
        $fields = ['address' => self::WALLET, 'nonce' => $challenge['nonce'], 'signature' => $signature];

        // Someone else cannot use this user's challenge.
        $other = $this->factory->tenant();
        $this->actingAs($other['user_id']);
        $this->assertSame('nonce_invalid', $this->post('/account/wallet', $fields)->assertStatus(409)->json()['error']);

        $this->actingAs($tenant['user_id']);
        $this->post('/account/wallet', $fields)->assertOk();
        $this->assertSame('nonce_invalid', $this->post('/account/wallet', $fields)->assertStatus(409)->json()['error'], 'replay');

        $late = $this->challenge(self::OTHER);
        $this->db->run('UPDATE chain_binding_nonces SET expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE nonce = ?', [$late['nonce']]);
        $expired = $this->post('/account/wallet', [
            'address' => self::OTHER, 'nonce' => $late['nonce'], 'signature' => $this->chain->signature(self::OTHER, $late['message']),
        ]);
        $this->assertSame('nonce_expired', $expired->assertStatus(409)->json()['error']);
    }

    public function testMalformedInputIsRefusedBeforeTheBridgeIsAsked(): void
    {
        $tenant = $this->factory->tenant();
        $this->actingAs($tenant['user_id']);
        $challenge = $this->challenge(self::WALLET);
        foreach (
            [
            ['address' => 'not-an-address', 'nonce' => $challenge['nonce'], 'signature' => '0x' . str_repeat('ab', 65)],
            ['address' => self::WALLET, 'nonce' => 'xyz', 'signature' => '0x' . str_repeat('ab', 65)],
            ['address' => self::WALLET, 'nonce' => $challenge['nonce'], 'signature' => '0x1234'],
            ] as $fields
        ) {
            $this->post('/account/wallet', $fields)->assertStatus(422);
        }
        $this->assertSame([], $this->chain->requestsTo('/recover'));
    }

    public function testAWalletLinkedToSomeoneElseIsRefused(): void
    {
        $first = $this->factory->tenant();
        $this->link($first['user_id'], self::WALLET);
        $second = $this->factory->tenant();
        $this->actingAs($second['user_id']);
        $challenge = $this->challenge(self::WALLET);
        $response = $this->post('/account/wallet', [
            'address' => self::WALLET, 'nonce' => $challenge['nonce'], 'signature' => $this->chain->signature(self::WALLET, $challenge['message']),
        ]);

        $this->assertSame('address_taken', $response->assertStatus(409)->json()['error']);
        $this->assertSame($first['user_id'], $this->db->fetchValue('SELECT user_id FROM chain_accounts WHERE address = ?', [self::WALLET]));
    }

    public function testRebindingRevokesTheOldWalletsRoleAndGrantsTheNewOne(): void
    {
        $tenant = $this->factory->tenant();
        $bindingId = $this->chain->bindWallet($tenant['user_id'], self::WALLET, ReasonCodes::ROLE_TENANT);

        $result = $this->link($tenant['user_id'], self::OTHER);

        $this->assertSame('rebound', $result['outcome']);
        $row = $this->db->fetchOne('SELECT * FROM chain_accounts WHERE user_id = ?', [$tenant['user_id']]);
        $this->assertSame(
            [$bindingId, self::OTHER, null],
            [$row['id'], $row['address'], $row['chain_role']],
            'one wallet per user: replaced in place',
        );
        [$revoke] = $this->roleAnchors(self::WALLET);
        $this->assertSame(['revoke_role', 'B', 'pending'], [$revoke['action'], $revoke['signing_path'], $revoke['status']]);
        $this->assertSame($this->chain->deployment->encodeCall('POTVMSRegistry', 'revokeRole', [self::WALLET]), $revoke['calldata']);
        [$grant] = $this->roleAnchors(self::OTHER);
        $this->assertSame('grant_role', $grant['action']);
        $context = json_decode((string) $this->auditEntries('chain.wallet.bind')[0]['context'], true);
        $this->assertSame(
            ['rebound', self::WALLET, 'queued', 'queued'],
            [$context['outcome'], $context['previous_address'], $context['revoke'], $context['grant']],
        );
    }

    public function testRebindingDropsAnUnsentGrantOfTheOldWallet(): void
    {
        $tenant = $this->factory->tenant();
        $this->link($tenant['user_id'], self::WALLET);
        [$grant] = $this->roleAnchors(self::WALLET);

        $this->link($tenant['user_id'], self::OTHER);

        $old = $this->db->fetchOne('SELECT status, last_error FROM chain_anchors WHERE id = ?', [$grant['id']]);
        $this->assertSame(['failed', 'superseded'], [$old['status'], $old['last_error']]);
        $this->assertCount(1, $this->roleAnchors(self::WALLET), 'nothing was ever granted: no revocation needed');
    }

    public function testUnbindingRemovesTheBindingAndRevokesItsRole(): void
    {
        $tenant = $this->factory->tenant();
        $this->chain->bindWallet($tenant['user_id'], self::WALLET, ReasonCodes::ROLE_TENANT);
        $this->actingAs($tenant['user_id']);
        $this->post('/account/wallet/unbind')->assertOk();

        $this->assertNull($this->db->fetchOne('SELECT id FROM chain_accounts WHERE user_id = ?', [$tenant['user_id']]));
        [$revoke] = $this->roleAnchors(self::WALLET);
        $this->assertSame('revoke_role', $revoke['action']);
        $this->assertAudited('chain.wallet.unbind', 'success', $tenant['user_id']);
        $this->assertSame('not_bound', $this->post('/account/wallet/unbind')->assertStatus(409)->json()['error']);

        // An admin's deployer wallet is never revoked.
        $admin = $this->factory->user('platform_admin');
        (new ChainFactory($this->factory))->bind($admin, ChainFake::SYSTEM_SIGNER, ReasonCodes::ROLE_PLATFORM_ADMIN);
        $this->actingAs($admin)->post('/account/wallet/unbind')->assertOk();
        $this->assertSame([], $this->roleAnchors(ChainFake::SYSTEM_SIGNER));
    }

    public function testAPendingTenantIsLinkedAndGetsTheRoleOnceTheIdentityIsChecked(): void
    {
        $tenant = $this->factory->tenant('pending');
        $this->link($tenant['user_id'], self::WALLET);
        $this->assertSame([], $this->roleAnchors(self::WALLET), '§12.3: no TENANT role before the identity check');
        $this->withHeaders([]);
        $this->get('/account/wallet')->assertOk()->assertSee('No role for this account')->assertSee('The tenant identity is not checked yet');

        $wallets = $this->container()->get(WalletBindingService::class);
        $this->assertSame(['granted' => 0, 'revoked' => 0], $wallets->reconcileRoles());
        $this->db->run('UPDATE tenant_profiles SET trust_tier = ? WHERE id = ?', ['identity_checked', $tenant['profile_id']]);
        $this->assertSame(['granted' => 1, 'revoked' => 0], $wallets->reconcileRoles());
        $this->assertSame(['granted' => 0, 'revoked' => 0], $wallets->reconcileRoles(), 'a grant in flight is not queued twice');
        $this->assertSame('grant_role', $this->roleAnchors(self::WALLET)[0]['action']);
    }

    public function testARoleWriteThatFailedForGoodIsNotQueuedAgainEveryRun(): void
    {
        $tenant = $this->factory->tenant();
        $this->chain->bindWallet($tenant['user_id'], self::WALLET, null);
        $wallets = $this->container()->get(WalletBindingService::class);
        $this->assertSame(1, $wallets->reconcileRoles()['granted']);
        $grant = $this->roleAnchors(self::WALLET)[0];

        $this->db->run('UPDATE chain_anchors SET status = ?, last_error = ? WHERE id = ?', ['failed', 'role_mismatch', $grant['id']]);
        $this->assertSame(['granted' => 0, 'revoked' => 0], $wallets->reconcileRoles(), 'a person must look at it');
        $this->assertCount(1, $this->roleAnchors(self::WALLET));

        $this->db->run('UPDATE chain_anchors SET last_error = ? WHERE id = ?', ['superseded', $grant['id']]);
        $this->assertSame(1, $wallets->reconcileRoles()['granted'], 'a superseded grant is simply made again');
    }

    public function testASuspendedAccountsWalletLosesItsRole(): void
    {
        $tenant = $this->factory->tenant();
        $this->chain->bindWallet($tenant['user_id'], self::WALLET, ReasonCodes::ROLE_TENANT);
        $wallets = $this->container()->get(WalletBindingService::class);
        $this->assertSame(0, $wallets->reconcileRoles()['revoked']);

        $this->db->run('UPDATE users SET status = ? WHERE id = ?', ['suspended', $tenant['user_id']]);
        $this->assertSame(['granted' => 0, 'revoked' => 1], $wallets->reconcileRoles());
        $this->assertSame('revoke_role', $this->roleAnchors(self::WALLET)[0]['action']);
    }

    public function testChallengesAndFailedBindingsAreRateLimitedPerUser(): void
    {
        $tenant = $this->factory->tenant();
        $this->actingAs($tenant['user_id']);
        for ($i = 0; $i < 10; $i++) {
            $this->post('/account/wallet/nonce', ['address' => self::WALLET])->assertOk();
        }
        $this->post('/account/wallet/nonce', ['address' => self::WALLET])->assertStatus(429);
        $this->assertAudited('security.throttled', 'denied');

        $other = $this->factory->tenant();
        $this->actingAs($other['user_id']);
        for ($i = 0; $i < 5; $i++) {
            $challenge = $this->challenge(self::WALLET);
            $this->post('/account/wallet', [
                'address' => self::WALLET, 'nonce' => $challenge['nonce'], 'signature' => $this->chain->forgedSignature(
                    $challenge['message'],
                    self::OTHER,
                ),
            ])->assertStatus(422);
        }
        $this->post('/account/wallet', ['address' => self::WALLET, 'nonce' => str_repeat('a', 64), 'signature' => '0x' . str_repeat('ab', 65)])
            ->assertStatus(429);
    }

    public function testTheBridgeBeingDownIsHonestAndKeepsTheChallenge(): void
    {
        $tenant = $this->factory->tenant();
        $this->actingAs($tenant['user_id']);
        $challenge = $this->challenge(self::WALLET);
        $signature = $this->chain->signature(self::WALLET, $challenge['message']);
        $this->chain->bridgeDown();
        $fields = ['address' => self::WALLET, 'nonce' => $challenge['nonce'], 'signature' => $signature];

        $this->assertSame('bridge_unavailable', $this->post('/account/wallet', $fields)->assertStatus(503)->json()['error']);

        $this->chain->bridgeUp();
        $this->post('/account/wallet', $fields)->assertOk();
    }

    /**
     * Second review (low, binding message): the challenge names the site and the account it links the wallet to, and
     * is usable only for the address it was issued for. A challenge an attacker obtains for a victim's wallet on the
     * attacker's own account names the attacker's account code, which the victim's own wallet page does not show.
     */
    public function testTheChallengeNamesTheSiteAndTheAccountAndServesOnlyItsOwnAddress(): void
    {
        $tenant = $this->factory->tenant();
        $this->actingAs($tenant['user_id']);
        $challenge = $this->post('/account/wallet/nonce', ['address' => self::WALLET])->assertOk()->json();
        $code = WalletBindingService::accountCode($tenant['user_id']);
        $this->assertMatchesRegularExpression('/^AC-[0-9A-F]{4}-[0-9A-F]{4}$/D', $code);
        $lines = explode("\n", (string) $challenge['message']);
        $this->assertSame(
            ['POTVMS wallet binding', 'Address: ' . strtolower(self::WALLET), 'Chain ID: 1337', 'Nonce: ' . $challenge['nonce']],
            array_slice($lines, 0, 4),
        );
        $this->assertContains('URI: ' . self::uri($this->container()), $lines);
        $this->assertContains('Account: ' . $code, $lines);
        $this->get('/account/wallet')->assertOk()->assertSee($code);
        $this->assertNotSame($code, WalletBindingService::accountCode($this->factory->tenant()['user_id']), 'one code per account');

        // The same challenge, signed by another wallet the user controls, links nothing: it was issued for WALLET.
        $other = '0x' . str_repeat('ab', 20);
        $text = str_replace('Address: ' . strtolower(self::WALLET), 'Address: ' . $other, (string) $challenge['message']);
        $fields = ['address' => $other, 'nonce' => $challenge['nonce'], 'signature' => $this->chain->signature($other, $text)];
        $refused = $this->post('/account/wallet', $fields)->assertStatus(409)->json();
        $this->assertSame('nonce_address_mismatch', $refused['error']);
        $this->assertNull($this->db->fetchOne('SELECT id FROM chain_accounts WHERE user_id = ?', [$tenant['user_id']]));
        $this->assertAudited('chain.wallet.bind', 'denied');
    }

    private static function uri(\App\Core\Container $container): string
    {
        $url = rtrim((string) $container->get(\App\Core\Config::class)->get('app.url', ''), '/');

        return $url !== '' ? $url : WalletBindingService::DEFAULT_URI;
    }

    public function testWithoutJavascriptTheChallengeIsShownAndTheSignaturePasted(): void
    {
        $this->withHeaders([]);
        $tenant = $this->factory->tenant();
        $this->actingAs($tenant['user_id']);
        $page = $this->post('/account/wallet/nonce', ['address' => self::WALLET])->assertRedirect('/account/wallet')->follow();
        $page->assertSee('POTVMS wallet binding')->assertSee('Verify and link');
        $row = $this->db->fetchOne('SELECT nonce, created_at, expires_at FROM chain_binding_nonces WHERE user_id = ?', [$tenant['user_id']]);
        $text = WalletBindingService::message(
            self::WALLET,
            1337,
            (string) $row['nonce'],
            (string) $row['created_at'],
            (string) $row['expires_at'],
            self::uri($this->container()),
            WalletBindingService::accountCode($tenant['user_id']),
        );
        $page->assertSee('Nonce: ' . $row['nonce']);

        $this->post(
            '/account/wallet',
            ['address' => self::WALLET, 'nonce' => $row['nonce'], 'signature' => $this->chain->signature(self::WALLET, $text)],
        )
            ->assertRedirect('/account/wallet')->follow()->assertSee('Your wallet is linked to your account.');
    }
}
