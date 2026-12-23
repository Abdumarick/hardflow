<?php

namespace App\Http\Controllers\Owner;

use App\Actions\AnalyseProductCsvAction;
use App\Actions\AssignProductUnitAction;
use App\Actions\ChangeProductPriceAction;
use App\Actions\CreateProductAction;
use App\Actions\DeleteProductAction;
use App\Actions\ImportProductsFromCsvAction;
use App\Actions\UpdateCategoryAction;
use App\Actions\UpdateProductAction;
use App\Enums\PermissionName;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Business;
use App\Models\Category;
use App\Models\PriceLevel;
use App\Models\Product;
use App\Models\ProductBranchSetting;
use App\Models\ProductUnit;
use App\Models\StockBalance;
use App\Models\Unit;
use App\Support\ProductDeletionStatus;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CatalogueController extends Controller
{
    public function index(Request $request, TenantContext $tenant, ProductDeletionStatus $deletion): View
    {
        Gate::authorize('viewAny', Product::class);
        $business = $tenant->businessOrFail();

        $pending = $request->session()->get('product_import_preview');
        if (($pending['business_id'] ?? null) === $business->id && $this->predatesReset($pending)) {
            $this->discardPendingImport($request);
            $request->session()->now('status', 'The catalogue was reset. Upload the CSV again to review it against the current products.');
        }

        $branch = $tenant->branch();
        $query = Product::query()->where('business_id', $business->id)
            ->with(['category', 'brand', 'productUnits.unit', 'productUnits.prices.priceLevel'])
            ->withSum(['stockBalances as available_stock' => fn ($stock) => $stock->when($branch, fn ($q) => $q->where('branch_id', $branch->id))->where('stock_status', 'available')], 'quantity')
            ->withAvg(['stockBalances as average_cost' => fn ($stock) => $stock->when($branch, fn ($q) => $q->where('branch_id', $branch->id))->where('stock_status', 'available')], 'average_cost')
            ->with(['branchSettings' => fn ($settings) => $settings->when($branch, fn ($q) => $q->where('branch_id', $branch->id))])
            ->search($request->string('search')->toString())
            ->when($request->integer('category'), fn ($q, $id) => $q->where('category_id', $id))
            ->when($request->integer('brand'), fn ($q, $id) => $q->where('brand_id', $id))
            ->when($request->filled('status'), fn ($q) => $q->where('is_active', $request->string('status')->toString() === 'active'))
            ->when($request->integer('price_level'), fn ($q, $id) => $q->whereHas('productUnits.prices', fn ($prices) => $prices->where('price_level_id', $id)->where('is_active', true)))
            ->orderBy('name');

        $allProducts = Product::query()->where('business_id', $business->id);
        $totalProducts = (clone $allProducts)->count();
        $activeProducts = (clone $allProducts)->where('is_active', true)->count();
        $stockRows = $branch ? StockBalance::query()->where('branch_id', $branch->id)->where('stock_status', 'available')->get()->keyBy('product_id') : collect();
        $minimums = $branch ? ProductBranchSetting::query()->where('branch_id', $branch->id)->pluck('minimum_stock', 'product_id') : collect();
        $lowStockProducts = $minimums->filter(fn ($minimum, $productId) => (float) ($stockRows->get($productId)?->quantity ?? 0) <= (float) $minimum)->count();
        $stockValue = $stockRows->sum(fn ($stock) => (float) $stock->quantity * (float) $stock->average_cost);
        if ($request->filled('stock_status')) {
            $matchingIds = (clone $allProducts)->pluck('id')->filter(function ($productId) use ($request, $stockRows, $minimums): bool {
                $quantity = (float) ($stockRows->get($productId)?->quantity ?? 0);
                $minimum = (float) ($minimums->get($productId) ?? 0);

                return match ($request->string('stock_status')->toString()) {
                    'out' => $quantity <= 0,
                    'low' => $quantity > 0 && $minimum > 0 && $quantity <= $minimum,
                    'in' => $quantity > 0 && ($minimum <= 0 || $quantity > $minimum),
                    default => true,
                };
            });
            $query->whereIn('id', $matchingIds);
        }

        $perPage = $request->integer('per_page');
        $products = $query->paginate(in_array($perPage, [10, 15, 25, 50, 100], true) ? $perPage : 15)->withQueryString();

        return view('owner.catalogue.index', [
            'business' => $business,
            'branch' => $branch,
            'products' => $products,
            'deletionStatuses' => $deletion->forProducts($business, $products->getCollection()->pluck('id')),
            'canResetProducts' => $request->user()->can('resetProducts', $business),
            'canUpdateProducts' => $request->user()->hasPermissionInBusiness(PermissionName::ProductsUpdate, $business),
            'productMetrics' => compact('totalProducts', 'activeProducts', 'lowStockProducts', 'stockValue'),
            ...$this->editorOptions($business),
            'importPreview' => $request->session()->get('product_import_preview'),
        ]);
    }

    private function editorOptions(Business $business): array
    {
        return [
            'categories' => Category::query()->where('business_id', $business->id)->with('parent')->orderBy('name')->get(),
            'brands' => Brand::query()->where('business_id', $business->id)->orderBy('name')->get(),
            'units' => Unit::query()->where('business_id', $business->id)->orderBy('name')->get(),
            'priceLevels' => PriceLevel::query()->where('business_id', $business->id)->orderBy('name')->get(),
        ];
    }

    public function manageProduct(Request $request, Product $product, TenantContext $tenant): View|RedirectResponse
    {
        Gate::authorize('view', $product);
        $business = $tenant->businessOrFail();
        $branch = $tenant->branch();
        $catalogue = Product::where('business_id', $business->id);
        $search = trim($request->string('search')->toString());
        $matches = null;
        if ($search !== '') {
            $matches = (clone $catalogue)->search($search)->orderBy('name')->orderBy('id')
                ->paginate(10, ['id', 'public_id', 'name', 'sku', 'barcode'])->withQueryString();
            if ($matches->total() === 1 && $matches->first()) {
                return redirect()->route('owner.catalogue.products.manage', $matches->first());
            }
        }

        // The ID breaks ties between products that share the same name.
        $neighbor = function (string $direction) use ($product, $catalogue) {
            $operator = $direction === 'asc' ? '>' : '<';

            return (clone $catalogue)->where(fn ($q) => $q->where('name', $operator, $product->name)
                ->orWhere(fn ($same) => $same->where('name', $product->name)->where('id', $operator, $product->id)))
                ->orderBy('name', $direction)->orderBy('id', $direction)->first(['public_id', 'name', 'sku']);
        };
        $previous = $neighbor('desc');
        $next = $neighbor('asc');
        $product->load('productUnits.unit', 'productUnits.prices.priceLevel');

        return view('owner.catalogue.manage', compact('business', 'branch', 'product', 'previous', 'next', 'search', 'matches')
            + $this->editorOptions($business));
    }

    public function import(Request $request, TenantContext $tenant, AnalyseProductCsvAction $action): RedirectResponse
    {
        Gate::authorize('create', Product::class);
        $file = $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:5120']])['file'];
        $business = $tenant->businessOrFail();
        $resetId = $this->latestReset($business->id);
        $analysis = $action->execute($request->user(), $business, $file, $tenant->branchId());
        $disk = Storage::disk('local');
        $path = $file->storeAs('product-imports', Str::uuid().'.csv', 'local');
        if (! $path || ! is_file($disk->path($path)) || ! is_readable($disk->path($path))
            || filesize($disk->path($path)) !== $file->getSize()) {
            if ($path) {
                $disk->delete($path);
            }
            throw ValidationException::withMessages(['file' => __('catalogue.import_storage_error')]);
        }
        $this->discardPendingImport($request);
        $request->session()->put('product_import_preview', $analysis + [
            'reset_id' => $resetId,
            'token' => (string) Str::uuid(),
            'path' => $path,
            'filename' => $file->getClientOriginalName(),
            'business_id' => $business->id,
            'branch_id' => $tenant->branchId(),
            'user_id' => $request->user()->id,
        ]);

        return back()->with('status', 'CSV analysed. Review the summary before approving the import.');
    }

    public function recheckImport(Request $request, TenantContext $tenant, AnalyseProductCsvAction $action): RedirectResponse
    {
        Gate::authorize('create', Product::class);
        $preview = $this->pendingImportOrFail($request, $tenant);
        $data = $request->validate([
            'reset_choices' => ['sometimes', 'boolean'],
            'choices' => ['sometimes', 'array', 'max:100'],
            'choices.*' => ['array:action,sku,barcode'],
            'choices.*.action' => ['required', Rule::in(['keep', 'create', 'correct', 'skip'])],
            'choices.*.sku' => ['nullable', 'string', 'max:255'],
            'choices.*.barcode' => ['nullable', 'string', 'max:255'],
        ]);
        $decisions = $preview['decisions'] ?? [];
        $errors = collect($preview['errors'])->keyBy('row');
        foreach ($data['choices'] ?? [] as $line => $choice) {
            $error = $errors->get($line);
            $comparison = $error['comparison'] ?? null;
            if (! $error || ($choice['action'] === 'create' && ! ($comparison['can_create'] ?? false))
                || ($choice['action'] === 'correct' && ! $comparison)) {
                throw ValidationException::withMessages(['file' => 'Choose a valid action for a row in this review.']);
            }
            if ($choice['action'] === 'keep') {
                continue;
            }
            $decisions[$line] = ['action' => $choice['action']];
            if ($choice['action'] === 'create') {
                $decisions[$line]['sku'] = $comparison['csv']['sku'];
            } elseif ($choice['action'] === 'correct') {
                if (blank($choice['sku'] ?? null) && blank($choice['barcode'] ?? null)) {
                    throw ValidationException::withMessages(['file' => "Row {$line} needs a corrected SKU or barcode."]);
                }
                $decisions[$line]['sku'] = trim($choice['sku'] ?? '');
                $decisions[$line]['barcode'] = trim($choice['barcode'] ?? '');
            }
        }
        $preview['decisions'] = $request->boolean('reset_choices') ? [] : $decisions;
        $this->refreshPendingImport($request, $tenant, $action, $preview);

        return back()->with('status', 'CSV rechecked. Review the results before approving.');
    }

    public function approveImport(Request $request, TenantContext $tenant, ImportProductsFromCsvAction $action): RedirectResponse
    {
        Gate::authorize('create', Product::class);
        $preview = $this->pendingImportOrFail($request, $tenant);
        if ($preview['blocked'] > 0 || ($preview['skipped'] ?? 0) >= $preview['total'] || ! isset($preview['match_digest'])) {
            throw ValidationException::withMessages(['file' => 'Recheck the CSV and resolve blocked rows before approval. At least one row must remain.']);
        }
        $file = $this->pendingImportFile($request, $preview);
        $summary = $action->execute($request->user(), $tenant->businessOrFail(), $file, $preview);
        $this->discardPendingImport($request);

        return back()->with('status', "CSV approved: {$summary['created']} created, {$summary['updated']} updated, {$summary['unchanged']} already current, {$preview['skipped']} skipped".($summary['adjustments'] ? ", {$summary['adjustments']} quantity adjustments sent for approval." : '.'));
    }

    public function rejectImport(Request $request, TenantContext $tenant): RedirectResponse
    {
        Gate::authorize('create', Product::class);
        $this->pendingImportOrFail($request, $tenant);
        $this->discardPendingImport($request);

        return back()->with('status', 'The pending CSV import was rejected. No products were created.');
    }

    public function storeImportUnit(Request $request, TenantContext $tenant, AnalyseProductCsvAction $action): RedirectResponse
    {
        Gate::authorize('create', Product::class);
        $preview = $this->pendingImportOrFail($request, $tenant);
        $business = $this->authorizeReferenceUpdate($request, $tenant);
        $this->pendingImportFile($request, $preview);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('units')->where('business_id', $business->id)],
            'symbol' => ['required', 'string', 'max:20', Rule::unique('units')->where('business_id', $business->id)],
        ]);
        $unit = Unit::query()->create($data + ['business_id' => $business->id, 'allows_decimal' => $request->boolean('allows_decimal')]);
        $this->audit($request, $business->id, 'unit.created_from_csv_import', $unit, ['name' => $unit->name, 'symbol' => $unit->symbol]);

        $this->refreshPendingImport($request, $tenant, $action, $preview);

        return back()->with('status', "Unit '{$unit->name}' registered. The saved CSV was checked again.");
    }

    public function continueImportWithMissingUnits(Request $request, TenantContext $tenant, AnalyseProductCsvAction $analysisAction, ImportProductsFromCsvAction $importAction): RedirectResponse
    {
        Gate::authorize('create', Product::class);
        $preview = $this->pendingImportOrFail($request, $tenant);
        $business = $this->authorizeReferenceUpdate($request, $tenant);
        $this->pendingImportFile($request, $preview);
        $missingUnits = collect($preview['missing_references']['units'] ?? [])->filter(fn ($unit) => is_string($unit) && filled($unit))->values();
        abort_if($missingUnits->isEmpty(), 422, 'There are no missing units to register for this import.');

        $registered = $this->registerMissingImportUnits($request, $business, $missingUnits->all());
        $this->refreshPendingImport($request, $tenant, $analysisAction, $preview);
        $preview = $request->session()->get('product_import_preview');

        if ($preview['blocked'] > 0 || $preview['decisions'] !== [] || $preview['updates'] > 0) {
            return back()->with('status', "{$registered} missing unit(s) were registered. Review the checked rows before approval.");
        }

        $file = $this->pendingImportFile($request, $preview);
        $summary = $importAction->execute($request->user(), $business, $file, $preview);
        $this->discardPendingImport($request);

        return back()->with('status', "CSV continued: {$registered} missing unit(s) registered; {$summary['created']} created, {$summary['updated']} updated, {$summary['unchanged']} already current.");
    }

    public function export(Request $request, TenantContext $tenant): StreamedResponse
    {
        Gate::authorize('viewAny', Product::class);
        $business = $tenant->businessOrFail();
        $selected = collect(explode(',', $request->string('products')->toString()))->filter()->take(500);
        $products = Product::query()->where('business_id', $business->id)
            ->when($selected->isNotEmpty(), fn ($query) => $query->whereIn('public_id', $selected))
            ->with(['category', 'brand', 'productUnits.unit', 'productUnits.prices.priceLevel'])->orderBy('name')->get();

        return response()->streamDownload(function () use ($business, $products): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, [$business->name]);
            fputcsv($output, ['HardFlow']);
            fputcsv($output, []);
            fputcsv($output, ['name', 'sku', 'barcode', 'category', 'brand', 'unit', 'retail_price', 'wholesale_price', 'description']);
            foreach ($products as $product) {
                $unit = $product->productUnits->firstWhere('is_base', true);
                $price = fn (string $code) => $unit?->prices->first(fn ($item) => $item->is_active && $item->priceLevel->code === $code)?->amount;
                fputcsv($output, array_map($this->csvSafe(...), [$product->name, $product->sku, $product->barcode, $product->category?->name, $product->brand?->name, $unit?->unit->symbol, $price('RETAIL'), $price('WHOLESALE'), $product->description]));
            }
            fclose($output);
        }, 'hardflow-products-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function importTemplate(): StreamedResponse
    {
        Gate::authorize('create', Product::class);

        return response()->streamDownload(function (): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['name', 'sku', 'barcode', 'category', 'brand', 'unit', 'retail_price', 'wholesale_price', 'buying_price', 'opening_stock', 'minimum_stock', 'description']);
            fputcsv($output, ['Portland Cement 50kg', 'CEM-50', '6001234560001', 'Cement', 'Bamburi', 'bag', '28500', '27000', '25000', '50', '10', 'Example row - remove before importing']);
            fclose($output);
        }, 'hardflow-product-import-template.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function csvSafe(mixed $value): mixed
    {
        $value = (string) ($value ?? '');

        return preg_match('/^[=+\-@]/', $value) ? "'".$value : $value;
    }

    /** @return array<string,mixed> */
    private function pendingImportOrFail(Request $request, TenantContext $tenant): array
    {
        $preview = $request->session()->get('product_import_preview');
        if ($preview === null) {
            throw ValidationException::withMessages(['file' => __('catalogue.import_expired')]);
        }
        abort_unless(is_array($preview)
            && hash_equals((string) ($preview['token'] ?? ''), $request->string('token')->toString())
            && (int) ($preview['business_id'] ?? 0) === $tenant->businessId()
            && (int) ($preview['branch_id'] ?? 0) === (int) $tenant->branchId()
            && (int) ($preview['user_id'] ?? 0) === $request->user()->id, 403);

        if ($this->predatesReset($preview)) {
            $this->discardPendingImport($request);
            throw ValidationException::withMessages(['file' => 'The catalogue was reset. Upload the CSV again before approval.']);
        }

        return $preview;
    }

    private function predatesReset(array $preview): bool
    {
        return ($preview['reset_id'] ?? null) !== $this->latestReset($preview['business_id']);
    }

    private function latestReset(int $businessId): ?int
    {
        return AuditLog::query()->where('business_id', $businessId)->whereIn('action', ['products.reset', 'products.restored'])->max('id');
    }

    private function discardPendingImport(Request $request): void
    {
        $preview = $request->session()->pull('product_import_preview');
        if (is_array($preview) && ! empty($preview['path'])) {
            Storage::disk('local')->delete($preview['path']);
        }
    }

    private function pendingImportFile(Request $request, array $preview): UploadedFile
    {
        $path = ! empty($preview['path']) ? Storage::disk('local')->path($preview['path']) : null;
        if (! $path || ! is_file($path) || ! is_readable($path)) {
            $request->session()->forget('product_import_preview');
            throw ValidationException::withMessages(['file' => __('catalogue.import_expired')]);
        }

        return new UploadedFile($path, $preview['filename'], 'text/csv', null, true);
    }

    /** @param array<string,mixed> $preview */
    private function refreshPendingImport(Request $request, TenantContext $tenant, AnalyseProductCsvAction $action, array $preview): void
    {
        $file = $this->pendingImportFile($request, $preview);
        $analysis = $action->execute($request->user(), $tenant->businessOrFail(), $file, $tenant->branchId(), $preview['decisions'] ?? []);
        $request->session()->put('product_import_preview', array_merge($preview, $analysis, ['token' => (string) Str::uuid()]));
    }

    /** @param list<string> $missingUnits */
    private function registerMissingImportUnits(Request $request, Business $business, array $missingUnits): int
    {
        return DB::transaction(function () use ($request, $business, $missingUnits): int {
            $registered = 0;
            foreach ($missingUnits as $name) {
                if (Unit::query()->where('business_id', $business->id)->where('name', $name)->exists()) {
                    continue;
                }
                $baseSymbol = Str::limit(Str::slug($name), 20, '') ?: 'unit';
                $symbol = $baseSymbol;
                $number = 2;
                while (Unit::query()->where('business_id', $business->id)->where('symbol', $symbol)->exists()) {
                    $suffix = '-'.$number++;
                    $symbol = Str::limit($baseSymbol, 20 - strlen($suffix), '').$suffix;
                }
                $unit = Unit::query()->create(['business_id' => $business->id, 'name' => $name, 'symbol' => $symbol, 'allows_decimal' => false]);
                $this->audit($request, $business->id, 'unit.created_from_csv_import', $unit, ['name' => $unit->name, 'symbol' => $unit->symbol]);
                $registered++;
            }

            return $registered;
        });
    }

    public function storeCategory(Request $request, TenantContext $tenant): RedirectResponse
    {
        $business = $this->authorizeReferenceUpdate($request, $tenant);
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'parent_id' => ['nullable', 'integer'], 'description' => ['nullable', 'string', 'max:2000']]);
        if ($data['parent_id'] ?? null) {
            Category::query()->where('business_id', $business->id)->findOrFail($data['parent_id']);
        }
        $duplicate = Category::query()->where('business_id', $business->id)->where('name', trim($data['name']))
            ->where(fn ($query) => isset($data['parent_id']) ? $query->where('parent_id', $data['parent_id']) : $query->whereNull('parent_id'))->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['name' => 'This category name already exists at the selected level.']);
        }
        $category = Category::query()->create($data + ['business_id' => $business->id]);
        $this->audit($request, $business->id, 'category.created', $category, ['name' => $category->name]);

        return back()->with('status', 'Category created.');
    }

    public function storeBrand(Request $request, TenantContext $tenant): RedirectResponse
    {
        $business = $this->authorizeReferenceUpdate($request, $tenant);
        $data = $request->validate(['name' => ['required', 'string', 'max:255', Rule::unique('brands')->where('business_id', $business->id)], 'description' => ['nullable', 'string', 'max:2000']]);
        $brand = Brand::query()->create($data + ['business_id' => $business->id]);
        $this->audit($request, $business->id, 'brand.created', $brand, ['name' => $brand->name]);

        return back()->with('status', 'Brand created.');
    }

    public function storeUnit(Request $request, TenantContext $tenant): RedirectResponse
    {
        $business = $this->authorizeReferenceUpdate($request, $tenant);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('units')->where('business_id', $business->id)],
            'symbol' => ['required', 'string', 'max:20', Rule::unique('units')->where('business_id', $business->id)],
        ]);
        $unit = Unit::query()->create($data + ['business_id' => $business->id, 'allows_decimal' => $request->boolean('allows_decimal')]);
        $this->audit($request, $business->id, 'unit.created', $unit, ['name' => $unit->name, 'symbol' => $unit->symbol]);

        return back()->with('status', 'Unit created.');
    }

    public function storePriceLevel(Request $request, TenantContext $tenant): RedirectResponse
    {
        $business = $this->authorizeReferenceUpdate($request, $tenant);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('price_levels')->where('business_id', $business->id)],
            'code' => ['required', 'string', 'max:30', Rule::unique('price_levels')->where('business_id', $business->id)],
        ]);
        $level = PriceLevel::query()->create(['business_id' => $business->id, 'name' => $data['name'], 'code' => Str::upper($data['code'])]);
        $this->audit($request, $business->id, 'price_level.created', $level, ['name' => $level->name, 'code' => $level->code]);

        return back()->with('status', 'Price level created.');
    }

    public function storeProduct(Request $request, TenantContext $tenant, CreateProductAction $action): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'sku' => ['nullable', 'string', 'max:255'],
            'barcode' => ['nullable', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:2000'],
            'category_id' => ['nullable', 'integer'], 'brand_id' => ['nullable', 'integer'], 'unit_id' => ['required', 'integer'],
        ]);
        $data['is_stock_tracked'] = $request->boolean('is_stock_tracked');
        $data['tracks_expiry'] = $request->boolean('tracks_expiry');
        $data['is_manufactured'] = $request->boolean('is_manufactured');
        $action->execute($request->user(), $tenant->businessOrFail(), $data);

        if ($data['is_manufactured'] && $request->boolean('return_to_production') && $tenant->branch()
            && $request->user()->hasPermissionInBusiness(PermissionName::InventoryView, $tenant->businessOrFail())) {
            return to_route('owner.production.index')->with('status', 'Product created.');
        }

        return back()->with('status', 'Product created.');
    }

    public function updateProduct(Request $request, Product $product, UpdateProductAction $action): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'sku' => ['required', 'string', 'max:255'],
            'barcode' => ['nullable', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:2000'],
            'category_id' => ['nullable', 'integer'], 'brand_id' => ['nullable', 'integer'],
        ]);
        $data['is_stock_tracked'] = $request->boolean('is_stock_tracked');
        $data['tracks_expiry'] = $request->boolean('tracks_expiry');
        if ($request->has('is_manufactured')) {
            $data['is_manufactured'] = $request->boolean('is_manufactured');
        }
        $action->execute($request->user(), $product, $data);

        return back()->with('status', 'Product updated.');
    }

    public function updateProductPicture(Request $request, Product $product): RedirectResponse
    {
        Gate::authorize('update', $product);
        $request->validate(['picture' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:4096']]);
        $oldPath = $product->image_path;
        $path = $request->file('picture')->store("products/{$product->business_id}", 'public');
        $product->update(['image_path' => $path]);
        if ($oldPath) {
            Storage::disk('public')->delete($oldPath);
        }
        $this->audit($request, $product->business_id, 'product.picture_updated', $product, ['image_path' => $path]);

        return back()->with('status', 'Product picture updated.');
    }

    public function setProductActive(Request $request, Product $product, UpdateProductAction $action): RedirectResponse
    {
        $data = $request->validate(['is_active' => ['required', 'boolean'], 'reason' => ['required', 'string', 'max:1000']]);
        $action->setActive($request->user(), $product, (bool) $data['is_active'], $data['reason']);

        return back()->with('status', $data['is_active'] ? 'Product activated.' : 'Product deactivated.');
    }

    public function destroyProduct(Request $request, Product $product, DeleteProductAction $action): RedirectResponse
    {
        $this->deleteProduct($request, $product, $action);

        return back()->with('status', "{$product->name} was deleted.");
    }

    public function destroySelectedProducts(Request $request, TenantContext $tenant, DeleteProductAction $action): RedirectResponse
    {
        $data = $request->validate(['public_ids' => ['required', 'array', 'min:1', 'max:100'], 'public_ids.*' => ['required', 'uuid', 'distinct']]);
        $products = Product::query()->where('business_id', $tenant->businessId())->whereIn('public_id', $data['public_ids'])->get();
        if ($products->count() !== count($data['public_ids'])) {
            throw ValidationException::withMessages(['products' => 'One or more selected products could not be found.']);
        }

        $deleted = 0;
        $blocked = [];
        foreach ($products as $product) {
            try {
                $this->deleteProduct($request, $product, $action);
                $deleted++;
            } catch (ValidationException) {
                $blocked[] = $product->name;
            }
        }
        if ($deleted === 0) {
            return back()->withErrors(['products' => 'No products were deleted. Selected products with inventory or transaction history must be deactivated instead.']);
        }

        $message = "{$deleted} product(s) deleted.";
        if ($blocked !== []) {
            $message .= ' '.count($blocked).' product(s) with history were not deleted and should be deactivated instead.';
        }

        return back()->with('status', $message);
    }

    public function updateCategory(Request $request, Category $category, UpdateCategoryAction $action): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'parent_id' => ['nullable', 'integer'], 'description' => ['nullable', 'string', 'max:2000']]);
        $parent = isset($data['parent_id']) ? Category::query()->findOrFail($data['parent_id']) : null;
        $action->execute($request->user(), $category, $data['name'], $parent, $data['description'] ?? null);

        return back()->with('status', 'Category updated.');
    }

    public function storeProductUnit(Request $request, Product $product, AssignProductUnitAction $action): RedirectResponse
    {
        $data = $request->validate(['unit_id' => ['required', 'integer'], 'conversion_factor' => ['required', 'numeric', 'gt:0']]);
        $action->execute($request->user(), $product, Unit::query()->findOrFail($data['unit_id']), (string) $data['conversion_factor'], $request->boolean('can_purchase'), $request->boolean('can_sell'));

        return back()->with('status', 'Product unit saved.');
    }

    public function storePrice(Request $request, Product $product, ChangeProductPriceAction $action): RedirectResponse
    {
        $data = $request->validate(['product_unit_id' => ['required', 'integer'], 'price_level_id' => ['required', 'integer'], 'amount' => ['required', 'numeric', 'min:0', 'decimal:0,2'], 'reason' => ['required', 'string', 'max:1000']]);
        $action->execute($request->user(), $product, ProductUnit::query()->findOrFail($data['product_unit_id']), PriceLevel::query()->findOrFail($data['price_level_id']), (string) $data['amount'], $data['reason']);

        return back()->with('status', 'Price updated with history preserved.');
    }

    public function storeMinimumStock(Request $request, Product $product, TenantContext $tenant): RedirectResponse
    {
        Gate::authorize('update', $product);
        $branch = $tenant->branch();
        abort_if($branch === null, 422, 'Select a branch first.');
        $data = $request->validate(['minimum_stock' => ['required', 'numeric', 'min:0', 'decimal:0,4']]);
        ProductBranchSetting::query()->updateOrCreate(['branch_id' => $branch->id, 'product_id' => $product->id], ['business_id' => $tenant->businessId(), 'minimum_stock' => $data['minimum_stock']]);
        $this->audit($request, $tenant->businessId(), 'product.minimum_stock_changed', $product, ['branch_id' => $branch->id, 'minimum_stock' => $data['minimum_stock']]);

        return back()->with('status', 'Minimum stock setting saved.');
    }

    private function authorizeReferenceUpdate(Request $request, TenantContext $tenant): Business
    {
        $business = $tenant->businessOrFail();
        abort_unless($request->user()->hasPermissionInBusiness(PermissionName::ProductsUpdate, $business), 403);

        return $business;
    }

    private function deleteProduct(Request $request, Product $product, DeleteProductAction $action): void
    {
        $imagePath = $product->image_path;
        $action->execute($request->user(), $product);
        if ($imagePath) {
            Storage::disk('public')->delete($imagePath);
        }
    }

    private function audit(Request $request, int $businessId, string $action, object $subject, array $values): void
    {
        AuditLog::query()->create(['user_id' => $request->user()->id, 'business_id' => $businessId, 'branch_id' => app(TenantContext::class)->branchId(), 'action' => $action, 'subject_type' => $subject::class, 'subject_id' => $subject->id, 'new_values' => $values, 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
    }
}
