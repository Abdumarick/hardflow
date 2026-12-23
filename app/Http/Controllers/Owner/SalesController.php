<?php

namespace App\Http\Controllers\Owner;

use App\Actions\BorrowNeighbourStockAction;
use App\Actions\CancelSaleAction;
use App\Actions\ChangeProductPriceAction;
use App\Actions\CompleteSaleCheckoutAction;
use App\Actions\ConfirmGoodsReleaseAction;
use App\Actions\ConfirmSaleAction;
use App\Actions\ConvertQuotationToSaleAction;
use App\Actions\CreateCustomerAction;
use App\Actions\CreateGoodsReleaseAction;
use App\Actions\CreateQuotationAction;
use App\Actions\CreateSaleAction;
use App\Actions\DecideSaleReturnAction;
use App\Actions\RequestSaleReturnAction;
use App\Actions\ResolveSaleCustomerAction;
use App\Actions\ReturnNeighbourStockAction;
use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\GoodsRelease;
use App\Models\NeighbourStockBorrow;
use App\Models\PaymentAccount;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\StockBalance;
use App\Support\PosCatalogue;
use App\Support\SalePriceFloor;
use App\Support\DocumentPdf;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SalesController extends Controller
{
    public function index(Request $request, TenantContext $tenant, PosCatalogue $catalogue): View
    {
        $business = $tenant->businessOrFail();
        abort_unless($request->user()->hasPermissionInBusiness(PermissionName::SalesView, $business), 403);
        $branch = $tenant->branch();
        abort_if($branch === null, 422, 'Select a branch first.');

        $pos = $catalogue->build($business, $branch, $request->user(), $request->input('mode') === 'quotation');
        $perPage = in_array((int) $request->integer('per_page', 9), [6, 9, 12, 24], true) ? (int) $request->integer('per_page', 9) : 9;
        $saleSearch = trim((string) $request->input('sale_search'));
        $salesFilter = in_array($request->string('sales_filter')->toString(), ['draft', 'pending'], true) ? $request->string('sales_filter')->toString() : null;
        $sales = Sale::query()->where('branch_id', $branch->id)
            ->with(['customer', 'items.product', 'items.productUnit.unit', 'releases.items', 'stockCheck.keeper'])
            ->when($saleSearch !== '', fn ($query) => $query->where(fn ($query) => $query->where('sale_number', 'like', "%{$saleSearch}%")->orWhere('walk_in_name', 'like', "%{$saleSearch}%")->orWhereHas('customer', fn ($customer) => $customer->where('name', 'like', "%{$saleSearch}%"))))
            ->when($salesFilter === 'draft', fn ($query) => $query->where('status', 'draft'))
            ->when($salesFilter === 'pending', fn ($query) => $query->where('status', 'confirmed')->where(fn ($pending) => $pending->whereIn('payment_status', ['unpaid', 'partially_paid'])->orWhereIn('fulfillment_status', ['on_hold', 'partially_released'])))
            ->when($request->filled('sale_status'), fn ($query) => $query->where('status', $request->input('sale_status')))
            ->when($request->filled('fulfillment_status'), fn ($query) => $query->where('fulfillment_status', $request->input('fulfillment_status')))
            ->latest()->paginate($perPage)->withQueryString();

        return view('owner.sales.index', [
            'business' => $business, 'branch' => $branch,
            'salesFilter' => $salesFilter,
            'canOverridePrice' => $request->user()->hasPermissionInBusiness(PermissionName::SalesOverridePrice, $business),
            'customers' => Customer::query()->where('business_id', $business->id)->orderBy('name')->get(),
            ...$pos,
            'sales' => $sales,
            'quotations' => Quotation::query()->where('branch_id', $branch->id)->with(['customer', 'items.product'])->latest()->get(),
            'saleReturns' => SaleReturn::query()->where('branch_id', $branch->id)->with(['sale.customer', 'requester', 'items.saleItem.product'])->latest()->get(),
        ]);
    }

    public function initialPrice(Request $request, Product $product, TenantContext $tenant, ChangeProductPriceAction $action): JsonResponse
    {
        $business = $tenant->businessOrFail();
        $branch = $tenant->branch();
        $actor = $request->user();
        abort_unless($branch && $actor->hasPermissionInBusiness(PermissionName::SalesView, $business)
            && $actor->can('changePrice', $product) && $product->business_id === $business->id, 403);
        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'in:'.$branch->id],
            'product_unit_id' => ['required', 'integer'],
            'price_level_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
        ]);

        return DB::transaction(function () use ($business, $branch, $product, $actor, $action, $data) {
            $product = $business->products()->where('is_active', true)->lockForUpdate()->findOrFail($product->id);
            $unit = $product->productUnits()->where('can_sell', true)->where('is_active', true)
                ->whereHas('unit', fn ($q) => $q->where('is_active', true))->lockForUpdate()->findOrFail($data['product_unit_id']);
            $level = $business->priceLevels()->where('is_active', true)->findOrFail($data['price_level_id']);
            if ($unit->prices()->where('is_active', true)->where('current_slot', true)
                ->whereHas('priceLevel', fn ($q) => $q->where('is_active', true))->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['amount' => __('sales.already_priced')]);
            }
            $cost = StockBalance::where('branch_id', $branch->id)->where('product_id', $product->id)
                ->where('stock_status', 'available')->value('average_cost') ?? '0';
            $minimum = SalePriceFloor::perUnit((string) $cost, (string) $unit->conversion_factor);
            if (SalePriceFloor::enforced($business) && bccomp((string) $data['amount'], $minimum, 2) < 0) {
                throw ValidationException::withMessages(['amount' => __('sales.price_too_low')]);
            }
            $price = $action->execute($actor, $product, $unit, $level, (string) $data['amount'], 'Initial selling price set from POS');

            return response()->json(['level_id' => $level->id, 'level' => $level->name,
                'amount' => (float) $price->amount, 'below_cost' => false]);
        });
    }

    public function storeCustomer(Request $request, TenantContext $tenant, CreateCustomerAction $action): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email'], 'location' => ['nullable', 'string', 'max:2000'], 'is_credit_customer' => ['nullable', 'boolean'], 'credit_limit' => ['nullable', 'numeric', 'min:0']]);
        $action->execute($request->user(), $tenant->businessOrFail(), $data);

        return back()->with('status', 'Customer created.');
    }

    public function selectCustomer(Request $request, TenantContext $tenant, ResolveSaleCustomerAction $action): JsonResponse
    {
        $data = $request->validate([
            'walk_in_name' => ['required', 'string', 'max:255'],
            'walk_in_phone' => ['nullable', 'string', 'max:30'],
        ]);
        $customer = $action->execute($request->user(), $tenant->businessOrFail(), $data);

        return response()->json($customer->only('id', 'name', 'phone'));
    }

    public function storeSale(Request $request, TenantContext $tenant, CreateSaleAction $action): RedirectResponse
    {
        $data = $this->transactionData($request, false);
        $data['branch_id'] = $tenant->branchId();
        $data['sale_date'] = now()->toDateString();
        $sale = $action->execute($request->user(), $tenant->businessOrFail(), $data);

        return redirect()->route('owner.sales.show', $sale)->with('status', 'Sale draft created. Review payment and confirm the sale.');
    }

    public function show(Request $request, Sale $sale, TenantContext $tenant): View
    {
        $business = $tenant->businessOrFail();
        abort_unless($sale->business_id === $business->id && $sale->branch_id === $tenant->branchId() && $request->user()->hasPermissionInBusiness(PermissionName::SalesView, $business), 403);

        $accounts = PaymentAccount::query()->with('method')->where('business_id', $business->id)->where('is_active', true)
            ->where(fn ($query) => $query->where('branch_id', $sale->branch_id)->orWhereNull('branch_id'))
            ->whereHas('method', fn ($query) => $query->where('is_active', true))->orderBy('name')->get();

        return view('owner.sales.show', ['business' => $business, 'branch' => $tenant->branch(), 'sale' => $sale->load(['customer', 'items.product', 'items.productUnit.unit', 'paymentAllocations.payment.account.method', 'releases.items']), 'accounts' => $accounts, 'neighbourBorrows' => NeighbourStockBorrow::query()->where('sale_id', $sale->id)->with('sale')->latest()->get()]);
    }

    public function completeCheckout(Request $request, Sale $sale, CompleteSaleCheckoutAction $action): RedirectResponse
    {
        $data = $request->validate([
            'payment_confirmed' => ['required', 'accepted'],
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.payment_account_id' => ['required', 'integer', 'distinct'],
            'payments.*.amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'payments.*.external_reference' => ['nullable', 'string', 'max:255'],
        ]);
        $action->execute($request->user(), $sale, $data['payments']);

        return redirect()->route('owner.sales.show', $sale)->with('status', 'Sale confirmed and payment recorded. Create a goods release when the items are handed over.');
    }

    public function confirmSale(Request $request, Sale $sale, ConfirmSaleAction $action): RedirectResponse
    {
        $action->execute($request->user(), $sale);

        return back()->with('status', 'Sale confirmed without payment. Stock remains on hold until goods release.');
    }

    public function cancelSale(Request $request, Sale $sale, CancelSaleAction $action): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000']]);
        $action->execute($request->user(), $sale, $data['reason']);

        return back()->with('status', 'Sale cancelled with an audit record.');
    }

    public function requestReturn(Request $request, Sale $sale, RequestSaleReturnAction $action): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:2000'], 'items' => ['required', 'array', 'min:1'], 'items.*.sale_item_id' => ['required', 'integer'], 'items.*.quantity' => ['required', 'numeric', 'gt:0'], 'items.*.stock_status' => ['required', 'in:available,damaged,returned,under_inspection']]);
        $action->execute($request->user(), $sale, $data);

        return back()->with('status', 'Customer return submitted for inspection and approval.');
    }

    public function decideReturn(Request $request, SaleReturn $return, DecideSaleReturnAction $action): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'reason' => ['required', 'string', 'min:10', 'max:2000']]);
        $data['decision'] === 'approve' ? $action->approve($request->user(), $return, $data['reason']) : $action->reject($request->user(), $return, $data['reason']);

        return back()->with('status', 'Customer return decision recorded.');
    }

    public function storeQuotation(Request $request, TenantContext $tenant, CreateQuotationAction $action): RedirectResponse
    {
        $data = $this->transactionData($request, true);
        $data['branch_id'] = $tenant->branchId();
        $data['quotation_date'] = now()->toDateString();
        $action->execute($request->user(), $tenant->businessOrFail(), $data);

        return back()->with('status', 'Quotation document created.');
    }

    public function convert(Request $request, Quotation $quotation, ConvertQuotationToSaleAction $action): RedirectResponse
    {
        $action->execute($request->user(), $quotation);

        return back()->with('status', 'Quotation converted to a sale draft.');
    }

    public function release(Request $request, Sale $sale, CreateGoodsReleaseAction $action): RedirectResponse
    {
        $data = $request->validate(['items' => ['required', 'array', 'min:1'], 'items.*.sale_item_id' => ['required', 'integer'], 'items.*.quantity' => ['required', 'numeric', 'gt:0'], 'notes' => ['nullable', 'string', 'max:2000']]);
        $action->execute($request->user(), $sale, $data);

        return back()->with('status', 'Draft goods release created. Confirm it to reduce stock.');
    }

    public function borrowNeighbourStock(Request $request, Sale $sale, BorrowNeighbourStockAction $action): RedirectResponse
    {
        $data = $request->validate(['sale_item_id' => ['required', 'integer'], 'quantity' => ['required', 'numeric', 'gt:0'], 'neighbour_name' => ['required', 'string', 'max:255'], 'neighbour_phone' => ['nullable', 'string', 'max:50'], 'return_due_date' => ['nullable', 'date'], 'notes' => ['nullable', 'string', 'max:1000']]);
        $action->execute($request->user(), $sale, $data);

        return back()->with('status', 'Neighbour stock recorded. You can now create and confirm the goods release.');
    }

    public function returnNeighbourStock(Request $request, NeighbourStockBorrow $borrow, ReturnNeighbourStockAction $action): RedirectResponse
    {
        $data = $request->validate(['quantity' => ['required', 'numeric', 'gt:0'], 'notes' => ['nullable', 'string', 'max:1000']]);
        $action->execute($request->user(), $borrow, $data);

        return back()->with('status', 'Neighbour stock return recorded and inventory updated.');
    }

    public function confirmRelease(Request $request, GoodsRelease $release, ConfirmGoodsReleaseAction $action): RedirectResponse
    {
        $action->execute($request->user(), $release);

        return back()->with('status', 'Goods released and inventory updated.');
    }

    public function printSale(Request $request, Sale $sale, TenantContext $tenant): View|Response
    {
        abort_unless($sale->business_id === $tenant->businessId() && $request->user()->hasPermissionInBusiness(PermissionName::SalesView, $tenant->businessOrFail()), 403);

        return DocumentPdf::preview(view('owner.sales.print', [
            'document' => $sale->load('customer', 'items.product', 'items.productUnit.unit', 'branch.business'),
            'documentNumber' => $sale->sale_number,
            'documentDate' => $sale->sale_date,
            'kind' => 'Sale',
        ]), $sale->sale_number);
    }

    public function printQuotation(Request $request, Quotation $quotation, TenantContext $tenant): View|Response
    {
        abort_unless(
            $quotation->business_id === $tenant->businessId()
            && $quotation->branch_id === $tenant->branchId()
            && $request->user()->hasPermissionInBusiness(PermissionName::QuotationsView, $tenant->businessOrFail()),
            403,
        );

        return DocumentPdf::preview(view('owner.sales.print', [
            'document' => $quotation->load('customer', 'items.product', 'items.productUnit.unit', 'branch.business'),
            'documentNumber' => $quotation->quotation_number,
            'documentDate' => $quotation->quotation_date,
            'kind' => ucfirst($quotation->document_type),
        ]), $quotation->quotation_number);
    }

    private function transactionData(Request $request, bool $quotation): array
    {
        $rules = ['customer_id' => ['nullable', 'integer'], 'walk_in_name' => ['required_without:customer_id', 'nullable', 'string', 'max:255'], 'walk_in_phone' => ['nullable', 'string', 'max:30'], 'items' => ['required', 'array', 'min:1'], 'items.*.product_unit_id' => ['required', 'integer'], 'items.*.price_level_id' => ['required', 'integer'], 'items.*.quantity' => ['required', 'numeric', 'gt:0'], 'items.*.applied_unit_price' => ['nullable', 'numeric', 'min:0'], 'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'], 'items.*.override_reason' => ['nullable', 'string', 'max:2000']];
        if (! $quotation) {
            $rules['walk_in_name'] = ['nullable', 'string', 'max:255'];
            $rules['items.*.applied_unit_price'] = ['nullable', 'numeric', 'min:0', 'decimal:0,2'];
            $rules['items.*.discount_amount'] = ['nullable', 'numeric', 'min:0', 'decimal:0,2'];
            $rules['due_date'] = ['nullable', 'date', 'after_or_equal:today'];
        }
        if ($quotation) {
            $rules += ['document_type' => ['required', 'in:quotation,proforma'], 'walk_in_location' => ['nullable', 'string'], 'valid_until' => ['nullable', 'date', 'after_or_equal:today']];
        }

        $data = $request->validate($rules);

        if (! empty($data['customer_id'])) {
            $data['walk_in_name'] = null;
            $data['walk_in_phone'] = null;
        }

        return $data;
    }
}
