<?php

namespace App\Filament\Resources\LeaveTypes\Schemas;

use App\Models\LeaveType;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rules\Unique;

class LeaveTypeForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('organization.leave_types.sections.info'))
                    ->columns(2)
                    ->schema([
                        static::nameField()->unique(ignoreRecord: true)
                            ->disabled(fn (?LeaveType $record): bool => $record?->hasProtectedIdentity() ?? false),
                        ...static::detailFields(fn (?LeaveType $record): bool => $record?->hasProtectedIdentity() ?? false),
                    ]),
            ]);
    }

    /**
     * Fields for quick create/edit modals opened from other forms.
     *
     * The leave type is passed explicitly because the hosting form's record is a leave request.
     *
     * @return array<int, Component>
     */
    public static function quickManageFields(?LeaveType $leaveType = null): array
    {
        $protectedIdentity = $leaveType?->hasProtectedIdentity() ?? false;

        return [
            Grid::make(['default' => 1, 'md' => 2])
                ->schema([
                    static::nameField()->disabled($protectedIdentity)->unique(
                        LeaveType::class,
                        'name',
                        modifyRuleUsing: fn (Unique $rule): Unique => $rule->ignore($leaveType?->id),
                    ),
                    ...static::detailFields($protectedIdentity),
                ]),
        ];
    }

    private static function nameField(): TextInput
    {
        return TextInput::make('name')
            ->label(__('organization.leave_types.fields.name'))
            ->required()
            ->maxLength(255);
    }

    /**
     * @return array<int, Component>
     */
    private static function detailFields(bool|Closure $protectedIdentity): array
    {
        return [
            TextInput::make('annual_balance')
                ->label(__('organization.leave_types.fields.annual_balance'))
                ->numeric()
                ->default(0)
                ->dehydrateStateUsing(fn ($state) => (int) ($state ?? 0))
                ->required(),

            Select::make('status')
                ->label(__('organization.leave_types.fields.status'))
                ->options(__('organization.statuses'))
                ->default('active')
                ->disabled($protectedIdentity)
                ->required(),

            Toggle::make('is_paid')
                ->label(__('organization.leave_types.fields.is_paid'))
                ->default(true),

            Toggle::make('requires_approval')
                ->label(__('organization.leave_types.fields.requires_approval'))
                ->default(true),
        ];
    }
}
