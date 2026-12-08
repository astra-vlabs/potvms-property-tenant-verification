<?php

declare(strict_types=1);

namespace Tests\Feature\Properties;

use App\Core\AuthUser;
use App\Core\RequestContext;
use App\Repositories\UserRepository;
use App\Services\PropertyService;
use Tests\Support\FeatureTestCase;
use Tests\Support\PropertyFactory;

/**
 * Shared setup for the Property Registry feature tests (Module B).
 */
abstract class PropertyTestCase extends FeatureTestCase
{
    protected PropertyFactory $props;

    protected function setUp(): void
    {
        parent::setUp();
        $this->props = new PropertyFactory($this->factory);
    }

    /**
     * Valid registration/edit input, with overrides.
     *
     * @param array<string, string|null> $overrides
     * @return array<string, string|null>
     */
    protected function input(array $overrides = []): array
    {
        return $overrides + [
            'stand_number' => 'Stand ' . random_int(10000, 99999) . ' Borrowdale',
            'address' => '21 Harare Drive, Borrowdale',
            'city' => 'Harare',
            'locality' => 'Borrowdale',
            'property_type' => 'residential',
            'occupancy_type' => 'single',
        ];
    }

    /**
     * The service wired as for a request by this user (for asserting computed values directly).
     */
    protected function serviceAs(string $userId): PropertyService
    {
        $container = $this->container();
        $container->get(RequestContext::class)->setUser($this->authUser($userId));

        return $container->get(PropertyService::class);
    }

    protected function authUser(string $userId): AuthUser
    {
        return AuthUser::fromRow((array) $this->container()->get(UserRepository::class)->findAuthRow($userId));
    }

    /**
     * Decoded JSON context of the most recent audit entry for an action written by this test.
     *
     * @return array<string, mixed>
     */
    protected function lastAuditContext(string $action): array
    {
        $entries = $this->auditEntries($action);
        $this->assertNotEmpty($entries, "No audit entry for {$action}");
        $last = end($entries);

        return (array) json_decode((string) $last['context'], true);
    }
}
