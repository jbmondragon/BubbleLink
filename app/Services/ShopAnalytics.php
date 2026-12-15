<?php

namespace App\Services;

use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Calculates order metrics for a set of shops over one period.
 *
 * Orders belong to the period in which they were placed. The end date is
 * exclusive, so a period of complete days ends at midnight today.
 */
class ShopAnalytics
{
    /**
     * @param  list<int>  $shopIds
     */
    public function __construct(
        private readonly array $shopIds,
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $end,
    ) {}

    /** The period of the same length immediately before this one. */
    public function previous(): self
    {
        return new self($this->shopIds, $this->start->subDays($this->days()), $this->start);
    }

    public function days(): int
    {
        return (int) round($this->start->diffInDays($this->end));
    }

    /** Whether the shops were already taking orders when this period began. */
    public function isFullyCovered(): bool
    {
        return Order::query()
            ->whereIn('shop_id', $this->shopIds)
            ->where('created_at', '<', $this->start->addDay())
            ->exists();
    }

    /**
     * @return array{orders: int, revenue: float, repeat_rate: ?float, rejection_rate: ?float, turnaround_hours: ?float, unpaid_total: float, unpaid_orders: int}
     */
    public function summary(): array
    {
        $ordersPerCustomer = $this->orders()
            ->whereNotNull('customer_id')
            ->where('status', '!=', 'rejected')
            ->toBase()
            ->selectRaw('customer_id, COUNT(*) as orders')
            ->groupBy('customer_id')
            ->pluck('orders');

        $answered = $this->orders()->where('status', '!=', 'pending')->count();
        $rejected = $this->orders()->where('status', 'rejected')->count();

        return [
            'orders' => $this->orders()->count(),
            'revenue' => (float) $this->orders()->revenue()->sum('total_price'),
            'repeat_rate' => $this->percentage($ordersPerCustomer->filter(fn ($orders) => $orders > 1)->count(), $ordersPerCustomer->count()),
            'rejection_rate' => $this->percentage($rejected, $answered),
            'turnaround_hours' => $this->turnarounds()->median('hours'),
            'unpaid_total' => (float) $this->completedUnpaid()->sum('total_price'),
            'unpaid_orders' => $this->completedUnpaid()->count(),
        ];
    }

    /**
     * Revenue and orders in consecutive blocks of days. Days without orders count as zero.
     *
     * @return Collection<int, array{start: CarbonImmutable, end: CarbonImmutable, orders: int, revenue: float}>
     */
    public function trend(int $daysPerPoint): Collection
    {
        $orders = $this->perDay($this->orders(), 'COUNT(*)');
        $revenue = $this->perDay($this->orders()->revenue(), 'SUM(total_price)');

        return $this->dates()->chunk($daysPerPoint)->map(function (Collection $dates) use ($orders, $revenue): array {
            $keys = $dates->map(fn (CarbonImmutable $date) => $date->toDateString());

            return [
                'start' => $dates->first(),
                'end' => $dates->last(),
                'orders' => (int) $keys->sum(fn (string $day) => $orders[$day] ?? 0),
                'revenue' => (float) $keys->sum(fn (string $day) => $revenue[$day] ?? 0),
            ];
        })->values();
    }

    /**
     * Average orders placed on each weekday, Monday first.
     *
     * @return Collection<int, array{day: string, orders: int, average: float}>
     */
    public function weekdays(): Collection
    {
        $orders = $this->perDay($this->orders(), 'COUNT(*)');

        return $this->dates()
            ->groupBy(fn (CarbonImmutable $date) => $date->dayOfWeekIso)
            ->sortKeys()
            ->map(function (Collection $dates) use ($orders): array {
                $total = (int) $dates->sum(fn (CarbonImmutable $date) => $orders[$date->toDateString()] ?? 0);

                return [
                    'day' => $dates->first()->englishDayOfWeek,
                    'orders' => $total,
                    'average' => $total / $dates->count(),
                ];
            })
            ->values();
    }

    /**
     * Services ranked by revenue, including ones the shop has since removed.
     *
     * @return Collection<int, array{name: string, orders: int, revenue: float, turnaround_hours: ?float}>
     */
    public function services(): Collection
    {
        $orders = $this->perService($this->orders(), 'COUNT(*)');
        $revenue = $this->perService($this->orders()->revenue(), 'SUM(orders.total_price)');
        $turnarounds = $this->turnarounds()->groupBy('service');

        return $orders
            ->map(fn ($count, string $name) => [
                'name' => $name,
                'orders' => (int) $count,
                'revenue' => (float) ($revenue[$name] ?? 0),
                'turnaround_hours' => isset($turnarounds[$name]) ? (float) $turnarounds[$name]->median('hours') : null,
            ])
            ->sortByDesc('revenue')
            ->values();
    }

    /** Finished orders the shop has not been paid for. */
    public function completedUnpaid(): Builder
    {
        return $this->orders()->outstanding()->where('status', 'completed');
    }

    private function orders(): Builder
    {
        return Order::query()
            ->whereIn('orders.shop_id', $this->shopIds)
            ->where('orders.created_at', '>=', $this->start)
            ->where('orders.created_at', '<', $this->end);
    }

    /**
     * Hours from the shop starting an order to completing it.
     *
     * Starts at in_progress, so time spent waiting for a customer's drop-off is not counted.
     *
     * @return Collection<int, object{service: string, hours: float}>
     */
    private function turnarounds(): Collection
    {
        return $this->withServices($this->orders()->where('orders.status', 'completed'))
            ->join('order_status_history as history', 'history.order_id', '=', 'orders.id')
            ->toBase()
            ->selectRaw("
                services.name as service,
                MIN(CASE WHEN history.to_status = 'in_progress' THEN history.changed_at END) as started_at,
                MAX(CASE WHEN history.to_status = 'completed' THEN history.changed_at END) as completed_at
            ")
            ->groupBy('orders.id', 'services.name')
            ->get()
            ->filter(fn (object $order) => $order->started_at !== null && $order->completed_at !== null)
            ->map(fn (object $order) => (object) [
                'service' => $order->service,
                'hours' => CarbonImmutable::parse($order->started_at)->diffInMinutes($order->completed_at) / 60,
            ])
            ->values();
    }

    private function perDay(Builder $orders, string $aggregate): Collection
    {
        return $orders->toBase()
            ->selectRaw("DATE(created_at) as day, {$aggregate} as total")
            ->groupByRaw('DATE(created_at)')
            ->pluck('total', 'day');
    }

    private function perService(Builder $orders, string $aggregate): Collection
    {
        return $this->withServices($orders)->toBase()
            ->selectRaw("services.name as service, {$aggregate} as total")
            ->groupBy('services.name')
            ->pluck('total', 'service');
    }

    private function withServices(Builder $orders): Builder
    {
        return $orders
            ->join('shop_services', 'shop_services.id', '=', 'orders.shop_service_id')
            ->join('services', 'services.id', '=', 'shop_services.service_id');
    }

    /** @return Collection<int, CarbonImmutable> */
    private function dates(): Collection
    {
        return Collection::times($this->days(), fn (int $day) => $this->start->addDays($day - 1));
    }

    private function percentage(int $part, int $whole): ?float
    {
        return $whole === 0 ? null : 100 * $part / $whole;
    }
}
