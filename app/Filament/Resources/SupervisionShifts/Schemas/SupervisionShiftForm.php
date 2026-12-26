<?php

namespace App\Filament\Resources\SupervisionShifts\Schemas;

use App\Filament\Components\OrgSelect;
use App\Models\Employee;
use App\Models\SaudiEmployee;
use App\Models\SupervisionShift;
use App\Models\Task;
use App\Services\PhoneService;
use App\Services\Tasks\EmployeePerformanceAccessService;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\ViewField;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class SupervisionShiftForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                self::legacyEnvelopeSection(),
                self::assignmentDetailsSection(),
                self::teamAndSupervisorSection(),
                self::scheduleSection(),
                self::previewSection(),
                self::statusAndNotesSection(),
            ]);
    }

    private static function legacyEnvelopeSection(): Section
    {
        return Section::make(__('tasks.supervision_shifts.sections.type_and_supervisor'))
            ->description(__('tasks.supervision_shifts.sections.type_and_supervisor_desc'))
            ->icon('heroicon-o-user-plus')
            ->columns(2)
            ->visible(fn (?SupervisionShift $record): bool => self::isLegacyRecord($record))
            ->schema([
                Radio::make('type')
                    ->label(__('tasks.supervision_shifts.fields.type'))
                    ->options([
                        'supervision' => __('tasks.supervision_shifts.form.type_supervision_option'),
                        'shift' => __('tasks.supervision_shifts.form.type_shift_option'),
                    ])
                    ->default('supervision')
                    ->inline()
                    ->required(fn (?SupervisionShift $record): bool => self::isLegacyRecord($record))
                    ->columnSpanFull(),

                OrgSelect::company('company_id', __('tasks.supervision_shifts.fields.company'))
                    ->visible(fn (?SupervisionShift $record): bool => self::isLegacyRecord($record)),

                Select::make('task_id')
                    ->label(__('tasks.supervision_shifts.form.task_bank_select'))
                    ->placeholder(__('tasks.supervision_shifts.form.task_bank_placeholder'))
                    ->options(fn () => Task::orderBy('name')->get()->mapWithKeys(function (Task $task): array {
                        $code = $task->task_code ? " ({$task->task_code})" : '';

                        return [$task->id => "{$task->name}{$code}"];
                    })->toArray())
                    ->searchable()
                    ->visible(fn (?SupervisionShift $record): bool => self::isLegacyRecord($record)),
            ]);
    }

    private static function assignmentDetailsSection(): Section
    {
        return Section::make(__('tasks.supervision_shifts.schedule.task_section_title'))
            ->description(__('tasks.supervision_shifts.schedule.task_section_desc'))
            ->icon('heroicon-o-document-text')
            ->columns(1)
            ->schema([
                TextInput::make('title')
                    ->label(__('tasks.supervision_shifts.form.task_title_label'))
                    ->placeholder(__('tasks.supervision_shifts.placeholders.title_example'))
                    ->required()
                    ->maxLength(255),

                Textarea::make('tasks')
                    ->label(__('tasks.supervision_shifts.form.task_desc_label'))
                    ->placeholder(__('tasks.supervision_shifts.placeholders.tasks_example'))
                    ->rows(3),
            ]);
    }

    private static function teamAndSupervisorSection(): Section
    {
        return Section::make(__('tasks.supervision_shifts.sections.team_and_tasks'))
            ->description(__('tasks.supervision_shifts.sections.team_and_tasks_desc'))
            ->icon('heroicon-o-user-group')
            ->columns(2)
            ->schema([
                Select::make('supervisor_id')
                    ->label(__('tasks.supervision_shifts.schedule.supervisor_label'))
                    ->placeholder(__('tasks.supervision_shifts.placeholders.supervisor_select'))
                    ->searchable()
                    ->options(fn (?SupervisionShift $record): array => self::searchEligibleSaudiEmployees('', self::isLegacyRecord($record)))
                    ->getSearchResultsUsing(fn (string $search, ?SupervisionShift $record): array => self::searchEligibleSaudiEmployees($search, self::isLegacyRecord($record)))
                    ->getOptionLabelUsing(function ($value): ?string {
                        if (blank($value)) {
                            return null;
                        }

                        $employee = Employee::with(['user', 'jobTitle'])->find($value);

                        return $employee ? self::formatEmployeeLabel($employee) : null;
                    })
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn ($state, callable $set) => self::populateSupervisorDetails($state, $set))
                    ->afterStateHydrated(fn ($state, callable $set) => self::populateSupervisorDetails($state, $set, clearWhenEmpty: false))
                    ->columnSpanFull(),

                TextInput::make('supervisor_national_id')
                    ->label(__('tasks.supervision_shifts.fields.supervisor_national_id'))
                    ->placeholder(__('tasks.supervision_shifts.form.auto_fetched'))
                    ->disabled()
                    ->dehydrated(false),

                TextInput::make('supervisor_job_title')
                    ->label(__('tasks.supervision_shifts.fields.supervisor_job_title'))
                    ->placeholder(__('tasks.supervision_shifts.form.auto_fetched'))
                    ->disabled()
                    ->dehydrated(false),

                TextInput::make('supervisor_department')
                    ->label(__('tasks.supervision_shifts.fields.supervisor_department'))
                    ->placeholder(__('tasks.supervision_shifts.form.auto_fetched'))
                    ->disabled()
                    ->dehydrated(false),

                PhoneService::makeFormField('supervisor_phone', __('tasks.supervision_shifts.fields.supervisor_phone'))
                    ->placeholder(__('tasks.supervision_shifts.form.auto_fetched'))
                    ->disabled()
                    ->dehydrated(false),

                Select::make('assigned_employees')
                    ->label(__('tasks.supervision_shifts.schedule.team_label'))
                    ->placeholder(__('tasks.supervision_shifts.placeholders.assigned_select'))
                    ->multiple()
                    ->searchable()
                    ->options(fn (): array => self::searchEligibleSaudiEmployees('', false))
                    ->getSearchResultsUsing(fn (string $search): array => self::searchEligibleSaudiEmployees($search, false))
                    ->getOptionLabelsUsing(function (array $values): array {
                        if ($values === []) {
                            return [];
                        }

                        return Employee::with(['user', 'jobTitle'])
                            ->whereIn('id', $values)
                            ->get()
                            ->mapWithKeys(fn (Employee $employee): array => [$employee->id => self::formatEmployeeLabel($employee)])
                            ->toArray();
                    })
                    ->required(fn (?SupervisionShift $record): bool => ! self::isLegacyRecord($record))
                    ->helperText(__('tasks.supervision_shifts.schedule.team_helper'))
                    ->columnSpanFull(),
            ]);
    }

    private static function scheduleSection(): Section
    {
        return Section::make(__('tasks.supervision_shifts.schedule.shift_section_title'))
            ->description(__('tasks.supervision_shifts.schedule.shift_section_desc'))
            ->icon('heroicon-o-calendar-days')
            ->columns(4)
            ->schema([
                Radio::make('schedule_type')
                    ->label(__('tasks.supervision_shifts.schedule.schedule_type_label'))
                    ->options([
                        SupervisionShift::SCHEDULE_DAILY => __('tasks.supervision_shifts.schedule_types.daily'),
                        SupervisionShift::SCHEDULE_WEEKLY => __('tasks.supervision_shifts.schedule_types.weekly'),
                        SupervisionShift::SCHEDULE_MONTHLY => __('tasks.supervision_shifts.schedule_types.monthly'),
                    ])
                    ->default(SupervisionShift::SCHEDULE_DAILY)
                    ->inline()
                    ->required(fn (?SupervisionShift $record): bool => ! self::isLegacyRecord($record))
                    ->visible(fn (?SupervisionShift $record): bool => ! self::isLegacyRecord($record))
                    ->columnSpanFull(),

                DatePicker::make('start_date')
                    ->label(__('tasks.supervision_shifts.fields.start_date'))
                    ->placeholder(__('tasks.supervision_shifts.form.start_date_placeholder'))
                    ->required(fn (?SupervisionShift $record): bool => ! self::isLegacyRecord($record)),

                DatePicker::make('end_date')
                    ->label(__('tasks.supervision_shifts.fields.end_date'))
                    ->placeholder(__('tasks.supervision_shifts.form.end_date_placeholder'))
                    ->required(fn (?SupervisionShift $record): bool => ! self::isLegacyRecord($record)),

                TimePicker::make('start_time')
                    ->label(__('tasks.supervision_shifts.fields.start_time'))
                    ->placeholder(__('tasks.supervision_shifts.form.start_time_placeholder'))
                    ->seconds(false)
                    ->required(fn (?SupervisionShift $record): bool => ! self::isLegacyRecord($record)),

                TimePicker::make('end_time')
                    ->label(__('tasks.supervision_shifts.fields.end_time'))
                    ->placeholder(__('tasks.supervision_shifts.form.end_time_placeholder'))
                    ->seconds(false)
                    ->required(fn (?SupervisionShift $record): bool => ! self::isLegacyRecord($record)),
            ]);
    }

    private static function previewSection(): Section
    {
        return Section::make(__('tasks.supervision_shifts.schedule.section_title'))
            ->description(__('tasks.supervision_shifts.schedule.section_desc'))
            ->icon('heroicon-o-table-cells')
            ->visible(fn (?SupervisionShift $record): bool => ! self::isLegacyRecord($record))
            ->schema([
                ViewField::make('schedule_preview')
                    ->hiddenLabel()
                    ->dehydrated(false)
                    ->view('filament.supervision-shifts.schedule-preview'),
            ]);
    }

    private static function statusAndNotesSection(): Section
    {
        return Section::make(__('tasks.supervision_shifts.sections.status_and_notes'))
            ->icon('heroicon-o-clipboard-document-check')
            ->columns(2)
            ->schema([
                Select::make('status')
                    ->label(__('tasks.supervision_shifts.fields.status'))
                    ->options(__('tasks.supervision_shifts.statuses'))
                    ->default('active')
                    ->required(),

                Textarea::make('notes')
                    ->label(__('tasks.supervision_shifts.fields.notes'))
                    ->placeholder(__('tasks.supervision_shifts.form.notes_placeholder'))
                    ->rows(2),
            ]);
    }

    private static function populateSupervisorDetails(mixed $state, callable $set, bool $clearWhenEmpty = true): void
    {
        if (empty($state)) {
            if ($clearWhenEmpty) {
                $set('supervisor_national_id', null);
                $set('supervisor_job_title', null);
                $set('supervisor_department', null);
                $set('supervisor_phone', null);
            }

            return;
        }

        $employee = Employee::with(['user', 'department', 'jobTitle', 'details'])->find($state);
        if (! $employee) {
            return;
        }

        $set('supervisor_national_id', $employee->details?->national_id ?? '—');
        $set('supervisor_job_title', $employee->jobTitle?->name ?? '—');
        $set('supervisor_department', $employee->department?->name ?? '—');
        $set('supervisor_phone', $employee->user?->phone ?? '—');
    }

    private static function formatEmployeeLabel(Employee $employee): string
    {
        $name = $employee->user?->name ?? (__('employees.single')." #{$employee->id}");
        $job = $employee->jobTitle?->name ? " [{$employee->jobTitle->name}]" : '';
        $code = $employee->employee_number ? " ({$employee->employee_number})" : '';

        return "{$name}{$job}{$code}";
    }

    /**
     * @return array<int, string>
     */
    private static function searchEligibleSaudiEmployees(string $search, bool $requireSupervisePermission = false): array
    {
        $query = SaudiEmployee::query()
            ->nonTemporary()
            ->where('status', 'active')
            ->with(['user', 'jobTitle']);

        if ($requireSupervisePermission) {
            $query->whereHas('user', fn (Builder $userQuery) => $userQuery->permission(EmployeePerformanceAccessService::SUPERVISE_PERMISSION));
        }

        $trimmed = trim($search);
        if ($trimmed !== '') {
            $query->where(function (Builder $searchQuery) use ($trimmed): void {
                $searchQuery->where('employee_number', 'like', "%{$trimmed}%")
                    ->orWhereHas('user', fn (Builder $userQuery) => $userQuery->where('name', 'like', "%{$trimmed}%")->orWhere('phone', 'like', "%{$trimmed}%"));
            });
        }

        return $query
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (Employee $employee): array => [$employee->id => self::formatEmployeeLabel($employee)])
            ->toArray();
    }

    private static function isLegacyRecord(?SupervisionShift $record): bool
    {
        return $record !== null && $record->exists && $record->isLegacyRecord();
    }
}
