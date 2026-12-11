@section('title', 'Map Regions')
<x-app-layout>
    <x-slot name="header">
        <x-system.regions-header />
    </x-slot>

    <div class="p-4">
        <livewire:system.regions.region-list />
    </div>
</x-app-layout>
