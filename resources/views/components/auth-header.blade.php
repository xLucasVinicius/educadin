@props([
    'title',
    'description',
])

<div class="flex w-full flex-col gap-2">
    <h1 class="text-2xl font-extrabold tracking-tight text-ink sm:text-3xl">{{ $title }}</h1>
    <p class="text-sm leading-relaxed text-muted">{{ $description }}</p>
</div>
