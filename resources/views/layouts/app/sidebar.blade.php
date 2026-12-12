@php
    // Páginas já no design novo: aceitam tema claro e escuro.
    // As outras continuam só no escuro até serem redesenhadas.
    $themeable = request()->routeIs('dashboard', 'accounts.*', 'cards.*', 'performance.*', 'investments.*', 'plans.*', 'profile.*', 'security.*', 'admin.*');

    $navItems = [
        ['route' => 'dashboard', 'match' => 'dashboard', 'icon' => 'home', 'label' => __('Dashboard'), 'test' => null],
        ['route' => 'accounts.index', 'match' => 'accounts.*', 'icon' => 'building-library', 'label' => __('Accounts'), 'test' => null],
        ['route' => 'cards.index', 'match' => 'cards.*', 'icon' => 'credit-card', 'label' => __('Cards'), 'test' => null],
        ['route' => 'investments.index', 'match' => 'investments.*', 'icon' => 'chart-pie', 'label' => 'Investimentos', 'test' => 'investments-link', 'premium' => true],
        ['route' => 'performance.index', 'match' => 'performance.*', 'icon' => 'chart-bar', 'label' => __('Performance'), 'test' => 'performance-link'],
        ['route' => 'plans.index', 'match' => 'plans.*', 'icon' => 'banknotes', 'label' => __('Plans'), 'test' => 'plans-link'],
    ];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ! $themeable || request()->cookie('educadin_theme') !== 'light'])>
    <head>
        @if ($themeable)
            @include('partials.site-theme')
        @endif
        @include('partials.head')
    </head>
    <body
        @class(['app-ui min-h-screen font-brand antialiased', 'bg-paper text-ink' => $themeable, 'bg-zinc-900' => ! $themeable])
        @if (! $themeable) data-force-dark @endif
    >
        <flux:sidebar sticky collapsible="mobile" class="border-e border-line bg-paper">
            <flux:sidebar.header>
                <a href="{{ route('dashboard') }}" wire:navigate class="flex items-center gap-2.5 rounded-lg px-2 py-1">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-brand text-[#17150f]">
                        <x-app-logo-icon class="size-5 fill-current" />
                    </span>
                    <span class="text-[17px] font-extrabold tracking-tight text-ink">Educa<span class="text-brand-logo">Din</span></span>
                </a>
                <flux:spacer />
                @if ($themeable)
                    <x-theme-toggle class="max-lg:hidden" />
                @endif
                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

            <nav class="flex flex-col gap-1" aria-label="{{ __('Menu') }}">
                @foreach ($navItems as $item)
                    <a
                        href="{{ route($item['route']) }}"
                        wire:navigate
                        class="app-nav"
                        @if (request()->routeIs($item['match'])) data-current aria-current="page" @endif
                        @if ($item['test']) data-test="{{ $item['test'] }}" @endif
                    >
                        {{ $item['label'] }}
                        @if (($item['premium'] ?? false) && ! App\Support\PlanLimits::hasInvestments(auth()->user()))
                            {{-- Recurso do Premium: cadeado pequeno no Gratuito. --}}
                            <flux:icon.lock-closed variant="micro" class="ms-auto size-3.5 text-muted" aria-label="Premium" data-test="investments-lock" />
                        @endif
                    </a>
                @endforeach
            </nav>

            <flux:spacer />

            @if (auth()->user()->isAdmin())
                <nav class="flex flex-col gap-1" aria-label="{{ __('Admin') }}">
                    <a
                        href="{{ route('admin.index') }}"
                        wire:navigate
                        class="app-nav"
                        @if (request()->routeIs('admin.*')) data-current aria-current="page" @endif
                        data-test="admin-link"
                    >
                        {{ __('Admin') }}
                    </a>
                </nav>
            @endif

            <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" />
        </flux:sidebar>

        <!-- Mobile User Menu -->
        <flux:header class="sticky top-0 z-30 border-b border-line bg-paper lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <a href="{{ route('dashboard') }}" wire:navigate class="ms-1 text-base font-extrabold tracking-tight text-ink">
                Educa<span class="text-brand-logo">Din</span>
            </a>

            <flux:spacer />

            @if ($themeable)
                <x-theme-toggle class="me-1" />
            @endif

            <flux:dropdown position="top" align="end">
                <flux:profile
                    :initials="auth()->user()->initials()"
                    :avatar="auth()->user()->avatarUrl()"
                    icon-trailing="chevron-down"
                />

                <flux:menu>
                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                <flux:avatar
                                    :name="auth()->user()->name"
                                    :initials="auth()->user()->initials()"
                                    :src="auth()->user()->avatarUrl()"
                                    color="auto"
                                />

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                                    <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                                </div>
                            </div>
                        </div>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <flux:menu.radio.group>
                        <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                            {{ __('Settings') }}
                        </flux:menu.item>
                    </flux:menu.radio.group>

                    <x-linked-accounts-menu />
                </flux:menu>
            </flux:dropdown>
        </flux:header>

        {{ $slot }}

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @include('partials.site-scripts')
        @fluxScripts
    </body>
</html>
