{{-- Alterna entre tema claro e escuro (páginas públicas). --}}
<button
    type="button"
    data-theme-toggle
    aria-pressed="false"
    aria-label="Alternar tema claro e escuro"
    title="Alternar tema"
    {{ $attributes->class('relative inline-flex size-9 shrink-0 items-center justify-center rounded-xl border border-line text-ink transition-colors hover:bg-surface-2') }}
>
    <flux:icon.sun variant="outline" class="t-theme-icon t-theme-sun absolute size-[18px]" />
    <flux:icon.moon variant="outline" class="t-theme-icon t-theme-moon absolute size-[18px]" />
</button>
