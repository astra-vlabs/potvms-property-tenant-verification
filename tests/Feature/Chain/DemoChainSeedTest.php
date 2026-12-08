<?php

declare(strict_types=1);

namespace Tests\Feature\Chain;

use App\Core\Container;
use Tests\Support\ChainFactory;
use Tests\Support\FeatureTestCase;

/**
 * database/seeds/90_chain.php (CHAIN-ARCHITECTURE.md §2 C9, §10): the council endorser account and the
 * demo wallet bindings from database/seeds/chain_accounts.sql. Idempotent; never rebinds an account or
 * an address that is already bound.
 */
final class DemoChainSeedTest extends FeatureTestCase
{
    public function testCreatesTheCouncilEndorserAndBindsTheSeededAccounts(): void
    {
        $output = $this->seed();

        $council = $this->db->fetchOne(
            'SELECT u.id, u.role, u.institution_role, i.code, i.type
               FROM users u JOIN institutions i ON i.id = u.institution_id
              WHERE u.identifier = ?',
            ['council@hararecity.test'],
        );
        $this->assertSame(
            ['institution', 'endorser', 'HRE-CC', 'council'],
            [$council['role'], $council['institution_role'], $council['code'], $council['type']],
        );
        $binding = $this->db->fetchOne('SELECT address, chain_role, source FROM chain_accounts WHERE user_id = ?', [$council['id']]);
        $this->assertSame(
            [ChainFactory::WALLETS['council'], 3, 'demo_seed'],
            [$binding['address'], (int) $binding['chain_role'], $binding['source']],
        );
        $this->assertStringContainsString('1 new', $output);
        $this->assertStringContainsString('chain 1337 only', $output);
    }

    public function testIsIdempotentAndNeverRebindsAnAccountOrAnAddress(): void
    {
        $admin = $this->factory->user('platform_admin', ['identifier' => 'admin@potvms.test']);
        $landlord = $this->factory->user('landlord', ['identifier' => 'landlord@kopje.test']);
        $someoneElse = $this->factory->user('tenant');
        // Landlord A's demo address is already bound to another account: it must stay that way.
        (new ChainFactory($this->factory))->bind($someoneElse, ChainFactory::WALLETS['landlord']);

        $this->seed();
        $this->seed();

        $this->assertSame(ChainFactory::WALLETS['admin'], $this->db->fetchValue('SELECT address FROM chain_accounts WHERE user_id = ?', [$admin]));
        $this->assertNull($this->db->fetchValue('SELECT address FROM chain_accounts WHERE user_id = ?', [$landlord]));
        $holder = $this->db->fetchValue('SELECT user_id FROM chain_accounts WHERE address = ?', [ChainFactory::WALLETS['landlord']]);
        $this->assertSame($someoneElse, $holder);
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM users WHERE identifier = ?', ['council@hararecity.test']));
        $this->assertSame(1, (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM chain_accounts ca JOIN users u ON u.id = ca.user_id WHERE u.identifier = ?',
            ['council@hararecity.test'],
        ));
    }

    private function seed(): string
    {
        require_once self::BASE_PATH . '/database/seeds/DemoSeed.php';
        /** @var callable(Container): void $seed */
        $seed = require self::BASE_PATH . '/database/seeds/90_chain.php';
        ob_start();
        try {
            $seed($this->container());
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }
}
