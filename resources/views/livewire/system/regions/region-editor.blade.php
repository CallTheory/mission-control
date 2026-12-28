<div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
    <div class="mb-4">
        <a href="{{ route('system.regions') }}" class="text-sm font-medium text-muted hover:text-surface-fg">&larr; Map Regions</a>
    </div>

    <form wire:submit="save" class="grid grid-cols-1 lg:grid-cols-3 gap-6">

        {{-- Details --}}
        <div class="bg-surface shadow-xl sm:rounded-lg p-6 space-y-4 lg:col-span-1">
            <h2 class="text-xl font-semibold text-surface-fg">{{ $regionId ? 'Edit Region' : 'New Region' }}</h2>

            <div>
                <x-label for="name" value="Name" />
                <x-input id="name" type="text" class="mt-1 block w-full" wire:model.live.debounce.400ms="name" maxlength="255" required />
                <x-input-error for="name" class="mt-1" />
            </div>

            <div>
                <x-label for="slug" value="Script name" />
                <x-input id="slug" type="text" class="mt-1 block w-full font-mono" wire:model.blur="slug" maxlength="64" required />
                <p class="mt-1 text-xs text-muted">
                    Used in the API: <span class="font-mono">/api/regions/area/{{ $slug ?: 'script-name' }}/contains</span>.
                    Changing it breaks scripts that use the old name.
                </p>
                <x-input-error for="slug" class="mt-1" />
            </div>

            <div>
                <x-label for="description" value="Description (optional)" />
                <textarea id="description" rows="2" wire:model="description" maxlength="2000"
                          class="mt-1 block w-full border-border bg-surface text-surface-fg focus:border-primary focus:ring focus:ring-primary/30 rounded-md shadow"></textarea>
                <x-input-error for="description" class="mt-1" />
            </div>

            <div>
                <x-label for="clientNumbers" value="Client numbers (optional)" />
                <x-input id="clientNumbers" type="text" class="mt-1 block w-full" wire:model="clientNumbers" placeholder="1001, 1002" />
                <p class="mt-1 text-xs text-muted">Makes this region part of each client's service area, which scripts can check with /api/regions/client/{number}/contains. Scripts can still check this region by its script name.</p>
                <x-input-error for="clientNumbers" class="mt-1" />
            </div>

            <div class="grid grid-cols-2 gap-4">
                <div>
                    <x-label for="country" value="Country" />
                    <select id="country" wire:model="country"
                            class="mt-1 block w-full border-border bg-surface text-surface-fg focus:border-primary focus:ring focus:ring-primary/30 rounded-md shadow">
                        @foreach ($countries as $code => $label)
                            <option value="{{ $code }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <x-input-error for="country" class="mt-1" />
                </div>

                <div>
                    <x-label for="minPrecision" value="Minimum match" />
                    <select id="minPrecision" wire:model="minPrecision"
                            class="mt-1 block w-full border-border bg-surface text-surface-fg focus:border-primary focus:ring focus:ring-primary/30 rounded-md shadow">
                        @foreach ($precisions as $precision)
                            <option value="{{ $precision->value }}">{{ ucfirst($precision->value) }}</option>
                        @endforeach
                    </select>
                    <x-input-error for="minPrecision" class="mt-1" />
                </div>
            </div>
            <p class="text-xs text-muted -mt-2">
                Addresses matched less precisely get a 422, so the script can ask the caller again.
                <strong>Address</strong> (house number, estimated along the street) suits most regions;
                <strong>Rooftop</strong> is strictest.
            </p>

            <label class="flex items-center gap-2">
                <x-checkbox wire:model="isActive" />
                <span class="text-sm text-surface-fg">Active</span>
            </label>
            <p class="text-xs text-muted -mt-2">Scripts asking about an inactive region get a 404.</p>

            <div class="pt-2 flex items-center gap-3">
                <x-button wire:loading.attr="disabled" wire:target="save">Save Region</x-button>
                <a href="{{ route('system.regions') }}" class="text-sm text-muted hover:text-surface-fg">Cancel</a>
            </div>
        </div>

        {{-- Boundary --}}
        <div class="bg-surface shadow-xl sm:rounded-lg p-6 space-y-4 lg:col-span-2">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h3 class="text-lg font-semibold text-surface-fg">Boundary</h3>

                <div class="inline-flex rounded-md border border-border overflow-hidden text-sm" role="tablist">
                    <button type="button" role="tab" wire:click="$set('mode', 'draw')"
                            @class(['px-3 py-1.5', 'bg-primary text-primary-fg' => $mode === 'draw', 'bg-surface-2 text-surface-fg' => $mode !== 'draw'])
                            aria-selected="{{ $mode === 'draw' ? 'true' : 'false' }}">
                        Draw on map
                    </button>
                    <button type="button" role="tab" wire:click="$set('mode', 'addresses')"
                            @class(['px-3 py-1.5 border-l border-border', 'bg-primary text-primary-fg' => $mode === 'addresses', 'bg-surface-2 text-surface-fg' => $mode !== 'addresses'])
                            aria-selected="{{ $mode === 'addresses' ? 'true' : 'false' }}">
                        From addresses
                    </button>
                </div>
            </div>

            @if ($mode === 'draw')
                <p class="text-sm text-surface-fg-soft">
                    Use the tools on the left of the map to draw a polygon or rectangle, drag its points to adjust,
                    cut out holes, or delete a shape. A region can have several separate shapes.
                </p>
            @else
                <div>
                    <x-label for="addresses" value="Corner addresses, one per line, in order around the edge" />
                    <textarea id="addresses" rows="5" wire:model="addresses"
                              placeholder="1600 Main St, Springfield, IL&#10;2400 Oak Ave, Springfield, IL&#10;..."
                              class="mt-1 block w-full font-mono text-sm border-border bg-surface text-surface-fg focus:border-primary focus:ring focus:ring-primary/30 rounded-md shadow"></textarea>
                    <x-input-error for="addresses" class="mt-1" />

                    <div class="mt-2 flex items-center gap-3">
                        <x-secondary-button wire:click="lookUpAddresses" wire:loading.attr="disabled" wire:target="lookUpAddresses">
                            Look up addresses
                        </x-secondary-button>
                        <span class="text-xs text-muted">Each address is one Geocodio lookup. The shape replaces anything drawn.</span>
                    </div>

                    @if ($corners !== [])
                        <ol class="mt-3 space-y-1 text-sm">
                            @foreach ($corners as $i => $corner)
                                <li @class(['flex gap-2', 'text-danger' => ! $corner['ok'], 'text-surface-fg' => $corner['ok']])>
                                    <span class="text-muted w-5 text-right">{{ $i + 1 }}.</span>
                                    <span>
                                        {{ $corner['address'] }}
                                        @if ($corner['ok'])
                                            <span class="text-muted">&rarr; {{ $corner['formatted_address'] ?? '' }} ({{ $corner['precision'] ?? '' }})</span>
                                        @else
                                            <span>&mdash; {{ $corner['error'] }}</span>
                                        @endif
                                    </span>
                                </li>
                            @endforeach
                        </ol>
                    @endif
                </div>
            @endif

            <div wire:ignore
                 x-data="regionMap({
                     geometry: @js($geometry),
                     country: @js($country),
                     tiles: @js($tiles),
                     editable: true,
                 })"
                 x-on:region-geometry-replaced.window="replaced($event.detail)"
                 x-on:region-test-pin.window="tested($event.detail)">
                <div x-ref="map" class="h-[480px] w-full rounded-md border border-border z-0"></div>
            </div>
            <x-input-error for="geometry" class="mt-1" />

            {{-- Test --}}
            <div class="border-t border-border-soft pt-4">
                <x-label for="testAddress" value="Test an address against this boundary (saved or not)" />
                <div class="mt-1 flex gap-2">
                    <x-input id="testAddress" type="text" class="block w-full" wire:model="testAddress"
                             wire:keydown.enter.prevent="runTest" maxlength="500" placeholder="123 Main St, Springfield, IL" />
                    <x-secondary-button wire:click="runTest" wire:loading.attr="disabled" wire:target="runTest">Test</x-secondary-button>
                </div>

                @if ($testResult)
                    <p @class(['mt-2 text-sm', 'text-success' => $testResult['inside'], 'text-surface-fg' => ! $testResult['inside']])>
                        <strong>{{ $testResult['inside'] ? 'Inside (1)' : 'Outside (0)' }}</strong>
                        &mdash; {{ $testResult['address'] }}, {{ $testResult['precision'] }} match,
                        {{ number_format($testResult['distance']) }} m from the nearest edge.
                    </p>
                @endif

                @if ($testError)
                    <p class="mt-2 text-sm text-danger">{{ $testError }}</p>
                @endif
            </div>
        </div>
    </form>
</div>
