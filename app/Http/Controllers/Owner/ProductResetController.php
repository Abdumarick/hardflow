<?php

namespace App\Http\Controllers\Owner;

use App\Actions\ResetProductsAction;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ProductResetController extends Controller
{
    public function preview(Request $request, TenantContext $tenant, ResetProductsAction $reset): RedirectResponse
    {
        $business = $tenant->businessOrFail();
        Gate::authorize('resetProducts', $business);
        $request->session()->forget('product_reset');
        $data = $request->validate([
            'scope' => ['required', 'in:all,selected'],
            'products' => ['required_if:scope,selected', 'prohibited_if:scope,all', 'array', 'min:1', 'max:500'],
            'products.*' => ['required', 'uuid', 'distinct'],
        ], ['products.required_if' => 'Select at least one product to preview.']);

        $selection = $data['scope'] === 'all' ? null : $data['products'];
        $preview = $reset->preview($request->user(), $business, $selection);
        $request->session()->put('product_reset', [
            'token' => (string) Str::uuid(), 'business_id' => $business->id, 'user_id' => $request->user()->id,
            'expires' => now()->addMinutes(10)->timestamp, 'selection' => $selection, 'digest' => $preview['digest'],
            'blocked' => $preview['blocked'] !== [],
        ]);

        return to_route('owner.settings.products.review');
    }

    public function show(Request $request, TenantContext $tenant, ResetProductsAction $reset): View|RedirectResponse
    {
        $business = $tenant->businessOrFail();
        Gate::authorize('resetProducts', $business);
        $review = $this->review($request, $business);
        if ($review) {
            try {
                $preview = $reset->preview($request->user(), $business, $review['selection']);
                if (hash_equals($review['digest'], $preview['digest'])) {
                    return view('owner.settings.index', compact('business', 'preview', 'review') + ['tab' => 'danger']);
                }
            } catch (ValidationException) {
                // A selected product disappeared after the preview.
            }
        }

        return to_route('owner.settings.index', ['tab' => 'danger'])
            ->withErrors(['reset' => 'The review expired or the catalogue changed. Preview the products again.']);
    }

    private function review(Request $request, Business $business): ?array
    {
        $review = $request->session()->get('product_reset');

        return $review && $review['business_id'] === $business->id && $review['user_id'] === $request->user()->id
            && $review['expires'] > now()->timestamp ? $review : null;
    }

    public function destroy(Request $request, TenantContext $tenant, ResetProductsAction $reset): RedirectResponse
    {
        $business = $tenant->businessOrFail();
        Gate::authorize('resetProducts', $business);
        $review = $this->review($request, $business);
        if (! $review || $review['blocked'] || ! hash_equals($review['token'], (string) $request->string('token'))) {
            return to_route('owner.settings.index', ['tab' => 'danger'])
                ->withErrors(['reset' => 'This review is no longer valid. Preview the products again.']);
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'current_password' => ['required', 'string', 'current_password'],
            'confirmation' => ['required', 'string', 'in:RESET PRODUCTS'],
        ], ['confirmation.in' => 'Type RESET PRODUCTS exactly to confirm.']);

        $request->session()->forget('product_reset');
        try {
            $count = $reset->execute($request->user(), $business, $review, $data['reason']);
        } catch (ValidationException $exception) {
            return to_route('owner.settings.index', ['tab' => 'danger'])->withErrors($exception->errors());
        } catch (QueryException $exception) {
            report($exception);

            return to_route('owner.settings.index', ['tab' => 'danger'])
                ->withErrors(['reset' => 'The database could not complete this reset. No products were removed. Review related records and try again.']);
        }

        return to_route('owner.settings.index', ['tab' => 'danger'])
            ->with('status', "{$count} product(s) and their inventory history were removed. A verified backup was saved.");
    }
}
