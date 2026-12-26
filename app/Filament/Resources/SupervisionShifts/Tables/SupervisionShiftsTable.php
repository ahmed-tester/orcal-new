<?php

namespace App\Filament\Resources\SupervisionShifts\Tables;

use App\Filament\Components\OrgSelect;
use App\Filament\Pages\SupervisorPerformance;
use App\Filament\Resources\SupervisionShifts\SupervisionShiftResource;
use App\Models\Employee;
use App\Models\SupervisionShift;
use App\Services\HijriDateService;
use App\Services\Performance\SupervisorPerformanceService;
use App\Services\Tasks\EmployeePerformanceAccessService;
use App\Services\Tasks\Supervision\SupervisionShiftAccessService;
use App\Services\Tasks\Supervision\SupervisionShiftPersistenceService;
use App\Services\Tasks\Supervision\SupervisionShiftScheduleService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use WeakMap;

class SupervisionShiftsTable
{
    /** @var WeakMap<object, Collection<int, Employee>>|null */
    private static ?WeakMap $pageEmployeeLookup = null;

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'company:id,trade_name',
                'supervisor.user:id,name,phone',
                'supervisor.jobTitle:id,name',
                'task:id,name',
            ]))
            ->columns(self::columns())
            ->filters(self::filters())
            ->recordActions([
                ActionGroup::make(self::recordActions())
                    ->icon('heroicon-m-ellipsis-vertical'),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->action(fn (Collection $records) => SupervisionShiftPersistenceService::deleteMany(auth()->user(), $records)),
                ]),
            ])
            ->defaultSort('id', 'desc');
    }

    /**
     * @return list<TextColumn>
     */
    private static function columns(): array
    {
        return [
            TextColumn::make('schedule_type')
                ->label(__('tasks.supervision_shifts.schedule.schedule_type_label'))
                ->badge()
                ->state(fn (SupervisionShift $record): string => $record->isValidRotationSchedule()
                    ? __('tasks.supervision_shifts.schedule_types_short.'.$record->schedule_type)
                    : (__('tasks.supervision_shifts.types.'.$record->type) ?? (string) $record->type))
                ->color(fn (SupervisionShift $record): string => $record->isValidRotationSchedule()
                    ? match ($record->schedule_type) {
                        SupervisionShift::SCHEDULE_DAILY => 'primary',
                        SupervisionShift::SCHEDULE_WEEKLY => 'info',
                        SupervisionShift::SCHEDULE_MONTHLY => 'success',
                        default => 'gray',
                    }
                    : ($record->type === 'shift' ? 'warning' : 'gray'))
                ->sortable(),

            TextColumn::make('supervisor.user.name')
                ->label(__('tasks.supervision_shifts.fields.supervisor'))
                ->searchable()
                ->sortable()
                ->weight('bold')
                ->description(function (SupervisionShift $record): ?string {
                    $parts = array_filter([
                        $record->supervisor?->jobTitle?->name,
                        $record->supervisor?->employee_number,
                    ]);

                    return $parts !== [] ? implode(' | ', $parts) : null;
                }),

            OrgSelect::tableColumnCompany('company.trade_name', __('tasks.supervision_shifts.fields.company'))
                ->toggleable(isToggledHiddenByDefault: true),

            TextColumn::make('assigned_team')
                ->label(__('tasks.supervision_shifts.fields.assigned_employees'))
                ->state(function (SupervisionShift $record, $livewire): string {
                    $names = self::resolveTeamNames($record, self::resolvePageEmployeeLookup($livewire));
                    if ($names === []) {
                        return '—';
                    }

                    $count = count($names);
                    $preview = implode('، ', array_slice($names, 0, 3)).($count > 3 ? '...' : '');

                    return __('tasks.supervision_shifts.table.employees_count', ['count' => $count]).': '.$preview;
                })
                ->badge()
                ->color('primary')
                ->tooltip(function (SupervisionShift $record, $livewire): ?string {
                    $names = self::resolveTeamNames($record, self::resolvePageEmployeeLookup($livewire));

                    return $names !== [] ? implode(' - ', $names) : null;
                })
                ->wrap(),

            TextColumn::make('periods_coverage')
                ->label(__('tasks.supervision_shifts.print.col_coverage'))
                ->badge()
                ->state(function (SupervisionShift $record): string {
                    [$covered, $total] = self::coverageCounts($record);

                    return $total === null
                        ? '—'
                        : __('tasks.supervision_shifts.schedule.periods_count_badge', ['covered' => $covered, 'total' => $total]);
                })
                ->color(function (SupervisionShift $record): string {
                    [$covered, $total] = self::coverageCounts($record);

                    return match (true) {
                        $total === null => 'gray',
                        $total > 0 && $covered === $total => 'success',
                        default => 'warning',
                    };
                }),

            TextColumn::make('title')
                ->label(__('tasks.supervision_shifts.fields.task_and_description'))
                ->state(fn (SupervisionShift $record): string => $record->title ?: ($record->task?->name ?? '—'))
                ->description(fn (SupervisionShift $record): ?string => $record->tasks ? Str::limit($record->tasks, 45) : null)
                ->searchable()
                ->wrap()
                ->url(fn (SupervisionShift $record): string => route('supervision-shifts.print', $record))
                ->openUrlInNewTab()
                ->tooltip(__('tasks.supervision_shifts.actions.print_shift')),

            TextColumn::make('duration')
                ->label(__('tasks.supervision_shifts.fields.duration'))
                ->state(function (SupervisionShift $record): string {
                    if ($record->start_date && $record->end_date) {
                        return $record->start_date->format('Y/m/d').' ➔ '.$record->end_date->format('Y/m/d');
                    }
                    if ($record->start_date) {
                        return __('tasks.supervision_shifts.table.from_prefix', ['val' => $record->start_date->format('Y/m/d')]);
                    }
                    if ($record->end_date) {
                        return __('tasks.supervision_shifts.table.to_prefix', ['val' => $record->end_date->format('Y/m/d')]);
                    }

                    return __('tasks.supervision_shifts.table.not_specified');
                })
                ->description(function (SupervisionShift $record): ?string {
                    if (! $record->start_date) {
                        return null;
                    }

                    $from = HijriDateService::toHijriNumeric($record->start_date);
                    $to = $record->end_date ? ' ➔ '.HijriDateService::toHijriNumeric($record->end_date) : '';

                    return __('tasks.supervision_shifts.table.hijri_symbol', ['val' => $from.$to]);
                })
                ->color(fn (string $state): string => $state === __('tasks.supervision_shifts.table.not_specified') ? 'gray' : 'dark')
                ->toggleable(),

            TextColumn::make('hours')
                ->label(__('tasks.supervision_shifts.fields.daily_hours'))
                ->state(function (SupervisionShift $record): string {
                    if ($record->start_time && $record->end_time) {
                        return substr((string) $record->start_time, 0, 5).' ➔ '.substr((string) $record->end_time, 0, 5);
                    }
                    if ($record->start_time) {
                        return __('tasks.supervision_shifts.table.from_prefix', ['val' => substr((string) $record->start_time, 0, 5)]);
                    }

                    return '—';
                })
                ->toggleable(),

            TextColumn::make('status')
                ->label(__('tasks.supervision_shifts.fields.status'))
                ->badge()
                ->formatStateUsing(fn ($state) => __('tasks.supervision_shifts.statuses.'.$state) ?? $state)
                ->color(fn ($state) => match ($state) {
                    'active' => 'success',
                    'completed' => 'info',
                    'suspended' => 'warning',
                    'cancelled' => 'danger',
                    default => 'gray',
                })
                ->sortable(),
        ];
    }

    /**
     * @return list<SelectFilter>
     */
    private static function filters(): array
    {
        return [
            SelectFilter::make('record_mode')
                ->label(__('tasks.supervision_shifts.filters.record_mode'))
                ->options([
                    'rotation' => __('tasks.supervision_shifts.filters.mode_rotation'),
                    'legacy' => __('tasks.supervision_shifts.filters.mode_legacy'),
                    'all' => __('tasks.supervision_shifts.filters.mode_all'),
                ])
                ->default('rotation')
                ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? 'rotation') {
                    'rotation' => $query->rotationSchedules(),
                    'legacy' => $query->legacyRecords(),
                    default => $query,
                }),

            SelectFilter::make('schedule_type')
                ->label(__('tasks.supervision_shifts.filters.schedule_type'))
                ->options([
                    SupervisionShift::SCHEDULE_DAILY => __('tasks.supervision_shifts.schedule_types_short.daily'),
                    SupervisionShift::SCHEDULE_WEEKLY => __('tasks.supervision_shifts.schedule_types_short.weekly'),
                    SupervisionShift::SCHEDULE_MONTHLY => __('tasks.supervision_shifts.schedule_types_short.monthly'),
                ]),

            SelectFilter::make('status')
                ->label(__('tasks.supervision_shifts.fields.status'))
                ->options(__('tasks.supervision_shifts.statuses')),
        ];
    }

    /**
     * @return list<Action>
     */
    private static function recordActions(): array
    {
        return [
            Action::make('view_details')
                ->label(__('tasks.supervision_shifts.schedule.view_details_action'))
                ->icon('heroicon-o-eye')
                ->color('gray')
                ->modalHeading(__('tasks.supervision_shifts.schedule.details_modal_title'))
                ->modalWidth('4xl')
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('tasks.supervision_shifts.actions.close'))
                ->modalContent(function (SupervisionShift $record) {
                    $ids = SupervisionShiftAccessService::collectReferencedEmployeeIds([$record]);
                    $summary = $record->isValidRotationSchedule()
                        ? SupervisionShiftScheduleService::summarizeAssignments(
                            array_values(array_map('intval', (array) ($record->assigned_employees ?? []))),
                            (array) ($record->schedule_assignments ?? [])
                        )
                        : [];

                    return view('filament.supervision-shifts.details-modal', [
                        'shift' => $record,
                        'employeeLookup' => SupervisionShiftAccessService::loadEmployeeLookup($ids),
                        'summary' => $summary,
                    ]);
                }),

            Action::make('view_evaluation')
                ->label(__('tasks.supervision_shifts.actions.view_evaluation'))
                ->icon('heroicon-o-chart-bar')
                ->color('success')
                ->visible(fn (SupervisionShift $record): bool => $record->isLegacyRecord()
                    && SupervisorPerformanceService::canViewReport()
                    && filled($record->supervisor_id)
                    && filled($record->company_id)
                    && in_array((int) $record->company_id, SupervisorPerformanceService::authorizedCompanyIds(), true))
                ->url(fn (SupervisionShift $record): string => SupervisorPerformance::getUrl([
                    'companyId' => $record->company_id,
                    'supervisorId' => $record->supervisor_id,
                    'month' => ($record->start_date ?? $record->end_date ?? now())->format('Y-m'),
                    'type' => $record->isShift() ? 'shift' : 'supervision',
                    'shift' => $record->id,
                    'tab' => 'supervision',
                ])),

            Action::make('print')
                ->label(__('tasks.supervision_shifts.actions.print_shift'))
                ->icon('heroicon-o-printer')
                ->color('info')
                ->url(fn (SupervisionShift $record): string => route('supervision-shifts.print', $record))
                ->openUrlInNewTab(),

            Action::make('end_supervision')
                ->label(__('tasks.supervision_shifts.actions.end_supervision'))
                ->icon('heroicon-o-shield-exclamation')
                ->color('warning')
                ->requiresConfirmation()
                ->modalDescription(__('tasks.supervision_shifts.actions.end_supervision_confirm'))
                ->visible(fn (SupervisionShift $record): bool => $record->isLegacyRecord()
                    && SupervisionShiftResource::canEdit($record)
                    && ($record->supervisor?->user?->can(EmployeePerformanceAccessService::SUPERVISE_PERMISSION) ?? false))
                ->action(function (SupervisionShift $record): void {
                    $result = SupervisionShiftPersistenceService::endLegacySupervision(auth()->user(), $record);

                    Notification::make()
                        ->status($result['revoked'] ? 'success' : 'warning')
                        ->title(__($result['revoked']
                            ? 'tasks.supervision_shifts.actions.supervision_ended_revoked'
                            : 'tasks.supervision_shifts.actions.supervision_ended_shared_role'))
                        ->send();
                }),

            EditAction::make(),

            DeleteAction::make()
                ->action(fn (SupervisionShift $record) => SupervisionShiftPersistenceService::delete(auth()->user(), $record)),
        ];
    }

    /**
     * @return Collection<int, Employee>
     */
    private static function resolvePageEmployeeLookup(mixed $livewire): Collection
    {
        if (! is_object($livewire) || ! method_exists($livewire, 'getTableRecords')) {
            return collect();
        }

        self::$pageEmployeeLookup ??= new WeakMap;
        if (isset(self::$pageEmployeeLookup[$livewire])) {
            return self::$pageEmployeeLookup[$livewire];
        }

        $tableRecords = $livewire->getTableRecords();
        $records = $tableRecords instanceof Paginator ? collect($tableRecords->items()) : collect($tableRecords);

        return self::$pageEmployeeLookup[$livewire] = SupervisionShiftAccessService::loadEmployeeLookup(
            SupervisionShiftAccessService::collectReferencedEmployeeIds($records)
        );
    }

    /**
     * @param  Collection<int, Employee>  $lookup
     * @return list<string>
     */
    private static function resolveTeamNames(SupervisionShift $record, Collection $lookup): array
    {
        $names = [];
        foreach (array_unique(array_filter(array_map('intval', (array) ($record->assigned_employees ?? [])))) as $id) {
            $name = $lookup->get($id)?->user?->name;
            if ($name) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @return array{0: int, 1: ?int}
     */
    private static function coverageCounts(SupervisionShift $record): array
    {
        if (! $record->isValidRotationSchedule()) {
            return [0, null];
        }

        $assignments = (array) ($record->schedule_assignments ?? []);
        $covered = count(array_filter($assignments, fn (array $row): bool => ! empty($row['employee_id'])));

        return [$covered, count($assignments)];
    }
}
