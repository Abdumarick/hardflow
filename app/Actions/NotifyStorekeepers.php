<?php

namespace App\Actions;

use App\Enums\DefaultRole;
use App\Enums\FulfillmentStatus;
use App\Enums\PermissionName;
use App\Enums\SaleStatus;
use App\Models\Sale;
use App\Notifications\StockActivityNotification;
use App\Services\SewmrSmsService;
use App\Support\PhoneNumber;

use function Illuminate\Support\defer;

class NotifyStorekeepers
{
    public function __construct(private SewmrSmsService $sms) {}

    public function execute(Sale $sale): void
    {
        $branch = $sale->branch;
        $business = $branch->business;
        if (! $branch->is_active || ! $business->is_active || $sale->status === SaleStatus::Cancelled
            || $sale->fulfillment_status === FulfillmentStatus::Released || ! $sale->items()->exists()) {
            return;
        }

        $keepers = $branch->users()
            ->wherePivot('business_id', $business->id)->wherePivot('is_active', true)
            ->where('users.is_active', true)
            ->whereHas('memberships', fn ($query) => $query->where('business_id', $business->id)->where('is_active', true))
            ->whereHas('roles', fn ($query) => $query->where('user_roles.business_id', $business->id)
                ->where('roles.business_id', $business->id)->where('roles.is_active', true)
                ->where('roles.slug', DefaultRole::Storekeeper->value))
            ->get()->filter(fn ($keeper) => $keeper->hasPermissionInBusiness(PermissionName::StockManage, $business));

        $numbers = [];
        foreach ($keepers as $keeper) {
            rescue(fn () => $keeper->notify(new StockActivityNotification($sale, 'incoming')));
            $number = PhoneNumber::normalize($keeper->phone);
            if (! $number || isset($numbers[$number])) {
                continue;
            }
            $numbers[$number] = true;

            // The SMS provider must never hold a sales transaction open or delay its response.
            defer(fn () => $this->sms->sendStockOrder($keeper, $sale->sale_number, $branch->name, $business->locale));
        }
    }
}
