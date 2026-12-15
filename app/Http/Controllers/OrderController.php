<?php


namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Shop;
use App\Models\ShopService;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Implements SID8 for shop owners managing and updating orders.
 *
 * Responsibilities:
 * - List owner orders across one or more shops with filters and summary metrics
 * - Create owner-managed walk-in or delivery orders
 * - Update order status, payment status, and number of loads
 */
class OrderController extends Controller
{
    private const ORDERS_PER_PAGE = 25;

    public function index(Request $request): View|RedirectResponse //Order Listing and Filterint
    {
        $shops = $this->ownerShops($request)->with('shopServices.service')->orderBy('shop_name')->get();

        if ($shops->isEmpty()) {
            return redirect()
                ->route('shops.create')
                ->with('warning', 'Create your first shop before managing orders.');
        }

        $selectedShopId = trim((string) $request->string('shop_id'));
        $statusFilter = (string) $request->string('status');
        $paymentStatusFilter = (string) $request->string('payment_status');
        $fromDate = trim((string) $request->string('from_date'));
        $toDate = trim((string) $request->string('to_date'));

        if ($selectedShopId !== '' && ! ctype_digit($selectedShopId)) {
            $selectedShopId = '';
        }

        if (! in_array($statusFilter, ['', 'pending', 'accepted', 'awaiting_dropoff', 'rejected', 'in_progress', 'completed'], true)) {
            $statusFilter = '';
        }

        if (! in_array($paymentStatusFilter, ['', 'paid', 'unpaid'], true)) {
            $paymentStatusFilter = '';
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
            $fromDate = '';
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
            $toDate = '';
        }

        $displayedOrders = $this->applyOrderFilters(
            Order::query()
                ->whereIn('shop_id', $shops->pluck('id'))
                ->when($selectedShopId !== '', fn ($query) => $query->where('shop_id', $selectedShopId)),
            $statusFilter,
            $paymentStatusFilter,
            $fromDate,
            $toDate
        );

        $orders = (clone $displayedOrders)
            ->with(['customer', 'shopService.service'])
            ->latest('created_at')
            ->latest('id')
            ->paginate(self::ORDERS_PER_PAGE)
            ->withQueryString();

        // The page groups orders by shop, so attach this page's orders to the shop they belong to.
        $orderCounts = (clone $displayedOrders)->toBase()->selectRaw('shop_id, COUNT(*) as total')->groupBy('shop_id')->pluck('total', 'shop_id');
        $hasFilters = $statusFilter !== '' || $paymentStatusFilter !== '' || $fromDate !== '' || $toDate !== '';

        $orderShops = $shops
            ->when($selectedShopId !== '', fn ($shops) => $shops->where('id', (int) $selectedShopId))
            ->each(fn (Shop $shop) => $shop
                ->setRelation('orders', $orders->getCollection()->where('shop_id', $shop->id)->values())
                ->setAttribute('displayed_order_count', $orderCounts[$shop->id] ?? 0))
            ->filter(fn (Shop $shop) => $shop->orders->isNotEmpty()
                || ($shop->displayed_order_count === 0 && (! $hasFilters || $selectedShopId !== '')))
            ->values();

        return view('orders.index', [
            'shops' => $shops,
            'orders' => $orders,
            'orderShops' => $orderShops,
            'selectedShopId' => $selectedShopId,
            'statusFilter' => $statusFilter,
            'paymentStatusFilter' => $paymentStatusFilter,
            'fromDate' => $fromDate,
            'toDate' => $toDate,
            'displayedOrderCount' => $orders->total(),
            'pendingOrderCount' => (clone $displayedOrders)->where('status', 'pending')->count(),
            'completedOrderCount' => (clone $displayedOrders)->where('status', 'completed')->count(),
            'displayedOrderValue' => (clone $displayedOrders)->where('status', '!=', 'rejected')->sum('total_price'),
            'paidRevenue' => (clone $displayedOrders)->revenue()->sum('total_price'),
            'unpaidBalance' => (clone $displayedOrders)->outstanding()->sum('total_price'),
        ]);
    }

