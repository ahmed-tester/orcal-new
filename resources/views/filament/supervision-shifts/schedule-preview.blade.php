@php
    $view = $this->getPreviewViewData();
@endphp

<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-2">
            <x-filament::button
                type="button"
                color="primary"
                icon="heroicon-o-sparkles"
                wire:click="generateRotationPreview"
                wire:loading.attr="disabled"
            >
                {{ $view['total_rows'] > 0 ? __('tasks.supervision_shifts.schedule.regenerate_btn') : __('tasks.supervision_shifts.schedule.generate_btn') }}
            </x-filament::button>

            @if($view['total_rows'] > 0)
                <x-filament::badge color="{{ $view['uncovered_count'] > 0 ? 'warning' : 'success' }}">
                    {{ __('tasks.supervision_shifts.schedule.periods_count_badge', ['covered' => $view['covered_count'], 'total' => $view['total_rows']]) }}
                </x-filament::badge>
            @endif

            @if($view['is_overnight'])
                <x-filament::badge color="info">
                    {{ __('tasks.supervision_shifts.schedule.overnight_badge') }}
                </x-filament::badge>
            @endif
        </div>
    </div>

    @if($view['is_stale'])
        <div class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-200">
            {{ __('tasks.supervision_shifts.schedule.stale_preview_warning') }}
        </div>
    @endif

    @if($view['has_unverifiable'])
        <div class="rounded-lg border border-danger-300 bg-danger-50 p-3 text-sm text-danger-800 dark:border-danger-700 dark:bg-danger-950/40 dark:text-danger-200">
            {{ __('tasks.supervision_shifts.schedule.unverifiable_warning') }}
        </div>
    @endif

    @if($view['total_rows'] === 0)
        <div class="rounded-lg border border-dashed border-gray-300 p-6 text-center text-sm text-gray-500 dark:border-gray-700 dark:text-gray-400">
            {{ __('tasks.supervision_shifts.schedule.no_preview_yet') }}
        </div>
    @else
        @if(!empty($view['summary_rows']))
            <div class="rounded-lg border border-gray-200 bg-gray-50/70 p-3 dark:border-gray-700 dark:bg-gray-900/40">
                <div class="mb-2 text-xs font-semibold text-gray-700 dark:text-gray-300">
                    {{ __('tasks.supervision_shifts.schedule.summary_title') }}
                </div>
                <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 md:grid-cols-3">
                    @foreach($view['summary_rows'] as $stat)
                        <div class="flex items-center justify-between rounded-md border border-gray-200 bg-white px-3 py-2 text-xs dark:border-gray-700 dark:bg-gray-800">
                            <span class="font-medium text-gray-900 dark:text-gray-100">{{ $stat['name'] }}</span>
                            <span class="text-gray-600 dark:text-gray-300">
                                {{ $stat['periods_count'] }} {{ __('tasks.supervision_shifts.schedule.col_periods') }}
                                · {{ $stat['days_count'] }} {{ __('tasks.supervision_shifts.schedule.col_days') }}
                            </span>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        @if($view['uncovered_count'] > 0)
            <div class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-900 dark:border-warning-700 dark:bg-warning-950/40 dark:text-warning-100">
                <p class="font-medium">
                    {{ __('tasks.supervision_shifts.schedule.uncovered_warning', ['count' => $view['uncovered_count']]) }}
                </p>
                <label class="mt-2 inline-flex items-center gap-2 cursor-pointer">
                    <input
                        type="checkbox"
                        wire:model.live="confirmUncovered"
                        class="rounded border-gray-300 text-primary-600 focus:ring-primary-500"
                    />
                    <span class="text-xs font-medium">{{ __('tasks.supervision_shifts.schedule.confirm_uncovered_label') }}</span>
                </label>
            </div>
        @endif

        <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
            <table class="w-full text-sm text-start">
                <thead class="bg-gray-50 text-xs text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                    <tr>
                        <th class="px-3 py-2 text-start">#</th>
                        <th class="px-3 py-2 text-start">{{ __('tasks.supervision_shifts.schedule.col_period') }}</th>
                        <th class="px-3 py-2 text-start">{{ __('tasks.supervision_shifts.schedule.col_assigned') }}</th>
                        <th class="px-3 py-2 text-start">{{ __('tasks.supervision_shifts.schedule.col_notes') }}</th>
                        <th class="px-3 py-2 text-end">{{ __('tasks.supervision_shifts.schedule.col_action') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach($view['rows'] as $row)
                        <tr class="{{ $row['employee_id'] === null ? 'bg-warning-50/50 dark:bg-warning-950/20' : '' }}">
                            <td class="px-3 py-2 text-xs text-gray-500">{{ $row['number'] }}</td>
                            <td class="px-3 py-2 font-mono text-xs text-gray-900 dark:text-gray-100">{{ $row['period'] }}</td>
                            <td class="px-3 py-2">
                                @if($row['employee_id'] !== null)
                                    <span class="font-medium text-gray-900 dark:text-gray-100">{{ $row['employee_name'] }}</span>
                                @else
                                    <x-filament::badge color="warning">
                                        {{ __('tasks.supervision_shifts.schedule.uncovered_label') }}
                                    </x-filament::badge>
                                @endif
                            </td>
                            <td class="px-3 py-2 text-xs text-gray-600 dark:text-gray-300 space-y-1">
                                @if($row['employee_id'] === null)
                                    <div class="font-medium text-warning-700 dark:text-warning-300">
                                        {{ __('tasks.supervision_shifts.schedule.no_alternative_available') }}
                                    </div>
                                @endif
                                @foreach($row['notes'] as $note)
                                    <div>{{ $note }}</div>
                                @endforeach
                            </td>
                            <td class="px-3 py-2 text-end">
                                <x-filament::button
                                    type="button"
                                    size="xs"
                                    color="gray"
                                    wire:click="openEditPreviewRow({{ $row['index'] }})"
                                >
                                    {{ __('tasks.supervision_shifts.schedule.edit_row_btn') }}
                                </x-filament::button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if($view['total_pages'] > 1)
            <div class="flex items-center justify-between text-xs text-gray-600 dark:text-gray-400">
                <span>
                    {{ __('tasks.supervision_shifts.schedule.showing_range', [
                        'from' => $view['showing_from'],
                        'to' => $view['showing_to'],
                        'total' => $view['total_rows'],
                    ]) }}
                </span>
                <div class="flex items-center gap-2">
                    <x-filament::button
                        type="button"
                        size="xs"
                        color="gray"
                        wire:click="setPreviewPage({{ $view['current_page'] - 1 }})"
                        :disabled="$view['current_page'] <= 1"
                    >
                        {{ __('tasks.supervision_shifts.schedule.prev_page') }}
                    </x-filament::button>
                    <span>{{ $view['current_page'] }} / {{ $view['total_pages'] }}</span>
                    <x-filament::button
                        type="button"
                        size="xs"
                        color="gray"
                        wire:click="setPreviewPage({{ $view['current_page'] + 1 }})"
                        :disabled="$view['current_page'] >= $view['total_pages']"
                    >
                        {{ __('tasks.supervision_shifts.schedule.next_page') }}
                    </x-filament::button>
                </div>
            </div>
        @endif
    @endif

    <x-filament::modal id="edit-rotation-row-modal" width="md">
        <x-slot name="heading">
            {{ __('tasks.supervision_shifts.schedule.edit_row_modal_title') }}
        </x-slot>

        <div class="space-y-3">
            @if($view['editing_period'])
                <div class="text-xs text-gray-600 dark:text-gray-300">
                    {{ __('tasks.supervision_shifts.schedule.col_period') }}:
                    <strong class="font-mono">{{ $view['editing_period'] }}</strong>
                </div>
            @endif

            <div>
                <select
                    wire:model="editingRow.employee_id"
                    class="w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100"
                >
                    <option value="">{{ __('tasks.supervision_shifts.schedule.leave_uncovered_option') }}</option>
                    @foreach($view['employee_names'] as $employeeId => $employeeName)
                        <option value="{{ $employeeId }}">{{ $employeeName }}</option>
                    @endforeach
                </select>
            </div>

            @if($view['editing_error'])
                <div class="rounded-md border border-danger-300 bg-danger-50 p-2 text-xs text-danger-700 dark:border-danger-700 dark:bg-danger-950/40 dark:text-danger-200">
                    {{ $view['editing_error'] }}
                </div>
            @endif
        </div>

        <x-slot name="footerActions">
            <x-filament::button type="button" color="primary" wire:click="saveEditPreviewRow">
                {{ __('tasks.supervision_shifts.schedule.save_row_btn') }}
            </x-filament::button>
            <x-filament::button type="button" color="gray" wire:click="closeEditPreviewRow">
                {{ __('tasks.supervision_shifts.schedule.cancel_btn') }}
            </x-filament::button>
        </x-slot>
    </x-filament::modal>
</div>
