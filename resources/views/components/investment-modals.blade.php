@props([
    'assets' => collect(),
    'lockTicker' => false,
    'editingTrade' => false,
    'editingDividend' => false,
    'editingFixed' => false,
    'fiIndex' => 'cdi',
    'fixedSide' => 'buy',
    'meta' => ['usd' => false, 'fractional' => false, 'crypto' => false, 'price_label' => 'Preço por cota', 'placeholder' => 'PETR4'],
])

@php
    $lockTicker = $lockTicker || $editingTrade;
@endphp

{{-- Formulários de compra/venda, renda fixa e provento (Carteira e tela do ativo). --}}
<flux:modal name="trade-form" class="md:w-[28rem]">
    <form wire:submit="saveTrade" class="space-y-5">
        <flux:heading size="lg">{{ $editingTrade ? 'Editar operação' : 'Nova operação' }}</flux:heading>

        <div class="grid grid-cols-2 gap-3">
            <flux:select wire:model="tradeSide" label="Operação" data-test="trade-side">
                <flux:select.option value="buy">Compra</flux:select.option>
                <flux:select.option value="sell">Venda</flux:select.option>
            </flux:select>
            <flux:select wire:model.live="tradeType" label="Classe" :disabled="$lockTicker" data-test="trade-type">
                @foreach (App\Enums\AssetType::tradable() as $case)
                    <flux:select.option value="{{ $case->value }}">{{ $case->label() }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>

        <div>
            {{-- Ticker com autocompletar: ativos do usuário primeiro, depois a busca da brapi. --}}
            <div
                class="relative"
                x-data="{
                    open: false,
                    active: 0,
                    get options() { return $wire.tickerOptions ?? [] },
                    move(step) {
                        if (! this.options.length) return;
                        this.open = true;
                        this.active = (this.active + step + this.options.length) % this.options.length;
                        this.$nextTick(() => this.$refs.list?.children[this.active + 1]?.scrollIntoView({ block: 'nearest' }));
                    },
                    choose(i) {
                        const option = this.options[i];
                        if (! option) return;
                        this.open = false;
                        $wire.pickTicker(option.symbol);
                    },
                }"
                x-on:click.outside="open = false"
                x-on:change="$wire.lookupTicker()"
                @unless ($lockTicker)
                    x-on:input="open = true; active = 0"
                    x-on:keydown.down.prevent="move(1)"
                    x-on:keydown.up.prevent="move(-1)"
                    x-on:keydown.enter="if (open && options.length) { $event.preventDefault(); choose(active) }"
                    x-on:keydown.escape="if (open) { $event.preventDefault(); $event.stopPropagation(); open = false }"
                @endunless
            >
                <flux:input
                    wire:model.live.debounce.400ms="tradeTicker"
                    label="Ticker"
                    :placeholder="$meta['placeholder']"
                    maxlength="10"
                    :readonly="$lockTicker"
                    autocomplete="off"
                    data-test="trade-ticker"
                />

                @unless ($lockTicker)
                    <div
                        x-show="open && options.length"
                        x-cloak
                        x-transition.opacity.duration.150ms
                        role="listbox"
                        x-ref="list"
                        class="absolute left-0 top-full z-30 mt-1 app-scroll max-h-48 w-full overflow-y-auto overscroll-contain rounded-xl border border-line bg-surface py-1 shadow-lg"
                        data-test="ticker-options"
                    >
                        <template x-for="(option, i) in options" :key="option.symbol">
                            <button
                                type="button"
                                role="option"
                                :aria-selected="i === active"
                                x-on:mouseenter="active = i"
                                x-on:mousedown.prevent="choose(i)"
                                :class="i === active && 'bg-surface-2'"
                                class="flex w-full items-center gap-3 px-3 py-2 text-left"
                            >
                                <span class="w-16 shrink-0 text-sm font-bold text-ink" x-text="option.symbol"></span>
                                <span class="min-w-0 flex-1 truncate text-xs text-muted" x-text="option.name ?? ''"></span>
                            </button>
                        </template>
                    </div>
                @endunless
            </div>
        </div>

        <div class="grid grid-cols-2 items-start gap-3">
            @if ($meta['fractional'])
                <flux:input wire:model="tradeQuantity" label="Quantidade" type="text" inputmode="decimal" placeholder="{{ $meta['crypto'] ? '0,0035' : '1,5' }}" autocomplete="off" data-test="trade-quantity" />
            @else
                <flux:input wire:model="tradeQuantity" label="Quantidade" type="number" min="1" step="1" inputmode="numeric" data-test="trade-quantity" />
            @endif
            <div>
                <x-money-input model="tradePrice" :label="$meta['price_label']" :prefix="$meta['usd'] ? 'US$ ' : 'R$ '" wire:key="price-{{ $meta['usd'] ? 'usd' : 'brl' }}" />
                <p class="mt-1.5 text-xs text-muted">Altere se o valor for diferente</p>
            </div>
        </div>

        <div class="grid grid-cols-2 items-start gap-3">
            <x-money-input model="tradeFees" label="Taxas (opcional)" :prefix="$meta['usd'] ? 'US$ ' : 'R$ '" wire:key="fees-{{ $meta['usd'] ? 'usd' : 'brl' }}" />
            <flux:input wire:model.live.debounce.400ms="tradeDate" label="Data" type="date" required />
        </div>

        @if ($meta['usd'])
            <div data-test="trade-fx">
                <flux:input wire:model.live.debounce.500ms="tradeFx" label="Dólar no dia (R$ por US$)" inputmode="decimal" placeholder="5,7401" autocomplete="off" />
                <p class="mt-1.5 text-xs text-muted">Já vem o dólar do dia; altere se o da sua corretora foi outro</p>
            </div>
        @endif

        <div class="flex gap-2">
            <flux:spacer />
            <flux:modal.close>
                <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
            </flux:modal.close>
            <flux:button variant="primary" type="submit" data-test="save-trade-button">{{ __('Save') }}</flux:button>
        </div>
    </form>
