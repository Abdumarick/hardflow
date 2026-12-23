<?php

namespace App\Support;

use App\Models\Business;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProductDeletionStatus
{
    // The reset and the catalogue must protect the same business documents.
    public const PROTECTED = [
        'production_batches',
        'production_movements',
        'sale_items', 'quotation_items', 'purchase_items', 'product_cost_history',
        'supplier_return_items', 'layaway_items', 'project_material_issue_items', 'neighbour_stock_borrows',
    ];

    private const INVENTORY = [
        'stock_balances', 'stock_movements', 'stock_count_items', 'stock_adjustment_items', 'product_branch_settings',
    ];

    /** @return array<int, array{status: string, counts: array<string, int>}> */
    public function forProducts(Business $business, Collection $ids): array
    {
        if ($ids->isEmpty()) {
            return [];
        }

        // One grouped query for the visible page, including history outside the current branch.
        $query = null;
        foreach ([...self::PROTECTED, ...self::INVENTORY] as $table) {
            $counts = DB::table($table)->where('business_id', $business->id)
                ->whereIntegerInRaw('product_id', $ids)->groupBy('product_id')
                ->selectRaw('product_id, ? as record_type, COUNT(*) as records_count', [$table]);
            $query = $query ? $query->unionAll($counts) : $counts;
        }

        $result = [];
        foreach ($ids as $id) {
            $result[$id] = ['status' => 'safe', 'counts' => []];
        }
        foreach ($query->get() as $row) {
            $id = $row->product_id;
            $result[$id]['counts'][$row->record_type] = (int) $row->records_count;
            if (in_array($row->record_type, self::PROTECTED, true)) {
                $result[$id]['status'] = 'protected';
            } elseif ($result[$id]['status'] === 'safe') {
                $result[$id]['status'] = 'reset';
            }
        }

        return $result;
    }
}
