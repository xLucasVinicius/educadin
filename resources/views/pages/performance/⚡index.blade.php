<?php

use App\Support\Money;
use App\Support\Performance;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Performance')] class extends Component {
    /** Os gráficos carregam logo depois da página abrir (wire:init), com esqueleto no lugar. */
    public bool $ready = false;

    public function load(): void
    {
        $this->ready = true;
    }

    /** Seletores de cada card: anos ("2026") e meses ("2026-11"). */
    public string $annualYear = '';

    public string $categoryYear = '';

    public string $compareMonth = '';

    public string $donutMonth = '';

    public string $controlMonth = '';

    public function mount(): void
    {
        $this->annualYear = $this->categoryYear = (string) now()->year;
        $this->compareMonth = $this->donutMonth = $this->controlMonth = now()->format('Y-m');
    }

    /** No plano Gratuito só vale o mês e o ano atuais. */
    #[Computed]
    public function fullHistory(): bool
    {
        return \App\Support\PlanLimits::hasFullHistory(Auth::user());
    }

    protected function year(string $value): int
    {
        if (! $this->fullHistory) {
            return (int) now()->year;
        }

        $year = (int) $value;

        return $year >= 2000 && $year <= 2100 ? $year : (int) now()->year;
    }

    protected function month(string $value): string
    {
        if (! $this->fullHistory) {
            return now()->format('Y-m');
        }

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) ? $value : now()->format('Y-m');
    }

    /**
     * Anos que o usuário pode escolher (inclui o já selecionado).
     *
     * @return array<int, int>
     */
    #[Computed]
    public function yearOptions(): array
    {
        $years = array_unique([...Performance::years(Auth::id()), $this->year($this->annualYear), $this->year($this->categoryYear)]);
        rsort($years);

        return $years;
    }

    /**
     * Meses que o usuário pode escolher (inclui os já selecionados).
     *
     * @return array<string, string> "2026-11" => "11/2026"
     */
    #[Computed]
    public function monthOptions(): array
    {
        $months = array_unique([
            ...Performance::months(Auth::id()),
            $this->month($this->compareMonth),
            $this->month($this->donutMonth),
            $this->month($this->controlMonth),
        ]);
        rsort($months);

        return collect($months)->mapWithKeys(fn (string $m) => [$m => substr($m, 5, 2).'/'.substr($m, 0, 4)])->all();
    }

    /**
     * Gráfico de barras do ano: receitas x despesas por mês, já com a geometria SVG.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function annualChart(): array
    {
        $year = $this->year($this->annualYear);
        $data = Performance::annual(Auth::id(), $year);
        $names = Performance::monthNames($year);

        $width = 960;
        $left = 64;
        $right = 12;
        $top = 12;
        $bottom = 250;

        $max = max(10000, ...array_map(fn ($m) => max($m['income'], $m['expense']), $data));
        $ticks = Money::niceTicks(0, $max);
        $axisMax = end($ticks);
        $y = fn (int $v): float => $bottom - $v / $axisMax * ($bottom - $top);

        $column = ($width - $left - $right) / 12;
        $barWidth = 22;

        $months = [];
        foreach ($data as $i => $month) {
            $center = $left + $column * ($i + 0.5);
            $result = $month['income'] - $month['expense'];

            $months[] = [
                'i' => $i,
                'label' => $names[$i]['label'],
                'full' => $names[$i]['full'],
                'center' => round($center, 1),
                'column' => round($column, 1),
                'incomeX' => round($center - $barWidth - 1.5, 1),
                'expenseX' => round($center + 1.5, 1),
                'incomeY' => round($y($month['income']), 1),
                'expenseY' => round($y($month['expense']), 1),
                'income' => $month['income'],
                'expense' => $month['expense'],
                'result' => $result,
            ];
        }

        return [
            'year' => $year,
            'months' => $months,
            'ticks' => array_map(fn (int $t) => ['y' => round($y($t), 1), 'label' => Money::compact($t)], $ticks),
            'barWidth' => $barWidth,
            'width' => $width,
            'height' => 274,
            'left' => $left,
            'right' => $right,
            'top' => $top,
            'bottom' => $bottom,
            'income' => array_sum(array_column($data, 'income')),
            'expense' => array_sum(array_column($data, 'expense')),
        ];
    }

    /**
     * Linhas de gasto por categoria ao longo do ano, com a geometria SVG.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function categoryChart(): array
    {
        $year = $this->year($this->categoryYear);
        $data = Performance::categoriesByMonth(Auth::id(), $year);
        $names = Performance::monthNames($year);

        $width = 960;
        $left = 64;
        $right = 20;
        $top = 12;
        $bottom = 150;

        $max = 10000;
        foreach ($data as $category) {
            $max = max($max, ...$category['months']);
        }
        $ticks = Money::niceTicks(0, $max);
        $axisMax = end($ticks);
        $y = fn (int $v): float => $bottom - $v / $axisMax * ($bottom - $top);
        $x = fn (int $i): float => $left + $i * ($width - $left - $right) / 11;

        $series = [];
        $index = 0;
        foreach ($data as $key => $category) {
            $points = [];
            foreach ($category['months'] as $i => $value) {
                $points[] = ['x' => round($x($i), 1), 'y' => round($y($value), 1), 'value' => $value];
            }

            $series[] = [
                'key' => (string) $key,
                'label' => $category['label'],
                'color' => Performance::PALETTE[$index % count(Performance::PALETTE)],
                'points' => $points,
                'line' => implode(' ', array_map(fn ($p) => $p['x'].','.$p['y'], $points)),
            ];
            $index++;
        }

        // Dados para o balão: valores já formatados de cada categoria em cada mês.
        $rows = [];
        foreach ($names as $i => $name) {
            $rows[] = [
                'full' => $name['full'],
                'values' => collect($series)->mapWithKeys(fn ($s) => [$s['key'] => Money::format($s['points'][$i]['value'])])->all(),
            ];
        }

        return [
            'year' => $year,
            'series' => $series,
            'rows' => $rows,
            'months' => array_map(fn ($i) => ['i' => $i, 'x' => round($x($i), 1), 'label' => $names[$i]['label']], range(0, 11)),
            'ticks' => array_map(fn (int $t) => ['y' => round($y($t), 1), 'label' => Money::compact($t)], $ticks),
            'width' => $width,
            'height' => 174,
            'left' => $left,
            'right' => $right,
            'top' => $top,
            'bottom' => $bottom,
        ];
    }

    /**
     * Comparativo do mês escolhido com o mês anterior (contas).
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function comparison(): array
    {
        $month = $this->month($this->compareMonth);
        $previous = CarbonImmutable::parse($month.'-01')->subMonthNoOverflow()->format('Y-m');

        $now = Performance::monthTotals(Auth::id(), $month);
        $before = Performance::monthTotals(Auth::id(), $previous);

        $rows = [];
        foreach ([
            'income' => [__('Income'), $now['income'], $before['income'], true],
            'expense' => [__('Expenses'), $now['expense'], $before['expense'], false],
            'result' => [__('Result'), $now['income'] - $now['expense'], $before['income'] - $before['expense'], true],
        ] as $key => [$label, $current, $prior, $higherIsBetter]) {
            $variation = Performance::variation($current, $prior);

            $rows[] = [
                'key' => $key,
                'label' => $label,
                'current' => $current,
                'previous' => $prior,
                'variation' => $variation,
                // Verde quando melhora (mais receita, menos despesa), vermelho quando piora.
                'good' => $variation === null || $variation == 0 ? null : (($variation > 0) === $higherIsBetter),
            ];
        }

        return ['month' => substr($month, 5, 2).'/'.substr($month, 0, 4), 'previous' => substr($previous, 5, 2).'/'.substr($previous, 0, 4), 'rows' => $rows];
    }

    /**
     * @return array<int, array{label: string, amount: int, percent: float, share: float, start: float, color: string}>
     */
    #[Computed]
    public function spending(): array
    {
        return Performance::spendingByCategory(Auth::id(), $this->month($this->donutMonth));
    }

    /**
     * @return array{essential: int, other: int, total: int, essentialPercent: float, otherPercent: float}
     */
    #[Computed]
    public function control(): array
    {
        $split = Performance::essentialSplit(Auth::id(), $this->month($this->controlMonth));
        $total = $split['essential'] + $split['other'];

        return $split + [
            'total' => $total,
            'essentialPercent' => $total > 0 ? round($split['essential'] / $total * 100, 1) : 0.0,
            'otherPercent' => $total > 0 ? round($split['other'] / $total * 100, 1) : 0.0,
        ];
    }
}; ?>

