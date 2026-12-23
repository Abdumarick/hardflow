<?php

namespace App\Actions;

use App\Enums\FulfillmentStatus;
use App\Enums\PermissionName;
use App\Enums\SaleStatus;
use App\Models\AuditLog;
use App\Models\Sale;
use App\Models\StockCheck;
use App\Models\User;
use App\Notifications\StockActivityNotification;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManageStockOrder
{
    public function __construct(private TenantContext $tenant, private CreateGoodsReleaseAction $create, private ConfirmGoodsReleaseAction $confirm) {}

    public function execute(User $actor, Sale $order, string $operation, int $revision, array $data = []): StockCheck
    {
        $credit = in_array($operation, ['credit', 'revoke'], true);
        $business = $this->tenant->businessOrFail();
        abort_unless($order->business_id === $business->id && $order->branch_id === $this->tenant->branchId()
            && ($actor->is_super_admin || $actor->hasActiveBranchAccess($order->branch_id))
            && $actor->hasPermissionInBusiness($credit ? PermissionName::StockAuthorizeCredit : PermissionName::StockManage, $business), 403);

        return DB::transaction(function () use ($actor, $order, $operation, $revision, $data, $business, $credit) {
            $sale = Sale::lockForUpdate()->findOrFail($order->id);
            $check = $sale->stockCheck()->lockForUpdate()->first() ?? new StockCheck(['sale_id' => $sale->id, 'revision' => 0]);
            $sale->setRelation('stockCheck', $check);
            if ($sale->status === SaleStatus::Cancelled || $sale->fulfillment_status === FulfillmentStatus::Released || $check->revision !== $revision) {
                throw ValidationException::withMessages(['order' => __('stock.stale')]);
            }
            $lines = $check->lines ?? [];
            $before = $check->assigned_to;
            if ($credit) {
                if ($sale->status !== SaleStatus::Confirmed) {
                    throw ValidationException::withMessages(['order' => __('stock.blocked')]);
                }
                $check->credit_by = $operation === 'credit' ? $actor->id : null;
                $check->credit_at = $operation === 'credit' ? now() : null;
            } elseif ($operation === 'claim') {
                if ($before) {
                    throw ValidationException::withMessages(['order' => __('stock.busy')]);
                }
                $check->assigned_to = $actor->id;
            } elseif ($operation === 'handoff') {
                abort_unless($before === $actor->id || $actor->hasPermissionInBusiness(PermissionName::StockAuthorizeCredit, $business), 403);
                $check->assigned_to = null;
            } else {
                abort_unless($before === $actor->id, 403);
                if ($operation === 'save') {
                    $lines = $this->checkedLines($sale, $data['lines']);
                    $short = fn ($rows) => collect($rows)->filter(fn ($row) => $row['short'])->keys();
                    if ($short($lines)->diff($short($check->lines))->isNotEmpty() && $sale->created_by !== $actor->id) {
                        User::find($sale->created_by)?->notify(new StockActivityNotification($sale, 'short'));
                    }
                } elseif ($operation === 'release') {
                    $this->release($actor, $sale, $lines);
                    $lines = [];
                    $check->assigned_to = null;
                } elseif ($operation === 'void-draft') {
                    $draft = $sale->releases()->where('status', 'draft')->where('public_id', $data['draft'])->lockForUpdate()->firstOrFail();
                    $draft->update(['status' => 'cancelled']);
                } else {
                    abort(404);
                }
            }
            $check->lines = $lines;
            $check->revision++;
            $check->save();
            if ($operation !== 'save' || collect($lines)->contains('short', true)) {
                AuditLog::create(['business_id' => $sale->business_id, 'branch_id' => $sale->branch_id, 'user_id' => $actor->id,
                    'subject_type' => Sale::class, 'subject_id' => $sale->id, 'action' => 'stock.'.$operation,
                    'new_values' => ['assigned_to' => $check->assigned_to, 'previous_keeper' => $before, 'revision' => $check->revision, 'draft' => $data['draft'] ?? null, 'lines' => $lines]]);
            }

            return $check;
        }, 3);
    }

    private function checkedLines(Sale $sale, array $submitted): array
    {
        $items = $sale->items()->get()->keyBy('id');
        $lines = [];
        foreach ($submitted as $row) {
            $item = $items->get($row['id']);
            $remaining = $item ? bcsub($item->quantity, $item->released_quantity, 4) : '0';
            if (! $item || bccomp($row['qty'], $remaining, 4) > 0) {
                throw ValidationException::withMessages(['lines' => __('stock.invalid_qty')]);
            }
            $lines[$item->id] = [
                'qty' => bcadd($row['qty'], '0', 4),
                'short' => $row['short'] && bccomp($row['qty'], $remaining, 4) < 0,
            ];
        }

        return $lines;
    }

    private function release(User $actor, Sale $sale, array $lines): void
    {
        if (! $sale->clearedForRelease()) {
            throw ValidationException::withMessages(['order' => __('stock.blocked')]);
        }
        $items = [];
        foreach ($lines as $id => $row) {
            if (bccomp($row['qty'], '0', 4) > 0) {
                $items[] = ['sale_item_id' => $id, 'quantity' => $row['qty']];
            }
        }
        if (! $items) {
            throw ValidationException::withMessages(['lines' => __('stock.invalid_qty')]);
        }
        $draft = $sale->releases()->where('status', 'draft')->lockForUpdate()->first();
        if ($draft) {
            $expected = $draft->items()->get();
            if ($expected->count() !== count($items) || $expected->contains(fn ($line) => bccomp($line->quantity, $lines[$line->sale_item_id]['qty'] ?? '0', 4) !== 0)) {
                throw ValidationException::withMessages(['order' => __('stock.match_draft')]);
            }
        } else {
            $draft = $this->create->execute($actor,$sale,['items' => $items],true);
        }
        $this->confirm->execute($actor,$draft,true);
    }
}
