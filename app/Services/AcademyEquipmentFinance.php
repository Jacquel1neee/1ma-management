<?php

namespace App\Services;

use App\Models\AcademyEquipmentPreorder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AcademyEquipmentFinance
{
    private const TABLE = 'academy_equipment_preorders';

    public function __construct(
        private AcademyFinanceAuthorization $finance,
        private AcademyEquipmentAuthorization $management,
        private AcademyGradingGuardianAccess $guardians,
        private AuditLogService $audit
    ) {}

    private function enabled(): void
    {
        abort_unless(
            config('equipment.finance_enabled', false)
            && config('equipment.preorders_enabled', false)
            && config('organization.authorization_enabled', false),
            404
        );

        abort_unless(
            Schema::hasTable(self::TABLE)
            && Schema::hasTable('academy_equipment_preorder_items')
            && Schema::hasTable('academy_invoices'),
            503
        );
    }

    private function order(int $org, int $id): AcademyEquipmentPreorder
    {
        abort_unless(DB::transactionLevel() > 0, 409);

        return AcademyEquipmentPreorder::forOrganization($org)
            ->whereKey($id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function lines(AcademyEquipmentPreorder $order)
    {
        $items = DB::table('academy_equipment_preorder_items')
            ->where('organization_id', $order->organization_id)
            ->where('preorder_id', $order->id)
            ->orderBy('variant_id')
            ->lockForUpdate()
            ->get();

        abort_unless(
            $items->count() >= 1
            && $items->count() <= 50
            && $order->currency === 'MYR'
            && $order->total_minor > 0
            && $order->total_minor <= 99999999,
            409
        );

        $total = 0;
        $quantity = 0;
        $cart = [];
        $snapshot = [];

        foreach ($items as $line) {
            $qty = (int) $line->quantity;
            $price = (int) $line->unit_price_minor;

            abort_unless(
                $qty >= 1 && $qty <= 999
                && $price > 0 && $price <= 99999999
                && $line->currency === 'MYR'
                && (int) $line->line_total_minor === $qty * $price,
                409
            );

            $cart[] = [
                'variant_id' => (int) $line->variant_id,
                'quantity' => $qty,
            ];

            $snapshot[] = [
                'variant_id' => (int) $line->variant_id,
                'product_name' => $line->product_name,
                'variant_name' => $line->variant_name,
                'sku' => $line->sku,
                'size' => $line->size,
                'color' => $line->color,
                'quantity' => $qty,
                'unit_price_minor' => $price,
                'line_total_minor' => (int) $line->line_total_minor,
                'currency' => 'MYR',
            ];

            $total += $qty * $price;
            $quantity += $qty;
        }

        $priceFingerprint = hash(
            'sha256',
            json_encode($snapshot, JSON_THROW_ON_ERROR)
        );

        $fingerprint = hash(
            'sha256',
            json_encode([
                (int) $order->student_id,
                $cart,
                $total,
                $priceFingerprint,
            ], JSON_THROW_ON_ERROR)
        );

        abort_unless(
            $total === $order->total_minor
            && $quantity === $order->total_quantity
            && hash_equals($order->cart_fingerprint, $fingerprint),
            409
        );

        return $items;
    }

    private function verifyInvoice(
        AcademyEquipmentPreorder $order
    ): object {
        abort_unless($order->invoice_id, 409);

        $this->lines($order);

        $invoice = DB::table('academy_invoices')
            ->where('organization_id', $order->organization_id)
            ->where('id', $order->invoice_id)
            ->where('student_id', $order->student_id)
            ->where('billing_key', 'equipment:'.$order->id)
            ->where('currency', 'MYR')
            ->where('total_minor', $order->total_minor)
            ->lockForUpdate()
            ->first();

        abort_unless($invoice, 409);

        $items = DB::table('academy_invoice_items')
            ->where('organization_id', $order->organization_id)
            ->where('invoice_id', $invoice->id)
            ->lockForUpdate()
            ->get();

        abort_unless(
            $items->count() === 1
            && $items->first()->item_type === 'equipment_preorder'
            && (int) $items->first()->amount_minor === $order->total_minor,
            409
        );

        return $invoice;
    }

    private function guardian(AcademyEquipmentPreorder $order): User
    {
        $payer = User::query()
            ->whereKey($order->ordered_by)
            ->lockForUpdate()
            ->first();

        abort_unless(
            $payer
            && $payer->is_active
            && ! $payer->must_change_password
            && ! $payer->isDeveloper(),
            403
        );

        $this->guardians->requireLinkedStudent(
            $payer,
            $order->organization_id,
            $order->student_id
        );

        return $payer;
    }

    private function notify(
        AcademyEquipmentPreorder $order,
        string $event,
        string $message
    ): void {
        DB::table('academy_notifications')->insert([
            'organization_id' => $order->organization_id,
            'user_id' => $order->ordered_by,
            'event_key' => 'equipment:'.$order->id.':'.$event,
            'module' => 'equipment',
            'event_type' => $event,
            'title' => 'Equipment order',
            'message' => $message,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function record(
        Request $request,
        User $actor,
        AcademyEquipmentPreorder $order,
        string $action,
        ?string $previous = null
    ): void {
        $this->audit->record(
            module: 'equipment_preorder',
            action: $action,
            actor: $actor,
            subject: $order,
            oldValues: $previous === null ? [] : ['status' => $previous],
            newValues: [
                'preorder_id' => $order->id,
                'student_id' => $order->student_id,
                'invoice_id' => $order->invoice_id,
                'total_minor' => $order->total_minor,
                'currency' => $order->currency,
                'status' => $order->status,
            ],
            request: $request,
            organizationId: $order->organization_id
        );
    }

    public function issue(
        Request $request,
        int $org,
        int $orderId
    ): int {
        $this->enabled();

        return $this->finance->write(
            $request,
            $org,
            function ($organization, $actor) use (
                $request,
                $org,
                $orderId
            ) {
                $this->enabled();

                [$authorized] = $this->management->authorize(
                    $request,
                    $org,
                    'store.manage-orders',
                    true
                );

                abort_unless(
                    (int) $authorized->id === (int) $actor->id,
                    403
                );

                $order = $this->order($org, $orderId);

                abort_unless($order->status === 'pending_payment', 409);

                $payer = $this->guardian($order);

                abort_if((int) $actor->id === (int) $payer->id, 403);

                if ($order->invoice_id) {
                    $existing = $this->verifyInvoice($order);
                    abort_unless(
                        in_array($existing->status, ['issued', 'partial'], true),
                        409
                    );

                    return (int) $existing->id;
                }

                $this->lines($order);

                $today = CarbonImmutable::now(
                    $organization->timezone
                )->toDateString();

                $studentId = $order->student_id;
                $amount = $order->total_minor;

                $membership = DB::table('academy_student_memberships')
                    ->where('organization_id', $org)
                    ->where('student_id', $studentId)
                    ->where('currency', 'MYR')
                    ->where('status', 'active')
                    ->where('starts_on', '<=', $today)
                    ->where(fn ($q) => $q
                        ->whereNull('ends_on')
                        ->orWhere('ends_on', '>=', $today))
                    ->lockForUpdate()
                    ->get();

                abort_unless(
                    $membership->count() === 1,
                    409,
                    'A unique active membership is required.'
                );

                $key = 'equipment:'.$order->id;

                abort_if(
                    DB::table('academy_invoices')
                        ->where('organization_id', $org)
                        ->where('billing_key', $key)
                        ->exists(),
                    409
                );

                $base = [
                    'organization_id' => $org,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                $invoiceId = DB::table('academy_invoices')
                    ->insertGetId($base + [
                        'student_id' => $studentId,
                        'membership_id' => $membership->first()->id,
                        'invoice_number' => 'INV-'.Str::ulid(),
                        'billing_key' => $key,
                        'period_start' => $today,
                        'period_end' => $today,
                        'issued_on' => $today,
                        'due_on' => $today,
                        'currency' => 'MYR',
                        'total_minor' => $amount,
                        'status' => 'issued',
                        'created_by' => $actor->id,
                    ]);

                DB::table('academy_invoice_items')->insert(
                    $base + [
                        'invoice_id' => $invoiceId,
                        'item_type' => 'equipment_preorder',
                        'description' => 'Equipment order '.$order->reference,
                        'amount_minor' => $amount,
                    ]
                );

                $order->forceFill([
                    'invoice_id' => $invoiceId,
                ])->saveOrFail();

                $this->verifyInvoice($order);

                $this->record($request, $actor, $order, 'invoice_issued');

                $this->notify(
                    $order,
                    'invoice_issued',
                    'Your equipment invoice is available.'
                );

                return (int) $invoiceId;
            }
        );
    }

    private function linked(
        int $org,
        int $invoiceId
    ): ?AcademyEquipmentPreorder {
        $invoice = DB::table('academy_invoices')
            ->where('organization_id', $org)
            ->where('id', $invoiceId)
            ->first();

        abort_unless($invoice, 403);

        $tagged = str_starts_with(
            strtolower((string) $invoice->billing_key),
            'equipment:'
        );

        $hasItem = DB::table('academy_invoice_items')
            ->where('organization_id', $org)
            ->where('invoice_id', $invoiceId)
            ->where('item_type', 'equipment_preorder')
            ->exists();

        $order = Schema::hasTable(self::TABLE)
            ? AcademyEquipmentPreorder::forOrganization($org)
                ->where('invoice_id', $invoiceId)
                ->lockForUpdate()
                ->first()
            : null;

        if (! $tagged && ! $hasItem && ! $order) {
            return null;
        }

        abort_unless($tagged && $hasItem && $order, 403);

        $this->enabled();

        $this->verifyInvoice($order);

        return $order;
    }

    public function checkInvoice(
        int $org,
        int $invoiceId,
        User $payer,
        bool $useSession
    ): void {
        DB::transaction(function () use (
            $org,
            $invoiceId,
            $payer,
            $useSession
        ) {
            $order = $this->linked($org, $invoiceId);

            if (! $order) {
                return;
            }

            abort_unless(
                config('equipment.store_enabled', false)
                && $order->ordered_by === (int) $payer->id
                && $order->status === 'pending_payment',
                403
            );

            $this->guardian($order);

            if ($useSession) {
                $request = app('request');
                $permissions = app(OrganizationAuthorization::class);

                abort_unless(
                    $request->hasSession()
                    && $request->user()?->getKey() === $payer->getKey()
                    && ! $request->session()->exists(
                        config('platform.session_key')
                    )
                    && $request->attributes->get('organization_id') === $org
                    && $request->attributes->get('active_role') === 'parent'
                    && $permissions->role(
                        $payer,
                        $request->session()
                    ) === 'parent'
                    && $permissions->allows(
                        $payer,
                        $request->session(),
                        'payments.submit'
                    )
                    && $permissions->allows(
                        $payer,
                        $request->session(),
                        'store.purchase'
                    )
                    && $permissions->allows(
                        $payer,
                        $request->session(),
                        'store.view'
                    )
                    && (int) app(OrganizationContext::class)
                        ->resolve($payer, $request->session())
                        ?->organization_id === $org,
                    403
                );
            }
        });
    }

    public function receiptConfirmed(
        Request $request,
        int $org,
        int $invoiceId,
        int $submissionId,
        User $actor
    ): void {
        abort_unless(DB::transactionLevel() > 0, 409);

        $order = $this->linked($org, $invoiceId);

        if (! $order) {
            return;
        }

        [$authorized, $contextOrg] = $this->finance->context($request);

        abort_unless(
            (int) $authorized->id === (int) $actor->id
            && $contextOrg === $org
            && $order->status === 'pending_payment',
            403
        );

        $submission = DB::table('academy_payment_submissions')
            ->where('organization_id', $org)
            ->where('id', $submissionId)
            ->where('invoice_id', $invoiceId)
            ->where('submitted_by', $order->ordered_by)
            ->where('recipient_user_id', $actor->id)
            ->where('reviewed_by', $actor->id)
            ->where('status', 'confirmed')
            ->lockForUpdate()
            ->first();

        abort_unless($submission, 403);

        $invoice = $this->verifyInvoice($order);

        if ($invoice->status === 'partial') {
            return;
        }

        $this->verifyConfirmedReceipts($invoice, $order->ordered_by);

        $order->forceFill(['status' => 'paid'])->saveOrFail();

        $this->record(
            $request,
            $actor,
            $order,
            'payment_cleared',
            'pending_payment'
        );

        $this->notify(
            $order,
            'payment_cleared',
            'Equipment payment confirmed. Your order is ready for purchasing.'
        );
    }

    public function purchaseSummary(
        Request $request,
        int $org
    ): array {
        $this->enabled();

        return $this->management->write(
            $request,
            $org,
            'store.manage-orders',
            true,
            function ($organization, $actor) use ($org) {
                $this->enabled();

                $orders = AcademyEquipmentPreorder::forOrganization($org)
                    ->where('status', 'paid')
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $summary = [];

                foreach ($orders as $order) {
                    $invoice = $this->verifyInvoice($order);

                    $this->verifyConfirmedReceipts(
                        $invoice,
                        $order->ordered_by
                    );

                    foreach ($this->lines($order) as $item) {
                        $key = json_encode([
                            (int) $item->variant_id,
                            $item->product_name,
                            $item->variant_name,
                            $item->sku,
                            $item->size,
                            $item->color,
                        ], JSON_THROW_ON_ERROR);

                        if (! isset($summary[$key])) {
                            $summary[$key] = [
                                'variant_id' => (int) $item->variant_id,
                                'product_name' => $item->product_name,
                                'variant_name' => $item->variant_name,
                                'sku' => $item->sku,
                                'size' => $item->size,
                                'color' => $item->color,
                                'quantity' => 0,
                                'preorder_ids' => [],
                            ];
                        }

                        $summary[$key]['quantity'] += (int) $item->quantity;
                        $summary[$key]['preorder_ids'][] = (int) $order->id;
                    }
                }

                return array_values($summary);
            }
        );
    }

    public function advance(
        Request $request,
        int $org,
        int $orderId,
        string $target
    ): AcademyEquipmentPreorder {
        $this->enabled();

        return $this->management->write(
            $request,
            $org,
            'store.manage-orders',
            true,
            function ($organization, $actor) use (
                $request,
                $org,
                $orderId,
                $target
            ) {
                $this->enabled();

                $order = $this->order($org, $orderId);

                $next = [
                    'paid' => 'ordered',
                    'ordered' => 'ready_for_collection',
                    'ready_for_collection' => 'collected',
                ];

                abort_unless(
                    isset($next[$order->status])
                    && $next[$order->status] === $target,
                    409
                );

                $invoice = $this->verifyInvoice($order);

                $this->verifyConfirmedReceipts(
                    $invoice,
                    $order->ordered_by
                );

                $previous = $order->status;

                $order->forceFill(['status' => $target])->saveOrFail();

                $this->record(
                    $request,
                    $actor,
                    $order,
                    $target,
                    $previous
                );

                $this->notify(
                    $order,
                    $target,
                    match ($target) {
                        'ordered' => 'Your equipment has been ordered.',
                        'ready_for_collection' => 'Your equipment is ready for collection.',
                        'collected' => 'Your equipment collection has been recorded.',
                    }
                );

                return $order;
            }
        );
    }

    private function verifyConfirmedReceipts(object $i, int $payerId): void
    {

        abort_unless($i->status === 'paid', 409);
        $rows = DB::table('academy_payment_allocations')->where('organization_id', $i->organization_id)
            ->where('invoice_id', $i->id)->lockForUpdate()->get();
        $total = 0;
        $seen = [];
        foreach ($rows as $row) {
            $p = DB::table('academy_payments')->where('organization_id', $i->organization_id)
                ->where('id', $row->payment_id)->where('currency', $i->currency)->lockForUpdate()->first();
            abort_unless($p && (int) $p->amount_minor > 0 && (int) $row->amount_minor === (int) $p->amount_minor
                && ! isset($seen[$p->submission_id]) && trim((string) $p->bank_reference) !== '', 409);
            $seen[$p->submission_id] = true;
            $s = DB::table('academy_payment_submissions')->where('organization_id', $i->organization_id)
                ->where('id', $p->submission_id)->where('invoice_id', $i->id)->where('status', 'confirmed')
                ->where('currency', $i->currency)->where('actual_received_minor', $p->amount_minor)
                ->where('recipient_user_id', $p->confirmed_by)->where('reviewed_by', $p->confirmed_by)
                ->where('submitted_by', $payerId)->whereColumn('submitted_by', '<>', 'recipient_user_id')->lockForUpdate()->first();
            abort_unless($s && $s->reviewed_at_utc && DB::table('academy_payment_receipt_events')
                ->where('organization_id', $i->organization_id)->where('submission_id', $s->id)
                ->where('actor_id', $p->confirmed_by)->where('event_type', 'receipt_confirmed')
                ->where('new_status', 'confirmed')->where('actual_received_minor', $p->amount_minor)->exists(), 409);
            $total += (int) $row->amount_minor;
        }
        abort_unless($total === (int) $i->total_minor, 409, 'Confirmed receipts required.');

    }
}
