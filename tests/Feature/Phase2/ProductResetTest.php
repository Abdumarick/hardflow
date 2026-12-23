<?php

namespace Tests\Feature\Phase2;

use App\Actions\ChangeProductPriceAction;
use App\Actions\CreateBusinessAction;
use App\Actions\CreateProductAction;
use App\Actions\CreateQuotationAction;
use App\Actions\RecordOpeningStockAction;
use App\Actions\RequestStockAdjustmentAction;
use App\Actions\StartStockCountAction;
use App\Enums\StockStatus;
use App\Models\AuditLog;
use App\Models\Business;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Support\ProductResetBackup;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductResetTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $owner;
    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->owner = User::factory()->create();
        $this->business = app(CreateBusinessAction::class)->execute(User::factory()->superAdmin()->create(),
            $this->owner, ['name' => 'Reset Hardware', 'code' => 'RESET']);
        $branch = $this->business->branches->first();
        $this->unit = Unit::create(['business_id' => $this->business->id, 'name' => 'Piece', 'symbol' => 'pc']);
        app(TenantContext::class)->setForUser($this->owner, $this->business, $branch);
        $this->actingAs($this->owner)->withSession(['tenant.business_id' => $this->business->id, 'tenant.branch_id' => $branch->id]);
    }

    private function product(string $sku): Product
    {
        return app(CreateProductAction::class)->execute($this->owner, $this->business, [
            'name' => "Product {$sku}", 'sku' => $sku, 'barcode' => "BC-{$sku}", 'unit_id' => $this->unit->id,
        ]);
    }

    private function preview(?Product $product = null): array
    {
        $this->post(route('owner.settings.products.preview'), $product
            ? ['scope' => 'selected', 'products' => [$product->public_id]]
            : ['scope' => 'all'])->assertRedirect(route('owner.settings.products.review'));

        return ['token' => session('product_reset.token'), 'current_password' => 'password',
            'confirmation' => 'RESET PRODUCTS', 'reason' => 'Clear test inventory'];
    }

    public function test_selected_reset_removes_history_but_preserves_shared_counts_and_verified_backup(): void
    {
        $target = $this->product('TOOLS');
        $other = $this->product('KEEP');
        $branch = $this->business->branches->first();
        app(RecordOpeningStockAction::class)->execute($this->owner, $branch, $target, '30');
        app(RequestStockAdjustmentAction::class)->execute($this->owner, $branch, $target, StockStatus::Available, '33', 'Recount');
        app(ChangeProductPriceAction::class)->execute($this->owner, $target, $target->productUnits->first(), $this->business->priceLevels()->first(), '500', 'Opening price');
        $count = app(StartStockCountAction::class)->execute($this->owner, $branch);
        $this->get(route('owner.settings.index', ['tab' => 'danger']))->assertOk()->assertSeeText('Preview selected products');
        $data = $this->preview($target);
        $this->get(route('owner.settings.products.review'))->assertOk()->assertSeeText('Product TOOLS')->assertDontSeeText('Product KEEP')->assertSeeText('RESET PRODUCTS');
        $this->assertDatabaseCount('products', 2);
        $this->delete(route('owner.settings.products.reset'), $data)->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertModelMissing($target);
        $this->assertModelExists($other);
        $this->assertModelExists($count);
        $this->assertDatabaseMissing('stock_count_items', ['product_id' => $target->id]);
        $this->assertDatabaseHas('stock_count_items', ['product_id' => $other->id]);
        foreach (['product_prices', 'stock_balances', 'stock_movements', 'stock_adjustments', 'stock_adjustment_items'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $audit = AuditLog::where('action', 'products.reset')->sole();
        $this->assertSame($this->owner->id, $audit->user_id);
        $this->assertSame('Clear test inventory', $audit->reason);
        $path = $audit->old_values['backup'];
        $this->assertStringNotContainsString('Product TOOLS', Storage::disk('local')->get($path));
        $backup = json_decode(app(ProductResetBackup::class)->read($path), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($this->business->public_id, $backup['business']);
        $this->assertSame([$target->id], array_column($backup['rows']['products'], 'id'));
        $this->assertCount(1, $backup['rows']['stock_movements']);
        $this->product('TOOLS');
        $this->delete(route('owner.settings.products.reset'), $data)->assertSessionHasErrors('reset');
        $this->assertDatabaseCount('products', 2);
    }

    public function test_all_includes_inactive_products_and_invalidates_old_imports_without_affecting_other_businesses(): void
    {
        $this->product('ACTIVE');
        $this->product('OLD')->update(['is_active' => false]);
        $foreign = $this->foreignProduct();
        $count = app(StartStockCountAction::class)->execute($this->owner, $this->business->branches->first());
        $this->post(route('owner.catalogue.import'), ['file' => UploadedFile::fake()->createWithContent('test.csv', "name,sku,unit\nProduct ACTIVE,ACTIVE,pc\n")])->assertSessionHasNoErrors();
        $token = session('product_import_preview.token');
        $data = $this->preview();
        $this->delete(route('owner.settings.products.reset'), $data)->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertModelMissing($count);
        $this->assertModelExists($foreign);
        $this->assertModelExists($this->unit);
        $this->post(route('owner.catalogue.import.approve'), ['token' => $token])->assertSessionHasErrors('file');
        $this->assertDatabaseCount('products', 1);
    }

    public function test_wrong_credentials_missing_confirmation_and_expired_or_changed_previews_never_delete(): void
    {
        $product = $this->product('ONE');
        $data = $this->preview();
        $url = route('owner.settings.products.reset');
        $this->delete($url, ['current_password' => 'wrong', 'reason' => '', 'confirmation' => 'DELETE'] + $data)
            ->assertSessionHasErrors(['current_password', 'reason', 'confirmation']);
        $this->delete($url, ['token' => 'bad'] + $data)->assertSessionHasErrors('reset');
        app(RecordOpeningStockAction::class)->execute($this->owner, $this->business->branches->first(), $product, '1');
        $this->delete($url, $data)->assertSessionHasErrors('reset');
        $data = $this->preview();
        $this->travel(11)->minutes();
        $this->delete($url, $data)->assertSessionHasErrors('reset');
        $this->assertModelExists($product);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertEmpty(Storage::disk('local')->allFiles());
    }

    public function test_restore_recovers_stock_and_prices_and_cannot_replay_the_backup(): void
    {
        $target = $this->product('RESTORE');
        $branch = $this->business->branches->first();
        app(RecordOpeningStockAction::class)->execute($this->owner, $branch, $target, '30');
        app(ChangeProductPriceAction::class)->execute($this->owner, $target, $target->productUnits->first(), $this->business->priceLevels()->first(), '12.50', 'Opening price');
        $count = app(StartStockCountAction::class)->execute($this->owner, $branch);
        $this->delete(route('owner.settings.products.reset'), $this->preview())->assertSessionHasNoErrors();
        $audit = AuditLog::where('action', 'products.reset')->sole();
        $this->assertModelMissing($target);
        $this->assertModelMissing($count);
        $this->artisan('hardflow:restore-products', ['reset' => $audit->id])
            ->expectsConfirmation('Restore these products and their stock history?', 'yes')->assertSuccessful();
        $this->assertModelExists($target);
        $this->assertModelExists($count);
        $this->assertDatabaseHas('stock_balances', ['product_id' => $target->id, 'quantity' => 30]);
        $this->assertDatabaseHas('product_prices', ['amount' => 12.50]);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseHas('audit_logs', ['subject_id' => $audit->id, 'action' => 'products.restored']);
        $this->artisan('hardflow:restore-products', ['reset' => $audit->id])
            ->expectsConfirmation('Restore these products and their stock history?', 'yes')->assertFailed();
        $this->assertDatabaseCount('products', 1);
    }

    public function test_unreadable_backup_and_cancelled_review_leave_stock_in_place(): void
    {
        $target = $this->product('SAFE');
        app(RecordOpeningStockAction::class)->execute($this->owner, $this->business->branches->first(), $target, '8');
        $data = $this->preview();
        $this->get(route('owner.settings.index', ['tab' => 'danger']))->assertOk();
        $this->delete(route('owner.settings.products.reset'), $data)->assertSessionHasErrors('reset');
        $data = $this->preview();
        $this->partialMock(ProductResetBackup::class)->shouldReceive('read')->once()->andReturn('corrupt');
        $this->delete(route('owner.settings.products.reset'), $data)->assertSessionHasErrors('reset');
        $this->assertModelExists($target);
        $this->assertDatabaseCount('stock_movements', 1);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'products.reset']);
    }

    public function test_quotation_blocks_the_whole_batch_even_if_confirmation_is_submitted_directly(): void
    {
        $product = $this->product('QUOTED');
        $this->product('OTHER');
        $unit = $product->productUnits->first();
        $price = $this->business->priceLevels()->first();
        app(ChangeProductPriceAction::class)->execute($this->owner, $product, $unit, $price, '20', 'Price');
        app(CreateQuotationAction::class)->execute($this->owner, $this->business, [
            'branch_id' => $this->business->branches->first()->id, 'quotation_date' => '2026-12-20',
            'items' => [['product_unit_id' => $unit->id, 'price_level_id' => $price->id, 'quantity' => 1]],
        ]);
        app(RecordOpeningStockAction::class)->execute($this->owner, $this->business->branches->first(), $product, '4');
        $this->get(route('owner.catalogue.index'))->assertOk()
            ->assertSee('Deletion details for Product QUOTED · Protected')
            ->assertSeeText('Quotations')
            ->assertDontSee('data-confirm="Delete Product QUOTED ', false)
            ->assertDontSeeText('Preview in Danger Zone');
        $data = $this->preview();
        $this->get(route('owner.settings.products.review'))->assertOk()->assertSeeText('This reset is blocked')->assertSeeText('QUOTED')->assertDontSeeText('RESET PRODUCTS');
        $this->delete(route('owner.settings.products.reset'), $data)->assertSessionHasErrors('reset');
        $this->assertDatabaseCount('products', 2);
        $this->assertDatabaseCount('quotation_items', 1);
    }

    public function test_deletion_key_and_product_details_distinguish_unused_and_stocked_products_across_branches(): void
    {
        $unused = $this->product('UNUSED');
        $tracked = $this->product('TRACKED');
        $remote = $this->product('REMOTE');
        $branch = $this->business->branches->first();
        $other = $this->business->branches()->create(['name' => 'Second shop', 'code' => 'SECOND']);
        DB::table('stock_balances')->insert(['business_id' => $this->business->id, 'branch_id' => $other->id,
            'product_id' => $remote->id, 'stock_status' => 'available', 'quantity' => 0]);
        app(RecordOpeningStockAction::class)->execute($this->owner, $branch, $tracked, '30');

        $response = $this->get(route('owner.catalogue.index'))->assertOk()
            ->assertSeeTextInOrder(['Deletion key', 'Safe to delete', 'Requires Danger Zone', 'Protected'])
            ->assertSee('Deletion details for Product UNUSED · Safe to delete')
            ->assertSee('Deletion details for Product TRACKED · Requires Danger Zone')
            ->assertSee('Deletion details for Product REMOTE · Requires Danger Zone')
            ->assertSeeText('30 pc')->assertSeeText('Stock movements')->assertSeeText('Preview in Danger Zone')
            ->assertSee('data-confirm="Delete Product UNUSED ', false)
            ->assertDontSee('data-confirm="Delete Product TRACKED ', false);
        $statuses = $response->viewData('deletionStatuses');
        $this->assertSame([], $statuses[$unused->id]['counts']);
        $this->assertSame(1, $statuses[$tracked->id]['counts']['stock_movements']);
        $this->assertSame(1, $statuses[$remote->id]['counts']['stock_balances']);
        $this->withSession(['ui.locale' => 'sw'])->get(route('owner.catalogue.index', ['search' => 'TRACKED']))
            ->assertOk()->assertSeeText('Maana ya alama za kufuta')->assertSeeText('Mabadiliko ya stoo')
            ->assertDontSeeText('Product UNUSED');
    }

    public function test_non_owner_and_cross_tenant_selections_are_denied(): void
    {
        $product = $this->product('SAFE');
        $foreign = $this->foreignProduct();
        $this->post(route('owner.settings.products.preview'), ['scope' => 'selected', 'products' => [$foreign->public_id]])->assertSessionHasErrors('products');
        $this->post(route('owner.settings.products.preview'), ['scope' => 'selected'])->assertSessionHasErrors('products');
        $data = $this->preview();
        DB::table('user_roles')->where('user_id', $this->owner->id)->delete();
        $this->get(route('owner.settings.index', ['tab' => 'danger']))->assertForbidden();
        $this->post(route('owner.settings.products.preview'), ['scope' => 'all'])->assertForbidden();
        $this->delete(route('owner.settings.products.reset'), $data)->assertForbidden();
        $this->assertModelExists($product);
        $this->assertModelExists($foreign);
    }

    private function foreignProduct(): Product
    {
        $other = app(CreateBusinessAction::class)->execute(User::factory()->superAdmin()->create(),
            User::factory()->create(), ['name' => 'Other Shop', 'code' => 'OTHER']);

        return $other->products()->create(['name' => 'Foreign product', 'sku' => 'FOREIGN']);
    }
}
