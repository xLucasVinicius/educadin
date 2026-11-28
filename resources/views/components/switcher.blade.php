@props(['items', 'activeId'])

{{-- Faixa com todos os itens (contas ou cartões) para trocar de um para outro. --}}
<div class="flex shrink-0 flex-wrap items-center gap-2">
    @foreach ($items as $item)
        <button
            type="button"
            wire:key="chip-{{ $item['id'] }}"
            wire:click="select({{ $item['id'] }})"
            @class([
                'inline-flex items-center gap-2 rounded-full border px-3 py-1.5 text-sm font-medium transition-colors active:scale-[0.98]',
                'border-line bg-surface font-semibold text-brand-logo shadow-sm' => $item['id'] === $activeId && empty($item['locked']),
                'border-red-700/70 bg-red-950/40 text-red-200' => $item['id'] === $activeId && ! empty($item['locked']),
                'border-line text-ink hover:bg-surface-2' => $item['id'] !== $activeId && empty($item['locked']),
                'border-red-950 text-muted opacity-70 hover:border-red-800' => $item['id'] !== $activeId && ! empty($item['locked']),
            ])
        >
            @if (! empty($item['locked']))
                <flux:icon.lock-closed class="size-3.5 text-red-400" />
            @else
                <span class="size-2.5 rounded-full {{ $item['dot'] }}"></span>
            @endif
            {{ $item['name'] }}
        </button>
    @endforeach
</div>
