@php
    // Últimos 6 meses para o gráfico de exemplo (o mês atual por último).
    $monthNames = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];
    $months = collect(range(5, 0))->map(fn ($i) => $monthNames[now()->subMonthsNoOverflow($i)->month - 1]);
    $bars = [46, 58, 41, 70, 63, 88];

    $plans = config('educadin.plans');

    $features = [
        [
            'title' => 'Contas e transferências',
            'text' => 'Conta corrente, poupança, conta digital e carteira, cada uma com seu saldo. Transferir entre elas não conta como gasto: só muda o dinheiro de lugar.',
        ],
        [
            'title' => 'Cartões e faturas',
            'text' => 'Cada compra entra na fatura certa pelo dia de fechamento. Você vê o limite disponível e o vencimento, e paga a fatura descontando da conta vinculada.',
        ],
        [
            'title' => 'Parcelados e recorrentes',
            'text' => 'Uma compra em 10x vira dez parcelas, uma em cada fatura. Aluguel, academia e assinaturas entram sozinhos todo mês até você cancelar.',
        ],
        [
            'title' => 'Desempenho do mês',
            'text' => 'Compare com o mês anterior, veja os gastos por categoria e quanto foi para o essencial e quanto foi para o resto.',
        ],
    ];
@endphp
<!DOCTYPE html>
<html lang="pt-BR" data-smooth-scroll @class(['dark' => request()->cookie('educadin_theme') === 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        @include('partials.site-theme')

        <title>{{ config('app.name', 'EducaDin') }} - Seu dia a dia e seus investimentos no mesmo lugar</title>
        <meta name="description" content="Organize contas, cartões e faturas e acompanhe sua carteira de investimentos, em português e em reais.">

        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        @fonts

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>

    <body class="site-page min-h-svh overflow-x-hidden bg-paper font-brand text-ink antialiased">
        <a href="#conteudo" class="sr-only z-[60] rounded-xl bg-surface px-4 py-2 text-sm font-semibold text-ink shadow-lg focus:not-sr-only focus:fixed focus:top-3 focus:left-3">Pular para o conteúdo</a>

        {{-- ============ Cabeçalho ============ --}}
        <header class="sticky top-0 z-50 border-b border-line bg-paper/85 backdrop-blur-md">
            <div class="mx-auto flex h-16 max-w-6xl items-center justify-between gap-3 px-4 sm:px-6">
                <x-site-logo href="{{ route('home') }}" />

                <nav class="hidden items-center gap-7 text-sm font-medium text-muted md:flex">
                    <a href="#recursos" class="transition-colors hover:text-ink">Recursos</a>
                    <a href="#seguranca" class="transition-colors hover:text-ink">Segurança</a>
                    <a href="#planos" class="transition-colors hover:text-ink">Planos</a>
                </nav>

                <div class="flex items-center gap-2">
                    <x-theme-toggle />

                    @auth
                        <a href="{{ route('dashboard') }}" class="site-btn site-btn-primary px-4 py-2">Ir para o painel</a>
                    @else
                        <a href="{{ route('login') }}" class="site-btn px-3 py-2 text-ink hover:bg-surface-2">Entrar</a>
                        @if (Route::has('register'))
                            <a href="{{ route('register') }}" class="site-btn site-btn-primary px-4 py-2 max-sm:!hidden">Criar conta grátis</a>
                        @endif
                    @endauth
                </div>
            </div>
        </header>

        <main id="conteudo" tabindex="-1" class="outline-none">

            {{-- ============ Hero ============ --}}
            <section class="mx-auto grid max-w-6xl items-center gap-12 px-4 pt-12 pb-16 sm:px-6 sm:pt-16 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.05fr)] lg:gap-14 lg:pt-20 lg:pb-24">
                <div class="t-reveal">
                    <p class="text-sm font-semibold text-brand-ink">Controle financeiro pessoal</p>

                    <h1 class="mt-4 text-[2.5rem] font-extrabold leading-[1.05] tracking-tight text-balance sm:text-6xl">
                        Seu dia&nbsp;a&nbsp;dia e seus investimentos no mesmo lugar.
                    </h1>

                    <p class="mt-6 max-w-xl text-base leading-relaxed text-pretty text-muted sm:text-lg">
                        Organize contas, cartões e faturas e acompanhe sua carteira de investimentos.
                    </p>

                    <div class="mt-8 flex flex-col gap-3 sm:flex-row">
                        @auth
                            <a href="{{ route('dashboard') }}" class="site-btn site-btn-primary px-6 py-3">Ir para o painel</a>
                        @else
                            @if (Route::has('register'))
                                <a href="{{ route('register') }}" class="site-btn site-btn-primary px-6 py-3">Criar conta grátis</a>
                            @endif
                            <a href="{{ route('login') }}" class="site-btn site-btn-ghost px-6 py-3">Já tenho conta</a>
                        @endauth
                    </div>

                    <ul class="mt-10 grid gap-3 text-sm text-muted">
                        @foreach (['Grátis para começar, sem cartão de crédito', 'Tudo em português e em reais', 'Sem senha do banco: você lança, você decide'] as $item)
                            <li class="flex items-center gap-3">
                                <flux:icon.check variant="micro" class="size-4 shrink-0 text-pos" />
                                {{ $item }}
                            </li>
                        @endforeach
                    </ul>
                </div>

                {{-- Prévia do produto (exemplo ilustrativo) --}}
                <div class="relative">
                    <div class="t-glow pointer-events-none absolute -inset-10 -z-0 rounded-full bg-[radial-gradient(closest-side,#f2a90033,transparent)] dark:bg-[radial-gradient(closest-side,#f2a90026,transparent)]"></div>

                    <div class="t-reveal relative rounded-3xl border border-line bg-surface p-4 shadow-[0_30px_80px_-40px_rgb(0_0_0/0.35)] sm:p-6" style="--t-delay: 120ms" aria-hidden="true">
                        <div class="flex items-start justify-between gap-4">
                            <div>
                                <p class="text-xs font-medium text-muted">Saldo total</p>
                                <p class="mt-1 text-3xl font-extrabold tracking-tight tabular-nums sm:text-4xl" data-count="12480.50">R$ 12.480,50</p>
                            </div>
                            <span class="rounded-full bg-pos/10 px-2.5 py-1 text-xs font-semibold text-pos tabular-nums">+8,2% no mês</span>
                        </div>

                        <div class="mt-6 grid gap-4 sm:grid-cols-[minmax(0,15rem)_minmax(0,1fr)]">
                            {{-- Cartão desenhado, como no app --}}
                            <div class="relative aspect-[1.586] overflow-hidden rounded-2xl bg-gradient-to-br from-gold-400 to-gold-700 p-4 text-[#17150f]">
                                <div class="pointer-events-none absolute -right-8 -top-8 size-32 rounded-full bg-white/20"></div>
                                <div class="relative flex h-full flex-col justify-between">
                                    <div class="flex items-center justify-between">
                                        <span class="text-[11px] font-bold uppercase tracking-widest">Crédito</span>
                                        <flux:icon.credit-card variant="outline" class="size-5" />
                                    </div>
                                    <div>
                                        <p class="text-[11px] font-medium opacity-75">Fecha 25/11 · vence 05/12</p>
                                        <p class="text-base font-bold">Cartão principal</p>
                                    </div>
                                </div>
                            </div>

                            <div class="flex flex-col justify-between gap-4">
                                <div>
                                    <p class="text-xs font-medium text-muted">Fatura atual</p>
                                    <p class="mt-1 text-xl font-bold text-neg tabular-nums">R$ 1.033,60</p>
                                </div>
                                <div>
                                    <div class="flex justify-between text-xs text-muted tabular-nums">
                                        <span>Limite usado</span>
                                        <span>23%</span>
                                    </div>
                                    <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-surface-2">
                                        <div class="t-progress h-full w-[23%] rounded-full bg-brand"></div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="mt-6 border-t border-line pt-5">
                            <div class="flex items-baseline justify-between">
                                <p class="text-sm font-semibold">Saldo no fim do mês</p>
                                <p class="text-xs text-muted">últimos 6 meses</p>
                            </div>
                            <div class="mt-4 flex h-24 items-end gap-2 sm:gap-3">
                                @foreach ($bars as $i => $height)
                                    <div
                                        @class(['t-bar flex-1 rounded-t-md', 'bg-brand' => $loop->last, 'bg-brand/25' => ! $loop->last])
                                        style="height: {{ $height }}%; --t-delay: {{ 200 + $i * 70 }}ms"
                                    ></div>
                                @endforeach
                            </div>
                            <div class="mt-2 flex gap-2 text-center text-[11px] text-muted sm:gap-3">
                                @foreach ($months as $month)
                                    <span @class(['flex-1', 'font-semibold text-brand-ink' => $loop->last])>{{ $month }}</span>
                                @endforeach
                            </div>
                        </div>
                    </div>

                    <p class="relative mt-3 text-center text-xs text-muted">Exemplo ilustrativo com dados fictícios.</p>
                </div>
            </section>

            {{-- ============ Recursos ============ --}}
            <section id="recursos" class="scroll-mt-20 border-t border-line">
                <div class="mx-auto grid max-w-6xl gap-10 px-4 py-16 sm:px-6 lg:grid-cols-[minmax(0,0.8fr)_minmax(0,1.2fr)] lg:gap-16 lg:py-24">
                    <div class="t-reveal lg:sticky lg:top-28 lg:self-start">
                        <h2 class="text-3xl font-extrabold tracking-tight text-balance sm:text-4xl">Do jeito que o seu dinheiro funciona.</h2>
                        <p class="mt-4 max-w-md leading-relaxed text-pretty text-muted">
                            O EducaDin separa o que é conta, o que é cartão e o que já está comprometido em parcelas, para o saldo de cada mês fazer sentido.
                        </p>
                    </div>

                    <ol class="divide-y divide-line border-y border-line">
                        @foreach ($features as $i => $feature)
                            <li class="t-reveal grid grid-cols-[2.25rem_minmax(0,1fr)] gap-x-3 py-7 sm:grid-cols-[4rem_minmax(0,1fr)] sm:gap-x-6" style="--t-delay: {{ $i * 60 }}ms">
                                <span class="pt-1 text-sm font-bold text-brand-ink tabular-nums">{{ str_pad($i + 1, 2, '0', STR_PAD_LEFT) }}</span>
                                <div>
                                    <h3 class="text-lg font-bold">{{ $feature['title'] }}</h3>
                                    <p class="mt-2 leading-relaxed text-pretty text-muted">{{ $feature['text'] }}</p>
                                </div>
                            </li>
                        @endforeach
                    </ol>
                </div>
            </section>

            {{-- ============ Segurança ============ --}}
            <section id="seguranca" class="scroll-mt-20 border-t border-line">
                <div class="mx-auto max-w-6xl px-4 py-16 sm:px-6 lg:py-20">
                    <div class="t-reveal max-w-2xl">
                        <h2 class="text-3xl font-extrabold tracking-tight text-balance sm:text-4xl">Seus dados ficam com você.</h2>
                        <p class="mt-4 leading-relaxed text-muted">O EducaDin não se conecta ao seu banco. Você decide o que entra.</p>
                    </div>

                    <ul class="mt-10 grid gap-4 md:grid-cols-3">
                        @foreach ([
                            ['icon' => 'pencil-square', 'title' => 'Sem senha do banco', 'text' => 'Contas, cartões e gastos são lançados por você. O EducaDin nunca pede a senha ou o acesso ao seu banco.'],
                            ['icon' => 'shield-check', 'title' => 'Login protegido', 'text' => 'Ative a verificação em duas etapas ou entre com uma chave de acesso (passkey), direto nas configurações.'],
                            ['icon' => 'eye-slash', 'title' => 'Lançamentos só seus', 'text' => 'A administração vê apenas o cadastro e o plano. Saldos, faturas e lançamentos não aparecem para ninguém além de você.'],
                        ] as $i => $item)
                            <li class="t-reveal rounded-2xl border border-line bg-surface p-6 shadow-[var(--site-shadow-card)]" style="--t-delay: {{ $i * 60 }}ms">
                                <flux:icon :icon="$item['icon']" variant="outline" class="size-6 text-ink" />
                                <h3 class="mt-4 text-lg font-bold">{{ $item['title'] }}</h3>
                                <p class="mt-2 text-sm leading-relaxed text-pretty text-muted">{{ $item['text'] }}</p>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </section>

            {{-- ============ Planos ============ --}}
            <section id="planos" class="scroll-mt-20 border-t border-line bg-surface-2/60">
                <div class="mx-auto max-w-6xl px-4 py-16 sm:px-6 lg:py-24">
                    <div class="t-reveal max-w-2xl">
                        <h2 class="text-3xl font-extrabold tracking-tight text-balance sm:text-4xl">Plano Premium</h2>
                        <p class="mt-4 leading-relaxed text-pretty text-muted">Assine o plano e tenha acesso a benefícios exclusivos e sem limitações.</p>
                    </div>

                    <div class="mt-10 grid gap-4 md:grid-cols-2">
                        @foreach (['free' => false, 'premium' => true] as $key => $highlight)
                            @php
                                $plan = $plans[$key];
                            @endphp
                            <div
                                @class([
                                    't-reveal flex flex-col rounded-3xl border p-6 shadow-[var(--site-shadow-card)] sm:p-8',
                                    'border-line bg-surface' => ! $highlight,
                                    'border-brand/50 bg-surface' => $highlight,
                                ])
                                style="--t-delay: {{ $highlight ? 80 : 0 }}ms"
                            >
                                <div class="flex items-center justify-between gap-3">
                                    <h3 class="text-xl font-bold">{{ $plan['name'] }}</h3>
                                    @if ($highlight)
                                        <span class="rounded-full bg-brand px-2.5 py-1 text-xs font-bold text-on-brand">Sem limites</span>
                                    @endif
                                </div>
                                <p class="mt-2 text-sm text-muted">{{ $plan['description'] }}</p>

                                @php
                                    [$later, $now] = collect($plan['features'])->partition(fn ($feature) => str_starts_with($feature, 'Em breve'));
                                @endphp
                                <ul class="mt-6 grid gap-3 text-sm">
                                    @foreach ($now as $feature)
                                        <li class="flex items-start gap-3">
                                            <flux:icon.check variant="micro" class="mt-0.5 size-4 shrink-0 text-pos" />
                                            <span>{{ $feature }}</span>
                                        </li>
                                    @endforeach
                                </ul>

                                @if ($later->isNotEmpty())
                                    <p class="mt-6 text-xs font-semibold uppercase tracking-wider text-muted">Em desenvolvimento</p>
                                    <ul class="mt-3 grid gap-3 text-sm text-muted">
                                        @foreach ($later as $feature)
                                            <li class="flex items-start gap-3">
                                                <flux:icon.clock variant="micro" class="mt-0.5 size-4 shrink-0" />
                                                <span>{{ \Illuminate\Support\Str::ucfirst(trim(\Illuminate\Support\Str::after($feature, ':'))) }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>

            {{-- ============ Chamada final ============ --}}
            @guest
                @if (Route::has('register'))
                    <section class="border-t border-line">
                        <div class="t-reveal mx-auto flex max-w-6xl flex-col items-start justify-between gap-6 px-4 py-14 sm:px-6 md:flex-row md:items-center">
                            <div>
                                <h2 class="text-2xl font-extrabold tracking-tight text-balance sm:text-3xl">Comece pelo que você já tem.</h2>
                                <p class="mt-2 text-muted">Cadastre uma conta, um cartão, e lance os gastos do mês.</p>
                            </div>
                            <a href="{{ route('register') }}" class="site-btn site-btn-primary w-full px-6 py-3 md:w-auto">Criar conta grátis</a>
                        </div>
                    </section>
                @endif
            @endguest
        </main>

        {{-- ============ Rodapé ============ --}}
        <footer class="border-t border-line">
            <div class="mx-auto flex max-w-6xl flex-col items-start justify-between gap-3 px-4 py-8 text-sm text-muted sm:flex-row sm:items-center sm:px-6">
                <span>&copy; {{ date('Y') }} EducaDin</span>
                <nav aria-label="Rodapé" class="flex flex-wrap gap-x-5 gap-y-2">
                    <a href="#recursos" class="transition-colors hover:text-ink">Recursos</a>
                    <a href="#seguranca" class="transition-colors hover:text-ink">Segurança</a>
                    <a href="#planos" class="transition-colors hover:text-ink">Planos</a>
                    @auth
                        <a href="{{ route('dashboard') }}" class="transition-colors hover:text-ink">Painel</a>
                    @else
                        <a href="{{ route('login') }}" class="transition-colors hover:text-ink">Entrar</a>
                    @endauth
                </nav>
            </div>
        </footer>

        @include('partials.site-scripts')
    </body>
</html>
