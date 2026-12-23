<?php

namespace App\Http\Controllers\Owner;

use App\Actions\ManageStockOrder;
use App\Enums\PermissionName;
use App\Enums\StockStatus;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\ProductionSite;
use App\Models\ProductionStock;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use App\Notifications\StockActivityNotification;
use App\Support\StockAvailability;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

class StockController extends Controller
{
    public function __construct(private TenantContext $tenant) {}

    private function branch(Request $request, ?Sale $sale = null, PermissionName $permission = PermissionName::StockManage): Branch
    {
        $branch = $this->tenant->branch();
        abort_unless($branch && $request->user()->hasPermissionInBusiness($permission, $this->tenant->businessOrFail()), 403);
        abort_if($sale && ($sale->branch_id !== $branch->id || $sale->business_id !== $branch->business_id), 403);

        return $branch;
    }

    public function index(Request $request): View
    {
        $branch = $this->branch($request);
        $tab = match ($request->route()->getName()) {
            'owner.stock.orders' => 'orders','owner.stock.inventory' => 'inventory',default => 'dashboard'
        };
        $q = trim($request->string('q')->toString());
        $filter = $request->string('filter')->toString();
        $scope = ['branch_id' => $branch->id, 'business_id' => $branch->business_id];
        $base = Sale::where($scope);
        $dates = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
            'direction' => ['nullable', 'in:in,out'],
        ]);
        $direction = $tab === 'inventory' ? ($dates['direction'] ?? '') : '';
        $tz = $branch->business->timezone;
        $day = now($tz)->startOfDay()->toImmutable();
        $from = $dates['from'] ?? $dates['to'] ?? null;
        $to = $dates['to'] ?? $from;
        $period = $from ? compact('from', 'to') : [];
        if ($period && $tab === 'orders' && $filter === '') {
            $filter = 'all';
        }
        $first = $from ? Carbon::parse($from, $tz)->toImmutable() : $day;
        $last = $to ? Carbon::parse($to, $tz)->toImmutable() : $day;
        $start = $first->setTimezone(config('app.timezone'));
        $end = $last->addDay()->setTimezone(config('app.timezone'));
        $data = compact('branch', 'tab', 'q', 'filter', 'day', 'first', 'last', 'period', 'direction');
        // Alerts always cover the entire branch, including while reviewing earlier days.
        $data['latest'] = (clone $base)->max('id') ?? 0;
        $new = (clone $base)->awaitingKeeper();
        $data['latestOpen'] = (clone $new)->latest('id')->first(['id', 'public_id', 'sale_number']);
        if ($tab !== 'inventory') {
            $done = (clone $base)->where('fulfillment_status', 'released');
            if ($period) {
                $base->where('created_at', '>=', $start)->where('created_at', '<', $end);
                $new = (clone $base)->awaitingKeeper();
            }
            $open = (clone $base)->where('status', '!=', 'cancelled')->where('fulfillment_status', '!=', 'released');
            $checking = (clone $open)->whereHas('stockCheck', fn ($s) => $s->whereNotNull('assigned_to'));
            $partial = (clone $open)->where('fulfillment_status', 'partially_released');
            $today = (clone $done)
                ->whereHas('releases', fn ($r) => $r->where('status', 'confirmed')->where('confirmed_at', '>=', $start)->where('confirmed_at', '<', $end))
                ->whereDoesntHave('releases', fn ($r) => $r->where('status', 'confirmed')->where('confirmed_at', '>=', $end));
            if ($period) {
                $done = $today;
            }
            $data['counts'] = ['new' => $new->count(), 'checking' => $checking->count(), 'partial' => $partial->count(), 'today' => $today->count()];
            $query = match ($filter) {
                'new' => $new,'checking' => $checking,'partial' => $partial,'today' => $today,'done' => $done,
                'mine' => (clone $open)->whereHas('stockCheck', fn ($s) => $s->where('assigned_to', $request->user()->id)),
                'all' => $base,default => $open,
            };
            // Checklists printed before a release is drafted use the sale number with a CHECK suffix.
            $number = preg_replace('/-CHECK-\d+$/i', '', $q) ?: $q;
            $orders = $query->when($q !== '', fn ($s) => $s->where(fn ($s) => $s->where('sale_number', 'like', "%$number%")
                ->orWhere('walk_in_name', 'like', "%$q%")->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%$q%"))
                ->orWhereHas('releases', fn ($r) => $r->where('release_number', 'like', "%$q%"))))
                ->with(['stockCheck.keeper', 'customer:id,name', 'items:id,sale_id,quantity,released_quantity'])
                ->withMax(['releases as last_release' => fn ($r) => $r->where('status', 'confirmed')], 'confirmed_at')->latest('id')
                ->paginate($tab === 'dashboard' ? 6 : 20)->withQueryString();
            $data['orders'] = $orders;
            $data['sellers'] = User::whereIn('id', $orders->pluck('created_by'))->pluck('name', 'id');
        }
        if ($tab !== 'orders') {
            $moves = StockMovement::where($scope)
                ->when($period, fn ($m) => $m->where('occurred_at', '>=', $start)->where('occurred_at', '<', $end))
                ->when($direction, fn ($m) => $m->where('quantity_delta', $direction === 'in' ? '>' : '<', 0));
            $reserved = StockAvailability::reserved($branch->id);
            $products = Product::where('business_id', $branch->business_id)->where('is_active', true)->where('is_stock_tracked', true)
                ->when($tab === 'inventory' && ($period || $direction), fn ($p) => $p->whereIn('id', (clone $moves)->select('product_id')))
                ->search($tab === 'inventory' ? $q : '')->with([
                    'productUnits' => fn ($u) => $u->where('is_base', true)->with('unit'),
                    'branchSettings' => fn ($s) => $s->where('branch_id', $branch->id),
                    'stockBalances' => fn ($s) => $s->where('branch_id', $branch->id),
                ])->orderBy('name')->get();
            $defaultMinimum = $branch->settings()->where('key', 'low_stock_alert')->first()?->value ?? '0';
            $rows = $products->map(function ($p) use ($reserved, $defaultMinimum) {
                $balances = $p->stockBalances->mapWithKeys(fn ($b) => [$b->stock_status->value => $b->quantity]);
                $physical = $balances->get(StockStatus::Available->value, '0');
                $held = $reserved[$p->id] ?? '0';
                $free = StockAvailability::free($physical, $held);
                $minimum = $p->branchSettings->first()?->minimum_stock ?? $defaultMinimum;
                $state = bccomp($free, '0', 4) <= 0 ? 'out' : (bccomp($free, $minimum, 4) <= 0 ? 'low' : 'available');

                return ['product' => $p, 'unit' => $p->productUnits->first()?->unit?->symbol, 'physical' => $physical, 'reserved' => $held,
                    'free' => $free, 'state' => $state, 'other' => $balances->except('available')->filter(fn ($v) => (float) $v > 0)];
            });
            $data['levels'] = $rows->countBy('state');
            $data['rows'] = in_array($filter, ['low', 'out', 'available'], true) ? $rows->where('state', $filter) : $rows;
            $moves->with(['product:id,name', 'actor:id,name'])
                ->when($q !== '', fn ($m) => $m->whereHas('product', fn ($p) => $p->search($q)))
                ->when($tab === 'inventory' && in_array($filter, ['low', 'out', 'available'], true),
                    fn ($m) => $m->whereIn('product_id', $data['rows']->pluck('product.id')))
                ->latest('occurred_at')->latest('id');
            $data['movements'] = $tab === 'dashboard' ? $moves->limit(4)->get()
                : $moves->paginate(30)->withQueryString()->fragment('movements');
            $sites = ProductionSite::where($scope)->pluck('name', 'id');
            $ready = ProductionStock::where($scope)->get()->keyBy(fn ($s) => $s->site_id.'-'.$s->product_id);
            $curing = ProductionBatch::where($scope)->pending()->get()->groupBy(fn ($s) => $s->site_id.'-'.$s->product_id);
            $data['sites'] = $ready->keys()->merge($curing->keys())->unique()->map(function ($key) use ($sites, $ready, $curing, $products) {
                [$site,$product] = explode('-', $key);
                $p = $products->find($product);
                if (! $p) {
                    return null;
                }
                $pending = $curing->get($key, collect());

                return ['site' => $sites->get($site), 'product' => $p->name, 'ready' => $ready->get($key)?->quantity ?? 0,
                    'curing' => $pending->sum(fn ($b) => $b->produced - $b->damaged), 'review' => $pending->min('review_on')];
            })->filter();
        }

        return view($request->header('X-Stock-Refresh') === '1' ? 'owner.stock.live' : 'owner.stock.index', $data);
    }

    public function show(Request $request, Sale $sale): View
    {
        $branch = $this->branch($request, $sale);
        $sale->load(['stockCheck.keeper', 'customer', 'items.product', 'items.productUnit.unit', 'releases.items']);
        $seller = User::whereKey($sale->created_by)->value('name');
        $check = $sale->stockCheck;
        $draft = $sale->releases->firstWhere('status', 'draft');
        $keepers = User::whereIn('id', $sale->releases->pluck('confirmed_by'))->pluck('name', 'id');

        $availability = StockAvailability::forOrder($sale);

        return view('owner.stock.show', compact('sale', 'branch', 'seller', 'check', 'draft', 'keepers', 'availability'));
    }

    public function alerts(Request $request): JsonResponse
    {
        $keeper = $request->query('audience') === 'keeper';
        $branch = $this->branch($request, null, $keeper ? PermissionName::StockManage : PermissionName::SalesView);
        $alerts = $request->user()->unreadNotifications()->where('type', StockActivityNotification::class)
            ->where('data->business_id', $branch->business_id)->where('data->branch_id', $branch->id);
        if ($keeper) {
            $open = Sale::where('branch_id', $branch->id)->awaitingKeeper();
            $alerts->where(fn ($q) => $q->where('data->event', 'cancelled')
                ->orWhere(fn ($q) => $q->where('data->event', 'incoming')->whereIn('data->sale_id', $open->select('public_id'))));
        } else {
            $alerts->whereIn('data->event', ['partial', 'done', 'short']);
        }
        if ($request->isMethod('post')) {
            (clone $alerts)->where('id', $request->validate(['id' => ['required', 'uuid']])['id'])->firstOrFail()->markAsRead();
        }
        $alert = $alerts->first();

        return response()->json($alert ? ['id' => $alert->id, 'message' => $alert->data['number'].' · '.__('stock.'.$alert->data['event']),
            'url' => route($keeper ? 'owner.stock.show' : 'owner.sales.show', $alert->data['sale_id'])] : []);
    }

    public function progress(Request $request, Sale $sale): View
    {
        $this->branch($request, $sale, PermissionName::SalesView);

        return view('owner.stock.progress', ['sale' => $sale->load(['stockCheck.keeper', 'items.product'])]);
    }

    public function update(Request $request, Sale $sale, string $operation, ManageStockOrder $action): JsonResponse|RedirectResponse
    {
        $rules = ['revision' => ['required', 'integer', 'min:0']];
        if ($operation === 'save') {
            $rules += [
                'lines' => ['present', 'array'], 'lines.*.id' => ['required', 'integer', 'distinct'],
                'lines.*.qty' => ['required', 'numeric', 'decimal:0,4', 'min:0'], 'lines.*.short' => ['required', 'boolean'],
            ];
        }
        if ($operation === 'void-draft') {
            $rules['draft'] = ['required', 'uuid'];
        }
        if (in_array($operation, ['release', 'credit', 'void-draft'], true)) {
            $rules['confirmed'] = ['accepted'];
        }
        $check = $action->execute($request->user(),$sale,$operation,$request->integer('revision'),$request->validate($rules));
        if ($request->expectsJson()) {
            return response()->json(['revision' => $check->revision]);
        }

        return back()->with('status',__('stock.saved_'.$operation));
    }
}
