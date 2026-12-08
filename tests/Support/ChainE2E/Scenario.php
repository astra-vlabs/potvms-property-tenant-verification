<?php

declare(strict_types=1);

namespace Tests\Support\ChainE2E;

use App\Core\Keccak;
use App\Services\Chain\ChainActions;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainReader;
use Closure;
use DateTimeImmutable;
use PDO;
use RuntimeException;

/**
 * The end-to-end chain run (docs/CHAIN-E2E.md): every chain flow of POTVMS driven the way people drive it, on
 * a real development chain, through the real app, bridge, indexer and worker, with the MetaMask stand-in
 * (contracts/scripts/wallet-sim.js) signing each attestation with the acting demo account's own wallet:
 *
 *   binding    personal_sign wallet binding: unlink (Path B revokeRole) and link again (Path B grantRole with the
 *              wallet's own signature, which the bridge checks)
 *   property   a NEW property: the landlord anchors it, the council endorses it (both Path A)
 *   recommit   §18: the endorsed property's address is corrected in the register; the administrator re-commits it
 *              with the deployer wallet (the endorsement reset on chain, as in the register) and the council endorses
 *              it again; a post-back of another party's transaction hash is refused (tx-hash squatting)
 *   tenancy    a NEW tenancy: the landlord proposes, the named tenant confirms (Path A). TC29: MySQL stays
 *              "awaiting confirmation" after the post-back and after the indexer's confirmation, and turns active
 *              only when chain-sync applies the confirmed event; another wallet's confirmation reverts
 *   certificate the admin approves a certificate: Path B through the anchor-chain job and the bridge; TC31: the
 *              public verification, and a raw eth_call of verify(key) with no session and no wallet
 *   tamper     TC30: a tenancy edited behind POTVMS's back is reported as tampered, and matches again once restored
 *   zrp        TC32: the officer requests, the officer's own wallet trying to decide it reverts (SelfDecision,
 *              decoded) and POTVMS refuses the officer the review, the supervisor decides, the case data opens
 *   audit      TC33: an audit entry's Merkle proof validates against the anchored root; a tampered leaf does not
 *   revoked    TC34: a revoked certificate reads REVOKED from the contract
 *   outage     TC35: the chain stops; records still save, anchors wait, pages say so; the SAME chain comes back
 *              (persisted) and everything catches up; optionally (reset) a NEW chain instance and the recovery
 *   expired    TC34: a certificate past its expiry reads EXPIRED (evm_increaseTime through the local guard:
 *              the chain's clock moves for good, so this runs last)
 *
 * Every check goes through $check(bool, string) (PHPUnit assertions in the Integration test, exceptions in
 * bin/chain-e2e.php) and $log. Nothing here writes personal data anywhere but through the app itself; the demo
 * subject of the ZRP request is the seeded demo tenant.
 */
final class Scenario
{
    public const STEPS = ['binding', 'property', 'recommit', 'tenancy', 'certificate', 'tamper', 'zrp', 'audit', 'revoked', 'outage', 'expired'];

    public const LANDLORD = 'landlord@kopje.test';
    public const COUNCIL = 'council@hararecity.test';
    public const TENANT = 'tendai@potvms.test';
    public const OTHER_TENANT_ACCOUNT = 5; // farai.mazarura@inbox.test's development wallet
    public const ADMIN = 'admin@potvms.test';
    public const VERIFIER = 'verifier@cbz.test';
    public const OFFICER = 'officer@zrp.test';
    public const OFFICER_ACCOUNT = 7;
    public const SUPERVISOR = 'supervisor@zrp.test';
    public const AUDITOR = 'auditor@oversight.test';
    /** The seeded demo tenant's national ID (database/seeds/00_base.php): the ZRP request's subject. */
    public const DEMO_SUBJECT_ID = '63-123456 A 42';

    private const ROLE_INSTITUTION = 6;

    private readonly Client $client;
    private readonly Closure $check;
    private readonly Closure $log;
    private readonly string $run;

    /** @var array<string, mixed> what the steps found (ids, anchors, blocks), for the report and later steps */
    private array $facts = [];

    /** @var list<array{step: string, ok: bool, what: string}> */
    private array $checks = [];

    private string $current = '';

    public function __construct(private readonly Target $target, callable $check, callable $log)
    {
        $this->client = new Client($target);
        $this->check = Closure::fromCallable($check);
        $this->log = Closure::fromCallable($log);
        $this->run = date('ymd-His');
    }

    /**
     * Runs the steps in order (a later step uses what an earlier one made) and returns the report.
     *
     * @param list<string> $steps
     * @param array{reset?: bool} $options reset: in the outage step, also recover from a NEW chain instance
     * @return array{run: string, steps: list<string>, facts: array<string, mixed>, checks: list<array{step: string, ok: bool, what: string}>}
     */
    public function run(array $steps = self::STEPS, array $options = []): array
    {
        foreach ($steps as $step) {
            if (!in_array($step, self::STEPS, true)) {
                throw new RuntimeException("Unknown step {$step}.");
            }
            $this->current = $step;
            ($this->log)('');
            ($this->log)('=== ' . $step);
            match ($step) {
                'binding' => $this->binding(),
                'property' => $this->property(),
                'recommit' => $this->recommit(),
                'tenancy' => $this->tenancy(),
                'certificate' => $this->certificate(),
                'tamper' => $this->tamper(),
                'zrp' => $this->zrp(),
                'audit' => $this->audit(),
                'revoked' => $this->revoked(),
                'outage' => $this->outage((bool) ($options['reset'] ?? false)),
                'expired' => $this->expired(),
            };
        }

        return ['run' => $this->run, 'steps' => $steps, 'facts' => $this->facts, 'checks' => $this->checks];
    }

    // ------------------------------------------------------------------ the steps