    public function store(Request $request): RedirectResponse //Manual order creation 
    {
        $validated = $request->validateWithBag('orderCreate', [
            'customer_name' => 'required|string|max:255',
            'customer_email' => 'required|email|max:255',
            'customer_contact_number' => 'nullable|string|max:255',
            'shop_id' => [
                'required',
                Rule::exists('shops', 'id')->where(fn ($query) => $query->where('owner_user_id', $request->user()->id)),
            ],
            'shop_service_id' => [
                'required',
                Rule::exists('shop_services', 'id')->where(fn ($query) => $query->where('shop_id', $request->integer('shop_id'))->whereNull('deleted_at')),
            ],
            'service_mode' => 'required|in:walk_in,delivery_only',
            'delivery_address' => 'nullable|required_if:service_mode,delivery_only|string|max:255',
            'number_of_loads' => 'nullable|integer|min:1',
            'delivery_datetime' => 'nullable|required_if:service_mode,delivery_only|date',
            'payment_method' => 'nullable|in:gcash,cash',
            'payment_status' => 'nullable|in:paid,unpaid',
        ]);

        $requiresDelivery = $validated['service_mode'] === 'delivery_only';

        $shop = Shop::query()->findOrFail($validated['shop_id']);
        $shopService = ShopService::query()->with('shop')->findOrFail($validated['shop_service_id']);

        Gate::authorize('create', [Order::class, $shop]);

        abort_unless($shopService->shop_id === $shop->id, 422);

        $customer = User::query()->firstOrCreate(
            ['email' => $validated['customer_email']],
            [
                'name' => $validated['customer_name'],
                'password' => Str::password(32),
                'contact_number' => $validated['customer_contact_number'],
            ]
        );

        if (! $customer->contact_number && filled($validated['customer_contact_number'])) {
            $customer->update(['contact_number' => $validated['customer_contact_number']]);
        }

        DB::transaction(fn () => Order::create([
            'customer_id' => $customer->id,
            'shop_id' => $shop->id,
            'shop_service_id' => $shopService->id,
            'service_mode' => $validated['service_mode'],
            'pickup_address' => null,
            'delivery_address' => $requiresDelivery ? ($validated['delivery_address'] ?? null) : null,
            'number_of_loads' => $validated['number_of_loads'] ?? null,
            'pickup_datetime' => null,
            'delivery_datetime' => $requiresDelivery ? ($validated['delivery_datetime'] ?? null) : null,
            'unit_price' => $shopService->price,
            'total_price' => $shopService->price * ($validated['number_of_loads'] ?? 1),
            'status' => 'pending',
            'payment_method' => $validated['payment_method'] ?? null,
            'payment_status' => $validated['payment_status'] ?? 'unpaid',
        ]));

        return redirect()->route('orders.index')->with('success', 'Order created!');
    }

    public function update(Request $request, Order $order): RedirectResponse //Order updates
    {
        Gate::authorize('update', $order);

        $validated = $request->validateWithBag('orderUpdate-'.$order->id, [
            'order_id' => 'required|integer|in:'.$order->id,
            'status' => 'required|in:pending,accepted,awaiting_dropoff,rejected,in_progress,completed',
            'payment_status' => 'nullable|in:paid,unpaid',
            'number_of_loads' => 'nullable|integer|min:1',
        ]);

        unset($validated['order_id']);

        if (array_key_exists('number_of_loads', $validated) && $validated['number_of_loads'] !== null) {
            $validated['total_price'] = $order->unit_price * $validated['number_of_loads'];
        }

        DB::transaction(fn () => $order->update($validated));

        // Return to the same page and filters the owner was working in.
        return redirect()->back(fallback: route('orders.index'))->with('success', 'Order updated!');
    }

    private function applyOrderFilters($query, string $statusFilter, string $paymentStatusFilter, string $fromDate, string $toDate) //Centralized order filters for database queries
    {
        return $query
            ->when($statusFilter !== '', fn ($builder) => $builder->where('status', $statusFilter))
            ->when($paymentStatusFilter !== '', fn ($builder) => $builder->where('payment_status', $paymentStatusFilter))
            ->when($fromDate !== '', fn ($builder) => $builder->whereDate('created_at', '>=', $fromDate))
            ->when($toDate !== '', fn ($builder) => $builder->whereDate('created_at', '<=', $toDate));
    }
}
