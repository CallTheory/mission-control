<x-guest-layout>
    <x-authentication-card>
        <x-slot name="logo">
            <x-authentication-card-logo />
        </x-slot>

        <h1 class="text-lg font-semibold text-surface-fg">{{ __('Unable to connect') }}</h1>

        <p class="mt-3 text-sm text-surface-fg-soft">{{ $message }}</p>

        <div class="mt-6">
            <a href="{{ route('dashboard') }}" class="text-sm font-semibold text-primary hover:underline">
                {{ __('Go to the dashboard') }}
            </a>
        </div>
    </x-authentication-card>
</x-guest-layout>
