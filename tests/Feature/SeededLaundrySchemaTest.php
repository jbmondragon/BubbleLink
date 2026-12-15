<?php

use App\Models\Order;
use App\Models\Service;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('loads the seeded owner managed laundry graph through eloquent relationships', function () {
    $this->seed();

    $sofiaOwner = User::query()->with('shops.shopServices.service')->findOrFail(1);

    expect($sofiaOwner->email)->toBe('sofia@bubblelink.test');
    expect($sofiaOwner->shops)->toHaveCount(1);
    expect($sofiaOwner->shops->first()->contact_number)->toBe('0287001001');
    expect($sofiaOwner->shops->first()->shopServices)->toHaveCount(3);
    expect($sofiaOwner->shops->first()->shopServices->first()->service->name)->toBe('wash, dry, fold');

    $platformAdmin = User::query()->findOrFail(3);

    expect($platformAdmin->email)->toBe('admin@bubblelink.test');
    expect($platformAdmin->is_platform_admin)->toBeTrue();

    expect(Shop::query()->count())->toBe(10);
    expect(Service::query()->count())->toBe(5);
    expect(Service::query()->where('name', 'wash, dry, fold')->count())->toBe(1);

    $order = Order::query()
        ->with(['customer', 'shop', 'shopService.service'])
        ->findOrFail(1);

    expect($order->customer->email)->toBe('bob@example.com');
    expect($order->shop->shop_name)->toBe("Sofia's Bubble");
    expect($order->shopService->price)->toBe('100.00');
    expect($order->shopService->service->name)->toBe('wash, dry, fold');
    expect($order->status)->toBe('pending');
    expect($order->service_mode)->toBe('both');
    expect($order->payment_status)->toBe('unpaid');

    // The rest are synthetic orders. Check they are consistent enough to analyse.
    $orders = Order::query()->with('statusHistory')->get();

    expect($orders->count())->toBeBetween(4500, 5500);
    expect($orders->pluck('status')->unique()->count())->toBe(6);

    $inconsistent = $orders->filter(function (Order $order): bool {
        $history = $order->statusHistory->sortBy('id')->values();
        $times = $history->pluck('changed_at');

        return $history->first()->to_status !== 'pending'
            || $history->last()->to_status !== $order->status
            || ! $times->first()->equalTo($order->created_at)
            || $times->all() !== $times->sort()->values()->all()
            || $times->last()->isFuture()
            || (float) $order->total_price !== $order->unit_price * ($order->number_of_loads ?? 1)
            || ($order->shop_rating !== null && $order->status !== 'completed');
    });

    expect($inconsistent)->toBeEmpty();
    expect(Order::query()->join('users', 'users.id', '=', 'orders.customer_id')->whereColumn('users.created_at', '>', 'orders.created_at')->count())->toBe(0);
});
