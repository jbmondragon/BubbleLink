<?php

use App\Models\Order;
use App\Models\Service;
use App\Models\Shop;
use App\Models\ShopService;
use App\Models\User;

it('loads the owner dashboard with shop, revenue, and order overview data', function () {
    ['owner' => $owner, 'shop' => $shop, 'order' => $order] = createOwnerDashboardContext();
    $order->update(['payment_status' => 'paid']);

    $this->actingAs($owner)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertViewHas('shopCount', 1)
        ->assertViewHas('totalOrders', 1)
        ->assertViewHas('totalRevenue', fn ($totalRevenue) => (float) $totalRevenue === (float) $order->total_price)
        ->assertSeeText('My Dashboard')
        ->assertSeeText($shop->shop_name)
        ->assertSeeText('Shop Workspace')
        ->assertSeeText('Services')
        ->assertSeeText('Orders')
        ->assertDontSee(route('shops.create'), false)
        ->assertSee(route('services.index'), false)
        ->assertSee(route('orders.index'), false);
});

it('shows the fixed service options and lets an owner assign one directly', function () {
    ['owner' => $owner, 'shop' => $shop] = createOwnerDashboardContext(includeOrder: false, includeService: false);

    $this->actingAs($owner)
        ->get(route('services.index'))
        ->assertOk()
        ->assertSeeText('Wash, Dry, Fold')
        ->assertSeeText('Dry Cleaning')
        ->assertSeeText('Ironing Only')
        ->assertSeeText('Wash, Dry, Fold, Iron')
        ->assertSeeText($shop->shop_name);

    $service = Service::query()
        ->where('shop_id', $shop->id)
        ->where('name', 'Dry Cleaning')
        ->first();

    expect($service)->not->toBeNull();

    $this->actingAs($owner)
        ->post(route('shop-services.store'), [
            'shop_id' => $shop->id,
            'service_id' => $service->id,
            'price' => 175.00,
            'max_weight_kg' => 8,
        ])
        ->assertRedirect(route('services.index'));

    $this->actingAs($owner)
        ->get(route('services.index'))
        ->assertOk()
        ->assertSeeText('Dry Cleaning')
        ->assertSeeText($shop->shop_name)
        ->assertSeeText('₱175.00');
});

it('lets an owner access and manage internal orders directly', function () {
    ['owner' => $owner, 'shop' => $shop, 'shopService' => $shopService] = createOwnerDashboardContext(includeOrder: false);

    $this->actingAs($owner)
        ->post(route('orders.store'), [
            'customer_name' => 'Walk-in Customer',
            'customer_email' => 'walkin.customer@example.com',
            'customer_contact_number' => '09170001111',
            'shop_id' => $shop->id,
            'shop_service_id' => $shopService->id,
            'service_mode' => 'delivery_only',
            'delivery_address' => '789 Delivery Avenue',
            'number_of_loads' => 3,
            'delivery_datetime' => now()->addDays(2)->format('Y-m-d H:i:s'),
            'payment_method' => 'cash',
            'payment_status' => 'unpaid',
        ])
        ->assertRedirect(route('orders.index'));

    $this->assertDatabaseHas('orders', [
        'shop_id' => $shop->id,
        'number_of_loads' => 3,
        'total_price' => 451.50,
    ]);

    $this->actingAs($owner)
        ->get(route('orders.index'))
        ->assertOk()
        ->assertSee('id="number_of_loads"', false)
        ->assertSeeText($shop->shop_name)
        ->assertSeeText('Walk-in Customer');
});

it('recalculates order total price when the shop owner records number of loads', function () {
    ['owner' => $owner, 'shop' => $shop, 'shopService' => $shopService] = createOwnerDashboardContext();

    $customer = User::factory()->create();

    $order = Order::create([
        'customer_id' => $customer->id,
        'shop_id' => $shop->id,
        'shop_service_id' => $shopService->id,
        'service_mode' => 'pickup_only',
        'pickup_address' => '456 Pickup Street',
        'delivery_address' => null,
        'pickup_datetime' => now()->addDay(),
        'delivery_datetime' => null,
        'total_price' => $shopService->price,
        'status' => 'pending',
        'payment_method' => 'cash',
        'payment_status' => 'unpaid',
    ]);

    $this->actingAs($owner)
        ->patch(route('orders.update', $order), [
            'order_id' => $order->id,
            'status' => 'accepted',
            'payment_status' => 'unpaid',
            'number_of_loads' => 3,
        ])
        ->assertRedirect(route('orders.index'));

    $this->assertDatabaseHas('orders', [
        'id' => $order->id,
        'number_of_loads' => 3,
        'total_price' => $shopService->price * 3,
    ]);
});

it('redirects approved owners without shops to create a shop before services or orders', function () {
    $owner = User::factory()->create([
        'owner_registration_status' => 'approved',
    ]);

    $this->actingAs($owner)
        ->get(route('services.index'))
        ->assertRedirect(route('shops.create'))
        ->assertSessionHas('warning', 'Create your first shop before managing services.');

    $this->actingAs($owner)
        ->get(route('orders.index'))
        ->assertRedirect(route('shops.create'))
        ->assertSessionHas('warning', 'Create your first shop before managing orders.');
});

