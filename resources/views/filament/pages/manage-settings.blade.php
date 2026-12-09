<x-filament-panels::page>
    <style>
        .equal-height-grid > .fi-grid {
            align-items: stretch;
        }
        .equal-height-grid > .fi-grid > .fi-grid-col,
        .equal-height-grid > .fi-grid > .fi-grid-col > .fi-sc-component,
        .equal-height-grid > .fi-grid > .fi-grid-col > .fi-sc-component > div {
            display: flex;
            flex-direction: column;
            height: 100%;
            flex: 1 1 auto;
        }
        .equal-height-grid .fi-section {
            height: 100%;
            flex: 1 1 auto;
            display: flex;
            flex-direction: column;
        }
        .equal-height-grid .fi-section-content-ctn {
            flex: 1 1 auto;
        }
    </style>

    <form wire:submit.prevent="saveSettings" class="space-y-6">
        {{ $this->form }}

        <div style="margin-top: 20px; display: flex; align-items: center; justify-content: flex-start; gap: 12px;">
            <x-filament::actions 
                :actions="$this->getFormActions()"
            />
        </div>
    </form>
</x-filament-panels::page>
