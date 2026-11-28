{{--
  Bloco de esqueleto para áreas que carregam depois (wire:loading,
  componentes #[Lazy]). Use com o mesmo tamanho do conteúdo final:
  <x-skeleton class="h-6 w-32" />  ou  <x-skeleton class="size-28 rounded-full" />
--}}
<div {{ $attributes->class('t-skel') }} aria-hidden="true"></div>
