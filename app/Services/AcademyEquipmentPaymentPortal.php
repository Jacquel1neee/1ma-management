<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AcademyEquipmentPaymentPortal
{
    public function __construct(
        private AcademyEquipmentPreorderService $orders,
        private AcademyPaymentPayerAuthorization $payers,
        private AcademyPaymentSubmissionService $submissions,
        private OrganizationAuthorization $permissions
    ) {}

    public function state(
        Request $request,
        int $org,
        int $orderId
    ): array {
        abort_unless(
            config('equipment.finance_enabled', false)
            && config('equipment.store_enabled', false)
            && config('equipment.preorders_enabled', false)
            && config('organization.authorization_enabled', false),
            404
        );

        $detail = $this->orders->detail(
            $request,
            $org,
            $orderId
        );

        $order = $detail['order'];
        $actor = $request->user()->fresh();

        abort_unless(
            $actor
            && $actor->is_active
            && ! $actor->isDeveloper()
            && ! $actor->must_change_password
            && (int) $actor->id === (int) $order->ordered_by
            && $request->attributes->get('organization_id') === $org
            && $request->attributes->get('active_role') === 'parent',
            403
        );

        $base = [
            'invoice_number' => null,
            'remaining' => (int) $order->total_minor,
            'received' => 0,
            'authorization_id' => null,
            'status' => 'awaiting_invoice',
            'total' => (int) $order->total_minor,
        ];

        if ($order->status === 'cancelled') {
            return array_replace($base, ['status' => 'cancelled']);
        }

        if (! $order->invoice_id) {
            return $base;
        }

        if (! $this->permissions->allows(
            $actor,
            $request->session(),
            'payments.submit'
        )) {
            return array_replace($base, ['status' => 'unavailable']);
        }

        $invoice = DB::table('academy_invoices')
            ->where('organization_id', $org)
            ->where('id', $order->invoice_id)
            ->where('student_id', $order->student_id)
            ->where('billing_key', 'equipment:'.$order->id)
            ->where('currency', 'MYR')
            ->where('total_minor', $order->total_minor)
            ->first();

        abort_unless($invoice, 409);

        $lines = DB::table('academy_invoice_items')
            ->where('organization_id', $org)
            ->where('invoice_id', $invoice->id)
            ->get();

        abort_unless(
            $lines->count() === 1
            && $lines->first()->item_type === 'equipment_preorder'
            && (int) $lines->first()->amount_minor
                === (int) $order->total_minor,
            409
        );

        $bill = (object) [
            'invoice_id' => $invoice->id,
            'invoice_status' => $invoice->status,
            'fee_minor' => $order->total_minor,
        ];

        $result = $this->paymentState(
            $org,
            $actor,
            $bill
        );

        $result['invoice_number'] = $invoice->invoice_number;
        $result['total'] = (int) $order->total_minor;

        $result['received'] =
            (int) $order->total_minor - (int) $result['remaining'];

        if (
            $order->status !== 'pending_payment'
            && $result['status'] !== 'paid'
        ) {
            $result['authorization_id'] = null;
            $result['status'] = 'unavailable';
        }

        return $result;
    }

    private function paymentState(
        int $org,
        User $actor,
        object $bill
    ): array {

        $invoice = (int) $bill->invoice_id;

        $received = (int) DB::table('academy_payment_allocations as a')
            ->join('academy_payments as p', 'p.id', '=', 'a.payment_id')
            ->join('academy_payment_submissions as s', 's.id', '=', 'p.submission_id')
            ->where('a.organization_id', $org)
            ->where('p.organization_id', $org)
            ->where('s.organization_id', $org)
            ->where('a.invoice_id', $invoice)
            ->where('s.invoice_id', $invoice)
            ->where('s.status', 'confirmed')
            ->where('s.submitted_by', $actor->id)
            ->where('s.currency', 'MYR')
            ->where('p.currency', 'MYR')
            ->whereNotNull('s.reviewed_at_utc')
            ->whereColumn('s.reviewed_by', 'p.confirmed_by')
            ->whereColumn('s.recipient_user_id', 'p.confirmed_by')
            ->whereColumn('s.actual_received_minor', 'p.amount_minor')
            ->whereColumn('a.amount_minor', 'p.amount_minor')
            ->whereColumn('s.submitted_by', '<>', 's.recipient_user_id')
            ->whereExists(function ($query) use ($org) {
                $query->selectRaw('1')
                    ->from('academy_payment_receipt_events as e')
                    ->where('e.organization_id', $org)
                    ->whereColumn('e.submission_id', 's.id')
                    ->whereColumn('e.actor_id', 'p.confirmed_by')
                    ->where('e.event_type', 'receipt_confirmed')
                    ->where('e.new_status', 'confirmed')
                    ->whereColumn('e.actual_received_minor', 'p.amount_minor');
            })
            ->sum('a.amount_minor');

        $fee = (int) $bill->fee_minor;

        abort_unless(
            $fee > 0
            && $received >= 0
            && $received <= $fee,
            409
        );

        $data = [
            'remaining' => max(0, $fee - $received),
            'authorization_id' => null,
            'status' => 'unavailable',
        ];

        if ($bill->invoice_status === 'paid') {
            if ($received === $fee) {
                $data['status'] = 'paid';
            }

            return $data;
        }

        if (
            ! in_array($bill->invoice_status, ['issued', 'partial'], true)
            || $data['remaining'] <= 0
        ) {
            return $data;
        }

        $pending = DB::table('academy_payment_submissions')
            ->where('organization_id', $org)
            ->where('invoice_id', $invoice)
            ->where('status', 'pending')
            ->exists();

        if ($pending) {
            $data['status'] = 'pending';

            return $data;
        }

        $latest = DB::table('academy_payment_submissions')
            ->where('organization_id', $org)
            ->where('invoice_id', $invoice)
            ->where('submitted_by', $actor->id)
            ->orderByDesc('id')
            ->first();

        if ($latest && $latest->status === 'disputed') {
            $data['status'] = 'disputed';

            return $data;
        }

        $grant = DB::table('academy_payment_authorizations as a')
            ->join(
                'receiving_bank_accounts as b',
                'b.id',
                '=',
                'a.receiving_bank_account_id'
            )
            ->where('a.organization_id', $org)
            ->where('b.organization_id', $org)
            ->where('a.invoice_id', $invoice)
            ->where('a.payer_user_id', $actor->id)
            ->where('a.is_active', true)
            ->whereNull('a.revoked_at_utc')
            ->where('a.expires_at_utc', '>', now('UTC'))
            ->where('b.is_active', true)
            ->whereNull('b.recipient_user_id')
            ->orderByDesc('a.id')
            ->value('a.id');

        if (! $grant) {
            $data['status'] = 'awaiting_authorization';

            return $data;
        }

        try {
            $resolved = $this->payers->resolve(
                $org,
                (int) $grant,
                $actor
            );

            if ((int) $resolved->invoice_id !== $invoice) {
                return $data;
            }
        } catch (HttpExceptionInterface $exception) {
            if (! in_array($exception->getStatusCode(), [403, 404, 409], true)) {
                throw $exception;
            }

            return $data;
        } catch (\DomainException $exception) {
            return $data;
        }

        $data['authorization_id'] = (int) $grant;
        $data['status'] = $received > 0 ? 'partial' : 'unpaid';

        return $data;
    }

    public function submit(
        Request $request,
        int $org,
        int $orderId,
        int $authorizationId,
        string $amount,
        string $date,
        string $reference,
        UploadedFile $proof
    ): int {
        $state = $this->state($request, $org, $orderId);

        abort_unless(
            $state['authorization_id'] !== null
            && (int) $state['authorization_id'] === $authorizationId
            && in_array($state['status'], ['unpaid', 'partial'], true),
            403
        );

        if (! preg_match(
            '/\A[0-9]{1,6}(?:\.[0-9]{1,2})?\z/',
            $amount
        )) {
            throw ValidationException::withMessages([
                'amount' => 'Enter a valid MYR amount.',
            ]);
        }

        $parts = explode('.', $amount, 2);

        $minor = (int) $parts[0] * 100
            + (int) str_pad($parts[1] ?? '', 2, '0');

        if ($minor < 1 || $minor > $state['remaining']) {
            throw ValidationException::withMessages([
                'amount' => 'Check the outstanding balance.',
            ]);
        }

        try {
            return $this->submissions->submit(
                $request,
                $org,
                $authorizationId,
                $minor,
                $date,
                $reference,
                $proof
            );
        } catch (\DomainException|\InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'payment' => $exception->getMessage(),
            ]);
        }
    }
}
