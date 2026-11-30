<?php

namespace App\Filament\Resources\Companies\Pages;

use App\Filament\Resources\Companies\CompanyResource;
use App\Models\Company;
use App\Services\CompanyDeletionService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;

class EditCompany extends EditRecord
{
    protected static string $resource = CompanyResource::class;

    protected string $view = 'filament.resources.companies.pages.edit-company';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('print')
                ->label(__('organization.companies.actions.print'))
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->url(fn () => route('companies.print', $this->record))
                ->openUrlInNewTab(),
            DeleteAction::make()
                ->using(function (Company $record, DeleteAction $action): bool {
                    try {
                        if (! CompanyDeletionService::deleteIfEmpty($record)) {
                            Notification::make()
                                ->danger()
                                ->title(__('organization.companies.errors.cannot_delete_title'))
                                ->body(__('organization.companies.errors.cannot_delete_linked'))
                                ->persistent()
                                ->send();

                            $action->halt();
                        }

                        return true;
                    } catch (QueryException $e) {
                        if ((string) $e->getCode() === '23000' || str_contains($e->getMessage(), '1451')) {
                            Notification::make()
                                ->danger()
                                ->title(__('organization.companies.errors.cannot_delete_title'))
                                ->body(__('organization.companies.errors.cannot_delete_linked'))
                                ->persistent()
                                ->send();

                            $action->halt();
                        }

                        throw $e;
                    }
                }),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return array_map(fn ($value) => $value === '' ? null : $value, $data);
    }

    /**
     * Calculate human-readable duration between employment and termination / now in Arabic.
     */
    public static function calculateDuration(?string $employmentDate, ?string $terminationDate = null): string
    {
        if (! $employmentDate) {
            return '—';
        }

        try {
            $start = Carbon::parse($employmentDate);
            $end = $terminationDate ? Carbon::parse($terminationDate) : now();

            if ($start->gt($end)) {
                return '0 يوم';
            }

            $diff = $start->diff($end);
            $years = $diff->y;
            $months = $diff->m;
            $days = $diff->d;

            $parts = [];
            if ($years > 0) {
                if ($years == 1) {
                    $parts[] = 'سنة';
                } elseif ($years == 2) {
                    $parts[] = 'سنتان';
                } elseif ($years >= 3 && $years <= 10) {
                    $parts[] = "{$years} سنوات";
                } else {
                    $parts[] = "{$years} سنة";
                }
            }

            if ($months > 0) {
                if ($months == 1) {
                    $parts[] = 'شهر';
                } elseif ($months == 2) {
                    $parts[] = 'شهران';
                } elseif ($months >= 3 && $months <= 10) {
                    $parts[] = "{$months} أشهر";
                } else {
                    $parts[] = "{$months} شهر";
                }
            }

            if (empty($parts)) {
                return $days > 0 ? "{$days} يوم" : 'أقل من شهر';
            }

            return implode(' و ', $parts);
        } catch (\Throwable $e) {
            return '—';
        }
    }

    /**
     * Get owners belonging to the current company only.
     */
    public function getCompanyOwnersProperty(): Collection
    {
        return $this->record->owners()->with('user')->orderBy('id', 'desc')->get();
    }
}
