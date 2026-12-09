@if (! empty($tabs))
    <div class="mb-2">
        <x-filament::tabs :label="__('dashboard.tabs.label')">
            @foreach ($tabs as $tab)
                <x-filament::tabs.item
                    :active="$activeTab === $tab"
                    wire:click="setActiveTab('{{ $tab }}')"
                >
                    {{ __('dashboard.tabs.' . $tab) }}
                </x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>
    </div>
@endif
