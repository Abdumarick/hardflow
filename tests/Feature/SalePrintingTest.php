<?php

namespace Tests\Feature;

use App\Actions\ChangeProductPriceAction;
use App\Actions\CompleteSaleCheckoutAction;
use App\Actions\ConfirmGoodsReleaseAction;
use App\Actions\ConfirmSaleAction;
use App\Actions\CreateBusinessAction;
use App\Actions\CreateGoodsReleaseAction;
use App\Actions\CreateProductAction;
use App\Actions\CreateSaleAction;
use App\Actions\ManageStockOrder;
use App\Actions\RecordOpeningStockAction;
use App\Actions\RecordSalePaymentAction;
use App\Actions\ReverseCustomerPaymentAction;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Business;
use App\Models\PaymentAccount;
use App\Models\PaymentMethod;
use App\Models\Sale;
use App\Models\Unit;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SalePrintingTest extends TestCase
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

    public function test_cart_review_does_not_save_any_customer_sale_or_stock_changes(): void
    {
        $this->get(route('owner.sales.index'))->assertOk()->assertSee('form="cart-review"', false)
            ->assertSee('class="cart-rows"', false)->assertSee(':data-cart-row="item.rowKey"', false)
            ->assertSee('this.revealProduct(key)')->assertDontSee('max-h-[28vh]')
            ->assertSee('id="document-preview"', false)->assertSee('/hardflow-assets/preview?v=')
            ->assertDontSee('id="cart-review" method="POST" target="_blank"', false)
            ->assertSee('x-model="item.printForCheck"', false)->assertSee('in reviewItems"', false)
            ->assertSeeText('Print all for checking')->assertSeeText('Print selected for checking')->assertSeeText('Clear ticks')
            ->assertSeeText('Select remaining')->assertSeeText('Remaining to print')->assertSeeText('Reprint needed')
            ->assertSeeText('Show remaining only')->assertSeeText('Show all')->assertSeeText('Print remaining for checking')
            ->assertSeeText('All products have been printed for checking.')->assertSeeText('Full cart total')
            ->assertSee('x-for="(item,index) in cart"', false)->assertSee('x-show="!remainingOnly || !wasPrinted(item)"', false);
        $payload = [
            'branch_id' => $this->branch->id, 'walk_in_name' => 'Asha',
            'items' => array_map(fn ($item) => ['unit' => $item['product_unit_id'], 'qty' => '2.25', 'price' => '155.50', 'discount' => '0.50'], $this->items),
        ];
        $this->post(route('owner.sales.cart-preview'), $payload)->assertOk()->assertSeeText('Asha')
            ->assertSeeText('NOT A RECEIPT')->assertSeeText('Block 6 inch')->assertSeeText('Roof sheet')
            ->assertSee('data-net="349.37"', false)->assertSeeText('698.74')->assertSeeText('80 mm');
        $reviewId = (string) Str::uuid();
        $this->post(route('owner.sales.cart-preview'), [
            'review_id' => $reviewId, 'partial' => '1', 'branch_id' => $this->branch->id,
            'items' => [$payload['items'][1] + ['stamp' => '2|5|2.25|155.50|0.50']],
        ])->assertOk()->assertSeeText('Roof sheet')->assertDontSeeText('Block 6 inch')
            ->assertSee('data-review="'.$reviewId.'"', false)->assertSee('data-stamp="2|5|2.25|155.50|0.50"', false)
            ->assertSeeText('Yes, mark printed and return')
            ->assertSee('data-partial="1"', false)->assertSeeText('349.37')->assertDontSeeText('698.74');
        $this->postJson(route('owner.sales.cart-preview'), $payload + ['review_id' => $reviewId])
            ->assertUnprocessable()->assertJsonValidationErrors('items.0.stamp');
        $payload['items'][0]['unit'] = -1;
        $this->postJson(route('owner.sales.cart-preview'), $payload)->assertUnprocessable();
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_draft_only_allows_checklist_and_invoice(): void
    {
        $sale = $this->sale();
        $this->get(route('owner.sales.index'))->assertOk()->assertSee('data-print-options')
            ->assertSee('data-sales-document')->assertSee(route('owner.sales.documents', [$sale, 'kind' => 'order']));
        $this->get(route('owner.sales.show', $sale))->assertOk()->assertSeeText('Order checklist')->assertSeeText('Confirm without payment')
            ->assertSee('id="document-preview"', false)->assertSee('data-sales-document');
        $this->get(route('owner.invoices.show', $sale))->assertOk()->assertSee('data-sales-document')->assertSee('/hardflow-assets/preview?v=');
        $this->get(route('owner.sales.documents', $sale))->assertOk()->assertSeeText('NOT A RECEIPT')
            ->assertDontSee('id="review-confirm"', false);
        $this->get(route('owner.sales.documents', [$sale, 'kind' => 'invoice']))->assertOk()->assertSeeText('Invoice');
        $this->postJson(route('owner.sales.documents.download', [$sale, 'kind' => 'order']), ['paper' => 'a4', 'selected' => [0]])->assertOk()->assertDownload();
        $this->postJson(route('owner.sales.documents.download', [$sale, 'kind' => 'invoice']), ['paper' => 'a4'])->assertOk()->assertDownload();
        $this->get(route('owner.sales.print', [$sale, 'download' => 1]))->assertOk()->assertDownload();
        $this->get(route('owner.invoices.print', [$sale, 'download' => 1]))->assertOk()->assertDownload();
        foreach (['receipt', 'collection', 'copies'] as $kind) {
            $this->get(route('owner.sales.documents', [$sale, 'kind' => $kind]))->assertUnprocessable();
        }
        $this->assertDatabaseHas('sales', ['id' => $sale->id, 'status' => 'draft']);
    }

    public function test_receipt_and_combined_copies_preserve_the_actual_payment_and_full_sale(): void
    {
        $sale = $this->sale();
        $method = PaymentMethod::where('business_id', $this->business->id)->where('type', 'bank')->firstOrFail();
        $account = PaymentAccount::create(['business_id' => $this->business->id, 'branch_id' => $this->branch->id, 'payment_method_id' => $method->id, 'name' => 'Till']);
        app(CompleteSaleCheckoutAction::class)->execute($this->owner, $sale, [
            ['payment_account_id' => $account->id, 'amount' => '120', 'external_reference' => 'BANK-123'],
        ]);
        $this->get(route('owner.sales.documents', [$sale, 'kind' => 'copies']))->assertOk()
            ->assertSeeText('Sales receipt')->assertSeeText('PARTIALLY PAID')->assertSeeText('BANK-123')
            ->assertSeeText('1,180.00')->assertSeeText('120.00')->assertSeeText('1,060.00')
            ->assertSee(route('owner.sales.show', $sale))->assertSeeText('Collection checklist')
            ->assertSeeText('Asha')->assertSeeText($this->owner->name)->assertSee('id="qr"', false);
        $this->get(route('owner.sales.documents', [$sale, 'kind' => 'collection']))->assertOk()
            ->assertDontSeeText('BANK-123')->assertDontSeeText('1,180.00')->assertDontSeeText('Unit price');
        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseCount('goods_releases', 0);
        $this->assertSame(0, AuditLog::where('action', 'sale.collection_print_requested')->count());

        $receipt = route('owner.sales.documents', [$sale, 'kind' => 'receipt']);
        $finalPayment = app(RecordSalePaymentAction::class)->execute($this->owner, $sale->refresh(), $account, '1060', 'BANK-456');
        $this->get($receipt)->assertOk()->assertSeeText('PAID')->assertDontSeeText('PARTIALLY PAID')
            ->assertSeeText('BANK-123')->assertSeeText('BANK-456')->assertViewHas('balance', '0.00');
        app(ReverseCustomerPaymentAction::class)->execute($this->owner, $finalPayment, 'Payment reversed by bank');
        $this->get($receipt)->assertOk()->assertSeeText('PARTIALLY PAID')->assertSeeText('BANK-123')
            ->assertDontSeeText('BANK-456')->assertViewHas('paid', '120.00')->assertViewHas('balance', '1060.00');
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_partial_release_requests_are_tracked_without_deducting_stock_and_old_copies_keep_original_quantities(): void
    {
        $sale = $this->sale();
        app(ConfirmSaleAction::class)->execute($this->owner, $sale);
        $this->get(route('owner.sales.documents', $sale))->assertOk()->assertSeeText('UNPAID');
        $id = $sale->items()->first()->id;
        $draft = fn () => app(CreateGoodsReleaseAction::class)->execute($this->owner, $sale->refresh(), [
            'items' => [['sale_item_id' => $id, 'quantity' => '1.5']],
        ]);
        $url = route('owner.sales.documents', [$sale, 'kind' => 'collection']);
        $print = route('owner.sales.collection-prints', $sale);
        $first = $draft();
        $this->get(route('owner.sales.show', $sale))->assertOk()->assertSeeText($first->release_number);
        $this->get($url)->assertOk()->assertSeeText($first->release_number)->assertDontSeeText('Roof sheet');
        $data = ['release' => $first->public_id, 'reference' => $first->release_number, 'paper' => 'thermal', 'completed' => false, 'items' => [$id]];
        $this->postJson($print, array_replace($data, ['items' => [-1]]))->assertConflict();
        $this->postJson($print, $data)->assertOk()->assertJson(['reprint' => false]);
        $this->postJson($print, $data)->assertOk()->assertJson(['reprint' => true]);
        $this->assertDatabaseCount('stock_movements', 2);
        $this->assertDatabaseHas('sale_items', ['id' => $id, 'released_quantity' => 0]);
        app(ManageStockOrder::class)->execute($this->owner, $sale, 'credit', 0);
        app(ConfirmGoodsReleaseAction::class)->execute($this->owner, $first);
        $this->postJson($print, $data)->assertConflict();
        $second = $draft();
        $this->get($url)->assertOk()->assertViewHas('checklist', fn ($check) => $check['rows'][0]['previous'] === '1.5000' && $check['rows'][0]['remaining'] === '1.0000');
        app(ConfirmGoodsReleaseAction::class)->execute($this->owner, $second);
        $this->get($url.'&release='.$first->public_id)->assertOk()->assertSeeText('ALREADY COLLECTED')
            ->assertViewHas('checklist', fn ($check) => $check['rows'][0]['remaining'] === '2.5000');
        $this->get($url.'&release='.$sale->public_id)->assertNotFound();
        $this->assertDatabaseCount('stock_movements', 4);
        $this->assertSame(2, AuditLog::where('action', 'sale.collection_print_requested')->count());
    }

    public function test_cart_pdf_uses_the_checked_subset_and_does_not_create_a_sale(): void
    {
        $payload = [
            'branch_id' => $this->branch->id, 'walk_in_name' => 'Asha',
            'items' => array_map(fn ($item) => ['unit' => $item['product_unit_id'], 'qty' => '2', 'price' => '155.50', 'discount' => '0.50'], $this->items),
        ];
        $url = route('owner.sales.cart-preview');
        $this->post($url, $payload)->assertOk()->assertSeeText('Download PDF');
        $payload += ['paper' => 'thermal', 'download' => true];
        $this->postJson($url, $payload + ['selected' => []])->assertUnprocessable();
        $response = $this->postJson($url, $payload + ['selected' => [1]]);
        $response->assertOk()->assertDownload('order-cart.pdf')->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $payload['items'] = array_fill(0, 80, $payload['items'][0]);
        foreach (['a4', 'thermal'] as $paper) {
            $payload['paper'] = $paper;
            $response = $this->postJson($url, $payload + ['selected' => range(0, 79)])->assertOk()->assertDownload();
            $pages = preg_match_all('~/Type\s*/Page\b~', $response->getContent());
            $this->assertSame($paper === 'a4' ? 2 : 1, $pages);
        }
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_downloads_keep_collection_selection_and_repeat_controls(): void
    {
        $sale = $this->sale();
        app(ConfirmSaleAction::class)->execute($this->owner, $sale);
        $url = fn ($kind) => route('owner.sales.documents.download', [$sale, 'kind' => $kind]);
        $this->get(route('owner.sales.documents', [$sale, 'kind' => 'copies']))->assertOk()->assertSeeText('Download PDF')
            ->assertSee('/hardflow-assets/layout?v=')->assertSee('/hardflow-assets/qr?v=')->assertSee('/hardflow-assets/documents?v=');
        $payload = ['reference' => $sale->sale_number.'-CHECK-1', 'completed' => false, 'items' => [$sale->items()->first()->id]];
        $this->postJson($url('collection'), ['paper' => 'a4', 'reference' => 'old'] + $payload)->assertConflict();
        foreach (['a4', 'thermal'] as $paper) {
            $response = $this->postJson($url('copies'), ['paper' => $paper] + $payload);
            $response->assertOk()->assertDownload()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-', $response->getContent());
        }
        $this->assertSame(2, AuditLog::where('action', 'sale.collection_print_requested')->count());
        $this->assertDatabaseCount('goods_releases', 0);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_other_business_cannot_access_or_register_copies(): void
    {
        $sale = $this->sale();
        $other = User::factory()->create();
        $business = app(CreateBusinessAction::class)->execute(User::factory()->superAdmin()->create(), $other, ['name' => 'Other shop', 'code' => 'OTHER']);
        $branch = $business->branches->first();
        app(TenantContext::class)->setForUser($other, $business, $branch);
        $this->actingAs($other)->withSession(['tenant.business_id' => $business->id, 'tenant.branch_id' => $branch->id]);
        $this->get(route('owner.sales.documents', $sale))->assertForbidden();
        $this->postJson(route('owner.sales.documents.download', $sale))->assertForbidden();
        $this->postJson(route('owner.sales.collection-prints', $sale))->assertForbidden();
    }
}
