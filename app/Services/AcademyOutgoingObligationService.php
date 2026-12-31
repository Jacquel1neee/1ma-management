<?php

namespace App\Services;

use App\Models\AcademyOutgoingObligation;
use App\Models\Organization;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AcademyOutgoingObligationService
{
    public function __construct(
        private AcademyOutgoingAuthorization $authorization,
        private AuditLogService $audit
    ) {}

    public function create(
        Request $request,
        int $organizationId,
        int $recipientId,
        string $category,
        string $description,
        int $amountMinor,
        ?string $dueOn = null
    ): int {
        abort_unless(
            in_array(
                $category,
                ['allowance', 'bonus', 'reimbursement'],
                true
            ),
            422
        );

        $description = trim($description);

        abort_unless(
            $description !== ''
            && mb_strlen($description) <= 200,
            422
        );

        abort_unless(
            $amountMinor > 0
            && $amountMinor <= 99999999,
            422
        );

        return $this->authorization->ownerWrite(
            $request,
            $organizationId,
            function (
                Organization $organization,
                User $actor
            ) use (
                $request,
                $organizationId,
                $recipientId,
                $category,
                $description,
                $amountMinor,
                $dueOn
            ) {
                app(AcademyFinancialModuleBoundary::class)
                    ->assertLocked($organizationId);

                abort_if(
                    (int) $actor->id === $recipientId,
                    422,
                    'Self-payment is not supported.'
                );

                $this->authorization->eligibleRecipient(
                    $organizationId,
                    $recipientId
                );

                $today = CarbonImmutable::now(
                    $organization->timezone
                )->format('Y-m-d');

                if ($dueOn !== null) {
                    abort_unless(
                        preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $dueOn),
                        422
                    );

                    [$year, $month, $day] = array_map(
                        'intval',
                        explode('-', $dueOn)
                    );

                    abort_unless(
                        checkdate($month, $day, $year)
                        && $dueOn >= $today,
                        422
                    );
                }

                abort_unless(
                    preg_match(
                        '/\A[A-Z]{3}\z/',
                        $organization->currency
                    ),
                    422
                );

                $obligation = new AcademyOutgoingObligation;

                $obligation->forceFill([
                    'organization_id' => $organizationId,
                    'recipient_user_id' => $recipientId,
                    'created_by' => $actor->id,
                    'category' => $category,
                    'description' => $description,
                    'obligation_number' => 'OUT-'.Str::upper(
                        (string) Str::ulid()
                    ),
                    'currency' => $organization->currency,
                    'total_minor' => $amountMinor,
                    'issued_on' => $today,
                    'due_on' => $dueOn,
                    'status' => 'issued',
                ])->save();

                $this->audit->record(
                    module: 'outgoing_payments',
                    action: 'obligation_created',
                    actor: $actor,
                    subject: $obligation,
                    newValues: [
                        'obligation_id' => $obligation->id,
                        'recipient_user_id' => $recipientId,
                        'category' => $category,
                        'currency' => $organization->currency,
                        'total_minor' => $amountMinor,
                        'status' => 'issued',
                    ],
                    request: $request,
                    organizationId: $organizationId
                );

                return (int) $obligation->id;
            }
        );
    }

    public function outstanding(
        Request $request,
        int $organizationId,
        int $obligationId
    ): array {
        [$actor, $currentOrganization, $role] =
            $this->authorization->context($request);

        abort_unless(
            $currentOrganization === $organizationId,
            403
        );

        $query = AcademyOutgoingObligation::query()
            ->where('organization_id', $organizationId)
            ->whereKey($obligationId);

        if ($role !== 'owner') {
            $query->where('recipient_user_id', $actor->id);
        }

        $obligation = $query->firstOrFail();

        $confirmed = (int) DB::table('academy_outgoing_payments as payments')
            ->join(
                'academy_outgoing_submissions as submissions',
                function ($join) {
                    $join->on(
                        'submissions.id',
                        '=',
                        'payments.submission_id'
                    )->on(
                        'submissions.organization_id',
                        '=',
                        'payments.organization_id'
                    )->on(
                        'submissions.obligation_id',
                        '=',
                        'payments.obligation_id'
                    );
                }
            )
            ->where('payments.organization_id', $organizationId)
            ->where('payments.obligation_id', $obligationId)
            ->where('payments.currency', $obligation->currency)
            ->where('submissions.currency', $obligation->currency)
            ->where('submissions.status', 'confirmed')
            ->where(
                'submissions.recipient_user_id',
                $obligation->recipient_user_id
            )
            ->whereColumn(
                'payments.confirmed_by',
                'submissions.recipient_user_id'
            )
            ->whereColumn(
                'submissions.payer_user_id',
                '!=',
                'submissions.recipient_user_id'
            )
            ->sum('payments.amount_minor');

        abort_if(
            $confirmed > $obligation->total_minor,
            409,
            'Outgoing ledger requires reconciliation.'
        );

        return [
            'obligation_id' => (int) $obligation->id,
            'currency' => $obligation->currency,
            'total_minor' => (int) $obligation->total_minor,
            'confirmed_minor' => $confirmed,
            'outstanding_minor' => (
                (int) $obligation->total_minor - $confirmed
            ),
            'status' => $obligation->status,
        ];
    }
}
