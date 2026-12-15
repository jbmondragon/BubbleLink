<?php

namespace App\Http\Controllers;

use App\Models\Shop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Supports SID6, SID7, and SID8 by establishing the shop workspace owners operate from.
 *
 * Responsibilities:
 * - Let an approved shop owner create the first shop profile after approval
 * - Show shop-level service and order summaries for owner operations
 * - Prevent post-creation editing in the simplified owner flow
 */
class ShopController extends Controller
{
    public function show(Request $request, Shop $shop): View
    {
        Gate::authorize('view', $shop);

        $shop->load('shopServices.service');

        return view('shops.show', [
            'shop' => $shop,
            'serviceCount' => $shop->shopServices->count(),
            'orderCount' => $shop->orders()->count(),
            'completedOrderCount' => $shop->orders()->where('status', 'completed')->count(),
            'totalRevenue' => $shop->orders()->revenue()->sum('total_price'),
            'unpaidBalance' => $shop->orders()->outstanding()->sum('total_price'),
            'recentOrders' => $shop->orders()
                ->with(['customer', 'shopService.service'])
                ->latest('created_at')
                ->latest('id')
                ->limit(5)
                ->get(),
        ]);
    }

    public function create(Request $request): View
    {
        abort_unless($request->user()->isApprovedShopOwnerRegistration(), 403);

        if ($request->user()->shops()->exists()) {
            abort(403);
        }

        return view('shops.create');
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isApprovedShopOwnerRegistration(), 403);

        if ($request->user()->shops()->exists()) {
            return redirect()
                ->route('dashboard')
                ->with('warning', 'Shop details are already set. Use Services and Orders to manage day-to-day work.');
        }

        $validated = $request->validate([
            'shop_name' => 'required|string|max:255',
            'address' => 'required|string|max:255',
            'contact_number' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:255',
        ]);

        Shop::create([
            ...$validated,
            'owner_user_id' => $request->user()->id,
        ]);

        return redirect()->route('dashboard')->with('success', 'Shop created!');
    }

    public function edit(Request $request, Shop $shop): View
    {
        abort(403);
    }

    public function update(Request $request, Shop $shop): RedirectResponse
    {
        abort(403);
    }

    public function destroy(Request $request, Shop $shop): RedirectResponse
    {
        abort(403);
    }
}
