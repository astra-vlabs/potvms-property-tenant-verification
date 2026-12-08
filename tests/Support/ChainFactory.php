<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Uuid;
use App\Repositories\ChainAccountRepository;

/**
 * Test builders for the chain layer: wallet bindings (chain_accounts) and a demo-like register that
 * exercises every branch of the seed planner (ChainSeedPlanner): live two-party flows, imports, and
 * records that must be skipped. Addresses are the published Ganache `-d` accounts (§10).
 *
 *   $chain = new ChainFactory($this->factory);
 *   $s = $chain->demoScenario();          // ids by name, plus the plaintexts that must never reach a chain
 */
final class ChainFactory
{
    /** Ganache `-d` accounts 0-9 (docs/CHAIN-ARCHITECTURE.md §10), lowercase. */
    public const WALLETS = [
        'admin' => '0x90f8bf6a479f320ead074411a4b0e7944ea8c9c1',
        'council' => '0xffcf8fdee72ac11b5c542428b35eef5769c409f0',
        'landlord' => '0x22d491bde2303f2f43325b2108d26f1eaba1e32b',
        'landlord_b' => '0xe11ba2b4d45eaed5996cd0823791e0c93114882d',
        'tenant' => '0xd03ea8624c8c5987235048901fb614fdca89b117',
        'tenant_b' => '0x95ced938f7991cd0dfcb48f0a06a40fa1af46ebc',
        'verifier' => '0x3e5e9111ae8eb78fe1cc3bb8915d5d461f3ef9a9',
        'officer' => '0x28a8746e75304c0780e011bed21c72cd78cd535e',
        'supervisor' => '0xaca94ef8bd5ffee41947b4585a84bda5a3d3da6e',
        'auditor' => '0x1df62f291b2e969fb0849d99d9ce41e2f137006e',
    ];

    public function __construct(private readonly Factory $factory)
    {
    }

