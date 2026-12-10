<div>
    <button type="button" wire:click="mountAction('configure')"
        class="col-span-1 w-full flex justify-center items-center gap-2 py-8 px-8 bg-surface-inverse hover:bg-surface-inverse-hover text-surface-inverse-fg cursor-pointer"
        title="Configure Geocodio">
        {{-- No vendor logo is bundled; a map pin and the name stand in for one. --}}
        <svg class="h-12 w-12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M15 10.5a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
            <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 10.5c0 7.142-7.5 11.25-7.5 11.25S4.5 17.642 4.5 10.5a7.5 7.5 0 1 1 15 0Z" />
        </svg>
        <span class="text-2xl font-semibold">Geocodio</span>
    </button>

    @if($this->isConfigured())
        <div class="px-2 py-1 flex flex-wrap items-center gap-2 text-xs">
            @if($this->isEnabled())
                <span class="text-success">Address lookups enabled</span>
            @else
                <span class="text-muted">Configured, lookups off</span>
            @endif

            <button type="button" wire:click="testConnection" wire:loading.attr="disabled"
                    class="text-info hover:underline disabled:opacity-50">
                test
            </button>
        </div>

        @if($testResult)
            <p class="px-2 pb-1 text-xs text-success">{{ $testResult }}</p>
        @endif

        @if($testError)
            <p class="px-2 pb-1 text-xs text-danger">{{ $testError }}</p>
        @endif
    @endif

    <x-filament-actions::modals />
</div>
