<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => request()->cookie('educadin_theme') === 'dark'])>
    <head>
        @include('partials.site-theme')
        @include('partials.head')
    </head>
    <body class="min-h-svh overflow-x-hidden bg-paper font-brand text-ink antialiased">
        <div class="grid min-h-svh lg:grid-cols-[minmax(0,1fr)_minmax(0,30rem)] xl:grid-cols-[minmax(0,1fr)_minmax(0,34rem)]">

            {{-- Formulário --}}
            <div class="flex min-h-svh flex-col px-5 py-4 sm:px-10 sm:py-6">
                <header class="flex items-center justify-between">
                    <x-site-logo href="{{ route('home') }}" />
                    <x-theme-toggle />
                </header>

                <main class="flex flex-1 items-center justify-center py-6 sm:py-10">
                    <div class="t-rise flex w-full max-w-sm flex-col gap-4 sm:gap-6">
                        {{ $slot }}
                    </div>
                </main>

                <footer class="hidden text-xs text-muted sm:block">&copy; {{ date('Y') }} EducaDin</footer>
            </div>

            {{-- Painel lateral (só em telas grandes) --}}
            <aside class="relative hidden overflow-hidden border-l border-line bg-surface-2 lg:flex lg:flex-col lg:justify-between lg:p-12">
                <div class="t-glow pointer-events-none absolute -right-24 -top-24 size-96 rounded-full bg-[radial-gradient(closest-side,#f2a90030,transparent)]"></div>

                <p class="relative text-sm font-semibold text-brand-ink">Controle financeiro pessoal</p>

                <div class="t-rise relative" style="--t-delay: 120ms">
                    <h2 class="text-3xl font-extrabold leading-tight tracking-tight">Cada compra no cartão cai na fatura certa.</h2>
                    <p class="mt-4 leading-relaxed text-muted">Você vê o limite disponível, o fechamento e o vencimento antes de a fatura chegar.</p>

                    <div class="mt-8 rounded-2xl border border-line bg-surface p-5">
                        <div class="flex items-center justify-between">
                            <div>
                                <p class="text-xs font-medium text-muted">Fatura atual</p>
                                <p class="mt-1 text-2xl font-bold text-neg tabular-nums">R$ 1.033,60</p>
                            </div>
                            <span class="rounded-full bg-surface-2 px-2.5 py-1 text-xs font-semibold text-muted">Aberta</span>
                        </div>

                        <ul class="mt-4 divide-y divide-line text-sm">
                            @foreach ([['Mercado', 'Alimentação', '214,90'], ['Geladeira 3/12', 'Moradia', '325,00'], ['Streaming', 'Lazer', '39,90']] as [$name, $category, $value])
                                <li class="flex items-center justify-between py-2.5">
                                    <span>
                                        <span class="block font-medium">{{ $name }}</span>
                                        <span class="block text-xs text-muted">{{ $category }}</span>
                                    </span>
                                    <span class="font-semibold tabular-nums">R$ {{ $value }}</span>
                                </li>
                            @endforeach
                        </ul>

                        <div class="mt-3 flex justify-between border-t border-line pt-3 text-xs text-muted">
                            <span>Fecha 25/11</span>
                            <span>Vence 05/12</span>
                        </div>
                    </div>
                </div>

                <p class="relative text-xs text-muted">Exemplo ilustrativo com dados fictícios.</p>
            </aside>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @include('partials.site-scripts')
        @fluxScripts
    </body>
</html>
