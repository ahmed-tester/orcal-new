<?php

namespace App\Filament\Resources\Leaves\Schemas;

use App\Enums\GeneralStatus;
use App\Enums\LeaveStatus;
use App\Filament\Resources\LeaveTypes\Schemas\LeaveTypeForm;
use App\Models\Employee;
use App\Models\Setting;
use App\Services\Employees\EmployeeSelectionService;
use App\Services\Leaves\LeaveBalanceService;
use App\Services\Leaves\LeaveTypeService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class LeaveForm
{
    private static function canOverrideBalanceForEmployee(mixed $employeeId): bool
    {
        $employee = is_numeric($employeeId)
            ? Employee::query()->select(['id', 'company_id', 'branch_id'])->find((int) $employeeId)
            : null;

        return LeaveBalanceService::canUserOverrideLeaveBalance(
            auth()->user(),
            $employee?->company_id ? (int) $employee->company_id : null,
            $employee?->branch_id ? (int) $employee->branch_id : null,
        );
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                EmployeeSelectionService::makeSelectionSection(),

                Section::make(__('leaves.sections.request_data'))
                    ->columns(3)
                    ->schema([
                        Select::make('leave_type_id')
                            ->label(__('leaves.fields.leave_type'))
                            ->options(fn ($record) => LeaveBalanceService::getLeaveTypeOptions(includeId: $record?->leave_type_id))
                            ->default(fn () => LeaveBalanceService::getDedicatedAnnualLeaveTypeId())
                            ->searchable()
                            ->preload()
                            ->required()
                            ->live()
                            ->createOptionAction(fn (Action $action): Action => $action
                                ->visible(fn (): bool => LeaveTypeService::canCreate())
                                ->authorize(fn (): bool => LeaveTypeService::canCreate())
                                ->modalHeading(__('leaves.leave_type_actions.create_heading'))
                                ->modalWidth('2xl'))
                            ->createOptionForm(fn (): array => LeaveTypeForm::quickManageFields())
                            ->createOptionUsing(function (array $data): ?int {
                                $leaveType = LeaveTypeService::create($data);
                                $isSelectable = $leaveType->status === GeneralStatus::ACTIVE;

                                Notification::make()
                                    ->title(__('leaves.leave_type_actions.created_notification'))
                                    ->body($isSelectable ? null : __('leaves.leave_type_actions.choose_active_type'))
                                    ->success()
                                    ->send();

                                return $isSelectable ? $leaveType->id : null;
                            })
                            ->suffixAction(static::makeEditLeaveTypeAction())
                            ->afterStateUpdated(fn (callable $get, callable $set, $record) => static::refreshAvailableDays($get, $set, $record)),

                        Select::make('status')
                            ->label(__('leaves.fields.status'))
                            ->options(LeaveStatus::class)
                            ->default(LeaveStatus::PENDING)
                            ->required()
                            ->live(),

                        TextInput::make('available_days_display')
                            ->label(__('leaves.fields.available_days'))
                            ->readOnly()
                            ->dehydrated(false)
                            ->suffix(' '.__('leaves.units.day'))
                            ->placeholder(__('leaves.fields.select_employee_first'))
                            ->afterStateHydrated(fn (callable $get, callable $set, $record) => static::refreshAvailableDays($get, $set, $record))
                            ->helperText(function (callable $get, $record) {
                                $empId = $get('employee_id');
                                $typeId = $get('leave_type_id');
                                if (! $empId || ! $typeId) {
                                    return null;
                                }
                                $calc = LeaveBalanceService::calculateBalance($empId, $typeId, $record?->id);

                                return $calc['summary_text'];
                            }),

                        DatePicker::make('start_date')
                            ->label(__('leaves.fields.start_date'))
                            ->default(now())
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (callable $get, callable $set) => static::syncEndDate($get, $set)),

                        DatePicker::make('end_date')
                            ->label(__('leaves.fields.end_date'))
                            ->default(now())
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (callable $get, callable $set) => static::syncDays($get, $set)),

                        TextInput::make('days')
                            ->label(__('leaves.fields.days'))
                            ->numeric()
                            ->minValue(1)
                            ->default(1)
                            ->dehydrateStateUsing(fn ($state) => max(1, (int) ($state ?: 1)))
                            ->suffix(' '.__('leaves.units.day'))
                            ->required()
                            ->live(debounce: 500)
                            ->afterStateUpdated(fn (callable $get, callable $set) => static::syncEndDate($get, $set))
                            ->rules([
                                fn (callable $get, $record) => function (string $attribute, $value, \Closure $fail) use ($get, $record) {
                                    $empId = $get('employee_id');
                                    $typeId = $get('leave_type_id');
                                    if ($empId && $value) {
                                        $calc = LeaveBalanceService::calculateBalance($empId, $typeId, $record?->id);
                                        if ($value > $calc['available_days'] && ! static::canOverrideBalanceForEmployee($empId)) {
                                            $fail(__('leaves.validation.balance_exceeded_no_override', [
                                                'days' => $value,
                                                'available' => $calc['available_days'],
                                            ]));
                                        }
                                    }
                                },
                            ])
                            ->helperText(function (callable $get, $record) {
                                $empId = $get('employee_id');
                                $typeId = $get('leave_type_id');
                                $days = (float) ($get('days') ?? 0);
                                if (! $empId || ! $days) {
                                    return null;
                                }
                                $calc = LeaveBalanceService::calculateBalance($empId, $typeId, $record?->id);
                                if ($days > $calc['available_days']) {
                                    if (static::canOverrideBalanceForEmployee($empId)) {
                                        $msg = __('leaves.notifications.manager_override_warning', [
                                            'days' => $days,
                                            'available' => $calc['available_days'],
                                        ]);

                                        return new HtmlString("<span style='color: #d97706; font-weight: 700;'>{$msg}</span>");
                                    } else {
                                        $msg = __('leaves.notifications.balance_exceeded_warning', [
                                            'available' => $calc['available_days'],
                                        ]);

                                        return new HtmlString("<span style='color: #dc2626; font-weight: 700;'>{$msg}</span>");
                                    }
                                }

                                return null;
                            }),

                        Textarea::make('reason')
                            ->label(__('leaves.fields.reason'))
                            ->placeholder(__('leaves.fields.reason_placeholder'))
                            ->rows(2)
                            ->columnSpan(2),

                        TextInput::make('rejection_reason')
                            ->label(__('leaves.fields.rejection_reason'))
                            ->placeholder(__('leaves.fields.rejection_reason_placeholder'))
                            ->visible(function (callable $get): bool {
                                $status = $get('status');

                                return ($status instanceof BackedEnum ? $status->value : $status) === LeaveStatus::REJECTED->value;
                            })
                            ->columnSpan(1),

                        FileUpload::make('attachment_file')
                            ->label(__('leaves.fields.attachments'))
                            ->disk('public')
                            ->directory('leaves')
                            ->acceptedFileTypes(Setting::getAllowedUploadMimeTypes())
                            ->maxSize(Setting::getMaxUploadSizeKb())
                            ->openable()
                            ->downloadable()
                            ->columnSpanFull(),
                    ]),

                Section::make(__('leaves.sections.return_data'))
                    ->description(__('leaves.sections.return_data_desc'))
                    ->icon('heroicon-o-arrow-left-on-rectangle')
                    ->visible(fn (string $operation) => $operation === 'edit')
                    ->columns(2)
                    ->schema([
                        DatePicker::make('actual_return_date')
                            ->label(__('leaves.fields.actual_return_date'))
                            ->native(false)
                            ->live()
                            ->placeholder(__('leaves.fields.actual_return_date_placeholder')),

                        TextInput::make('return_difference_info')
                            ->label(__('leaves.fields.return_diff_info'))
                            ->disabled()
                            ->dehydrated(false)
                            ->afterStateHydrated(fn (callable $set, $record) => $set(
                                'return_difference_info',
                                LeaveBalanceService::formatReturnDifferenceInfo($record?->end_date, $record?->actual_return_date)
                            ))
                            ->live()
                            ->formatStateUsing(fn (callable $get): string => LeaveBalanceService::formatReturnDifferenceInfo(
                                $get('end_date'),
                                $get('actual_return_date')
                            )),
                    ]),
            ]);
    }

    /**
     * Quick-edit suffix action for the currently selected leave type.
     */
    private static function makeEditLeaveTypeAction(): Action
    {
        return Action::make('edit_leave_type')
            ->icon('heroicon-o-pencil-square')
            ->tooltip(__('leaves.leave_type_actions.edit_tooltip'))
            ->visible(fn (callable $get): bool => LeaveTypeService::findEditable($get('leave_type_id')) !== null)
            ->authorize(fn (callable $get): bool => LeaveTypeService::findEditable($get('leave_type_id')) !== null)
            ->modalHeading(__('leaves.leave_type_actions.edit_heading'))
            ->modalWidth('2xl')
            ->fillForm(fn (callable $get): array => LeaveTypeService::formData(
                LeaveTypeService::findEditableOrFail($get('leave_type_id'))
            ))
            ->schema(fn (callable $get): array => LeaveTypeForm::quickManageFields(LeaveTypeService::findEditable($get('leave_type_id'))))
            ->action(function (array $data, callable $get, callable $set, Select $component, $record): void {
                $leaveType = LeaveTypeService::update(LeaveTypeService::findEditableOrFail($get('leave_type_id')), $data);
                $clearSelection = $leaveType->status !== GeneralStatus::ACTIVE
                    && ! $leaveType->isDedicatedAnnual()
                    && $leaveType->id !== $record?->leave_type_id;

                if ($clearSelection) {
                    $set('leave_type_id', null);
                }

                static::refreshAvailableDays($get, $set, $record);
                $component->refreshSelectedOptionLabel();

                Notification::make()
                    ->title(__('leaves.leave_type_actions.updated_notification'))
                    ->body($clearSelection ? __('leaves.leave_type_actions.choose_active_type') : null)
                    ->success()
                    ->send();
            });
    }

    /**
     * Refresh the available balance display for the selected employee and leave type.
     */
    private static function refreshAvailableDays(callable $get, callable $set, $record): void
    {
        $empId = $get('employee_id');
        $typeId = $get('leave_type_id');

        if (! $empId || ! $typeId) {
            $set('available_days_display', null);

            return;
        }

        $calc = LeaveBalanceService::calculateBalance($empId, $typeId, $record?->id);
        $set('available_days_display', $calc['available_days']);
    }

    /**
     * Synchronize the leave end date based on start date and requested days.
     */
    public static function syncEndDate(callable $get, callable $set): void
    {
        $endDate = LeaveBalanceService::calculateEndDate($get('start_date'), $get('days'));
        if ($endDate) {
            $set('end_date', $endDate);
        } elseif ($get('start_date') && $get('end_date')) {
            static::syncDays($get, $set);
        }
    }

    /**
     * Synchronize the requested days count based on start and end dates.
     */
    public static function syncDays(callable $get, callable $set): void
    {
        $days = LeaveBalanceService::calculateDays($get('start_date'), $get('end_date'));
        if ($days !== null) {
            $set('days', $days);
        }
    }
}
