<div>
    <button type="button" wire:click="mountAction('configure')"
        class="col-span-1 w-full flex justify-center py-8 px-8 bg-surface-inverse hover:bg-surface-inverse-hover cursor-pointer"
        title="Configure Geocodio">
        <img class="h-12 rounded-sm logo-mark" src="/images/geocodio.svg" alt="Geocodio">
    </button>

    @if($this->isConfigured())
        <div class="px-2 py-1 flex flex-wrap items-center gap-2 text-xs">
            <span class="text-success">Address lookups enabled</span>

            <button type="button" wire:click="testConnection" wire:loading.attr="disabled"
                    class="text-info hover:underline disabled:opacity-50">
                test
            </button>

            <button type="button" wire:click="mountAction('removeKey')"
                    class="text-danger hover:underline">
                remove key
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
