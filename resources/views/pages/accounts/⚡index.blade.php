<?php

use App\Concerns\ManagesTransactions;
use App\Enums\AccountColor;
use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Transfer;
use App\Support\Money;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Accounts')] class extends Component {
    use ManagesTransactions;

    /** Os dados da conta carregam logo depois da página abrir (wire:init), com esqueleto no lugar. */
    public bool $ready = false;

    public function load(): void
    {
        $this->ready = true;
    }

    #[Url(as: 'conta')]
    public ?int $activeId = null;

    public ?int $editingId = null;

    public ?int $deletingId = null;

    public string $name = '';

    public string $type = '';

    public string $color = 'amber';

    public string $initialBalance = '0,00';

    // Transferência entre contas (a conta em destaque é sempre a de origem).
    public string $transferTo = '';

    public string $transferAmount = '0,00';

    public string $transferDate = '';

    public string $transferDescription = '';

    public ?int $deletingTransferId = null;

    /**
     * @return Collection<int, Account>
     */
    #[Computed]
    public function accounts(): Collection
    {
        return Auth::user()->accounts()->withBalance()->orderBy('name')->get();
    }

    /** O item em destaque passa do limite do plano e está bloqueado? */
    #[Computed]
    public function locked(): bool
    {
        return \App\Support\PlanLimits::isLocked(Auth::user(), $this->activeAccount);
    }

    /**
     * @return array<int, int>
     */
    #[Computed]
    public function lockedIds(): array
    {
        return \App\Support\PlanLimits::lockedIds(Auth::user(), 'accounts');
    }

    #[Computed]
    public function activeAccount(): ?Account
    {
        return $this->accounts->firstWhere('id', $this->activeId) ?? $this->accounts->first();
    }

    /**
     * Saldo da conta em destaque no início do mês exibido.
     */
    #[Computed]
    public function openingBalance(): int
    {
        $account = $this->activeAccount;

        if (! $account) {
            return 0;
        }

        $before = $this->monthStart()->toDateString();
        $income = $account->transactions()->where('type', 'income')->where('date', '<', $before)->sum('amount');
        $expense = $account->transactions()->where('type', 'expense')->where('date', '<', $before)->sum('amount');
        $in = $account->transfersIn()->where('date', '<', $before)->sum('amount');
        $out = $account->transfersOut()->where('date', '<', $before)->sum('amount');

        return $account->initial_balance + (int) $income - (int) $expense + (int) $in - (int) $out;
    }

    #[Computed]
    public function deletingTransactionsCount(): int
    {
        return $this->deletingId
            ? $this->countRecordsOf(Auth::user()->accounts()->findOrFail($this->deletingId))
            : 0;
    }

    private function countRecordsOf(Account $account): int
    {
        return $account->transactions()->count()
            + $account->transfersIn()->count()
            + $account->transfersOut()->count();
    }

    /**
     * Transferências do mês exibido em que a conta em destaque participa.
     *
     * @return Collection<int, Transfer>
     */
    #[Computed]
    public function transfers(): Collection
    {
        $account = $this->activeAccount;

        if (! $account) {
            return new Collection;
        }

        $start = $this->monthStart();

        return Transfer::query()
            ->where('user_id', Auth::id())
            ->where(fn ($q) => $q->where('from_account_id', $account->id)->orWhere('to_account_id', $account->id))
            ->whereBetween('date', [$start->toDateString(), $start->endOfMonth()->toDateString()])
            ->with(['fromAccount', 'toAccount'])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();
    }

    public function createTransfer(): void
    {
        abort_unless($this->activeAccount && $this->accounts->count() > 1, 404);

        if (\App\Support\PlanLimits::isLocked(Auth::user(), $this->activeAccount)) {
            Flux::toast(variant: 'danger', text: __('This item is locked by your plan.'));

            return;
        }


        $this->resetValidation();
        $this->reset('transferTo', 'transferDescription');
        $this->transferAmount = '0,00';
        $this->transferDate = now()->toDateString();

        Flux::modal('transfer-form')->show();
    }

    public function saveTransfer(): void
    {
        $account = $this->activeAccount;
        abort_unless($account, 404);

        if (\App\Support\PlanLimits::isLocked(Auth::user(), $account)) {
            Flux::toast(variant: 'danger', text: __('This item is locked by your plan.'));

            return;
        }

        $this->transferAmount = trim($this->transferAmount);
        $this->transferDescription = trim($this->transferDescription);

        $validated = $this->validate([
            'transferTo' => [
                'required',
                Rule::exists('accounts', 'id')->where('user_id', Auth::id()),
                Rule::notIn([(string) $account->id]),
            ],
            'transferAmount' => [
                'bail',
                'required',
                'regex:'.$this->moneyPattern(allowNegative: false),
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($this->parseAmountToCents((string) $value) <= 0) {
                        $fail(__('The :attribute must be greater than zero.', [
                            'attribute' => __('validation.attributes.transferAmount'),
                        ]));
                    }
                },
            ],
            'transferDate' => ['required', 'date_format:Y-m-d'],
            'transferDescription' => ['nullable', 'string', 'max:150'],
        ], [
            'transferTo.not_in' => __('The destination account must be different from the origin account.'),
            'transferAmount.regex' => __('The :attribute must be a valid amount, e.g. 1.234,56.'),
        ]);

        Transfer::create([
            'user_id' => Auth::id(),
            'from_account_id' => $account->id,
            'to_account_id' => (int) $validated['transferTo'],
            'description' => $validated['transferDescription'] !== '' ? $validated['transferDescription'] : null,
            'amount' => $this->parseAmountToCents($validated['transferAmount']),
            'date' => $validated['transferDate'],
        ]);

        // Mostra o mês da transferência para o usuário vê-la na lista.
        $this->month = substr($validated['transferDate'], 0, 7);
        $this->forgetTransactionCaches();

        Flux::modal('transfer-form')->close();
        Flux::toast(variant: 'success', text: __('Transfer created.'));
    }

    private function findOwnTransfer(int $id): Transfer
    {
        $account = $this->activeAccount;
        abort_unless($account, 404);

        return Transfer::query()
            ->where('user_id', Auth::id())
            ->where(fn ($q) => $q->where('from_account_id', $account->id)->orWhere('to_account_id', $account->id))
            ->findOrFail($id);
    }

    public function confirmDeleteTransfer(int $id): void
    {
        $this->deletingTransferId = $this->findOwnTransfer($id)->id;

        Flux::modal('confirm-transfer-deletion')->show();
    }

    public function deleteTransfer(): void
    {
        abort_unless($this->deletingTransferId, 404);

        $this->findOwnTransfer($this->deletingTransferId)->delete();

        $this->deletingTransferId = null;
        $this->forgetTransactionCaches();

        Flux::modal('confirm-transfer-deletion')->close();
        Flux::toast(variant: 'success', text: __('Transfer deleted.'));
    }

    protected function transactionOwner(): ?Model
    {
        return $this->activeAccount;
    }

    protected function allowsIncome(): bool
    {
        return true;
    }

    protected function forgetOwnerCaches(): void
    {
        unset($this->accounts, $this->activeAccount, $this->openingBalance, $this->transfers);
    }

    public function select(int $id): void
    {
        $this->activeId = Auth::user()->accounts()->findOrFail($id)->id;
        $this->forgetTransactionCaches();
    }

    public function selectPrevious(): void
    {
        $this->moveSelection(-1);
    }

    public function selectNext(): void
    {
        $this->moveSelection(1);
    }

    private function moveSelection(int $step): void
    {
        $ids = $this->accounts->pluck('id')->values();
        $position = $ids->search($this->activeAccount?->id);

        if ($position === false || ! $ids->has($position + $step)) {
            return;
        }

        $this->select($ids[$position + $step]);
    }

    public function create(): void
    {
        if (\App\Support\PlanLimits::reached(Auth::user(), 'accounts')) {
            Flux::toast(variant: 'danger', text: __('You reached the Free plan limit of :limit :items. Subscribe to Premium to add more.', ['limit' => \App\Support\PlanLimits::limit(Auth::user(), 'accounts'), 'items' => __('accounts')]));

            return;
        }

        $this->resetValidation();
        $this->reset('editingId', 'name', 'type');
        $this->color = 'amber';
        $this->initialBalance = '0,00';

        Flux::modal('account-form')->show();
    }

    public function edit(int $id): void
    {
        $account = Auth::user()->accounts()->findOrFail($id);

        if (\App\Support\PlanLimits::isLocked(Auth::user(), $account)) {
            Flux::toast(variant: 'danger', text: __('This item is locked by your plan.'));

            return;
        }


        $this->resetValidation();
        $this->editingId = $account->id;
        $this->name = $account->name;
        $this->type = $account->type->value;
        $this->color = $account->color->value;
        $this->initialBalance = number_format($account->initial_balance / 100, 2, ',', '.');

        Flux::modal('account-form')->show();
    }

    public function save(): void
    {
        if (! $this->editingId) {
        if (\App\Support\PlanLimits::reached(Auth::user(), 'accounts')) {
            Flux::toast(variant: 'danger', text: __('You reached the Free plan limit of :limit :items. Subscribe to Premium to add more.', ['limit' => \App\Support\PlanLimits::limit(Auth::user(), 'accounts'), 'items' => __('accounts')]));

            return;
        }

        } else {
        if (\App\Support\PlanLimits::isLocked(Auth::user(), Auth::user()->accounts()->findOrFail($this->editingId))) {
            Flux::toast(variant: 'danger', text: __('This item is locked by your plan.'));

            return;
        }

        }

        $this->name = trim($this->name);
        $this->initialBalance = trim($this->initialBalance);

        $validated = $this->validate([
            'name' => [
                'required', 'string', 'max:100',
                Rule::unique('accounts', 'name')
                    ->where('user_id', Auth::id())
                    ->ignore($this->editingId),
            ],
            'type' => ['required', Rule::enum(AccountType::class)],
            'color' => ['required', Rule::enum(AccountColor::class)],
            'initialBalance' => [
                'required',
                'regex:'.$this->moneyPattern(),
            ],
        ], [
            'initialBalance.regex' => __('The :attribute must be a valid amount, e.g. 1.234,56.'),
        ]);

        $data = [
            'name' => $validated['name'],
            'type' => $validated['type'],
            'color' => $validated['color'],
            'initial_balance' => $this->parseAmountToCents($validated['initialBalance']),
        ];

        if ($this->editingId) {
            $account = Auth::user()->accounts()->findOrFail($this->editingId);
            Gate::authorize('update', $account);
            $account->update($data);
            $message = __('Account updated.');
        } else {
            $account = Auth::user()->accounts()->create($data);
            $this->activeId = $account->id;
            $message = __('Account created.');
        }

        $this->forgetTransactionCaches();
        Flux::modal('account-form')->close();
        Flux::toast(variant: 'success', text: $message);
    }

    public function confirmDelete(int $id): void
    {
        $account = Auth::user()->accounts()->findOrFail($id);

        $this->deletingId = $account->id;
        unset($this->deletingTransactionsCount);

        Flux::modal('confirm-account-deletion')->show();
    }

    public function delete(): void
    {
        $account = Auth::user()->accounts()->findOrFail($this->deletingId);
        Gate::authorize('delete', $account);

        if ($account->cards()->exists()) {
            $this->deletingId = null;
            Flux::modal('confirm-account-deletion')->close();
            Flux::toast(variant: 'danger', text: __('This account has linked cards and cannot be deleted.'));

            return;
        }

        $account->delete();

        $this->deletingId = null;
        $this->activeId = null;
        $this->forgetTransactionCaches();
        Flux::modal('confirm-account-deletion')->close();
        Flux::toast(variant: 'success', text: __('Account deleted.'));
    }
}; ?>

