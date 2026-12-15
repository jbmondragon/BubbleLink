<?php

namespace App\Http\Controllers;

use App\Services\ShopAnalytics;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Shows shop owners how their shops are performing.
 *
 * Responsibilities:
 * - Scope the report to the owner's shops and the chosen period
 * - Compare headline metrics with the previous period
 * - Prepare chart-ready values for the view
 */
class AnalyticsController extends Controller
{
    /** Period lengths divide evenly into their trend points, so no point covers a partial week. */
    private const PERIODS = [
        '30d' => ['label' => 'Last 30 days', 'previous' => 'previous 30 days', 'days' => 30, 'days_per_point' => 1],
        '13w' => ['label' => 'Last 13 weeks', 'previous' => 'previous 13 weeks', 'days' => 91, 'days_per_point' => 7],
        '52w' => ['label' => 'Last 52 weeks', 'previous' => 'previous 52 weeks', 'days' => 364, 'days_per_point' => 7],
    ];

    private const DEFAULT_PERIOD = '13w';

    public function __invoke(Request $request): View|RedirectResponse
    {
        $shops = $this->ownerShops($request)->orderBy('shop_name')->get();

        if ($shops->isEmpty()) {
            return redirect()
                ->route('shops.create')
                ->with('warning', 'Create your first shop before viewing analytics.');
        }

        $periodKey = (string) $request->string('period');
        $periodKey = array_key_exists($periodKey, self::PERIODS) ? $periodKey : self::DEFAULT_PERIOD;
        $period = self::PERIODS[$periodKey];

        $selectedShop = $shops->firstWhere('id', $request->integer('shop_id'));
        $today = CarbonImmutable::today();

        $analytics = new ShopAnalytics(
            $selectedShop ? [$selectedShop->id] : $shops->pluck('id')->all(),
            $today->subDays($period['days']),
            $today,
        );

        $summary = $analytics->summary();
        $previous = $analytics->previous();
        $previousSummary = $previous->isFullyCovered() ? $previous->summary() : null;
        $services = $analytics->services();

        return view('analytics.index', [
            'shops' => $shops,
            'selectedShop' => $selectedShop,
            'periods' => array_map(fn (array $option) => $option['label'], self::PERIODS),
            'periodKey' => $periodKey,
            'period' => $period,
            'firstDay' => $analytics->start,
            'lastDay' => $analytics->end->subDay(),
            'summary' => $summary,
            'hasComparison' => $previousSummary !== null,
            'changes' => $previousSummary ? $this->changes($summary, $previousSummary) : [],
            'trend' => $this->trendChart($analytics, $period['days_per_point']),
            'weekdays' => $analytics->weekdays(),
            'services' => $services,
            'timedServices' => $services->whereNotNull('turnaround_hours')->sortByDesc('turnaround_hours')->values(),
            'unpaidOrders' => $analytics->completedUnpaid()
                ->with(['customer', 'shopService.service'])
                ->oldest('created_at')
                ->limit(5)
                ->get(),
        ]);
    }

    /**
     * @return array<string, array{text: string, direction: string, tone: string}|null>
     */
    private function changes(array $current, array $previous): array
    {
        return [
            'revenue' => $this->relativeChange($current['revenue'], $previous['revenue']),
            'orders' => $this->relativeChange($current['orders'], $previous['orders']),
            'repeat_rate' => $this->pointChange($current['repeat_rate'], $previous['repeat_rate']),
            'rejection_rate' => $this->pointChange($current['rejection_rate'], $previous['rejection_rate'], lowerIsBetter: true),
            'turnaround_hours' => $this->relativeChange($current['turnaround_hours'], $previous['turnaround_hours'], lowerIsBetter: true),
        ];
    }

    private function relativeChange(int|float|null $current, int|float|null $previous, bool $lowerIsBetter = false): ?array
    {
        if ($current === null || ! $previous) {
            return null;
        }

        return $this->change(round(100 * ($current - $previous) / $previous), '%', $lowerIsBetter);
    }

    private function pointChange(?float $current, ?float $previous, bool $lowerIsBetter = false): ?array
    {
        if ($current === null || $previous === null) {
            return null;
        }

        // Compare the rounded figures people see, so the change always matches them.
        return $this->change(round(round($current, 1) - round($previous, 1), 1), ' pts', $lowerIsBetter);
    }

    private function change(float $value, string $unit, bool $lowerIsBetter): array
    {
        if ($value == 0.0) {
            return ['text' => '0'.$unit, 'direction' => 'flat', 'tone' => 'neutral'];
        }

        $isUp = $value > 0;

        return [
            'text' => ($isUp ? '+' : '−').abs($value).$unit,
            'direction' => $isUp ? 'up' : 'down',
            'tone' => $isUp !== $lowerIsBetter ? 'good' : 'bad',
        ];
    }

    /**
     * Positions are percentages of the plot area, so the chart scales to any width.
     */
    private function trendChart(ShopAnalytics $analytics, int $daysPerPoint): array
    {
        $trend = $analytics->trend($daysPerPoint);
        $highest = $trend->max('revenue');
        $axisMax = $this->niceMaximum($highest);
        $last = $trend->count() - 1;

        $points = $trend->map(fn (array $point, int $index) => [
            'x' => round(100 * $index / $last, 3),
            'y' => round(100 - 100 * $point['revenue'] / $axisMax, 3),
            'label' => $daysPerPoint === 1
                ? $point['start']->format('D, M j')
                : $point['start']->format('M j').' to '.$point['end']->format('M j'),
            'shortLabel' => $point['start']->format('M j'),
            'revenue' => '₱'.number_format($point['revenue']),
            'orders' => $point['orders'],
        ]);

        return [
            'unit' => $daysPerPoint === 1 ? 'day' : 'week',
            'points' => $points,
            'line' => $points->map(fn (array $point) => $point['x'].','.$point['y'])->implode(' '),
            'ticks' => collect([1, 0.75, 0.5, 0.25, 0])->map(fn (float $share) => [
                'y' => 100 - 100 * $share,
                'label' => $this->compactPesos($axisMax * $share, $axisMax),
            ]),
            'xLabels' => collect([0, 0.25, 0.5, 0.75, 1])->map(fn (float $share) => $points[(int) round($share * $last)]),
            'best' => $highest > 0 ? $points[$trend->search(fn (array $point) => $point['revenue'] === $highest)] : null,
        ];
    }

    /** Rounds up to a value that divides into four clean axis steps. */
    private function niceMaximum(float $value): float
    {
        if ($value <= 0) {
            return 400;
        }

        $step = $value / 4;
        $magnitude = 10 ** floor(log10($step));
        $multiple = collect([1, 2, 2.5, 5, 10])->first(fn (float $candidate) => $candidate * $magnitude >= $step, 10);

        return 4 * $multiple * $magnitude;
    }

    private function compactPesos(float $value, float $axisMax): string
    {
        return $axisMax >= 10000 && $value > 0
            ? '₱'.round($value / 1000, 1).'K'
            : '₱'.number_format($value);
    }
}
