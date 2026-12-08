<?php

declare(strict_types=1);

namespace Tests\Feature\Zrp;

use App\Core\Router;
use Tests\Support\FeatureTestCase;
use Tests\Support\ZrpFactory;

/**
 * TC15 — role boundaries for every ZRP route (§4.1, §8.3 layer 1): the intended role gets
 * through, every other role class gets 403 (audited as security.access_denied) and guests
 * are sent to /login. §4.2: "A ZRP officer cannot approve their own investigative access
 * request" — officers never reach supervisor routes.
 */
final class ZrpRoleBoundaryTest extends FeatureTestCase
{
    private const OTHER_ROLES = ['tenant', 'landlord', 'platform_admin', 'institution.verifier', 'institution.auditor'];

    /**
     * Every ZRP route: [method, path with placeholders, allowed roles]. Ordered so state
     * changes (resolving a flag, closing the case) come last.
     *
     * @return list<array{0: string, 1: string, 2: list<string>}>
     */
    private static function matrix(): array
    {
        return [
            ['GET', '/zrp', ['officer', 'supervisor']],
            ['GET', '/zrp/requests', ['officer']],
            ['GET', '/zrp/requests/new', ['officer']],
            ['POST', '/zrp/requests', ['officer']],
            ['GET', '/zrp/requests/{grant}', ['officer', 'supervisor']],
            ['POST', '/zrp/requests/{grant}/notes', ['officer', 'supervisor']],
            ['GET', '/zrp/cases', ['officer']],
            ['GET', '/zrp/cases/{grant}', ['officer']],
            ['POST', '/zrp/cases/{grant}/subjects', ['officer']],
            ['POST', '/zrp/cases/{grant}/extensions', ['officer']],
            ['POST', '/zrp/cases/{grant}/flags', ['officer']],
            ['GET', '/zrp/review', ['supervisor']],
            ['GET', '/zrp/review/{pending}', ['supervisor']],
            ['POST', '/zrp/review/{pending}', ['supervisor']],
            ['GET', '/zrp/grants', ['supervisor']],
            ['POST', '/zrp/grants/{grant}/revoke', ['supervisor']],
            ['GET', '/zrp/approvals', ['supervisor']],
            ['POST', '/zrp/approvals/subjects/{subject}', ['supervisor']],
            ['POST', '/zrp/approvals/extensions/{extension}', ['supervisor']],
            ['POST', '/zrp/approvals/flags/{flag}/resolve', ['supervisor']],
            ['GET', '/zrp/notices', ['supervisor']],
            ['POST', '/zrp/notices/{notice}/defer', ['supervisor']],
            // The chain steps (config/routes/80_chain.php): with the chain layer off they only say so.
            ['POST', '/zrp/requests/{pending}/chain/request', ['officer']],
            ['POST', '/zrp/requests/{grant}/chain/revoke', ['supervisor']],
            // Area insights (config/routes/68_analytics.php): de-identified aggregates, supervisors only.
            ['GET', '/zrp/insights', ['supervisor']],
            ['GET', '/zrp/insights/export', ['supervisor']],
            // Person lookup (config/routes/72_lookups.php, new-upgrade/LOOKUPS-PLAN.md): starts a request, officers only.
            ['GET', '/zrp/lookup', ['officer']],
            ['POST', '/zrp/lookup', ['officer']],
            // The grant monitor (stage 7, network-zrp): with the chain layer off it says so; the POSTs refuse to act.
            ['GET', '/zrp/monitor', ['supervisor']],
            ['GET', '/zrp/monitor/live', ['supervisor']],
            ['POST', '/zrp/monitor/{grant}/revoke', ['supervisor']],
            ['POST', '/zrp/monitor/{grant}/chain-revoke', ['supervisor']],
            ['POST', '/zrp/cases/{grant}/close', ['officer']],
        ];
    }

