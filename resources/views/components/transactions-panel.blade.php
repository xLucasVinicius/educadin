@props(['transactions', 'monthLabel', 'period' => null, 'payments' => null, 'transfers' => null, 'accountId' => null, 'canTransfer' => false, 'recurringCount' => 0])

@php
    // Pagamentos de fatura aparecem junto dos lançamentos do cartão, em ordem de data.
    $rows = collect($transactions)
        ->map(fn ($t) => ['kind' => 'transaction', 'model' => $t, 'date' => $t->date->toDateString(), 'id' => $t->id])
        ->concat(collect($payments ?? [])->map(fn ($p) => ['kind' => 'payment', 'model' => $p, 'date' => $p->paid_at->toDateString(), 'id' => $p->id]))
        ->concat(collect($transfers ?? [])->map(fn ($t) => ['kind' => 'transfer', 'model' => $t, 'date' => $t->date->toDateString(), 'id' => $t->id]))
        ->sort(fn ($a, $b) => [$b['date'], $b['kind'] === 'payment' ? 1 : 0, $b['id']] <=> [$a['date'], $a['kind'] === 'payment' ? 1 : 0, $a['id']])
        ->values();
@endphp

{{-- Lista de lançamentos do mês para a conta ou o cartão em destaque. --}}
<section class="mt-6 flex min-h-0 flex-1 flex-col">
    <div class="mb-3 flex shrink-0 flex-wrap items-center justify-between gap-3">
        <div class="flex items-baseline gap-3">
            <flux:heading size="lg">{{ $period ? __('Invoice transactions') : __('Transactions') }}</flux:heading>
            @if ($period)
                <span class="text-xs text-muted">{{ $period }}</span>
            @endif
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <div class="flex items-center rounded-lg border border-line">
                <flux:button variant="ghost" size="sm" icon="chevron-left" wire:click="previousMonth" :aria-label="__('Previous month')" />
                <span class="min-w-36 px-1 text-center text-sm font-medium">{{ $monthLabel }}</span>
                <flux:button variant="ghost" size="sm" icon="chevron-right" wire:click="nextMonth" :aria-label="__('Next month')" />
            </div>

            <flux:modal.trigger name="recurring-list">
                <flux:button variant="filled" size="sm" icon="arrow-path" class="t-icon-spin" data-test="recurring-button">
                    {{ __('Recurring') }}@if ($recurringCount > 0) ({{ $recurringCount }})@endif
                </flux:button>
            </flux:modal.trigger>

            @if ($canTransfer)
                <flux:button variant="filled" size="sm" icon="arrows-right-left" class="t-icon-swap" wire:click="createTransfer" data-test="new-transfer-button">
                    {{ __('Transfer') }}
                </flux:button>
            @endif

            <flux:button variant="primary" size="sm" icon="plus" wire:click="createTransaction" data-test="new-transaction-button">
                {{ __('New transaction') }}
            </flux:button>
        </div>
    </div>

    {{-- Lista com esqueleto por cima enquanto troca de mês, conta ou cartão --}}
    <div class="relative flex min-h-0 flex-1 flex-col rounded-xl">
    <x-skeleton-overlay target="previousMonth,nextMonth,select,selectPrevious,selectNext" variant="list" class="border border-line" />

    @if ($rows->isEmpty())
        <div class="rounded-xl border border-dashed border-line px-6 py-12 text-center">
            <flux:text>{{ __('No transactions in this month.') }}</flux:text>
        </div>
    @else
        <div class="min-h-0 flex-1 divide-y divide-line overflow-y-auto rounded-xl border border-line bg-surface">
            @foreach ($rows as $row)
                @if ($row['kind'] === 'payment')
                    <div wire:key="payment-{{ $row['id'] }}" class="app-row flex items-center gap-4 px-4 py-3">
                        <div class="flex size-10 shrink-0 items-center justify-center rounded-full bg-pos/15 text-pos">
                            <flux:icon.banknotes class="size-5" />
                        </div>

                        <div class="min-w-0 flex-1">
                            <div class="truncate font-semibold text-ink">{{ __('Invoice payment') }}</div>
                            <div class="text-sm text-muted">
                                {{ $row['model']->paid_at->format('d/m/Y') }} · {{ __('Credit card bill') }}
                            </div>
                        </div>

                        <div class="whitespace-nowrap font-semibold tabular-nums text-pos" data-countup="{{ $row['model']->amount }}" data-countup-prefix="+ ">
                            + {{ \App\Support\Money::format($row['model']->amount) }}
                        </div>

                        <flux:dropdown align="end">
                            <flux:button variant="ghost" size="sm" icon="ellipsis-horizontal" inset="top bottom" />

                            <flux:menu>
                                <flux:menu.item icon="arrow-uturn-left" variant="danger" wire:click="undoInvoicePayment({{ $row['id'] }})" data-test="undo-invoice-button">
                                    {{ __('Undo payment') }}
                                </flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    </div>
                    @continue
                @endif

                @if ($row['kind'] === 'transfer')
                    @php
                        $transfer = $row['model'];
                        $outgoing = $transfer->from_account_id === $accountId;
                    @endphp
                    <div wire:key="transfer-{{ $row['id'] }}" class="app-row flex items-center gap-4 px-4 py-3">
                        <div @class([
                            'flex size-10 shrink-0 items-center justify-center rounded-full',
                            'bg-neg/15 text-neg' => $outgoing,
                            'bg-pos/15 text-pos' => ! $outgoing,
                        ])>
                            <flux:icon.arrows-right-left class="size-5" />
                        </div>

                        <div class="min-w-0 flex-1">
                            <div class="truncate font-semibold text-ink">
                                {{ $outgoing
                                    ? __('Transfer to :account', ['account' => $transfer->toAccount->name])
                                    : __('Transfer from :account', ['account' => $transfer->fromAccount->name]) }}
                            </div>
                            <div class="truncate text-sm text-muted">
                                {{ $transfer->date->format('d/m/Y') }} · {{ __('Transfer') }}@if ($transfer->description) · {{ $transfer->description }}@endif
                            </div>
                        </div>

                        <div @class(['whitespace-nowrap font-semibold tabular-nums', 'text-neg' => $outgoing, 'text-pos' => ! $outgoing]) data-countup="{{ $transfer->amount }}" data-countup-prefix="{{ $outgoing ? '- ' : '+ ' }}">
                            {{ $outgoing ? '-' : '+' }} {{ \App\Support\Money::format($transfer->amount) }}
                        </div>

                        <flux:dropdown align="end">
                            <flux:button variant="ghost" size="sm" icon="ellipsis-horizontal" inset="top bottom" />

                            <flux:menu>
                                <flux:menu.item icon="trash" variant="danger" wire:click="confirmDeleteTransfer({{ $row['id'] }})">
                                    {{ __('Delete') }}
                                </flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    </div>
                    @continue
                @endif

                @php
                    $transaction = $row['model'];
                @endphp

                <div wire:key="transaction-{{ $transaction->id }}" class="app-row flex items-center gap-4 px-4 py-3">
                    <div @class([
                        'flex size-10 shrink-0 items-center justify-center rounded-full',
                        'bg-pos/15 text-pos' => $transaction->isIncome(),
                        'bg-neg/15 text-neg' => ! $transaction->isIncome(),
                    ])>
                        @if ($transaction->isIncome())
                            <flux:icon.arrow-down-left class="size-5" />
                        @else
                            <flux:icon.arrow-up-right class="size-5" />
                        @endif
                    </div>

                    <div class="min-w-0 flex-1">
                        <div class="flex items-center gap-2">
                            <span class="truncate font-semibold text-ink">{{ $transaction->description }}</span>
                            @if ($transaction->isRecurring())
                                <flux:icon.arrow-path class="size-4 shrink-0 text-muted" :title="__('Recurring')" />
                            @endif
                            @if ($transaction->isInstallment())
                                <span class="shrink-0 rounded bg-surface-2 px-1.5 py-0.5 text-xs text-muted">{{ $transaction->installment_number }}/{{ $transaction->installment_total }}</span>
                            @endif
                        </div>
                        <div class="text-sm text-muted">
                            {{ $transaction->date->format('d/m/Y') }} · {{ $transaction->category->label() }}
                        </div>
                    </div>

                    <div @class([
                        'whitespace-nowrap font-semibold tabular-nums',
                        'text-pos' => $transaction->isIncome(),
                        'text-neg' => ! $transaction->isIncome(),
                    ]) data-countup="{{ $transaction->amount }}" data-countup-prefix="{{ $transaction->isIncome() ? '+ ' : '- ' }}">
                        {{ $transaction->isIncome() ? '+' : '-' }} {{ \App\Support\Money::format($transaction->amount) }}
                    </div>

                    <flux:dropdown align="end">
                        <flux:button variant="ghost" size="sm" icon="ellipsis-horizontal" inset="top bottom" />

                        <flux:menu>
                            <flux:menu.item icon="pencil-square" wire:click="editTransaction({{ $transaction->id }})">
                                {{ __('Edit') }}
                            </flux:menu.item>
                            <flux:menu.item icon="trash" variant="danger" wire:click="confirmDeleteTransaction({{ $transaction->id }})">
                                {{ __('Delete') }}
                            </flux:menu.item>
                        </flux:menu>
                    </flux:dropdown>
                </div>
            @endforeach
        </div>
    @endif
    </div>
</section>
