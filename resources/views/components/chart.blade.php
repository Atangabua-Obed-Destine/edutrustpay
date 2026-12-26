@props([
    'type' => 'column',          // column | line | bar (horizontal, for comparing facilities)
    'categories' => [],          // labels along the axis
    'series' => [],              // [['name' => ..., 'values' => [float|null, ...]], ...]
    'decimals' => 0,
    'unit' => null,
    'label' => null,             // what the chart shows, for screen readers
    'width' => 720,              // the drawing's width: wider for a full-width chart, so its text stays its size
    'links' => [],               // a page to open for each category (month or facility), or null: the chart's click-through
    'height' => 260,             // the drawing's height, for a column or line chart
    'scaleTo' => null,           // a value the scale reaches at least, such as how many facilities there are
])

{{--
    A chart drawn by hand in SVG, like the sparkline: no library, nothing to
    download, readable on a weak connection and printable. The data's table
    is always shown with it (identity is never colour alone, and four of the
    eight series colours sit under 3:1 against white).

    Colours: the eight slots of the validated categorical palette, in fixed
    order, so a series keeps its colour (checked for colour-blind separation:
    worst adjacent ΔE 11.8). Text stays in the console's inks. There is no
    ninth: a page with more than eight series adds the smallest up itself
    (BusinessService::drawn), and any still left over are named under the chart.

    With more than four lines, the first three have round markers and the others
    square ones, in the legend too: blue and violet, or orange and yellow, are
    too close to be told apart by colour where two lines cross.

    A month nobody reported is empty, never drawn at zero: a line breaks
    there and a column is simply absent.

    Interactive like PosInnova's charts (resources/js/charts.js): each month
    (or facility) is one hover zone with a guide line and a tooltip carrying
    every series' value; the legend hides and shows a series; columns grow and
    lines draw in. Without JavaScript the same words are in each zone's <title>.

    Click-through: where $links gives a page for a month or a facility, its
    whole hover zone is a link (an SVG <a>, so the keyboard reaches it too) and
    the tooltip says so.
--}}

