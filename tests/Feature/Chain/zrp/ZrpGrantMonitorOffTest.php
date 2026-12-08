<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\zrp;

use App\Services\Chain\Zrp\ZrpGrantMonitorService;
use Tests\Support\FeatureTestCase;
use Tests\Support\ZrpFactory;

/**
 * The grant monitor with the blockchain layer off (the default): an honest page that says POTVMS alone enforces the
 * grants, reads nothing from any chain, and still refuses the officer. The grants page keeps working and links to it.
 */
final class ZrpGrantMonitorOffTest extends FeatureTestCase
{
    public function testWithTheLayerOffTheMonitorSaysSoAndReadsNoChain(): void
    {
        $zrp = new ZrpFactory($this->factory);
        $team = $zrp->team();
        $zrp->approvedRequest($team['officer_id'], $team['supervisor_id']);

        $this->actingAs($team['supervisor2_id'])->get('/zrp/monitor')->assertOk()
            ->assertSee('The blockchain layer is switched off: POTVMS alone enforces your grants.')
            ->assertSee('1 grant is active in POTVMS')
            ->assertDontSee('data-zrp-countdown');
        $context = json_decode((string) $this->auditEntries(ZrpGrantMonitorService::AUDIT_VIEW)[0]['context'], true);
        $this->assertSame(['chain' => false, 'active' => 1], $context);

        $json = $this->withHeaders(['Accept' => 'application/json'])->get('/zrp/monitor/live', ['ids' => ''])->assertOk()->json();
        $this->assertSame([], $json['grants']);

        $this->get('/zrp/grants')->assertOk()->assertSeeRaw('href="' . url('/zrp/monitor') . '"');
        $this->actingAs($team['officer_id'])->get('/zrp/monitor')->assertForbidden();
    }
}
