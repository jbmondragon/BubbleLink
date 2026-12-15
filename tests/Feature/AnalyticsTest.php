<?php

use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Service;
use App\Models\Shop;
use App\Models\ShopService;
use App\Models\User;
use Carbon\CarbonImmutable;

beforeEach(function () {
    // The default 13-week period then runs from Wednesday, March 11 to Tuesday, June 9.
    $this->travelTo(CarbonImmutable::parse('2026-06-10 10:00'));

    $this->owner = User::factory()->create(['owner_registration_status' => 'approved']);
    $this->shopService = createAnalyticsService($this->owner, 'Wash');
});

function createAnalyticsService(User $owner, string $name, ?Shop $shop = null): ShopService
{
    $shop ??= Shop::create(['owner_user_id' => $owner->id, 'shop_name' => "Shop {$owner->id}", 'address' => 'Real St.']);
    $service = Service::create(['shop_id' => $shop->id, 'name' => $name]);

    return ShopService::create(['shop_id' => $shop->id, 'service_id' => $service->id, 'price' => 100]);
}

function placeAnalyticsOrder(ShopService $shopService, string $placedAt, array $attributes = [], ?float $turnaroundHours = null): Order
{
    $order = (new Order)->forceFill([
        'customer_id' => $attributes['customer_id'] ?? User::factory()->create()->id,
        'shop_id' => $shopService->shop_id,
        'shop_service_id' => $shopService->id,
        'service_mode' => 'walk_in',
        'total_price' => 100,
        'status' => 'completed',
        'payment_status' => 'paid',
        'created_at' => $placedAt,
        ...$attributes,
    ]);
    $order->save();

    if ($turnaroundHours !== null) {
        $startedAt = CarbonImmutable::parse($placedAt)->addHour();

        OrderStatusHistory::query()->where('order_id', $order->id)->delete();
        $order->statusHistory()->createMany([
            ['to_status' => 'pending', 'changed_at' => $placedAt],
            ['to_status' => 'in_progress', 'changed_at' => $startedAt],
            ['to_status' => 'completed', 'changed_at' => $startedAt->addMinutes((int) ($turnaroundHours * 60))],
        ]);
    }

    return $order;
}

it('calculates the headline metrics', function () {
    $regular = User::factory()->create();

    placeAnalyticsOrder($this->shopService, '2026-06-01 09:00', ['customer_id' => $regular->id, 'total_price' => 300], turnaroundHours: 4);
    placeAnalyticsOrder($this->shopService, '2026-06-02 09:00', ['customer_id' => $regular->id, 'total_price' => 200], turnaroundHours: 6);
    placeAnalyticsOrder($this->shopService, '2026-06-03 09:00', ['total_price' => 50, 'payment_status' => 'unpaid'], turnaroundHours: 20);
    placeAnalyticsOrder($this->shopService, '2026-06-04 09:00', ['status' => 'rejected', 'payment_status' => 'unpaid']);
    placeAnalyticsOrder($this->shopService, '2026-06-05 09:00', ['status' => 'pending', 'payment_status' => 'unpaid']);

    $summary = $this->actingAs($this->owner)->get(route('analytics.index'))->assertOk()->viewData('summary');

    expect($summary['orders'])->toBe(5);
    expect($summary['revenue'])->toBe(500.0);
    expect($summary['repeat_rate'])->toEqualWithDelta(100 / 3, 0.001); // 1 of 3 customers, ignoring the rejected order
    expect($summary['rejection_rate'])->toEqual(25); // 1 of 4 answered orders, ignoring the pending one
    expect($summary['turnaround_hours'])->toEqual(6); // the median, so one slow order does not distort it
    expect($summary['unpaid_total'])->toBe(50.0); // completed orders only
    expect($summary['unpaid_orders'])->toBe(1);
});

it('includes only complete days inside the period', function () {
    placeAnalyticsOrder($this->shopService, '2026-03-10 23:59:59', ['total_price' => 1]);
    placeAnalyticsOrder($this->shopService, '2026-03-11 00:00:00', ['total_price' => 10]);
    placeAnalyticsOrder($this->shopService, '2026-06-09 23:59:59', ['total_price' => 100]);
    placeAnalyticsOrder($this->shopService, '2026-06-10 00:00:00', ['total_price' => 1000]);

    $response = $this->actingAs($this->owner)->get(route('analytics.index'))->assertOk();

    expect($response->viewData('summary')['revenue'])->toBe(110.0);

    $points = $response->viewData('trend')['points'];
    expect($points)->toHaveCount(13);
    expect($points->first()['revenue'])->toBe('₱10');
    expect($points->last()['revenue'])->toBe('₱100');
});

