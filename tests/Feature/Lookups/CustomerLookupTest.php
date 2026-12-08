<?php

declare(strict_types=1);

namespace Tests\Feature\Lookups;

use App\Core\Hasher;
use Tests\Support\FeatureTestCase;
use Tests\Support\LookupsFactory;

/**
 * TC62 A consent code carries a scope the tenant chooses (current or history); existing codes are current.
 * TC63 The customer lookup opens a history only with an active history-scope consent for that person; every refusal
 *      reads the same (no oracle), is recorded and audited; the code is single use.
 * TC64 The history is city-level and minimal: no street address, landlord name or household member name.
 * (new-upgrade/LOOKUPS-PLAN.md.)
 */
final class CustomerLookupTest extends FeatureTestCase
{
    private const REFUSED = 'No history can be shown';

    private LookupsFactory $lookups;

    /** @var array<string, mixed> */
    private array $person;

    /** @var array{user_id: string, institution_id: string} */
    private array $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lookups = new LookupsFactory($this->factory);
        $this->person = $this->lookups->person();
        $this->bank = $this->lookups->certificates->verifier('confirmation', 'bank');
    }

    /**
     * @param array<string, string> $overrides
     */
    private function search(string $code, array $overrides = []): \Tests\Support\TestResponse
    {
        return $this->actingAs($this->bank['user_id'])->post('/institution/lookup', $overrides + [
            'by' => 'certificate',
            'query' => $this->person['certificate']['reference'],
            'consent_code' => $code,
            'purpose_code' => 'kyc',
        ]);
    }

    /**
     * The result section of a page (from the "Result" heading on), so refusals can be compared byte for byte.
     */
    private function resultSection(string $body): string
    {
        $section = (string) substr($body, (int) strpos($body, 'id="lk-cust-result"'));
        $section = (string) preg_replace('/LK-[A-Z2-9]{4}-[A-Z2-9]{4}/', 'LK-REF', $section);

        return (string) preg_replace('/\d{1,2} \w{3} \d{4}, \d{2}:\d{2}/', 'WHEN', $section);
    }

    public function testTc62TheTenantChoosesTheScopeOfANewCode(): void
    {
        $this->actingAs($this->person['tenant']['user_id']);
        $this->get('/tenant/certificates/' . $this->person['certificate']['id'])->assertOk()->assertSee('Also show my residence history');
        $this->post('/tenant/certificates/' . $this->person['certificate']['id'] . '/consents', ['scope' => 'history'])
            ->assertRedirect()->follow()->assertSee('It also lets them see your residence history')->assertSee('Current residence and history');
        $this->post('/tenant/certificates/' . $this->person['certificate']['id'] . '/consents', [])->assertRedirect();
        $scopes = $this->db->fetchAll(
            'SELECT scope FROM consent_tokens WHERE certificate_id = ? ORDER BY created_at, id',
            [$this->person['certificate']['id']],
        );
        $this->assertEqualsCanonicalizing(['history', 'current'], array_column($scopes, 'scope'));
        $this->assertAudited('consent.issue', 'success');
        $this->post('/tenant/certificates/' . $this->person['certificate']['id'] . '/consents', ['scope' => 'everything'])->assertRedirect();
        $this->assertSame(
            2,
            (int) $this->db->fetchValue('SELECT COUNT(*) FROM consent_tokens WHERE certificate_id = ?', [$this->person['certificate']['id']]),
        );
    }

    public function testTc62ExistingCodesDefaultToTheCurrentScope(): void
    {
        $default = $this->db->fetchValue(
            "SELECT COLUMN_DEFAULT FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'consent_tokens' AND column_name = 'scope'",
        );
        $this->assertStringContainsString('current', (string) $default);
    }

    public function testTc63AHistoryConsentOpensTheHistoryOnceAndIsAudited(): void
    {
        $consent = $this->lookups->consent($this->person);
        $page = $this->search($consent['code'])->assertOk()
            ->assertSee('Consented residence history')
            ->assertSee('Residence history')
            ->assertSee('Belvedere, Harare')
            ->assertSee('Avondale, Harare')
            ->assertSee('Yes — a proof of residence was issued');
        $this->assertMatchesRegularExpression('/LK-[A-Z2-9]{4}-[A-Z2-9]{4}/', $page->body());
        $this->assertSame(1, (int) $this->db->fetchValue('SELECT used_count FROM consent_tokens WHERE id = ?', [$consent['id']]));
        $this->assertAudited('lookup.verifier.search', 'success', $this->person['tenant']['profile_id']);
        $this->assertAudited('consent.use', 'success', $consent['id']);
        $entry = $this->auditEntries('lookup.verifier.search')[0];
        $this->assertSame('kyc', $entry['purpose']);
        $this->assertStringNotContainsString($consent['code'], (string) $entry['context']);
        $record = $this->db->fetchOne('SELECT * FROM lookup_records WHERE actor_user_id = ?', [$this->bank['user_id']]);
        $this->assertSame(
            ['verifier', 'consent_history', 'certificate', 'success'],
            [$record['lookup_kind'], $record['gate'], $record['search_by'], $record['outcome']],
        );

        // Single use: the same code again is refused.
        $this->search($consent['code'])->assertOk()->assertSee(self::REFUSED);
    }

    public function testTc63ByNationalIdNeedsTheHoldersConsent(): void
    {
        $consent = $this->lookups->consent($this->person);
        $this->search($consent['code'], ['by' => 'national_id', 'query' => $this->person['tenant']['national_id']])
            ->assertOk()->assertSee('Consented residence history');
    }

    public function testTc63EveryRefusalLooksTheSame(): void
    {
        $other = $this->lookups->person();
        $otherBank = $this->factory->institution('bank', 'confirmation');
        $cases = [
            'wrong code' => [Hasher::randomCode(8), []],
            'current scope' => [$this->lookups->consent($this->person, 'current')['code'], []],
            'someone else' => [$this->lookups->consent($other)['code'], []],
            'other institution' => [$this->lookups->consent($this->person, 'history', ['institution_id' => $otherBank])['code'], []],
            'expired' => [$this->lookups->consent($this->person, 'history', ['expires_at' => date('Y-m-d H:i:s', strtotime('-1 hour'))])['code'], []],
            'revoked' => [$this->lookups->consent($this->person, 'history', ['revoked_at' => date('Y-m-d H:i:s')])['code'], []],
            'unknown certificate' => [$this->lookups->consent($this->person)['code'], ['query' => 'POR-2026-ZZZZZZ']],
            'unknown national id' => [$this->lookups->consent($this->person)['code'], ['by' => 'national_id', 'query' => '11-111111 A 11']],
        ];
        $sections = [];
        foreach ($cases as $name => [$code, $overrides]) {
            $body = $this->search($code, $overrides)->assertOk()->assertSee(self::REFUSED)
                ->assertDontSee('Belvedere, Harare')->assertDontSee('Avondale, Harare')->body();
            $sections[$name] = $this->resultSection($body);
        }
        $this->assertCount(1, array_unique($sections), 'Every refusal must render the same result.');
        // Nothing was consumed, and every refusal was recorded and audited (no_match or denied, never success).
        $this->assertSame(
            0,
            (int) $this->db->fetchValue(
                'SELECT COALESCE(SUM(used_count), 0) FROM consent_tokens WHERE tenant_profile_id = ?',
                [$this->person['tenant']['profile_id']],
            ),
        );
        $this->assertSame(8, $this->auditCount('lookup.verifier.search'));
        $this->assertAudited('lookup.verifier.search', 'no_match');
        $this->assertAudited('lookup.verifier.search', 'denied');
        $outcomes = array_column($this->auditEntries('lookup.verifier.search'), 'outcome');
        $this->assertNotContains('success', $outcomes);
    }

    public function testTc63AnUncheckedProfileIsNotOpenedEvenWithAHistoryCode(): void
    {
        $consent = $this->lookups->consent($this->person);
        $this->db->run("UPDATE tenant_profiles SET trust_tier = 'pending' WHERE id = ?", [$this->person['tenant']['profile_id']]);
        $this->search($consent['code'])->assertOk()->assertSee(self::REFUSED);
    }

    public function testTc64TheHistoryIsCityLevelAndMinimal(): void
    {
        $consent = $this->lookups->consent($this->person);
        $this->search($consent['code'])->assertOk()
            ->assertDontSee(LookupsFactory::PAST_ADDRESS)
            ->assertDontSee(LookupsFactory::CURRENT_ADDRESS)
            ->assertDontSee('Jacaranda')
            ->assertDontSee('Msasa')
            ->assertDontSee(LookupsFactory::PAST_LANDLORD)
            ->assertDontSee(LookupsFactory::CURRENT_LANDLORD)
            ->assertDontSee(LookupsFactory::SPOUSE)
            ->assertDontSee(LookupsFactory::CHILD)
            ->assertDontSee($this->person['tenant']['national_id'])
            ->assertDontSee($this->person['tenant']['profile_id'])
            ->assertSee('Household now')
            ->assertSee('3 people')
            ->assertSee('Addresses in 5 years');
    }

    public function testTc15OnlyConfirmationVerifiersOtherThanZimraGetTheCustomerLookup(): void
    {
        $this->actingAs($this->bank['user_id'])->get('/institution/lookup')->assertOk()->assertSee('Customer lookup');
        $school = $this->lookups->certificates->verifier('validity', 'school');
        $this->actingAs($school['user_id'])->get('/institution/lookup')->assertForbidden();
        $this->actingAs($school['user_id'])->post(
            '/institution/lookup',
            ['by' => 'certificate', 'query' => 'POR-2026-AAAAAA', 'consent_code' => 'ABCDEFGH', 'purpose_code' => 'kyc'],
        )->assertForbidden();
        $this->actingAs($this->person['tenant']['user_id'])->get('/institution/lookup')->assertForbidden();
        $this->actingAs($this->factory->user('landlord'))->get('/institution/lookup')->assertForbidden();
    }

    public function testTc63PurposeOtherNeedsText(): void
    {
        $consent = $this->lookups->consent($this->person);
        $this->search($consent['code'], ['purpose_code' => 'other'])->assertRedirect('/institution/lookup');
        $this->assertSame(0, $this->auditCount('lookup.verifier.search'));
        $this->search($consent['code'], ['purpose_code' => 'other', 'lookup_reason' => 'Mortgage application for a named customer'])->assertOk();
        $entry = $this->auditEntries('lookup.verifier.search')[0];
        $context = json_decode((string) $entry['context'], true);
        $this->assertSame(41, $context['reason_length']);
        $this->assertArrayHasKey('reason_digest', $context);
        $this->assertStringNotContainsString('Mortgage', (string) $entry['context'] . (string) $entry['purpose']);
        $stored = (string) $this->db->fetchValue(
            'SELECT purpose_text_encrypted FROM lookup_records WHERE actor_user_id = ?',
            [$this->bank['user_id']],
        );
        $this->assertStringNotContainsString('Mortgage', $stored);
        $this->assertSame('Mortgage application for a named customer', $this->factory->crypto()->decrypt($stored));
    }
}
