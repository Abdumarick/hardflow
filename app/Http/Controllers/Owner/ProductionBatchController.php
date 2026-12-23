<?php

namespace App\Http\Controllers\Owner;

use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\ProductionMovement;
use App\Models\ProductionSite;
use App\Models\ProductionStock;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProductionBatchController extends Controller
{
    public function __construct(private TenantContext $tenant) {}

    private function scopeFor(Request $request, PermissionName $permission): array
    {
        $business = $this->tenant->businessOrFail();
        $branch = $this->tenant->branch();
        $actor = $request->user();
        abort_unless($branch && $actor->hasPermissionInBusiness(PermissionName::InventoryView, $business)
            && $actor->hasPermissionInBusiness($permission, $business), 403);
        $request->validate(['branch_id' => ['required', 'integer', 'in:'.$branch->id]]);

        return ['business_id' => $business->id, 'branch_id' => $branch->id];
    }

    private function lockSiteAndProduct(array $scope, int $siteId, int $productId): ProductionSite
    {
        $product = Product::where('business_id', $scope['business_id'])->where('is_manufactured', true)
            ->where('is_stock_tracked', true)->where('is_active', true)->lockForUpdate()->find($productId);
        if (! $product || ! $product->productUnits()->where('is_base', true)->whereHas('unit', fn ($q) => $q->where('is_active', true))->exists()) {
            throw ValidationException::withMessages(['product_id' => __('production.invalid_product')]);
        }

        return ProductionSite::where($scope)->where('is_active', true)->lockForUpdate()->find($siteId)
            ?? throw ValidationException::withMessages(['site_id' => __('production.invalid_site')]);
    }

    public function store(Request $request): RedirectResponse
    {
        $scope = $this->scopeFor($request, PermissionName::InventoryReceive);
        $today = CarbonImmutable::today($this->tenant->businessOrFail()->timezone);
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'site_id' => ['required', 'integer'],
            'product_id' => ['required', 'integer'],
            'produced_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString()],
            'produced' => ['required', 'integer', 'between:1,999999999'],
            'damaged' => ['nullable', 'integer', 'min:0', 'lte:produced'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $date = isset($data['produced_on']) ? CarbonImmutable::parse($data['produced_on'], $today->timezone) : $today;
        $actorId = $request->user()->id;
        $batch = DB::transaction(function () use ($scope, $data, $date, $actorId) {
            $site = $this->lockSiteAndProduct($scope, $data['site_id'], $data['product_id']);
            if (ProductionBatch::where('request_id', $data['request_id'])->exists()) {
                throw ValidationException::withMessages(['request_id' => __('production.batch_duplicate')]);
            }
            $batch = ProductionBatch::create($scope + [
                'request_id' => $data['request_id'], 'site_id' => $site->id, 'product_id' => $data['product_id'],
                'produced_on' => $date->toDateString(), 'review_on' => $date->addDays($site->curing_days)->toDateString(),
                'produced' => $data['produced'], 'damaged' => $data['damaged'] ?? 0, 'note' => $data['note'] ?? null,
                'recorded_by' => $actorId,
            ]);
            AuditLog::create($scope + [
                'user_id' => $actorId, 'action' => 'production.batch_recorded', 'subject_type' => ProductionBatch::class,
                'subject_id' => $batch->id, 'new_values' => $batch->only('site_id', 'product_id', 'produced_on', 'review_on', 'produced', 'damaged'),
            ]);

            return $batch;
        }, 3);

        $message = __('production.batch_saved', ['qty' => number_format($batch->produced), 'site' => $batch->site->name]);
        if ($batch->produced > $batch->damaged) {
            $message .= ' '.__('production.batch_due', ['qty' => number_format($batch->produced - $batch->damaged), 'date' => $batch->review_on->format('d M Y')]);
        }

        return to_route('owner.production.index')->with('status', $message);
    }

    public function inspect(Request $request, ProductionBatch $batch): RedirectResponse
    {
        $scope = $this->scopeFor($request, PermissionName::InventoryAdjustApprove);
        abort_unless($batch->business_id === $scope['business_id'] && $batch->branch_id === $scope['branch_id'], 404);
        $today = CarbonImmutable::today($this->tenant->businessOrFail()->timezone)->toDateString();
        $actorId = $request->user()->id;
        $count = $batch->produced - $batch->damaged;
        $data = $request->validate([
            'rejected' => ['required', 'integer', 'min:0', 'max:'.$count],
            'unit_cost' => ['required_unless:rejected,'.$count, 'nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999999.99'],
        ]);
        $accepted = DB::transaction(function () use ($scope, $batch, $today, $actorId, $data) {
            $this->lockSiteAndProduct($scope, $batch->site_id, $batch->product_id);
            $locked = ProductionBatch::where($scope)->lockForUpdate()->findOrFail($batch->id);
            $available = $locked->produced - $locked->damaged;
            if ($locked->reviewed_at || ! $available || $locked->review_on->toDateString() > $today) {
                throw ValidationException::withMessages(['batch' => __('production.not_due')]);
            }

            $accepted = $available - $data['rejected'];
            $movement = null;
            if ($accepted > 0) {
                $movement = ProductionMovement::create($scope + [
                    'request_id' => (string) Str::uuid(), 'type' => 'production', 'product_id' => $locked->product_id,
                    'to_site_id' => $locked->site_id, 'quantity' => $accepted, 'unit_cost' => $data['unit_cost'],
                    'performed_by' => $actorId, 'note' => __('production.batch_number', ['id' => $locked->id]),
                ]);
                ProductionStock::receive($movement);
            }
            $locked->update(['reviewed_at' => now(), 'reviewed_by' => $actorId, 'rejected' => $data['rejected'], 'movement_id' => $movement?->id]);
            AuditLog::create($scope + [
                'user_id' => $actorId, 'action' => 'production.batch_inspected', 'subject_type' => ProductionBatch::class,
                'subject_id' => $locked->id, 'new_values' => ['accepted' => $accepted, 'rejected' => $locked->rejected, 'movement_id' => $movement?->id],
            ]);

            return $accepted;
        }, 3);

        return to_route('owner.production.index')->with('status', __('production.review_saved', ['qty' => number_format($accepted)]));
    }
}
