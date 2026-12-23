<?php

namespace App\Http\Controllers\Owner;

use App\Enums\PaymentRecordStatus;
use App\Enums\PermissionName;
use App\Enums\SaleStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\User;
use App\Support\CollectionChecklist;
use App\Support\DocumentPdf;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class SalePrintController extends Controller
{
    public function __construct(private TenantContext $tenant) {}

    private function context(Request $request, ?Sale $sale = null): array
    {
        $business = $this->tenant->businessOrFail();
        $branch = $this->tenant->branch();
        abort_unless($branch && $request->user()->hasPermissionInBusiness(PermissionName::SalesView, $business), 403);
        abort_if($sale && ($sale->business_id !== $business->id || $sale->branch_id !== $branch->id), 403);
        abort_if($sale?->status === SaleStatus::Cancelled, 409, __('printing.stale'));

        return compact('business', 'branch');
    }

    /** A review can be printed while the POS cart is still being edited. Never save it here. */
    public function cart(Request $request): View|Response
    {
        $context = $this->context($request);
        $business = $context['business'];
        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'in:'.$context['branch']->id],
            'customer_id' => ['nullable', 'integer'], 'walk_in_name' => ['nullable', 'string', 'max:255'],
            'walk_in_phone' => ['nullable', 'string', 'max:30'],
            'partial' => ['sometimes', 'boolean'],
            'review_id' => ['nullable', 'uuid'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.stamp' => ['required_with:review_id', 'string', 'max:150'],
            'items.*.unit' => ['required', 'integer'],
            'items.*.qty' => ['required', 'numeric', 'decimal:0,4', 'gt:0'],
            'items.*.price' => ['required', 'numeric', 'decimal:0,2', 'min:0'],
            'items.*.discount' => ['required', 'numeric', 'decimal:0,2', 'min:0'],
        ]);
        $customer = ! empty($data['customer_id'])
            ? Customer::where('business_id', $business->id)->where('is_active', true)->findOrFail($data['customer_id']) : null;
        $units = ProductUnit::where('business_id', $business->id)->where('can_sell', true)->where('is_active', true)
            ->whereHas('product', fn ($query) => $query->where('business_id', $business->id)->where('is_active', true))
            ->with(['product', 'unit'])->whereIn('id', array_column($data['items'], 'unit'))->get()->keyBy('id');
        $lines = [];
        foreach ($data['items'] as $line) {
            $unit = $units->get($line['unit']);
            abort_unless($unit, 422);
            $total = bcsub(bcmul($line['qty'], $line['price'], 2), $line['discount'], 2);
            abort_if(bccomp($total, '0', 2) < 0, 422);
            $lines[] = [
                'stamp' => $line['stamp'] ?? null,
                'name' => $unit->product->name, 'sku' => $unit->product->sku, 'unit' => $unit->unit->symbol,
                'qty' => $line['qty'], 'price' => $line['price'], 'discount' => $line['discount'], 'total' => $total,
            ];
        }

        $view = view('owner.sales.documents.preview', $context + [
            'kind' => 'order', 'sale' => null, 'lines' => $lines, 'checklist' => null,
            'cart' => $data,
            'partialOrder' => $request->boolean('partial'),
            'reviewId' => $data['review_id'] ?? null,
            'customerName' => $customer?->name ?? $data['walk_in_name'] ?? __('sales.walk_in_customer'),
            'customerPhone' => $customer ? $customer->phone : ($data['walk_in_phone'] ?? null),
            'seller' => $request->user()->name, 'date' => now($business->timezone)->format('d M Y H:i'),
        ]);

        return $request->boolean('download') ? $this->download($request, $view) : $view;
    }

    public function show(Request $request, Sale $sale): View|Response
    {
        $context = $this->context($request, $sale);
        $business = $context['business'];
        $draft = $sale->status === SaleStatus::Draft;
        $kind = $request->query('kind', $draft ? 'order' : 'receipt');
        abort_unless(in_array($kind, $draft ? ['order', 'invoice'] : ['receipt', 'invoice', 'collection', 'copies'], true), 422);
        $sale->load(['customer', 'items.product', 'items.productUnit.unit', 'paymentAllocations.payment.account.method', 'releases.items']);
        $checklist = in_array($kind, ['collection', 'copies'], true)
            ? CollectionChecklist::forSale($sale, $request->string('release')->toString()) : null;
        $allocations = $sale->paymentAllocations->filter(fn ($line) => $line->payment?->status === PaymentRecordStatus::Confirmed);
        $paid = $allocations->reduce(fn ($sum, $line) => bcadd($sum, $line->amount, 2), '0.00');
        $balance = bcsub($sale->total_amount, $paid, 2);
        $lines = $sale->items->map(fn ($line) => [
            'name' => $line->product->name, 'sku' => $line->product->sku, 'unit' => $line->productUnit->unit->symbol,
            'qty' => $line->quantity, 'price' => $line->applied_unit_price, 'discount' => $line->discount_amount, 'total' => $line->line_total,
        ])->all();

        $view = view('owner.sales.documents.preview', $context + compact('sale', 'kind', 'lines', 'allocations', 'paid', 'balance', 'checklist') + [
            'seller' => User::whereKey($sale->created_by)->value('name'),
            'customerName' => $sale->customer?->name ?? $sale->walk_in_name ?? __('sales.walk_in_customer'),
            'customerPhone' => $sale->customer?->phone ?? $sale->walk_in_phone,
            'date' => $sale->sale_date->format('d M Y'),
        ]);

        return $request->isMethod('post') ? $this->download($request, $view) : $view;
    }

    private function download(Request $request, View $view): Response
    {
        $request->validate(['paper' => ['required', 'in:a4,thermal']]);
        $sale = $view->sale;
        $checklist = $view->checklist;
        if ($checklist) {
            // Use the same locked release checks and repeat-copy tracking as printing.
            $reprint = $this->registerCollection($request, $sale);
            $rows = $checklist['rows'];
            $selected = array_flip(array_map('intval', $request->input('items')));
            $checklist['rows'] = array_filter($rows, fn ($row) => isset($selected[$row['id']]));
            $view->with(['checklist' => $checklist, 'reprint' => $reprint,
                'partialOrder' => count($checklist['rows']) < count($rows)]);
        } elseif ($view->kind === 'order') {
            $rows = $view->lines;
            $data = $request->validate([
                'selected' => ['required', 'array', 'min:1'],
                'selected.*' => ['integer', 'distinct', 'min:0', 'max:'.(count($rows) - 1)],
            ]);
            $lines = array_intersect_key($rows, array_flip($data['selected']));
            abort_unless(count($lines) === count($data['selected']), 422);
            $view->with(['lines' => $lines, 'partialOrder' => ! empty($view->partialOrder) || count($lines) < count($rows)]);
        }

        return DocumentPdf::download($view, $view->kind.'-'.($checklist['reference'] ?? $sale?->sale_number ?? 'cart'),
            $request->input('paper') === 'thermal');
    }

    /** Record print requests separately from goods confirmation, including repeat requests on other tills. */
    public function recordPrint(Request $request, Sale $sale): JsonResponse
    {
        $this->context($request, $sale);

        return response()->json(['reprint' => $this->registerCollection($request, $sale)]);
    }

    private function registerCollection(Request $request, Sale $sale): bool
    {
        $data = $request->validate([
            'reference' => ['required', 'string'], 'release' => ['nullable', 'uuid'],
            'completed' => ['required', 'boolean'], 'paper' => ['required', 'in:a4,thermal'],
            'items' => ['required', 'array', 'min:1'], 'items.*' => ['required', 'integer', 'distinct'],
        ]);

        return DB::transaction(function () use ($request, $sale, $data) {
            $locked = Sale::lockForUpdate()->findOrFail($sale->id);
            abort_unless($locked->status === SaleStatus::Confirmed, 409, __('printing.stale'));
            $locked->load(['items.product', 'items.productUnit.unit', 'releases.items']);
            $check = CollectionChecklist::forSale($locked, $data['release'] ?? null);
            abort_if($check['reference'] !== $data['reference'] || $check['completed'] !== (bool) $data['completed']
                || array_diff($data['items'], array_column($check['rows'], 'id')), 409, __('printing.stale'));
            $scope = ['business_id' => $locked->business_id, 'branch_id' => $locked->branch_id,
                'subject_type' => Sale::class, 'subject_id' => $locked->id, 'action' => 'sale.collection_print_requested'];
            $reprint = AuditLog::where($scope)->where('new_values->reference', $check['reference'])->exists();
            AuditLog::create($scope + ['user_id' => $request->user()->id, 'new_values' => $data + ['reprint' => $reprint]]);

            return $reprint;
        });
    }
}