    /**
     * Binds $address to a user as the demo seed does.
     */
    public function bind(string $userId, string $address, ?int $chainRole = null): string
    {
        $id = Uuid::v4();
        $this->factory->db->insert('chain_accounts', [
            'id' => $id,
            'user_id' => $userId,
            'address' => strtolower($address),
            'chain_role' => $chainRole,
            'source' => ChainAccountRepository::SOURCE_DEMO_SEED,
            'verified_at' => date('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    /**
     * The register (relative to now) and its expected treatment by the seed planner:
     *
     *   accounts   admin, council (endorser), landlord A, tenant A, verifier, officer, supervisor, auditor
     *              bound; tenant P bound but identity pending (role skipped); landlord B, tenant C and
     *              officer2 hold no wallet
     *   properties p_live (A, endorsed): anchor + endorse; p_pending (A, pending): anchor only;
     *              p_import (B, endorsed): import endorsed; p_multi (A, endorsed, unit u1): anchor + endorse
     *   tenancies  t_live (tenant A, active): propose + confirm; t_import (tenant C, active on p_import): import
     *              ACTIVE; t_ended (ended 2024): import ENDED, reason 1; t_terminated (u1): import ENDED,
     *              reason 2; t_awaiting (tenant A, u1, upcoming): propose; t_rejected (declined by tenant A):
     *              propose + reject; skipped: t_awaiting_c (tenant C), t_draft, t_unendorsed (p_pending),
     *              t_lapsed (end date passed), t_overlap (overlaps t_live)
     *   certs      c_live (valid on t_live): issue; c_expired (t_live): import; c_admin_revoked (t_live):
     *              import reason 3; c_revoked (t_ended, at its end): import reason 1; c_import (valid on
     *              t_import): import; skipped: c_orphan (on t_awaiting_c)
     *   zrp        z_pending: request; z_approved (narrowed scope and expiry): request + decide; z_extended:
     *              request + decide + extend; z_denied: request + decide; z_revoked: request + decide +
     *              revoke; skipped: z_expired, z_officer2 (no wallet), z_no_extension (expiry later than
     *              requested without an approved extension)
     *
     * @return array<string, mixed> ids by name, 'secrets' (plaintexts that must never reach a chain),
     *                              'addresses' (name => wallet)
     */
    public function demoScenario(): array
    {
        $f = $this->factory;
        $crypto = $f->crypto();
        $ids = [];
        $day = static fn (int $days): string => date('Y-m-d', strtotime(($days >= 0 ? '+' : '') . $days . ' days'));
        $at = static fn (string $modify): string => date('Y-m-d H:i:s', strtotime($modify));

        // ---------------------------------------------------------------- accounts and wallets
        $ids['admin'] = $f->user('platform_admin');
        $ids['council_inst'] = $f->institution('council', 'validity');
        $ids['council'] = $f->user('institution.endorser', ['institution_id' => $ids['council_inst']]);
        $ids['landlord_inst'] = $f->institution('managing_agency');
        $ids['landlord'] = $f->user('landlord', ['institution_id' => $ids['landlord_inst']]);
        $ids['landlord_b_inst'] = $f->institution('individual_landlord');
        $ids['landlord_b'] = $f->user('landlord', ['institution_id' => $ids['landlord_b_inst']]);
        $tenantA = $f->tenant('tenancy_confirmed', [
            'full_name_encrypted' => $crypto->encrypt('Tendai Zvobgo-Chain'),
        ], '63-918273 K 55');
        $tenantP = $f->tenant('pending');
        $tenantC = $f->tenant('identity_checked', ['full_name_encrypted' => $crypto->encrypt('Rufaro Imported-Tenant')]);
        $ids['tenant_user'] = $tenantA['user_id'];
        $ids['tenant'] = $tenantA['profile_id'];
        $ids['tenant_p_user'] = $tenantP['user_id'];
        $ids['tenant_c'] = $tenantC['profile_id'];
        $ids['bank'] = $f->institution('bank', 'confirmation');
        $ids['verifier'] = $f->user('institution.verifier', ['institution_id' => $ids['bank']]);
        $zrp = new ZrpFactory($f);
        $team = $zrp->team();
        $ids['zrp_inst'] = $team['institution_id'];
        $ids['officer'] = $team['officer_id'];
        $ids['officer2'] = $team['officer2_id'];
        $ids['supervisor'] = $team['supervisor_id'];
        $ids['auditor'] = $f->user('institution.auditor');

        $bindings = [
            'admin' => [$ids['admin'], 1], 'council' => [$ids['council'], 3], 'landlord' => [$ids['landlord'], 4],
            'tenant' => [$ids['tenant_user'], 5], 'tenant_b' => [$ids['tenant_p_user'], 5], 'verifier' => [$ids['verifier'], 6],
            'officer' => [$ids['officer'], 7], 'supervisor' => [$ids['supervisor'], 8], 'auditor' => [$ids['auditor'], 9],
        ];
        foreach ($bindings as $wallet => [$userId, $role]) {
            $ids['binding_' . $wallet] = $this->bind($userId, self::WALLETS[$wallet], $role);
        }

        // ---------------------------------------------------------------- properties
        $property = function (
            string $institution,
            string $by,
            string $address,
            string $status,
            string $occupancy = 'single',
        ) use (
            $f,
            $crypto,
        ): string {
            return $f->property($institution, $by, [
                'address_encrypted' => $crypto->encrypt($address),
                'endorsement_status' => $status,
                'occupancy_type' => $occupancy,
            ]);
        };
        $ids['p_live'] = $property($ids['landlord_inst'], $ids['landlord'], '17 Chain Test Crescent, Avondale', 'endorsed');
        $ids['p_pending'] = $property($ids['landlord_inst'], $ids['landlord'], '2 Pending Lane, Mabelreign', 'pending');
        $ids['p_import'] = $property($ids['landlord_b_inst'], $ids['landlord_b'], '9 Imported Road, Hillside', 'endorsed');
        $ids['p_multi'] = $property($ids['landlord_inst'], $ids['landlord'], '3 Block Avenue, Belvedere', 'endorsed', 'multi');
        $ids['u1'] = Uuid::v4();
        $f->db->insert('units', [
            'id' => $ids['u1'], 'property_id' => $ids['p_multi'], 'label' => 'Flat 1', 'occupancy_type' => 'single',
            'status' => 'active', 'created_by' => $ids['landlord'],
        ]);

        // ---------------------------------------------------------------- tenancies
        $tenancy = static fn (string $propertyId, string $profileId, array $overrides): string => $f->tenancy($propertyId, $profileId, $overrides);
        $ids['t_live'] = $tenancy($ids['p_live'], $ids['tenant'], ['start_date' => $day(-200), 'status' => 'active']);
        $ids['t_import'] = $tenancy($ids['p_import'], $ids['tenant_c'], ['start_date' => $day(-100), 'end_date' => $day(300), 'status' => 'active']);
        $ids['t_ended'] = $tenancy($ids['p_live'], $ids['tenant_c'], [
            'start_date' => '2024-01-01', 'end_date' => '2024-12-31', 'status' => 'ended', 'ended_at' => '2024-12-31 17:30:00',
        ]);
        $ids['t_terminated'] = $tenancy($ids['p_multi'], $ids['tenant_c'], [
            'unit_id' => $ids['u1'], 'start_date' => $day(-400), 'end_date' => $day(-60), 'status' => 'terminated', 'ended_at' => $at('-90 days'),
        ]);
        $ids['t_awaiting'] = $tenancy($ids['p_multi'], $ids['tenant'], [
            'unit_id' => $ids['u1'], 'start_date' => $day(20), 'end_date' => $day(385), 'status' => 'awaiting_tenant_confirmation',
        ]);
        $ids['t_rejected'] = $tenancy($ids['p_live'], $ids['tenant'], [
            'start_date' => $day(40), 'status' => 'rejected', 'rejected_at' => $at('-1 day'),
        ]);
        $f->db->insert('tenancy_status_history', [
            'id' => Uuid::v4(), 'tenancy_id' => $ids['t_rejected'], 'from_status' => 'awaiting_tenant_confirmation',
            'to_status' => 'rejected', 'changed_by' => $ids['tenant_user'], 'reason' => 'Declined by tenant',
        ]);
        $ids['t_awaiting_c'] = $tenancy($ids['p_live'], $ids['tenant_c'], ['start_date' => $day(60), 'status' => 'awaiting_tenant_confirmation']);
        $ids['t_draft'] = $tenancy($ids['p_live'], $ids['tenant_c'], ['start_date' => $day(80), 'status' => 'draft']);
        $ids['t_unendorsed'] = $tenancy($ids['p_pending'], $ids['tenant_c'], ['start_date' => $day(-10), 'status' => 'active']);
        $ids['t_lapsed'] = $tenancy($ids['p_import'], $ids['tenant_c'], ['start_date' => $day(-500), 'end_date' => $day(-120), 'status' => 'active']);
        $ids['t_overlap'] = $tenancy($ids['p_live'], $ids['tenant_c'], ['start_date' => $day(-5), 'status' => 'active']);

        // ---------------------------------------------------------------- certificates
        $certificates = new CertificateFactory($f);
        $scenario = static fn (string $tenancyId, string $profileId, string $userId): array => [
            'tenancy_id' => $tenancyId, 'admin_id' => $ids['admin'], 'tenant' => ['user_id' => $userId, 'profile_id' => $profileId],
        ];
        $live = $scenario($ids['t_live'], $ids['tenant'], $ids['tenant_user']);
        $imported = $scenario($ids['t_import'], $ids['tenant_c'], $tenantC['user_id']);
        $ended = $scenario($ids['t_ended'], $ids['tenant_c'], $tenantC['user_id']);
        $ids['c_live'] = $certificates->certificate($live, ['issued_at' => $at('-5 days'), 'expires_at' => $at('+85 days')])['id'];
        $ids['c_expired'] = $certificates->certificate($live, [
            'issued_at' => $at('-150 days'), 'expires_at' => $at('-60 days'), 'status' => 'expired',
        ])['id'];
        $ids['c_admin_revoked'] = $certificates->certificate($live, [
            'issued_at' => $at('-40 days'), 'expires_at' => $at('+50 days'), 'status' => 'revoked',
            'revoked_at' => $at('-30 days'), 'revoked_by' => $ids['admin'], 'revoked_reason' => 'Holder reported the phone stolen',
        ])['id'];
        $ids['c_revoked'] = $certificates->certificate($ended, [
            'issued_at' => '2024-10-01 09:00:00', 'expires_at' => '2024-12-31 23:59:59', 'status' => 'revoked',
            'revoked_at' => '2024-12-31 17:30:00', 'revoked_by' => $ids['landlord'], 'revoked_reason' => 'Tenancy ended',
        ])['id'];
        $ids['c_import'] = $certificates->certificate($imported, ['issued_at' => $at('-3 days'), 'expires_at' => $at('+87 days')])['id'];
        $ids['c_orphan'] = $certificates->certificate($scenario($ids['t_awaiting_c'], $ids['tenant_c'], $tenantC['user_id']), [
            'issued_at' => $at('-3 days'), 'expires_at' => $at('+87 days'),
        ])['id'];

        // ---------------------------------------------------------------- ZRP
        $docket = 'CR 777/09/2026 Chain';
        $ids['z_pending'] = $zrp->request($ids['officer'], [
            'docket' => $docket, 'requested_expires_at' => $at('+10 days'), 'requested_scope' => 'current_residence',
        ]);
        $ids['z_approved'] = $zrp->approvedRequest($ids['officer'], $ids['supervisor'], [
            'requested_scope' => 'identity_summary,current_residence,tenancy_history', 'approved_scope' => 'current_residence,identity_summary',
            'requested_expires_at' => $at('+10 days'), 'expires_at' => $at('+5 days'),
        ]);
        $ids['z_extended'] = $zrp->approvedRequest($ids['officer'], $ids['supervisor'], [
            'requested_scope' => 'current_residence', 'requested_expires_at' => $at('+3 days'), 'expires_at' => $at('+8 days'),
        ]);
        $extension = $zrp->extension($ids['z_extended'], $ids['officer'], $at('+8 days'));
        $f->db->run(
            'UPDATE investigative_extensions SET status = ?, decided_by = ?, decided_at = ? WHERE id = ?',
            ['approved', $ids['supervisor'], $at('-1 hour'), $extension],
        );
        $ids['z_denied'] = $zrp->request($ids['officer'], [
            'status' => 'denied', 'decided_by' => $ids['supervisor'], 'decided_at' => $at('-2 hours'), 'requested_expires_at' => $at('+7 days'),
        ]);
        $ids['z_revoked'] = $zrp->approvedRequest($ids['officer'], $ids['supervisor'], [
            'status' => 'revoked', 'requested_expires_at' => $at('+9 days'), 'expires_at' => $at('+9 days'),
            'revoked_by' => $ids['supervisor'], 'revoked_at' => $at('-10 minutes'),
        ]);
        $ids['z_expired'] = $zrp->approvedRequest($ids['officer'], $ids['supervisor'], [
            'status' => 'expired', 'requested_expires_at' => $at('-2 days'), 'expires_at' => $at('-2 days'),
        ]);
        $ids['z_officer2'] = $zrp->request($ids['officer2'], ['requested_expires_at' => $at('+10 days')]);
        $ids['z_no_extension'] = $zrp->approvedRequest($ids['officer'], $ids['supervisor'], [
            'requested_expires_at' => $at('+2 days'), 'expires_at' => $at('+6 days'),
        ]);

        $ids['secrets'] = [
            '17 Chain Test Crescent, Avondale', '9 Imported Road, Hillside', 'Tendai Zvobgo-Chain', 'Rufaro Imported-Tenant',
            '63-918273 K 55', $docket, ZrpFactory::DOCKET, ZrpFactory::PURPOSE,
        ];
        $ids['addresses'] = self::WALLETS;

        return $ids;
    }
}
