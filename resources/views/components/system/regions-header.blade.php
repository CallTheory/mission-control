{{--
    Page heading for the Map Regions section. Like the WCTP section, someone can
    hold the regions capabilities without system.access, and the System Settings
    dropdown requires it -- so they get a plain link back instead.
--}}
<h2 class="inline font-semibold text-xl leading-tight">
    @can(\App\Enums\Capability::SystemAccess->value)
        <a href="/system">System Settings</a> <livewire:system.dropdown-navigation />
    @else
        <a href="{{ route('system.regions') }}">Map Regions</a>
    @endcan
</h2>
