<?php

namespace Tests\Unit;

use App\Services\AcademyGradingRuleService;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AcademyGradingRuleValidationTest extends TestCase
{
    private function rule(array $changes = []): array
    {
        return array_replace([
            'from_belt_rank' => 'white',
            'from_dan' => 0,
            'to_belt_rank' => 'yellow_tips',
            'to_dan' => 0,
            'minimum_attendance' => 8,
            'attendance_lookback_days' => 90,
            'fee_minor' => 5000,
            'currency' => 'MYR',
        ], $changes);
    }

    private function validateRule(array $changes = []): array
    {
        return app(AcademyGradingRuleService::class)
            ->validateRule($this->rule($changes));
    }

    public function test_valid_rule_is_accepted(): void
    {
        $data = $this->validateRule();

        $this->assertSame('white', $data['from_belt_rank']);
        $this->assertSame('yellow_tips', $data['to_belt_rank']);
        $this->assertSame(5000, $data['fee_minor']);
        $this->assertSame(8, $data['minimum_attendance']);
        $this->assertSame(90, $data['attendance_lookback_days']);
    }

    public function test_free_exam_is_accepted(): void
    {
        $data = $this->validateRule([
            'fee_minor' => 0,
        ]);

        $this->assertSame(0, $data['fee_minor']);
    }

    public function test_attendance_requirement_is_optional(): void
    {
        $data = $this->validateRule([
            'minimum_attendance' => null,
            'attendance_lookback_days' => null,
        ]);

        $this->assertNull($data['minimum_attendance']);
        $this->assertNull($data['attendance_lookback_days']);
    }

    public function test_negative_fee_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->validateRule(['fee_minor' => -1]);
    }

    public function test_unknown_belt_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->validateRule(['to_belt_rank' => 'invalid']);
    }

    public function test_demotion_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->validateRule([
            'from_belt_rank' => 'yellow',
            'to_belt_rank' => 'white',
        ]);
    }

    public function test_same_rank_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->validateRule([
            'to_belt_rank' => 'white',
        ]);
    }

    public function test_non_black_dan_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->validateRule(['to_dan' => 1]);
    }

    public function test_black_belt_promotion_is_accepted(): void
    {
        $data = $this->validateRule([
            'from_belt_rank' => 'black',
            'from_dan' => 1,
            'to_belt_rank' => 'black',
            'to_dan' => 2,
        ]);

        $this->assertSame(2, $data['to_dan']);
    }

    public function test_black_belt_without_dan_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->validateRule([
            'to_belt_rank' => 'black',
            'to_dan' => 0,
        ]);
    }

    public function test_attendance_requires_lookback(): void
    {
        $this->expectException(ValidationException::class);

        $this->validateRule([
            'attendance_lookback_days' => null,
        ]);
    }

    public function test_unsupported_currency_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->validateRule(['currency' => 'USD']);
    }
}
