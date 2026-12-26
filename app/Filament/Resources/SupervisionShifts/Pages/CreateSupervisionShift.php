<?php

namespace App\Filament\Resources\SupervisionShifts\Pages;

use App\Filament\Resources\SupervisionShifts\Pages\Concerns\InteractsWithRotationSchedule;
use App\Filament\Resources\SupervisionShifts\SupervisionShiftResource;
use App\Services\Tasks\Supervision\SupervisionShiftPersistenceService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateSupervisionShift extends CreateRecord
{
    use InteractsWithRotationSchedule;

    protected static string $resource = SupervisionShiftResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return SupervisionShiftPersistenceService::create(
            auth()->user(),
            $this->buildRotationPersistencePayload($data)
        );
    }
}
