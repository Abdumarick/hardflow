<?php

namespace App\Http\Controllers\Owner;

use App\Actions\MoveProductionStockAction;
use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\ProductionMovement;
use App\Models\ProductionSite;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProductionController extends Controller
{
    private function staff(Branch $branch)
    {
        return $branch->users()->wherePivot('is_active', true)->wherePivot('business_id', $branch->business_id)
            ->where('users.is_active', true)->whereHas('memberships', fn ($query) => $query
            ->where('business_id', $branch->business_id)->where('is_active', true)->whereNull('disabled_at'));
    }

    public function index(Request $request, TenantContext $tenant): View
    {
        $business = $tenant->businessOrFail();
        $branch = $tenant->branch();
        $can = fn (PermissionName $permission) => $request->user()->hasPermissionInBusiness($permission, $business);
        abort_unless($branch && $can(PermissionName::InventoryView), 403);

        $sites = $branch->productionSites()->where('business_id', $business->id)->with('supervisor:id,name')
            ->orderByDesc('is_active')->orderBy('name')->get();
        $activeSites = $sites->where('is_active', true);
        $products = Product::where('business_id', $business->id)->where('is_active', true)
            ->where('is_manufactured', true)->where('is_stock_tracked', true)
            ->with([
                'productUnits' => fn ($q) => $q->where('is_base', true)->with('unit'),
                'productionStocks' => fn ($q) => $q->where('branch_id', $branch->id),
                'stockBalances' => fn ($q) => $q->where('branch_id', $branch->id)->where('stock_status', 'available'),
            ])->orderBy('name')->get();
        $history = ProductionMovement::where('business_id', $business->id)->where('branch_id', $branch->id)
            ->with(['origin', 'destination', 'actor:id,name', 'product.productUnits' => fn ($q) => $q->where('is_base', true)->with('unit')])
            ->latest('id')->paginate(15);
        $localDate = now($business->timezone);
        $today = $localDate->toDateString();
        $tomorrow = $localDate->copy()->addDay()->toDateString();
        $batchQuery = ProductionBatch::where('business_id', $business->id)->where('branch_id', $branch->id);
        $lastBatch = (clone $batchQuery)->where('recorded_by', $request->user()->id)->latest('id')->first();
        $todayTotals = (clone $batchQuery)->where('produced_on', '>=', $today)->where('produced_on', '<', $tomorrow)
            ->selectRaw('site_id, product_id, SUM(produced) AS output, SUM(damaged) AS losses')
            ->groupBy('site_id', 'product_id')->get()
            ->mapWithKeys(fn ($row) => [$row->site_id.'-'.$row->product_id => [(int) $row->output, (int) $row->losses]]);
        $pending = (clone $batchQuery)->pending();
        $dueCount = (clone $pending)->where('review_on', '<', $tomorrow)->count();
        $batches = $batchQuery->with(['site', 'product', 'recorder:id,name', 'reviewer:id,name'])
            ->orderByRaw('CASE WHEN reviewed_at IS NULL AND produced > damaged THEN 0 ELSE 1 END')
            ->orderByRaw('CASE WHEN reviewed_at IS NULL AND produced > damaged THEN review_on END')
            ->latest('id')->paginate(10, ['*'], 'batches')->fragment('batches');
        $manage = $can(PermissionName::BranchesUpdate);
        $staff = $manage ? $this->staff($branch)->orderBy('users.name')->get(['users.id', 'users.name']) : collect();
        $blockCategory = Category::where('business_id', $business->id)->whereNull('parent_id')
            ->whereIn(DB::raw('LOWER(name)'), ['blocks (tofali)', 'blocks', 'tofali', 'tofali (blocks)'])->first();

        return view('owner.production.index', compact('business', 'branch', 'sites', 'activeSites', 'products', 'history', 'staff', 'manage') + [
            'canOpen' => $can(PermissionName::InventoryOpening),
            'canRecord' => $can(PermissionName::InventoryReceive),
            'today' => $today, 'todayTotals' => $todayTotals, 'lastBatch' => $lastBatch,
            'batches' => $batches, 'dueCount' => $dueCount, 'pendingCount' => $pending->count(),
            'canTransfer' => $can(PermissionName::InventoryAdjustApprove),
            'canViewCost' => $can(PermissionName::SalesViewProfit),
            'canCreate' => $can(PermissionName::ProductsCreate) && $can(PermissionName::ProductsView),
            'canSetUpBlocks' => $can(PermissionName::ProductsUpdate) && $can(PermissionName::ProductsView),
            'blockCategory' => $blockCategory,
        ]);
    }

    public function saveSite(Request $request, TenantContext $tenant, ?ProductionSite $site = null): RedirectResponse
    {
        $business = $tenant->businessOrFail();
        $branch = $tenant->branch();
        $actor = $request->user();
        abort_unless($branch && $actor->hasPermissionInBusiness(PermissionName::BranchesUpdate, $business)
            && $actor->hasPermissionInBusiness(PermissionName::InventoryView, $business), 403);
        abort_if($site && ($site->branch_id !== $branch->id || $site->business_id !== $business->id), 404);
        $request->merge(['code' => strtoupper($request->string('code')->trim()->toString())]);
        $unique = fn ($column) => Rule::unique('production_sites', $column)->where('branch_id', $branch->id)->ignore($site?->id);
        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'in:'.$branch->id],
            'name' => ['required', 'string', 'max:120', $unique('name')],
            'code' => ['required', 'alpha_dash:ascii', 'max:32', $unique('code')],
            'location' => ['nullable', 'string', 'max:255'],
            'supervisor_id' => ['nullable', 'integer'],
            'curing_days' => ['required', 'integer', 'between:1,365'],
            'is_active' => ['required', 'boolean'],
        ]);
        if (! empty($data['supervisor_id']) && ! $this->staff($branch)->whereKey($data['supervisor_id'])->exists()) {
            throw ValidationException::withMessages(['supervisor_id' => __('production.invalid_staff')]);
        }

        DB::transaction(function () use ($branch, $business, $actor, $site, $data) {
            $record = $site ? $branch->productionSites()->lockForUpdate()->findOrFail($site->id) : new ProductionSite;
            if ($site && ! $data['is_active'] && ($record->stocks()->where('quantity', '>', 0)->exists()
                || ProductionBatch::where('site_id', $record->id)->pending()->exists())) {
                throw ValidationException::withMessages(['is_active' => __('production.move_first')]);
            }
            $old = $record->only(array_keys($data));
            $record->fill($data + ['business_id' => $business->id])->save();
            AuditLog::create([
                'business_id' => $business->id, 'branch_id' => $branch->id, 'user_id' => $actor->id,
                'subject_type' => ProductionSite::class, 'subject_id' => $record->id,
                'action' => $site ? 'production.site_updated' : 'production.site_created',
                'old_values' => $old, 'new_values' => $record->only(array_keys($data)),
            ]);
        });

        return to_route('owner.production.index')->with('status', __('production.site_saved'));
    }

    public function move(Request $request, MoveProductionStockAction $action): RedirectResponse
    {
        $action->execute($request->user(), $request->all());

        return to_route('owner.production.index')->with('status', __('production.stock_saved'));
    }
}