    /** personal_sign binding, and the role writes it causes (Path B through the bridge). */
    private function binding(): void
    {
        $address = $this->walletOf(self::VERIFIER);
        $this->expect($address !== null, 'the verifier has a linked wallet to start with');
        $unbind = $this->client->wallet(self::VERIFIER, ['unbind']);
        $this->expect($unbind['code'] === 0 && ($unbind['result']['ok'] ?? false) === true, 'unlinking the wallet is accepted', $unbind);
        $this->expect($this->walletOf(self::VERIFIER) === null, 'the binding is gone from chain_accounts');
        $revoke = $this->latestAnchor('account', null, 'revoke_role', ChainActions::addressKey((string) $address));
        $this->expect($revoke !== null && $revoke['signing_path'] === 'B', 'a Path B revoke_role is queued for the old wallet');
        $this->settle((string) $revoke['id']);
        $this->expect($this->roleOf((string) $address) === 0, 'the registry no longer gives that wallet a role');

        $bind = $this->client->wallet(self::VERIFIER, ['bind']);
        $this->expect(
            $bind['code'] === 0 && ($bind['result']['outcome'] ?? null) === 'bound',
            'personal_sign binding: the bridge recovered the signer and POTVMS linked it',
            $bind,
        );
        $row = $this->one(
            'SELECT a.id, a.source, a.chain_role FROM chain_accounts a JOIN users u ON u.id = a.user_id WHERE u.identifier = ?',
            [self::VERIFIER],
        );
        $this->expect(($row['source'] ?? null) === 'signature', 'the binding is a signature binding (the holder proved the key)');
        $grant = $this->latestAnchor('account', (string) $row['id'], 'grant_role');
        $this->expect($grant !== null && $grant['signing_path'] === 'B', 'a Path B grant_role carrying the signed binding is queued');
        $this->settle((string) $grant['id']);
        $after = $this->one('SELECT chain_role FROM chain_accounts WHERE id = ?', [(string) $row['id']]);
        $this->expect((int) ($after['chain_role'] ?? 0) === self::ROLE_INSTITUTION, 'chain-sync recorded the role the chain granted');
        $this->expect($this->roleOf((string) $address) === self::ROLE_INSTITUTION, 'the registry gives the wallet INSTITUTION again');
        $this->facts['binding'] = ['address' => $address, 'grant_anchor' => $grant['id'], 'revoke_anchor' => $revoke['id']];
    }

    /** A NEW property: anchored by the landlord's wallet, endorsed by the council's (Path A both). */
    private function property(): void
    {
        $stand = 'E2E-' . strtoupper(str_replace('-', '', $this->run));
        $registered = $this->client->post(self::LANDLORD, '/landlord/properties', [
            'stand_number' => $stand,
            'address' => '14 Jacaranda Close',
            'city' => 'Harare',
            'locality' => 'Avondale',
            'property_type' => 'residential',
            'occupancy_type' => 'single',
        ]);
        $id = $this->idFrom($registered, '#^/landlord/properties/([0-9a-f-]{36})$#');
        $this->expect($id !== null, 'the landlord registers a new property', $registered);
        $this->facts['property'] = ['id' => $id, 'stand' => $stand];

        $this->client->post(self::LANDLORD, '/landlord/properties/' . $id . '/chain/anchor');
        $anchor = $this->sign(self::LANDLORD, '/landlord/properties/' . $id, 'the landlord signs the anchor with their own wallet');
        $this->settle($anchor);
        $this->expect($this->isTrue('PropertyAnchor', 'exists', [ChainKeys::propertyKey($id)]), 'PropertyAnchor holds the property');

        $queue = $this->client->get(self::COUNCIL, '/council/properties/' . $id);
        $this->expect($queue['status'] === 200 && str_contains($queue['body'], 'Ready to endorse'), 'the council sees it ready to endorse');
        $this->client->post(self::COUNCIL, '/council/properties/' . $id . '/endorse');
        $endorse = $this->sign(self::COUNCIL, '/council/properties/' . $id, 'the council endorses it with its own wallet');
        $this->awaitAnchor($endorse, ['confirmed']);
        $this->expect($this->endorsement($id) !== 'endorsed', 'confirmed on chain, not yet applied: MySQL still says not endorsed');
        $this->client->worker();
        $this->expect($this->endorsement($id) === 'endorsed', 'chain-sync applied the endorsement');
        $this->expect($this->isTrue('PropertyAnchor', 'isEndorsed', [ChainKeys::propertyKey($id)]), 'PropertyAnchor says endorsed');
        $this->facts['property'] += ['anchor' => $anchor, 'endorse_anchor' => $endorse];
    }

