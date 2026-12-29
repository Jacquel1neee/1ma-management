<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\ReceivingBankAccount;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AcademyPaymentBankAccessService
{
    public function __construct(
        private AcademyPaymentPayerAuthorization $authorization,
    ) {}

    public function reveal(
        Request $request,
        int $organizationId,
        int $authorizationId,
        string $password
    ): array {
        abort_unless(
            config('organization.authorization_enabled'),
            404
        );

        abort_unless(
            $request === app('request')
            && $request->hasSession()
            && $request->user() instanceof User
            && ! $request->session()->has('1ma.platform_context'),
            403
        );

        abort_unless(
            Schema::hasTable('academy_payment_bank_access_logs'),
            503
        );

        return DB::transaction(function () use (
            $request,
            $organizationId,
            $authorizationId,
            $password
        ) {
            $organization = Organization::query()
                ->whereKey($organizationId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            abort_unless($organization, 403);

            $payer = User::query()
                ->whereKey($request->user()->id)
                ->lockForUpdate()
                ->first();

            abort_unless(
                $payer
                && $payer->is_active
                && ! $payer->must_change_password
                && ! $payer->isDeveloper(),
                403
            );

            if (! Hash::check($password, $payer->password)) {
                throw ValidationException::withMessages([
                    'password' => 'Password confirmation failed.',
                ]);
            }

            $grant = $this->authorization->resolve(
                $organizationId,
                $authorizationId,
                $payer
            );

            $recipient = User::query()
                ->whereKey($grant->recipient_user_id)
                ->where('is_active', true)
                ->where('must_change_password', false)
                ->first();

            abort_unless(
                $recipient
                && ! $recipient->isDeveloper()
                && (int) $recipient->id !== (int) $payer->id,
                403
            );

            $recipientIsOwner = DB::table('organization_memberships as m')
                ->join(
                    'organization_user_roles as ur',
                    'ur.membership_id',
                    '=',
                    'm.id'
                )
                ->join('roles as r', 'r.id', '=', 'ur.role_id')
                ->where('m.organization_id', $organizationId)
                ->where('m.user_id', $recipient->id)
                ->where('m.is_active', true)
                ->where('r.name', 'owner')
                ->where('r.guard_name', 'web')
                ->exists();

            abort_unless($recipientIsOwner, 403);

            $invoice = DB::table('academy_invoices')
                ->where('organization_id', $organizationId)
                ->where('id', $grant->invoice_id)
                ->whereIn('status', ['issued', 'partial'])
                ->lockForUpdate()
                ->first();

            abort_unless($invoice, 403);

            $bank = ReceivingBankAccount::query()
                ->where('organization_id', $organizationId)
                ->whereKey($grant->receiving_bank_account_id)
                ->whereNull('recipient_user_id')
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            abort_unless($bank, 403);

            $pending = DB::table('academy_payment_submissions')
                ->where('organization_id', $organizationId)
                ->where('invoice_id', $invoice->id)
                ->where(function ($query) {
                    $query->where('status', 'pending')
                        ->orWhere(function ($dispute) {
                            $dispute->where('status', 'disputed')
                                ->whereNotExists(function ($replacement) {
                                    $replacement->selectRaw('1')
                                        ->from(
                                            'academy_payment_submissions as replacement'
                                        )->whereColumn(
                                            'replacement.organization_id',
                                            'academy_payment_submissions.organization_id'
                                        )->whereColumn(
                                            'replacement.invoice_id',
                                            'academy_payment_submissions.invoice_id'
                                        )->whereColumn(
                                            'replacement.previous_submission_id',
                                            'academy_payment_submissions.id'
                                        );
                                });
                        });
                })
                ->exists();

            if ($pending) {
                throw ValidationException::withMessages([
                    'payment' => 'A payment is awaiting recipient verification.',
                ]);
            }

            $confirmed = DB::table('academy_payment_allocations as al')
                ->join('academy_payments as p', function ($join) {
                    $join->on('p.id', '=', 'al.payment_id')
                        ->on('p.organization_id', '=', 'al.organization_id');
                })
                ->join('academy_payment_submissions as s', function ($join) {
                    $join->on('s.id', '=', 'p.submission_id')
                        ->on('s.organization_id', '=', 'p.organization_id')
                        ->on('s.invoice_id', '=', 'al.invoice_id');
                })
                ->where('al.organization_id', $organizationId)
                ->where('al.invoice_id', $invoice->id)
                ->where('p.currency', $invoice->currency)
                ->where('s.status', 'confirmed')
                ->sum('al.amount_minor');

            $outstanding = max(
                0,
                (int) $invoice->total_minor - (int) $confirmed
            );

            abort_unless($outstanding > 0, 403);

            $details = [
                'academy_name' => $organization->name,
                'invoice_number' => $invoice->invoice_number,
                'currency' => $invoice->currency,
                'outstanding_minor' => $outstanding,
                'bank_name' => $bank->bank_name,
                'account_holder' => $bank->account_holder,
                'account_number' => $bank->account_number,
            ];

            DB::table('academy_payment_bank_access_logs')->insert([
                'organization_id' => $organizationId,
                'authorization_id' => $authorizationId,
                'actor_id' => $payer->id,
                'receiving_bank_account_id' => $bank->id,
                'accessed_at_utc' => now('UTC'),
            ]);

            return $details;
        }, 1);
    }
}
