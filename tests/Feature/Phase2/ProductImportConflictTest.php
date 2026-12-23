<?php

namespace Tests\Feature\Phase2;

use App\Actions\CreateBusinessAction;
use App\Actions\CreateProductAction;
use App\Models\Business;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductImportConflictTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $owner;
    private Unit $piece;
    private Unit $bag;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->owner = User::factory()->create();
        $this->business = app(CreateBusinessAction::class)->execute(User::factory()->superAdmin()->create(),
            $this->owner, ['name' => 'Import Hardware', 'code' => 'IMPORT']);
        $branch = $this->business->branches->first();
        $this->piece = $this->business->units()->create(['name' => 'Piece', 'symbol' => 'pc']);
        $this->bag = $this->business->units()->create(['name' => 'Bag', 'symbol' => 'bag']);
        app(TenantContext::class)->setForUser($this->owner, $this->business, $branch);
        $this->actingAs($this->owner)->withSession(['tenant.business_id' => $this->business->id, 'tenant.branch_id' => $branch->id]);
    }

    private function product(string $name, string $sku, string $barcode, ?Unit $unit = null, array $extra = []): Product
    {
        return app(CreateProductAction::class)->execute($this->owner, $this->business,
            compact('name', 'sku', 'barcode') + ['unit_id' => ($unit ?? $this->piece)->id] + $extra);
    }

    private function upload(string $csv): array
    {
        $this->from(route('owner.catalogue.index'))->post(route('owner.catalogue.import'), [
            'file' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ])->assertRedirect()->assertSessionHasNoErrors();

        return session('product_import_preview');
    }

    private function recheck(array $preview, array $choices = [], bool $undo = false): array
    {
        $this->post(route('owner.catalogue.import.recheck'), [
            'token' => $preview['token'], 'choices' => $choices, 'reset_choices' => $undo,
        ])->assertRedirect()->assertSessionHasNoErrors();

        return session('product_import_preview');
    }

    public function test_all_62_barcode_collisions_are_blocked_and_explicit_create_keeps_every_original(): void
    {
        $csv = "name,sku,barcode,unit,retail_price,opening_stock\n";
        $choices = [];
        for ($i = 1; $i <= 62; $i++) {
            $this->product("Existing product {$i}", "OLD-{$i}", "0000{$i}", $i <= 39 ? $this->piece : $this->bag);
            $csv .= "New cement {$i},NEW-{$i},0000{$i},bag,12,3\n";
            $choices[$i + 1] = ['action' => 'create'];
        }
        $preview = $this->upload($csv);
        $this->assertSame(62, $preview['blocked']);
        $this->assertSame(0, $preview['updates']);
        $this->assertCount(39, collect($preview['errors'])->filter(fn ($error) => str_contains($error['message'], 'units also differ')));
        $this->assertSame('pc', $preview['errors'][0]['comparison']['existing'][0]['unit']);
        $this->assertSame('bag', $preview['errors'][0]['comparison']['csv']['unit']);
        $this->get(route('owner.catalogue.index'))->assertOk()->assertSeeText('CSV product')->assertSeeText('Saved product')
            ->assertSeeText('New cement 1')->assertSeeText('Existing product 1')->assertSeeText('Matched by Barcode')
            ->assertSeeText('Set 62 eligible rows to new without barcodes');
        $this->post(route('owner.catalogue.import.approve'), ['token' => $preview['token']])->assertSessionHasErrors('file');
        $checked = $this->recheck($preview, $choices);
        $this->assertSame($csv, Storage::disk('local')->get($checked['path']));
        $this->assertSame(0, $checked['blocked']);
        $this->assertSame(62, $checked['new']);
        $this->assertDatabaseCount('products', 62);
        $this->get(route('owner.catalogue.index'))->assertOk()->assertSeeText('62 set to new without barcodes');
        $this->post(route('owner.catalogue.import.approve'), ['token' => $preview['token']])->assertForbidden();
        $this->post(route('owner.catalogue.import.approve'), ['token' => $checked['token']])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('products', 124);
        $this->assertSame(62, Product::whereNull('barcode')->where('sku', 'like', 'NEW-%')->count());
        $this->assertDatabaseCount('stock_balances', 62);
        $this->assertDatabaseCount('stock_adjustments', 0);
        $this->assertDatabaseCount('product_prices', 62);
        foreach (range(1, 62) as $i) {
            $this->assertDatabaseHas('products', ['sku' => "OLD-{$i}", 'name' => "Existing product {$i}", 'barcode' => "0000{$i}"]);
        }
    }

    public function test_correct_and_skip_choices_recheck_without_changing_the_saved_product_or_original_csv(): void
    {
        $pipe = $this->product('Pipe', 'PIPE', '0001');
        $cement = $this->product('Cement', 'CEM', '0002', $this->bag);
        $csv = "name,sku,barcode,unit,description\nCement,CEM,0001,bag,Corrected text\nPipe,PIPE,0002,pc,Unwanted\n";
        $preview = $this->upload($csv);
        $this->assertSame(2, $preview['blocked']);
        $this->assertCount(2, $preview['errors'][0]['comparison']['existing']);
        $this->assertFalse($preview['errors'][0]['comparison']['can_create']);
        $this->post(route('owner.catalogue.import.recheck'), ['token' => $preview['token'],
            'choices' => [2 => ['action' => 'create']]])->assertSessionHasErrors('file');
        $choices = [2 => ['action' => 'correct', 'sku' => 'CEM', 'barcode' => '0002'], 3 => ['action' => 'skip']];
        $checked = $this->recheck($preview, $choices);
        $this->assertSame(1, $checked['skipped']);
        $this->assertSame(1, $checked['updates']);
        $this->assertNull($cement->refresh()->description);
        $original = $this->recheck($checked, undo: true);
        $this->assertSame(2, $original['blocked']);
        $this->assertSame(0, $original['skipped']);
        $checked = $this->recheck($original, $choices);
        $this->post(route('owner.catalogue.import.approve'), ['token' => $checked['token']])->assertSessionHasNoErrors();
        $this->assertSame('Corrected text', $cement->refresh()->description);
        $this->assertSame('0002', $cement->barcode);
        $this->assertNull($pipe->refresh()->description);
        $this->assertSame('0001', $pipe->barcode);
        $this->assertDatabaseCount('products', 2);
    }

    public function test_real_unit_mismatch_cannot_be_relabelled_or_approved_and_all_skipped_is_not_an_import(): void
    {
        $product = $this->product('Cement', 'CEM', '001', $this->bag);
        $preview = $this->upload("name,sku,barcode,unit\nCement,CEM,001,pc\n");
        $error = $preview['errors'][0];
        $this->assertFalse($error['comparison']['can_create']);
        $this->assertStringContainsString('convert quantities and prices', $error['message']);
        $this->assertSame('SKU and barcode', $error['comparison']['existing'][0]['via']);
        $this->post(route('owner.catalogue.import.recheck'), ['token' => $preview['token'],
            'choices' => [2 => ['action' => 'correct', 'unit' => 'bag']]])->assertSessionHasErrors('choices.2');
        $checked = $this->recheck($preview, [2 => ['action' => 'skip']]);
        $this->post(route('owner.catalogue.import.approve'), ['token' => $checked['token']])->assertSessionHasErrors('file');
        $this->assertSame($this->bag->id, $product->productUnits()->first()->unit_id);
    }

    public function test_barcode_only_wrong_name_and_same_name_different_sku_are_blocked_even_when_inactive(): void
    {
        $this->product('Pipe', 'PIPE', '0001')->update(['is_active' => false]);
        $this->product('Screw', 'SCREW', '0002');
        $preview = $this->upload("name,sku,barcode,unit\nClamp,,0001,pc\nScrew,OTHER,0002,pc\n");
        $this->assertSame(2, $preview['blocked']);
        $this->assertFalse($preview['errors'][0]['comparison']['existing'][0]['active']);
        $this->assertFalse($preview['errors'][1]['comparison']['can_create']);
        $this->assertSame(0, $preview['updates']);
    }

    public function test_new_without_barcode_cannot_silently_fall_back_to_a_name_match(): void
    {
        $category = $this->business->categories()->create(['name' => 'Tools']);
        $brand = $this->business->brands()->create(['name' => 'Acme']);
        $this->product('Hammer', 'HAM', '0001', extra: ['category_id' => $category->id, 'brand_id' => $brand->id]);
        $this->product('Pipe', 'PIPE', '0002');
        $preview = $this->upload("name,barcode,unit,category,brand\nHammer,0002,pc,Tools,Acme\n");
        $this->get(route('owner.catalogue.index'))->assertOk()->assertSeeText('Use SKU HAM')
            ->assertDontSeeText('eligible rows to new without barcodes');
        $this->assertSame('0001', $preview['errors'][0]['comparison']['same_name'][0]['barcode']);
        $checked = $this->recheck($preview, [2 => ['action' => 'create']]);
        $this->assertSame(1, $checked['blocked']);
        $this->assertSame(0, $checked['updates']);
        $this->assertStringContainsString('still matches', $checked['errors'][0]['message']);
    }

    public function test_changed_match_between_review_and_approval_rolls_back_the_entire_file(): void
    {
        $preview = $this->upload("name,sku,barcode,unit,description\nFirst,FIRST,001,pc,First row\nSecond,SECOND,002,pc,Should not overwrite\n");
        $this->assertSame(2, $preview['new']);
        $saved = $this->product('Second', 'SECOND', '002');
        $this->post(route('owner.catalogue.import.approve'), ['token' => $preview['token']])->assertSessionHasErrors('file');
        $this->assertDatabaseMissing('products', ['sku' => 'FIRST']);
        $this->assertNull($saved->refresh()->description);
        $this->assertDatabaseCount('products', 1);
    }
}
