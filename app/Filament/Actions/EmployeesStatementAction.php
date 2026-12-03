<?php

namespace App\Filament\Actions;

use App\Models\Company;
use App\Services\CompanyFormService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;

class EmployeesStatementAction
{
    public static function make(string $defaultStatementType = 'all', string $defaultNationality = 'all'): Action
    {
        return Action::make('print_statement')
            ->label(__('employees.statement.action_label'))
            ->icon('heroicon-o-printer')
            ->color('warning')
            ->modalHeading(__('employees.statement.modal_heading'))
            ->modalDescription(__('employees.statement.modal_description'))
            ->modalSubmitActionLabel(__('employees.statement.modal_submit'))
            ->form([
                Select::make('statement_type')
                    ->label(__('employees.statement.statement_type'))
                    ->options(__('employees.statement.types'))
                    ->default($defaultStatementType)
                    ->live()
                    ->afterStateUpdated(function ($state, callable $get, callable $set): void {
                        if (in_array($state, ['employees_only', 'dual_only'], true)) {
                            $currentNationality = $get('nationality');
                            if ($currentNationality === 'owners_only') {
                                $set('nationality', 'all');
                            } elseif ($currentNationality === 'saudi_and_owners') {
                                $set('nationality', 'saudi');
                            }
                        }
                    })
                    ->required(),

                Select::make('nationality')
                    ->label(__('employees.statement.nationality'))
                    ->options(function (callable $get): array {
                        $options = __('employees.statement.nationalities');
                        if ($get('statement_type') !== 'all') {
                            unset($options['owners_only'], $options['saudi_and_owners']);
                        }

                        return $options;
                    })
                    ->default($defaultNationality)
                    ->visible(fn ($get) => in_array($get('statement_type'), ['all', 'employees_only', 'dual_only']))
                    ->required(),

                Select::make('company_id')
                    ->label(__('employees.statement.company'))
                    ->options(function () {
                        $user = auth()->user();
                        $query = Company::query();
                        if ($user && ! $user->isSuperAdmin()) {
                            $ids = CompanyFormService::getAuthorizedCompanyIds($user);
                            if (! empty($ids)) {
                                $query->whereIn('id', $ids);
                            }
                        }

                        return ['all' => __('employees.statement.all_authorized_companies')] + $query->orderBy('trade_name')->pluck('trade_name', 'id')->toArray();
                    })
                    ->default('all')
                    ->searchable()
                    ->required(),

                Select::make('status')
                    ->label(__('employees.statement.status'))
                    ->options(__('employees.statement.statuses'))
                    ->default('all')
                    ->required(),

                Select::make('export_mode')
                    ->label(__('employees.statement.export_mode'))
                    ->options(__('employees.statement.modes'))
                    ->default('print')
                    ->required(),
            ])
            ->action(function (array $data, $livewire): void {
                $params = array_filter($data, fn ($v) => ! is_null($v) && $v !== '');
                $url = route('exports.employees-statement', $params);
                $livewire->js("window.open('{$url}', '_blank')");
            });
    }
}
