<?php

namespace App\Filament\Resources\SupervisionShifts\Pages;

use App\Filament\Resources\SupervisionShifts\Pages\Concerns\InteractsWithRotationSchedule;
use App\Filament\Resources\SupervisionShifts\SupervisionShiftResource;
use App\Models\SupervisionShift;
use App\Services\Tasks\Supervision\SupervisionShiftPersistenceService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditSupervisionShift extends EditRecord
{
    use InteractsWithRotationSchedule;

    protected static string $resource = SupervisionShiftResource::class;

    protected function afterFill(): void
    {
        if ($this->record instanceof SupervisionShift && $this->record->isValidRotationSchedule()) {
            $this->hydratePreviewFromRecord($this->record);
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('print')
                ->label(__('tasks.supervision_shifts.actions.print_shift'))
                ->icon('heroicon-o-printer')
                ->color('info')
                ->url(fn ($record) => route('supervision-shifts.print', $record))
                ->openUrlInNewTab(),
            DeleteAction::make()
                ->action(function (SupervisionShift $record): void {
                    SupervisionShiftPersistenceService::delete(auth()->user(), $record);
                    $this->redirect(SupervisionShiftResource::getUrl('index'));
                }),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if ($record instanceof SupervisionShift && $record->isValidRotationSchedule()) {
            $updated = SupervisionShiftPersistenceService::update(
                auth()->user(),
                $record,
                $this->buildRotationPersistencePayload($data, includeVersion: true)
            );
            $this->hydratePreviewFromRecord($updated);

            return $updated;
        }

        return SupervisionShiftPersistenceService::updateLegacy(auth()->user(), $record, $data);
    }
}