    /**
     * §18 (second review): an endorsed property whose address is corrected goes back on chain through the
     * administrator's own re-commit, and a Path A post-back naming someone else's transaction is refused.
     */
    private function recommit(): void
    {
        $id = $this->need('property', 'id');
        $edited = $this->client->post(self::LANDLORD, '/landlord/properties/' . $id, [
            '_method' => 'PUT', 'address' => '16 Jacaranda Close', 'city' => 'Harare', 'locality' => 'Avondale', 'property_type' => 'residential',
        ]);
        $this->expect(in_array($edited['status'], [302, 303], true), 'the landlord corrects the endorsed property\'s address', $edited);
        $this->expect($this->endorsement($id) === 'pending', 'the register resets the endorsement after an address edit');
        $review = $this->client->get(self::ADMIN, '/admin/properties/' . $id);
        $this->expect(
            str_contains($review['body'], 'Changed after the council endorsed it on chain.'),
            'the administrator sees it changed since endorsed',
        );
        $this->client->post(self::ADMIN, '/admin/properties/' . $id . '/chain/recommit');
        $prepared = $this->latestAnchor('property', $id, 'recommit_property');
        $this->expect($prepared !== null && $prepared['signing_path'] === 'A', 'the re-commit is prepared for the administrator\'s own wallet');

        // Transaction-hash squatting: the council's mined endorsement is not this step's transaction.
        $councilTx = (string) $this->anchorRow($this->need('property', 'endorse_anchor'))['tx_hash'];
        $squat = $this->client->post(self::ADMIN, '/chain/anchors/' . $prepared['id'] . '/tx', ['tx_hash' => $councilTx], 'application/json');
        $this->expect(
            $squat['status'] === 422 && ($squat['json']['error'] ?? null) === 'tx_mismatch',
            'a post-back of another wallet\'s transaction is refused (tx_mismatch)',
            $squat,
        );
        $kept = $this->anchorRow($this->need('property', 'endorse_anchor'))['tx_hash'] === $councilTx;
        $this->expect($kept, 'the council\'s anchor keeps its transaction');

        $recommit = $this->sign(self::ADMIN, '/admin/properties/' . $id, 'the administrator signs the re-commit with the deployer wallet');
        $this->settle($recommit);
        $stillEndorsed = $this->isTrue('PropertyAnchor', 'isEndorsed', [ChainKeys::propertyKey($id)]);
        $this->expect(!$stillEndorsed, 'the chain reset the endorsement, as the register did');
        $this->client->post(self::COUNCIL, '/council/properties/' . $id . '/endorse');
        $endorse = $this->sign(self::COUNCIL, '/council/properties/' . $id, 'the council endorses the corrected details');
        $this->settle($endorse);
        $this->expect($this->endorsement($id) === 'endorsed', 'chain-sync applied the new endorsement');
        $this->expect($this->isTrue('PropertyAnchor', 'isEndorsed', [ChainKeys::propertyKey($id)]), 'PropertyAnchor says endorsed again');
        $this->facts['recommit'] = ['anchor' => $recommit, 'endorse_anchor' => $endorse, 'squat_refused' => $councilTx];
    }

    /** A NEW tenancy: proposed by the landlord, confirmed by the tenant (TC29). */
    private function tenancy(): void
    {
        $propertyId = $this->need('property', 'id');
        $reference = (string) $this->value(
            'SELECT tp.tvms_reference FROM tenant_profiles tp JOIN users u ON u.id = tp.user_id WHERE u.identifier = ?',
            [self::TENANT],
        );
        $today = new DateTimeImmutable('today');
        $created = $this->client->post(self::LANDLORD, '/landlord/tenancies', [
            'property_id' => $propertyId,
            'identify_by' => 'reference',
            'tenant_identifier' => $reference,
            'start_date' => $today->format('Y-m-d'),
            'end_date' => $today->modify('+11 months')->format('Y-m-d'),
            'intent' => 'send',
        ]);
        $id = $this->idFrom($created, '#^/landlord/tenancies/([0-9a-f-]{36})$#');
        $this->expect($id !== null, 'the landlord creates the tenancy and sends the invitation', $created);
        $this->facts['tenancy'] = ['id' => $id];

        $this->client->post(self::LANDLORD, '/landlord/tenancies/' . $id . '/chain/propose');
        $propose = $this->sign(self::LANDLORD, '/landlord/tenancies/' . $id, 'the landlord proposes it on chain');
        $this->settle($propose);
        $this->expect($this->status($id) === 'awaiting_tenant_confirmation', 'a proposal alone activates nothing');

        $this->client->post(self::TENANT, '/tenant/tenancies/' . $id . '/chain/confirm');
        // TC29: the tenant's OWN wallet is required. Another demo tenant's wallet sending the same call is
        // refused by the contract (decoded before anything is signed; forced through, the chain reverts it).
        $other = $this->client->wallet(self::TENANT, [
            'sign', '--page=/tenant/tenancies/' . $id, '--signer=' . self::OTHER_TENANT_ACCOUNT, '--force', '--no-post',
        ]);
        $refusedBy = (string) ($other['result']['receipt']['revert']['name'] ?? '?');
        $this->expect(
            ($other['result']['preflight']['ok'] ?? true) === false && ($other['result']['receipt']['status'] ?? null) === 'reverted',
            'TC29: another wallet confirming is refused by the contract (' . $refusedBy . ')',
            $other,
        );
        $this->expect($this->status($id) === 'awaiting_tenant_confirmation', 'TC29: the reverted transaction changed nothing');

        $confirm = $this->client->wallet(self::TENANT, ['sign', '--page=/tenant/tenancies/' . $id]);
        $anchorId = (string) ($confirm['result']['anchor'] ?? '');
        $this->expect(
            $confirm['code'] === 0 && ($confirm['result']['posted']['status'] ?? 0) === 200,
            'the tenant confirms with their own wallet; the hash is posted back',
            $confirm,
        );
        $this->expect($this->status($id) === 'awaiting_tenant_confirmation', 'TC29: after the post-back (a hash alone) MySQL still awaits');
        $this->awaitAnchor($anchorId, ['confirmed']);
        $this->expect($this->status($id) === 'awaiting_tenant_confirmation', 'TC29: confirmed by the indexer but not applied: still awaiting');
        $page = $this->client->get(self::TENANT, '/tenant/tenancies/' . $id);
        $this->expect(str_contains($page['body'], 'Awaiting tenant confirmation'), 'TC29: the tenant\'s page still says awaiting');
        $json = $this->client->get(self::TENANT, '/chain/anchors/' . $anchorId, 'application/json')['json'];
        $this->expect(
            ($json['stage'] ?? null) === 'confirmed' && ($json['applied'] ?? true) === false,
            'TC29: the lifecycle says confirmed, not applied',
        );
        $this->client->worker();
        $this->expect($this->status($id) === 'active', 'TC29: chain-sync applied the confirmed event: the tenancy is active');
        $this->expect(
            $this->isTrue('TenancyAttestation', 'isTwoPartyAttested', [ChainKeys::tenancyKey($id)]),
            'TenancyAttestation: two-party attested',
        );
        $this->expect(
            (int) $this->value(
                "SELECT COUNT(*) FROM audit_logs WHERE action = 'tenancy.confirm' AND subject_id = ? AND context LIKE ?",
                [$id, '%chain%'],
            ) >= 1,
            'the activation is audited as coming from the chain',
        );
        $this->facts['tenancy'] += [
            'propose_anchor' => $propose,
            'confirm_anchor' => $anchorId,
            'confirm_tx' => $confirm['result']['tx_hash'] ?? null,
        ];
    }

