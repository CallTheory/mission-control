<div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
    <div class="bg-surface overflow-hidden shadow-xl sm:rounded-lg p-6">
        <div class="mb-6">
            <h2 class="text-2xl font-semibold text-surface-fg">Map Regions</h2>
            <p class="mt-2 max-w-3xl text-sm text-surface-fg-soft">
                Named areas that Intelligent Series scripts can ask about: is this address inside the region?
                Scripts call <code class="font-mono text-surface-fg">/api/regions/area/<em>script-name</em>/contains</code>
                for one region, or <code class="font-mono text-surface-fg">/api/regions/client/<em>client-number</em>/contains</code>
                for every region tagged with that client, with an API token that has the <code class="font-mono text-surface-fg">regions:check</code> permission.
                Addresses are looked up with your
                <a href="{{ route('system.integrations') }}" class="text-info hover:underline">Geocodio key</a>.
            </p>
        </div>

        {{ $this->table }}
    </div>

    <x-filament-actions::modals />
</div>