<section class="flex w-full flex-col gap-3 lg:h-[calc(100dvh-4rem)]" wire:init="load">
    <div>
        <h1 class="text-2xl font-extrabold tracking-tight text-ink sm:text-[28px]">{{ __('Performance') }}</h1>
        <p class="mt-1 text-sm text-muted">{{ __('Understand how your money moved over time.') }}</p>
        @unless ($this->fullHistory)
            <div class="mt-2 flex items-center gap-2 text-xs text-muted" data-test="history-locked">
                <flux:icon.lock-closed class="size-3.5 text-neg" />
                {{ __('The Free plan shows the current month and year. Premium unlocks the full history.') }}
                <a href="{{ route('plans.index') }}" wire:navigate class="font-semibold text-brand-ink underline underline-offset-4">{{ __('See plans') }}</a>
            </div>
        @endunless
    </div>

    @if (! $ready)
        {{-- Esqueleto: mesma grade e tamanhos dos cinco blocos --}}
        <div class="grid gap-3 md:grid-cols-3 lg:min-h-0 lg:flex-1 lg:grid-rows-[minmax(0,1fr)_minmax(0,1.25fr)]" data-test="performance-skeleton">
            @foreach (['md:col-span-2', '', 'md:col-span-2', ''] as $span)
                <div class="{{ $span }} flex h-80 flex-col gap-3 rounded-2xl border border-line bg-surface p-4 lg:h-auto lg:min-h-0">
                    <div class="flex justify-between">
                        <x-skeleton class="h-4 w-44" />
                        <x-skeleton class="h-7 w-24" />
                    </div>
                    <x-skeleton class="h-6 w-32" />
                    <x-skeleton class="min-h-0 w-full flex-1" />
                </div>
            @endforeach
        </div>
    @else
    <div class="grid gap-3 md:grid-cols-3 lg:min-h-0 lg:flex-1 lg:grid-rows-[minmax(0,1fr)]">
        {{-- Desempenho anual --}}
        @php
            $annual = $this->annualChart;
            $annualResult = $annual['income'] - $annual['expense'];
        @endphp
        <div class="relative flex flex-col t-fade rounded-2xl border border-line bg-surface p-4 md:col-span-2 lg:min-h-0" data-test="annual-card">
            <x-skeleton-overlay target="annualYear" />
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <flux:heading>{{ __('Annual performance') }}</flux:heading>
                    <div @class(['text-xl font-extrabold tabular-nums', 'text-pos' => $annualResult > 0, 'text-neg' => $annualResult < 0, 'text-ink' => $annualResult === 0]) data-countup="{{ $annualResult }}" data-countup-plus>
                        {{ $annualResult > 0 ? '+' : '' }}{{ Money::format($annualResult) }}
                    </div>
                    <div class="text-xs text-muted">
                        {{ __('Income') }} <span class="text-pos tabular-nums" data-countup="{{ $annual['income'] }}">{{ Money::format($annual['income']) }}</span>
                        · {{ __('Expenses') }} <span class="text-neg tabular-nums" data-countup="{{ $annual['expense'] }}">{{ Money::format($annual['expense']) }}</span>
                    </div>
                </div>

                <flux:select wire:model.live="annualYear" size="sm" class="!w-28" :disabled="! $this->fullHistory" :aria-label="__('Year')">
                    @foreach ($this->yearOptions as $year)
                        <flux:select.option value="{{ $year }}">{{ $year }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <svg
                viewBox="0 0 {{ $annual['width'] }} {{ $annual['height'] }}"
                class="mt-2 w-full lg:min-h-0 lg:flex-1"
                role="img"
                aria-label="{{ __('Annual performance') }}"
                x-data="{ active: null }"
                x-on:mouseleave="active = null"
                wire:key="annual-chart-{{ $annual['year'] }}"
            >
                @foreach ($annual['ticks'] as $tick)
                    <line x1="{{ $annual['left'] }}" x2="{{ $annual['width'] - $annual['right'] }}" y1="{{ $tick['y'] }}" y2="{{ $tick['y'] }}" style="stroke: var(--site-line)" />
                    <text x="{{ $annual['left'] - 8 }}" y="{{ $tick['y'] + 4 }}" text-anchor="end" style="fill: var(--site-muted)" font-size="11">{{ $tick['label'] }}</text>
                @endforeach

                @foreach ($annual['months'] as $m)
                    <rect x="{{ $m['incomeX'] }}" y="{{ $m['incomeY'] }}" width="{{ $annual['barWidth'] }}" height="{{ $annual['bottom'] - $m['incomeY'] }}" rx="2" class="t-bar-svg" style="fill: var(--site-pos); --t-delay: {{ 120 + $m['i'] * 50 }}ms" data-test="bar-income-{{ $m['i'] }}" />
                    <rect x="{{ $m['expenseX'] }}" y="{{ $m['expenseY'] }}" width="{{ $annual['barWidth'] }}" height="{{ $annual['bottom'] - $m['expenseY'] }}" rx="2" class="t-bar-svg" style="fill: var(--site-neg); --t-delay: {{ 150 + $m['i'] * 50 }}ms" data-test="bar-expense-{{ $m['i'] }}" />
                    <text x="{{ $m['center'] }}" y="{{ $annual['bottom'] + 20 }}" text-anchor="middle" style="fill: var(--site-muted)" font-size="12">{{ $m['label'] }}</text>
                @endforeach

                @foreach ($annual['months'] as $m)
                    <rect
                        x="{{ $m['center'] - $m['column'] / 2 }}" y="{{ $annual['top'] }}" width="{{ $m['column'] }}" height="{{ $annual['bottom'] - $annual['top'] + 24 }}"
                        fill="transparent" x-on:mouseenter="active = {{ $m['i'] }}" x-on:touchstart.passive="active = {{ $m['i'] }}"
                        x-bind:fill="active === {{ $m['i'] }} ? 'rgba(127,127,127,0.10)' : 'transparent'"
                    />
                @endforeach

                @foreach ($annual['months'] as $m)
                    @php
                        $tipW = 150;
                        $tipH = 66;
                        $tipX = max(4, min($m['center'] - $tipW / 2, $annual['width'] - $tipW - 4));
                    @endphp
                    <g style="display: none" x-show="active === {{ $m['i'] }}" pointer-events="none" data-test="annual-tooltip-{{ $m['i'] }}">
                        <rect x="{{ $tipX }}" y="2" width="{{ $tipW }}" height="{{ $tipH }}" rx="6" style="fill: var(--site-surface-2); stroke: var(--site-line)" />
                        <text x="{{ $tipX + 10 }}" y="19" style="fill: var(--site-muted)" font-size="11">{{ $m['full'] }}</text>
                        <text x="{{ $tipX + 10 }}" y="36" style="fill: var(--site-pos)" font-size="12">{{ __('Income') }}: {{ Money::format($m['income']) }}</text>
                        <text x="{{ $tipX + 10 }}" y="50" style="fill: var(--site-neg)" font-size="12">{{ __('Expenses') }}: {{ Money::format($m['expense']) }}</text>
                        <text x="{{ $tipX + 10 }}" y="63" style="fill: var(--site-ink)" font-size="12" font-weight="600">{{ __('Result') }}: {{ Money::format($m['result']) }}</text>
                    </g>
                @endforeach
            </svg>

            <div class="flex shrink-0 justify-center gap-4 text-xs text-muted">
                <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-pos"></span>{{ __('Income') }}</span>
                <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-neg"></span>{{ __('Expenses') }}</span>
            </div>
        </div>

        <div class="flex flex-col gap-3 lg:min-h-0">
            {{-- Comparativo com o mês anterior --}}
            @php
                $comparison = $this->comparison;
            @endphp
            <div class="relative flex flex-col t-fade rounded-2xl border border-line bg-surface p-4 lg:min-h-0 lg:flex-1 lg:py-3" data-test="comparison-card">
            <x-skeleton-overlay target="compareMonth" />
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <flux:heading>{{ __('Compared to the previous month') }}</flux:heading>
                        <div class="text-xs text-muted">{{ $comparison['month'] }} {{ __('vs') }} {{ $comparison['previous'] }}</div>
                    </div>

                    <flux:select wire:model.live="compareMonth" size="sm" class="!w-32" :disabled="! $this->fullHistory" :aria-label="__('Month')">
                        @foreach ($this->monthOptions as $value => $label)
                            <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                <ul class="mt-2 divide-y divide-line">
                    @foreach ($comparison['rows'] as $row)
                        <li wire:key="compare-{{ $row['key'] }}" data-test="compare-{{ $row['key'] }}" class="flex items-center justify-between gap-3 py-1.5">
                            <div class="min-w-0">
                                <div class="text-sm text-muted">{{ $row['label'] }}</div>
                                <div class="text-xs text-muted">{{ __('Previous month') }}: {{ Money::format($row['previous']) }}</div>
                            </div>
                            <div class="shrink-0 text-right">
                                <div class="text-lg font-extrabold tabular-nums text-ink" data-countup="{{ $row['current'] }}">{{ Money::format($row['current']) }}</div>
                                @if ($row['variation'] === null)
                                    <span class="text-xs text-muted">{{ __('No base to compare') }}</span>
                                @else
                                    <span @class(['text-xs font-medium', 'text-pos' => $row['good'] === true, 'text-neg' => $row['good'] === false, 'text-muted' => $row['good'] === null])>
                                        {{ $row['variation'] > 0 ? '▲ +' : ($row['variation'] < 0 ? '▼ ' : '') }}{{ number_format($row['variation'], 1, ',', '.') }}%
                                    </span>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            </div>

        </div>
    </div>

    <div class="grid gap-3 md:grid-cols-3 lg:min-h-0 lg:flex-[1.25] lg:grid-rows-[minmax(0,1fr)]">
        {{-- Categorias por mês --}}
        @php
            $cat = $this->categoryChart;
        @endphp
        <div class="relative flex flex-col t-fade rounded-2xl border border-line bg-surface p-4 md:col-span-2 lg:min-h-0" data-test="categories-card">
            <x-skeleton-overlay target="categoryYear" />
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <flux:heading>{{ __('Categories by month') }}</flux:heading>
                    <div class="text-xs text-muted">{{ __('Accounts and cards together') }}</div>
                </div>

                <flux:select wire:model.live="categoryYear" size="sm" class="!w-28" :disabled="! $this->fullHistory" :aria-label="__('Year')">
                    @foreach ($this->yearOptions as $year)
                        <flux:select.option value="{{ $year }}">{{ $year }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($cat['series'] === [])
                <div class="flex flex-1 items-center justify-center text-sm text-muted">{{ __('No expenses in this year.') }}</div>
            @else
                <div
                    class="flex min-h-0 flex-1 flex-col"
                    wire:key="category-chart-{{ $cat['year'] }}"
                    x-data="{
                        visible: @js(array_column($cat['series'], 'key')),
                        series: @js(array_map(fn ($s) => ['key' => $s['key'], 'label' => $s['label'], 'color' => $s['color']], $cat['series'])),
                        rows: @js($cat['rows']),
                        active: null,
                        toggle(key) {
                            this.visible = this.visible.includes(key) ? this.visible.filter(k => k !== key) : [...this.visible, key];
                        },
                    }"
                >
                    <div class="mt-2 flex shrink-0 flex-wrap gap-1.5">
                        @foreach ($cat['series'] as $s)
                            <button
                                type="button"
                                x-on:click="toggle('{{ $s['key'] }}')"
                                x-bind:class="visible.includes('{{ $s['key'] }}') ? 'border-line bg-surface-2 text-ink' : 'border-line text-muted opacity-60'"
                                x-bind:aria-pressed="visible.includes('{{ $s['key'] }}')"
                                class="flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs"
                                data-test="category-toggle-{{ $s['key'] }}"
                            >
                                <span class="size-2.5 rounded-full" style="background-color: {{ $s['color'] }}"></span>
                                {{ $s['label'] }}
                            </button>
                        @endforeach
                    </div>

                    <div class="mt-1 min-h-[1.5rem] shrink-0 text-xs" data-test="category-info">
                        <template x-if="active === null">
                            <span class="text-muted">{{ __('Hover over a month to see the values.') }}</span>
                        </template>
                        <template x-if="active !== null">
                            <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                                <span class="font-semibold text-ink" x-text="rows[active].full"></span>
                                <template x-for="s in series.filter(s => visible.includes(s.key))" x-bind:key="s.key">
                                    <span class="flex items-center gap-1.5 text-ink">
                                        <span class="size-2 rounded-full" x-bind:style="'background-color:' + s.color"></span>
                                        <span x-text="s.label + ': ' + rows[active].values[s.key]"></span>
                                    </span>
                                </template>
                            </div>
                        </template>
                    </div>

                    <svg
                        viewBox="0 0 {{ $cat['width'] }} {{ $cat['height'] }}"
                        class="w-full lg:min-h-0 lg:flex-1"
                        role="img"
                        aria-label="{{ __('Categories by month') }}"
                        x-on:mouseleave="active = null"
                    >
                        @foreach ($cat['ticks'] as $tick)
                            <line x1="{{ $cat['left'] }}" x2="{{ $cat['width'] - $cat['right'] }}" y1="{{ $tick['y'] }}" y2="{{ $tick['y'] }}" style="stroke: var(--site-line)" />
                            <text x="{{ $cat['left'] - 8 }}" y="{{ $tick['y'] + 4 }}" text-anchor="end" style="fill: var(--site-muted)" font-size="11">{{ $tick['label'] }}</text>
                        @endforeach

                        @foreach ($cat['months'] as $m)
                            <text x="{{ $m['x'] }}" y="{{ $cat['bottom'] + 20 }}" text-anchor="middle" style="fill: var(--site-muted)" font-size="12">{{ $m['label'] }}</text>
                            <line x1="{{ $m['x'] }}" x2="{{ $m['x'] }}" y1="{{ $cat['top'] }}" y2="{{ $cat['bottom'] }}" stroke="#f2a900" stroke-opacity="0.35" stroke-dasharray="3 3" style="display: none" x-show="active === {{ $m['i'] }}" />
                        @endforeach

                        @foreach ($cat['series'] as $s)
                            <g x-show="visible.includes('{{ $s['key'] }}')" data-test="category-line-{{ $s['key'] }}">
                                <polyline points="{{ $s['line'] }}" fill="none" stroke="{{ $s['color'] }}" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" pathLength="1" class="t-line-draw" />
                                @foreach ($s['points'] as $i => $p)
                                    <circle cx="{{ $p['x'] }}" cy="{{ $p['y'] }}" r="3" fill="{{ $s['color'] }}" class="t-pop" style="stroke: var(--site-surface); --t-delay: {{ 150 + (int) round($i / max(1, count($s['points']) - 1) * 1300) }}ms" stroke-width="1.5" x-bind:r="active === {{ $i }} ? 5 : 3" />
                                @endforeach
                            </g>
                        @endforeach

                        @php
                            $band = ($cat['width'] - $cat['left'] - $cat['right']) / 11;
                        @endphp
                        @foreach ($cat['months'] as $m)
                            <rect
                                x="{{ $m['x'] - $band / 2 }}" y="{{ $cat['top'] }}" width="{{ $band }}" height="{{ $cat['bottom'] - $cat['top'] + 24 }}"
                                fill="transparent" x-on:mouseenter="active = {{ $m['i'] }}" x-on:touchstart.passive="active = {{ $m['i'] }}"
                            />
                        @endforeach
                    </svg>
                </div>
            @endif
        </div>

        {{-- Despesas por categoria --}}
        <div class="flex flex-col gap-3 lg:min-h-0">
            {{-- Controle de gastos --}}
            @php
                $control = $this->control;
            @endphp
            <div class="relative t-fade rounded-2xl border border-line bg-surface p-4 lg:py-3" data-test="control-card">
            <x-skeleton-overlay target="controlMonth" />
                <div class="flex items-start justify-between gap-3">
                    <flux:heading>{{ __('Spending control') }}</flux:heading>

                    <flux:select wire:model.live="controlMonth" size="sm" class="!w-32" :disabled="! $this->fullHistory" :aria-label="__('Month')">
                        @foreach ($this->monthOptions as $value => $label)
                            <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                @if ($control['total'] === 0)
                    <div class="py-3 text-center text-sm text-muted">{{ __('No expenses in this month.') }}</div>
                @else
                    <div class="mt-2 space-y-2.5">
                        <div data-test="control-essential">
                            <div class="flex items-baseline justify-between text-sm">
                                <span class="font-medium text-pos">{{ __('Essential expenses') }}</span>
                                <span class="font-semibold tabular-nums text-pos" data-countup="{{ $control['essentialPercent'] }}" data-countup-format="percent1">{{ number_format($control['essentialPercent'], 1, ',', '.') }}%</span>
                            </div>
                            <div class="mt-1 h-2.5 overflow-hidden rounded-full bg-surface-2">
                                <div class="t-progress h-full rounded-full bg-pos" style="width: {{ $control['essentialPercent'] }}%"></div>
                            </div>
                            <div class="text-xs tabular-nums text-muted" data-countup="{{ $control['essential'] }}">{{ Money::format($control['essential']) }}</div>
                        </div>

                        <div data-test="control-other">
                            <div class="flex items-baseline justify-between text-sm">
                                <span class="font-medium text-amber-600 dark:text-amber-400">{{ __('Non-essential expenses') }}</span>
                                <span class="font-semibold tabular-nums text-amber-600 dark:text-amber-400" data-countup="{{ $control['otherPercent'] }}" data-countup-format="percent1">{{ number_format($control['otherPercent'], 1, ',', '.') }}%</span>
                            </div>
                            <div class="mt-1 h-2.5 overflow-hidden rounded-full bg-surface-2">
                                <div class="t-progress h-full rounded-full bg-amber-400" style="width: {{ $control['otherPercent'] }}%"></div>
                            </div>
                            <div class="text-xs tabular-nums text-muted" data-countup="{{ $control['other'] }}">{{ Money::format($control['other']) }}</div>
                        </div>
                    </div>
                @endif
            </div>

        <div class="relative flex flex-col t-fade rounded-2xl border border-line bg-surface p-4 lg:min-h-0 lg:flex-1" data-test="spending-card">
            <x-skeleton-overlay target="donutMonth" />
            <div class="flex items-start justify-between gap-3">
                <flux:heading>{{ __('Spending by category') }}</flux:heading>

                <flux:select wire:model.live="donutMonth" size="sm" class="!w-32" :disabled="! $this->fullHistory" :aria-label="__('Month')">
                    @foreach ($this->monthOptions as $value => $label)
                        <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            @if ($this->spending === [])
                <div class="flex flex-1 items-center justify-center text-sm text-muted">{{ __('No expenses in this month.') }}</div>
            @else
                <div class="mt-2 flex flex-1 items-center gap-4">
                    <svg viewBox="-1 -1 38 38" class="size-24 shrink-0 -rotate-90 overflow-visible" role="img" aria-label="{{ __('Spending by category') }}">
                        <circle cx="18" cy="18" r="15.9155" fill="none" style="stroke: var(--site-line)" stroke-width="5" />
                        @foreach ($this->spending as $slice)
                            <circle
                                cx="18" cy="18" r="15.9155" fill="none"
                                stroke="{{ $slice['color'] }}" stroke-width="5"
                                stroke-dasharray="{{ round($slice['share'], 3) }} {{ round(100 - $slice['share'], 3) }}"
                                stroke-dashoffset="{{ round(-$slice['start'], 3) }}"
                                class="t-donut"
                                style="--dash: {{ round($slice['share'], 3) }} {{ round(100 - $slice['share'], 3) }}; --t-delay: {{ (int) round($slice['start'] * 9) }}ms"
                            >
                                <title>{{ $slice['label'] }}: {{ Money::format($slice['amount']) }}</title>
                            </circle>
                        @endforeach
                    </svg>

                    <ul class="min-w-0 flex-1 space-y-1 text-xs">
                        @foreach ($this->spending as $slice)
                            <li class="flex items-center gap-2">
                                <span class="size-2.5 shrink-0 rounded-full" style="background-color: {{ $slice['color'] }}"></span>
                                <span class="flex-1 truncate text-ink">{{ $slice['label'] }}</span>
                                <span class="tabular-nums text-muted" data-countup="{{ $slice['percent'] }}" data-countup-format="percent1">{{ number_format($slice['percent'], 1, ',', '.') }}%</span>
                                <span class="w-20 text-right font-semibold tabular-nums text-ink" data-countup="{{ $slice['amount'] }}">{{ Money::format($slice['amount']) }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        </div>
        </div>
    </div>
    @endif

</section>