    /** The admin approves a certificate (Path B through the bridge); TC31 public verification. */
    private function certificate(): void
    {
        $tenancyId = $this->need('tenancy', 'id');
        $certificate = $this->approveCertificate($tenancyId);
        $anchor = $this->latestAnchor('certificate', $certificate['id'], 'issue_certificate');
        $this->expect(
            $anchor !== null && $anchor['signing_path'] === 'B' && $anchor['status'] === 'pending',
            'the issue is queued for the bridge (Path B)',
        );
        $this->settle((string) $anchor['id']);
        $signer = $this->anchorRow((string) $anchor['id'])['signer_address'];
        $this->expect($signer === strtolower($this->deployment()->deployer()), 'the system wallet signed it');

        // TC31: with no POTVMS session and no wallet: the key from the token, one plain eth_call.
        $key = ChainKeys::certificateKey($certificate['token']);
        $raw = $this->rawVerify($key);
        $this->expect($raw['status'] === 1, 'TC31: a raw eth_call of verify(key), no session and no wallet, says VALID');
        $this->expect(
            $raw['expiresAt'] === ChainKeys::datetimeToChain((string) $certificate['expires_at']),
            'TC31: the chain\'s expiry is the register\'s',
        );
        $this->expect((int) ($this->view('CertificateRegistry', 'provenanceOf', [$key])[0] ?? 0) === 1, 'provenanceOf: two-party');
        $public = $this->client->get(null, '/verify/' . $certificate['token']);
        $this->expect(
            $public['status'] === 200 && str_contains($public['body'], 'On-chain proof') && str_contains($public['body'], 'Chain: Valid')
                && str_contains($public['body'], $key),
            'TC31: the public verify page (no session) shows the on-chain proof and the key to check it independently',
        );
        $this->facts['certificate'] = [
            'id' => $certificate['id'],
            'key' => $key,
            'anchor' => $anchor['id'],
            'token' => $certificate['token'],
        ];
    }

    /** TC30: a tenancy row edited directly in MySQL is reported as tampered. */
    private function tamper(): void
    {
        $id = $this->need('tenancy', 'id');
        $page = '/admin/chain/integrity/tenancy/' . $id;
        $before = $this->client->get(self::ADMIN, $page);
        $this->expect($before['status'] === 200 && str_contains($before['body'], 'Matches the chain'), 'before: the record matches the chain');
        $original = (string) $this->value('SELECT start_date FROM tenancies WHERE id = ?', [$id]);

        if ($this->target->demoMode) {
            $this->client->post(self::ADMIN, $page . '/tamper');
        } else {
            $this->exec('UPDATE tenancies SET start_date = DATE_SUB(start_date, INTERVAL 90 DAY) WHERE id = ?', [$id]);
        }
        $changed = (string) $this->value('SELECT start_date FROM tenancies WHERE id = ?', [$id]);
        $this->expect($changed !== $original, 'the start date was changed behind POTVMS\'s back');
        $tampered = $this->client->get(self::ADMIN, $page);
        $this->expect(
            str_contains($tampered['body'], 'Tampered') && str_contains($tampered['body'], 'start_date'),
            'TC30: the record page says tampered and names start_date',
        );
        $this->client->post(self::ADMIN, '/admin/chain/integrity/run');
        $run = $this->one('SELECT status, mismatches_found, report_json FROM integrity_checks ORDER BY run_at DESC, id DESC LIMIT 1', []);
        $this->expect(
            ($run['status'] ?? null) === 'mismatch' && (int) $run['mismatches_found'] >= 1,
            'TC30: the integrity check run reports a mismatch',
        );
        $report = (string) $run['report_json'];
        $this->expect(
            str_contains($report, $id) && !str_contains($report, $original) && !str_contains($report, $changed),
            'the report names the record, never the values',
        );

        if ($this->target->demoMode) {
            $this->client->post(self::ADMIN, $page . '/restore');
        } else {
            $this->exec('UPDATE tenancies SET start_date = ? WHERE id = ?', [$original, $id]);
        }
        $restored = $this->client->get(self::ADMIN, $page);
        $this->expect(str_contains($restored['body'], 'Matches the chain'), 'restored: the record matches the chain again');
        $this->facts['tamper'] = ['tenancy' => $id, 'demo_control' => $this->target->demoMode];
    }

