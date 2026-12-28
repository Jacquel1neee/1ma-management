<?php

namespace Tests\Unit;

use App\Services\AcademyBillingPeriod;
use PHPUnit\Framework\TestCase;

class AcademyBillingPeriodTest extends TestCase
{
    public function test_calendar_bonus_and_next_month(): void
    {
        $service = new AcademyBillingPeriod;
        $this->assertSame(['start' => '2026-12-28', 'end' => '2026-12-31', 'next' => '2027-01-01', 'bonus' => true], $service->calculate('calendar', '2026-12-28', '2026-12-28'));
        $this->assertFalse($service->calculate('calendar', '2026-12-28', '2027-01-01')['bonus']);
    }

    public function test_rolling_anchor_survives_short_month(): void
    {
        $service = new AcademyBillingPeriod;
        $this->assertSame('2027-02-28', $service->calculate('rolling', '2027-01-31', '2027-01-31')['next']);
        $this->assertSame('2027-03-31', $service->calculate('rolling', '2027-01-31', '2027-02-28')['next']);
        $this->assertSame('2028-02-29', $service->calculate('rolling', '2028-01-31', '2028-01-31')['next']);
    }

    public function test_exact_minor_units(): void
    {
        $service = new AcademyBillingPeriod;
        $this->assertSame(13000, $service->minor('130'));
        $this->assertSame(13005, $service->minor('130.05'));
        $this->expectException(\InvalidArgumentException::class);
        $service->minor('1.001');
    }
}
