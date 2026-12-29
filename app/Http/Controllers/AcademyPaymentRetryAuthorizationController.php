<?php

namespace App\Http\Controllers;

use App\Services\AcademyBillingPeriod;
use App\Services\AcademyPaymentRetryAuthorizationService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class AcademyPaymentRetryAuthorizationController extends Controller
{
    public function __invoke(
        Request $request,
        AcademyPaymentRetryAuthorizationService $service
    ) {
        $data = $request->validate([
            'direction' => 'required|in:incoming,outgoing',
            'organization_id' => 'required|integer|min:1',
            'submission_id' => 'required|integer|min:1',
            'operation' => 'required|in:issue,revoke',
            'authorization_id' => 'exclude_unless:operation,revoke|required|integer|min:1',
            'resolution' => 'exclude_unless:operation,issue|required|in:transfer_failed,transfer_returned',
            'reason' => 'exclude_unless:operation,issue|required|string|max:500',
            'maximum_amount' => [
                'exclude_unless:operation,issue',
                'required',
                'string',
                'regex:/^\d{1,6}(?:\.\d{1,2})?$/',
            ],
            'final_transfer_verified' => 'exclude_unless:operation,issue|required|accepted',
            'valid_hours' => 'exclude_unless:operation,issue|nullable|integer|min:1|max:72',
        ]);

        try {
            $id = $service->change(
                request: $request,
                direction: $data['direction'],
                organizationId: (int) $data['organization_id'],
                submissionId: (int) $data['submission_id'],
                operation: $data['operation'],
                authorizationId: isset($data['authorization_id'])
                    ? (int) $data['authorization_id']
                    : null,
                resolution: $data['resolution'] ?? null,
                reason: $data['reason'] ?? null,
                finalTransferVerified: $request->boolean('final_transfer_verified'),
                maximumMinor: isset($data['maximum_amount'])
                    ? app(AcademyBillingPeriod::class)->minor(
                        $data['maximum_amount']
                    )
                    : null,
                validHours: (int) ($data['valid_hours'] ?? 24)
            );
        } catch (DomainException|InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'retry_authorization' => $exception->getMessage(),
            ]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'authorization_id' => $id,
                'operation' => $data['operation'],
            ])->header('Cache-Control', 'no-store');
        }

        return back()->with(
            'status',
            'Retry authorization updated.'
        );
    }
}