    /** TC32: supervised access; the requesting officer can never decide their own request. */
    private function zrp(): void
    {
        $expires = (new DateTimeImmutable('+14 days'))->format('Y-m-d\TH:i');
        $submitted = $this->client->post(self::OFFICER, '/zrp/requests', [
            'docket_reference' => 'CR ' . $this->run . '/E2E',
            'lawful_purpose' => 'End-to-end chain check: confirm the current residence of the subject named in the docket.',
            'authorisation_basis' => 'Criminal Procedure and Evidence Act, s 49 (demonstration)',
            'requested_expires_at' => $expires,
            'scope_identity_summary' => '1',
            'scope_current_residence' => '1',
            'subject_1_type' => 'national_id',
            'subject_1_identifier' => self::DEMO_SUBJECT_ID,
            'subject_1_label' => 'Subject A',
        ]);
        $id = $this->idFrom($submitted, '#^/zrp/requests/([0-9a-f-]{36})$#');
        $this->expect($id !== null, 'the officer submits an access request', $submitted);
        $request = $this->sign(self::OFFICER, '/zrp/requests/' . $id, 'the officer signs the request with their own wallet');
        $this->settle($request);

        $decided = $this->client->post(self::SUPERVISOR, '/zrp/review/' . $id, [
            'decision' => 'approve',
            'approve_identity_summary' => '1',
            'approve_current_residence' => '1',
            'reason' => 'Docket verified with the investigating officer.',
        ]);
        $this->expect($decided['location'] === '/zrp/review/' . $id, 'the supervisor\'s decision is prepared for their signature');

        // TC32 in POTVMS: the officer cannot reach the review at all.
        $self = $this->client->post(self::OFFICER, '/zrp/review/' . $id, ['decision' => 'approve', 'approve_identity_summary' => '1']);
        $this->expect($self['status'] === 403, 'TC32: POTVMS refuses the officer the decision (403)');
        // TC32 on chain: the officer's own wallet sending the decision the supervisor was offered.
        $attempt = $this->client->wallet(self::SUPERVISOR, [
            'sign', '--page=/zrp/review/' . $id, '--signer=' . self::OFFICER_ACCOUNT, '--force', '--no-post',
        ]);
        $this->expect(
            ($attempt['result']['preflight']['revert']['name'] ?? null) === 'SelfDecision',
            'TC32: the wallet\'s preflight decodes the refusal: SelfDecision',
            $attempt,
        );
        $this->expect(
            ($attempt['result']['receipt']['status'] ?? null) === 'reverted'
                && ($attempt['result']['receipt']['revert']['name'] ?? null) === 'SelfDecision',
            'TC32: sent anyway, the chain reverts it with SelfDecision',
            $attempt,
        );
        $this->expect($this->requestStatus($id) === 'pending', 'TC32: nothing was decided');

        $decide = $this->sign(self::SUPERVISOR, '/zrp/review/' . $id, 'the supervisor signs the decision');
        $this->awaitAnchor($decide, ['confirmed']);
        $this->expect($this->requestStatus($id) === 'pending', 'confirmed on chain, not yet applied: still pending');
        $this->client->worker();
        $this->expect($this->requestStatus($id) === 'approved', 'chain-sync applied the approval');
        $key = ChainKeys::zrpRequestKey($id);
        $this->expect($this->isTrue('InvestigativeAccess', 'isAccessActive', [$key, 2]), 'isAccessActive(current residence) on chain');
        $case = $this->client->get(self::OFFICER, '/zrp/cases/' . $id);
        $this->expect($case['status'] === 200, 'the officer\'s case data opens after a live chain check');
        $this->facts['zrp'] = [
            'request' => $id,
            'key' => $key,
            'self_decision_tx' => $attempt['result']['tx_hash'] ?? null,
            'decide_anchor' => $decide,
        ];
    }

    /** TC33: one audit entry proven against the anchored Merkle root. */
    private function audit(): void
    {
        $genesis = $this->deployment()->genesisHash();
        $leaf = $this->one(
            'SELECT l.audit_log_id, l.leaf_hash, l.proof_json, b.merkle_root FROM audit_merkle_leaves l
               JOIN audit_merkle_batches b ON b.id = l.batch_id
               JOIN chain_anchors a ON a.record_id = b.id AND a.action = ? AND a.status = ? AND a.genesis_hash = ?
              ORDER BY l.seq DESC LIMIT 1',
            ['anchor_audit_batch', 'confirmed', $genesis],
        );
        $this->expect($leaf !== null, 'an audit entry sits in a batch anchored on this chain');
        $proof = $this->client->get(self::ADMIN, '/chain/proofs/audit/' . $leaf['audit_log_id'], 'application/json')['json'];
        $this->expect(
            ($proof['verified'] ?? false) === true && ($proof['leaf_matches'] ?? false) === true
                && ($proof['on_chain']['verified'] ?? false) === true,
            'TC33: the proof recomputes from the audit row and AuditAnchor.verifyEntry accepts it',
            $proof,
        );
        $auditor = $this->client->get(self::AUDITOR, '/chain/proofs/audit/' . $leaf['audit_log_id'], 'application/json');
        $this->expect($auditor['status'] === 200, 'the oversight auditor can check it too');
        $siblings = json_decode((string) $leaf['proof_json'], true);
        $hash = (string) $leaf['leaf_hash'];
        $tampered = substr($hash, 0, -1) . (str_ends_with($hash, '0') ? '1' : '0');
        $this->expect($this->isTrue('AuditAnchor', 'verifyEntry', [$hash, $siblings, $leaf['merkle_root']]), 'verifyEntry(leaf) is true');
        $forged = $this->isTrue('AuditAnchor', 'verifyEntry', [$tampered, $siblings, $leaf['merkle_root']]);
        $this->expect(!$forged, 'TC33: a tampered leaf does not verify');
        $this->facts['audit'] = ['audit_log_id' => $leaf['audit_log_id'], 'root' => $leaf['merkle_root']];
    }

    /** TC34: a revoked certificate. */
    private function revoked(): void
    {
        $id = $this->need('certificate', 'id');
        $revoke = $this->client->post(self::ADMIN, '/admin/certificates/' . $id . '/revoke', ['reason' => 'End-to-end revocation check']);
        $this->expect(in_array($revoke['status'], [302, 303], true), 'the admin revokes the certificate');
        $anchor = $this->latestAnchor('certificate', $id, 'revoke_certificate');
        $this->expect($anchor !== null && $anchor['signing_path'] === 'B', 'the revocation is queued for the bridge');
        $this->settle((string) $anchor['id']);
        $this->expect($this->rawVerify($this->need('certificate', 'key'))['status'] === 3, 'TC34: verify() says REVOKED');
        $public = $this->client->get(null, '/verify/' . $this->need('certificate', 'token'));
        $this->expect(str_contains($public['body'], 'Chain: Revoked'), 'the public page shows the chain\'s REVOKED');
        $this->facts['revoked'] = ['anchor' => $anchor['id']];
    }

