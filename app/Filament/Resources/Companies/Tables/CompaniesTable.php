<?php

namespace App\Filament\Resources\Companies\Tables;

use App\Enums\GeneralStatus;
use App\Models\Company;
use App\Services\CompanyDeletionService;
use App\Services\PhoneService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;

class CompaniesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('logo')
                    ->label(__('organization.companies.fields.logo'))
                    ->circular()
                    ->disk('public')
                    ->defaultImageUrl(fn ($record) => 'https://ui-avatars.com/api/?name='.urlencode(mb_substr($record->trade_name ?? 'C', 0, 2)).'&background=1a4478&color=ffffff'),

                TextColumn::make('company_number')
                    ->label(__('organization.companies.fields.company_number'))
                    ->searchable()
                    ->sortable()
                    ->badge()
                    ->color('gray'),

                TextColumn::make('trade_name')
                    ->label(__('organization.companies.fields.trade_name'))
                    ->searchable()
                    ->sortable()
                    ->description(fn ($record) => ($record->trade_name_en ? $record->trade_name_en.' | ' : '').($record->phone ? '📱 '.PhoneService::format($record->phone) : '').($record->email ? ' | ✉️ '.$record->email : '')),

                TextColumn::make('branches_count')
                    ->counts('branches')
                    ->label(__('organization.companies.fields.branches_count'))
                    ->badge()
                    ->color('info')
                    ->sortable(),

                TextColumn::make('commercial_registration_number')
                    ->label(__('organization.companies.fields.cr_number'))
                    ->searchable()
                    ->copyable()
                    ->icon('heroicon-m-document-text'),

                TextColumn::make('commercial_registration_expiry')
                    ->label(__('organization.companies.fields.cr_expiry_date'))
                    ->date('Y-m-d')
                    ->sortable()
                    ->badge()
                    ->color(function ($state) {
                        if (! $state) {
                            return 'gray';
                        }
                        $days = (int) Carbon::today()->diffInDays(Carbon::parse($state), false);

                        return match (true) {
                            $days < 0 || $days <= 30 => 'danger',
                            $days <= 90 => 'warning',
                            default => 'success',
                        };
                    })
                    ->icon(function ($state) {
                        if (! $state) {
                            return null;
                        }
                        $days = (int) Carbon::today()->diffInDays(Carbon::parse($state), false);

                        return match (true) {
                            $days < 0 => 'heroicon-m-x-circle',
                            $days <= 30 => 'heroicon-m-exclamation-triangle',
                            $days <= 90 => 'heroicon-m-clock',
                            default => 'heroicon-m-check-circle',
                        };
                    })
                    ->description(function ($state) {
                        if (! $state) {
                            return null;
                        }
                        $days = (int) Carbon::today()->diffInDays(Carbon::parse($state), false);

                        return match (true) {
                            $days < 0 => 'منتهي منذ '.abs($days).' يوم',
                            $days == 0 => 'ينتهي اليوم',
                            default => 'متبقي '.$days.' يوم',
                        };
                    }),

                TextColumn::make('status')
                    ->label(__('organization.companies.fields.status'))
                    ->badge(),
            ])
            ->filters([

                SelectFilter::make('status')
                    ->label(__('organization.companies.fields.status'))
                    ->options(GeneralStatus::class),
            ])
            ->recordActions([
                Action::make('print')
                    ->label(__('organization.companies.actions.print'))
                    ->tooltip(__('organization.companies.actions.print_tooltip'))
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->url(fn ($record) => route('companies.print', $record))
                    ->openUrlInNewTab(),
                EditAction::make()->label(__('employees.actions.edit')),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->label(__('employees.actions.delete_selected'))
                        ->using(function (Collection $records, DeleteBulkAction $action): void {
                            $blockedCount = 0;

                            $records->each(function (Company $record) use ($action, &$blockedCount): void {
                                try {
                                    if (! CompanyDeletionService::deleteIfEmpty($record)) {
                                        $blockedCount++;
                                        $action->reportBulkProcessingFailure();
                                    }
                                } catch (QueryException $e) {
                                    if ((string) $e->getCode() === '23000' || str_contains($e->getMessage(), '1451')) {
                                        $blockedCount++;
                                        $action->reportBulkProcessingFailure();

                                        return;
                                    }

                                    throw $e;
                                }
                            });

                            if ($blockedCount > 0) {
                                Notification::make()
                                    ->danger()
                                    ->title(__('organization.companies.errors.cannot_delete_title'))
                                    ->body(__('organization.companies.errors.cannot_delete_linked'))
                                    ->persistent()
                                    ->send();
                            }
                        }),
                ]),
            ]);
    }
}
