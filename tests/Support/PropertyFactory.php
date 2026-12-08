<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Uuid;

/**
 * Test builders for the Property Registry module (units, landlords with their institution,
 * multi-occupancy properties). Core builders (users, properties, tenancies) live in Factory.
 */
final class PropertyFactory
{
    public function __construct(private readonly Factory $factory)
    {
    }

    /**
     * A landlord user and their (new or given) managing institution.
     *
     * @return array{user_id: string, institution_id: string}
     */
    public function landlord(?string $institutionId = null, string $type = 'managing_agency'): array
    {
        $institutionId ??= $this->factory->institution($type);
        $userId = $this->factory->user('landlord', ['institution_id' => $institutionId]);

        return ['user_id' => $userId, 'institution_id' => $institutionId];
    }

    /**
     * A property with a known plaintext address (the Factory default is endorsed + single).
     *
     * @param array<string, mixed> $overrides
     */
    public function property(string $institutionId, string $createdBy, array $overrides = [], string $address = '12 Test Avenue, Avondale'): string
    {
        return $this->factory->property($institutionId, $createdBy, $overrides + [
            'address_encrypted' => $this->factory->crypto()->encrypt($address),
        ]);
    }

    /**
     * A multi-occupancy property with units.
     *
     * @param list<string> $labels
     * @param array<string, mixed> $overrides
     * @return array{property_id: string, units: array<string, string>} units keyed by label
     */
    public function multiProperty(string $institutionId, string $createdBy, array $labels = ['Flat 1', 'Flat 2'], array $overrides = []): array
    {
        $propertyId = $this->property($institutionId, $createdBy, $overrides + ['occupancy_type' => 'multi']);
        $units = [];
        foreach ($labels as $label) {
            $units[$label] = $this->unit($propertyId, $createdBy, $label);
        }

        return ['property_id' => $propertyId, 'units' => $units];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public function unit(string $propertyId, string $createdBy, string $label, array $overrides = []): string
    {
        $id = Uuid::v4();
        $this->factory->db->insert('units', $overrides + [
            'id' => $id,
            'property_id' => $propertyId,
            'label' => $label,
            'occupancy_type' => 'single',
            'status' => 'active',
            'created_by' => $createdBy,
        ]);

        return $id;
    }

    /**
     * A tenancy in the given status on a property (optionally a unit), with a fresh tenant.
     */
    public function tenancy(string $propertyId, string $status = 'active', ?string $unitId = null): string
    {
        $tenant = $this->factory->tenant('identity_checked');

        return $this->factory->tenancy($propertyId, $tenant['profile_id'], ['status' => $status, 'unit_id' => $unitId]);
    }

    /**
     * Current row of a property.
     *
     * @return array<string, mixed>
     */
    public function row(string $propertyId): array
    {
        return (array) $this->factory->db->fetchOne('SELECT * FROM properties WHERE id = ?', [$propertyId]);
    }

    /**
     * Management history of a property, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function history(string $propertyId): array
    {
        return $this->factory->db->fetchAll(
            'SELECT * FROM property_management_history WHERE property_id = ? ORDER BY from_date, created_at, to_date IS NULL',
            [$propertyId],
        );
    }
}