    /** TC35: the chain stops mid-flow, and comes back. */
    private function outage(bool $reset): void
    {
        $tenancyId = $this->need('tenancy', 'id');
        ($this->target->stopChain)();
        $this->waitFor(fn (): bool => $this->chainDownSince() !== null, 60, 'the indexer notices the outage');
        $banner = $this->client->get(self::LANDLORD, '/landlord');
        $this->expect(str_contains($banner['body'], 'Chain unreachable'), 'TC35: pages say the chain is unreachable');

        // Records still save in MySQL first.
        $stand = 'E2E-OUT-' . strtoupper(str_replace('-', '', $this->run));
        $registered = $this->client->post(self::LANDLORD, '/landlord/properties', [
            'stand_number' => $stand, 'address' => '3 Msasa Lane', 'city' => 'Harare', 'locality' => 'Belgravia',
            'property_type' => 'residential', 'occupancy_type' => 'single',
        ]);
        $propertyId = $this->idFrom($registered, '#^/landlord/properties/([0-9a-f-]{36})$#');
        $this->expect($propertyId !== null, 'TC35: a property registers with the chain down');
        // A user-signed step can be prepared, but no wallet can send it: nothing is sent, nothing is recorded.
        $this->client->post(self::LANDLORD, '/landlord/properties/' . $propertyId . '/chain/anchor');
        $page = $this->client->get(self::LANDLORD, '/landlord/properties/' . $propertyId);
        $this->expect(
            $page['status'] === 200 && str_contains($page['body'], 'data-chain-stage="signing"'),
            'TC35: the property page renders its chain step, awaiting a signature',
        );
        $try = $this->client->wallet(self::LANDLORD, ['sign', '--page=/landlord/properties/' . $propertyId]);
        $this->expect(
            $try['code'] !== 0 && str_contains(strtolower($try['log'] . json_encode($try['result'])), 'unreachable'),
            'TC35: the wallet cannot reach the chain, so nothing is sent or posted',
            $try,
        );
        $this->expect(
            (int) $this->value(
                "SELECT COUNT(*) FROM chain_anchors WHERE record_id = ? AND action = 'anchor_property' AND status = 'pending'",
                [$propertyId],
            ) === 1,
            'TC35: the property\'s anchor stays pending',
        );
        $certificate = $this->approveCertificate($tenancyId);
        $valid = $this->value('SELECT status FROM certificates WHERE id = ?', [$certificate['id']]) === 'valid';
        $this->expect($valid, 'TC35: a certificate is issued in MySQL with the chain down');
        $issue = $this->latestAnchor('certificate', $certificate['id'], 'issue_certificate');
        $this->expect($issue !== null && $issue['status'] === 'pending', 'TC35: its anchor is queued');
        $this->client->worker();
        $queued = $this->anchorRow((string) $issue['id']);
        $this->expect(
            $queued['status'] === 'pending' && (int) $queued['attempts'] >= 1,
            'TC35: the worker tried, and the anchor waits (' . $queued['last_error'] . ')',
        );
        $public = $this->client->get(null, '/verify/' . $certificate['token']);
        $this->expect(
            $public['status'] === 200 && str_contains($public['body'], 'On-chain check unavailable'),
            'TC35: the public page gives the register\'s answer and says the chain check is unavailable',
        );
        $admin = $this->client->get(self::ADMIN, '/admin/verification-requests/' . $certificate['request']);
        $this->expect(str_contains($admin['body'], 'queued'), 'TC35: the admin sees the issue queued, not an error');

        ($this->target->startChain)();
        $this->waitFor(fn (): bool => $this->chainDownSince() === null, 60, 'the indexer sees the chain again');
        $indexed = strtolower((string) $this->value('SELECT genesis_hash FROM chain_state WHERE id = 1', []));
        $this->expect($this->deployment()->genesisHash() === $indexed, 'the same chain instance came back (persisted)');
        $this->settle((string) $issue['id'], 180);
        $key = ChainKeys::certificateKey($certificate['token']);
        $this->expect($this->rawVerify($key)['status'] === 1, 'TC35: caught up: the certificate issued during the outage is VALID on chain');
        $this->settle($this->sign(self::LANDLORD, '/landlord/properties/' . $propertyId, 'caught up: the step prepared in the outage is signed now'));
        $this->facts['outage'] = [
            'certificate' => $certificate['id'],
            'key' => $key,
            'token' => $certificate['token'],
            'property' => $propertyId,
        ];

        if ($reset && $this->target->resetChain !== null) {
            ($this->log)('--- chain reset: a NEW chain instance, and the recovery path');
            $old = $this->deployment()->genesisHash();
            $stand = 'E2E-RST-' . strtoupper(str_replace('-', '', $this->run));
            ($this->target->stopChain)();
            $this->waitFor(fn (): bool => $this->chainDownSince() !== null, 60, 'the indexer notices the outage');
            $made = $this->client->post(self::LANDLORD, '/landlord/properties', [
                'stand_number' => $stand, 'address' => '9 Baobab Road', 'city' => 'Harare', 'locality' => 'Mabelreign',
                'property_type' => 'residential', 'occupancy_type' => 'single',
            ]);
            $resetProperty = $this->idFrom($made, '#^/landlord/properties/([0-9a-f-]{36})$#');
            $this->expect($resetProperty !== null, 'a property registers while the chain is gone');
            ($this->target->resetChain)();
            $new = $this->deployment()->genesisHash();
            $this->expect($new !== $old, 'a new chain instance (new genesis)');
            $this->expect(
                (int) $this->value(
                    "SELECT COUNT(*) FROM chain_anchors WHERE genesis_hash = ? AND status IN ('pending', 'submitted', 'confirmed')",
                    [$old],
                ) === 0,
                'the old instance\'s anchors are orphaned history, never confirmed again',
            );
            $this->expect($this->rawVerify($key)['status'] === 1, 'recovered: the outage certificate is VALID on the new chain');
            $this->expect(
                $this->isTrue('PropertyAnchor', 'exists', [ChainKeys::propertyKey($resetProperty)]),
                'recovered: the property registered while the chain was gone is anchored',
            );
            $this->facts['outage']['reset'] = ['old_genesis' => $old, 'new_genesis' => $new, 'property' => $resetProperty];
        }
    }

