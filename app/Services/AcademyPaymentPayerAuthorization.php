<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\ReceivingBankAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademyPaymentPayerAuthorization
{
    public function __construct(
        private AcademyFinanceAuthorization $authorization,
        private AuditLogService $audit,
    ) {}

    public function grant(
        Request $request,
        int $organizationId,
        int $invoiceId,
        int $payerId,
        int $bankAccountId,
        int $validDays = 30
    ): int {
        return $this->authorization->write(
            $request,
            $organizationId,
            function (
                Organization $organization,
                User $actor
            ) use (
                $request,
                $invoiceId,
                $payerId,
                $bankAccountId,
                $validDays
            ): int {
                $organizationId = (int) $organization->id;

                if (
                    $payerId === (int) $actor->id
                    || $validDays < 1
                    || $validDays > 90
                ) {
                    throw new DomainException(
                        'Invalid payer authorization.'
                    );
                }

                $payer = User::query()
                    ->whereKey($payerId)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first();

                if (
                    ! $payer
                    || $payer->isDeveloper()
                    || $payer->must_change_password
                ) {
                    throw new DomainException(
                        'Payer account is unavailable.'
                    );
                }

                $invoice = DB::table('academy_invoices')
                    ->where('organization_id', $organizationId)
                    ->where('id', $invoiceId)
                    ->whereIn('status', ['issued', 'partial'])
                    ->lockForUpdate()
                    ->first();

                abort_unless($invoice, 404);
                app(AcademyGradingParentPortal::class)->checkInvoice($organizationId, $invoiceId, $payer, false);
                app(AcademyCompetitionParentPortal::class)->checkInvoice($organizationId, $invoiceId, $payer, false);
                app(AcademyCompetitionTeamFinance::class)->checkInvoice($organizationId, $invoiceId, $payer, false);
                app(AcademyEquipmentFinance::class)->checkInvoice($organizationId, $invoiceId, $payer, false);

                $bank = ReceivingBankAccount::query()
                    ->where('organization_id', $organizationId)
                    ->whereKey($bankAccountId)
                    ->whereNull('recipient_user_id')
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->first();

                abort_unless($bank, 404);

                $now = CarbonImmutable::now('UTC');

                $existing = DB::table('academy_payment_authorizations')
                    ->where('organization_id', $organizationId)
                    ->where('invoice_id', $invoiceId)
                    ->where('payer_user_id', $payerId)
                    ->where('is_active', true)
                    ->where('expires_at_utc', '>', $now)
                    ->exists();

                if ($existing) {
                    throw new DomainException(
                        'An active payer authorization already exists.'
                    );
                }

                $id = DB::table('academy_payment_authorizations')
                    ->insertGetId([
                        'organization_id' => $organizationId,
                        'invoice_id' => $invoiceId,
                        'payer_user_id' => $payerId,
                        'recipient_user_id' => $actor->id,
                        'receiving_bank_account_id' => $bank->id,
                        'granted_by' => $actor->id,
                        'is_active' => true,
                        'expires_at_utc' => $now->addDays($validDays),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                $this->audit->record(
                    module: 'payment_receipts',
                    action: 'payer_authorized',
                    actor: $actor,
                    newValues: [
                        'authorization_id' => $id,
                        'invoice_id' => $invoiceId,
                        'payer_user_id' => $payerId,
                        'recipient_user_id' => $actor->id,
                        'is_active' => true,
                    ],
                    request: $request,
                    organizationId: $organizationId
                );

                return (int) $id;
            }
        );
    }

    public function revoke(
        Request $request,
        int $organizationId,
        int $authorizationId
    ): void {
        $this->authorization->write(
            $request,
            $organizationId,
            function (
                Organization $organization,
                User $actor
            ) use ($request, $authorizationId): void {
                $query = DB::table('academy_payment_authorizations')
                    ->where('organization_id', $organization->id)
                    ->where('id', $authorizationId);

                $grant = $query->lockForUpdate()->first();

                abort_unless($grant, 404);

                if (! $grant->is_active) {
                    throw new DomainException(
                        'Authorization has already been revoked.'
                    );
                }

                $query->update([
                    'is_active' => false,
                    'revoked_at_utc' => CarbonImmutable::now('UTC'),
                    'updated_at' => now(),
                ]);

                $this->audit->record(
                    module: 'payment_receipts',
                    action: 'payer_revoked',
                    actor: $actor,
                    oldValues: [
                        'is_active' => true,
                    ],
                    newValues: [
                        'authorization_id' => $authorizationId,
                        'invoice_id' => $grant->invoice_id,
                        'payer_user_id' => $grant->payer_user_id,
                        'is_active' => false,
                    ],
                    request: $request,
                    organizationId: (int) $organization->id
                );
            }
        );
    }

    public function resolve(
        int $organizationId,
        int $authorizationId,
        User $payer
    ): object {
        abort_unless(
            config('organization.authorization_enabled'),
            403
        );

        $fresh = User::query()
            ->whereKey($payer->id)
            ->where('is_active', true)
            ->first();

        abort_unless(
            $fresh
            && ! $fresh->isDeveloper()
            && ! $fresh->must_change_password,
            403
        );

        $grant = DB::table('academy_payment_authorizations')
            ->where('organization_id', $organizationId)
            ->where('id', $authorizationId)
            ->where('payer_user_id', $fresh->id)
            ->where('is_active', true)
            ->whereNull('revoked_at_utc')
            ->where(
                'expires_at_utc',
                '>',
                CarbonImmutable::now('UTC')
            )
            ->lockForUpdate()
            ->first();

        abort_unless(
            $grant
            && (int) $grant->recipient_user_id !== (int) $fresh->id,
            403
        );

        app(AcademyGradingParentPortal::class)->checkInvoice($organizationId, (int) $grant->invoice_id, $fresh, true);
        app(AcademyCompetitionParentPortal::class)->checkInvoice($organizationId, (int) $grant->invoice_id, $fresh, true);
        app(AcademyCompetitionTeamFinance::class)->checkInvoice($organizationId, (int) $grant->invoice_id, $fresh, true);
        app(AcademyEquipmentFinance::class)->checkInvoice($organizationId, (int) $grant->invoice_id, $fresh, true);

        return $grant;
    }
}
