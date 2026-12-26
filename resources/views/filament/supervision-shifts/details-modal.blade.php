@php
    $isRotation = $shift->isValidRotationSchedule();
    $assignments = (array) ($shift->schedule_assignments ?? []);
    $teamIds = array_values(array_unique(array_filter(array_map('intval', (array) ($shift->assigned_employees ?? [])))));
@endphp

<style>
    .rot-det-wrap { display: flex; flex-direction: column; gap: 14px; font-size: 13px; }
    .rot-det-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 12px; }
    .rot-det-card { padding: 12px 14px; border-radius: 10px; border: 1px solid #e2e8f0; background: #f8fafc; }
    .dark .rot-det-card { border-color: #334155; background: rgba(30, 41, 59, 0.5); }
    .rot-det-label { font-size: 11px; color: #64748b; margin-bottom: 4px; }
    .rot-det-val { font-size: 14px; font-weight: 700; color: #0f172a; }
    .dark .rot-det-val { color: #f8fafc; }
    .rot-det-sub { margin-top: 4px; font-size: 12px; color: #475569; }
    .dark .rot-det-sub { color: #94a3b8; }
    .rot-det-summary-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 8px; }
    .rot-det-summary-item { display: flex; align-items: center; justify-content: space-between; gap: 8px; padding: 8px 10px; border-radius: 8px; background: #ffffff; border: 1px solid #e2e8f0; font-size: 12px; }
    .dark .rot-det-summary-item { background: #1e293b; border-color: #334155; }
    .rot-det-table-wrap { max-height: 360px; overflow-y: auto; border-radius: 10px; border: 1px solid #e2e8f0; }
    .dark .rot-det-table-wrap { border-color: #334155; }
    .rot-det-table { width: 100%; border-collapse: collapse; font-size: 12px; }
    .rot-det-table thead th { position: sticky; top: 0; background: #f1f5f9; color: #334155; padding: 8px 12px; text-align: start; font-weight: 700; border-bottom: 1px solid #e2e8f0; }
    .dark .rot-det-table thead th { background: #1e293b; color: #cbd5e1; border-bottom-color: #334155; }
    .rot-det-table tbody td { padding: 8px 12px; border-bottom: 1px solid #f1f5f9; }
    .dark .rot-det-table tbody td { border-bottom-color: #1e293b; }
    .rot-det-period { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; direction: ltr; display: inline-block; }
</style>

<div class="rot-det-wrap">
    <div class="rot-det-grid">
        <div class="rot-det-card">
            <div class="rot-det-label">{{ __('tasks.supervision_shifts.fields.title') }}</div>
            <div class="rot-det-val">{{ $shift->title ?: ($shift->task?->name ?? '—') }}</div>
            @if($shift->tasks)
                <div class="rot-det-sub">{{ $shift->tasks }}</div>
            @endif
        </div>

        <div class="rot-det-card">
            <div class="rot-det-label">{{ __('tasks.supervision_shifts.fields.supervisor') }}</div>
            <div class="rot-det-val">{{ $shift->supervisor?->user?->name ?? '—' }}</div>
            <div class="rot-det-sub">
                {{ $shift->start_date?->format('Y/m/d') ?? '—' }} ➔ {{ $shift->end_date?->format('Y/m/d') ?? '—' }}
                @if($shift->start_time && $shift->end_time)
                    · {{ substr((string) $shift->start_time, 0, 5) }} ➔ {{ substr((string) $shift->end_time, 0, 5) }}
                @endif
            </div>
        </div>
    </div>

    @if($isRotation && !empty($summary))
        <div class="rot-det-card">
            <div class="rot-det-label" style="font-weight: 700; margin-bottom: 8px;">
                {{ __('tasks.supervision_shifts.schedule.summary_title') }}
            </div>
            <div class="rot-det-summary-grid">
                @foreach($summary as $employeeId => $stats)
                    @php
                        $employee = $employeeLookup->get($employeeId);
                        $employeeName = $employee?->user?->name ?? __('tasks.supervision_shifts.print.employee_prefix', ['id' => $employeeId]);
                    @endphp
                    <div class="rot-det-summary-item">
                        <span style="font-weight: 600;">{{ $employeeName }}</span>
                        <span style="color: #475569;">
                            {{ $stats['periods_count'] }} {{ __('tasks.supervision_shifts.schedule.col_periods') }}
                            · {{ $stats['days_count'] }} {{ __('tasks.supervision_shifts.schedule.col_days') }}
                        </span>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    @if($isRotation && !empty($assignments))
        <div class="rot-det-table-wrap">
            <table class="rot-det-table">
                <thead>
                    <tr>
                        <th style="width: 44px; text-align: center;">#</th>
                        <th style="width: 170px;">{{ __('tasks.supervision_shifts.schedule.col_period') }}</th>
                        <th>{{ __('tasks.supervision_shifts.schedule.col_assigned') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($assignments as $rowIndex => $row)
                        @php
                            $employeeId = $row['employee_id'] ?? null;
                            $employee = $employeeId ? $employeeLookup->get((int) $employeeId) : null;
                            $periodLabel = ($row['start_date'] === $row['end_date'])
                                ? $row['start_date']
                                : ($row['start_date'].' ➔ '.$row['end_date']);
                        @endphp
                        <tr>
                            <td style="text-align: center; color: #64748b;">{{ $rowIndex + 1 }}</td>
                            <td><span class="rot-det-period">{{ $periodLabel }}</span></td>
                            <td>
                                @if($employeeId)
                                    <span style="font-weight: 600;">{{ $employee?->user?->name ?? __('tasks.supervision_shifts.print.employee_prefix', ['id' => $employeeId]) }}</span>
                                @else
                                    <x-filament::badge color="warning">{{ __('tasks.supervision_shifts.schedule.uncovered_label') }}</x-filament::badge>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @elseif(!empty($teamIds))
        <div class="rot-det-card">
            <div class="rot-det-label" style="font-weight: 700; margin-bottom: 8px;">
                {{ __('tasks.supervision_shifts.fields.assigned_employees') }}
            </div>
            <div style="display: flex; flex-wrap: wrap; gap: 6px;">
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
