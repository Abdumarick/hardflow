<?php

namespace App\Actions;

use App\Enums\PermissionName;
use App\Models\Business;
use App\Models\Customer;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ResolveSaleCustomerAction
{
    public function __construct(private CreateCustomerAction $createCustomer) {}

    public function execute(User $actor, Business $business, array $data): Customer
    {
        if ($business->id !== app(TenantContext::class)->businessId() || ! $actor->hasPermissionInBusiness(PermissionName::SalesCreate, $business)) {
            throw new AuthorizationException;
        }

        $customers = Customer::query()->where('business_id', $business->id)->where('is_active', true);
        if (filled($data['customer_id'] ?? null)) {
            return $customers->find($data['customer_id'])
                ?? throw ValidationException::withMessages(['customer_id' => 'The selected customer is not available.']);
        }

        $name = trim((string) ($data['walk_in_name'] ?? ''));
        $phone = trim((string) ($data['walk_in_phone'] ?? ''));
        $default = $name === '' || strcasecmp($name, Customer::WALK_IN_NAME) === 0;
        if ($default && $phone !== '') {
            throw ValidationException::withMessages(['walk_in_name' => 'Enter a customer name to save this phone number.']);
        }

        return DB::transaction(function () use ($actor, $business, $customers, $name, $phone, $default) {
            // Serialize first use across tills. Different people can legitimately share a name.
            Business::query()->lockForUpdate()->findOrFail($business->id);
            $customers->lockForUpdate();
            if ($default) {
                return $customers->where('name', Customer::WALK_IN_NAME)
                    ->whereNull('phone')->whereNull('email')->where('is_credit_customer', false)
                    ->first() ?? Customer::query()->create([
                        'business_id' => $business->id, 'name' => Customer::WALK_IN_NAME, 'is_credit_customer' => false,
                    ]);
            }

            $matches = $customers->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->where('phone', $phone === '' ? null : $phone)->limit(2)->get();
            if ($matches->count() > 1) {
                throw ValidationException::withMessages(['walk_in_name' => 'Several customers match. Select the correct registered customer.']);
            }

            return $matches->first() ?? $this->createCustomer->execute($actor, $business, [
                'name' => $name, 'phone' => $phone === '' ? null : $phone,
            ]);
        });
    }
}
