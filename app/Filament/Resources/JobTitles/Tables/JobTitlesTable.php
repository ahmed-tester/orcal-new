<?php

namespace App\Filament\Resources\JobTitles\Tables;

use App\Enums\GeneralStatus;
use App\Enums\JobTitleScope;
use App\Models\JobTitle;
use App\Services\Employees\JobTitleService;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;

class JobTitlesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('job_code')
                    ->label(__('organization.job_titles.fields.job_code'))
                    ->searchable()
                    ->badge()
                    ->color('gray'),

                TextColumn::make('name')
                    ->label(__('organization.job_titles.fields.name'))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('department.name')
                    ->label(__('organization.job_titles.fields.department'))
                    ->placeholder('—')
                    ->searchable()
                    ->badge()
                    ->color('info'),

                TextColumn::make('parent.name')
                    ->label(__('organization.job_titles.fields.parent'))
                    ->placeholder('-'),

                TextColumn::make('company_display_name')
                    ->label(__('organization.job_titles.fields.company'))
                    ->badge(fn (JobTitle $record) => $record->isGlobal())
                    ->color(fn (JobTitle $record) => $record->isGlobal() ? 'success' : null)
                    ->searchable(query: function ($query, string $search) {
                        $globalDisplay = mb_strtolower(__('organization.job_titles.scope.global_display'));
                        $globalBadge = mb_strtolower(__('organization.job_titles.scope.global_badge'));
                        $needle = mb_strtolower(trim($search));

                        $query->whereHas('company', fn ($q) => $q->where('trade_name', 'like', "%{$search}%"))
                            ->orWhere(function ($q) use ($globalDisplay, $globalBadge, $needle) {
                                if ($needle !== '' && (str_contains($globalDisplay, $needle) || str_contains($globalBadge, $needle))) {
                                    $q->where('is_global', true)->orWhereNull('company_id');
                                }
                            });
                    })
                    ->sortable(),

                TextColumn::make('sort_order')
                    ->label(__('organization.job_titles.fields.sort_order'))
                    ->sortable(),

                TextColumn::make('status')
                    ->label(__('organization.job_titles.fields.status'))
                    ->badge(),
            ])
            ->filters([
                SelectFilter::make('scope')
                    ->label(__('organization.job_titles.fields.scope'))
                    ->options(JobTitleScope::class)
                    ->query(function ($query, array $data) {
                        if (! empty($data['value'])) {
                            $query->forScope($data['value']);
                        }
                    }),

                SelectFilter::make('company_id')
                    ->label(__('organization.job_titles.fields.company'))
                    ->relationship('company', 'trade_name')
                    ->searchable()
                    ->preload(),

                SelectFilter::make('department_id')
                    ->label(__('organization.job_titles.fields.department'))
                    ->relationship('department', 'name')
                    ->searchable()
                    ->preload(),

                SelectFilter::make('status')
                    ->label(__('organization.job_titles.fields.status'))
                    ->options(GeneralStatus::class),
            ])
            ->recordActions([
                // Restore only if the standalone edit route is re-enabled.
                // \Filament\Actions\EditAction::make()->label(__('employees.actions.edit')),
                DeleteAction::make()
                    ->visible(fn (JobTitle $record): bool => JobTitleService::archiveBlockMessage($record) === null),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->label(__('employees.actions.delete_selected'))
                        ->fetchSelectedRecords()
                        ->authorizeIndividualRecords(fn (JobTitle $record): bool => Gate::allows('delete', $record)
                            && JobTitleService::archiveBlockMessage($record) === null),
                ]),
            ]);
    }
}