    /** TC34: a certificate past its expiry, by moving the development chain's clock (local guard only). */
    private function expired(): void
    {
        $key = (string) ($this->facts['outage']['key'] ?? $this->need('certificate', 'key'));
        $token = (string) ($this->facts['outage']['token'] ?? $this->need('certificate', 'token'));
        $before = $this->rawVerify($key);
        $this->expect($before['status'] === 1, 'a valid certificate to start with');
        $refused = $this->rpc('evm_increaseTime', [60], ['Origin: chrome-extension://nkbihfbeogaeaoehlefnkodbefgpgknn']);
        $this->expect($refused['http'] === 403, 'a wallet extension cannot move the clock (the guard refuses evm_*)');
        $jump = max(3600, $before['expiresAt'] - time() + 3600);
        $this->rpc('evm_increaseTime', [$jump]);
        $this->rpc('evm_mine', []);
        $after = $this->rawVerify($key);
        $this->expect($after['status'] === 2, 'TC34: verify() says EXPIRED once block.timestamp passes expiresAt');
        $public = $this->client->get(null, '/verify/' . $token);
        $this->expect(str_contains($public['body'], 'Chain: Expired'), 'the public page shows the chain\'s EXPIRED and the stricter answer');
        $this->facts['expired'] = ['key' => $key, 'advanced_seconds' => $jump];
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The admin approves a certificate for the tenant's request on $tenancyId (the tenant asks first).
     *
     * @return array{id: string, token: string, expires_at: string, request: string}
     */
    private function approveCertificate(string $tenancyId): array
    {
        $asked = $this->client->post(self::TENANT, '/tenant/certificates/requests', ['tenancy_id' => $tenancyId, 'disclose_address' => '1']);
        $request = $this->idFrom($asked, '#^/tenant/certificates/requests/([0-9a-f-]{36})$#');
        $this->expect($request !== null, 'the tenant requests a certificate', $asked);
        $this->client->post(self::ADMIN, '/admin/verification-requests/' . $request . '/review');
        $approved = $this->client->post(self::ADMIN, '/admin/verification-requests/' . $request . '/approve');
        $this->expect(in_array($approved['status'], [302, 303], true), 'the admin approves it');
        $row = $this->one("SELECT id, expires_at FROM certificates WHERE verification_request_id = ? AND status = 'valid'", [$request]);
        $this->expect($row !== null, 'the certificate is valid in MySQL');
        $page = $this->client->get(self::TENANT, '/tenant/certificates/' . $row['id']);
        $token = preg_match('#/verify/([A-Za-z0-9_-]{20,})#', $page['body'], $m) === 1 ? $m[1] : '';
        $this->expect($token !== '', 'the tenant\'s certificate page carries its verification link');

        return ['id' => (string) $row['id'], 'token' => $token, 'expires_at' => (string) $row['expires_at'], 'request' => $request];
    }

    /**
     * wallet-sim signs the step on $page as $identifier's wallet and posts the hash; returns the anchor id.
     */
    private function sign(string $identifier, string $page, string $what): string
    {
        $signed = $this->client->wallet($identifier, ['sign', '--page=' . $page]);
        $this->expect(
            $signed['code'] === 0 && ($signed['result']['receipt']['status'] ?? null) === 'success'
                && ($signed['result']['posted']['status'] ?? 0) === 200,
            $what . ' (tx ' . substr((string) ($signed['result']['tx_hash'] ?? '?'), 0, 12) . '…)',
            $signed,
        );

        return (string) $signed['result']['anchor'];
    }

    /**
     * Runs worker passes until the anchor is confirmed on chain AND applied (a Path B anchor is also sent by
     * these passes). Returns the anchor row.
     *
     * @return array<string, mixed>
     */
    private function settle(string $anchorId, int $timeout = 90): array
    {
        $deadline = microtime(true) + $timeout;
        while (true) {
            $this->client->worker();
            $row = $this->anchorRow($anchorId);
            $what = 'anchor ' . $row['action'];
            if ($row['status'] === 'confirmed' && $row['applied_at'] !== null) {
                $this->expect($row['apply_error'] === null, $what . ' confirmed in block ' . $row['block_number'] . ' and applied');

                return $row;
            }
            if (in_array($row['status'], ['failed', 'reverted', 'orphaned'], true) || $row['apply_error'] !== null) {
                $this->expect(false, $what . ' settled: ' . $row['status'] . ' ' . ($row['last_error'] ?? $row['apply_error'] ?? ''));
            }
            if (microtime(true) > $deadline) {
                $this->expect(false, $what . ' settled within ' . $timeout . ' s (' . $row['status'] . ', ' . ($row['last_error'] ?? '-') . ')');
            }
            usleep(700_000);
        }
    }

    /**
     * Waits (no worker pass) until the indexer has moved the anchor to one of $statuses.
     *
     * @param list<string> $statuses
     * @return array<string, mixed>
     */
    private function awaitAnchor(string $anchorId, array $statuses, int $timeout = 60): array
    {
        $row = [];
        $this->waitFor(function () use ($anchorId, $statuses, &$row): bool {
            $row = $this->anchorRow($anchorId);

            return in_array($row['status'], $statuses, true);
        }, $timeout, 'anchor ' . $anchorId . ' reaches ' . implode('/', $statuses));

        return $row;
    }

    private function waitFor(callable $condition, int $timeout, string $what): void
    {
        $deadline = microtime(true) + $timeout;
        while (!$condition()) {
            if (microtime(true) > $deadline) {
                $this->expect(false, $what . ' (within ' . $timeout . ' s)');
            }
            usleep(400_000);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function anchorRow(string $anchorId): array
    {
        $row = $this->one('SELECT * FROM chain_anchors WHERE id = ?', [$anchorId]);
        if ($row === null) {
            throw new RuntimeException("No anchor {$anchorId}.");
        }

        return $row;
    }

    /**
     * The newest anchor of an action for a record (or, for account actions, a record key).
     *
     * @return array<string, mixed>|null
     */
    private function latestAnchor(string $type, ?string $recordId, string $action, ?string $recordKey = null): ?array
    {
        if ($recordId !== null) {
            return $this->one(
                'SELECT * FROM chain_anchors WHERE record_type = ? AND record_id = ? AND action = ? ORDER BY created_at DESC, id DESC LIMIT 1',
                [$type, $recordId, $action],
            );
        }

        return $this->one(
            'SELECT * FROM chain_anchors WHERE record_type = ? AND record_key = ? AND action = ? ORDER BY created_at DESC, id DESC LIMIT 1',
            [$type, (string) $recordKey, $action],
        );
    }

    private function walletOf(string $identifier): ?string
    {
        $address = $this->value('SELECT a.address FROM chain_accounts a JOIN users u ON u.id = a.user_id WHERE u.identifier = ?', [$identifier]);

        return $address === null ? null : strtolower((string) $address);
    }

    private function status(string $tenancyId): string
    {
        return (string) $this->value('SELECT status FROM tenancies WHERE id = ?', [$tenancyId]);
    }

    private function endorsement(string $propertyId): string
    {
        return (string) $this->value('SELECT endorsement_status FROM properties WHERE id = ?', [$propertyId]);
    }

    private function requestStatus(string $requestId): string
    {
        return (string) $this->value('SELECT status FROM investigative_access_requests WHERE id = ?', [$requestId]);
    }

    /**
     * When the indexer last found the node unreachable (chain_state.rpc_error_since), or null while it answers.
     */
    private function chainDownSince(): ?string
    {
        $since = $this->value('SELECT rpc_error_since FROM chain_state WHERE id = 1', []);

        return $since === null ? null : (string) $since;
    }

    /**
     * @param array{status: int, location: string|null} $response
     */
    private function idFrom(array $response, string $pattern): ?string
    {
        return in_array($response['status'], [302, 303], true) && preg_match($pattern, (string) $response['location'], $m) === 1 ? $m[1] : null;
    }

    private function need(string $step, string $key): string
    {
        $value = $this->facts[$step][$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new RuntimeException("The {$step} step must run first (it provides {$key}).");
        }

        return $value;
    }

    // ------------------------------------------------------------------ the chain, read directly

    private function deployment(): ChainDeployment
    {
        return ChainDeployment::fromFile($this->target->deploymentPath);
    }

    private function reader(): ChainReader
    {
        return new ChainReader($this->target->rpcUrl, 10000);
    }

    /**
     * @param array<array-key, mixed> $args
     * @return array<array-key, mixed>
     */
    private function view(string $contract, string $function, array $args): array
    {
        return array_values($this->reader()->view($this->deployment(), $contract, $function, $args));
    }

    /**
     * @param array<array-key, mixed> $args
     */
    private function isTrue(string $contract, string $function, array $args): bool
    {
        return ($this->view($contract, $function, $args)[0] ?? false) === true;
    }

    private function roleOf(string $address): int
    {
        return (int) ($this->view('POTVMSRegistry', 'roleOf', [$address])[0] ?? -1);
    }

    /**
     * TC31: CertificateRegistry.verify(key) as a stranger does it: one JSON-RPC POST, no session, no wallet, no
     * Origin, decoded by hand from the four 32-byte words.
     *
     * @return array{status: int, issuedAt: int, expiresAt: int, blockNumber: int}
     */
    private function rawVerify(string $key): array
    {
        $data = '0x' . substr(Keccak::hash('verify(bytes32)'), 0, 8) . substr($key, 2);
        $answer = $this->rpc('eth_call', [['to' => $this->deployment()->address('CertificateRegistry'), 'data' => $data], 'latest']);
        $hex = substr((string) ($answer['result'] ?? ''), 2);
        $word = static fn (int $i): int => (int) hexdec(substr($hex, $i * 64, 64));
        if (strlen($hex) < 256) {
            throw new RuntimeException('verify() answered ' . json_encode($answer));
        }

        return ['status' => $word(0), 'issuedAt' => $word(1), 'expiresAt' => $word(2), 'blockNumber' => $word(3)];
    }

    /**
     * One raw JSON-RPC call to the chain (a local program: no Origin unless given).
     *
     * @param list<mixed> $params
     * @param list<string> $headers
     * @return array{http: int, result: mixed, error: mixed}
     */
    private function rpc(string $method, array $params, array $headers = []): array
    {
        $ch = curl_init($this->target->rpcUrl);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]),
        ]);
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $json = json_decode($body, true);

        return ['http' => $status, 'result' => $json['result'] ?? null, 'error' => $json['error'] ?? null];
    }

    // ------------------------------------------------------------------ the database, for checks

    /**
     * @param list<mixed> $params
     * @return array<string, mixed>|null
     */
    private function one(string $sql, array $params): ?array
    {
        $stmt = $this->target->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * @param list<mixed> $params
     */
    private function value(string $sql, array $params): mixed
    {
        $stmt = $this->target->pdo->prepare($sql);
        $stmt->execute($params);
        $value = $stmt->fetchColumn();

        return $value === false ? null : $value;
    }

    /**
     * @param list<mixed> $params
     */
    private function exec(string $sql, array $params): void
    {
        $this->target->pdo->prepare($sql)->execute($params);
    }

    /**
     * @param array<array-key, mixed> $evidence shown when the check fails
     */
    private function expect(bool $ok, string $what, array $evidence = []): void
    {
        $this->checks[] = ['step' => $this->current, 'ok' => $ok, 'what' => $what];
        ($this->log)(($ok ? '  ok    ' : '  FAIL  ') . $what);
        ($this->check)($ok, $what . ($ok || $evidence === [] ? '' : "\n" . json_encode($evidence, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)));
    }
}
