<?php

use App\Concerns\ManagesInvestments;
use App\Enums\AssetType;
use App\Support\Money;
use App\Support\Portfolio;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Investimentos')] class extends Component {
    use ManagesInvestments;

    /** Os números e gráficos carregam logo depois da página abrir (wire:init), com esqueleto no lugar. */
    public bool $ready = false;

    public function load(): void
    {
        $this->ready = true;
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function summary(): array
    {
        return Portfolio::summary(Auth::id());
    }

    /** Período do gráfico de evolução, em meses. */
    public string $evoPeriod = '12';

    /** Classe do gráfico de evolução: all ou uma classe (AssetType). */
    public string $evoType = 'all';

    public const EVO_PERIODS = ['6' => 'Últimos 6 meses', '12' => 'Últimos 12 meses', '24' => 'Últimos 24 meses'];

    public function updatedEvoPeriod(): void
    {
        if (! array_key_exists($this->evoPeriod, self::EVO_PERIODS)) {
            $this->evoPeriod = '12';
        }

        unset($this->evolution);
    }

    public function updatedEvoType(): void
    {
        if ($this->evoType !== 'all' && ! AssetType::tryFrom($this->evoType)) {
            $this->evoType = 'all';
        }

        unset($this->evolution);
    }

    /**
     * Barras da evolução do patrimônio: valor aplicado + ganho de capital por mês
     * (ganho negativo fica abaixo do zero). Posições em % da altura do gráfico.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function evolution(): array
    {
        $period = array_key_exists($this->evoPeriod, self::EVO_PERIODS) ? (int) $this->evoPeriod : 12;
        $type = $this->evoType === 'all' ? null : AssetType::tryFrom($this->evoType);

        $months = array_map(fn (array $m) => [...$m, 'gain' => $m['value'] - $m['cost']], Portfolio::evolution(Auth::id(), $period, $type));

        $top = max(0, ...array_map(fn ($m) => $m['cost'] + max(0, $m['gain']), $months));
        $loss = -min(0, ...array_map(fn ($m) => min(0, $m['gain']), $months));

        // Parte positiva: marcas redondas de R$ 0 até o máximo.
        $ticks = array_values(array_filter(Money::niceTicks(0, max($top, 1)), fn (int $t) => $t >= 0));
        $ticks = $ticks[0] === 0 ? $ticks : [0, ...$ticks];
        $max = end($ticks);

        // Parte negativa só se algum mês perdeu: vai até a perda arredondada (ex.: -833 => -1 mil),
        // numa faixa de pelo menos 15% da altura para não sumir perto de um patrimônio grande.
        $floor = Money::niceCeil($loss);
        $zero = $floor > 0 ? round(100 * (1 - max(0.15, $floor / ($max + $floor))), 2) : 100.0;

        $pct = function (int $v) use ($max, $floor, $zero): float {
            return $v >= 0
                ? round((1 - $v / max(1, $max)) * $zero, 2)
                : round($zero + min(1, -$v / max(1, $floor)) * (100 - $zero), 2);
        };

        if ($floor > 0) {
            array_unshift($ticks, -$floor);
        }

        $bars = array_map(function (array $m) use ($pct, $zero) {
            $costTop = $pct($m['cost']);
            // Ganho pequeno: pelo menos uma lasca visível (uns 2px; o balão mostra o valor real).
            $gainTop = $m['gain'] > 0 ? min($pct($m['cost'] + $m['gain']), $costTop - 0.8) : $costTop;

            return [...$m,
                'zero' => $zero,
                // Valor aplicado: do zero até o custo.
                'cost_top' => $costTop,
                'cost_bottom' => round(100 - $zero, 2),
                // Ganho: em cima do aplicado; perda: abaixo do zero.
                'gain_top' => $m['gain'] >= 0 ? $gainTop : $zero,
                'gain_bottom' => $m['gain'] >= 0 ? round(100 - $costTop, 2) : round(100 - $pct($m['gain']), 2),
                'stack_top' => $gainTop,
            ];
        }, $months);

        return [
            'months' => $bars,
            'ticks' => array_map(fn (int $t) => ['pct' => $pct($t), 'label' => Money::compact($t), 'zero' => $t === 0 && $floor > 0], $ticks),
            'empty' => $top <= 0,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function dividendMonths(): array
    {
        return Portfolio::dividendsByMonth(Auth::id());
    }

    /**
     * Barras dos proventos: altura em % (0 = topo), marcas do eixo de R$ 0 até o maior mês
     * e a fatia "a receber" de cada barra.
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function dividendChart(): array
    {
        $months = $this->dividendMonths;
        $max = max(0, ...array_map(fn ($m) => $m['total'] + $m['upcoming'], $months));
        $ticks = array_values(array_filter(Money::niceTicks(0, max($max, 1), 3), fn (int $t) => $t >= 0));
        $ticks = $ticks[0] === 0 ? $ticks : [0, ...$ticks];
        $axis = max(1, end($ticks));
        $pct = fn (int $v): float => round((1 - $v / $axis) * 100, 2);

        return [
            'months' => array_map(function (array $m) use ($pct) {
                $value = $m['total'] + $m['upcoming'];

                return [...$m,
                    // Mês com provento: pelo menos 2% de altura para aparecer.
                    'top' => $value > 0 ? min($pct($value), 98.0) : 100.0,
                    'upcoming_share' => $value > 0 ? round($m['upcoming'] / $value * 100, 2) : 0,
                ];
            }, $months),
            'ticks' => array_map(fn (int $t) => ['pct' => $pct($t), 'label' => Money::compact($t)], $ticks),
            'total' => array_sum(array_column($months, 'total')),
            'empty' => $max === 0,
        ];
    }

    /**
     * Atual × meta por classe (rosca dupla).
     *
     * @return array<string, mixed>
     */
    #[Computed]
    public function allocation(): array
    {
        return Portfolio::allocation(Auth::id(), $this->summary);
    }

    /** Metas digitadas no modal: classe => "35" ou "12,5" (vazio = sem meta). */
    public array $targets = [];

    /**
     * Classes que aparecem no modal de metas: as que a pessoa tem e as que já têm meta.
     *
     * @return array<int, AssetType>
     */
    #[Computed]
    public function targetTypes(): array
    {
        return collect($this->allocation['classes'])->pluck('type')->all() ?: [AssetType::Stock, AssetType::Fii];
    }

    public function openTargets(): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $this->resetValidation();
        $saved = Auth::user()->investmentTargets()->pluck('percent', 'type');
        $this->targets = collect($this->targetTypes)
            ->mapWithKeys(fn (AssetType $type) => [$type->value => isset($saved[$type->value])
                ? rtrim(rtrim(number_format($saved[$type->value] / 100, 2, ',', ''), '0'), ',')
                : ''])
            ->all();

        Flux::modal('targets-form')->show();
    }

    public function saveTargets(): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $allowed = array_map(fn (AssetType $t) => $t->value, $this->targetTypes);
        $values = [];

        foreach ($this->targets as $type => $raw) {
            if (! in_array($type, $allowed, true)) {
                continue;
            }

            $text = trim(str_replace('%', '', (string) $raw));

            if ($text === '') {
                continue;
            }

            if (! preg_match('/^\d{1,3}([.,]\d{1,2})?$/', $text)) {
                $this->addError('targets.'.$type, 'Use um número, como 35 ou 12,5.');

                continue;
            }

            $percent = (int) round((float) str_replace(',', '.', $text) * 100);

            if ($percent > 10000) {
                $this->addError('targets.'.$type, 'A meta vai de 0 a 100%.');

                continue;
            }

            if ($percent > 0) {
                $values[$type] = $percent;
            }
        }

        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        $sum = array_sum($values);

        // Tudo vazio apaga as metas; senão, a soma tem de dar exatamente 100%.
        if ($values !== [] && $sum !== 10000) {
            $this->addError('targets', 'As metas precisam somar 100% (agora: '.rtrim(rtrim(number_format($sum / 100, 2, ',', '.'), '0'), ',').'%).');

            return;
        }

        $user = Auth::user();

        DB::transaction(function () use ($user, $values) {
            $user->investmentTargets()->whereNotIn('type', array_keys($values))->delete();

            foreach ($values as $type => $percent) {
                $user->investmentTargets()->updateOrCreate(['type' => $type], ['percent' => $percent]);
            }
        });

        unset($this->allocation, $this->targetTypes);
        Flux::modal('targets-form')->close();
        Flux::toast(variant: 'success', text: $values === [] ? 'Metas removidas.' : 'Metas salvas.');
    }

    /** O plano atual tem Investimentos? */
    #[Computed]
    public function canInvest(): bool
    {
        return $this->hasInvestmentsAccess();
    }

    /** Quem perdeu o Premium e tem ativos guardados vê um aviso a mais. */
    #[Computed]
    public function hasStoredData(): bool
    {
        return Auth::user()->investmentAssets()->exists();
    }

    #[Computed]
    public function assetOptions(): \Illuminate\Support\Collection
    {
        return Auth::user()->investmentAssets()->where('type', '!=', AssetType::FixedIncome->value)->orderBy('ticker')->get(['id', 'ticker', 'type']);
    }

    protected function afterInvestmentChange(): void
    {
        unset($this->summary, $this->evolution, $this->dividendMonths, $this->dividendChart, $this->assetOptions, $this->allocation, $this->targetTypes);
    }
}; ?>

