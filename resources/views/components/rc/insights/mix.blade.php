{{--
    rc.insights.mix — a whole split into its parts, on a dark hero: one stacked bar and a
    legend of coloured dots (the Active screen: subscriptions by plan).
    TOKENS: .rc-ins-mix* + .rc-ins-mix-tone--1…6 (components/insights.css) → --rc-hero-tone-*.
    ZERO inline CSS: the segment widths are SVG geometry attributes, not style.

    Props: rows (list<array{label: string, count: int}>, largest first), label (aria name)
--}}
@props(['rows' => [], 'label' => ''])
@php
    // === CONSTANTS ===
    $TONES = 6;          // .rc-ins-mix-tone--1 … --6, then round again
    $GAP = 0.6;          // between segments, in viewBox units of 100

    $total = array_sum(array_column($rows, 'count'));
    $parts = [];
    $x = 0.0;
    foreach (array_values($rows) as $i => $row) {
        if ($total <= 0 || (int) $row['count'] <= 0) {
            continue;
        }
        $share = (int) $row['count'] / $total * 100;
        $parts[] = [
            'label' => $row['label'],
            'count' => (int) $row['count'],
            'percent' => (int) round($share),
            'tone' => $i % $TONES + 1,
            'x' => $x,
            'w' => max(0.0, $share - $GAP),
        ];
        $x += $share;
    }
@endphp
@if ($parts !== [])
    <div class="rc-ins-mix" role="group" aria-label="{{ $label }}">
        <svg class="rc-ins-mix__bar" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true">
            @foreach ($parts as $p)
                <rect class="rc-ins-mix-tone--{{ $p['tone'] }}" x="{{ round($p['x'], 3) }}" y="0" width="{{ round($p['w'], 3) }}" height="10" />
            @endforeach
        </svg>
        <ul class="rc-ins-mix__legend">
            @foreach ($parts as $p)
                <li class="rc-ins-mix__item">
                    <span class="rc-ins-mix__dot rc-ins-mix-tone--{{ $p['tone'] }}" aria-hidden="true"></span>
                    <span class="rc-ins-mix__name">{{ $p['label'] }}</span>
                    <span class="rc-ins-mix__value">{{ __('insights.active.mix_item', ['count' => number_format($p['count']), 'percent' => $p['percent']]) }}</span>
                </li>
            @endforeach
        </ul>
    </div>
@endif
