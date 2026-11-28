<?php

use App\Enums\TransactionCategory;
use App\Models\Card;
use App\Models\Transaction;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Dashboard')] class extends Component {
    /** Cores do gráfico de categorias (da maior para a menor fatia). */
    private const PALETTE = ['#f2a900', '#3b82f6', '#10b981', '#8b5cf6', '#f43f5e', '#f97316', '#71717a'];

    /**
     * Os números e gráficos carregam logo depois da página abrir (wire:init),
     * para o esqueleto aparecer no lugar enquanto as consultas rodam.
     */
    public bool $ready = false;

    public function load(): void
    {
        $this->ready = true;
    }

    /** O painel é só um resumo: sempre mostra o mês atual (o resto fica no Desempenho). */
    protected function monthStart(): CarbonImmutable
    {
        return now()->startOfMonth();
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function monthRange(): array
    {
        $start = $this->monthStart();

        return [$start->toDateString(), $start->endOfMonth()->toDateString()];
    }

    #[Computed]
    public function monthLabel(): string
    {
        return Str::ucfirst(
            $this->monthStart()->locale(app()->getLocale())->translatedFormat('F \d\e Y')
        );
    }

    #[Computed]
    public function hasAccounts(): bool
    {
        return Auth::user()->accounts()->exists();
    }

    /**
     * Soma do saldo atual de todas as contas, em centavos.
     */
    #[Computed]
    public function totalBalance(): int
    {
        return (int) Auth::user()->accounts()->withBalance()->get()
            ->sum(fn ($account) => $account->currentBalance());
    }

    /**
     * Receitas e despesas das contas no mês exibido (cartões ficam de fora).
     *
     * @return array{income: int, expense: int}
     */
    #[Computed]
    public function monthTotals(): array
    {
        $rows = DB::table('transactions')
            ->where('user_id', Auth::id())
            ->whereNotNull('account_id')
            ->whereBetween('date', $this->monthRange())
            ->selectRaw('type, sum(amount) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        return [
            'income' => (int) ($rows['income'] ?? 0),
            'expense' => (int) ($rows['expense'] ?? 0),
        ];
    }

    /**
     * Gastos do mês (contas e cartões) agrupados por categoria.
     *
     * @return array<int, array{label: string, amount: int, percent: float, share: float, start: float, color: string}>
     */
    #[Computed]
    public function expensesByCategory(): array
    {
        $rows = DB::table('transactions')
            ->where('user_id', Auth::id())
            ->where('type', 'expense')
            // O pagamento da fatura já está nas compras do cartão: não contar duas vezes.
            ->where('category', '!=', TransactionCategory::CardBill->value)
            ->whereBetween('date', $this->monthRange())
            ->selectRaw('category, sum(amount) as total')
            ->groupBy('category')
            ->orderByDesc('total')
            ->get();

        $total = (int) $rows->sum('total');

        if ($total === 0) {
            return [];
        }

        $items = $rows->map(fn ($row) => [
            'label' => TransactionCategory::tryFrom($row->category)?->label() ?? $row->category,
            'amount' => (int) $row->total,
        ])->all();

        if (count($items) > 6) {
            $others = array_slice($items, 6);
            $items = array_slice($items, 0, 6);
            $items[] = ['label' => __('Others'), 'amount' => array_sum(array_column($others, 'amount'))];
        }

        $start = 0.0;

        return array_map(function (array $item, int $index) use ($total, &$start) {
            $share = $item['amount'] / $total * 100;
            $entry = $item + [
                'percent' => round($share, 1),
                'share' => $share,
                'start' => $start,
                'color' => self::PALETTE[$index],
            ];
            $start += $share;

            return $entry;
        }, $items, array_keys($items));
    }

    /**
     * Saldo total das contas no fim de cada mês do ano exibido (janeiro a
     * dezembro). Meses que ainda não chegaram vêm sem valor (null).
     *
     * @return array<int, array{label: string, full: string, value: int|null}>
     */
    #[Computed]
    public function balanceSeries(): array
    {
        $first = CarbonImmutable::create($this->monthStart()->year, 1, 1)->startOfDay();
        $end = $first->endOfYear();
        $currentMonth = now()->toImmutable()->startOfMonth();

        $running = (int) DB::table('accounts')->where('user_id', Auth::id())->sum('initial_balance');

        $nets = DB::table('transactions')
            ->where('user_id', Auth::id())
            ->whereNotNull('account_id')
            ->where('date', '<=', $end->toDateString())
            ->selectRaw("substr(date, 1, 7) as ym, sum(case when type = 'income' then amount else -amount end) as net")
            ->groupBy('ym')
            ->pluck('net', 'ym');

        // Tudo o que aconteceu antes do ano exibido já conta no ponto de partida.
        foreach ($nets as $ym => $net) {
            if ($ym < $first->format('Y-m')) {
                $running += (int) $net;
            }
        }

        $series = [];

        for ($i = 0; $i < 12; $i++) {
            $month = $first->addMonthsNoOverflow($i);
            $running += (int) ($nets[$month->format('Y-m')] ?? 0);

            $series[] = [
                'label' => Str::ucfirst($month->locale(app()->getLocale())->translatedFormat('M')),
                'full' => Str::ucfirst($month->locale(app()->getLocale())->translatedFormat('F \\d\\e Y')),
                'value' => $month->greaterThan($currentMonth) ? null : $running,
            ];
        }

        return $series;
    }

    /**
     * Geometria (SVG) do gráfico de evolução do saldo, com eixos e pontos.
     *
     * @return array{line: string, area: string, months: array<int, array{x: float, label: string}>, dots: array<int, array{i: int, x: float, y: float, label: string, full: string, value: int, text: string}>, ticks: array<int, array{y: float, label: string, zero: bool}>, width: int, height: int, left: int, right: int, top: int, bottom: int}
     */
    #[Computed]
    public function chart(): array
    {
        $series = $this->balanceSeries;
        $width = 640;
        $left = 76;   // espaço para os valores do eixo vertical
        $right = 28;
        $top = 20;
        $bottom = 210; // base da área do gráfico; abaixo ficam os meses
        $height = 234;

        // Só os meses que já chegaram têm ponto; o ano inteiro fica no eixo.
        $values = array_values(array_filter(array_column($series, 'value'), fn ($v) => $v !== null)) ?: [0];
        $ticks = Money::niceTicks(min($values), max($values));
        $min = $ticks[0];
        $max = $ticks[count($ticks) - 1];

        $count = count($series);
        $x = fn (int $i): float => $left + $i * ($width - $left - $right) / ($count - 1);
        $y = fn (int|float $v): float => $top + ($max - $v) / ($max - $min) * ($bottom - $top);

        $dots = [];
        $months = [];
        foreach ($series as $i => $point) {
            $months[] = ['x' => round($x($i), 1), 'label' => $point['label']];

            if ($point['value'] === null) {
                continue;
            }

            $dots[] = [
                'i' => $i,
                'x' => round($x($i), 1),
                'y' => round($y($point['value']), 1),
                'text' => Money::format($point['value']),
            ] + $point;
        }

        $line = implode(' ', array_map(fn ($d) => $d['x'].','.$d['y'], $dots));
        $area = '';

        if ($dots !== []) {
            $last = end($dots);
            $firstDot = $dots[0];
            $area = 'M '.$firstDot['x'].','.$firstDot['y'].' L '
                .implode(' L ', array_map(fn ($d) => $d['x'].','.$d['y'], $dots))
                .' L '.$last['x'].','.$bottom.' L '.$firstDot['x'].','.$bottom.' Z';
        }

        return [
            'line' => $line,
            'area' => $area,
            'months' => $months,
            'dots' => $dots,
            'ticks' => array_map(fn (int $t) => [
                'y' => round($y($t), 1),
                'label' => Money::compact($t),
                'zero' => $t === 0,
            ], $ticks),
            'width' => $width,
            'height' => $height,
            'left' => $left,
            'right' => $right,
            'top' => $top,
            'bottom' => $bottom,
        ];
    }

    /**
     * Cartões com o gasto do mês exibido.
     *
     * @return Collection<int, Card>
     */
    #[Computed]
    public function cards(): Collection
    {
        $range = $this->monthRange();

        return Auth::user()->cards()
            ->with('account')
            ->withSum(['transactions as spent' => fn ($q) => $q->where('type', 'expense')->whereBetween('date', $range)], 'amount')
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, Transaction>
     */
    #[Computed]
    public function recentTransactions(): Collection
    {
        return Auth::user()->transactions()
            ->with(['account', 'card'])
            // Parcelas de meses futuros ainda não aconteceram: ficam fora dos recentes.
            ->where(fn ($q) => $q->whereNull('installment_group')->orWhere('date', '<=', now()->toDateString()))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit(12)
            ->get();
    }
}; ?>


{{-- No computador o painel ocupa exatamente uma tela; só as listas de cartões e lançamentos rolam por dentro. --}}
<section class="flex w-full flex-col gap-4 lg:h-[calc(100dvh-4rem)]" wire:init="load">
    <div class="flex shrink-0 flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-extrabold tracking-tight text-ink sm:text-[28px]">{{ __('Dashboard') }}</h1>
            <p class="mt-1 text-sm text-muted">{{ __('A summary of your finances.') }}</p>
        </div>

        <div class="flex items-center gap-2">
            <div class="flex h-9 items-center rounded-xl border border-line px-3.5 text-[13px] font-semibold text-ink" data-test="current-month">{{ $this->monthLabel }}</div>
        </div>
    </div>

    @if (! $this->hasAccounts)
        <div class="flex flex-col items-center gap-3 rounded-2xl border border-dashed border-line px-6 py-16 text-center">
            <flux:icon.building-library class="size-10 text-muted" />
            <flux:heading>{{ __('Welcome to EducaDin!') }}</flux:heading>
            <flux:text>{{ __('Create your first account to see your numbers here.') }}</flux:text>
            <flux:button variant="primary" icon="plus" :href="route('accounts.index')" wire:navigate>{{ __('Go to accounts') }}</flux:button>
        </div>
    @elseif (! $ready)
        {{-- Esqueleto: mesmo desenho e tamanho do painel, enquanto os dados chegam --}}
        <div class="grid shrink-0 grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4" data-test="dashboard-skeleton">
            @for ($i = 0; $i < 4; $i++)
                <div class="flex flex-col justify-between gap-2.5 rounded-2xl border border-line bg-surface px-4 py-3.5">
                    <x-skeleton class="h-3 w-2/5" />
                    <x-skeleton class="h-7 w-3/4" />
                    <x-skeleton class="h-3 w-1/2" />
                </div>
            @endfor
        </div>

        <div class="grid shrink-0 grid-cols-1 gap-3 lg:grid-cols-3">
            <div class="flex h-80 flex-col gap-3 rounded-2xl border border-line bg-surface p-4 lg:col-span-2 lg:h-[clamp(220px,34vh,320px)]">
                <x-skeleton class="h-4 w-40" />
                <x-skeleton class="h-3 w-56" />
                <div class="flex min-h-0 flex-1 items-end gap-3 ps-16">
                    @foreach ([40, 52, 46, 60, 55, 68, 62, 74, 70, 82, 90, 0] as $h)
                        <x-skeleton class="flex-1" style="height: {{ $h }}%" />
                    @endforeach
                </div>
            </div>
            <div class="flex h-80 flex-col gap-3 rounded-2xl border border-line bg-surface p-4 lg:h-[clamp(220px,34vh,320px)]">
                <x-skeleton class="h-4 w-44" />
                <x-skeleton class="h-3 w-36" />
                <div class="flex flex-1 items-center justify-center gap-6">
                    <x-skeleton class="size-32 shrink-0 rounded-full" />
                    <div class="flex flex-1 flex-col gap-3">
                        <x-skeleton class="h-3" />
                        <x-skeleton class="h-3 w-4/5" />
                        <x-skeleton class="h-3 w-3/5" />
                        <x-skeleton class="h-3 w-2/3" />
                    </div>
                </div>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-3 lg:min-h-0 lg:flex-1 lg:grid-cols-2">
            @for ($p = 0; $p < 2; $p++)
                <div class="flex min-w-0 flex-col gap-4 overflow-hidden rounded-2xl border border-line bg-surface p-4 lg:min-h-0">
                    <div class="flex justify-between">
                        <x-skeleton class="h-4 w-36" />
                        <x-skeleton class="h-4 w-20" />
                    </div>
                    @for ($i = 0; $i < 4; $i++)
                        <div class="flex items-center justify-between gap-4">
                            <div class="flex flex-1 flex-col gap-2">
                                <x-skeleton class="h-3.5 w-1/2" />
                                <x-skeleton class="h-3 w-1/3" />
                            </div>
                            <x-skeleton class="h-3.5 w-24" />
                        </div>
                    @endfor
                </div>
            @endfor
        </div>
    @else
        @php
            $totals = $this->monthTotals;
            $net = $totals['income'] - $totals['expense'];
            $balance = $this->totalBalance;
            $kpis = [
                ['label' => __('Total balance'), 'cents' => $balance, 'plus' => false, 'value' => Money::format($balance), 'hint' => __('Sum of all your accounts'), 'class' => $balance < 0 ? 'text-neg' : 'text-ink'],
                ['label' => __('Income in the month'), 'cents' => $totals['income'], 'plus' => false, 'value' => Money::format($totals['income']), 'hint' => __('In your accounts'), 'class' => 'text-pos'],
                ['label' => __('Expenses in the month'), 'cents' => $totals['expense'], 'plus' => false, 'value' => Money::format($totals['expense']), 'hint' => __('In your accounts'), 'class' => 'text-neg'],
                ['label' => __('Result of the month'), 'cents' => $net, 'plus' => true, 'value' => ($net > 0 ? '+' : '').Money::format($net), 'hint' => __('Income minus expenses'), 'class' => $net > 0 ? 'text-pos' : ($net < 0 ? 'text-neg' : 'text-ink')],
            ];
        @endphp

        {{-- Números do mês: 1 coluna no celular, 2x2 no tablet, 4 no computador --}}
        <div class="grid shrink-0 grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($kpis as $kpi)
                <div class="app-tile t-fade flex min-w-0 flex-col justify-between gap-1 rounded-2xl border border-line bg-surface px-4 py-3.5" style="--t-delay: {{ $loop->index * 60 }}ms">
                    <span class="text-xs font-semibold text-muted">{{ $kpi['label'] }}</span>
                    <span class="truncate text-2xl font-extrabold tracking-tight tabular-nums {{ $kpi['class'] }}" data-countup="{{ $kpi['cents'] }}" @if ($kpi['plus']) data-countup-plus @endif>{{ $kpi['value'] }}</span>
                    <span class="text-xs text-muted">{{ $kpi['hint'] }}</span>
                </div>
            @endforeach
        </div>

        {{-- Gráficos: lado a lado no computador, um embaixo do outro no tablet e no celular --}}
        <div class="grid shrink-0 grid-cols-1 gap-3 lg:grid-cols-3">
            {{-- Evolução do saldo --}}
            <div class="t-fade flex h-80 min-w-0 flex-col rounded-2xl border border-line bg-surface p-4 lg:col-span-2 lg:h-[clamp(220px,34vh,320px)]" style="--t-delay: 120ms">
                @php
                    $chart = $this->chart;
                    $year = $this->monthStart()->year;
                    $lastDot = $chart['dots'] === [] ? null : end($chart['dots']);
                    $band = ($chart['width'] - $chart['left'] - $chart['right']) / (count($chart['months']) - 1);
                    $zeroTick = collect($chart['ticks'])->firstWhere('zero', true);
                    $baseY = $zeroTick['y'] ?? $chart['bottom'];
                    $barW = $band * 0.56;
                @endphp

                <div class="flex items-baseline justify-between gap-2">
                    <h2 class="text-[15px] font-bold text-ink">{{ __('Balance evolution') }}</h2>
                    @if ($lastDot)
                        <span class="text-xs text-muted tabular-nums">
                            {{ $year === now()->year ? __('Now') : $lastDot['label'] }}: <span class="font-bold text-ink" data-countup="{{ $lastDot['value'] }}">{{ Money::format($lastDot['value']) }}</span>
                        </span>
                    @endif
                </div>
                <div class="text-xs text-muted">{{ __('Total balance at the end of each month of :year', ['year' => $year]) }}</div>

                @php
                    // Posição vertical (em %) dentro da área do gráfico.
                    $pct = fn (float $y): float => round(($y - $chart['top']) / ($chart['bottom'] - $chart['top']) * 100, 2);
                    $basePct = $pct($baseY);
                    $dotsByMonth = collect($chart['dots'])->keyBy('i');
                    $lastIndex = count($chart['dots']) - 1;
                    $monthCount = count($chart['months']);
                @endphp

                {{-- Gráfico em HTML: acompanha a largura do painel, sem sobra nas laterais --}}
                <div class="mt-3 flex min-h-0 flex-1 gap-2" role="img" aria-label="{{ __('Balance evolution') }}" x-data="{ active: null }" x-on:mouseleave="active = null">
                    {{-- Valores do eixo vertical --}}
                    <div class="relative w-14 shrink-0 pb-6">
                        <div class="relative h-full">
                            @foreach ($chart['ticks'] as $tick)
                                <span class="absolute right-0 -translate-y-1/2 text-[11px] whitespace-nowrap text-muted tabular-nums" style="top: {{ $pct($tick['y']) }}%">{{ $tick['label'] }}</span>
                            @endforeach
                        </div>
                    </div>

                    <div class="flex min-w-0 flex-1 flex-col">
                        <div class="relative min-h-0 flex-1">
                            {{-- Linhas de referência --}}
                            @foreach ($chart['ticks'] as $tick)
                                <div @class(['absolute inset-x-0 border-t border-line', 'border-dashed' => $tick['zero']]) style="top: {{ $pct($tick['y']) }}%"></div>
                            @endforeach

                            {{-- Uma coluna por mês: barra, área de passar o mouse e balão --}}
                            <div class="absolute inset-0 flex">
                                @foreach ($chart['months'] as $index => $month)
                                    @php
                                        $dot = $dotsByMonth->get($index);
                                    @endphp
                                    <div
                                        class="relative h-full flex-1"
                                        data-test="chart-hover-{{ $index }}"
                                        x-on:mouseenter="active = {{ $index }}"
                                        x-on:touchstart.passive="active = {{ $index }}"
                                    >
                                        @if ($dot)
                                            @php
                                                $dotPct = $pct($dot['y']);
                                                $down = $dotPct > $basePct;
                                                $topPct = $down ? $basePct : $dotPct;
                                                $bottomPct = 100 - ($down ? $dotPct : $basePct);
                                            @endphp
                                            <div
                                                @class(['t-bar-html absolute inset-x-[18%] rounded-md bg-brand', 't-down' => $down, 'rounded-b-sm' => ! $down])
                                                style="top: {{ $topPct }}%; bottom: {{ max(0, $bottomPct) }}%; opacity: {{ $index === $lastIndex ? 1 : 0.32 }}; --t-delay: {{ 160 + $index * 45 }}ms"
                                                x-bind:style="{ opacity: active === {{ $index }} || {{ $index === $lastIndex ? 'true' : 'false' }} ? 1 : 0.32 }"
                                            ></div>

                                            <div
                                                @class([
                                                    'pointer-events-none absolute z-10 w-36 rounded-lg border border-line bg-surface-2 px-3 py-2 text-center shadow-lg',
                                                    'left-0' => $index < 2,
                                                    'right-0' => $index > $monthCount - 3,
                                                    'left-1/2 -translate-x-1/2' => $index >= 2 && $index <= $monthCount - 3,
                                                ])
                                                style="display: none; bottom: calc({{ 100 - $topPct }}% + 8px)"
                                                x-show="active === {{ $index }}"
                                                data-test="chart-tooltip-{{ $index }}"
                                            >
                                                <div class="text-[11px] text-muted">{{ $dot['full'] }}</div>
                                                <div class="text-sm font-bold text-ink tabular-nums">{{ $dot['text'] }}</div>
                                            </div>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        {{-- Meses no eixo horizontal --}}
                        <div class="flex h-6 items-end">
                            @foreach ($chart['months'] as $index => $month)
                                <span @class(['flex-1 text-center text-xs', 'font-bold text-brand-ink' => $index === $lastIndex, 'font-medium text-muted' => $index !== $lastIndex])>{{ $month['label'] }}</span>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>

            {{-- Gastos por categoria --}}
            <div class="t-fade flex h-80 min-w-0 flex-col rounded-2xl border border-line bg-surface p-4 lg:h-[clamp(220px,34vh,320px)]" style="--t-delay: 180ms">
                <h2 class="text-[15px] font-bold text-ink">{{ __('Spending by category') }}</h2>
                <div class="text-xs text-muted">{{ __('Accounts and cards together') }}</div>

                @if (empty($this->expensesByCategory))
                    <div class="flex flex-1 items-center justify-center py-6 text-sm text-muted">{{ __('No expenses in this month.') }}</div>
                @else
                    <div class="app-scroll mt-3 flex min-h-0 flex-1 flex-wrap items-center justify-center gap-x-6 gap-y-3 overflow-y-auto">
                        <svg viewBox="-1 -1 38 38" class="size-32 shrink-0 -rotate-90 overflow-visible" role="img" aria-label="{{ __('Spending by category') }}">
                            <circle cx="18" cy="18" r="15.9155" fill="none" style="stroke: var(--site-surface-2)" stroke-width="5" />
                            @foreach ($this->expensesByCategory as $slice)
                                <circle
                                    cx="18" cy="18" r="15.9155" fill="none"
                                    stroke="{{ $slice['color'] }}" stroke-width="5"
                                    stroke-dasharray="{{ round($slice['share'], 3) }} {{ round(100 - $slice['share'], 3) }}"
                                    stroke-dashoffset="{{ round(-$slice['start'], 3) }}"
                                    class="t-donut"
                                    style="--dash: {{ round($slice['share'], 3) }} {{ round(100 - $slice['share'], 3) }}; --t-delay: {{ 200 + (int) round($slice['start'] * 9) }}ms"
                                >
                                    <title>{{ $slice['label'] }}: {{ Money::format($slice['amount']) }}</title>
                                </circle>
                            @endforeach
                        </svg>

                        <ul class="min-w-[11rem] flex-1 space-y-2 text-[13px]">
                            @foreach ($this->expensesByCategory as $slice)
                                <li class="flex items-center gap-2">
                                    <span class="size-2.5 shrink-0 rounded-[3px]" style="background-color: {{ $slice['color'] }}"></span>
                                    <span class="flex-1 truncate text-ink">{{ $slice['label'] }}</span>
                                    <span class="text-xs text-muted tabular-nums" data-countup="{{ $slice['percent'] }}" data-countup-format="percent1">{{ number_format($slice['percent'], 1, ',', '.') }}%</span>
                                    <span class="w-24 text-right font-semibold text-ink tabular-nums" data-countup="{{ $slice['amount'] }}">{{ Money::format($slice['amount']) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        </div>

        {{-- Listas: ocupam o que sobra da tela no computador e rolam por dentro --}}
        <div class="grid grid-cols-1 gap-3 lg:min-h-0 lg:flex-1 lg:grid-cols-2">
            {{-- Cartões --}}
            <div class="t-fade flex min-w-0 flex-col rounded-2xl border border-line bg-surface p-4 lg:min-h-0" style="--t-delay: 240ms">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="text-[15px] font-bold text-ink">{{ __('Cards in the month') }}</h2>
                    <a href="{{ route('cards.index') }}" wire:navigate class="app-link">{{ __('See cards') }} <span class="t-arrow" aria-hidden="true">→</span></a>
                </div>

                @if ($this->cards->isEmpty())
                    <div class="flex flex-1 items-center justify-center py-6 text-sm text-muted">{{ __('You have no cards yet.') }}</div>
                @else
                    <ul class="app-scroll -mx-2 mt-2 flex flex-col gap-0.5 lg:min-h-0 lg:flex-1 lg:overflow-y-auto">
                        @foreach ($this->cards as $card)
                            @php
                                $spent = (int) $card->spent;
                                $usage = ($card->isCredit() && $card->credit_limit > 0)
                                    ? min(100, (int) round($spent / $card->credit_limit * 100))
                                    : null;
                            @endphp
                            <li wire:key="dash-card-{{ $card->id }}" class="app-row rounded-xl px-2 py-2.5">
                                <div class="flex items-center gap-3 text-sm">
                                    <span class="min-w-0 flex-1 truncate font-semibold text-ink">
                                        {{ $card->name }}
                                        <span class="text-xs font-medium text-muted">· {{ $card->type->label() }}</span>
                                    </span>
                                    <span class="whitespace-nowrap font-bold text-neg tabular-nums" data-countup="{{ $spent }}">{{ Money::format($spent) }}</span>
                                </div>

                                @if ($usage !== null)
                                    <div class="mt-2 flex items-center gap-3">
                                        <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-surface-2">
                                            <div @class(['t-progress h-full rounded-full', 'bg-brand' => $usage < 80, 'bg-neg' => $usage >= 80]) style="width: {{ $usage }}%"></div>
                                        </div>
                                        <span class="w-24 text-right text-xs text-muted tabular-nums"><span data-countup="{{ $usage }}" data-countup-format="percent0">{{ $usage }}%</span> {{ __('of limit') }}</span>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            {{-- Últimos lançamentos --}}
            <div class="t-fade flex min-w-0 flex-col rounded-2xl border border-line bg-surface p-4 lg:min-h-0" style="--t-delay: 300ms">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="text-[15px] font-bold text-ink">{{ __('Latest transactions') }}</h2>
                    <a href="{{ route('accounts.index') }}" wire:navigate class="app-link">{{ __('See accounts') }} <span class="t-arrow" aria-hidden="true">→</span></a>
                </div>

                @if ($this->recentTransactions->isEmpty())
                    <div class="flex flex-1 items-center justify-center py-6 text-sm text-muted">{{ __('No transactions yet.') }}</div>
                @else
                    <ul class="app-scroll -mx-2 mt-2 flex flex-col gap-0.5 lg:min-h-0 lg:flex-1 lg:overflow-y-auto">
                        @foreach ($this->recentTransactions as $transaction)
                            <li wire:key="dash-tx-{{ $transaction->id }}" class="app-row flex items-center gap-3 rounded-xl px-2 py-2.5">
                                <div class="min-w-0 flex-1">
                                    <div class="truncate text-sm font-semibold text-ink">{{ $transaction->description }}</div>
                                    <div class="truncate text-xs text-muted">
                                        {{ $transaction->card?->name ?? $transaction->account?->name }} · {{ $transaction->date->format('d/m/Y') }}
                                    </div>
                                </div>

                                <div @class([
                                    'whitespace-nowrap text-sm font-bold tabular-nums',
                                    'text-pos' => $transaction->isIncome(),
                                    'text-neg' => ! $transaction->isIncome(),
                                ]) data-countup="{{ $transaction->amount }}" data-countup-prefix="{{ $transaction->isIncome() ? '+ ' : '- ' }}">
                                    {{ $transaction->isIncome() ? '+' : '-' }} {{ Money::format($transaction->amount) }}
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
    @endif
</section>
