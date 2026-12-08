<?php

declare(strict_types=1);

namespace Tests\Feature\Tenancies;

use App\Core\Uuid;
use Tests\Support\FeatureTestCase;

/**
 * §5.10: the landlord tenancy page offers "Rate this tenant" only while the institution has not
 * rated the tenancy yet; afterwards it links to the ratings list instead.
 */
final class RateLinkTest extends FeatureTestCase
{
    public function testRateLinkDisappearsOnceRated(): void
    {
        $s = $this->factory->activeTenancyScenario();
        $page = '/landlord/tenancies/' . $s['tenancy_id'];
        $this->actingAs($s['landlord_id'])->get($page)->assertOk()->assertSee('Rate this tenant');

        $this->db->insert('ratings', [
            'id' => Uuid::v4(),
            'tenancy_id' => $s['tenancy_id'],
            'landlord_institution_id' => $s['institution_id'],
            'tenant_profile_id' => $s['tenant']['profile_id'],
            'rated_by' => $s['landlord_id'],
            'rent_payment' => 4,
            'property_care' => 4,
            'lease_compliance' => 4,
        ]);

        $this->actingAs($s['landlord_id'])->get($page)->assertOk()->assertDontSee('Rate this tenant')->assertSee('Rated');
    }
}
