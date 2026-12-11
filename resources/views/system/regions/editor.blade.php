@section('title', $region ? 'Edit '.$region->name : 'New Map Region')
<x-app-layout>
    <x-slot name="header">
        <x-system.regions-header />
    </x-slot>

    @push('scripts')
        @vite('resources/js/region-map.js')
    @endpush

    <div class="p-4">
        <livewire:system.regions.region-editor :region="$region" />
    </div>
</x-app-layout>