<section class="flex w-full flex-col gap-4" wire:init="load">
    <div class="flex shrink-0 flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-extrabold tracking-tight text-ink sm:text-[28px]">Investimentos</h1>
            <p class="mt-1 text-sm text-muted">Ações, FIIs, ETFs, BDRs, Stocks, cripto e renda fixa.</p>
        </div>

        @if ($this->canInvest)
            <div class="flex items-center gap-2">
                <flux:button wire:click="openDividend" data-test="new-dividend-button">Provento</flux:button>
                <flux:button icon="banknotes" wire:click="openFixed" data-test="new-fixed-button">Renda fixa</flux:button>
                <flux:button variant="primary" icon="plus" wire:click="openTrade" data-test="new-trade-button">Nova operação</flux:button>
            </div>
        @endif
    </div>

    @if (! $this->canInvest)
        {{-- Gratuito (ou Premium vencido): aviso no lugar da carteira. --}}
        <div class="t-fade flex flex-col items-center gap-4 rounded-2xl border border-line bg-surface px-6 py-12 text-center" data-test="investments-premium">
            <span class="flex size-12 items-center justify-center rounded-full bg-surface-2">
                <flux:icon.lock-closed class="size-6 text-brand-ink" />
            </span>
            <div>
                <h2 class="text-lg font-extrabold tracking-tight text-ink">Investimentos é um recurso do Premium</h2>
                <p class="mt-1 text-sm text-muted">Acompanhe ações, FIIs, ETFs, Stocks, cripto e renda fixa junto com o resto das suas finanças.</p>
            </div>
            <ul class="flex flex-col gap-2 text-left text-sm text-ink">
                @foreach (['Carteira por classe: ações, FIIs, ETFs, BDRs, Stocks em dólar, cripto e renda fixa', 'Compras e vendas com preço médio calculado (taxas incluídas)', 'Cotações atualizadas automaticamente e renda fixa calculada pela taxa', 'Proventos lançados sozinhos, com os anunciados como "a receber"'] as $item)
                    <li class="flex items-start gap-2"><flux:icon.check class="mt-0.5 size-4 shrink-0 text-pos" />{{ $item }}</li>
                @endforeach
            </ul>
            @if ($this->hasStoredData)
                <p class="text-sm text-muted" data-test="investments-data-kept">Seus dados de investimentos estão guardados e voltam quando você renovar o Premium.</p>
            @endif
            <flux:button variant="primary" :href="route('plans.index')" wire:navigate data-test="investments-plans-button">Ver a assinatura</flux:button>
        </div>
    @elseif (! $ready)
        <div class="grid grid-cols-1 gap-4 rounded-2xl border border-line bg-surface p-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.6fr)]" data-test="investments-skeleton">
            <div class="flex flex-col gap-3">
                <x-skeleton class="h-3 w-24" />
                <x-skeleton class="h-10 w-3/4" />
                <x-skeleton class="h-3 w-1/2" />
            </div>
            <x-skeleton class="h-40 w-full" />
        </div>
        <div class="grid grid-cols-1 gap-3 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
            <div class="flex h-72 flex-col items-center justify-center gap-4 rounded-2xl border border-line bg-surface p-4">
                <x-skeleton class="size-32 rounded-full" />
                <x-skeleton class="h-3 w-2/3" />
            </div>
            <div class="flex h-72 flex-col gap-3 rounded-2xl border border-line bg-surface p-4">
                @for ($i = 0; $i < 5; $i++)
                    <x-skeleton class="h-6 w-full" />
                @endfor
            </div>
        </div>
    @elseif ($this->summary['positions']->isEmpty())
        <div class="flex flex-col items-center gap-3 rounded-2xl border border-dashed border-line px-6 py-16 text-center" data-test="investments-empty">
            <flux:icon.chart-pie class="size-10 text-muted" />
            <flux:heading>Sua carteira está vazia</flux:heading>
            <flux:text>Registre a primeira compra (ação, FII, ETF, Stock, cripto) ou uma renda fixa para ver patrimônio e rentabilidade.</flux:text>
            <div class="flex flex-wrap justify-center gap-2">
                <flux:button icon="banknotes" wire:click="openFixed">Renda fixa</flux:button>
                <flux:button variant="primary" icon="plus" wire:click="openTrade">Registrar compra</flux:button>
            </div>
        </div>
    @else
        @php
            $s = $this->summary;
            $evo = $this->evolution;
            $resultClass = $s['result'] > 0 ? 'text-pos' : ($s['result'] < 0 ? 'text-neg' : 'text-ink');
            $pct = fn (?float $v) => $v === null ? '—' : ($v > 0 ? '+' : '').number_format($v, 2, ',', '.').'%';
        @endphp

        {{-- Patrimônio em destaque --}}
        <div class="t-fade rounded-2xl border border-line bg-surface p-5" data-test="portfolio-hero">
            <div class="min-w-0">
                <div class="text-xs font-semibold text-muted">Patrimônio</div>
                <div class="truncate text-[34px] leading-tight font-extrabold tracking-tight text-ink tabular-nums sm:text-[44px]" data-countup="{{ $s['value'] }}" data-test="portfolio-value">{{ Money::format($s['value']) }}</div>
                <div class="mt-3 flex flex-wrap gap-x-6 gap-y-2 text-sm">
                    <div>
                        <div class="text-xs text-muted">Investido</div>
                        <div class="font-bold text-ink tabular-nums" data-countup="{{ $s['cost'] }}">{{ Money::format($s['cost']) }}</div>
                    </div>
                    <div>
                        <div class="text-xs text-muted">Resultado</div>
                        <div class="font-bold tabular-nums {{ $resultClass }}" data-test="portfolio-result">
                            {{ ($s['result'] > 0 ? '+' : '').Money::format($s['result']) }} ({{ $pct($s['result_pct']) }})
                        </div>
                    </div>
                    <div>
                        <div class="text-xs text-muted">Proventos em 12 meses</div>
                        <div class="font-bold text-ink tabular-nums" data-countup="{{ $s['dividends_12m'] }}">{{ Money::format($s['dividends_12m']) }}</div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Evolução do patrimônio: valor aplicado + ganho de capital por mês --}}
        @php
            $count = count($evo['months']);
            $lastIndex = $count - 1;
        @endphp
        <div class="t-fade relative flex min-w-0 flex-col rounded-2xl border border-line bg-surface p-4" style="--t-delay: 60ms" data-test="evolution-card">
            <x-skeleton-overlay target="evoPeriod, evoType" />
            {{-- No celular os seletores vão para baixo do título, dividindo a largura --}}
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <h2 class="text-[15px] font-bold text-ink">Evolução do patrimônio</h2>
                <div class="grid grid-cols-2 gap-2 sm:flex">
                    <flux:select wire:model.live="evoPeriod" size="sm" class="min-w-0 sm:!w-44" aria-label="Período" data-test="evo-period">
                        @foreach ($this::EVO_PERIODS as $value => $label)
                            <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model.live="evoType" size="sm" class="min-w-0 sm:!w-40" aria-label="Tipo de ativo" data-test="evo-type">
                        <flux:select.option value="all">Todos os tipos</flux:select.option>
                        @foreach (AssetType::cases() as $case)
                            <flux:select.option value="{{ $case->value }}">{{ $case->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
            </div>

            <div class="mt-3 flex justify-center gap-4 text-xs text-muted">
                <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-brand"></span>Valor aplicado</span>
                <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-sm" style="background-color: color-mix(in srgb, var(--site-brand) 35%, transparent)"></span>Ganho de capital</span>
            </div>

            @if ($evo['empty'])
                <div class="py-12 text-center text-sm text-muted">Nenhum ativo desse tipo no período.</div>
            @else
                {{-- Gráfico em HTML: acompanha a largura do card --}}
                <div class="mt-3 flex h-64 gap-2" role="img" aria-label="Evolução do patrimônio" x-data="{ active: null }" x-on:mouseleave="active = null">
                    {{-- Valores do eixo vertical --}}
                    <div class="relative w-[4.5rem] shrink-0 pb-6">
                        <div class="relative h-full">
                            @foreach ($evo['ticks'] as $tick)
                                <span class="absolute right-0 -translate-y-1/2 text-[11px] whitespace-nowrap text-muted tabular-nums" style="top: {{ $tick['pct'] }}%">{{ $tick['label'] }}</span>
                            @endforeach
                        </div>
                    </div>

                    <div class="flex min-w-0 flex-1 flex-col">
                        <div class="relative min-h-0 flex-1">
                            {{-- Linhas de referência (zero tracejado quando há perda) --}}
                            @foreach ($evo['ticks'] as $tick)
                                <div @class(['absolute inset-x-0 border-t border-line', 'border-dashed' => $tick['zero']]) style="top: {{ $tick['pct'] }}%"></div>
                            @endforeach

                            <div class="absolute inset-0 flex">
                                @foreach ($evo['months'] as $index => $m)
                                    @php
                                        $positive = $m['gain'] > 0;
                                        $negative = $m['gain'] < 0;
                                    @endphp
                                    <div
                                        class="relative h-full min-w-0 flex-1 basis-0"
                                        data-test="evo-bar-{{ $index }}"
                                        x-on:mouseenter="active = {{ $index }}"
                                        x-on:touchstart.passive="active = {{ $index }}"
                                    >
                                        @if ($m['cost'] > 0 || $m['gain'] !== 0)
                                            {{-- As partes crescem juntas a partir do zero --}}
                                            <div
                                                class="t-bar-html absolute inset-y-0 left-1/2 w-[64%] max-w-12 -translate-x-1/2"
                                                style="transform-origin: 50% {{ $m['zero'] }}%; --t-delay: {{ 120 + $index * 35 }}ms"
                                                x-bind:style="{ opacity: active === null || active === {{ $index }} ? 1 : 0.55 }"
                                            >
                                                <div @class(['absolute inset-x-0 bg-brand', 'rounded-t-md' => ! $positive, 'rounded-t-sm' => $positive])
                                                    style="top: {{ $m['cost_top'] }}%; bottom: {{ $m['cost_bottom'] }}%"></div>
                                                @if ($positive || $negative)
                                                    <div @class(['absolute inset-x-0', 'rounded-t-md' => $positive, 'rounded-b-md' => $negative])
                                                        style="top: {{ $m['gain_top'] }}%; bottom: {{ $m['gain_bottom'] }}%; background-color: color-mix(in srgb, var(--site-brand) 35%, transparent)"></div>
                                                @endif
                                            </div>
                                        @endif

                                        <div
                                            @class([
                                                'pointer-events-none absolute z-10 w-44 rounded-lg border border-line bg-surface-2 px-3 py-2 text-left text-xs shadow-lg',
                                                'left-0' => $index < 2,
                                                'right-0' => $index > $count - 3,
                                                'left-1/2 -translate-x-1/2' => $index >= 2 && $index <= $count - 3,
                                            ])
                                            style="display: none; bottom: calc({{ 100 - $m['stack_top'] }}% + 8px)"
                                            x-show="active === {{ $index }}"
                                            data-test="evo-tooltip-{{ $index }}"
                                        >
                                            <div class="text-[11px] text-muted">{{ $m['full'] }}</div>
                                            <div class="mt-1 flex justify-between gap-2"><span class="text-muted">Aplicado</span><span class="font-semibold text-ink tabular-nums">{{ Money::format($m['cost']) }}</span></div>
                                            <div class="flex justify-between gap-2"><span class="text-muted">Ganho</span><span @class(['font-semibold tabular-nums', 'text-pos' => $m['gain'] > 0, 'text-neg' => $m['gain'] < 0, 'text-ink' => $m['gain'] === 0])>{{ ($m['gain'] > 0 ? '+' : '').Money::format($m['gain']) }}</span></div>
                                            <div class="mt-1 flex justify-between gap-2 border-t border-line pt-1"><span class="text-muted">Patrimônio</span><span class="font-bold text-ink tabular-nums">{{ Money::format($m['value']) }}</span></div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        {{-- Meses (mm/aa); em telas estreitas, só alguns --}}
                        <div class="flex h-6 items-end">
                            @foreach ($evo['months'] as $index => $m)
                                @php
                                    $odd = ($lastIndex - $index) % 2 === 1;
                                @endphp
                                {{-- Coluna de largura fixa; o rótulo fica centrado e pode passar dela sem empurrar o gráfico --}}
                                <span class="relative h-full min-w-0 flex-1 basis-0">
                                    <span @class([
                                        'absolute bottom-0 left-1/2 -translate-x-1/2 text-[11px] whitespace-nowrap tabular-nums',
                                        'font-bold text-brand-ink' => $index === $lastIndex,
                                        'font-medium text-muted' => $index !== $lastIndex,
                                        'max-sm:invisible' => $count > 6 && $odd,
                                        'max-lg:invisible' => $count > 12 && $odd,
                                    ])>{{ $m['short'] }}</span>
                                </span>
                            @endforeach
                        </div>
                    </div>
                </div>
            @endif
        </div>

        {{-- Meus ativos: um card por classe; o botão da direita abre a tabela da classe --}}
        @php
            $arrow = fn (?float $v) => $v === null ? '' : ($v > 0 ? '▲' : ($v < 0 ? '▼' : ''));
            $signClass = fn (?float $v) => $v === null || $v == 0 ? 'text-muted' : ($v > 0 ? 'text-pos' : 'text-neg');
        @endphp
        <div class="t-fade flex flex-col gap-2" style="--t-delay: 100ms" data-test="positions">
            <h2 class="text-[15px] font-bold text-ink">Meus ativos <span class="font-semibold text-muted">({{ $s['positions']->count() }})</span></h2>

            @foreach ($s['classes'] as $class)
                @php
                    $type = $class['type'];
                    $fixed = $type === AssetType::FixedIncome;
                @endphp
                <div class="rounded-2xl border border-line bg-surface" x-data="{ open: false }" wire:key="class-{{ $type->value }}" data-test="class-card-{{ $type->value }}">
                    <button
                        type="button"
                        class="app-row flex w-full flex-wrap items-center gap-x-4 gap-y-3 rounded-2xl px-4 py-3.5 text-left"
                        x-on:click="open = ! open"
                        x-bind:aria-expanded="open"
                        data-test="class-toggle-{{ $type->value }}"
                    >
                        <span class="order-1 flex min-w-0 flex-1 basis-40 items-center gap-3">
                            <span class="flex size-9 shrink-0 items-center justify-center rounded-xl border border-line text-ink">
                                <flux:icon :icon="$class['icon']" class="size-5" />
                            </span>
                            <span class="truncate text-base font-bold text-ink">{{ $class['label'] }}</span>
                        </span>

                        <span class="order-3 grid w-full grid-cols-2 gap-x-4 gap-y-2 text-sm tabular-nums sm:order-2 sm:w-auto sm:grid-cols-[4rem_8rem_6.5rem_7.5rem_6rem] sm:text-right">
                            <span><span class="block text-xs text-muted">Ativos</span><span class="font-semibold text-ink">{{ $class['count'] }}</span></span>
                            <span><span class="block text-xs text-muted">Valor total</span><span class="font-semibold text-ink">{{ Money::format($class['value']) }}</span></span>
                            <span title="{{ $fixed ? 'Rendimento do último dia útil, pela taxa' : 'Variação do dia' }}">
                                <span class="block text-xs text-muted">Variação</span>
                                <span class="font-semibold {{ $signClass($class['day_change']) }}" data-test="class-change-{{ $type->value }}">{{ $class['day_change'] === null ? '—' : $pct($class['day_change']).' '.$arrow($class['day_change']) }}</span>
                            </span>
                            <span>
                                <span class="block text-xs text-muted">Rentabilidade</span>
                                <span @class([
                                    'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-bold',
                                    'text-pos' => $class['result'] > 0,
                                    'text-neg' => $class['result'] < 0,
                                    'text-muted' => $class['result'] === 0,
                                ]) style="background-color: color-mix(in srgb, {{ $class['result'] > 0 ? 'var(--site-pos)' : ($class['result'] < 0 ? 'var(--site-neg)' : 'var(--site-muted)') }} 12%, transparent)">
                                    {{ $pct($class['result_pct']) }}
                                    @if ($class['result'] !== 0)
                                        <flux:icon :icon="$class['result'] > 0 ? 'arrow-up-right' : 'arrow-down-right'" variant="micro" class="size-3.5" />
                                    @endif
                                </span>
                            </span>
                            <span><span class="block text-xs text-muted">% na carteira</span><span class="font-semibold text-ink">{{ number_format($class['percent'], 1, ',', '.') }}%</span></span>
                        </span>

                        <span class="order-2 flex size-8 shrink-0 items-center justify-center rounded-full bg-surface-2 text-muted sm:order-3">
                            <flux:icon.chevron-down class="size-4 transition-transform duration-200" x-bind:class="open && 'rotate-180'" />
                        </span>
                    </button>

                    <div x-show="open" x-collapse x-cloak class="border-t border-line px-2 pb-2" data-test="class-table-{{ $type->value }}">
                        <div class="app-scroll overflow-x-auto">
                            <table class="w-full min-w-[36rem] text-sm tabular-nums">
                                <thead>
                                    <tr class="border-b border-line text-xs text-muted [&>th:first-child]:pl-3 [&>th:last-child]:pr-3">
                                        @if ($fixed)
                                            <th class="py-2 text-left font-semibold">Título</th>
                                            <th class="py-2 text-right font-semibold">Taxa</th>
                                            <th class="py-2 text-right font-semibold">Vencimento</th>
                                            <th class="py-2 text-right font-semibold">Aplicado</th>
                                            <th class="py-2 text-right font-semibold">Valor bruto</th>
                                            <th class="py-2 text-right font-semibold">Líquido</th>
                                        @else
                                            <th class="py-2 text-left font-semibold">Ativo</th>
                                            <th class="py-2 text-right font-semibold">Qtd.</th>
                                            <th class="py-2 text-right font-semibold">Preço médio</th>
                                            <th class="py-2 text-right font-semibold">Cotação</th>
                                            <th class="py-2 text-right font-semibold">Total</th>
                                        @endif
                                        <th class="py-2 text-right font-semibold">Rent.</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($class['positions'] as $p)
                                        @php
                                            $a = $p['asset'];
                                        @endphp
                                        {{-- A linha inteira abre o ativo, com o mesmo fundo do menu ao passar o mouse. --}}
                                        <tr
                                            class="app-row cursor-pointer border-b focus-within:bg-surface-2 border-line last:border-0 [&>td:first-child]:rounded-l-xl [&>td:first-child]:pl-3 [&>td:last-child]:rounded-r-xl [&>td:last-child]:pr-3"
                                            wire:key="pos-{{ $p['id'] }}"
                                            x-data
                                            x-on:click="if (! $event.target.closest('a')) { ($event.ctrlKey || $event.metaKey) ? window.open($refs.link.href) : $refs.link.click() }"
                                            data-test="asset-row"
                                        >
                                            <td class="py-2.5">
                                                <a href="{{ route('investments.show', $p['id']) }}" wire:navigate x-ref="link" class="font-extrabold text-ink outline-none" data-test="asset-link">{{ $a->displayName() }}</a>
                                                @if ($fixed)
                                                    <span class="block text-xs text-muted">{{ App\Support\FixedIncome::KINDS[$a->fi_kind] ?? 'Renda fixa' }}{{ $a->tax_exempt ? ' · isento de IR' : '' }}</span>
                                                @elseif ($p['name'])
                                                    <span class="block max-w-[14rem] truncate text-xs text-muted">{{ $p['name'] }}</span>
                                                @endif
                                            </td>
                                            @if ($fixed)
                                                <td class="py-2.5 text-right text-ink">{{ App\Support\FixedIncome::rateLabel($a) }}</td>
                                                <td class="py-2.5 text-right text-ink">{{ $a->maturity_on?->format('d/m/Y') ?? '—' }}</td>
                                                <td class="py-2.5 text-right text-ink">{{ Money::format($p['cost']) }}</td>
                                                <td class="py-2.5 text-right font-semibold text-ink">{{ Money::format($p['value']) }}</td>
                                                <td class="py-2.5 text-right text-ink">{{ Money::format($p['net']) }}</td>
                                            @else
                                                <td class="py-2.5 text-right text-ink">{{ App\Support\Qty::format($p['quantity']) }}</td>
                                                <td class="py-2.5 text-right text-ink">
                                                    {{ Money::format($p['average']) }}
                                                    @if ($p['native_average'] !== null)
                                                        <span class="block text-[11px] text-muted">US$ {{ number_format($p['native_average'] / 100, 2, ',', '.') }}</span>
                                                    @endif
                                                </td>
                                                <td class="py-2.5 text-right text-ink">
                                                    {{ $p['price'] !== null ? Money::format($p['price']) : '—' }}
                                                    @if ($p['price_source'] === 'manual')
                                                        <span class="block text-[11px] text-muted">manual</span>
                                                    @elseif ($p['price_source'] === 'trade')
                                                        <span class="block text-[11px] text-muted">última operação</span>
                                                    @elseif ($p['currency'] === 'USD' && $p['native_price'] !== null)
                                                        <span class="block text-[11px] text-muted">US$ {{ number_format($p['native_price'] / 100, 2, ',', '.') }}</span>
                                                    @endif
                                                </td>
                                                <td class="py-2.5 text-right font-semibold text-ink">{{ Money::format($p['value']) }}</td>
                                            @endif
                                            <td @class(['py-2.5 text-right font-semibold', 'text-pos' => $p['result'] > 0, 'text-neg' => $p['result'] < 0, 'text-muted' => $p['result'] === 0])>{{ $pct($p['result_pct']) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="grid grid-cols-1 gap-3 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
            {{-- Rosca por classe: anel de fora = atual; anel de dentro (mais fino) = meta, quando há metas --}}
            @php
                $alloc = $this->allocation;
                $hasTargets = $alloc['has_targets'];
                $pp = fn (float $v) => rtrim(rtrim(number_format(abs($v), 1, ',', '.'), '0'), ',');
            @endphp
            <div class="t-fade flex min-w-0 flex-col gap-3 rounded-2xl border border-line bg-surface p-4" style="--t-delay: 80ms" data-test="type-donut">
                <div class="flex items-center justify-between gap-2">
                    <h2 class="text-[15px] font-bold text-ink">Por classe de ativo</h2>
                    <flux:button size="xs" variant="ghost" icon="adjustments-horizontal" wire:click="openTargets" data-test="{{ $hasTargets ? 'edit-targets-button' : 'set-targets-button' }}">
                        {{ $hasTargets ? 'Editar metas' : 'Definir metas' }}
                    </flux:button>
                </div>

                <div class="relative mx-auto py-2">
                    <svg viewBox="-1 -1 38 38" class="size-40 -rotate-90 overflow-visible" role="img" aria-label="{{ $hasTargets ? 'Divisão por classe: atual por fora, meta por dentro' : 'Divisão por classe' }}" @if ($hasTargets) data-test="double-donut" @endif>
                        <circle cx="18" cy="18" r="15.9155" fill="none" style="stroke: var(--site-surface-2)" stroke-width="{{ $hasTargets ? 4 : 5 }}" />
                        @foreach ($s['by_type'] as $slice)
                            <circle
                                cx="18" cy="18" r="15.9155" fill="none"
                                stroke="{{ $slice['color'] }}" stroke-width="{{ $hasTargets ? 4 : 5 }}"
                                stroke-dasharray="{{ $slice['percent'] }} {{ round(100 - $slice['percent'], 3) }}"
                                stroke-dashoffset="{{ -$slice['start'] }}"
                                class="t-donut"
                                style="--dash: {{ $slice['percent'] }} {{ round(100 - $slice['percent'], 3) }}; --t-delay: {{ 200 + $loop->index * 120 }}ms"
                            ><title>{{ $slice['label'] }}: {{ Money::format($slice['value']) }}</title></circle>
                        @endforeach

                        @if ($hasTargets)
                            <circle cx="18" cy="18" r="11.4" fill="none" pathLength="100" style="stroke: var(--site-surface-2)" stroke-width="2" />
                            @foreach ($alloc['target_slices'] as $slice)
                                <circle
                                    cx="18" cy="18" r="11.4" fill="none" pathLength="100"
                                    stroke="{{ $slice['color'] }}" stroke-width="2" stroke-opacity="0.6"
                                    stroke-dasharray="{{ $slice['percent'] }} {{ round(100 - $slice['percent'], 3) }}"
                                    stroke-dashoffset="{{ -$slice['start'] }}"
                                    class="t-donut"
                                    style="--dash: {{ $slice['percent'] }} {{ round(100 - $slice['percent'], 3) }}; --t-delay: {{ 320 + $loop->index * 120 }}ms"
                                    data-test="target-slice-{{ $slice['type']->value }}"
                                ><title>Meta {{ $slice['label'] }}: {{ $pp($slice['percent']) }}%</title></circle>
                            @endforeach
                        @endif
                    </svg>
                    {{-- Centro: patrimônio --}}
                    <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center text-center">
                        <span class="text-[10px] text-muted">Patrimônio</span>
                        <span class="text-xs font-bold text-ink tabular-nums">{{ Money::compact($s['value']) }}</span>
                    </div>
                </div>

                @if ($hasTargets)
                    <p class="text-center text-[11px] text-muted" data-test="donut-legend">Fora: atual · Dentro: meta</p>
                    <ul class="space-y-2 text-[13px]" data-test="allocation-list">
                        @foreach ($alloc['classes'] as $c)
                            <li class="flex items-center gap-2" data-test="allocation-{{ $c['type']->value }}">
                                <span class="size-2.5 shrink-0 rounded-[3px]" style="background-color: {{ $c['color'] }}"></span>
                                <span class="min-w-0 flex-1 truncate text-ink">{{ $c['label'] }}</span>
                                <span class="text-xs text-muted tabular-nums">
                                    <span class="font-semibold text-ink">{{ $pp($c['current']) }}%</span>
                                    / {{ $c['target'] === null ? '—' : $pp($c['target']).'%' }}
                                </span>
                                <span @class([
                                    'w-16 text-right text-xs font-semibold tabular-nums',
                                    'text-pos' => $c['status'] === 'above',
                                    'text-neg' => $c['status'] === 'below',
                                    'text-muted font-normal' => in_array($c['status'], ['ok', null], true),
                                ]) data-test="allocation-diff-{{ $c['type']->value }}">
                                    @switch($c['status'])
                                        @case('above') +{{ $pp($c['diff']) }} pp @break
                                        @case('below') −{{ $pp($c['diff']) }} pp @break
                                        @case('ok') na meta @break
                                        @default sem meta
                                    @endswitch
                                </span>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <ul class="space-y-2 text-[13px]">
                        @foreach ($s['by_type'] as $slice)
                            <li class="flex items-center gap-2">
                                <span class="size-2.5 shrink-0 rounded-[3px]" style="background-color: {{ $slice['color'] }}"></span>
                                <span class="flex-1 text-ink">{{ $slice['label'] }}</span>
                                <span class="text-xs text-muted tabular-nums">{{ number_format($slice['percent'], 1, ',', '.') }}%</span>
                                <span class="w-28 text-right font-semibold text-ink tabular-nums">{{ Money::format($slice['value']) }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            {{-- Proventos por mês: recebidos (12 meses) e os a receber já anunciados --}}
            @php
                $div = $this->dividendChart;
                $divCount = count($div['months']);
                $divCurrent = (int) collect($div['months'])->search(fn ($m) => $m['current']);
            @endphp
            <div class="t-fade flex min-h-80 min-w-0 flex-col gap-3 rounded-2xl border border-line bg-surface p-4" style="--t-delay: 200ms" data-test="dividends-card">
                <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                    <h2 class="text-[15px] font-bold text-ink">Proventos por mês</h2>
                    <div class="flex flex-col items-end gap-1 text-xs text-muted">
                        <span>12 meses: <span class="font-bold text-ink tabular-nums">{{ Money::format($div['total']) }}</span></span>
                        @if ($s['dividends_upcoming'] > 0)
                            <span data-test="dividends-upcoming">A receber: <span class="font-bold text-ink tabular-nums">{{ Money::format($s['dividends_upcoming']) }}</span></span>
                        @endif
                        <span class="flex items-center gap-3">
                            <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-sm bg-brand"></span>Recebido</span>
                            <span class="flex items-center gap-1.5"><span class="size-2.5 rounded-sm border border-dashed border-brand" style="background-color: color-mix(in srgb, var(--site-brand) 25%, transparent)"></span>A receber</span>
                        </span>
                    </div>
                </div>

                @if ($div['empty'])
                    <div class="flex flex-1 items-center justify-center py-6 text-center text-sm text-muted">Nenhum provento registrado nos últimos 12 meses.</div>
                @else
                    <div class="flex min-h-52 flex-1 gap-2" role="img" aria-label="Proventos por mês" x-data="{ active: null }" x-on:mouseleave="active = null">
                        {{-- Valores do eixo vertical --}}
                        <div class="relative w-14 shrink-0 pb-6">
                            <div class="relative h-full">
                                @foreach ($div['ticks'] as $tick)
                                    <span class="absolute right-0 -translate-y-1/2 text-[11px] whitespace-nowrap text-muted tabular-nums" style="top: {{ $tick['pct'] }}%">{{ $tick['label'] }}</span>
                                @endforeach
                            </div>
                        </div>

                        <div class="flex min-w-0 flex-1 flex-col">
                            <div class="relative min-h-0 flex-1">
                                @foreach ($div['ticks'] as $tick)
                                    <div class="absolute inset-x-0 border-t border-line" style="top: {{ $tick['pct'] }}%"></div>
                                @endforeach

                                <div class="absolute inset-0 flex">
                                    @foreach ($div['months'] as $index => $m)
                                        @php
                                            $value = $m['total'] + $m['upcoming'];
                                        @endphp
                                        <div
                                            class="relative h-full min-w-0 flex-1 basis-0"
                                            x-on:mouseenter="active = {{ $index }}"
                                            x-on:touchstart.passive="active = {{ $index }}"
                                            data-test="div-bar-{{ $m['month'] }}"
                                        >
                                            @if ($value > 0)
                                                {{-- Barra: recebido embaixo, a receber (tracejado) em cima --}}
                                                <div
                                                    class="t-bar-html absolute inset-x-0 bottom-0 mx-auto flex w-[62%] max-w-11 flex-col justify-end"
                                                    style="top: {{ $m['top'] }}%; --t-delay: {{ 160 + $index * 40 }}ms"
                                                    x-bind:style="{ opacity: active === null || active === {{ $index }} ? 1 : 0.6 }"
                                                >
                                                    <span class="absolute -top-5 inset-x-0 text-center text-[10px] text-muted tabular-nums whitespace-nowrap max-sm:hidden">{{ Money::compact($value) }}</span>
                                                    @if ($m['upcoming'] > 0)
                                                        <div @class(['w-full border border-dashed border-brand', 'rounded-t-md' => true, 'border-b-0' => $m['total'] > 0, 'rounded-b-sm' => $m['total'] === 0])
                                                            style="height: {{ $m['upcoming_share'] }}%; min-height: 3px; background-color: color-mix(in srgb, var(--site-brand) 25%, transparent)" data-test="div-upcoming-{{ $m['month'] }}"></div>
                                                    @endif
                                                    @if ($m['total'] > 0)
                                                        <div @class(['w-full bg-brand', 'rounded-t-md' => $m['upcoming'] === 0, 'rounded-b-sm' => true])
                                                            style="height: {{ 100 - $m['upcoming_share'] }}%; min-height: 3px; opacity: {{ $m['current'] ? 1 : 0.6 }}"></div>
                                                    @endif
                                                </div>
                                            @endif

                                            <div
                                                @class([
                                                    'pointer-events-none absolute z-10 w-40 rounded-lg border border-line bg-surface-2 px-3 py-2 text-left text-xs shadow-lg',
                                                    'left-0' => $index < 2,
                                                    'right-0' => $index > $divCount - 3,
                                                    'left-1/2 -translate-x-1/2' => $index >= 2 && $index <= $divCount - 3,
                                                ])
                                                style="display: none; bottom: calc({{ 100 - $m['top'] }}% + 22px)"
                                                x-show="active === {{ $index }}"
                                                data-test="div-tooltip-{{ $m['month'] }}"
                                            >
                                                <div class="text-[11px] text-muted">{{ $m['full'] }}</div>
                                                @if ($m['future'])
                                                    <div class="mt-1 flex justify-between gap-2"><span class="text-muted">A receber</span><span class="font-bold text-ink tabular-nums">{{ Money::format($m['upcoming']) }}</span></div>
                                                @else
                                                    <div class="mt-1 flex justify-between gap-2"><span class="text-muted">Recebido</span><span class="font-bold text-ink tabular-nums">{{ Money::format($m['total']) }}</span></div>
                                                    @if ($m['upcoming'] > 0)
                                                        <div class="flex justify-between gap-2"><span class="text-muted">A receber</span><span class="font-semibold text-ink tabular-nums">{{ Money::format($m['upcoming']) }}</span></div>
                                                    @endif
                                                @endif
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>

                            {{-- Meses; no celular, só alguns --}}
                            <div class="flex h-6 items-end">
                                @foreach ($div['months'] as $index => $m)
                                    {{-- Em telas estreitas, um mês sim, outro não, contando a partir do atual (sem rótulos colados) --}}
                                    <span class="relative h-full min-w-0 flex-1 basis-0">
                                        <span @class([
                                            'absolute bottom-0 left-1/2 -translate-x-1/2 text-[11px] whitespace-nowrap',
                                            'font-bold text-brand-ink' => $m['current'],
                                            'font-medium text-muted' => ! $m['current'],
                                            'max-sm:invisible' => $divCount > 8 && abs($index - $divCurrent) % 2 === 1,
                                            'max-lg:invisible' => $divCount > 12 && abs($index - $divCurrent) % 2 === 1,
                                        ])>{{ $m['label'] }}</span>
                                    </span>
                                @endforeach
                            </div>
                        </div>
                    </div>
                @endif
            </div>
        </div>

        <p class="text-xs text-muted">Cotações com atraso, da brapi.dev, atualizadas algumas vezes por dia útil; Stocks em dólar convertidos pelo dólar do dia. Renda fixa: valor na curva, pela taxa contratada. Sem cotação, vale o preço da última operação ou o valor que você digitar na tela do ativo.</p>
    @endif

    {{-- Metas por classe: soma ao vivo, Salvar só com 100% --}}
    @if ($ready && $this->canInvest)
    <flux:modal name="targets-form" class="md:w-[26rem]">
        <form
            wire:submit="saveTargets"
            class="space-y-5"
            x-data="{
                get total() {
                    return Object.values($wire.targets ?? {}).reduce((sum, raw) => {
                        const n = parseFloat(String(raw ?? '').replace('%', '').replace(',', '.').trim());
                        return sum + (isNaN(n) ? 0 : Math.round(n * 100));
                    }, 0);
                },
                get empty() { return Object.values($wire.targets ?? {}).every(v => String(v ?? '').trim() === '' || parseFloat(String(v).replace(',', '.')) === 0) },
                fmt(cents) { return (Math.abs(cents) / 100).toLocaleString('pt-BR', { maximumFractionDigits: 2 }) },
            }"
        >
            <div>
                <flux:heading size="lg">Metas por classe</flux:heading>
                <flux:text class="mt-1">Quanto da carteira você quer em cada classe. Deixe vazio para ficar sem meta.</flux:text>
            </div>

            <div class="space-y-2">
                @foreach ($this->targetTypes as $type)
                    <div class="flex items-center gap-3" wire:key="target-{{ $type->value }}">
                        <span class="size-2.5 shrink-0 rounded-[3px]" style="background-color: {{ $type->color() }}"></span>
                        <span class="flex-1 text-sm text-ink">{{ $type->label() }}</span>
                        <div class="w-28">
                            <flux:input wire:model="targets.{{ $type->value }}" inputmode="decimal" placeholder="0" size="sm" aria-label="Meta de {{ $type->label() }}" data-test="target-{{ $type->value }}">
                                <x-slot name="iconTrailing"><span class="text-xs text-muted">%</span></x-slot>
                            </flux:input>
                        </div>
                    </div>
                    @error('targets.'.$type->value)
                        <p class="text-right text-xs text-neg">{{ $message }}</p>
                    @enderror
                @endforeach
            </div>

            <div class="flex items-center justify-between border-t border-line pt-3 text-sm">
                <span class="text-muted">Total</span>
                <span class="font-bold tabular-nums" data-test="targets-total">
                    <span x-show="total === 10000" class="text-pos">100% ✓</span>
                    <span x-show="total < 10000 && ! empty" class="text-neg" x-text="'falta ' + fmt(10000 - total) + '%'"></span>
                    <span x-show="total > 10000" class="text-neg" x-text="'passou ' + fmt(total - 10000) + '%'"></span>
                    <span x-show="empty" class="text-muted font-normal">sem metas</span>
                </span>
            </div>
            @error('targets')
                <p class="text-xs text-neg" data-test="targets-error">{{ $message }}</p>
            @enderror

            <div class="flex gap-2">
                <flux:spacer />
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" type="submit" x-bind:disabled="total !== 10000 && ! empty" data-test="save-targets-button">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
    @endif

    <x-investment-modals
        :assets="$this->assetOptions"
        :meta="$this->tradeMeta()"
        :editing-trade="$editingTradeId !== null"
        :editing-dividend="$editingDividendId !== null"
        :editing-fixed="$editingFixedId !== null"
        :fi-index="$fiIndex"
        :fixed-side="$fixedSide"
    />
</section>