it('averages weekdays over every such day, including days without orders', function () {
    foreach (range(1, 26) as $i) {
        placeAnalyticsOrder($this->shopService, '2026-06-06 12:00'); // Saturday
    }

    $weekdays = $this->actingAs($this->owner)->get(route('analytics.index'))->viewData('weekdays');

    expect($weekdays->first()['day'])->toBe('Monday');
    expect($weekdays->firstWhere('day', 'Saturday')['average'])->toEqual(2); // 26 orders over 13 Saturdays
    expect($weekdays->firstWhere('day', 'Sunday')['average'])->toEqual(0);
});

it('ranks services by revenue and keeps removed ones', function () {
    $dryCleaning = createAnalyticsService($this->owner, 'Dry Cleaning', $this->shopService->shop);

    placeAnalyticsOrder($this->shopService, '2026-06-01 09:00', ['total_price' => 100], turnaroundHours: 5);
    placeAnalyticsOrder($dryCleaning, '2026-06-01 09:00', ['total_price' => 400], turnaroundHours: 60);
    $dryCleaning->delete();

    $response = $this->actingAs($this->owner)->get(route('analytics.index'))
        ->assertOk()
        ->assertSeeText('Dry Cleaning brings in 80% of revenue.')
        ->assertSeeText('60 hrs');

    expect($response->viewData('services')->pluck('revenue', 'name')->all())->toBe(['Dry Cleaning' => 400.0, 'Wash' => 100.0]);
});

it('compares with the previous period only when there is enough history', function () {
    placeAnalyticsOrder($this->shopService, '2026-05-01 09:00', ['total_price' => 150]);

    $this->actingAs($this->owner)->get(route('analytics.index'))
        ->assertViewHas('hasComparison', false)
        ->assertSeeText('not enough earlier orders');

    placeAnalyticsOrder($this->shopService, '2025-11-01 09:00', ['total_price' => 999]); // before the previous period
    placeAnalyticsOrder($this->shopService, '2026-02-01 09:00', ['total_price' => 100]);

    $changes = $this->actingAs($this->owner)->get(route('analytics.index'))->assertViewHas('hasComparison', true)->viewData('changes');

    expect($changes['revenue'])->toBe(['text' => '+50%', 'direction' => 'up', 'tone' => 'good']);
    expect($changes['orders'])->toBe(['text' => '0%', 'direction' => 'flat', 'tone' => 'neutral']);
});

it('treats a higher rejection rate as bad', function () {
    placeAnalyticsOrder($this->shopService, '2025-11-01 09:00');
    placeAnalyticsOrder($this->shopService, '2026-02-01 09:00');
    placeAnalyticsOrder($this->shopService, '2026-05-01 09:00');
    placeAnalyticsOrder($this->shopService, '2026-05-02 09:00', ['status' => 'rejected', 'payment_status' => 'unpaid']);

    $changes = $this->actingAs($this->owner)->get(route('analytics.index'))->viewData('changes');

    expect($changes['rejection_rate'])->toBe(['text' => '+50 pts', 'direction' => 'up', 'tone' => 'bad']);
});

it('never includes another owner\'s orders', function () {
    $other = createAnalyticsService(User::factory()->create(['owner_registration_status' => 'approved']), 'Wash');
    placeAnalyticsOrder($other, '2026-06-01 09:00', ['total_price' => 9999]);
    placeAnalyticsOrder($this->shopService, '2026-06-01 09:00', ['total_price' => 100]);

    foreach ([[], ['shop_id' => $other->shop_id], ['shop_id' => 'x', 'period' => 'bad']] as $query) {
        $this->actingAs($this->owner)->get(route('analytics.index', $query))
            ->assertOk()
            ->assertViewHas('summary', fn (array $summary) => $summary['revenue'] === 100.0);
    }
});

it('is only available to shop owners', function () {
    $this->get(route('analytics.index'))->assertRedirect();

    $this->actingAs(User::factory()->create())->get(route('analytics.index'))->assertForbidden();
    $this->actingAs(User::factory()->create(['is_platform_admin' => true]))->get(route('analytics.index'))->assertForbidden();
    $this->actingAs(User::factory()->create(['owner_registration_status' => 'approved']))
        ->get(route('analytics.index'))
        ->assertRedirect(route('shops.create'));
});

it('shows a clear message when there are no orders', function () {
    $this->actingAs($this->owner)->get(route('analytics.index'))->assertOk()->assertSeeText('No orders in this period');
});

it('handles orders that earned nothing', function () {
    placeAnalyticsOrder($this->shopService, '2026-06-01 09:00', ['status' => 'rejected', 'payment_status' => 'unpaid']);

    $this->actingAs($this->owner)->get(route('analytics.index', ['period' => '30d']))
        ->assertOk()
        ->assertSeeText('No paid orders in this period yet.')
        ->assertSeeText('Every completed order has been paid.');
});
