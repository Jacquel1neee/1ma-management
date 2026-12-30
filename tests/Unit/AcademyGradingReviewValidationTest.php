<?php

namespace Tests\Unit;

use App\Services\AcademyGradingReviewService;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AcademyGradingReviewValidationTest extends TestCase
{
    private function service(): AcademyGradingReviewService
    {
        return app(AcademyGradingReviewService::class);
    }

    public function test_approval_without_reason_is_valid(): void
    {
        $result = $this->service()
            ->validateDecision('approved', null);

        $this->assertSame('approved', $result['decision']);
        $this->assertNull($result['reason']);
    }

    public function test_rejection_requires_reason(): void
    {
        $this->expectException(ValidationException::class);

        $this->service()
            ->validateDecision('rejected', null);
    }

    public function test_whitespace_reason_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->service()
            ->validateDecision('rejected', '   ');
    }

    public function test_valid_rejection_reason_is_preserved(): void
    {
        $result = $this->service()
            ->validateDecision(
                'rejected',
                '  Student is not ready.  '
            );

        $this->assertSame('rejected', $result['decision']);
        $this->assertSame(
            'Student is not ready.',
            $result['reason']
        );
    }

    public function test_invalid_decision_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->service()
            ->validateDecision('paid', null);
    }

    public function test_promotion_is_not_a_review_decision(): void
    {
        $this->expectException(ValidationException::class);

        $this->service()
            ->validateDecision('promoted', null);
    }

    public function test_excessive_reason_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        $this->service()
            ->validateDecision(
                'rejected',
                str_repeat('a', 501)
            );
    }

    public function test_review_audit_actions_are_registered(): void
    {
        $actions = config('audit.modules.grading.actions');

        $this->assertContains(
            'application_submitted',
            $actions
        );

        $this->assertContains(
            'application_approved',
            $actions
        );

        $this->assertContains(
            'application_rejected',
            $actions
        );
    }
}
