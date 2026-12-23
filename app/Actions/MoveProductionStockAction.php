<?php

namespace App\Actions;

use App\Enums\PermissionName;
use App\Enums\StockMovementType;
use App\Enums\StockStatus;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\ProductionMovement;
use App\Models\ProductionSite;
use App\Models\ProductionStock;
use App\Models\StockBalance;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class MoveProductionStockAction
{
    public function __construct(private TenantContext $tenant, private ApplyStockMovementAction $store) {}

    public function execute(User $actor, array $input): ProductionMovement
    {
        $business = $this->tenant->businessOrFail();
        $branch = $this->tenant->branch();
        $opening = ($input['type'] ?? null) === 'opening';
        $permission = $opening ? PermissionName::InventoryOpening : PermissionName::InventoryAdjustApprove;
        abort_unless($branch && $actor->hasPermissionInBusiness($permission, $business)
            && $actor->hasPermissionInBusiness(PermissionName::InventoryView, $business)
            && ($actor->is_super_admin || $actor->hasActiveBranchAccess($branch)), 403);

        $data = Validator::make($input, [
            'branch_id' => ['required', 'integer', 'in:'.$branch->id],
            'request_id' => ['required', 'uuid'],
            'type' => ['required', 'in:opening,transfer'],
            'product_id' => ['required', 'integer'],
            'from' => $opening ? ['prohibited'] : ['required', 'integer', 'min:0'],
            'to' => ['required', 'integer', $opening ? 'min:1' : 'min:0'],
            'quantity' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:99999999999999.9999'],
            'unit_cost' => $opening ? ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999999.99'] : ['prohibited'],
            'note' => ['nullable', 'string', 'max:255'],
        ])->validate();
        $from = (int) ($data['from'] ?? 0);
        $to = (int) $data['to'];
        if ($from === $to) {
            throw ValidationException::withMessages(['to' => __('production.different')]);
        }

        return DB::transaction(function () use ($actor, $branch, $business, $data, $from, $to, $opening) {
            // The product lock serializes first receipts, including simultaneous transfers to a new site.
            $product = Product::query()->where('business_id', $business->id)->where('is_active', true)
                ->where('is_stock_tracked', true)->where('is_manufactured', true)->lockForUpdate()->find($data['product_id']);
            if (! $product) {
                throw ValidationException::withMessages(['product_id' => __('production.invalid_product')]);
            }
            $ids = array_filter([$from, $to]);
            $sites = ProductionSite::query()->where('branch_id', $branch->id)->where('business_id', $business->id)
                ->where('is_active', true)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($sites->count() !== count($ids)) {
                throw ValidationException::withMessages(['to' => __('production.invalid_site')]);
            }
            if (ProductionMovement::where('request_id', $data['request_id'])->exists()) {
                throw ValidationException::withMessages(['request_id' => __('production.duplicate')]);
            }
            $scope = ['business_id' => $business->id, 'branch_id' => $branch->id, 'product_id' => $product->id];
            $stocks = ProductionStock::where($scope)->whereIn('site_id', $ids)->lockForUpdate()->get()->keyBy('site_id');
            if ($opening && $stocks->has($to)) {
                throw ValidationException::withMessages(['to' => __('production.already_open')]);
            }
            $quantity = (string) $data['quantity'];
            $baseUnit = $product->productUnits()->where('is_base', true)->with('unit')->first()?->unit;
            if (! $baseUnit || ! $baseUnit->is_active) {
                throw ValidationException::withMessages(['product_id' => __('production.invalid_product')]);
            }
            if (! $baseUnit->allows_decimal && bccomp($quantity, bcadd($quantity, '0', 0), 4) !== 0) {
                throw ValidationException::withMessages(['quantity' => __('production.whole')]);
            }
            $quantity = bcadd($quantity, '0', 4);
            if ($opening) {
                $cost = (string) $data['unit_cost'];
            } else {
                $source = $from ? $stocks->get($from) : StockBalance::where($scope)
                    ->where('stock_status', StockStatus::Available->value)->lockForUpdate()->first();
                if (! $source || bccomp($quantity, (string) $source->quantity, 4) > 0) {
                    throw ValidationException::withMessages(['quantity' => __('production.insufficient')]);
                }
                $cost = (string) $source->average_cost;
            }
            $movement = ProductionMovement::create($scope + [
                'request_id' => $data['request_id'], 'type' => $data['type'], 'from_site_id' => $from ?: null,
                'to_site_id' => $to ?: null, 'quantity' => $quantity, 'unit_cost' => $cost,
                'performed_by' => $actor->id, 'note' => $data['note'] ?? null,
            ]);
            if (! $opening) {
                if ($from) {
                    $source->update(['quantity' => bcsub($source->quantity, $quantity, 4)]);
                } else {
                    $this->store->execute($actor, $branch, $product, StockStatus::Available, StockMovementType::TransferOut,
                        '-'.$quantity, 'To '.$sites[$to]->code, $movement, $cost);
                }
            }
            if ($to) {
                ProductionStock::receive($movement);
            } else {
                $receipt = $this->store->execute($actor, $branch, $product, StockStatus::Available, StockMovementType::TransferIn,
                    $quantity, 'From '.$sites[$from]->code, $movement, $cost);
                $target = StockBalance::where($scope)->where('stock_status', StockStatus::Available->value)->lockForUpdate()->firstOrFail();
                $value = bcadd(bcmul($receipt->balance_before, $target->average_cost, 6), bcmul($quantity, $cost, 6), 6);
                $target->average_cost = bcdiv($value, $target->quantity, 2);
                $target->save();
            }
            AuditLog::create([
                'business_id' => $business->id, 'branch_id' => $branch->id, 'user_id' => $actor->id,
                'action' => 'production.'.$data['type'], 'subject_type' => ProductionMovement::class,
                'subject_id' => $movement->id, 'new_values' => $movement->only('product_id', 'quantity', 'from_site_id', 'to_site_id', 'unit_cost'),
            ]);

            return $movement;
        }, 3);
    }
}
