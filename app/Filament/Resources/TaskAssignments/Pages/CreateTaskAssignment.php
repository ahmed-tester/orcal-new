<?php

namespace App\Filament\Resources\TaskAssignments\Pages;

use App\Filament\Resources\TaskAssignments\TaskAssignmentResource;
use App\Services\Tasks\TaskAssignmentBulkCreationService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateTaskAssignment extends CreateRecord
{
    protected static string $resource = TaskAssignmentResource::class;

    protected int $createdAssignmentsCount = 1;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            $assignments = TaskAssignmentBulkCreationService::create($data);
        } catch (ValidationException $exception) {
            $prefixedErrors = [];
            foreach ($exception->errors() as $key => $messages) {
                $prefixedKey = str_starts_with($key, 'data.') ? $key : 'data.'.$key;
                $prefixedErrors[$prefixedKey] = $messages;
            }

            throw ValidationException::withMessages($prefixedErrors);
        }

        $this->createdAssignmentsCount = $assignments->count();

        return $assignments->first();
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        if ($this->createdAssignmentsCount > 1) {
            return __('tasks.notifications.bulk_created_title', [
                'count' => $this->createdAssignmentsCount,
            ]);
        }

        return parent::getCreatedNotificationTitle();
    }

    protected function getRedirectUrl(): string
    {
        if ($this->createdAssignmentsCount > 1) {
            return static::getResource()::getUrl('detailed');
        }

        return parent::getRedirectUrl();
    }
}
