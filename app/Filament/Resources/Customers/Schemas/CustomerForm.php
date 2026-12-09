<?php

namespace App\Filament\Resources\Customers\Schemas;

use App\Enums\CustomerType;
use App\Models\Customer;
use App\Services\PhoneService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class CustomerForm
{
    public static function configure(Schema $schema, CustomerType $defaultType = CustomerType::INDIVIDUAL): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make(__('customers.sections.basic_info'))
                    ->description(__('customers.sections.basic_info_desc'))
                    ->icon('heroicon-o-user-group')
                    ->columns(3)
                    ->schema(static::basicFields($defaultType)),

                Section::make(__('customers.sections.contact_info'))
                    ->description(__('customers.sections.contact_info_desc'))
                    ->icon('heroicon-o-phone')
                    ->columns(3)
                    ->schema([
                        ...static::contactFields(),
                        Textarea::make('address')
                            ->label(__('customers.fields.address'))
                            ->rows(2)
                            ->columnSpanFull(),
                        Textarea::make('notes')
                            ->label(__('customers.fields.notes'))
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * Compact modal layout for quick create/edit actions opened from document forms.
     */
    public static function quickManageSchema(Schema $schema, CustomerType $defaultType = CustomerType::INDIVIDUAL): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Grid::make(['default' => 1, 'md' => 3])
                    ->schema([
                        ...static::basicFields($defaultType),
                        ...static::contactFields(),
                    ]),

                Grid::make(['default' => 1, 'md' => 2])
                    ->schema([
                        Textarea::make('address')
                            ->label(__('customers.fields.address'))
                            ->rows(2),
                        Textarea::make('notes')
                            ->label(__('customers.fields.notes'))
                            ->rows(2),
                    ]),
            ]);
    }

    /** @param class-string<Model> $documentModel */
    public static function makeSelect(
        string $label,
        string $documentModel,
        CustomerType $defaultType = CustomerType::INDIVIDUAL,
    ): Select {
        $canUseDocument = fn (?Model $record): bool => Gate::allows('viewAny', $documentModel)
            && ($record ? Gate::allows('update', $record) : Gate::allows('create', $documentModel));
        $canCreate = fn (?Model $record): bool => $canUseDocument($record)
            && Gate::allows('create', Customer::class);
        $canEdit = function (Select $component, ?Model $record) use ($canUseDocument): bool {
            $customer = $component->getSelectedRecord();

            return $customer instanceof Customer && $canUseDocument($record) && Gate::allows('update', $customer);
        };

        return Select::make('customer_id')
            ->label($label)
            ->relationship('customer', 'name')
            ->searchable()
            ->preload()
            ->createOptionAction(fn (Action $action): Action => $action
                ->visible($canCreate)
                ->authorize($canCreate)
                ->modalHeading(__('customers.actions.create'))
                ->modalIcon('heroicon-o-user-plus')
                ->modalWidth('4xl'))
            ->createOptionForm(fn (Schema $schema): Schema => static::quickManageSchema($schema, $defaultType))
            ->createOptionUsing(function (array $data, ?Model $record) use ($canCreate): int {
                abort_unless($canCreate($record), 403);

                $customer = Customer::create($data);

                Notification::make()
                    ->title(__('customers.actions.created'))
                    ->success()
                    ->send();

                return $customer->id;
            })
            ->editOptionAction(fn (Action $action): Action => $action
                ->visible($canEdit)
                ->authorize($canEdit)
                ->modalHeading(__('customers.actions.edit'))
                ->modalDescription(fn (): string => __('customers.actions.edit_shared_description'))
                ->modalIcon('heroicon-o-user-circle')
                ->modalWidth('4xl'))
            ->editOptionForm(fn (Schema $schema): Schema => static::quickManageSchema($schema))
            ->updateOptionUsing(function (array $data, Schema $schema, ?Model $record) use ($canUseDocument): void {
                $customer = $schema->getRecord();
                abort_unless($customer instanceof Customer && $canUseDocument($record) && Gate::allows('update', $customer), 403);

                $customer->update($data);

                Notification::make()
                    ->title(__('customers.actions.updated'))
                    ->success()
                    ->send();
            });
    }

    /**
     * @return array<int, Component>
     */
    private static function basicFields(CustomerType $defaultType): array
    {
        return [
            Select::make('customer_type')
                ->label(__('customers.fields.customer_type'))
                ->options(CustomerType::class)
                ->default($defaultType)
                ->live()
                ->required(),

            TextInput::make('name')
                ->label(__('customers.fields.name'))
                ->required()
                ->maxLength(255),

            Select::make('status')
                ->label(__('customers.fields.status'))
                ->options(__('customers.statuses'))
                ->default('active')
                ->required(),

            TextInput::make('national_id')
                ->label(__('customers.fields.national_id'))
                ->maxLength(50)
                ->visible(fn (callable $get) => in_array($get('customer_type'), ['individual', 'other', CustomerType::INDIVIDUAL, CustomerType::OTHER, null], true)),

            TextInput::make('commercial_registration_number')
                ->label(__('customers.fields.cr_number'))
                ->maxLength(50)
                ->visible(fn (callable $get) => in_array($get('customer_type'), ['company', 'establishment', 'government', 'other', CustomerType::COMPANY, CustomerType::ESTABLISHMENT, CustomerType::GOVERNMENT, CustomerType::OTHER], true)),

            TextInput::make('tax_number')
                ->label(__('customers.fields.tax_number'))
                ->maxLength(50),
        ];
    }

    /**
     * @return array<int, Component>
     */
    private static function contactFields(): array
    {
        return [
            PhoneService::makeFormField('phone', __('customers.fields.phone')),

            TextInput::make('email')
                ->label(__('customers.fields.email'))
                ->email()
                ->maxLength(255),

            TextInput::make('city')
                ->label(__('customers.fields.city'))
                ->maxLength(100),
        ];
    }
}
