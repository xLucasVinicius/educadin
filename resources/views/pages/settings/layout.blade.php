<div class="flex items-start max-md:flex-col">
    <div class="me-10 w-full pb-4 md:w-[220px]">
        <nav class="flex flex-col gap-1" aria-label="{{ __('Settings') }}">
            <a href="{{ route('profile.edit') }}" wire:navigate class="app-nav" @if (request()->routeIs('profile.edit')) data-current aria-current="page" @endif>{{ __('Profile') }}</a>
            <a href="{{ route('security.edit') }}" wire:navigate class="app-nav" @if (request()->routeIs('security.edit')) data-current aria-current="page" @endif>{{ __('Security') }}</a>
        </nav>
    </div>

    <div class="h-px w-full bg-line md:hidden"></div>

    <div class="flex-1 self-stretch max-md:pt-6">
        <h2 class="t-fade text-lg font-extrabold tracking-tight text-ink">{{ $heading ?? '' }}</h2>
        <p class="t-fade text-sm text-muted">{{ $subheading ?? '' }}</p>

        <div class="t-fade mt-5 w-full max-w-lg" style="--t-delay: 80ms">
            {{ $slot }}
        </div>
    </div>
</div>
