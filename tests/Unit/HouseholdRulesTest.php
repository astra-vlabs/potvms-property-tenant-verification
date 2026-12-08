<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Hasher;
use App\Services\HouseholdPresenter;
use App\Services\HouseholdService;
use PHPUnit\Framework\TestCase;

/**
 * Pure household rules (new-upgrade/IMPLEMENTATION-PLAN.md §1 A2, §3 rule 5; TC37, TC42, TC45):
 * identity document formats, per-document hash kinds (a birth certificate never collides with a
 * national ID of the same characters), relationship labels and a proof's live status.
 */
final class HouseholdRulesTest extends TestCase
{
    public function testIdentityNumbersAreCheckedPerDocumentType(): void
    {
        $this->assertTrue(HouseholdService::isValidIdentityNumber('national_id', '63-123456 A 42'));
        $this->assertFalse(HouseholdService::isValidIdentityNumber('national_id', 'BC 2016/04417'));
        $this->assertTrue(HouseholdService::isValidIdentityNumber('passport', 'FN 123456'));
        $this->assertTrue(HouseholdService::isValidIdentityNumber('birth_certificate', 'BC 2016/04417'));
        $this->assertFalse(HouseholdService::isValidIdentityNumber('birth_certificate', 'BC1'));
        $this->assertFalse(HouseholdService::isValidIdentityNumber('driving_licence', '63-123456 A 42'));
    }

    public function testTc45TheDocumentTypeIsPartOfTheLookupHash(): void
    {
        $hasher = new Hasher(str_repeat('p', 32));
        $this->assertSame('BC201604417', Hasher::normalise('bc 2016/04417', Hasher::KIND_BIRTH_CERTIFICATE));
        $this->assertSame(
            $hasher->lookup('BC 2016/04417', HouseholdService::hashKind('birth_certificate')),
            $hasher->lookup('bc2016-04417', Hasher::KIND_BIRTH_CERTIFICATE),
        );
        $this->assertNotSame(
            $hasher->lookup('ABC123456', HouseholdService::hashKind('birth_certificate')),
            $hasher->lookup('ABC123456', HouseholdService::hashKind('passport')),
        );
        $this->assertSame(Hasher::KIND_NATIONAL_ID, HouseholdService::hashKind('national_id'));
    }

    public function testRelationshipLabels(): void
    {
        $this->assertSame('Head of household', HouseholdPresenter::relationshipLabel('head_of_household'));
        $this->assertSame('Dependent (Maid)', HouseholdPresenter::relationshipLabel('dependent', 'Maid'));
        $this->assertSame('Extended family', HouseholdPresenter::relationshipLabel('extended_family', 'ignored'));
    }

    public function testTc42AProofIsValidOnlyWhileTheHouseholdIsActiveAndWithinItsDates(): void
    {
        $proof = ['status' => 'generated', 'valid_to' => date('Y-m-d', strtotime('+10 days'))];
        $this->assertSame('valid', HouseholdPresenter::liveStatus($proof, 'active'));
        $this->assertSame('expired', HouseholdPresenter::liveStatus($proof, 'suspended'));
        $this->assertSame('expired', HouseholdPresenter::liveStatus(['status' => 'archived'] + $proof, 'active'));
        $this->assertSame('expired', HouseholdPresenter::liveStatus(['valid_to' => date('Y-m-d', strtotime('-1 day'))] + $proof, 'active'));
    }

    public function testHouseholdStatusBadges(): void
    {
        $this->assertSame('warning', status_tone('household', 'pending_verification'));
        $this->assertSame('success', status_tone('household', 'active'));
        $this->assertSame('danger', status_tone('household', 'suspended'));
        $this->assertSame('muted', status_tone('member', 'delisted'));
        $this->assertSame('warning', status_tone('household_por', 'expired'));
    }
}
