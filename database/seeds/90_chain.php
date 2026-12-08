<?php

declare(strict_types=1);

use App\Core\Container;
use App\Core\Database;
use App\Core\Uuid;
use App\Repositories\ChainAccountRepository;

require_once __DIR__ . '/DemoSeed.php';

/*
 * Blockchain layer demo accounts (docs/CHAIN-ARCHITECTURE.md §2 C9, §10), on top of every earlier seed:
 *
 *   council@hararecity.test   Harare City Council (HRE-CC), institution role 'endorser': the council
 *                             staff member who endorses properties on chain (COUNCIL role, wallet 1).
 *   chain_accounts            the ten §10 demo wallets bound to their POTVMS accounts, source 'demo_seed',
 *                             from database/seeds/chain_accounts.sql (the mapping as data). Tenant B
 *                             (farai.mazarura@inbox.test) comes from 80_history.php.
 *
 * The wallets are Ganache's PUBLISHED test accounts: development chain 1337 only, no value, and the
 * repository holds no private key. Nothing here touches a chain; bin/chain-seed-plan.php and
 * contracts/scripts/seed-demo.js put the demo register on chain afterwards.
 *
 * Idempotent: an account already bound (to any address), or an address already bound (to anyone), is left
 * as it is; missing accounts are reported and skipped. Skips quietly before migration 171.
 */

return static function (Container $c): void {
    $db = $c->get(Database::class);
    if ($db->fetchValue("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'chain_accounts'") < 1) {
        echo "  skipped  90_chain.php (migration 171_create_chain_tables not applied)\n";

        return;
    }

    // Harare City Council exists from 80_history.php; created here with the same details if that seed was skipped.
    $council = DemoSeed::institution($db, 'HRE-CC', 'Harare City Council', 'council', 'validity', DemoSeed::daysAgo(75, '09:40:00'));
    DemoSeed::user(
        $db,
        'council@hararecity.test',
        'Tatenda Mukwena',
        'institution',
        $council,
        'endorser',
        createdAt: DemoSeed::daysAgo(74, '10:30:00'),
    );

    $accounts = $c->get(ChainAccountRepository::class);
    $bound = 0;
    $missing = [];
    foreach ($accounts->demoWalletMapping() as $wallet) {
        $userId = DemoSeed::idBy($db, 'users', 'identifier', $wallet['identifier']);
        if ($userId === null) {
            $missing[] = $wallet['account_index'];
            continue;
        }
        if ($accounts->findByUser($userId) !== null || $accounts->findByAddress($wallet['address']) !== null) {
            continue;
        }
        $accounts->insert([
            'id' => Uuid::v4(),
            'user_id' => $userId,
            'address' => $wallet['address'],
            'chain_role' => $wallet['chain_role'],
            'binding_message' => null,
            'signature_proof' => null,
            'source' => ChainAccountRepository::SOURCE_DEMO_SEED,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);
        $bound++;
    }

    echo '  chain    demo wallets bound: ' . $bound . ' new'
        . ($missing === [] ? '' : '; accounts not seeded yet for wallet(s) ' . implode(', ', $missing))
        . " (public Ganache test keys, chain 1337 only)\n";
};