    /**
     * @return array<string, string> placeholder => id
     */
    private function records(ZrpFactory $zrp, string $officer, string $supervisor): array
    {
        $grant = $zrp->approvedRequest($officer, $supervisor);
        $ended = $zrp->approvedRequest($officer, $supervisor, ['closed_at' => date('Y-m-d H:i:s', strtotime('-1 hour'))]);
        $tenant = $this->factory->tenant();
        $viewed = $zrp->subject($ended, $officer, ['national_id' => $tenant['national_id'], 'status' => 'approved', 'decided_by' => $supervisor]);

        return [
            '{grant}' => $grant,
            '{pending}' => $zrp->request($officer),
            '{subject}' => $zrp->subject($grant, $officer, ['passport' => 'FN998877']),
            '{extension}' => $zrp->extension($grant, $officer, date('Y-m-d H:i:s', strtotime('+20 days'))),
            '{flag}' => $zrp->flag($grant, $officer),
            '{notice}' => $zrp->notice($ended, $viewed, $tenant['profile_id']),
        ];
    }

    public function testTheMatrixCoversEveryZrpRoute(): void
    {
        $router = new Router();
        (require self::BASE_PATH . '/config/routes.php')($router);
        $declared = [];
        foreach ($router->routes() as $route) {
            if (str_starts_with($route['pattern'], '/zrp')) {
                $declared[] = $route['method'] . ' ' . preg_replace('/\{[a-z_]+\}/', '{}', $route['pattern']);
            }
        }
        $covered = array_map(static fn (array $r): string => $r[0] . ' ' . preg_replace('/\{[a-z_]+\}/', '{}', $r[1]), self::matrix());
        sort($declared);
        sort($covered);
        $this->assertSame($declared, $covered);
    }

    public function testIntendedRolesGetThroughAndOtherZrpRoleIsForbidden(): void
    {
        $zrp = new ZrpFactory($this->factory);
        $team = $zrp->team();
        $ids = $this->records($zrp, $team['officer_id'], $team['supervisor_id']);
        $users = ['officer' => $team['officer_id'], 'supervisor' => $team['supervisor_id']];
        $expectedDenials = 0;

        foreach (self::matrix() as [$method, $pattern, $allowed]) {
            $path = strtr($pattern, $ids);
            foreach ($users as $role => $userId) {
                $this->actingAs($userId);
                $status = $method === 'GET' ? $this->get($path)->status() : $this->post($path)->status();
                if (in_array($role, $allowed, true)) {
                    $this->assertNotContains($status, [403, 404, 405, 500], "{$role} should reach {$method} {$pattern} (got {$status}).");
                } else {
                    $this->assertSame(403, $status, "{$role} must be refused {$method} {$pattern}.");
                    $expectedDenials++;
                }
            }
        }
        $this->assertSame($expectedDenials, $this->auditCount('security.access_denied'));
    }

    public function testEveryOtherRoleClassIsForbidden(): void
    {
        $zrp = new ZrpFactory($this->factory);
        $team = $zrp->team();
        $ids = $this->records($zrp, $team['officer_id'], $team['supervisor_id']);
        $count = 0;
        foreach (self::OTHER_ROLES as $roleKey) {
            $this->actingAs($this->factory->user($roleKey));
            foreach (self::matrix() as [$method, $pattern]) {
                $path = strtr($pattern, $ids);
                $response = $method === 'GET' ? $this->get($path) : $this->post($path);
                $this->assertSame(403, $response->status(), "{$roleKey} must be refused {$method} {$pattern}.");
                $count++;
            }
        }
        $this->assertSame($count, $this->auditCount('security.access_denied'));
        $this->assertSame(0, $this->auditCount('zrp.request.view') + $this->auditCount('zrp.access.view'));
        $this->assertSame('approved', $this->db->fetchValue('SELECT status FROM investigative_access_requests WHERE id = ?', [$ids['{grant}']]));
    }

    public function testGuestsAreSentToLogin(): void
    {
        $zrp = new ZrpFactory($this->factory);
        $team = $zrp->team();
        $ids = $this->records($zrp, $team['officer_id'], $team['supervisor_id']);
        foreach (self::matrix() as [$method, $pattern]) {
            $path = strtr($pattern, $ids);
            $response = $method === 'GET' ? $this->get($path) : $this->post($path);
            $response->assertRedirect('/login');
        }
        $this->assertSame(0, $this->auditCount('security.access_denied'));
    }
}
