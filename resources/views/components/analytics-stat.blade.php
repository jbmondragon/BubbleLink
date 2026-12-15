@props(['label', 'value', 'change' => null, 'comparison' => null])

{{-- Headline metric with an optional change from the previous period. The slot explains the metric. --}}
<div class="owner-stat-card">
    <div class="owner-stat-label">{{ $label }}</div>
    <div class="owner-stat-value">{{ $value }}</div>

    @if ($change)
        {{-- Full class names, so Tailwind keeps them in the build. --}}
        <p @class([
            'analytics-change',
            'analytics-change--good' => $change['tone'] === 'good',
            'analytics-change--bad' => $change['tone'] === 'bad',
        ])>
            @if ($change['direction'] !== 'flat')
                <span aria-hidden="true">{{ $change['direction'] === 'up' ? '▲' : '▼' }}</span>
            @endif
            {{ $change['text'] }}
            <span class="analytics-change-context">vs {{ $comparison }}</span>
        </p>
    @endif

    <p class="analytics-stat-note">{{ $slot }}</p>
</div>