@php
    $palette = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#6a4ce2', '#ec4647'];
    $notDrawn = array_column(array_slice(array_values($series), count($palette)), 'name');
    $series = array_slice(array_values($series), 0, count($palette));
    $shapes = $type === 'line' && count($series) > 4;
    $categories = array_values($categories);
    $n = count($categories);
    $all = collect($series)->flatMap(fn ($s) => $s['values'])->filter(fn ($v) => $v !== null);
    $percent = $unit && str_starts_with($unit, '%');
    $fmt = function ($v) use ($decimals, $percent) {
        // A percentage is never rounded up to 100% or down to 0% (share_number()).
        $shown = $percent && $v !== null ? share_number((float) $v / 100, $decimals) : (float) $v;

        return $v === null ? __('not reported') : number_format($shown, $percent && is_float($shown) ? max(1, $decimals) : $decimals, '.', ' ').($percent ? '%' : '');
    };

    // A scale from zero to a round number above the largest value.
    // Several series in a horizontal bar chart are stacked: the scale reaches the largest row total.
    $stacked = $type === 'bar' && count($series) > 1;
    $rowTotal = fn (int $i) => array_sum(array_map(fn ($s) => (float) ($s['values'][$i] ?? 0), $series));
    $max = max($stacked ? max(array_map($rowTotal, array_keys($categories)) ?: [0]) : (float) ($all->max() ?? 0), (float) ($scaleTo ?? 0), 0.0);
    $raw = $max > 0 ? $max / 4 : 1;
    $mag = 10 ** floor(log10($raw));
    $step = collect([1, 2, 2.5, 5, 10])->map(fn ($m) => $m * $mag)->first(fn ($s) => $s >= $raw) ?? 10 * $mag;
    $top = $step * max(1, (int) ceil(($max ?: 1) / $step));
    $ticks = range(0, (int) round($top / $step));

    $horizontal = $type === 'bar';
    $W = (int) $width;
    $tickText = fn ($v) => number_format($v, $step < 1 ? 1 : 0, '.', ' ');
    $padL = $horizontal ? 260 : (int) max(40, 14 + 6.8 * mb_strlen($tickText($top)));
    $padR = $horizontal ? 96 : 16;
    $padT = 12;
    $rowH = 26;
    $H = $horizontal ? $padT + max(1, $n) * $rowH + 28 : (int) $height;
    $links = array_values($links);
    $open = '&#10;'.e(__('Click to open'));
    // The zone's opening and closing tags: a link where there is a page to go to.
    $zoneOpen = fn (int $i, string $tip) => ! empty($links[$i])
        ? '<a href="'.e($links[$i]).'" class="etp-zone-link"><g data-tip="'.$tip.$open.'">'
        : '<g data-tip="'.$tip.'">';
    $zoneClose = fn (int $i) => ! empty($links[$i]) ? '</g></a>' : '</g>';
    $padB = $horizontal ? 28 : 40;
    $plotW = $W - $padL - $padR;
    $plotH = $H - $padT - $padB;
    $scale = fn ($v) => $top > 0 ? (float) $v / $top : 0;

    // Rounded data end, square at the baseline.
    $columnPath = function (float $x, float $w, float $h, float $base) {
        $r = min(4, $w / 2, $h);
        $y = $base - $h;
        return "M{$x},{$base} V".($y + $r)." Q{$x},{$y} ".($x + $r).",{$y} H".($x + $w - $r)." Q".($x + $w).",{$y} ".($x + $w).",".($y + $r)." V{$base} Z";
    };
    $barPath = function (float $y, float $h, float $w, float $base) {
        $r = min(4, $h / 2, $w);
        $x = $base + $w;
        return "M{$base},{$y} H".($x - $r)." Q{$x},{$y} {$x},".($y + $r)." V".($y + $h - $r)." Q{$x},".($y + $h)." ".($x - $r).",".($y + $h)." H{$base} Z";
    };
@endphp

@if ($n === 0 || $all->isEmpty())
    <p class="rounded border border-dashed border-rule-strong bg-surface px-4 py-6 text-center text-sm text-ink-muted">{{ __('Nothing reported for this yet.') }}</p>
