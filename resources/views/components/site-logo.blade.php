{{-- Logo das páginas públicas, legível nos dois temas. --}}
<a {{ $attributes->class('inline-flex items-center gap-2.5') }}>
    <span class="flex size-8 items-center justify-center rounded-lg bg-brand text-[#17150f]">
        <x-app-logo-icon class="size-5 fill-current" />
    </span>
    <span class="text-[17px] font-extrabold tracking-tight text-ink">Educa<span class="text-brand-ink">Din</span></span>
</a>
