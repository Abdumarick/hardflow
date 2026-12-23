<?php

namespace Tests\Feature;

use App\Actions\CancelSaleAction;
use App\Actions\ChangeProductPriceAction;
use App\Actions\CompleteSaleCheckoutAction;
use App\Actions\ConfirmSaleAction;
use App\Actions\CreateBusinessAction;
use App\Actions\CreateGoodsReleaseAction;
use App\Actions\CreateProductAction;
use App\Actions\CreateSaleAction;
use App\Actions\CreateStaffAction;
use App\Actions\RecordOpeningStockAction;
use App\Actions\RecordSalePaymentAction;
use App\Actions\ReverseCustomerPaymentAction;
use App\Models\Branch;
use App\Models\Business;
use App\Models\PaymentAccount;
use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\StockBalance;
use App\Models\Unit;
use App\Models\User;
use App\Support\StockAvailability;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

use function Illuminate\Support\defer;

class StockManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Business $business;

    private Branch $branch;

    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->business = app(CreateBusinessAction::class)->execute(User::factory()->superAdmin()->create(), $this->owner, ['name' => 'Print Shop', 'code' => 'PRINT']);
        $this->branch = $this->business->branches->first();
        app(TenantContext::class)->setForUser($this->owner, $this->business, $this->branch);
        $unit = Unit::create(['business_id' => $this->business->id, 'name' => 'Piece', 'symbol' => 'pc']);
        $level = $this->business->priceLevels()->where('is_default', true)->first();
        foreach (['Block 6 inch', 'Roof sheet'] as $name) {
            $product = app(CreateProductAction::class)->execute($this->owner, $this->business, ['name' => $name, 'unit_id' => $unit->id]);
            $productUnit = $product->productUnits()->first();
            app(ChangeProductPriceAction::class)->execute($this->owner, $product, $productUnit, $level, '150', 'Initial price');
            app(RecordOpeningStockAction::class)->execute($this->owner, $this->branch, $product, '10', unitCost: '100');
            $this->items[] = ['product_unit_id' => $productUnit->id, 'price_level_id' => $level->id, 'quantity' => '4', 'applied_unit_price' => '150', 'discount_amount' => '10'];
        }
        $this->actingAs($this->owner)->withSession(['tenant.business_id' => $this->business->id, 'tenant.branch_id' => $this->branch->id]);
    }

    private function sale(): Sale
    {
        return app(CreateSaleAction::class)->execute($this->owner, $this->business, [
            'branch_id' => $this->branch->id, 'sale_date' => now()->toDateString(), 'walk_in_name' => 'Asha', 'items' => $this->items,
        ]);
    }

    private function keeper(): User
    {
        return app(CreateStaffAction::class)->execute($this->owner, $this->business, [
            'name' => 'Storekeeper', 'email' => fake()->unique()->safeEmail(), 'password' => 'password', 'branch_ids' => [$this->branch->id],
            'role_ids' => [$this->business->roles()->where('slug', 'storekeeper')->firstOrFail()->id],
        ]);
    }

    private function act(User $user): void
    {
        app(TenantContext::class)->setForUser($user, $this->business, $this->branch);
        $this->actingAs($user)->withSession(['tenant.business_id' => $this->business->id, 'tenant.branch_id' => $this->branch->id]);
    }

    public function test_stock_dates_use_local_days_and_keep_live_notifications_separate(): void
    {
        $this->business->update(['timezone' => 'Africa/Dar_es_Salaam']);
        $this->travelTo(now('Africa/Dar_es_Salaam')->startOfDay()->subMinute()->setTimezone(config('app.timezone')));
        $previous = $this->sale();
        $date = now('Africa/Dar_es_Salaam')->toDateString();
        $this->travel(1)->minutes();
        $current = $this->sale();
        $params = ['from' => $date, 'to' => $date];
        $this->get(route('owner.stock.index', $params))->assertOk()->assertSeeText('Previous day')
            ->assertSeeText($previous->sale_number)->assertDontSeeText($current->sale_number)
            ->assertViewHas('latestOpen', fn ($order) => $order->id === $current->id)
            ->assertViewHas('counts', fn ($counts) => $counts['new'] === 1);
        $this->get(route('owner.stock.orders', $params), ['X-Stock-Refresh' => '1'])->assertOk()
            ->assertSeeText($previous->sale_number)->assertDontSeeText($current->sale_number);
        $this->get(route('owner.stock.orders', ['from' => $date, 'to' => now('Africa/Dar_es_Salaam')->toDateString()]))
            ->assertOk()->assertSeeText($previous->sale_number)->assertSeeText($current->sale_number);
        $this->getJson(route('owner.stock.orders', ['from' => '2026-02-02', 'to' => '2026-02-01']))->assertUnprocessable();
    }

    public function test_inventory_filters_movements_by_product_direction_and_date(): void
    {
        $date = now($this->business->timezone)->toDateString();
        $params = ['from' => $date, 'q' => 'Roof'];
        $this->get(route('owner.stock.inventory', $params + ['direction' => 'in']))->assertOk()
            ->assertSeeText('Roof sheet')->assertDontSeeText('Block 6 inch')
            ->assertViewHas('movements', fn ($moves) => $moves->total() === 1);
        $this->get(route('owner.stock.inventory', $params + ['direction' => 'out']))->assertOk()
            ->assertSeeText('No stock movements match these filters.')->assertViewHas('rows', fn ($rows) => $rows->isEmpty());
        $this->get(route('owner.stock.inventory', ['from' => now($this->business->timezone)->subDay()->toDateString()]))
            ->assertOk()->assertViewHas('movements', fn ($moves) => $moves->total() === 0);
    }

    public function test_new_order_notifies_only_active_branch_keepers_after_commit_once(): void
    {
        config(['sms.enabled' => true, 'sms.token' => 'test', 'sms.url' => 'https://sms.example.test']);
        Http::fake(['*' => Http::response(['success' => true])]);
        $first = $this->keeper();
        $second = $this->keeper();
        $disabled = $this->keeper();
        $other = $this->keeper();
        $noPhone = $this->keeper();
        foreach ([$first, $second, $disabled, $other, $this->owner] as $i => $person) {
            $person->update(['phone' => '25571234567'.$i]);
        }
        $disabled->memberships()->where('business_id', $this->business->id)->update(['is_active' => false]);
        $other->branches()->updateExistingPivot($this->branch->id, ['is_active' => false]);
        $otherBranch = $this->business->branches()->create(['name' => 'Second', 'code' => 'SECOND']);
        $other->branches()->attach($otherBranch->id, ['business_id' => $this->business->id]);

        DB::beginTransaction();
        $this->sale();
        DB::rollBack();
        defer()->invoke();
        Http::assertNothingSent();
        $this->assertDatabaseCount('notifications', 0);

        $order = $this->sale();
        Http::assertNothingSent();
        $this->assertDatabaseCount('notifications', 3);
        foreach ([$first, $second, $noPhone] as $keeper) {
            $this->assertSame($order->public_id, $keeper->unreadNotifications()->sole()->data['sale_id']);
        }
        defer()->invoke();
        Http::assertSentCount(2);
        foreach ([$first, $second] as $keeper) {
            Http::assertSent(fn (Request $request) => $request['recipients'] === $keeper->phone
                && str_contains($request['message'], $order->sale_number)
                && str_contains($request['message'], $this->branch->name)
                && ! str_contains($request['message'], 'Asha')
                && ! str_contains($request['message'], 'TZS'));
        }
        app(ConfirmSaleAction::class)->execute($this->owner, $order);
        $this->act($first);
        $url = route('owner.stock.alerts', ['audience' => 'keeper']);
        $this->get(route('owner.stock.index'))->assertOk()->assertSeeText('Voice alerts')->assertSee('data-voice=', false);
        $id = $this->getJson($url)->assertOk()->assertJsonFragment(['url' => route('owner.stock.show', $order)])
            ->assertSee('New order received')->json('id');
        $this->postJson($url, ['id' => $id])->assertExactJson([]);
        $this->act($second);
        $this->getJson($url)->assertSee($order->sale_number);
        $this->postJson(route('owner.stock.update', [$order, 'claim']), ['revision' => 0])->assertOk();
        $this->getJson($url)->assertExactJson([]);
        Http::assertSentCount(2);
    }

    public function test_sms_failure_keeps_the_sale_and_dashboard_alert_and_cancelled_orders_stop_announcing(): void
    {
        config(['sms.enabled' => true, 'sms.token' => 'test', 'sms.url' => 'https://sms.example.test']);
        Http::fake(['*' => Http::response(['success' => false], 503)]);
        $keeper = $this->keeper();
        $keeper->update(['phone' => '255712345678']);
        $this->business->update(['locale' => 'sw']);
        $this->post(route('owner.sales.store'), ['items' => $this->items])->assertSessionHasNoErrors()->assertRedirect();
        $order = Sale::sole();
        Http::assertSent(fn (Request $request) => str_contains($request['message'], 'Oda mpya'));
        $this->assertDatabaseHas('sales', ['id' => $order->id, 'status' => 'draft']);
        $this->act($keeper);
        $url = route('owner.stock.alerts', ['audience' => 'keeper']);
        $this->getJson($url)->assertSee($order->sale_number);
        $this->act($this->owner);
        app(CancelSaleAction::class)->execute($this->owner, $order, 'Cancelled before checking');
        $this->act($keeper);
        $this->getJson($url)->assertExactJson([]);
        Http::assertSentCount(1);
    }

    public function test_branch_order_can_be_claimed_checked_and_partially_released_only_after_credit_authorization(): void
    {
        $sale = $this->sale();
        $line = $sale->items()->first();
        $keeper = $this->keeper();
        $other = $this->keeper();
        $this->act($keeper);
        $url = fn ($op) => route('owner.stock.update', [$sale, $op]);
        $this->get(route('dashboard'))->assertRedirect(route('owner.stock.index'));
        $this->get(route('owner.stock.index'))->assertOk()->assertSeeText($sale->sale_number)->assertSeeText('Asha')->assertDontSeeText('TZS');
        $this->get(route('owner.stock.orders', ['q' => 'Asha']))->assertOk()->assertSeeText('Draft');
        $this->get(route('owner.stock.inventory'))->assertOk()->assertSeeText('Block 6 inch')->assertDontSeeText('TZS');
        $this->get(route('owner.sales.show', $sale))->assertForbidden();
        $this->get(route('owner.stock.show', $sale))->assertOk()->assertSeeText('Start checking')->assertDontSeeText('150.00');
        $this->postJson($url('claim'), ['revision' => 0])->assertOk();
        $this->act($other);
        $this->postJson($url('claim'), ['revision' => 0])->assertUnprocessable();
        $this->postJson($url('save'), ['revision' => 1, 'lines' => []])->assertForbidden();
        $this->act($keeper);
        $this->postJson($url('save'), ['revision' => 1, 'lines' => [['id' => $line->id, 'qty' => '5', 'short' => false]]])->assertUnprocessable();
        $this->postJson($url('save'), ['revision' => 1, 'lines' => [['id' => $line->id, 'qty' => '1.5', 'short' => true]]])->assertOk()->assertJson(['revision' => 2]);
        $this->postJson($url('save'), ['revision' => 1, 'lines' => []])->assertUnprocessable();
        $this->get(route('owner.stock.show', $sale))->assertOk()->assertSee('value="1.5"', false);
        $this->postJson($url('release'), ['revision' => 2, 'confirmed' => 1])->assertUnprocessable();
        $this->act($this->owner);
        app(ConfirmSaleAction::class)->execute($this->owner, $sale);
        $this->get(route('owner.stock.progress', $sale))->assertOk()->assertSeeText('Shortage');
        $this->getJson(route('owner.stock.alerts'))->assertOk()->assertJsonFragment(['url' => route('owner.sales.show', $sale)])->assertSee('Shortage');
        $this->get(route('owner.sales.documents', [$sale, 'kind' => 'collection']))->assertOk()->assertSee(route('owner.stock.show', $sale));
        $this->act($keeper);
        $this->postJson($url('release'), ['revision' => 2, 'confirmed' => 1])->assertUnprocessable();
        $this->postJson($url('credit'), ['revision' => 2, 'confirmed' => 1])->assertForbidden();
        $this->assertDatabaseCount('stock_movements', 2);
        $this->act($this->owner);
        $this->postJson($url('credit'), ['revision' => 2, 'confirmed' => 1])->assertOk();
        $this->act($keeper);
        $this->get(route('owner.stock.show', $sale))->assertOk()->assertSeeText('Review release')->assertSee('/hardflow-assets/stock?v=')
            ->assertSee('aria-describedby="release-help"', false)->assertSee('Nothing is selected for release');
        $this->business->update(['locale' => 'sw']);
        $this->get(route('owner.stock.show', $sale))->assertOk()->assertSee('Weka tiki kwenye bidhaa')->assertSeeText('Kagua utoaji');
        $this->business->update(['locale' => 'en']);
        $this->postJson($url('release'), ['revision' => 3, 'confirmed' => 1])->assertOk();
        $this->postJson($url('release'), ['revision' => 3, 'confirmed' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('stock_movements', 3);
        $this->assertDatabaseHas('goods_releases', ['sale_id' => $sale->id, 'status' => 'confirmed', 'confirmed_by' => $keeper->id]);
        $this->assertSame('1.5000', $line->refresh()->released_quantity);
        $this->assertSame('2.5000', StockAvailability::reserved($this->branch->id)[$line->product_id]);
        $this->get(route('owner.stock.show', $sale))->assertOk()
            ->assertSeeTextInOrder(['Block 6 inch', 'To collect', '2.5 pc', 'In stock', 'In store now', '8.5 pc', 'Available for this order', '8.5 pc']);
        $this->act($other);
        $this->postJson($url('claim'), ['revision' => 4])->assertOk();
        $lines = $sale->items()->get()->map(fn ($i) => ['id' => $i->id, 'qty' => bcsub($i->quantity, $i->released_quantity, 4), 'short' => false])->all();
        $this->postJson($url('save'), ['revision' => 5, 'lines' => $lines])->assertOk();
        $partialDay = now($this->business->timezone)->toDateString();
        $this->travel(1)->days();
        $this->postJson($url('release'), ['revision' => 6, 'confirmed' => 1])->assertOk();
        $finalDay = now($this->business->timezone)->toDateString();
        $this->get(route('owner.stock.orders', ['filter' => 'done', 'from' => $partialDay]))
            ->assertOk()->assertDontSeeText($sale->sale_number);
        $this->get(route('owner.stock.orders', ['filter' => 'done', 'from' => $finalDay]))
            ->assertOk()->assertSeeText($sale->sale_number);
        $this->get(route('owner.stock.inventory', ['direction' => 'out', 'from' => $finalDay]))
            ->assertOk()->assertViewHas('movements', fn ($moves) => $moves->total() === 2);
        $this->assertSame([], StockAvailability::reserved($this->branch->id));
        $this->assertDatabaseHas('sales', ['id' => $sale->id, 'fulfillment_status' => 'released']);
        $this->get(route('owner.stock.show', $sale))->assertOk()->assertSeeText('Collection history')->assertDontSeeText('Start checking');
        $this->act($this->owner);
        $this->assertSame(3, $this->owner->unreadNotifications()->count());
    }

    public function test_picking_counts_own_reservation_but_excludes_other_orders(): void
    {
        $other = $this->sale();
        $this->items[0]['quantity'] = '6';
        $order = $this->sale();
        app(ConfirmSaleAction::class)->execute($this->owner, $other);
        app(ConfirmSaleAction::class)->execute($this->owner, $order);
        $this->act($this->keeper());
        $this->get(route('owner.stock.show', $order))->assertOk()
            ->assertSeeTextInOrder(['Block 6 inch', 'In stock', 'In store now', '10 pc', 'Available for this order', '6 pc'])
            ->assertDontSeeText('Out of stock')->assertDontSeeText('Not enough for this order');
    }

    public function test_picking_distinguishes_reserved_partial_and_missing_stock_in_selling_units(): void
    {
        $draft = $this->sale();
        $this->items[0]['quantity'] = '10';
        app(ConfirmSaleAction::class)->execute($this->owner, $this->sale());
        $draft->items()->orderByDesc('id')->first()->update(['conversion_factor' => 2]);
        $this->get(route('owner.stock.show', $draft))->assertOk()
            ->assertSeeTextInOrder(['Block 6 inch', 'Reserved for other orders', '10 pc', '0 pc',
                'Roof sheet', 'Not enough for this order', '5 pc', '3 pc']);
        StockBalance::where('product_id', $draft->items()->first()->product_id)->update(['stock_status' => 'damaged']);
        $this->get(route('owner.stock.show', $draft))->assertOk()
            ->assertSeeTextInOrder(['Block 6 inch', 'Out of stock', 'In store now', '0 pc']);
    }

    public function test_repeated_product_lines_share_the_same_stock(): void
    {
        $draft = $this->sale();
        $draft->items()->first()->replicate()->save();
        app(ConfirmSaleAction::class)->execute($this->owner, $this->sale());
        $this->get(route('owner.stock.show', $draft))->assertOk()
            ->assertSeeTextInOrder(['Block 6 inch', 'Not enough for this order', '6 pc', 'Needed across all lines', '8 pc']);
    }

    public function test_fully_checked_line_cannot_trigger_a_missing_stock_alert(): void
    {
        $order = $this->sale();
        $item = $order->items()->first();
        $this->act($this->keeper());
        $this->postJson(route('owner.stock.update', [$order, 'claim']), ['revision' => 0])->assertOk();
        $this->postJson(route('owner.stock.update', [$order, 'save']), [
            'revision' => 1, 'lines' => [['id' => $item->id, 'qty' => '4', 'short' => true]],
        ])->assertOk();
        $this->assertFalse($order->refresh()->stockCheck->lines[$item->id]['short']);
        $this->assertSame(0, $this->owner->unreadNotifications()->count());
    }

    public function test_keeper_handoff_preserves_work_and_cancellation_invalidates_the_checklist(): void
    {
        $sale = $this->sale();
        $keeper = $this->keeper();
        $second = $this->keeper();
        $url = fn ($op) => route('owner.stock.update', [$sale, $op]);
        $this->act($keeper);
        $this->postJson($url('claim'), ['revision' => 0])->assertOk();
        $this->postJson($url('save'), ['revision' => 1, 'lines' => [['id' => $sale->items()->first()->id, 'qty' => '2.25', 'short' => false]]])->assertOk();
        $this->postJson($url('handoff'), ['revision' => 2])->assertOk();
        $this->act($second);
        $this->postJson($url('claim'), ['revision' => 3])->assertOk();
        $this->get(route('owner.stock.show', $sale))->assertOk()->assertSee('value="2.25"', false);
        $this->act($this->owner);
        app(CancelSaleAction::class)->execute($this->owner, $sale, 'Customer cancelled the order');
        $this->act($second);
        $this->postJson($url('save'), ['revision' => 4, 'lines' => []])->assertUnprocessable();
        $alert = route('owner.stock.alerts', ['audience' => 'keeper']);
        $id = $this->getJson($alert)->assertOk()->assertSee('Cancelled')->json('id');
        $this->postJson($alert, ['id' => $id])->assertOk()->assertExactJson([]);
        $this->getJson(route('owner.stock.alerts'))->assertForbidden();
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_preprinted_slip_matches_exactly_and_cannot_be_released_twice(): void
    {
        $sale = $this->sale();
        $keeper = $this->keeper();
        $url = fn ($operation) => route('owner.stock.update', [$sale, $operation]);
        app(ConfirmSaleAction::class)->execute($this->owner, $sale);
        $this->get(route('owner.stock.orders', ['q' => $sale->sale_number.'-CHECK-1']))->assertOk()->assertSeeText($sale->sale_number);
        $this->postJson($url('credit'), ['revision' => 0, 'confirmed' => 1])->assertOk();
        $item = $sale->items()->first();
        $slip = app(CreateGoodsReleaseAction::class)->execute($this->owner, $sale->refresh(), [
            'items' => [['sale_item_id' => $item->id, 'quantity' => '2']],
        ]);
        $this->act($keeper);
        $this->get(route('owner.stock.orders', ['q' => $slip->release_number]))->assertOk()->assertSeeText($sale->sale_number);
        $this->postJson($url('claim'), ['revision' => 1])->assertOk();
        $this->get(route('owner.stock.show', $sale))->assertOk()->assertSeeText($slip->release_number);
        $this->postJson($url('save'), ['revision' => 2, 'lines' => [['id' => $item->id, 'qty' => '1', 'short' => false]]])->assertOk();
        $this->postJson($url('release'), ['revision' => 3, 'confirmed' => 1])->assertUnprocessable();
        $this->assertDatabaseCount('stock_movements', 2);
        $this->postJson($url('save'), ['revision' => 3, 'lines' => [['id' => $item->id, 'qty' => '2', 'short' => false]]])->assertOk();
        $this->postJson($url('release'), ['revision' => 4, 'confirmed' => 1])->assertOk();
        $this->assertDatabaseCount('goods_releases', 1);
        $this->assertSame('confirmed', $slip->refresh()->status);
        $this->act($this->owner);
        $this->postJson(route('owner.sales.releases.confirm', $slip))->assertUnprocessable();
        $this->assertDatabaseCount('stock_movements', 3);
    }

    public function test_different_business_cannot_read_claim_or_authorize_the_order(): void
    {
        $sale = $this->sale();
        $other = User::factory()->create();
        $business = app(CreateBusinessAction::class)->execute(User::factory()->superAdmin()->create(), $other, ['name' => 'Other', 'code' => 'OTH']);
        $branch = $business->branches->first();
        app(TenantContext::class)->setForUser($other, $business, $branch);
        $this->actingAs($other)->withSession(['tenant.business_id' => $business->id, 'tenant.branch_id' => $branch->id]);
        $this->get(route('owner.stock.show', $sale))->assertForbidden();
        $this->get(route('owner.stock.progress', $sale))->assertForbidden();
        $this->postJson(route('owner.stock.update', [$sale, 'claim']), ['revision' => 0])->assertForbidden();
        $this->postJson(route('owner.stock.update', [$sale, 'credit']), ['revision' => 0, 'confirmed' => 1])->assertForbidden();
        $this->get(route('owner.stock.orders'))->assertOk()->assertDontSeeText('Asha');
    }

    public function test_confirmation_reserves_and_cancellation_restores_stock_without_physical_deductions(): void
    {
        $this->items[0]['quantity'] = '7';
        $sale = $this->sale();
        $second = $this->sale();
        $this->assertSame([], StockAvailability::reserved($this->branch->id));
        app(ConfirmSaleAction::class)->execute($this->owner, $sale);
        $this->get(route('owner.sales.index'))->assertOk()->assertViewHas('posProducts', fn ($items) => $items->firstWhere('name', 'Block 6 inch')['stock'] === 3.0);
        $this->postJson(route('owner.sales.confirm', $second))->assertUnprocessable();
        $this->assertSame('10.0000', StockBalance::first()->quantity);
        $this->assertDatabaseCount('stock_movements', 2);
        app(CancelSaleAction::class)->execute($this->owner, $sale, 'Cancelled before handover');
        $this->assertSame([], StockAvailability::reserved($this->branch->id));
        $this->postJson(route('owner.stock.update', [$sale, 'claim']), ['revision' => 0])->assertUnprocessable();
        app(ConfirmSaleAction::class)->execute($this->owner, $second);
        $this->assertDatabaseHas('sales', ['id' => $second->id, 'status' => 'confirmed']);
    }

    public function test_legacy_release_is_blocked_on_partial_payment_then_allowed_after_full_payment(): void
    {
        $sale = $this->sale();
        $method = PaymentMethod::where('business_id', $this->business->id)->where('type', 'cash')->firstOrFail();
        $account = PaymentAccount::create(['business_id' => $this->business->id, 'branch_id' => $this->branch->id, 'payment_method_id' => $method->id, 'name' => 'Till']);
        app(CompleteSaleCheckoutAction::class)->execute($this->owner, $sale, [['payment_account_id' => $account->id, 'amount' => '100']]);
        $draft = app(CreateGoodsReleaseAction::class)->execute($this->owner, $sale->refresh(), ['items' => [['sale_item_id' => $sale->items()->first()->id, 'quantity' => '1']]]);
        $url = route('owner.sales.releases.confirm', $draft);
        $this->postJson($url)->assertUnprocessable();
        $payment = app(RecordSalePaymentAction::class)->execute($this->owner, $sale, $account, '1080');
        $this->assertTrue($sale->refresh()->clearedForRelease());
        app(ReverseCustomerPaymentAction::class)->execute($this->owner,$payment,'Correcting receipt');
        $this->postJson($url)->assertUnprocessable();
        app(RecordSalePaymentAction::class)->execute($this->owner,$sale,$account,'1080');
        $this->post($url)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('stock_movements',3);
    }
}