@else
    <div data-etp-chart>
    @if (count($series) > 1)
        <ul class="etp-legend mb-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-ink-soft">
            @foreach ($series as $k => $s)
                <li><button type="button" data-s="{{ $k }}" aria-pressed="true" title="{{ __('Show or hide') }}"><span class="inline-block h-2.5 w-2.5 {{ $shapes ? ($k < 3 ? 'rounded-full' : 'rounded-[2px]') : 'rounded-sm' }}" style="background: {{ $palette[$k] }}"></span>{{ $s['name'] }}</button></li>
            @endforeach
        </ul>
    @endif
    <svg viewBox="0 0 {{ $W }} {{ $H }}" class="etp-chart h-auto w-full" role="img" aria-label="{{ $label }}" style="font-family: inherit">
        {{-- Recessive grid and scale. --}}
        @foreach ($ticks as $t)
            @php $v = $t * $step; @endphp
            @if ($horizontal)
                @php $x = $padL + $scale($v) * $plotW; @endphp
                <line x1="{{ $x }}" y1="{{ $padT }}" x2="{{ $x }}" y2="{{ $H - $padB }}" stroke="#eaecf0" stroke-width="1" />
                <text x="{{ $x }}" y="{{ $H - $padB + 16 }}" text-anchor="middle" font-size="11" fill="#667085">{{ $tickText($v) }}</text>
            @else
                @php $y = $padT + $plotH - $scale($v) * $plotH; @endphp
                <line x1="{{ $padL }}" y1="{{ $y }}" x2="{{ $W - $padR }}" y2="{{ $y }}" stroke="#eaecf0" stroke-width="1" />
                <text x="{{ $padL - 8 }}" y="{{ $y + 4 }}" text-anchor="end" font-size="11" fill="#667085">{{ $tickText($v) }}</text>
            @endif
        @endforeach

        @if ($horizontal)
            {{-- One row per facility, largest first; the value at the end of the bar. --}}
            @foreach ($categories as $i => $cat)
                @php
                    $v = $stacked ? $rowTotal($i) : ($series[0]['values'][$i] ?? null);
                    $y = $padT + $i * $rowH + 5; $h = $rowH - 10; $w = $v === null ? 0 : $scale($v) * $plotW;
                    $tip = e($cat).($stacked ? collect($series)->map(fn ($s) => '&#10;'.e($s['name'].': '.$fmt($s['values'][$i] ?? null)))->implode('').'&#10;'.e(__('Together').': '.$fmt($v)) : '&#10;'.e($fmt($v)));
                @endphp
                {!! $zoneOpen($i, $tip) !!}
                    <title>{{ $cat }}: {{ $fmt($v) }}</title>
                    <rect class="etp-band" x="0" y="{{ $padT + $i * $rowH }}" width="{{ $W }}" height="{{ $rowH }}" fill="transparent" />
                    <text x="{{ $padL - 8 }}" y="{{ $y + $h / 2 + 4 }}" text-anchor="end" font-size="12" fill="#475467">{{ \Illuminate\Support\Str::limit($cat, 40) }}</text>
                    @if ($stacked)
                        @php $x0 = $padL; @endphp
                        @foreach ($series as $k => $s)
                            @php $sv = (float) ($s['values'][$i] ?? 0); $sw = $scale($sv) * $plotW; @endphp
                            @if ($sw > 0)
                                <rect class="etp-grow-x" data-s="{{ $k }}" style="animation-delay: {{ $i * 35 }}ms" x="{{ $x0 }}" y="{{ $y }}" width="{{ max(0, $sw - 1) }}" height="{{ $h }}" rx="{{ $k === count($series) - 1 ? 3 : 0 }}" fill="{{ $palette[$k] }}" />
                                @php $x0 += $sw; @endphp
                            @endif
                        @endforeach
                    @elseif ($v !== null && $w > 0)
                        <path class="etp-grow-x" style="animation-delay: {{ $i * 35 }}ms" d="{{ $barPath($y, $h, $w, $padL) }}" fill="{{ $palette[0] }}" />
                    @endif
                    <text x="{{ $padL + $w + 6 }}" y="{{ $y + $h / 2 + 4 }}" font-size="11" fill="{{ $v === null ? '#667085' : '#101828' }}">{{ $v === null ? '—' : $fmt($v) }}</text>
                {!! $zoneClose($i) !!}
            @endforeach
        @else
            @php
                $band = $plotW / $n;
                $every = (int) ceil($n / 12);
                // The tooltip's words for a month: every series' value, escaped once here.
                $tipFor = fn (int $i, string $cat) => e($cat).collect($series)->map(fn ($s) => '&#10;'.e((count($series) > 1 ? $s['name'].': ' : '').$fmt($s['values'][$i] ?? null)))->implode('');
            @endphp
            @foreach ($categories as $i => $cat)
                @if ($i % $every === 0)
                    <text x="{{ $padL + $band * ($i + 0.5) }}" y="{{ $H - $padB + 18 }}" text-anchor="middle" font-size="11" fill="#667085">{{ $cat }}</text>
                @endif
            @endforeach
            <line x1="{{ $padL }}" y1="{{ $padT + $plotH }}" x2="{{ $W - $padR }}" y2="{{ $padT + $plotH }}" stroke="#d0d5dd" stroke-width="1" />

            @if ($type === 'column')
                @php $groupW = $band * 0.64; $barW = ($groupW - 2 * (count($series) - 1)) / count($series); @endphp
                @foreach ($categories as $i => $cat)
                    {!! $zoneOpen($i, $tipFor($i, $cat)) !!}
                        <title>{{ $cat }}@foreach ($series as $s) · {{ count($series) > 1 ? $s['name'].': ' : '' }}{{ $fmt($s['values'][$i] ?? null) }}@endforeach</title>
                        <rect class="etp-band" x="{{ $padL + $band * $i }}" y="{{ $padT }}" width="{{ $band }}" height="{{ $plotH }}" fill="transparent" />
                        @foreach ($series as $k => $s)
                            @php $v = $s['values'][$i] ?? null; $h = $v === null ? 0 : $scale($v) * $plotH; @endphp
                            @if ($v !== null && $h > 0)
                                <path class="etp-grow" data-s="{{ $k }}" style="animation-delay: {{ $i * 30 }}ms" d="{{ $columnPath($padL + $band * $i + ($band - $groupW) / 2 + $k * ($barW + 2), $barW, $h, $padT + $plotH) }}" fill="{{ $palette[$k] }}" />
                            @endif
                        @endforeach
                    {!! $zoneClose($i) !!}
                @endforeach
            @else
                @foreach ($series as $k => $s)
                    @php
                        $runs = [[]];
                        foreach ($s['values'] as $i => $v) {
                            if ($v === null) { $runs[] = []; continue; }
                            $runs[count($runs) - 1][] = round($padL + $band * ($i + 0.5), 1).','.round($padT + $plotH - $scale($v) * $plotH, 1);
                        }
                    @endphp
                    <g data-s="{{ $k }}">
                        @foreach ($runs as $run)
                            @if (count($run) > 1)
                                <polyline class="etp-draw" pathLength="1" points="{{ implode(' ', $run) }}" fill="none" stroke="{{ $palette[$k] }}" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" />
                            @endif
                        @endforeach
                        @foreach ($s['values'] as $i => $v)
                            @if ($v !== null && $shapes && $k >= 3)
                                <rect class="etp-dot" x="{{ $padL + $band * ($i + 0.5) - 4 }}" y="{{ $padT + $plotH - $scale($v) * $plotH - 4 }}" width="8" height="8" rx="1" fill="{{ $palette[$k] }}" stroke="#ffffff" stroke-width="2" />
                            @elseif ($v !== null)
                                <circle class="etp-dot" cx="{{ $padL + $band * ($i + 0.5) }}" cy="{{ $padT + $plotH - $scale($v) * $plotH }}" r="4" fill="{{ $palette[$k] }}" stroke="#ffffff" stroke-width="2" />
                            @endif
                        @endforeach
                    </g>
                @endforeach
                {{-- One hover zone per month: a guide line and every series' value. --}}
                @foreach ($categories as $i => $cat)
                    {!! $zoneOpen($i, $tipFor($i, $cat)) !!}
                        <title>{{ $cat }}@foreach ($series as $s) · {{ count($series) > 1 ? $s['name'].': ' : '' }}{{ $fmt($s['values'][$i] ?? null) }}@endforeach</title>
                        <rect class="etp-band" x="{{ $padL + $band * $i }}" y="{{ $padT }}" width="{{ $band }}" height="{{ $plotH }}" fill="transparent" />
                        <line class="etp-guide" x1="{{ $padL + $band * ($i + 0.5) }}" y1="{{ $padT }}" x2="{{ $padL + $band * ($i + 0.5) }}" y2="{{ $padT + $plotH }}" />
                    {!! $zoneClose($i) !!}
                @endforeach
            @endif
        @endif
    </svg>
    @if ($notDrawn)
        <p class="mt-1 text-xs text-ink-muted">{{ __('This chart has room for :n. Not drawn: :names.', ['n' => count($palette), 'names' => implode(', ', $notDrawn)]) }}</p>
    @endif
    </div>
@endif
