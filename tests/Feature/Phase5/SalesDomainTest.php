<?php

namespace Tests\Feature\Phase5;

use App\Actions\ChangeProductPriceAction;
use App\Actions\CompleteSaleCheckoutAction;
use App\Actions\ConfirmGoodsReleaseAction;
use App\Actions\ConfirmSaleAction;
use App\Actions\ConvertQuotationToSaleAction;
use App\Actions\CreateBusinessAction;
use App\Actions\CreateCustomerAction;
use App\Actions\CreateGoodsReleaseAction;
use App\Actions\CreateProductAction;
use App\Actions\CreateQuotationAction;
use App\Actions\CreateSaleAction;
use App\Actions\ManageStockOrder;
use App\Actions\RecordOpeningStockAction;
use App\Models\Customer;
use App\Models\PaymentAccount;
use App\Models\PaymentMethod;
use App\Models\StockBalance;
use App\Models\Unit;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SalesDomainTest extends TestCase
{
    use RefreshDatabase;

    public function test_sale_confirmation_does_not_change_stock_and_partial_release_does(): void
    {
        [$business, $owner, $product, $productUnit, $level] = $this->fixture('SALE');
        $sale = $this->sale($business, $owner, $productUnit->id, $level->id, '4', '150');
        app(ConfirmSaleAction::class)->execute($owner, $sale);
        $this->assertSame('10.0000', StockBalance::query()->first()->quantity);
        $this->assertDatabaseCount('stock_movements', 1);

        app(ManageStockOrder::class)->execute($owner, $sale, 'credit', 0);
        $release = app(CreateGoodsReleaseAction::class)->execute($owner, $sale->refresh(), ['items' => [['sale_item_id' => $sale->items()->first()->id, 'quantity' => '2']]]);
        $this->assertSame('10.0000', StockBalance::query()->first()->quantity);
        app(ConfirmGoodsReleaseAction::class)->execute($owner, $release);

        $this->assertSame('8.0000', StockBalance::query()->first()->quantity);
        $this->assertDatabaseHas('sales', ['id' => $sale->id, 'payment_status' => 'unpaid', 'fulfillment_status' => 'partially_released']);
        $this->assertDatabaseHas('stock_movements', ['movement_type' => 'sale_release', 'quantity_delta' => -2]);
    }

    public function test_duplicate_release_confirmation_is_rejected(): void
    {
        [$business, $owner, $product, $productUnit, $level] = $this->fixture('DUPSALE');
        $sale = $this->sale($business, $owner, $productUnit->id, $level->id, '1', '150');
        app(ConfirmSaleAction::class)->execute($owner, $sale);
        app(ManageStockOrder::class)->execute($owner, $sale, 'credit', 0);
        $release = app(CreateGoodsReleaseAction::class)->execute($owner, $sale->refresh(), ['items' => [['sale_item_id' => $sale->items()->first()->id, 'quantity' => '1']]]);
        app(ConfirmGoodsReleaseAction::class)->execute($owner, $release);

        $this->expectException(ValidationException::class);
        try {
            app(ConfirmGoodsReleaseAction::class)->execute($owner, $release->refresh());
        } finally {
            $this->assertSame('9.0000', StockBalance::query()->first()->quantity);
        }
    }

    public function test_below_cost_sale_is_blocked_by_default(): void
    {
        [$business, $owner, $product, $productUnit, $level] = $this->fixture('COST');
        $this->expectException(ValidationException::class);
        $this->sale($business, $owner, $productUnit->id, $level->id, '1', '90');
    }

    public function test_cart_can_correct_a_below_cost_price_for_one_sale_without_repricing_the_product(): void
    {
        [$business, $owner, $product, $unit, $level] = $this->fixture('CARTPRICE');
        app(ChangeProductPriceAction::class)->execute($owner, $product, $unit, $level, '1', 'Imported price');
        $this->actingAs($owner)->withSession(['tenant.business_id' => $business->id, 'tenant.branch_id' => $business->branches->first()->id]);
        $pos = route('owner.sales.index');
        $this->get($pos)->assertOk()->assertSeeText('Use minimum')->assertSee('x-model.number="item.price"', false)
            ->assertViewHas('posProducts', fn ($products) => $products->first()['minimum_price'] === 100.0
                && $products->first()['prices']->first()['below_cost']);
        $item = ['product_unit_id' => $unit->id, 'price_level_id' => $level->id, 'quantity' => '2', 'applied_unit_price' => '1'];
        $this->from($pos)->post(route('owner.sales.store'), ['items' => [$item]])
            ->assertRedirect($pos)->assertSessionHasErrors(['items.0.applied_unit_price' => 'Sale Product is below cost. Raise the unit price or reduce the discount. Minimum after discounts is TZS 100.00 per pc-CARTPRICE.'])
            ->assertSessionHasInput('items.0.quantity', '2');
        $this->assertDatabaseCount('sales', 0);
        $item['applied_unit_price'] = '100.00';
        $this->post(route('owner.sales.store'), ['items' => [$item]])->assertSessionHasErrors('items.0.applied_unit_price');
        $item['override_reason'] = 'Adjusted to the minimum selling price';
        $this->post(route('owner.sales.store'), ['items' => [$item]])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('sale_items', [
            'original_unit_price' => 1, 'applied_unit_price' => 100, 'line_total' => 200,
            'price_overridden_by' => $owner->id, 'price_override_reason' => $item['override_reason'],
        ]);
        $this->assertDatabaseHas('product_prices', ['product_unit_id' => $unit->id, 'current_slot' => true, 'amount' => 1]);
    }

    public function test_restricted_cashier_gets_a_warning_without_cost_or_override_access(): void
    {
        [$business, $owner, $product, $unit, $level] = $this->fixture('RESTRICTED');
        app(ChangeProductPriceAction::class)->execute($owner, $product, $unit, $level, '1', 'Imported price');
        $role = $business->roles()->where('slug', 'owner')->firstOrFail();
        $role->permissions()->detach($role->permissions()->whereIn('slug', ['sales.view_profit', 'sales.override_price'])->pluck('permissions.id'));
        $this->actingAs($owner->fresh())->withSession(['tenant.business_id' => $business->id, 'tenant.branch_id' => $business->branches->first()->id]);
        $this->get(route('owner.sales.index'))->assertOk()->assertDontSeeText('Use minimum')
            ->assertViewHas('posProducts', fn ($products) => $products->first()['minimum_price'] === null
                && $products->first()['prices']->first()['below_cost']);
        $item = ['product_unit_id' => $unit->id, 'price_level_id' => $level->id, 'quantity' => '1'];
        $this->post(route('owner.sales.store'), ['items' => [$item]])
            ->assertSessionHasErrors(['items.0.applied_unit_price' => 'Sale Product is below cost. Raise the unit price or reduce the discount.']);
        $this->post(route('owner.sales.store'), ['items' => [$item + ['applied_unit_price' => '100', 'override_reason' => 'Manual price']]])
            ->assertSessionHasErrors('items.0.applied_unit_price');
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_discount_cannot_take_a_line_below_converted_cost_unless_the_business_allows_it(): void
    {
        [$business, $owner, $product, , $level] = $this->fixture('CARTPACK');
        $pack = Unit::query()->create(['business_id' => $business->id, 'name' => 'Pair', 'symbol' => 'pair']);
        $unit = $product->productUnits()->create(['business_id' => $business->id, 'unit_id' => $pack->id, 'conversion_factor' => '2', 'can_sell' => true, 'is_active' => true]);
        app(ChangeProductPriceAction::class)->execute($owner, $product, $unit, $level, '250', 'Pair price');
        $this->actingAs($owner)->withSession(['tenant.business_id' => $business->id, 'tenant.branch_id' => $business->branches->first()->id]);
        $item = ['product_unit_id' => $unit->id, 'price_level_id' => $level->id, 'quantity' => '2', 'discount_amount' => '100.01'];
        $this->post(route('owner.sales.store'), ['items' => [$item]])->assertSessionHasErrors('items.0.applied_unit_price');
        $this->assertDatabaseCount('sales', 0);
        $this->post(route('owner.sales.store'), ['items' => [array_replace($item, ['discount_amount' => '100'])]])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sale_items', ['line_total' => 400, 'cost_snapshot' => 100]);
        $business->settings()->where('key', 'allow_selling_below_cost')->firstOrFail()->update(['value' => true]);
        $this->get(route('owner.sales.index'))->assertViewHas('posProducts', fn ($products) => $products->every(fn ($p) => $p['minimum_price'] === null));
        $this->post(route('owner.sales.store'), ['items' => [$item]])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sale_items', ['line_total' => 399.99]);
    }

    public function test_quotation_converts_without_reentry_or_stock_change(): void
    {
        [$business, $owner, $product, $productUnit, $level] = $this->fixture('QUOTE');
        $quotation = app(CreateQuotationAction::class)->execute($owner, $business, [
            'branch_id' => $business->branches->first()->id, 'document_type' => 'proforma',
            'walk_in_name' => 'Mteja Hardware', 'quotation_date' => now()->toDateString(), 'valid_until' => now()->addDays(7)->toDateString(),
            'items' => [['product_unit_id' => $productUnit->id, 'price_level_id' => $level->id, 'quantity' => '2', 'applied_unit_price' => '150', 'discount_amount' => '10']],
        ]);
        $sale = app(ConvertQuotationToSaleAction::class)->execute($owner, $quotation);

        $this->assertSame('Mteja Hardware', $sale->walk_in_name);
        $this->assertSame('2.0000', $sale->items->first()->quantity);
        $this->assertSame('290.00', $sale->total_amount);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('quotations', ['id' => $quotation->id, 'status' => 'converted', 'converted_sale_id' => $sale->id]);
    }

    public function test_owner_can_print_a_quotation_with_business_first_branding(): void
    {
        [$business, $owner, , $productUnit, $level] = $this->fixture('QUOTEPRINT');
        $quotation = app(CreateQuotationAction::class)->execute($owner, $business, [
            'branch_id' => $business->branches->first()->id,
            'document_type' => 'quotation',
            'walk_in_name' => 'Mteja Hardware',
            'quotation_date' => now()->toDateString(),
            'items' => [['product_unit_id' => $productUnit->id, 'price_level_id' => $level->id, 'quantity' => '2']],
        ]);

        $this->actingAs($owner)
            ->withSession(['tenant.business_id' => $business->id, 'tenant.branch_id' => $business->branches->first()->id])
            ->get(route('owner.sales.quotations.print', $quotation))
            ->assertOk()
            ->assertSeeText('Download PDF')
            ->assertSeeText($business->name)
            ->assertSeeText('HardFlow')
            ->assertSeeText($quotation->quotation_number);
        $this->get(route('owner.sales.quotations.print', [$quotation, 'download' => 1]))->assertOk()->assertDownload();
    }

    public function test_owner_can_open_sales_workspace(): void
    {
        [$business, $owner] = $this->fixture('SALESUI');

        $this->actingAs($owner)->withSession(['tenant.business_id' => $business->id, 'tenant.branch_id' => $business->branches->first()->id])
            ->get(route('owner.sales.index'))->assertOk()->assertSeeText('Sales / POS')->assertSeeText('Current Sale')
            ->assertSeeText('Registered customer')->assertSee('name="walk_in_name"', false)->assertSee('name="customer_id"', false)
            ->assertSeeText('Walk-in Customer')->assertSeeText('Save & select')
            ->assertSee(':disabled="cart.length === 0 || shortageItems.length > 0"', false);
    }

    public function test_sales_workspace_includes_product_picture_urls_for_pos_cards(): void
    {
        [$business, $owner, $product] = $this->fixture('SALESIMAGE');
        $product->update(['image_path' => 'products/'.$business->id.'/sale-product.png']);

        $this->actingAs($owner)->withSession(['tenant.business_id' => $business->id, 'tenant.branch_id' => $business->branches->first()->id])
            ->get(route('owner.sales.index'))
            ->assertOk()
            ->assertSee('sale-product.png', false)
            ->assertSee('product.image_url', false);
    }

    public function test_pos_accepts_a_typed_customer_name_or_a_registered_customer(): void
    {
        [$business, $owner, , $productUnit, $level] = $this->fixture('POSCUSTOMER');
        $session = ['tenant.business_id' => $business->id, 'tenant.branch_id' => $business->branches->first()->id];
        $item = ['product_unit_id' => $productUnit->id, 'price_level_id' => $level->id, 'quantity' => '1', 'applied_unit_price' => '150'];

        $this->actingAs($owner)->withSession($session)->post(route('owner.sales.store'), [
            'walk_in_name' => 'Juma Builder', 'walk_in_phone' => '0712345678', 'items' => [$item],
        ])->assertRedirect();

        $typed = Customer::query()->where('business_id', $business->id)->where('name', 'Juma Builder')->sole();
        $this->assertSame('0712345678', $typed->phone);
        $this->assertDatabaseHas('sales', ['business_id' => $business->id, 'customer_id' => $typed->id, 'walk_in_name' => null]);
        $this->postJson(route('owner.sales.customers.select'), [
            'walk_in_name' => ' juma builder ', 'walk_in_phone' => '0712345678',
        ])->assertOk()->assertJsonPath('id', $typed->id);
        $this->postJson(route('owner.sales.customers.select'), ['walk_in_name' => 'New Buyer'])
            ->assertOk()->assertJsonPath('name', 'New Buyer');
        $this->assertDatabaseCount('customers', 2);
        $this->get(route('owner.sales.index'))->assertOk()->assertSee('Juma Builder')->assertSee('New Buyer');

        $customer = app(CreateCustomerAction::class)->execute($owner, $business, ['name' => 'Amina Hardware']);
        $this->actingAs($owner)->withSession($session)->post(route('owner.sales.store'), [
            'customer_id' => $customer->id, 'walk_in_name' => 'Stale typed name', 'walk_in_phone' => '0700000000', 'items' => [$item],
        ])->assertRedirect();

        $this->assertDatabaseHas('sales', ['business_id' => $business->id, 'customer_id' => $customer->id, 'walk_in_name' => null, 'walk_in_phone' => null]);
        $this->assertDatabaseMissing('customers', ['name' => 'Stale typed name']);
        app(CreateCustomerAction::class)->execute($owner, $business, ['name' => 'Amina Hardware']);
        $this->postJson(route('owner.sales.customers.select'), ['walk_in_name' => 'Amina Hardware'])
            ->assertUnprocessable()->assertJsonValidationErrors('walk_in_name');
    }

    public function test_pos_reuses_a_business_default_and_does_not_save_invalid_buyers(): void
    {
        [$business, $owner, , $unit, $level] = $this->fixture('POSDEFAULT');
        $this->actingAs($owner)->withSession(['tenant.business_id' => $business->id, 'tenant.branch_id' => $business->branches->first()->id]);
        $item = ['product_unit_id' => $unit->id, 'price_level_id' => $level->id, 'quantity' => '1'];
        $url = route('owner.sales.store');
        $this->post($url, ['items' => [$item], 'walk_in_phone' => '0700111222'])->assertSessionHasErrors('walk_in_name');
        $this->post($url, ['walk_in_name' => 'Invalid sale', 'items' => [array_replace($item, ['quantity' => '100'])]])
            ->assertSessionHasErrors('items.0.quantity');
        $this->assertDatabaseCount('customers', 0);
        $this->post($url, ['items' => [$item]])->assertSessionHasNoErrors()->assertRedirect();
        $this->post($url, ['items' => [$item], 'customer_id' => '', 'walk_in_name' => ''])->assertSessionHasNoErrors();
        $default = Customer::query()->where('business_id', $business->id)->sole();
        $this->assertSame('Walk-in Customer', $default->name);
        $this->assertFalse($default->is_credit_customer);
        $this->assertSame(2, $default->sales()->count());
        $default->update(['is_active' => false]);
        $this->post($url, ['items' => [$item], 'customer_id' => $default->id])->assertSessionHasErrors('customer_id');
    }

    public function test_checkout_requires_payment_confirmation_and_keeps_unpaid_sales_separate(): void
    {
        [$business, $owner, , $unit, $level] = $this->fixture('POSCONFIRM');
        $branch = $business->branches->first();
        $this->actingAs($owner)->withSession(['tenant.business_id' => $business->id, 'tenant.branch_id' => $branch->id]);
        $sale = $this->sale($business, $owner, $unit->id, $level->id, '2', '150');
        $method = PaymentMethod::query()->where('business_id', $business->id)->where('type', 'cash')->firstOrFail();
        $account = PaymentAccount::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'payment_method_id' => $method->id, 'name' => 'Till']);
        $this->get(route('owner.sales.show', $sale))->assertOk()->assertSeeText('Review payment')
            ->assertSeeText('Confirm payment')->assertSeeText('Confirm without payment');
        $checkout = route('owner.sales.checkout', $sale);
        $payload = ['payments' => [['payment_account_id' => $account->id, 'amount' => '120.00']]];
        $this->post($checkout, $payload)->assertSessionHasErrors('payment_confirmed');
        $this->post($checkout, ['payment_confirmed' => '1'])->assertSessionHasErrors('payments');
        $this->post($checkout, [
            'payment_confirmed' => '1',
            'payments' => [['payment_account_id' => $account->id, 'amount' => '300.01']],
        ])->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('customer_ledger_entries', 0);
        $this->assertDatabaseHas('sales', ['id' => $sale->id, 'status' => 'draft']);
        $this->assertDatabaseCount('payments', 0);
        $this->post($checkout, $payload + ['payment_confirmed' => '1'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('sales', ['id' => $sale->id, 'status' => 'confirmed', 'payment_status' => 'partially_paid']);
        $this->assertDatabaseHas('payments', ['customer_id' => $sale->customer_id, 'amount' => 120]);
        $this->post($checkout, $payload + ['payment_confirmed' => '1'])->assertSessionHasErrors('sale');
        $unpaid = $this->sale($business, $owner, $unit->id, $level->id, '1', '150');
        $this->post(route('owner.sales.confirm', $unpaid))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sales', ['id' => $unpaid->id, 'status' => 'confirmed', 'payment_status' => 'unpaid']);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_checkout_confirms_a_sale_and_records_split_payments_without_releasing_stock(): void
    {
        [$business, $owner, $product, $productUnit, $level] = $this->fixture('SPLITPAY');
        $sale = $this->sale($business, $owner, $productUnit->id, $level->id, '2', '150');
        $branch = $business->branches->first();
        $cashMethod = PaymentMethod::query()->where('business_id', $business->id)->where('type', 'cash')->firstOrFail();
        $bankMethod = PaymentMethod::query()->where('business_id', $business->id)->where('type', 'bank')->firstOrFail();
        $cash = PaymentAccount::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'payment_method_id' => $cashMethod->id, 'name' => 'Checkout till']);
        $bank = PaymentAccount::query()->create(['business_id' => $business->id, 'branch_id' => $branch->id, 'payment_method_id' => $bankMethod->id, 'name' => 'Checkout bank']);

        app(CompleteSaleCheckoutAction::class)->execute($owner, $sale, [
            ['payment_account_id' => $cash->id, 'amount' => '100'],
            ['payment_account_id' => $bank->id, 'amount' => '200', 'external_reference' => 'BANK-123'],
        ]);

        $this->assertDatabaseHas('sales', ['id' => $sale->id, 'status' => 'confirmed', 'payment_status' => 'paid']);
        $this->assertDatabaseCount('payments', 2);
        $this->assertSame('10.0000', StockBalance::query()->first()->quantity);
    }

    private function fixture(string $code): array
    {
        $admin = User::factory()->superAdmin()->create();
        $owner = User::factory()->create();
        $business = app(CreateBusinessAction::class)->execute($admin, $owner, ['name' => "Business $code", 'code' => $code]);
        $branch = $business->branches->first();
        app(TenantContext::class)->setForUser($owner, $business, $branch);
        $unit = Unit::query()->create(['business_id' => $business->id, 'name' => 'Piece', 'symbol' => 'pc-'.$code]);
        $product = app(CreateProductAction::class)->execute($owner, $business, ['name' => 'Sale Product', 'unit_id' => $unit->id]);
        $productUnit = $product->productUnits()->first();
        $level = $business->priceLevels()->where('is_default', true)->first();
        app(ChangeProductPriceAction::class)->execute($owner, $product, $productUnit, $level, '150', 'Initial retail price');
        app(RecordOpeningStockAction::class)->execute($owner, $branch, $product, '10');
        StockBalance::query()->first()->update(['average_cost' => '100']);

        return [$business, $owner, $product, $productUnit, $level];
    }

    private function sale($business, $owner, int $unitId, int $levelId, string $quantity, string $price)
    {
        return app(CreateSaleAction::class)->execute($owner, $business, ['branch_id' => $business->branches->first()->id, 'sale_date' => now()->toDateString(), 'items' => [['product_unit_id' => $unitId, 'price_level_id' => $levelId, 'quantity' => $quantity, 'applied_unit_price' => $price, 'override_reason' => 'Approved negotiated price']]]);
    }
}
