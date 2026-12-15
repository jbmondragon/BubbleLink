<x-app-layout>
    {{--
        Shop owner analytics page.
        Charts are plain HTML and SVG. Every chart has labels or a table with the same numbers.
    --}}

    @php
        $percent = fn (?float $value) => $value === null ? '–' : round($value, 1).'%';
        $hours = fn (?float $value) => $value === null ? '–' : round($value, 1).' hrs';
        $pesos = fn (float $value) => '₱'.number_format($value);
        $busiest = $weekdays->sortByDesc('average')->first();
        $quietest = $weekdays->sortBy('average')->first();
        $maxAverage = max($weekdays->max('average'), 0.01);
        $totalServiceRevenue = $services->sum('revenue');
        $maxServiceRevenue = max($services->max('revenue') ?? 0, 1);
        $maxTurnaround = max($timedServices->max('turnaround_hours') ?? 0, 0.01);
    @endphp

    <div class="owner-page">
        <div class="owner-page-container">
            <div class="owner-page-header">
                <div>
                    <div class="owner-eyebrow">Management</div>
                    <h1 class="owner-page-title">Analytics</h1>
                    <p class="owner-page-copy">
                        Orders placed {{ $firstDay->format('M j, Y') }} to {{ $lastDay->format('M j, Y') }}. Today is left out until the day is complete.
                    </p>
                </div>
                <a href="{{ route('dashboard') }}" class="owner-back-link">Back to Dashboard</a>
            </div>

            <x-management-nav />

            <!-- One set of filters scopes every number and chart below it. -->
            <div class="analytics-filters">
                <nav class="analytics-periods" aria-label="Period">
                    @foreach ($periods as $key => $label)
                        <a
                            href="{{ route('analytics.index', array_filter(['period' => $key, 'shop_id' => $selectedShop?->id])) }}"
                            @class(['analytics-period', 'analytics-period--active' => $key === $periodKey])
                            @if ($key === $periodKey) aria-current="true" @endif
                        >{{ $label }}</a>
                    @endforeach
                </nav>

                @if ($shops->count() > 1)
                    <form method="GET" action="{{ route('analytics.index') }}" class="analytics-shop-filter">
                        <input type="hidden" name="period" value="{{ $periodKey }}">
                        <label for="analytics_shop_id" class="sr-only">Shop</label>
                        <select id="analytics_shop_id" name="shop_id" class="owner-form-control">
                            <option value="">All shops</option>
                            @foreach ($shops as $shop)
                                <option value="{{ $shop->id }}" @selected($selectedShop?->is($shop))>{{ $shop->shop_name }}</option>
                            @endforeach
                        </select>
                        <x-primary-button>Apply</x-primary-button>
                    </form>
                @endif
            </div>

            @if ($summary['orders'] === 0)
                <div class="owner-panel">
                    <h2 class="owner-section-title">No orders in this period</h2>
                    <p class="owner-section-copy">Try a longer period, or check back after your next order.</p>
                </div>
            @else
                <div class="owner-stat-grid">
                    <x-analytics-stat label="Revenue" :value="$pesos($summary['revenue'])" :change="$changes['revenue'] ?? null" :comparison="$period['previous']">
                        Paid orders that were not rejected
                    </x-analytics-stat>
                    <x-analytics-stat label="Orders" :value="number_format($summary['orders'])" :change="$changes['orders'] ?? null" :comparison="$period['previous']">
                        All orders placed, including rejected
                    </x-analytics-stat>
                    <x-analytics-stat label="Repeat customers" :value="$percent($summary['repeat_rate'])" :change="$changes['repeat_rate'] ?? null" :comparison="$period['previous']">
                        Share of customers who ordered more than once
                    </x-analytics-stat>
                    <x-analytics-stat label="Rejection rate" :value="$percent($summary['rejection_rate'])" :change="$changes['rejection_rate'] ?? null" :comparison="$period['previous']">
                        Share of answered orders that were rejected
                    </x-analytics-stat>
                    <x-analytics-stat label="Typical turnaround" :value="$hours($summary['turnaround_hours'])" :change="$changes['turnaround_hours'] ?? null" :comparison="$period['previous']">
                        Median time from starting an order to completing it
                    </x-analytics-stat>
                    <x-analytics-stat label="Completed but unpaid" :value="$pesos($summary['unpaid_total'])">
                        From {{ number_format($summary['unpaid_orders']) }} {{ Str::plural('order', $summary['unpaid_orders']) }}
                    </x-analytics-stat>
                </div>

                @unless ($hasComparison)
                    <p class="analytics-footnote">There are not enough earlier orders to compare with the {{ $period['previous'] }}.</p>
                @endunless

                <div class="analytics-panels">
                    <section class="owner-panel analytics-panel--wide" aria-labelledby="trend-title">
                        <h2 id="trend-title" class="owner-section-title">Revenue by {{ $trend['unit'] }}</h2>
                        <p class="owner-section-copy">
                            @if ($trend['best'])
                                Best {{ $trend['unit'] }}: {{ $trend['best']['label'] }}, with {{ $trend['best']['revenue'] }}.
                            @endif
                            Grouped by the date each order was placed.
                        </p>

                        <div
                            class="trend-chart"
                            x-data="trendChart(@js($trend['points']))"
                            x-ref="plot"
                            tabindex="0"
                            role="group"
                            aria-label="Revenue by {{ $trend['unit'] }}. Use the left and right arrow keys to read each {{ $trend['unit'] }}."
                            @pointermove="followPointer($event)"
                            @pointerdown="followPointer($event)"
                            @pointerleave="active = null"
                            @focus="active ??= points.length - 1"
                            @blur="active = null"
                            @keydown.left.prevent="step(-1)"
                            @keydown.right.prevent="step(1)"
                        >
                            @foreach ($trend['ticks'] as $tick)
                                <div @class(['trend-gridline', 'trend-gridline--base' => $loop->last]) style="top: {{ $tick['y'] }}%"><span>{{ $tick['label'] }}</span></div>
                            @endforeach

                            <svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
                                <polygon class="trend-area" points="0,100 {{ $trend['line'] }} 100,100" />
                                <polyline class="trend-line" points="{{ $trend['line'] }}" />
                            </svg>

                            <template x-if="point">
                                <div>
                                    <div class="trend-crosshair" :style="`left: ${point.x}%`"></div>
                                    <div class="trend-dot" :style="`left: ${point.x}%; top: ${point.y}%`"></div>
                                    <div class="chart-tooltip chart-tooltip--trend" role="status" :style="`left: ${point.x}%; transform: translateX(-${point.x}%)`">
                                        <strong x-text="point.revenue"></strong>
                                        <span x-text="`${point.orders} ${point.orders === 1 ? 'order' : 'orders'}`"></span>
                                        <span x-text="point.label"></span>
                                    </div>
                                </div>
                            </template>
                        </div>
                        <div class="trend-x-axis" aria-hidden="true">
                            @foreach ($trend['xLabels'] as $label)
                                <span style="left: {{ $label['x'] }}%; transform: translateX(-{{ $label['x'] }}%)">{{ $label['shortLabel'] }}</span>
                            @endforeach
                        </div>

                        <details class="chart-table">
                            <summary>View as table</summary>
                            <div class="chart-table-scroll">
                                <table class="owner-table">
                                    <thead><tr><th>{{ ucfirst($trend['unit']) }}</th><th>Revenue</th><th>Orders</th></tr></thead>
                                    <tbody>
                                        @foreach ($trend['points'] as $point)
                                            <tr><td>{{ $point['label'] }}</td><td>{{ $point['revenue'] }}</td><td>{{ $point['orders'] }}</td></tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    </section>

                    <section class="owner-panel" aria-labelledby="weekday-title">
                        <h2 id="weekday-title" class="owner-section-title">Busiest days</h2>
                        <p class="owner-section-copy">
                            @if (round($busiest['average'], 1) === round($quietest['average'], 1))
                                Orders are spread evenly across the week.
                            @else
                                {{ $busiest['day'] }} is busiest and {{ $quietest['day'] }} is quietest. Average orders placed per day.
                            @endif
                        </p>

                        <ul class="column-chart">
                            @foreach ($weekdays as $weekday)
                                <li tabindex="0" aria-label="{{ $weekday['day'] }}: {{ number_format($weekday['average'], 1) }} orders on average, {{ $weekday['orders'] }} in total">
                                    <div class="column-chart-plot">
                                        <span class="chart-value">{{ number_format($weekday['average'], 1) }}</span>
                                        <div class="column-chart-bar" style="height: {{ round(82 * $weekday['average'] / $maxAverage, 2) }}%"></div>
                                    </div>
                                    <span class="chart-label">{{ substr($weekday['day'], 0, 3) }}</span>
                                    <div class="chart-tooltip" aria-hidden="true">
                                        <strong>{{ number_format($weekday['average'], 1) }} per day</strong>
                                        <span>{{ $weekday['orders'] }} {{ Str::plural('order', $weekday['orders']) }} in total</span>
                                        <span>{{ $weekday['day'] }}</span>
                                    </div>
                                </li>
                            @endforeach
                        </ul>

                        <details class="chart-table">
                            <summary>View as table</summary>
                            <table class="owner-table">
                                <thead><tr><th>Day</th><th>Average orders</th><th>Total orders</th></tr></thead>
                                <tbody>
                                    @foreach ($weekdays as $weekday)
                                        <tr><td>{{ $weekday['day'] }}</td><td>{{ number_format($weekday['average'], 1) }}</td><td>{{ $weekday['orders'] }}</td></tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </details>
                    </section>

                    <section class="owner-panel" aria-labelledby="service-title">
                        <h2 id="service-title" class="owner-section-title">Top services</h2>
                        <p class="owner-section-copy">
                            @if ($totalServiceRevenue > 0)
                                {{ ucfirst($services->first()['name']) }} brings in {{ round(100 * $services->first()['revenue'] / $totalServiceRevenue) }}% of revenue.
                            @else
                                No paid orders in this period yet.
                            @endif
                        </p>

                        <ul class="bar-chart">
                            @foreach ($services as $service)
                                <li tabindex="0" aria-label="{{ ucfirst($service['name']) }}: {{ $pesos($service['revenue']) }} in revenue, {{ $service['orders'] }} {{ Str::plural('order', $service['orders']) }} placed">
                                    <span class="chart-label">{{ ucfirst($service['name']) }}</span>
                                    <div class="bar-chart-plot">
                                        <div class="bar-chart-bar" style="width: {{ round(78 * $service['revenue'] / $maxServiceRevenue, 2) }}%"></div>
                                        <span class="chart-value">{{ $pesos($service['revenue']) }}</span>
                                    </div>
                                    <div class="chart-tooltip" aria-hidden="true">
                                        <strong>{{ $pesos($service['revenue']) }}</strong>
                                        <span>{{ $service['orders'] }} {{ Str::plural('order', $service['orders']) }} placed</span>
                                        <span>{{ ucfirst($service['name']) }}</span>
                                    </div>
                                </li>
                            @endforeach
                        </ul>

                        <details class="chart-table">
                            <summary>View as table</summary>
                            <table class="owner-table">
                                <thead><tr><th>Service</th><th>Revenue</th><th>Orders</th></tr></thead>
                                <tbody>
                                    @foreach ($services as $service)
                                        <tr><td>{{ ucfirst($service['name']) }}</td><td>{{ $pesos($service['revenue']) }}</td><td>{{ $service['orders'] }}</td></tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </details>
                    </section>

                    <!-- Every bar is labeled with its only value, so this chart needs no tooltip or table. -->
                    <section class="owner-panel" aria-labelledby="turnaround-title">
                        <h2 id="turnaround-title" class="owner-section-title">Turnaround by service</h2>
                        <p class="owner-section-copy">Median time from starting an order to completing it.</p>

                        @if ($timedServices->isEmpty())
                            <p class="owner-empty-copy mt-4">No timed, completed orders in this period yet.</p>
                        @else
                            <ul class="bar-chart">
                                @foreach ($timedServices as $service)
                                    <li>
                                        <span class="chart-label">{{ ucfirst($service['name']) }}</span>
                                        <div class="bar-chart-plot">
                                            <div class="bar-chart-bar" style="width: {{ round(78 * $service['turnaround_hours'] / $maxTurnaround, 2) }}%"></div>
                                            <span class="chart-value">{{ $hours($service['turnaround_hours']) }}</span>
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </section>

                    <section class="owner-panel" aria-labelledby="unpaid-title">
                        <div class="owner-panel-header">
                            <div>
                                <h2 id="unpaid-title" class="owner-section-title">Oldest unpaid orders</h2>
                                <p class="owner-section-copy">Completed orders to follow up on.</p>
                            </div>
                            @if ($summary['unpaid_orders'] > 0)
                                <a
                                    href="{{ route('orders.index', array_filter(['shop_id' => $selectedShop?->id, 'status' => 'completed', 'payment_status' => 'unpaid', 'from_date' => $firstDay->toDateString(), 'to_date' => $lastDay->toDateString()])) }}"
                                    class="owner-muted-link"
                                >View all {{ $summary['unpaid_orders'] }}</a>
                            @endif
                        </div>

                        <div class="owner-table-wrap">
                            <table class="owner-table">
                                <thead><tr><th>Customer</th><th>Service</th><th>Placed</th><th>Amount</th></tr></thead>
                                <tbody>
                                    @forelse ($unpaidOrders as $order)
                                        <tr>
                                            <td>
                                                <div class="owner-row-title">{{ $order->customer?->name ?? 'Unknown customer' }}</div>
                                                <div class="owner-row-meta">Order #{{ $order->id }}</div>
                                            </td>
                                            <td>{{ ucfirst($order->shopService->service->name) }}</td>
                                            <td>{{ $order->created_at->format('M j, Y') }}</td>
                                            <td>₱{{ number_format((float) $order->total_price, 2) }}</td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="4" class="owner-table-empty">Every completed order has been paid.</td></tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </section>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
