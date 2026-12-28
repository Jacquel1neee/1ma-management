<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\ReceivingBankAccount;
use App\Services\AcademyFinanceAuthorization;
use App\Services\AcademyPaymentPayerAuthorization;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class AcademyPaymentAuthorizationController extends Controller
{
    public function __construct(
        private AcademyFinanceAuthorization $finance,
        private AcademyPaymentPayerAuthorization $authorization,
    ) {}

    private function context(Request $request): array
    {
        $context = $this->finance->context($request);

        abort_unless(
            Schema::hasTable('academy_payment_authorizations')
            && Schema::hasTable('receiving_bank_accounts'),
            503
        );

        return $context;
    }

    public function index(Request $request)
    {
        [$actor, $organizationId] = $this->context($request);

        $organization = Organization::query()
            ->findOrFail($organizationId);

        $invoices = DB::table('academy_invoices as i')
            ->join('students as s', function ($join) {
                $join->on('s.id', '=', 'i.student_id')
                    ->on(
                        's.organization_id',
                        '=',
                        'i.organization_id'
                    );
            })
            ->where('i.organization_id', $organizationId)
            ->whereIn('i.status', ['issued', 'partial'])
            ->select([
                'i.id',
                'i.invoice_number',
                'i.total_minor',
                'i.currency',
                's.name as student_name',
                's.student_code',
            ])
            ->orderByDesc('i.id')
            ->paginate(25, ['*'], 'invoice_page')
            ->withQueryString();

        $banks = ReceivingBankAccount::query()
            ->where('organization_id', $organizationId)
            ->whereNull('recipient_user_id')
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get([
                'id',
                'bank_name',
                'account_last_four',
                'is_default',
            ]);

        $grants = DB::table('academy_payment_authorizations as a')
            ->join('academy_invoices as i', function ($join) {
                $join->on('i.id', '=', 'a.invoice_id')
                    ->on(
                        'i.organization_id',
                        '=',
                        'a.organization_id'
                    );
            })
            ->where('a.organization_id', $organizationId)
            ->select([
                'a.id',
                'a.invoice_id',
                'a.payer_user_id',
                'a.recipient_user_id',
                'a.receiving_bank_account_id',
                'a.granted_by',
                'a.is_active',
                'a.expires_at_utc',
                'a.revoked_at_utc',
                'i.invoice_number',
                'i.status as invoice_status',
            ])
            ->orderByDesc('a.id')
            ->paginate(25, ['*'], 'grant_page')
            ->withQueryString();

        return response()
            ->view('academy.payment-authorizations', [
                'organization' => $organization,
                'invoices' => $invoices,
                'banks' => $banks,
                'grants' => $grants,
                'nowUtc' => now('UTC'),
            ])
            ->header(
                'Cache-Control',
                'private, no-store, max-age=0'
            );
    }

    public function change(Request $request)
    {
        [$actor, $organizationId] = $this->context($request);

        $data = $request->validate([
            'organization_id' => [
                'required', 'integer', 'min:1',
            ],
            'operation' => [
                'required',
                Rule::in(['grant', 'revoke']),
            ],
            'invoice_id' => [
                'exclude_unless:operation,grant',
                'required', 'integer', 'min:1',
            ],
            'payer_id' => [
                'exclude_unless:operation,grant',
                'required', 'integer', 'min:1',
            ],
            'bank_id' => [
                'exclude_unless:operation,grant',
                'required', 'integer', 'min:1',
            ],
            'valid_days' => [
                'exclude_unless:operation,grant',
                'required', 'integer', 'between:1,90',
            ],
            'authorization_id' => [
                'exclude_unless:operation,revoke',
                'required', 'integer', 'min:1',
            ],
            'password' => [
                'required', 'string', 'max:1024',
            ],
        ]);

        abort_unless(
            (int) $data['organization_id'] === $organizationId,
            403
        );

        if (! Hash::check(
            $data['password'],
            $actor->password
        )) {
            throw ValidationException::withMessages([
                'password' => 'Password confirmation failed.',
            ]);
        }

        try {
            if ($data['operation'] === 'grant') {
                $this->authorization->grant(
                    $request,
                    $organizationId,
                    (int) $data['invoice_id'],
                    (int) $data['payer_id'],
                    (int) $data['bank_id'],
                    (int) $data['valid_days']
                );
            } else {
                $this->authorization->revoke(
                    $request,
                    $organizationId,
                    (int) $data['authorization_id']
                );
            }
        } catch (DomainException|InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'authorization' => $e->getMessage(),
            ]);
        }

        return redirect()
            ->route('academy.payments.authorizations.index')
            ->with(
                'authorization_saved',
                $data['operation'] === 'grant'
                    ? 'Payment authorization created.'
                    : 'Payment authorization revoked.'
            );
    }
}