it('blocks repeat shop creation for owners who already have a shop', function () {
    ['owner' => $owner] = createOwnerDashboardContext(includeOrder: false, includeService: false);

    $this->actingAs($owner)
        ->get(route('shops.create'))
        ->assertForbidden();
});

it('shows owner shops on the public catalog page', function () {
    ['owner' => $owner, 'shop' => $ownedShop] = createOwnerDashboardContext(includeOrder: false, includeService: false);

    $otherOwner = User::factory()->create([
        'owner_registration_status' => 'approved',
    ]);

    $otherShop = Shop::create([
        'owner_user_id' => $otherOwner->id,
        'shop_name' => 'Outside Branch',
        'address' => '789 Other Street',
        'contact_number' => '09179999999',
        'description' => 'Another laundry shop',
    ]);

    $this->actingAs($owner)
        ->get(route('customer.shops.index'))
        ->assertOk()
        ->assertSeeText($ownedShop->shop_name)
        ->assertSeeText($otherShop->shop_name);
});

it('counts only paid, non-rejected orders as revenue', function () {
    ['owner' => $owner, 'shop' => $shop, 'order' => $order] = createOwnerDashboardContext();

    $order->update(['total_price' => 100, 'status' => 'completed', 'payment_status' => 'paid']);
    $order->replicate()->fill(['total_price' => 20, 'status' => 'pending', 'payment_status' => 'unpaid'])->save();
    $order->replicate()->fill(['total_price' => 3, 'status' => 'rejected', 'payment_status' => 'unpaid'])->save();
    $order->replicate()->fill(['total_price' => 4, 'status' => 'rejected', 'payment_status' => 'paid'])->save();

    $equals = fn (float $expected) => fn ($actual) => (float) $actual === $expected;

    $this->actingAs($owner)
        ->get(route('dashboard'))
        ->assertViewHas('totalOrders', 4)
        ->assertViewHas('totalRevenue', $equals(100.0));

    $this->actingAs($owner)
        ->get(route('shops.show', $shop))
        ->assertViewHas('totalRevenue', $equals(100.0))
        ->assertViewHas('unpaidBalance', $equals(20.0));

    $this->actingAs($owner)
        ->get(route('orders.index'))
        ->assertViewHas('displayedOrderValue', $equals(120.0))
        ->assertViewHas('paidRevenue', $equals(100.0))
        ->assertViewHas('unpaidBalance', $equals(20.0));
});

it('keeps past orders when a service is removed and later re-added at a new price', function () {
    ['owner' => $owner, 'shop' => $shop, 'service' => $service, 'shopService' => $shopService, 'order' => $order] = createOwnerDashboardContext();

    $this->actingAs($owner)
        ->delete(route('shop-services.destroy', $shopService))
        ->assertRedirect(route('services.index'));

    $this->assertSoftDeleted($shopService);
    $this->assertDatabaseHas('orders', ['id' => $order->id]);

    foreach (['orders.index', 'dashboard'] as $page) {
        $this->actingAs($owner)->get(route($page))->assertOk();
    }
    $this->actingAs($owner)->get(route('shops.show', $shop))->assertOk()->assertSeeText($service->name);
    $this->actingAs($order->customer)->get(route('customer.orders.show', $order))->assertOk()->assertSeeText($service->name);

    // A removed service can no longer be ordered.
    $this->actingAs($order->customer)
        ->post(route('customer.orders.store', $shop), ['shop_service_id' => $shopService->id, 'service_mode' => 'walk_in'])
        ->assertSessionHasErrorsIn('customerOrderCreate', 'shop_service_id');

    $payload = ['shop_id' => $shop->id, 'service_id' => $service->id, 'price' => 999, 'max_weight_kg' => 8];
    $this->actingAs($owner)->post(route('shop-services.store'), $payload)->assertSessionHasNoErrors();
    $this->actingAs($owner)->post(route('shop-services.store'), $payload)->assertSessionHasErrorsIn('shopServiceCreate', 'service_id');

    expect($shop->shopServices()->count())->toBe(1);
    expect($order->fresh()->shopService->price)->toBe('150.50');
});

it('records each status change once, with who made it and when', function () {
    ['owner' => $owner, 'order' => $order] = createOwnerDashboardContext();

    $this->travel(3)->hours();

    foreach (['accepted', 'accepted'] as $status) {
        $this->actingAs($owner)->patch(route('orders.update', $order), ['order_id' => $order->id, 'status' => $status]);
    }

    $history = $order->statusHistory()->orderBy('id')->get();

    expect($history->map->only(['from_status', 'to_status'])->all())->toBe([
        ['from_status' => null, 'to_status' => 'pending'],
        ['from_status' => 'pending', 'to_status' => 'accepted'],
    ]);
    expect($history[1]->changed_by_user_id)->toBe($owner->id);
    expect((int) round($history[0]->changed_at->diffInHours($history[1]->changed_at)))->toBe(3);
});

