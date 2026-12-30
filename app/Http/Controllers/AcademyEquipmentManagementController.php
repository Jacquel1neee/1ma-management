<?php

namespace App\Http\Controllers;

use App\Services\AcademyEquipmentAuthorization;
use App\Services\AcademyEquipmentFinance;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class AcademyEquipmentManagementController extends Controller
{
    public function __construct(
        private AcademyEquipmentAuthorization $access,
        private AcademyEquipmentFinance $finance
    ) {}

    private function context(Request $request): int
    {
        abort_unless(
            config('equipment.management_enabled', false)
            && config('equipment.preorders_enabled', false)
            && config('equipment.finance_enabled', false)
            && config('organization.authorization_enabled', false),
            404
        );

        $org = $request->attributes->get('organization_id');

        abort_unless(is_int($org) && $org > 0, 403);

        $this->access->authorize(
            $request,
            $org,
            'store.manage-orders',
            true
        );

        foreach ([
            'academy_equipment_preorders',
            'academy_equipment_preorder_items',
            'academy_invoices',
            'academy_payment_submissions',
            'academy_payment_allocations',
            'academy_payment_receipt_events',
            'academy_payment_authorizations',
            'academy_notifications',
        ] as $table) {
            abort_unless(Schema::hasTable($table), 503);
        }

        return $org;
    }

    private function submittedOrganization(
        Request $request
    ): int {
        $org = $this->context($request);

        $data = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
        ]);

        abort_unless((int) $data['organization_id'] === $org, 403);

        return $org;
    }

    public function index(Request $request): View
    {
        $org = $this->context($request);

        $states = [
            'pending_payment' => 'Awaiting payment',
            'paid' => 'To purchase',
            'ordered' => 'Ordered',
            'ready_for_collection' => 'Ready for collection',
            'collected' => 'Collected',
            'cancelled' => 'Cancelled',
        ];

        $filter = $request->query('status', 'all');

        abort_unless(
            is_string($filter)
            && ($filter === 'all' || isset($states[$filter])),
            422
        );

        $metrics = DB::table('academy_equipment_preorders')
            ->where('organization_id', $org)
            ->selectRaw('status, COUNT(*) AS quantity')
            ->groupBy('status')
            ->pluck('quantity', 'status')
            ->all();

        $orders = DB::table('academy_equipment_preorders as o')
            ->join('students as s', function ($join) {
                $join->on('s.id', '=', 'o.student_id')
                    ->on('s.organization_id', '=', 'o.organization_id');
            })
            ->leftJoin('academy_invoices as i', function ($join) {
                $join->on('i.id', '=', 'o.invoice_id')
                    ->on('i.organization_id', '=', 'o.organization_id')
                    ->on('i.student_id', '=', 'o.student_id');
            })
            ->where('o.organization_id', $org)
            ->when(
                $filter !== 'all',
                fn ($q) => $q->where('o.status', $filter)
            )
            ->select([
                'o.id',
                'o.reference',
                'o.status',
                'o.total_minor',
                'o.total_quantity',
                'o.currency',
                'o.invoice_id',
                'o.ordered_at_utc',
                's.name as student_name',
                's.student_code',
                'i.invoice_number',
                'i.status as invoice_status',
            ])
            ->orderByDesc('o.id')
            ->paginate(15)
            ->withQueryString();

        $ids = $orders->getCollection()->pluck('id')->all();

        $items = DB::table('academy_equipment_preorder_items')
            ->where('organization_id', $org)
            ->whereIn('preorder_id', $ids)
            ->select([
                'preorder_id',
                'product_name',
                'variant_name',
                'sku',
                'size',
                'color',
                'quantity',
                'unit_price_minor',
                'line_total_minor',
            ])
            ->orderBy('id')
            ->get()
            ->groupBy('preorder_id');

        $invoiceIds = $orders->getCollection()
            ->pluck('invoice_id')
            ->filter()
            ->values()
            ->all();

        $pending = DB::table('academy_payment_submissions')
            ->where('organization_id', $org)
            ->whereIn('invoice_id', $invoiceIds)
            ->where('status', 'pending')
            ->select('invoice_id')
            ->distinct()
            ->pluck('invoice_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $summary = $this->finance->purchaseSummary(
            $request,
            $org
        );

        return view('academy.equipment.management', [
            'equipmentOrganizationId' => $org,
            'equipmentOrders' => $orders,
            'equipmentItems' => $items,
            'equipmentMetrics' => $metrics,
            'equipmentSummary' => $summary,
            'equipmentStates' => $states,
            'equipmentFilter' => $filter,
            'pendingEquipmentInvoices' => $pending,
        ]);
    }

    public function issue(
        Request $request,
        int $order
    ): RedirectResponse {
        $org = $this->submittedOrganization($request);

        $request->validate([
            'amount' => ['prohibited'],
            'total_minor' => ['prohibited'],
            'student_id' => ['prohibited'],
            'payer_id' => ['prohibited'],
            'invoice_id' => ['prohibited'],
        ]);

        try {
            $this->finance->issue($request, $org, $order);
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() !== 409) {
                throw $e;
            }

            return back()->withErrors([
                'equipment' => 'Unable to issue this invoice. Check the order and active membership.',
            ]);
        }

        return redirect()
            ->route('academy.equipment.index')
            ->with('equipment_success', 'Equipment invoice is available.');
    }

    public function advance(
        Request $request,
        int $order
    ): RedirectResponse {
        $org = $this->submittedOrganization($request);

        $data = $request->validate([
            'target' => [
                'required',
                'string',
                'in:ordered,ready_for_collection,collected',
            ],
            'confirmation' => ['accepted'],
            'amount' => ['prohibited'],
            'total_minor' => ['prohibited'],
            'invoice_id' => ['prohibited'],
            'payment_status' => ['prohibited'],
        ]);

        $this->finance->advance(
            $request,
            $org,
            $order,
            $data['target']
        );

        return redirect()
            ->route('academy.equipment.index')
            ->with('equipment_success', 'Equipment order updated.');
    }
}