</flux:modal>

<flux:modal name="dividend-form" class="md:w-[26rem]">
    <form wire:submit="saveDividend" class="space-y-5">
        <div>
            <flux:heading size="lg">{{ $editingDividend ? 'Editar provento' : 'Novo provento' }}</flux:heading>
            <flux:text class="mt-1">Valor total recebido, já líquido.</flux:text>
        </div>

        @if ($assets->isEmpty())
            <flux:text>Registre uma compra antes de lançar proventos.</flux:text>
        @else
            <flux:select wire:model="dividendAsset" label="Ativo" placeholder="Escolha o ativo">
                @foreach ($assets as $asset)
                    <flux:select.option value="{{ $asset->id }}">{{ $asset->ticker }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:select wire:model="dividendKind" label="Tipo">
                @foreach (App\Enums\DividendKind::cases() as $case)
                    <flux:select.option value="{{ $case->value }}">{{ $case->label() }}</flux:select.option>
                @endforeach
            </flux:select>

            <div class="grid grid-cols-2 gap-3">
                <x-money-input model="dividendAmount" label="Valor" />
                <flux:input wire:model="dividendDate" label="Data do pagamento" type="date" required />
            </div>
        @endif

        <div class="flex gap-2">
            <flux:spacer />
            <flux:modal.close>
                <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
            </flux:modal.close>
            @if ($assets->isNotEmpty())
                <flux:button variant="primary" type="submit" data-test="save-dividend-button">{{ __('Save') }}</flux:button>
            @endif
        </div>
    </form>
</flux:modal>

{{-- Renda fixa: título novo (com a primeira aplicação) ou edição do título --}}
<flux:modal name="fixed-form" class="md:w-[30rem]">
    <form wire:submit="saveFixed" class="space-y-5">
        <div>
            <flux:heading size="lg">{{ $editingFixed ? 'Editar renda fixa' : 'Nova renda fixa' }}</flux:heading>
            <flux:text class="mt-1">O valor é calculado na curva, pela taxa contratada, em dias úteis.</flux:text>
        </div>

        <flux:input wire:model="fiName" label="Nome ou emissor" placeholder="CDB Banco X" maxlength="120" data-test="fi-name" />

        <div class="grid grid-cols-2 gap-3">
            <flux:select wire:model.live="fiKind" label="Tipo" data-test="fi-kind">
                @foreach (App\Support\FixedIncome::KINDS as $value => $label)
                    <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="fiIndex" label="Indexador" data-test="fi-index">
                @foreach (App\Support\FixedIncome::INDEXES as $value => $label)
                    <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>

        <div class="grid grid-cols-2 items-start gap-3">
            <flux:input wire:model="fiRate" label="{{ $fiIndex === 'cdi' ? 'Taxa (% do CDI)' : 'Taxa (% ao ano)' }}" inputmode="decimal" placeholder="{{ $fiIndex === 'cdi' ? '110' : '6,5' }}" autocomplete="off" data-test="fi-rate" />
            <flux:input wire:model="fiMaturity" label="Vencimento (opcional)" type="date" />
        </div>

        @unless ($editingFixed)
            <div class="grid grid-cols-2 items-start gap-3">
                <x-money-input model="fiAmount" label="Valor aplicado" />
                <flux:input wire:model="fiDate" label="Data da aplicação" type="date" required />
            </div>
        @endunless

        <flux:checkbox wire:model="fiExempt" label="Isento de IR" description="LCI e LCA já vêm marcadas." />

        <div class="flex gap-2">
            <flux:spacer />
            <flux:modal.close>
                <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
            </flux:modal.close>
            <flux:button variant="primary" type="submit" data-test="save-fixed-button">{{ __('Save') }}</flux:button>
        </div>
    </form>
</flux:modal>

{{-- Renda fixa: aplicação a mais ou resgate --}}
<flux:modal name="fixed-trade-form" class="md:w-[26rem]">
    <form wire:submit="saveFixedTrade" class="space-y-5">
        <flux:heading size="lg">{{ $editingTrade ? 'Editar operação' : ($fixedSide === 'sell' ? 'Resgatar' : 'Aplicar mais') }}</flux:heading>

        <flux:select wire:model.live="fixedSide" label="Operação">
            <flux:select.option value="buy">Aplicação</flux:select.option>
            <flux:select.option value="sell">Resgate</flux:select.option>
        </flux:select>

        <div class="grid grid-cols-2 items-start gap-3">
            <div>
                <x-money-input model="fixedAmount" label="Valor" />
                @if ($fixedSide === 'sell')
                    <button type="button" wire:click="fillFullRedemption" class="mt-1.5 text-xs font-semibold text-brand-ink hover:underline" data-test="full-redemption">Resgatar tudo</button>
                @endif
            </div>
            <flux:input wire:model="fixedDate" label="Data" type="date" required />
        </div>

        <div class="flex gap-2">
            <flux:spacer />
            <flux:modal.close>
                <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
            </flux:modal.close>
            <flux:button variant="primary" type="submit" data-test="save-fixed-trade-button">{{ __('Save') }}</flux:button>
        </div>
    </form>
</flux:modal>
