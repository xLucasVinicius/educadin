@props([
    'target',
    'variant' => 'card',
    'rows' => 5,
])

{{--
  Esqueleto que cobre uma área enquanto o Livewire busca dados novos
  (troca de mês, conta, cartão ou ano). Some sozinho quando termina.
  O elemento pai precisa ter "relative".
--}}
<div
    wire:loading.flex
    wire:target="{{ $target }}"
    aria-hidden="true"
    {{ $attributes->class('absolute inset-0 z-20 flex-col gap-3 overflow-hidden rounded-[inherit] bg-surface p-4') }}
>
    @if ($variant === 'list')
        @for ($i = 0; $i < $rows; $i++)
            <div class="flex items-center gap-4 py-1.5">
                <x-skeleton class="size-10 shrink-0 rounded-full" />
                <div class="flex flex-1 flex-col gap-2">
                    <x-skeleton class="h-3.5 w-2/5" />
                    <x-skeleton class="h-3 w-1/4" />
                </div>
                <x-skeleton class="h-3.5 w-24" />
            </div>
        @endfor
    @else
        <x-skeleton class="h-4 w-1/3" />
        <x-skeleton class="h-7 w-1/2" />
        <x-skeleton class="min-h-16 w-full flex-1" />
    @endif
</div>
