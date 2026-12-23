<label for="pos-customer" class="block text-xs font-bold text-slate-600">{{ __('sales.registered_customer') }}</label>
<select id="pos-customer" name="customer_id" x-model="customerId" :disabled="savingCustomer"
        @change="chooseCustomer($event.target.value)" class="w-full rounded-lg border-slate-200 text-sm">
    <option value="" x-text="walkInName.trim() || @js(__('sales.walk_in_customer'))">{{ __('sales.walk_in_customer') }}</option>
    <template x-for="customer in customers" :key="customer.id">
        <option :value="customer.id" :selected="String(customer.id) === customerId"
                x-text="customer.name + (customer.phone ? ' · ' + customer.phone : '')"></option>
    </template>
</select>
@if(auth()->user()->hasPermissionInBusiness(\App\Enums\PermissionName::CustomersCreate, $business))
    <div x-show="!customerId" class="space-y-2">
        <div class="grid gap-2 sm:grid-cols-2">
            <div class="relative" @click.outside="customerPickerOpen = false">
                <input name="walk_in_name" x-model="walkInName" :disabled="Boolean(customerId) || savingCustomer"
                       @input="customerPickerOpen = true; customerError = ''" @keydown.escape="customerPickerOpen = false"
                       :required="Boolean(walkInPhone.trim())" maxlength="255" autocomplete="off"
                       aria-label="{{ __('sales.customer_name') }}" placeholder="{{ __('sales.customer_name') }}"
                       class="w-full rounded-lg border-slate-200 text-sm">
                <div x-show="customerPickerOpen && matchingCustomers.length" x-cloak
                     class="absolute z-30 mt-1 max-h-44 w-full overflow-y-auto rounded-lg border bg-white shadow-lg">
                    <template x-for="customer in matchingCustomers" :key="customer.id">
                        <button type="button" @click="chooseCustomer(customer.id)" class="block w-full border-b p-2 text-left text-sm hover:bg-blue-50">
                            <span class="font-bold" x-text="customer.name"></span>
                            <span class="block text-xs text-slate-500" x-text="customer.phone"></span>
                        </button>
                    </template>
                </div>
            </div>
            <input name="walk_in_phone" x-model="walkInPhone" :disabled="Boolean(customerId) || savingCustomer"
                   @input="customerError = ''" type="tel" maxlength="30" autocomplete="off"
                   aria-label="{{ __('sales.customer_phone_optional') }}" placeholder="{{ __('sales.customer_phone_optional') }}"
                   class="w-full rounded-lg border-slate-200 text-sm">
        </div>
        <div class="flex items-center justify-between gap-2">
            <p class="text-xs text-slate-500">{{ __('sales.save_customer_help') }}</p>
            <button type="button" x-show="walkInName.trim()" :disabled="savingCustomer"
                    @click="saveCustomer($el.form)" class="shrink-0 rounded-lg bg-blue-50 px-3 py-2 text-xs font-bold text-blue-700 disabled:opacity-50">
                {{ __('sales.save_select') }}
            </button>
        </div>
        <p role="alert" x-show="customerError" x-text="customerError" class="text-xs text-rose-700"></p>
    </div>
@endif
