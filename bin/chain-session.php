<?php

declare(strict_types=1);

/*
 * Development sign-in for the wallet simulator (contracts/scripts/wallet-sim.js) and the end-to-end chain run
 * (bin/chain-e2e.php, tests/Integration/Chain): creates a REAL signed-in PHP session in the application's own
 * session store (storage/sessions, NativeSessionStore) for a seeded account and prints what an HTTP client needs
 * to use it against the running app (`php -S`, Apache):
 *
 *   php bin/chain-session.php --as=tendai@potvms.test
 *   {"cookie":"POTVMSSESSID","session":"…","csrf":"…","user_id":"…","role":"tenant","institution_role":null}
 *
 * Every request made with that cookie then goes through the whole kernel as a browser's would: Throttle, Csrf
 * (the printed token, as the _token field or the X-CSRF-Token header), Auth, ActiveAccount, Role, then the guards.
 *
 * Why not the login form: this is the snapshot tool's in-process sign-in (bin/snapshot.php) and
 * FeatureTestCase::actingAs() persisted to the real store. It skips the password AND the second factor, which is
 * what makes it usable for the roles that must enrol MFA before their first sign-in (institution.supervisor,
 * platform_admin). For the same reason it is a development tool only (second review, CHAIN-ARCHITECTURE.md §18):
 *   - it runs only with APP_ENV local or testing, never on any other (staging, a misconfigured server, a missing
 *     APP_ENV), and only with the chain layer on against the development chain 1337, the one thing it exists for;
 *   - it refuses an account that is not active;
 *   - every session it makes is audited as auth.login with via "dev_tool" (the tool is named, so these sessions
 *     stand out in the audit trail), besides the session file.
 * The session is an ordinary one (idle and absolute timeouts apply; logging out destroys it).
 *
 * The environment decides which database and store are used, exactly as for the app it will talk to:
 * APP_ENV=testing + DB_TEST_NAME for a test server, POTVMS_ENV_FILE for an overlaid configuration.
 */

use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\RequestContext;
use App\Core\Session;
use App\Services\Audit;
use App\Services\Chain\ChainMode;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$options = getopt('', ['as:', 'help']);
if (isset($options['help']) || !isset($options['as']) || !is_string($options['as']) || trim($options['as']) === '') {
    fwrite(STDERR, "Usage: php bin/chain-session.php --as=<account identifier>\n");
    exit(isset($options['help']) ? 0 : 2);
}
$identifier = strtolower(trim($options['as']));

$container = Bootstrap::createContainer($basePath);
$config = $container->get(Config::class);
$env = (string) $config->get('app.env', '');
if (!in_array($env, ['local', 'testing'], true)) {
    fwrite(STDERR, 'Refusing: bin/chain-session.php signs in without a password; it is a development tool'
        . " (APP_ENV local or testing only, not \"{$env}\").\n");
    exit(1);
}
$mode = $container->get(ChainMode::class);
if (!$mode->enabled() || !$mode->devChain()) {
    fwrite(STDERR, "Refusing: bin/chain-session.php serves the development chain only (the chain layer on, chain 1337).\n");
    exit(1);
}
$container->get(RequestContext::class)->setCli('chain-session');

$user = $container->get(Database::class)->fetchOne(
    'SELECT id, session_version, role, institution_role, status FROM users WHERE identifier = ?',
    [$identifier],
);
if ($user === null) {
    fwrite(STDERR, "No account with identifier {$identifier}.\n");
    exit(1);
}
if ($user['status'] !== 'active') {
    fwrite(STDERR, "The account {$identifier} is {$user['status']}, not active.\n");
    exit(1);
}

$session = $container->get(Session::class);
$session->start();
$session->login((string) $user['id'], (int) $user['session_version']);
$container->get(Database::class)->transaction(static fn () => $container->get(Audit::class)->record(
    'auth.login',
    'user',
    (string) $user['id'],
    context: ['via' => 'dev_tool', 'tool' => 'bin/chain-session.php'],
    actorUserId: (string) $user['id'],
));
$token = $container->get(Csrf::class)->token();
$id = $session->id();
session_write_close();

echo json_encode([
    'cookie' => (string) $config->get('session.cookie_name', 'POTVMSSESSID'),
    'session' => $id,
    'csrf' => $token,
    'user_id' => (string) $user['id'],
    'role' => (string) $user['role'],
    'institution_role' => $user['institution_role'] === null ? null : (string) $user['institution_role'],
], JSON_UNESCAPED_SLASHES) . "\n";