it('keeps the agreed price when the shop price changes later', function () {
    ['owner' => $owner, 'shopService' => $shopService, 'order' => $order] = createOwnerDashboardContext();

    $shopService->update(['price' => 999]);

    $this->actingAs($owner)->patch(route('orders.update', $order), [
        'order_id' => $order->id, 'status' => 'in_progress', 'number_of_loads' => 2,
    ]);

    expect($order->fresh()->total_price)->toBe('301.00');
});

it('keeps revenue but removes personal details when a customer deletes their account', function () {
    ['owner' => $owner, 'order' => $order] = createOwnerDashboardContext();
    $order->update(['status' => 'completed', 'payment_status' => 'paid']);

    $this->actingAs($order->customer)->delete(route('profile.destroy'), ['password' => 'password'])->assertRedirect('/');

    $this->assertDatabaseHas('orders', ['id' => $order->id, 'customer_id' => null, 'pickup_address' => null]);
    $this->actingAs($owner)->get(route('dashboard'))->assertViewHas('totalRevenue', fn ($revenue) => (float) $revenue === 150.5);
    $this->actingAs($owner)->get(route('orders.index'))->assertOk()->assertSeeText('Unknown customer');
});

it('hides the shop but keeps customer orders when an owner is removed', function () {
    ['owner' => $owner, 'shop' => $shop, 'order' => $order] = createOwnerDashboardContext();
    $customer = $order->customer;

    $this->actingAs(User::factory()->create(['is_platform_admin' => true]))
        ->patch(route('platform-admin.owner-registrations.revoke', $owner))
        ->assertRedirect();

    $this->assertDatabaseMissing('users', ['id' => $owner->id]);
    $this->assertSoftDeleted($shop);

    $this->actingAs($customer)->get(route('customer.orders.index'))->assertOk()->assertSeeText($shop->shop_name);
    $this->actingAs($customer)->get(route('customer.orders.show', $order))->assertOk()->assertSeeText($shop->shop_name);
    $this->get(route('customer.shops.index', ['search' => 'BubbleLink Laundry']))->assertOk()->assertDontSeeText($shop->shop_name);
    $this->get(route('customer.shops.show', $shop))->assertNotFound();
});

it('paginates orders while totals cover every matching order', function () {
    ['owner' => $owner, 'order' => $order] = createOwnerDashboardContext();

    foreach (range(1, 29) as $i) {
        $order->replicate()->save();
    }

    $page = fn (array $query) => $this->actingAs($owner)->get(route('orders.index', $query))->assertOk()
        ->assertViewHas('displayedOrderCount', 30)
        ->assertViewHas('unpaidBalance', fn ($balance) => (float) $balance === 30 * 150.5);

    $page([])->assertViewHas('orders', fn ($orders) => $orders->count() === 25);
    $page(['page' => 2, 'status' => 'pending'])->assertViewHas('orders', fn ($orders) => $orders->count() === 5)->assertSee('status=pending', false);

    // Saving returns the owner to the page they were on.
    $secondPage = route('orders.index', ['page' => 2]);
    $this->actingAs($owner)->from($secondPage)
        ->patch(route('orders.update', $order), ['order_id' => $order->id, 'status' => 'accepted'])
        ->assertRedirect($secondPage);
});

function createOwnerDashboardContext(bool $includeOrder = true, bool $includeService = true): array
{
    $owner = User::factory()->create([
        'owner_registration_status' => 'approved',
    ]);

    $shop = Shop::create([
        'owner_user_id' => $owner->id,
        'shop_name' => 'BubbleLink Laundry Hub',
        'address' => '123 Laundry Street',
        'contact_number' => '09171234567',
        'description' => 'Main owner-managed branch.',
    ]);

    $service = null;
    $shopService = null;
    $order = null;

    if ($includeService) {
        $service = Service::create([
            'shop_id' => $shop->id,
            'name' => 'Wash, Dry, Fold',
        ]);

        $shopService = ShopService::create([
            'shop_id' => $shop->id,
            'service_id' => $service->id,
            'price' => 150.50,
        ]);
    }

    if ($includeOrder && $shopService) {
        $customer = User::factory()->create();

        $order = Order::create([
            'customer_id' => $customer->id,
            'shop_id' => $shop->id,
            'shop_service_id' => $shopService->id,
            'service_mode' => 'pickup_only',
            'pickup_address' => '456 Pickup Street',
            'delivery_address' => null,
            'weight' => 4.25,
            'pickup_datetime' => now()->addDay(),
            'delivery_datetime' => null,
            'total_price' => 150.50,
            'status' => 'pending',
            'payment_method' => 'cash',
            'payment_status' => 'unpaid',
        ]);
    }

    return compact('owner', 'shop', 'service', 'shopService', 'order');
}
