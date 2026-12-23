<?php

namespace Tests\Feature;

use App\Actions\CreateBusinessAction;
use App\Actions\CreateProductAction;
use App\Actions\RecordOpeningStockAction;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\ProductionSite;
use App\Models\Unit;
use App\Models\User;
use App\Support\ProductDeletionStatus;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductionSitesTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Branch $branch;

    private User $owner;

    private Product $product;

    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->business = app(CreateBusinessAction::class)->execute(User::factory()->superAdmin()->create(), $this->owner, [
            'code' => 'BLOCKS', 'name' => 'Block Makers',
        ]);
        $this->branch = $this->business->branches()->firstOrFail();
        app(TenantContext::class)->setForUser($this->owner, $this->business, $this->branch);
        $this->unit = Unit::create(['business_id' => $this->business->id, 'name' => 'Piece', 'symbol' => 'pc', 'allows_decimal' => false]);
        $this->product = app(CreateProductAction::class)->execute($this->owner, $this->business, [
            'name' => 'Solid 6 inch', 'unit_id' => $this->unit->id, 'is_manufactured' => true,
        ]);
        $this->actingAs($this->owner)->withSession(['tenant.business_id' => $this->business->id, 'tenant.branch_id' => $this->branch->id]);
    }

    private function siteData(string $code): array
    {
        return ['branch_id' => $this->branch->id, 'name' => 'Yard '.$code, 'code' => $code, 'supervisor_id' => $this->owner->id, 'curing_days' => 3, 'is_active' => 1];
    }

    private function site(string $code): ProductionSite
    {
        $this->post(route('owner.production.sites.store'), $this->siteData($code))->assertSessionHasNoErrors()->assertRedirect();

        return ProductionSite::where('code', $code)->sole();
    }

    private function movement(?int $from, int $to, string $qty = '100', string $cost = '500'): array
    {
        return [
            'branch_id' => $this->branch->id, 'request_id' => (string) Str::uuid(), 'product_id' => $this->product->id,
            'to' => $to, 'quantity' => $qty,
        ] + ($from === null ? ['type' => 'opening', 'unit_cost' => $cost] : ['type' => 'transfer', 'from' => $from]);
    }

    private function daily(ProductionSite $site, int $qty): array
    {
        return ['branch_id' => $this->branch->id, 'request_id' => (string) Str::uuid(), 'site_id' => $site->id,
            'product_id' => $this->product->id, 'produced' => $qty];
    }

    public function test_daily_additions_remember_the_last_site_allow_multiple_runs_and_prevent_replays(): void
    {
        $this->site('A');
        $site = $this->site('B');
        $url = route('owner.production.batches.store');
        $first = $this->daily($site, 500) + ['damaged' => '20', 'note' => 'Morning run'];
        $this->post($url, $first)->assertSessionHasNoErrors()->assertRedirect(route('owner.production.index'));
        $this->post($url, $first)->assertSessionHasErrors('request_id');
        $this->post($url, $this->daily($site, 300))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('production_batches', 2);
        $this->assertDatabaseCount('production_stocks', 0);
        $this->assertDatabaseCount('stock_balances', 0);
        $this->assertDatabaseCount('production_movements', 0);
        $key = $site->id.'-'.$this->product->id;
        $this->get(route('owner.production.index'))->assertOk()->assertSeeText('Add blocks')->assertSeeText('Morning run')
            ->assertViewHas('lastBatch', fn ($batch) => $batch->site_id === $site->id)
            ->assertViewHas('todayTotals', fn ($totals) => $totals[$key] === [800, 20])
            ->assertViewHas('dueCount', 0)->assertViewHas('pendingCount', 2);
        $this->assertSame('protected', app(ProductDeletionStatus::class)->forProducts($this->business, collect([$this->product->id]))[$this->product->id]['status']);
        $this->put(route('owner.production.sites.update', $site), array_replace($this->siteData('B'), ['is_active' => 0]))
            ->assertSessionHasErrors('is_active');
        $this->put(route('owner.catalogue.products.active', $this->product), ['is_active' => 0, 'reason' => 'Discontinued'])
            ->assertSessionHasErrors('is_active');
    }

    public function test_inspection_uses_the_original_curing_period_and_posts_only_good_blocks_once(): void
    {
        $site = $this->site('A');
        $this->post(route('owner.production.movements.store'), $this->movement(null, $site->id, '100', '400'))->assertSessionHasNoErrors();
        $this->post(route('owner.production.batches.store'), $this->daily($site, 110) + ['damaged' => 6])->assertSessionHasNoErrors();
        $batch = ProductionBatch::sole();
        $this->assertSame(now($this->business->timezone)->addDays(3)->toDateString(), $batch->review_on->toDateString());
        $site->update(['curing_days' => 1]);
        $review = route('owner.production.batches.inspect', $batch);
        $data = ['branch_id' => $this->branch->id, 'rejected' => '4', 'unit_cost' => '600'];
        $this->travel(2)->days();
        $this->post($review, $data)->assertSessionHasErrors('batch');
        $this->travel(1)->day();
        $this->get(route('owner.production.index'))->assertOk()->assertSeeText('Inspect batch')->assertViewHas('dueCount', 1);
        $this->post($review, array_replace($data, ['rejected' => 105]))->assertSessionHasErrors('rejected');
        $this->post($review, array_replace($data, ['unit_cost' => null]))->assertSessionHasErrors('unit_cost');
        $this->post($review, $data)->assertSessionHasNoErrors();
        $this->post($review, $data)->assertSessionHasErrors('batch');
        $this->assertDatabaseHas('production_stocks', ['site_id' => $site->id, 'quantity' => 200, 'average_cost' => 500]);
        $this->assertDatabaseHas('production_movements', ['type' => 'production', 'quantity' => 100, 'unit_cost' => 600]);
        $this->assertDatabaseCount('production_movements', 2);
        $this->assertDatabaseCount('stock_balances', 0);
        $this->get(route('owner.production.index'))->assertOk()->assertViewHas('pendingCount', 0)->assertSeeText('Approved');
    }

    public function test_daily_input_is_branch_scoped_and_damaged_or_rejected_batches_never_become_stock(): void
    {
        $site = $this->site('MAIN');
        $url = route('owner.production.batches.store');
        $this->post($url, $this->daily($site, 12) + ['damaged' => 13])->assertSessionHasErrors('damaged');
        $this->post($url, $this->daily($site, 0))->assertSessionHasErrors('produced');
        $this->post($url, $this->daily($site, 12) + ['produced_on' => now()->addDays(2)->toDateString()])->assertSessionHasErrors('produced_on');
        $other = $this->business->branches()->create(['name' => 'Other', 'code' => 'OTHER']);
        $away = $other->productionSites()->create(['business_id' => $this->business->id, 'name' => 'Yard', 'code' => 'Y']);
        $this->post($url, $this->daily($away, 2))->assertSessionHasErrors('site_id');
        $this->assertDatabaseCount('production_batches', 0);
        $this->post($url, $this->daily($site, 12) + ['damaged' => 12])->assertSessionHasNoErrors();
        $this->post($url, $this->daily($site, 10) + ['produced_on' => now($this->business->timezone)->subDays(3)->toDateString()])->assertSessionHasNoErrors();
        $batch = ProductionBatch::pending()->sole();
        $this->post(route('owner.production.batches.inspect', $batch), ['branch_id' => $this->branch->id, 'rejected' => '10'])->assertSessionHasNoErrors();
        $this->assertSame(0, ProductionBatch::pending()->count());
        $this->assertDatabaseCount('production_stocks', 0);
        $this->assertDatabaseCount('production_movements', 0);
    }

    public function test_multiple_sites_share_a_catalogue_and_branch_total_without_duplicating_pos_stock(): void
    {
        $this->get(route('owner.production.index'))->assertOk()->assertSeeText('Production sites');
        $a = $this->site('A');
        $b = $this->site('B');
        $url = route('owner.production.movements.store');
        $this->post($url, $this->movement(null, $a->id))->assertSessionHasNoErrors();
        $this->post($url, $this->movement(null, $b->id, '50', '600'))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('stock_balances', 0);
        $this->post($url, $this->movement($a->id, $b->id, '50'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('production_stocks', ['site_id' => $b->id, 'quantity' => 100, 'average_cost' => 550]);
        $this->assertDatabaseHas('production_stocks', ['site_id' => $a->id, 'quantity' => 50, 'average_cost' => 500]);
        $this->get(route('owner.production.index'))->assertOk()->assertSeeText('Yard A')->assertSeeText('Yard B')
            ->assertSeeText('Solid 6 inch')->assertSeeText('150')->assertSeeText('Transfer stock');
        $this->assertDatabaseCount('products', 1);
        $states = app(ProductDeletionStatus::class)->forProducts($this->business, collect([$this->product->id]));
        $this->assertSame('protected', $states[$this->product->id]['status']);
    }

    public function test_store_transfers_carry_cost_and_cannot_be_replayed_or_overdrawn(): void
    {
        $site = $this->site('A');
        app(RecordOpeningStockAction::class)->execute($this->owner, $this->branch, $this->product, '50', unitCost: '300');
        $url = route('owner.production.movements.store');
        $this->post($url, $this->movement(null, $site->id))->assertSessionHasNoErrors();
        $transfer = $this->movement($site->id, 0, '50');
        $this->post($url, $transfer)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('stock_balances', ['quantity' => 100, 'average_cost' => 400]);
        $this->post($url, $transfer)->assertSessionHasErrors('request_id');
        $this->post($url, $this->movement($site->id, 0, '51'))->assertSessionHasErrors('quantity');
        $this->post($url, $this->movement(0, $site->id, '101'))->assertSessionHasErrors('quantity');
        $this->post($url, $this->movement(0, $site->id, '50'))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('stock_balances', ['quantity' => 50, 'average_cost' => 400]);
        $this->assertDatabaseHas('production_stocks', ['site_id' => $site->id, 'quantity' => 100, 'average_cost' => 450]);
        $this->assertDatabaseHas('stock_movements', ['movement_type' => 'transfer_out', 'quantity_delta' => -50]);
        $this->assertDatabaseHas('stock_movements', ['movement_type' => 'transfer_in', 'quantity_delta' => 50]);
        $this->assertDatabaseCount('production_movements', 3);
    }

    public function test_opening_rules_and_site_closure_protect_stock(): void
    {
        $site = $this->site('A');
        $url = route('owner.production.movements.store');
        $this->post($url, $this->movement(null, $site->id, '1.5'))->assertSessionHasErrors('quantity');
        $this->post($url, $this->movement(null, $site->id))->assertSessionHasNoErrors();
        $this->post($url, $this->movement(null, $site->id))->assertSessionHasErrors('to');
        $this->post($url, $this->movement($site->id, $site->id))->assertSessionHasErrors('to');
        $update = route('owner.production.sites.update', $site);
        $closed = array_replace($this->siteData('A'), ['is_active' => 0]);
        $this->put($update, $closed)->assertSessionHasErrors('is_active');
        $this->put(route('owner.catalogue.products.active', $this->product), ['is_active' => 0, 'reason' => 'Discontinued'])->assertSessionHasErrors('is_active');
        $this->post($url, $this->movement($site->id, 0))->assertSessionHasNoErrors();
        $this->put($update, $closed)->assertSessionHasNoErrors();
        $this->assertFalse($site->fresh()->is_active);
        $this->post($url, $this->movement(0, $site->id))->assertSessionHasErrors('to');
    }

    public function test_cross_branch_access_and_unassigned_staff_are_rejected(): void
    {
        $other = $this->business->branches()->create(['name' => 'Second', 'code' => 'SECOND']);
        $away = $other->productionSites()->create(['business_id' => $this->business->id, 'name' => 'Other Yard', 'code' => 'OTHER']);
        $this->get(route('owner.production.index'))->assertOk()->assertDontSeeText('Other Yard');
        $this->put(route('owner.production.sites.update', $away), $this->siteData('AWAY'))->assertNotFound();
        $this->post(route('owner.production.sites.store'), array_replace($this->siteData('B'), ['supervisor_id' => User::factory()->create()->id]))
            ->assertSessionHasErrors('supervisor_id');
        $this->post(route('owner.production.movements.store'), $this->movement(null, $away->id))->assertSessionHasErrors('to');
        $this->assertDatabaseCount('production_movements', 0);
    }

    public function test_catalogue_labels_manufactured_products_and_rejects_regular_stock_at_sites(): void
    {
        $site = $this->site('A');
        $this->get(route('owner.production.index'))->assertSeeText('Create Blocks (Tofali) category');
        $this->post(route('owner.catalogue.categories.store'), ['name' => 'Blocks (Tofali)'])->assertSessionHasNoErrors();
        $this->get(route('owner.production.index'))->assertOk()->assertDontSeeText('Create Blocks (Tofali) category')
            ->assertViewHas('blockCategory', fn ($category) => $category->name === 'Blocks (Tofali)');
        $this->get(route('owner.catalogue.index'))->assertOk()->assertSeeText('Manufactured')->assertSee(route('owner.production.index'));
        $category = Category::where('business_id', $this->business->id)->where('name', 'Blocks (Tofali)')->sole();
        $this->get(route('owner.catalogue.index', ['create' => 'product', 'manufactured' => 1, 'category_id' => $category->id]))
            ->assertOk()->assertSee('name="is_manufactured" value="1" checked', false)
            ->assertSee('value="'.$category->id.'" selected>Blocks (Tofali)', false);
        $data = ['name' => 'Hollow block', 'unit_id' => $this->unit->id, 'is_manufactured' => 1, 'category_id' => $category->id];
        $this->post(route('owner.catalogue.products.store'), $data)->assertSessionHasErrors('is_stock_tracked');
        $this->post(route('owner.catalogue.products.store'), $data + ['is_stock_tracked' => 1, 'return_to_production' => 1])
            ->assertSessionHasNoErrors()->assertRedirect(route('owner.production.index'));
        $this->assertDatabaseHas('products', ['name' => 'Hollow block', 'is_manufactured' => 1, 'category_id' => $category->id]);
        $this->put(route('owner.catalogue.products.update', $this->product), [
            'name' => $this->product->name, 'sku' => $this->product->sku, 'is_stock_tracked' => 1, 'is_manufactured' => 0,
        ])->assertSessionHasNoErrors();
        $this->post(route('owner.production.movements.store'), $this->movement(null, $site->id))->assertSessionHasErrors('product_id');
    }

    public function test_selling_panel_shows_unpriced_blocks_in_their_category_and_keeps_stock_locations_separate(): void
    {
        $site = $this->site('A');
        $parent = Category::create(['business_id' => $this->business->id, 'name' => 'Building materials']);
        $blocks = Category::create(['business_id' => $this->business->id, 'name' => 'Blocks (Tofali)', 'parent_id' => $parent->id]);
        Category::create(['business_id' => $this->business->id, 'name' => 'Electrical']);
        $this->product->update(['category_id' => $blocks->id, 'name' => 'matofari']);
        $this->post(route('owner.production.movements.store'), $this->movement(null, $site->id, '500'))->assertSessionHasNoErrors();
        $this->post(route('owner.production.batches.store'), $this->daily($site, 1000))->assertSessionHasNoErrors();
        app(RecordOpeningStockAction::class)->execute($this->owner, $this->branch, $this->product, '25', unitCost: '500');
        $response = $this->get(route('owner.sales.index'))->assertOk()->assertSeeText('Building materials / Blocks (Tofali)')
            ->assertSeeText('Electrical')->assertSeeText('Set selling price')->assertSee('product in filteredProducts', false);
        $item = $response->viewData('posProducts')->sole();
        $this->assertSame([$blocks->id, $parent->id], $item['category_ids']);
        $this->assertSame('matofari', $item['name']);
        $this->assertNull($item['price']);
        $this->assertSame(25.0, $item['stock']);
        $this->assertSame(500.0, $item['site_stock']);
        $this->assertSame(1000.0, $item['curing']);
        $input = [
            'branch_id' => $this->branch->id, 'product_unit_id' => $item['product_unit_id'],
            'price_level_id' => $this->business->priceLevels()->where('is_default', true)->firstOrFail()->id,
        ];
        $this->postJson($item['price_url'], $input + ['amount' => '400'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson($item['price_url'], $input + ['amount' => '650'])->assertOk()->assertJsonPath('amount', 650);
        $this->postJson($item['price_url'], $input + ['amount' => '700'])->assertUnprocessable();
        $this->assertDatabaseCount('product_prices', 1);
        $this->get(route('owner.sales.index'))->assertViewHas('posProducts', fn ($products) => $products->sole()['price'] === 650.0);
        $line = ['product_unit_id' => $input['product_unit_id'], 'price_level_id' => $input['price_level_id']];
        $this->post(route('owner.sales.store'), ['items' => [$line + ['quantity' => 26]]])->assertSessionHasErrors('items.0.quantity');
        $this->post(route('owner.sales.store'), ['items' => [$line + ['quantity' => 25]]])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('sale_items', ['product_id' => $this->product->id, 'quantity' => 25, 'applied_unit_price' => 650]);
    }

    public function test_sales_staff_without_pricing_permission_can_find_unpriced_products_but_cannot_set_prices(): void
    {
        $role = $this->business->roles()->where('slug', 'owner')->sole();
        $role->permissions()->detach($role->permissions()->where('slug', 'products.change_price')->pluck('permissions.id'));
        $this->actingAs($this->owner->fresh());
        $this->get(route('owner.sales.index'))->assertOk()->assertSeeText('Uncategorized')
            ->assertDontSeeText('Set selling price')->assertViewHas('posProducts', fn ($products) => $products->sole()['price_url'] === null);
        $this->postJson(route('owner.sales.initial-price', $this->product), [])->assertForbidden();
        $this->assertDatabaseCount('product_prices', 0);
        $this->get(route('owner.catalogue.index'))->assertOk()->assertDontSee('input.form.requestSubmit()', false);
    }

    public function test_read_only_staff_cannot_set_up_sites_or_change_balances(): void
    {
        $site = $this->site('MAIN');
        $role = $this->business->roles()->where('slug', 'owner')->sole();
        $role->permissions()->detach($role->permissions()->whereIn('slug', [
            'branches.update', 'inventory.opening', 'inventory.adjust.approve', 'inventory.receive', 'sales.view_profit',
        ])->pluck('permissions.id'));
        $this->actingAs($this->owner->fresh());
        $this->get(route('owner.production.index'))->assertOk()->assertDontSeeText('Add site')->assertDontSeeText('Opening stock');
        $this->post(route('owner.production.sites.store'), $this->siteData('NEW'))->assertForbidden();
        $this->post(route('owner.production.batches.store'), $this->daily($site, 100))->assertForbidden();
        $this->post(route('owner.production.movements.store'), $this->movement(null, $site->id))->assertForbidden();
        $this->post(route('owner.production.movements.store'), $this->movement(0, $site->id))->assertForbidden();
        $this->assertDatabaseCount('production_movements', 0);
    }
}
