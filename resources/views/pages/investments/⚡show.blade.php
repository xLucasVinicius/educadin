<?php

use App\Concerns\ManagesInvestments;
use App\Models\InvestmentAsset;
use App\Models\InvestmentDividend;
use App\Models\InvestmentTrade;
use App\Support\FixedIncome;
use App\Support\Money;
use App\Support\Qty;
use App\Support\Portfolio;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Investimentos')] class extends Component {
    use ManagesInvestments;

    public InvestmentAsset $asset;

    public string $manualPrice = '0,00';

    public ?int $deletingTradeId = null;

    public ?int $deletingDividendId = null;

    public function mount(InvestmentAsset $asset): void
    {
        abort_unless(Gate::allows('view', $asset), 404);

        // No Gratuito a Carteira mostra o aviso do Premium.
        if (! $this->hasInvestmentsAccess()) {
            $this->redirectRoute('investments.index', navigate: true);

            return;
        }

        $this->asset = $asset;
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function position(): array
    {
        return Portfolio::position($this->asset->fresh(['trades', 'latestQuote']));
    }

    #[Computed]
    public function trades(): \Illuminate\Support\Collection
    {
        return $this->asset->trades()->orderByDesc('traded_on')->orderByDesc('id')->get();
    }

    #[Computed]
    public function dividends(): \Illuminate\Support\Collection
    {
        return $this->asset->dividends()->orderByDesc('paid_on')->orderByDesc('id')->get();
    }

    #[Computed]
    public function assetOptions(): \Illuminate\Support\Collection
    {
        return collect([$this->asset]);
    }

    public function editPrice(): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $this->resetValidation();
        // Em dólar, a cotação manual é digitada em US$.
        $current = $this->asset->isUsd() ? $this->position['native_price'] : $this->position['price'];
        $this->manualPrice = $current ? number_format($current / 100, 2, ',', '.') : '0,00';

        Flux::modal('price-form')->show();
    }

    public function savePrice(): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $this->validate([
            'manualPrice' => ['bail', 'required', 'regex:'.$this->moneyPattern(allowNegative: false), $this->positiveMoney('preço')],
        ], [], ['manualPrice' => 'cotação']);

        $this->asset->update(['manual_price' => $this->parseAmountToCents($this->manualPrice), 'manual_price_at' => now()]);

        Flux::modal('price-form')->close();
        Flux::toast(variant: 'success', text: 'Cotação manual salva.');
        $this->afterInvestmentChange();
    }

    public function clearPrice(): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $this->asset->update(['manual_price' => null, 'manual_price_at' => null]);

        Flux::modal('price-form')->close();
        Flux::toast(text: 'Voltou a usar a cotação automática.');
        $this->afterInvestmentChange();
    }

    public function confirmDeleteTrade(int $id): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $this->deletingTradeId = $this->asset->trades()->findOrFail($id)->id;

        Flux::modal('confirm-trade-deletion')->show();
    }

    public function deleteTrade(): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $trade = $this->asset->trades()->findOrFail($this->deletingTradeId);
        $rest = $this->asset->trades()->whereKeyNot($trade->id)->get();

        // Tirar uma compra (aplicação) não pode deixar uma venda (resgate) posterior sem saldo.
        $valid = $this->asset->isFixedIncome()
            ? rescue(fn () => (bool) FixedIncome::state($this->asset, trades: $rest), false, report: false)
            : Portfolio::isValid($rest);

        if (! $valid) {
            Flux::modal('confirm-trade-deletion')->close();
            Flux::toast(variant: 'danger', text: 'Não dá para excluir: uma venda depois desta compra ficaria sem cotas. Exclua a venda antes.');

            return;
        }

        $trade->delete();
        FixedIncome::flush();
        $this->deletingTradeId = null;
        $this->syncDividendsFor($this->asset->ticker);

        Flux::modal('confirm-trade-deletion')->close();
        Flux::toast(text: 'Operação excluída.');
        $this->afterInvestmentChange();
    }

    public function confirmDeleteDividend(int $id): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $this->deletingDividendId = $this->asset->dividends()->findOrFail($id)->id;

        Flux::modal('confirm-dividend-deletion')->show();
    }

    public function deleteDividend(): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        $dividend = $this->asset->dividends()->findOrFail($this->deletingDividendId);

        // O automático fica guardado como excluído para a sincronização não lançar de novo.
        $dividend->isAutomatic() ? $dividend->update(['dismissed_at' => now()]) : $dividend->delete();
        $this->deletingDividendId = null;

        Flux::modal('confirm-dividend-deletion')->close();
        Flux::toast(text: 'Provento excluído.');
        $this->afterInvestmentChange();
    }

    public function deleteAsset(): void
    {
        if ($this->denyWithoutInvestments()) {
            return;
        }

        Gate::authorize('delete', $this->asset);
        $this->asset->delete();

        Flux::toast(text: 'Ativo excluído da carteira.');
        $this->redirectRoute('investments.index', navigate: true);
    }

    /** Aqui só dá para editar as operações deste ativo. */
    protected function editableTrades(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->asset->trades();
    }

    /** Aqui só dá para editar os proventos deste ativo. */
    protected function editableDividends(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->asset->dividends();
    }

    protected function afterInvestmentChange(): void
    {
        $this->asset->refresh();
        unset($this->position, $this->trades, $this->dividends);
    }
}; ?>


