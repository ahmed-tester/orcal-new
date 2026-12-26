@php
    $view = $this->getPreviewViewData();
@endphp

<style>
    .rot-wrap { display: flex; flex-direction: column; gap: 16px; }
    .rot-toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 16px; border-radius: 12px; background: #f8fafc; border: 1px solid #e2e8f0; }
    .dark .rot-toolbar { background: rgba(30, 41, 59, 0.55); border-color: #334155; }
    .rot-toolbar-left { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }

    .rot-alert { padding: 12px 16px; border-radius: 10px; font-size: 13px; line-height: 1.6; border: 1px solid transparent; }
    .rot-alert-danger { background: #fef2f2; border-color: #fecaca; color: #991b1b; }
    .dark .rot-alert-danger { background: rgba(127, 29, 29, 0.35); border-color: #991b1b; color: #fecaca; }
    .rot-alert-warning { background: #fffbeb; border-color: #fde68a; color: #92400e; }
    .dark .rot-alert-warning { background: rgba(120, 53, 15, 0.35); border-color: #b45309; color: #fde68a; }
    .rot-alert-info { background: #eff6ff; border-color: #bfdbfe; color: #1e40af; }
    .dark .rot-alert-info { background: rgba(30, 58, 138, 0.35); border-color: #1d4ed8; color: #bfdbfe; }
    .rot-alert-pills { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
    .rot-alert-pill { display: inline-flex; align-items: center; padding: 2px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
    .dark .rot-alert-pill { background: rgba(153, 27, 27, 0.5); color: #fecaca; border-color: #b91c1c; }
    .rot-alert-pill-info { display: inline-flex; align-items: center; padding: 2px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; background: #dbeafe; color: #1e40af; border: 1px solid #93c5fd; }
    .dark .rot-alert-pill-info { background: rgba(30, 64, 175, 0.5); color: #dbeafe; border-color: #3b82f6; }

    .rot-empty { padding: 28px 16px; border-radius: 12px; border: 1.5px dashed #cbd5e1; text-align: center; font-size: 13px; color: #64748b; background: #f8fafc; }
    .dark .rot-empty { border-color: #475569; color: #94a3b8; background: rgba(15, 23, 42, 0.35); }

    .rot-summary-box { padding: 14px 16px; border-radius: 12px; border: 1px solid #e2e8f0; background: #f8fafc; }
    .dark .rot-summary-box { border-color: #334155; background: rgba(15, 23, 42, 0.45); }
    .rot-summary-title { font-size: 13px; font-weight: 700; color: #0f172a; margin-bottom: 10px; }
    .dark .rot-summary-title { color: #f1f5f9; }
    .rot-summary-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 10px; }
    .rot-summary-card { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 10px 12px; border-radius: 10px; background: #ffffff; border: 1px solid #e2e8f0; box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04); }
    .dark .rot-summary-card { background: #1e293b; border-color: #334155; }
    .rot-summary-card-warn { border-color: #fca5a5; background: #fff5f5; }
    .dark .rot-summary-card-warn { border-color: #991b1b; background: rgba(127, 29, 29, 0.2); }
    .rot-summary-name { font-size: 13px; font-weight: 600; color: #0f172a; }
    .dark .rot-summary-name { color: #f8fafc; }
    .rot-summary-stats { display: inline-flex; align-items: center; gap: 6px; flex-shrink: 0; }
    .rot-stat-chip { display: inline-flex; align-items: center; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 600; background: #eff6ff; color: #1d4ed8; }
    .dark .rot-stat-chip { background: rgba(37, 99, 235, 0.2); color: #93c5fd; }
    .rot-stat-chip-zero { background: #f1f5f9; color: #64748b; }
    .dark .rot-stat-chip-zero { background: #334155; color: #94a3b8; }

    .rot-table-shell { overflow-x: auto; border-radius: 12px; border: 1px solid #e2e8f0; background: #ffffff; box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04); }
    .dark .rot-table-shell { border-color: #334155; background: #0f172a; }
    .rot-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .rot-table thead th { background: #f1f5f9; color: #334155; font-size: 12px; font-weight: 700; padding: 10px 14px; text-align: start; border-bottom: 1px solid #e2e8f0; white-space: nowrap; }
    .dark .rot-table thead th { background: #1e293b; color: #cbd5e1; border-bottom-color: #334155; }
    .rot-table tbody td { padding: 10px 14px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; color: #1e293b; }
    .dark .rot-table tbody td { border-bottom-color: #1e293b; color: #e2e8f0; }
    .rot-table tbody tr:last-child td { border-bottom: none; }
    .rot-table tbody tr:nth-child(even) { background: #fafcff; }
    .dark .rot-table tbody tr:nth-child(even) { background: rgba(30, 41, 59, 0.3); }
    .rot-table tbody tr:hover { background: #f1f5f9; }
    .dark .rot-table tbody tr:hover { background: rgba(51, 65, 85, 0.45); }
    .rot-row-uncovered { background: #fffbeb !important; }
    .dark .rot-row-uncovered { background: rgba(120, 53, 15, 0.22) !important; }

    .rot-num { font-size: 12px; font-weight: 600; color: #64748b; width: 42px; text-align: center; }
    .rot-period-badge { display: inline-block; font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-size: 12px; font-weight: 600; padding: 4px 10px; border-radius: 8px; background: #f1f5f9; color: #0f172a; white-space: nowrap; direction: ltr; unicode-bidi: isolate; }
    .dark .rot-period-badge { background: #1e293b; color: #e2e8f0; }
    .rot-emp-name { font-weight: 600; color: #0f172a; }
    .dark .rot-emp-name { color: #f8fafc; }
    .rot-notes { font-size: 12px; color: #475569; line-height: 1.5; }
    .dark .rot-notes { color: #94a3b8; }
    .rot-notes-empty { color: #94a3b8; font-size: 12px; }
    .rot-action-cell { text-align: end; white-space: nowrap; width: 90px; }

    .rot-pagination { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; padding: 10px 14px; border-radius: 10px; background: #f8fafc; border: 1px solid #e2e8f0; font-size: 12px; color: #475569; }
    .dark .rot-pagination { background: rgba(30, 41, 59, 0.5); border-color: #334155; color: #cbd5e1; }
    .rot-pagination-controls { display: flex; align-items: center; gap: 8px; }
    .rot-confirm-label { display: inline-flex; align-items: center; gap: 8px; margin-top: 8px; cursor: pointer; font-size: 12px; font-weight: 600; }
    .rot-modal-body { display: flex; flex-direction: column; gap: 14px; text-align: start; padding-top: 4px; }
    .rot-modal-period-card { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 10px 14px; border-radius: 10px; background: #f8fafc; border: 1px solid #e2e8f0; }
    .dark .rot-modal-period-card { background: rgba(30, 41, 59, 0.55); border-color: #334155; }
    .rot-modal-period-label { font-size: 12px; font-weight: 600; color: #475569; }
    .dark .rot-modal-period-label { color: #cbd5e1; }
    .rot-field-group { display: flex; flex-direction: column; gap: 6px; text-align: start; }
    .rot-field-label { font-size: 13px; font-weight: 600; color: #1e293b; }
    .dark .rot-field-label { color: #e2e8f0; }
    .rot-select { width: 100%; height: 42px; padding: 0 12px; border-radius: 10px; border: 1px solid #cbd5e1; font-size: 14px; font-weight: 500; background: #ffffff; color: #0f172a; text-align: start; transition: border-color 0.15s ease, box-shadow 0.15s ease; }
    .rot-select:focus { outline: none; border-color: #3b82f6; box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.15); }
    .dark .rot-select { border-color: #475569; background: #0f172a; color: #f8fafc; }
</style>

<div class="rot-wrap">
    <div class="rot-toolbar">
        <div class="rot-toolbar-left">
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
        <div class="rot-alert rot-alert-warning">
            {{ __('tasks.supervision_shifts.schedule.stale_preview_warning') }}
        </div>
    @endif

    @if($view['has_unverifiable'])
        <div class="rot-alert rot-alert-danger">
            <div>{{ __('tasks.supervision_shifts.schedule.unverifiable_warning') }}</div>
            @if(!empty($view['unverifiable_names']))
                <div class="rot-alert-pills">
                    @foreach($view['unverifiable_names'] as $name)
                        <span class="rot-alert-pill">{{ $name }}</span>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    @if(!empty($view['has_short_duration_notice']))
        <div class="rot-alert rot-alert-info">
            <div>
                {{ __('tasks.supervision_shifts.schedule.short_duration_notice', [
                    'periods' => $view['total_rows'],
                    'available' => $view['available_team_count'],
                ]) }}
            </div>
            <div class="rot-alert-pills">
                @foreach($view['short_duration_unassigned_names'] as $name)
                    <span class="rot-alert-pill-info">{{ $name }}</span>
                @endforeach
            </div>
        </div>
    @endif

    @if($view['total_rows'] === 0)
        <div class="rot-empty">
            {{ __('tasks.supervision_shifts.schedule.no_preview_yet') }}
        </div>
    @else
        @if(!empty($view['summary_rows']))
            <div class="rot-summary-box">
                <div class="rot-summary-title">
                    {{ __('tasks.supervision_shifts.schedule.summary_title') }}
                </div>
                <div class="rot-summary-grid">
                    @foreach($view['summary_rows'] as $stat)
                        <div class="rot-summary-card {{ !empty($stat['is_unverifiable']) ? 'rot-summary-card-warn' : '' }}">
                            <span class="rot-summary-name">{{ $stat['name'] }}</span>
                            <span class="rot-summary-stats">
                                <span class="rot-stat-chip {{ $stat['periods_count'] === 0 ? 'rot-stat-chip-zero' : '' }}">
                                    {{ $stat['periods_count'] }} {{ __('tasks.supervision_shifts.schedule.col_periods') }}
                                </span>
                                <span class="rot-stat-chip {{ $stat['days_count'] === 0 ? 'rot-stat-chip-zero' : '' }}">
                                    {{ $stat['days_count'] }} {{ __('tasks.supervision_shifts.schedule.col_days') }}
                                </span>
                            </span>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        @if($view['uncovered_count'] > 0)
            <div class="rot-alert rot-alert-warning">
                <div>{{ __('tasks.supervision_shifts.schedule.uncovered_warning', ['count' => $view['uncovered_count']]) }}</div>
                <label class="rot-confirm-label">
                    <input type="checkbox" wire:model.live="confirmUncovered" />
                    <span>{{ __('tasks.supervision_shifts.schedule.confirm_uncovered_label') }}</span>
                </label>
            </div>
        @endif

        <div class="rot-table-shell">
            <table class="rot-table">
                <thead>
                    <tr>
                        <th style="width: 48px; text-align: center;">#</th>
                        <th style="width: 170px;">{{ __('tasks.supervision_shifts.schedule.col_period') }}</th>
                        <th style="width: 220px;">{{ __('tasks.supervision_shifts.schedule.col_assigned') }}</th>
                        <th>{{ __('tasks.supervision_shifts.schedule.col_notes') }}</th>
                        <th style="width: 90px; text-align: end;">{{ __('tasks.supervision_shifts.schedule.col_action') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($view['rows'] as $row)
                        <tr class="{{ $row['employee_id'] === null ? 'rot-row-uncovered' : '' }}">
                            <td class="rot-num">{{ $row['number'] }}</td>
                            <td>
                                <span class="rot-period-badge">{{ $row['period'] }}</span>
                            </td>
                            <td>
                                @if($row['employee_id'] !== null)
                                    <span class="rot-emp-name">{{ $row['employee_name'] }}</span>
                                @else
                                    <x-filament::badge color="warning">
                                        {{ __('tasks.supervision_shifts.schedule.uncovered_label') }}
                                    </x-filament::badge>
                                @endif
                            </td>
                            <td class="rot-notes">
                                @if($row['employee_id'] === null)
                                    <div style="font-weight: 600; color: #b45309;">
                                        {{ __('tasks.supervision_shifts.schedule.no_alternative_available') }}
                                    </div>
                                @endif
                                @forelse($row['notes'] as $note)
                                    <div>{{ $note }}</div>
                                @empty
                                    @if($row['employee_id'] !== null)
                                        <span class="rot-notes-empty">—</span>
                                    @endif
                                @endforelse
                            </td>
                            <td class="rot-action-cell">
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
            <div class="rot-pagination">
                <span>
                    {{ __('tasks.supervision_shifts.schedule.showing_range', [
                        'from' => $view['showing_from'],
                        'to' => $view['showing_to'],
                        'total' => $view['total_rows'],
                    ]) }}
                </span>
                <div class="rot-pagination-controls">
                    <x-filament::button
                        type="button"
                        size="xs"
                        color="gray"
                        wire:click="setPreviewPage({{ $view['current_page'] - 1 }})"
                        :disabled="$view['current_page'] <= 1"
                    >
                        {{ __('tasks.supervision_shifts.schedule.prev_page') }}
                    </x-filament::button>
                    <span style="font-weight: 600;">{{ $view['current_page'] }} / {{ $view['total_pages'] }}</span>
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

    <x-filament::modal
        id="edit-rotation-row-modal"
        width="md"
        icon="heroicon-o-pencil-square"
        icon-color="primary"
        alignment="start"
    >
        <x-slot name="heading">
            {{ __('tasks.supervision_shifts.schedule.edit_row_modal_title') }}
        </x-slot>

        <div class="rot-modal-body">
            @if($view['editing_period'])
                <div class="rot-modal-period-card">
                    <span class="rot-modal-period-label">{{ __('tasks.supervision_shifts.schedule.col_period') }}</span>
                    <span class="rot-period-badge">{{ $view['editing_period'] }}</span>
                </div>
            @endif

            <div class="rot-field-group">
                <label class="rot-field-label" for="rot-edit-employee-select">
                    {{ __('tasks.supervision_shifts.schedule.col_assigned') }}
                </label>
                <select id="rot-edit-employee-select" wire:model="editingRow.employee_id" class="rot-select">
                    <option value="">{{ __('tasks.supervision_shifts.schedule.leave_uncovered_option') }}</option>
                    @foreach($view['employee_names'] as $employeeId => $employeeName)
                        <option value="{{ $employeeId }}">{{ $employeeName }}</option>
                    @endforeach
                </select>
            </div>

            @if($view['editing_error'])
                <div class="rot-alert rot-alert-danger">
                    {{ $view['editing_error'] }}
                </div>
            @endif
        </div>

        <x-slot name="footerActions">
            <x-filament::button type="button" color="primary" icon="heroicon-o-check" wire:click="saveEditPreviewRow">
                {{ __('tasks.supervision_shifts.schedule.save_row_btn') }}
            </x-filament::button>
            <x-filament::button type="button" color="gray" wire:click="closeEditPreviewRow">
                {{ __('tasks.supervision_shifts.schedule.cancel_btn') }}
            </x-filament::button>
        </x-slot>
    </x-filament::modal>
</div>