<section class="flex w-full flex-col lg:h-[calc(100dvh-4rem)]" wire:init="load">
    <div class="mb-4 flex shrink-0 items-center justify-between gap-4">
        <div>
            <h1 class="text-2xl font-extrabold tracking-tight text-ink sm:text-[28px]">{{ __('Accounts') }}</h1>
            <p class="mt-1 text-sm text-muted">{{ __('Manage the places where your money lives.') }}</p>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="create" data-test="new-account-button">
            {{ __('New account') }}
        </flux:button>
    </div>

    @if ($this->accounts->isEmpty())
        <div class="flex flex-col items-center gap-3 rounded-xl border border-dashed border-line px-6 py-16 text-center">
            <flux:icon.building-library class="size-10 text-muted" />
            <flux:heading>{{ __('You have no accounts yet.') }}</flux:heading>
            <flux:text>{{ __('Create your first account to start organizing your money.') }}</flux:text>
            <flux:button variant="primary" icon="plus" wire:click="create">{{ __('New account') }}</flux:button>
        </div>
    @else
        @php
            $account = $this->activeAccount;
            $ids = $this->accounts->pluck('id')->values();
            $position = $ids->search($account->id);
            $balance = $account->currentBalance();
            $totals = $this->monthTotals;
            $net = $totals['income'] - $totals['expense'];
            $opening = $this->openingBalance;
            $percent = $opening !== 0 ? round($net / abs($opening) * 100, 1) : null;
        @endphp

        <x-switcher
            :items="$this->accounts->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'dot' => $a->color->solid(), 'locked' => in_array($a->id, $this->lockedIds, true)])->all()"
            :active-id="$account->id"
        />

        @if (! $ready)
            {{-- Esqueleto da conta e dos lançamentos enquanto os dados chegam --}}
            <div class="mt-4 flex shrink-0 items-center gap-2 sm:gap-4" data-test="accounts-skeleton">
                <div class="size-10 shrink-0"></div>
                <div class="grid min-w-0 flex-1 items-center gap-6 rounded-2xl border border-line bg-surface p-4 sm:p-5 lg:grid-cols-[19rem_1fr] lg:gap-8">
                    <x-skeleton class="aspect-[1.586] w-full max-w-[19rem] rounded-2xl" />
                    <div class="flex min-w-0 flex-col gap-3">
                        <x-skeleton class="h-8 w-1/2" />
                        <x-skeleton class="h-5 w-24" />
                        <x-skeleton class="mt-3 h-3.5 w-28" />
                        <x-skeleton class="h-9 w-56" />
                        <div class="mt-3 grid grid-cols-1 gap-3 border-t border-line pt-4 sm:grid-cols-3">
                            @for ($i = 0; $i < 3; $i++)
                                <div class="flex flex-col gap-2">
                                    <x-skeleton class="h-3.5 w-3/4" />
                                    <x-skeleton class="h-6 w-2/3" />
                                </div>
                            @endfor
                        </div>
                    </div>
                </div>
                <div class="size-10 shrink-0"></div>
            </div>

            <div class="mt-6 flex min-h-0 flex-1 flex-col gap-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <x-skeleton class="h-6 w-36" />
                    <div class="flex gap-2">
                        <x-skeleton class="h-8 w-44" />
                        <x-skeleton class="h-8 w-28" />
                        <x-skeleton class="h-8 w-36" />
                    </div>
                </div>
                <div class="flex min-h-0 flex-1 flex-col gap-1 overflow-hidden rounded-xl border border-line bg-surface p-4">
                    @for ($i = 0; $i < 6; $i++)
                        <div class="flex items-center gap-4 py-2">
                            <x-skeleton class="size-10 shrink-0 rounded-full" />
                            <div class="flex flex-1 flex-col gap-2">
                                <x-skeleton class="h-3.5 w-2/5" />
                                <x-skeleton class="h-3 w-1/4" />
                            </div>
                            <x-skeleton class="h-3.5 w-24" />
                        </div>
                    @endfor
                </div>
            </div>
        @else

        <div class="mt-4 flex shrink-0 items-center gap-2 sm:gap-4">
            <flux:button
                variant="ghost"
                icon="chevron-left"
                wire:click="selectPrevious"
                :disabled="$position === 0"
                :aria-label="__('Previous')"
            />

            <div
                wire:key="account-hero-{{ $account->id }}"
                wire:transition
                class="t-fade relative grid min-w-0 flex-1 items-center gap-6 overflow-hidden rounded-2xl border border-line bg-surface p-4 sm:p-5 lg:grid-cols-[19rem_1fr] lg:gap-8"
            >
                @if ($this->locked)
                    <x-plan-lock :delete-id="$account->id" />
                @endif

                <x-skeleton-overlay target="select,selectPrevious,selectNext" />

                {{-- Conta desenhada, no mesmo estilo do cartão --}}
                <div class="relative aspect-[1.586] w-full max-w-[19rem] overflow-hidden rounded-2xl bg-gradient-to-br p-5 text-white shadow-xl {{ $account->color->gradient() }}">
                    <div class="pointer-events-none absolute -right-10 -top-10 size-44 rounded-full bg-white/10"></div>
                    <div class="pointer-events-none absolute -bottom-16 -left-8 size-48 rounded-full bg-black/10"></div>

                    <div class="relative flex h-full flex-col justify-between">
                        <div class="flex items-center justify-between gap-3">
                            <span class="truncate text-xl font-semibold">{{ $account->name }}</span>
                            <flux:icon.building-library class="size-7 shrink-0 opacity-90" />
                        </div>

                        <span class="text-sm font-medium uppercase tracking-widest opacity-90">{{ $account->type->label() }}</span>
                    </div>
                </div>

                {{-- Informações --}}
                <div class="min-w-0">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <h2 class="break-words text-2xl font-extrabold tracking-tight text-ink sm:text-3xl">{{ $account->name }}</h2>
                            <flux:badge size="sm" color="zinc" class="mt-2">{{ $account->type->label() }}</flux:badge>
                        </div>

                        <flux:dropdown align="end">
                            <flux:button variant="ghost" size="sm" icon="ellipsis-horizontal" inset="top bottom" />

                            <flux:menu>
                                <flux:menu.item icon="pencil-square" wire:click="edit({{ $account->id }})">
                                    {{ __('Edit') }}
                                </flux:menu.item>
                                <flux:menu.item icon="trash" variant="danger" wire:click="confirmDelete({{ $account->id }})">
                                    {{ __('Delete') }}
                                </flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    </div>

                    <div class="mt-4 text-sm text-muted">{{ __('Current balance') }}</div>
                    <div @class(['break-words text-2xl font-extrabold tracking-tight tabular-nums sm:text-3xl', 'text-ink' => $balance >= 0, 'text-neg' => $balance < 0]) data-countup="{{ $balance }}">
                        {{ Money::format($balance) }}
                    </div>

                    <div class="mt-4 grid grid-cols-1 gap-3 border-t border-line pt-4 sm:grid-cols-3 sm:gap-4">
                        <div class="min-w-0">
                            <div class="text-sm text-muted">{{ __('Income in the month') }}</div>
                            <div class="mt-1 break-words text-lg font-bold tabular-nums text-pos sm:text-xl" data-countup="{{ $totals['income'] }}">{{ Money::format($totals['income']) }}</div>
                        </div>
                        <div class="min-w-0">
                            <div class="text-sm text-muted">{{ __('Expenses in the month') }}</div>
                            <div class="mt-1 break-words text-lg font-bold tabular-nums text-neg sm:text-xl" data-countup="{{ $totals['expense'] }}">{{ Money::format($totals['expense']) }}</div>
                        </div>
                        <div class="min-w-0">
                            <div class="text-sm text-muted">{{ __('Result of the month') }}</div>
                            <div @class(['mt-1 break-words text-lg font-bold tabular-nums sm:text-xl', 'text-pos' => $net > 0, 'text-neg' => $net < 0, 'text-ink' => $net === 0]) data-countup="{{ $net }}" data-countup-plus>
                                {{ $net > 0 ? '+' : '' }}{{ Money::format($net) }}
                            </div>
                            @if ($percent !== null)
                                <div class="text-xs text-muted">
                                    <span data-countup="{{ $percent }}" data-countup-format="percent1" @if ($percent > 0) data-countup-plus @endif>{{ $percent > 0 ? '+' : '' }}{{ number_format($percent, 1, ',', '.') }}%</span> {{ __('over the opening balance') }}
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            <flux:button
                variant="ghost"
                icon="chevron-right"
                wire:click="selectNext"
                :disabled="$position === $ids->count() - 1"
                :aria-label="__('Next')"
            />
        </div>

        @unless ($this->locked)
        <x-transactions-panel
            :transactions="$this->transactions"
            :month-label="$this->monthLabel"
            :transfers="$this->transfers"
            :account-id="$account->id"
            :can-transfer="$this->accounts->count() > 1"
            :recurring-count="$this->recurringTransactions->count()"
        />
        @endunless
        @endif
    @endif

    <x-transaction-modals
        :allow-income="true"
        :categories="$this->categoryOptions"
        :editing="(bool) $editingTransactionId"
        :recurring="$this->recurringTransactions"
        :cancelling-recurring="$this->cancellingRecurring"
        :editing-recurring="$this->editingRecurring"
    />

    @if ($this->activeAccount)
        <flux:modal name="transfer-form" class="md:w-[28rem]">
            <form wire:submit="saveTransfer" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('New transfer') }}</flux:heading>
                    <flux:text class="mt-1">{{ __('From :account', ['account' => $this->activeAccount->name]) }}</flux:text>
                </div>

                <flux:select wire:model="transferTo" :label="__('Destination account')" :placeholder="__('Select an account')">
                    @foreach ($this->accounts->where('id', '!=', $this->activeAccount->id) as $other)
                        <flux:select.option value="{{ $other->id }}">{{ $other->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <x-money-input model="transferAmount" :label="__('Amount')" />

                <flux:input wire:model="transferDate" :label="__('Date')" type="date" required />

                <flux:input wire:model="transferDescription" :label="__('Description (optional)')" type="text" />

                <div class="flex gap-2">
                    <flux:spacer />
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" type="submit" data-test="save-transfer-button">{{ __('Transfer') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif

    <flux:modal name="confirm-transfer-deletion" class="min-w-[22rem]">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Delete transfer') }}</flux:heading>
                <flux:text class="mt-2">
                    {{ __('Are you sure you want to delete this transfer? The balance of both accounts will be adjusted.') }}
                    {{ __('This action cannot be undone.') }}
                </flux:text>
            </div>

            <div class="flex gap-2">
                <flux:spacer />
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" wire:click="deleteTransfer" data-test="confirm-delete-transfer-button">
                    {{ __('Delete') }}
                </flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal name="account-form" class="md:w-96">
        <form wire:submit="save" class="space-y-6">
            <flux:heading size="lg">{{ $editingId ? __('Edit account') : __('New account') }}</flux:heading>

            <flux:input wire:model="name" :label="__('Account name')" type="text" required autofocus />

            <flux:select wire:model="type" :label="__('Account type')" :placeholder="__('Select a type')">
                @foreach (App\Enums\AccountType::cases() as $case)
                    <flux:select.option value="{{ $case->value }}">{{ $case->label() }}</flux:select.option>
                @endforeach
            </flux:select>

            <div>
                <flux:label>{{ __('Color') }}</flux:label>
                <div class="mt-2 flex flex-wrap gap-3">
                    @foreach (App\Enums\AccountColor::cases() as $option)
                        <button
                            type="button"
                            wire:click="$set('color', '{{ $option->value }}')"
                            title="{{ $option->label() }}"
                            aria-label="{{ $option->label() }}"
                            @class([
                                'size-8 rounded-full ring-offset-2 ring-offset-white transition dark:ring-offset-zinc-800',
                                $option->solid(),
                                'ring-2 ring-zinc-900 dark:ring-white' => $color === $option->value,
                                'opacity-70 hover:opacity-100' => $color !== $option->value,
                            ])
                        ></button>
                    @endforeach
                </div>
                <flux:error name="color" />
            </div>

            <x-money-input
                model="initialBalance"
                :allow-negative="true"
                :label="__('Initial balance')"
                :description="__('Negative values are allowed, e.g. -50,00.')"
            />

            <div class="flex gap-2">
                <flux:spacer />
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" type="submit" data-test="save-account-button">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="confirm-account-deletion" class="min-w-[22rem]">
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Delete account') }}</flux:heading>
                <flux:text class="mt-2">
                    {{ __('Are you sure you want to delete this account?') }}
                    @if ($this->deletingTransactionsCount > 0)
                        {{ trans_choice('{1} :count transaction of this account will also be deleted.|[2,*] :count transactions of this account will also be deleted.', $this->deletingTransactionsCount) }}
                    @endif
                    {{ __('This action cannot be undone.') }}
                </flux:text>
            </div>

            <div class="flex gap-2">
                <flux:spacer />
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button variant="danger" wire:click="delete" data-test="confirm-delete-account-button">
                    {{ __('Delete') }}
                </flux:button>
            </div>
        </div>
    </flux:modal>
</section>