<section class="flex w-full flex-col gap-4">
    @php
        $p = $this->position;
        $fixed = $asset->isFixedIncome();
        $usd = $asset->isUsd();
        $pct = fn (?float $v) => $v === null ? '—' : ($v > 0 ? '+' : '').number_format($v, 2, ',', '.').'%';
        $dollars = fn (?int $cents) => $cents === null ? '—' : 'US$ '.number_format($cents / 100, 2, ',', '.');
        $sourceLabel = match ($p['price_source']) {
            'manual' => 'Cotação manual'.($p['price_at'] ? ' · '.$p['price_at']->format('d/m H:i') : ''),
            'brapi' => 'brapi.dev'.($p['price_at'] ? ' · '.\Illuminate\Support\Carbon::parse($p['price_at'])->format('d/m H:i') : '').' · com atraso',
            'curve' => 'Valor na curva, pela taxa contratada (sem preço de mercado)',
            default => 'Preço da última operação',
        };
        $resultClass = $p['result'] > 0 ? 'text-pos' : ($p['result'] < 0 ? 'text-neg' : 'text-ink');
        $resultText = ($p['result'] > 0 ? '+' : '').Money::format($p['result']).' ('.$pct($p['result_pct']).')';
        $tiles = $fixed
            ? [
                ['label' => 'Aplicado', 'value' => Money::format($p['cost']), 'class' => 'text-ink'],
                ['label' => 'Valor bruto', 'value' => Money::format($p['value']), 'class' => 'text-ink'],
                ['label' => $asset->tax_exempt ? 'IR (isento)' : 'IR estimado', 'value' => Money::format($p['tax']), 'class' => 'text-ink'],
                ['label' => 'Valor líquido', 'value' => Money::format($p['net']), 'class' => 'text-ink'],
                ['label' => 'Rentabilidade bruta', 'value' => $resultText, 'class' => $resultClass],
                ['label' => 'Vencimento', 'value' => $asset->maturity_on?->format('d/m/Y') ?? 'Sem vencimento', 'class' => 'text-ink'],
            ]
            : [
                ['label' => 'Quantidade', 'value' => Qty::format($p['quantity']), 'class' => 'text-ink'],
                ['label' => 'Preço médio', 'value' => Money::format($p['average']).($usd && $p['native_average'] !== null ? ' · '.$dollars($p['native_average']) : ''), 'class' => 'text-ink'],
                ['label' => 'Total investido', 'value' => Money::format($p['cost']), 'class' => 'text-ink'],
                ['label' => 'Valor atual', 'value' => Money::format($p['value']), 'class' => 'text-ink'],
                ['label' => 'Rentabilidade', 'value' => $resultText, 'class' => $resultClass],
                ['label' => 'Proventos recebidos', 'value' => Money::format($p['dividends']), 'class' => 'text-ink'],
            ];
        $sideLabel = fn ($trade) => $fixed ? ($trade->side === App\Enums\TradeSide::Buy ? 'Aplicação' : 'Resgate') : $trade->side->label();
    @endphp

    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="min-w-0">
            <a href="{{ route('investments.index') }}" wire:navigate class="app-nav -ml-3 w-fit" data-test="back-link"><span aria-hidden="true">←</span> Carteira</a>
            <h1 class="mt-1 flex items-center gap-2 text-2xl font-extrabold tracking-tight text-ink sm:text-[28px]">
                <span class="truncate">{{ $asset->displayName() }}</span>
                <span class="shrink-0 rounded-full bg-surface-2 px-2.5 py-0.5 text-xs font-bold text-muted">{{ $asset->type->label() }}</span>
            </h1>
            @if ($fixed)
                <p class="mt-0.5 truncate text-sm text-muted" data-test="fixed-summary">
                    {{ FixedIncome::KINDS[$asset->fi_kind] ?? 'Renda fixa' }} · {{ FixedIncome::rateLabel($asset) }}{{ $asset->tax_exempt ? ' · isento de IR' : '' }}
                </p>
            @elseif ($asset->name)
                <p class="mt-0.5 truncate text-sm text-muted">{{ $asset->name }}</p>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($fixed)
                <flux:button wire:click="openFixed({{ $asset->id }})" data-test="edit-fixed-button">Editar título</flux:button>
                @if ($p['quantity'] > 0)
                    <flux:button wire:click="openFixedTrade({{ $asset->id }}, 'sell')" data-test="redeem-button">Resgatar</flux:button>
                @endif
                <flux:button variant="primary" icon="plus" wire:click="openFixedTrade({{ $asset->id }})" data-test="apply-button">Aplicar mais</flux:button>
            @else
                <flux:button wire:click="openDividend({{ $asset->id }})">Provento</flux:button>
                @if ($p['quantity'] > 0)
                    <flux:button wire:click="openTrade('{{ $asset->ticker }}', 'sell')" data-test="sell-button">Vender</flux:button>
                @endif
                <flux:button variant="primary" icon="plus" wire:click="openTrade('{{ $asset->ticker }}')">Comprar</flux:button>
            @endif
        </div>
    </div>

    {{-- Cotação em uso (na renda fixa, o valor na curva) --}}
    <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-line bg-surface px-5 py-4" data-test="price-card">
        <div>
            <div class="text-xs font-semibold text-muted">{{ $fixed ? 'Valor bruto hoje' : 'Cotação' }}</div>
            <div class="text-[28px] leading-tight font-extrabold tracking-tight text-ink tabular-nums">
                @if ($usd)
                    {{ $dollars($p['native_price']) }}
                    <span class="text-base font-bold text-muted">{{ $p['price'] !== null ? '≈ '.Money::format($p['price']) : '' }}</span>
                @else
                    {{ $p['price'] !== null ? Money::format($p['price']) : '—' }}
                @endif
            </div>
            <div class="text-xs text-muted">
                {{ $sourceLabel }}
                @if ($usd)
                    · dólar a {{ Money::format((int) round(App\Support\MarketRates::usd() * 100)) }}
                @endif
                @if ($p['day_change'] !== null)
                    · <span @class(['font-semibold', 'text-pos' => $p['day_change'] > 0, 'text-neg' => $p['day_change'] < 0])>{{ $pct($p['day_change']) }} {{ $fixed ? 'no último dia útil' : 'no dia' }}</span>
                @endif
            </div>
        </div>
        @unless ($fixed)
            <flux:button size="sm" wire:click="editPrice" data-test="edit-price-button">
                {{ $asset->manual_price !== null ? 'Editar cotação manual' : 'Digitar cotação' }}
            </flux:button>
        @endunless
    </div>

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-3">
        @foreach ($tiles as $tile)
            <div class="app-tile t-fade flex min-w-0 flex-col gap-1 rounded-2xl border border-line bg-surface px-4 py-3.5" style="--t-delay: {{ $loop->index * 50 }}ms">
                <span class="text-xs font-semibold text-muted">{{ $tile['label'] }}</span>
                <span class="truncate text-lg font-extrabold tracking-tight tabular-nums sm:text-xl {{ $tile['class'] }}">{{ $tile['value'] }}</span>
            </div>
        @endforeach
    </div>

    @if ($fixed)
        <p class="text-xs text-muted">Valor na curva: rende pela taxa contratada em dias úteis (CDI = Selic − 0,10; IPCA dos últimos 12 meses). IR regressivo sobre o ganho de cada aplicação: 22,5% até 180 dias, 20% até 360, 17,5% até 720 e 15% depois. Feriados e IOF não entram na conta.</p>
    @endif

    <div @class(['grid grid-cols-1 gap-3', 'lg:grid-cols-2' => ! $fixed])>
        {{-- Operações --}}
        <div class="flex min-w-0 flex-col rounded-2xl border border-line bg-surface p-4" data-test="trades-list">
            <h2 class="text-[15px] font-bold text-ink">{{ $fixed ? 'Aplicações e resgates' : 'Operações' }}</h2>
            <ul class="mt-2 flex flex-col">
                @forelse ($this->trades as $trade)
                    <li class="flex items-center gap-3 border-b border-line py-2.5 last:border-0" wire:key="trade-{{ $trade->id }}">
                        <span @class(['w-20 shrink-0 rounded-full px-2 py-0.5 text-center text-xs font-bold', 'bg-surface-2 text-pos' => $trade->side === App\Enums\TradeSide::Buy, 'bg-surface-2 text-neg' => $trade->side === App\Enums\TradeSide::Sell])>{{ $sideLabel($trade) }}</span>
                        <div class="min-w-0 flex-1 text-sm">
                            @if ($fixed)
                                <div class="font-semibold text-ink tabular-nums">{{ $trade->traded_on->format('d/m/Y') }}</div>
                            @else
                                <div class="font-semibold text-ink tabular-nums">{{ Qty::format($trade->quantity) }} × {{ $usd ? $dollars($trade->unit_price) : Money::format($trade->unit_price) }}</div>
                                <div class="text-xs text-muted">
                                    {{ $trade->traded_on->format('d/m/Y') }}@if ($trade->fees > 0) · taxas {{ $usd ? $dollars($trade->fees) : Money::format($trade->fees) }}@endif
                                    @if ($usd && $trade->fx_rate) · dólar {{ number_format($trade->fx_rate, 4, ',', '.') }}@endif
                                </div>
                            @endif
                        </div>
                        <span class="text-sm font-semibold text-ink tabular-nums">{{ $fixed ? Money::format($trade->unit_price) : Money::format($trade->grossBrl()) }}</span>
                        <div class="flex shrink-0">
                            <flux:button size="sm" variant="ghost" icon="pencil" wire:click="editTrade({{ $trade->id }})" aria-label="Editar operação" data-test="edit-trade-{{ $trade->id }}" />
                            <flux:button size="sm" variant="ghost" icon="trash" wire:click="confirmDeleteTrade({{ $trade->id }})" aria-label="Excluir operação" />
                        </div>
                    </li>
                @empty
                    <li class="py-6 text-center text-sm text-muted">Nenhuma operação.</li>
                @endforelse
            </ul>
        </div>

        @unless ($fixed)
        {{-- Proventos --}}
        <div class="flex min-w-0 flex-col rounded-2xl border border-line bg-surface p-4" data-test="dividends-list">
            <h2 class="text-[15px] font-bold text-ink">Proventos</h2>
            <ul class="mt-2 flex flex-col">
                @forelse ($this->dividends as $dividend)
                    <li class="flex items-center gap-3 border-b border-line py-2.5 last:border-0" wire:key="div-{{ $dividend->id }}">
                        <span class="w-24 shrink-0 rounded-full bg-surface-2 px-2 py-0.5 text-center text-xs font-bold text-muted">{{ $dividend->kind->label() }}</span>
                        <div class="min-w-0 flex-1">
                            <div class="text-sm text-muted">
                                {{ $dividend->paid_on->format('d/m/Y') }}@if ($dividend->isUpcoming()) · <span data-test="upcoming">a receber</span>@endif
                            </div>
                            @if ($dividend->isAutomatic())
                                <div class="text-xs text-muted">automático{{ $dividend->quantity ? ' · '.Qty::format($dividend->quantity).' cotas na data com '.$dividend->record_date?->format('d/m') : '' }}</div>
                            @endif
                        </div>
                        <span @class(['text-sm font-semibold tabular-nums', 'text-pos' => ! $dividend->isUpcoming(), 'text-muted' => $dividend->isUpcoming()])>{{ Money::format($dividend->amount) }}</span>
                        <div class="flex shrink-0">
                            <flux:button size="sm" variant="ghost" icon="pencil" wire:click="editDividend({{ $dividend->id }})" aria-label="Editar provento" data-test="edit-dividend-{{ $dividend->id }}" />
                            <flux:button size="sm" variant="ghost" icon="trash" wire:click="confirmDeleteDividend({{ $dividend->id }})" aria-label="Excluir provento" />
                        </div>
                    </li>
                @empty
                    <li class="py-6 text-center text-sm text-muted">Nenhum provento.</li>
                @endforelse
            </ul>
        </div>
        @endunless
    </div>

    @if ($p['realized'] !== 0)
        <p class="text-sm text-muted">Resultado das vendas já feitas: <span @class(['font-bold tabular-nums', 'text-pos' => $p['realized'] > 0, 'text-neg' => $p['realized'] < 0])>{{ ($p['realized'] > 0 ? '+' : '').Money::format($p['realized']) }}</span></p>
    @endif

    <div>
        <flux:modal.trigger name="confirm-asset-deletion">
            <flux:button size="sm" variant="ghost" class="text-neg">Excluir ativo da carteira</flux:button>
        </flux:modal.trigger>
    </div>

    <x-investment-modals
        :assets="$this->assetOptions"
        :lock-ticker="true"
        :meta="$this->tradeMeta()"
        :editing-trade="$editingTradeId !== null"
        :editing-dividend="$editingDividendId !== null"
        :editing-fixed="$editingFixedId !== null"
        :fi-index="$fiIndex"
        :fixed-side="$fixedSide"
    />

    <flux:modal name="price-form" class="md:w-96">
        <form wire:submit="savePrice" class="space-y-5">
            <div>
                <flux:heading size="lg">Cotação manual</flux:heading>
                <flux:text class="mt-1">Enquanto estiver preenchida, vale no lugar da cotação automática.</flux:text>
            </div>
            <x-money-input model="manualPrice" label="Cotação de {{ $asset->ticker }}{{ $asset->isUsd() ? ' (US$)' : '' }}" :prefix="$asset->isUsd() ? 'US$ ' : 'R$ '" />
            <div class="flex gap-2">
                @if ($asset->manual_price !== null)
                    <flux:button variant="ghost" wire:click="clearPrice" data-test="clear-price-button">Usar automática</flux:button>
                @endif
                <flux:spacer />
                <flux:button variant="primary" type="submit" data-test="save-price-button">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    @foreach ([['confirm-trade-deletion', 'Excluir operação', 'A posição e o preço médio serão recalculados.', 'deleteTrade'], ['confirm-dividend-deletion', 'Excluir provento', 'O provento sai dos totais.', 'deleteDividend'], ['confirm-asset-deletion', 'Excluir ativo', 'Todas as operações e proventos de '.$asset->displayName().' também serão excluídos.', 'deleteAsset']] as [$modal, $title, $text, $action])
        <flux:modal :name="$modal" class="min-w-[22rem]">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ $title }}</flux:heading>
                    <flux:text class="mt-2">{{ $text }} {{ __('This action cannot be undone.') }}</flux:text>
                </div>
                <div class="flex gap-2">
                    <flux:spacer />
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="danger" wire:click="{{ $action }}" data-test="{{ $modal }}-button">{{ __('Delete') }}</flux:button>
                </div>
            </div>
        </flux:modal>
    @endforeach
</section>
