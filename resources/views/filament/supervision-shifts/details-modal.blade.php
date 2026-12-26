@php
    $isRotation = $shift->isValidRotationSchedule();
    $assignments = (array) ($shift->schedule_assignments ?? []);
    $teamIds = array_values(array_unique(array_filter(array_map('intval', (array) ($shift->assigned_employees ?? [])))));
@endphp

<div class="space-y-4 text-sm">
    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="text-xs text-gray-500">{{ __('tasks.supervision_shifts.fields.title') }}</div>
            <div class="mt-1 font-semibold text-gray-900 dark:text-gray-100">
                {{ $shift->title ?: ($shift->task?->name ?? '—') }}
            </div>
            @if($shift->tasks)
                <p class="mt-1 text-xs text-gray-600 dark:text-gray-300">{{ $shift->tasks }}</p>
            @endif
        </div>

        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="text-xs text-gray-500">{{ __('tasks.supervision_shifts.fields.supervisor') }}</div>
            <div class="mt-1 font-semibold text-gray-900 dark:text-gray-100">
                {{ $shift->supervisor?->user?->name ?? '—' }}
            </div>
            <div class="mt-1 text-xs text-gray-600 dark:text-gray-300">
                {{ $shift->start_date?->format('Y/m/d') ?? '—' }} ➔ {{ $shift->end_date?->format('Y/m/d') ?? '—' }}
                @if($shift->start_time && $shift->end_time)
                    · {{ substr((string) $shift->start_time, 0, 5) }} ➔ {{ substr((string) $shift->end_time, 0, 5) }}
                @endif
            </div>
        </div>
    </div>

    @if($isRotation && !empty($summary))
        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="mb-2 text-xs font-semibold text-gray-700 dark:text-gray-300">
                {{ __('tasks.supervision_shifts.schedule.summary_title') }}
            </div>
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 md:grid-cols-3">
                @foreach($summary as $employeeId => $stats)
                    @php
                        $employee = $employeeLookup->get($employeeId);
                        $employeeName = $employee?->user?->name ?? __('tasks.supervision_shifts.print.employee_prefix', ['id' => $employeeId]);
                    @endphp
                    <div class="flex items-center justify-between rounded border border-gray-200 px-3 py-1.5 text-xs dark:border-gray-700">
                        <span class="font-medium">{{ $employeeName }}</span>
                        <span class="text-gray-600 dark:text-gray-300">
                            {{ $stats['periods_count'] }} {{ __('tasks.supervision_shifts.schedule.col_periods') }}
                            · {{ $stats['days_count'] }} {{ __('tasks.supervision_shifts.schedule.col_days') }}
                        </span>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    @if($isRotation && !empty($assignments))
        <div class="max-h-96 overflow-y-auto rounded-lg border border-gray-200 dark:border-gray-700">
            <table class="w-full text-xs text-start">
                <thead class="sticky top-0 bg-gray-50 text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                    <tr>
                        <th class="px-3 py-2 text-start">#</th>
                        <th class="px-3 py-2 text-start">{{ __('tasks.supervision_shifts.schedule.col_period') }}</th>
                        <th class="px-3 py-2 text-start">{{ __('tasks.supervision_shifts.schedule.col_assigned') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                    @foreach($assignments as $rowIndex => $row)
                        @php
                            $employeeId = $row['employee_id'] ?? null;
                            $employee = $employeeId ? $employeeLookup->get((int) $employeeId) : null;
                            $periodLabel = ($row['start_date'] === $row['end_date'])
                                ? $row['start_date']
                                : ($row['start_date'].' ➔ '.$row['end_date']);
                        @endphp
                        <tr>
                            <td class="px-3 py-2 text-gray-500">{{ $rowIndex + 1 }}</td>
                            <td class="px-3 py-2 font-mono">{{ $periodLabel }}</td>
                            <td class="px-3 py-2">
                                @if($employeeId)
                                    {{ $employee?->user?->name ?? __('tasks.supervision_shifts.print.employee_prefix', ['id' => $employeeId]) }}
                                @else
                                    <span class="font-medium text-warning-600">{{ __('tasks.supervision_shifts.schedule.uncovered_label') }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @elseif(!empty($teamIds))
        <div class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
            <div class="mb-2 text-xs font-semibold text-gray-700 dark:text-gray-300">
                {{ __('tasks.supervision_shifts.fields.assigned_employees') }}
            </div>
            <div class="flex flex-wrap gap-2">
                @foreach($teamIds as $employeeId)
                    @php
                        $employee = $employeeLookup->get($employeeId);
                    @endphp
                    <x-filament::badge color="primary">
                        {{ $employee?->user?->name ?? __('tasks.supervision_shifts.print.employee_prefix', ['id' => $employeeId]) }}
                    </x-filament::badge>
                @endforeach
            </div>
        </div>
    @endif
</div>
