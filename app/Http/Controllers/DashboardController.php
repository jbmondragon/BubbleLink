<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Supports SID6, SID7, and SID8 through the main authenticated dashboard.
 *
 * Responsibilities:
 * - SID6: Redirect platform admins to shop owner approval review
 * - SID7: Show service-related owner summary data
 * - SID8: Show order-related owner summary data and entry points
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request): View|RedirectResponse
    {
        if ($request->user()->is_platform_admin) { //redirects platform admins to shop owner approval review
            return redirect()->route('platform-admin.owner-registrations.index');
        }

        $shops = $this->ownerShops($request)->withCount('shopServices')->get();
        $orders = Order::query()->whereIn('shop_id', $shops->pluck('id'));

        return view('dashboard', [ //dashboard for shops
            'shops' => $shops,
            'shopCount' => $shops->count(),
            'totalOrders' => (clone $orders)->count(),
            'totalRevenue' => (clone $orders)->revenue()->sum('total_price'),
            'assignedServiceCount' => $shops->sum('shop_services_count'),
        ]);
    }
}
