<x-filament-widgets::widget>
    <x-filament::section>
        <div class="flex flex-col items-center justify-center py-8 text-center">
            <x-filament::icon
                icon="heroicon-o-squares-2x2"
                class="mb-3 h-10 w-10 text-gray-400 dark:text-gray-500"
            />
            <h3 class="text-base font-semibold text-gray-900 dark:text-white">
                {{ __('dashboard.empty.heading') }}
            </h3>
            <p class="mt-1 max-w-md text-sm text-gray-500 dark:text-gray-400">
                {{ __('dashboard.empty.description') }}
            </p>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
