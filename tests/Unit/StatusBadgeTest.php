<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class StatusBadgeTest extends TestCase
{
    public function testWaitingStatesAreGoldAndEndStatesFollowTheirMeaning(): void
    {
        self::assertSame('warning', status_tone('tenancy', 'awaiting_tenant_confirmation'));
        self::assertSame('success', status_tone('tenancy', 'active'));
        self::assertSame('danger', status_tone('tenancy', 'disputed'));
        self::assertSame('muted', status_tone('tenancy', 'ended'));
        self::assertSame('warning', status_tone('certificate', 'expired'));
        self::assertSame('danger', status_tone('certificate', 'revoked'));
        self::assertSame('warning', status_tone('request', 'requested'));
        self::assertSame('success', status_tone('outcome', 'verified_current'));
    }

    public function testUnknownDomainsAndStatusesAreMuted(): void
    {
        self::assertSame('muted', status_tone('tenancy', 'no_such_status'));
        self::assertSame('muted', status_tone('no_such_domain', 'active'));
        self::assertSame('muted', status_tone('tenancy', null));
    }

    public function testBadgeEscapesAndLabels(): void
    {
        self::assertSame(
            '<span class="badge badge-warning">Awaiting tenant confirmation</span>',
            status_badge('tenancy', 'awaiting_tenant_confirmation'),
        );
        self::assertSame(
            '<span class="badge badge-success">&lt;b&gt;</span>',
            status_badge('certificate', 'valid', '<b>'),
        );
    }

    public function testBadgeTakesAModifierClass(): void
    {
        self::assertSame(
            '<span class="badge badge-success badge-lg">Valid</span>',
            status_badge('certificate', 'valid', null, 'badge-lg'),
        );
    }

    public function testConflictConsentAndUnitDomains(): void
    {
        self::assertSame('danger', status_tone('conflict', 'open'));
        self::assertSame('muted', status_tone('conflict', 'rejected'));
        self::assertSame('success', status_tone('conflict', 'resolved'));
        self::assertSame('success', status_tone('consent', 'active'));
        self::assertSame('info', status_tone('consent', 'used'));
        self::assertSame('danger', status_tone('consent', 'revoked'));
        self::assertSame('success', status_tone('unit', 'active'));
        self::assertSame('muted', status_tone('unit', 'inactive'));
    }

    public function testChartStatusSaysTheBadgeToneInTheChartPalette(): void
    {
        self::assertSame('good', chart_status('outcome', 'verified_current'));
        self::assertSame('warning', chart_status('outcome', 'certificate_expired'));
        self::assertSame('critical', chart_status('outcome', 'certificate_revoked'));
        self::assertSame('none', chart_status('outcome', 'no_match'), 'a grey pill is a grey series');
        self::assertSame('none', chart_status('outcome', 'not_verified'));
        self::assertSame('none', chart_status('outcome', 'verified_historical'), 'an info pill is neutral too');
        self::assertSame('critical', chart_status('tenancy', 'disputed'));
        self::assertSame('none', chart_status('tenancy', 'rejected'));
        self::assertSame('none', chart_status('no_such_domain', 'active'));
    }
}
