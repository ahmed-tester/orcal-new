<?php

namespace App\Filament\Resources\TemporaryEmployees\Pages;

use App\Filament\Resources\TemporaryEmployees\Schemas\TemporaryEmployeeForm;
use App\Filament\Resources\TemporaryEmployees\TemporaryEmployeeResource;
use App\Models\User;
use App\Services\Employees\EmployeeAgeService;
use App\Services\Employees\EmployeeIdentityService;
use App\Services\PhoneService;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class EditTemporaryEmployee extends EditRecord
{
    protected static string $resource = TemporaryEmployeeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()->label(__('employees.actions.delete')),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $employee = $this->record;
        $user = $employee->user;
        $details = $employee->details;

        if ($user) {
            $data['user_name'] = $user->name;
            $data['user_email'] = $user->email;
            $data['user_phone'] = $user->phone;
            $data['roles'] = $user->roles->pluck('name')->toArray();
        }

        if ($details) {
            $data['national_id'] = $details->national_id;
            $data['profession'] = $details->profession;
            $data['address'] = $details->address;
            $data['birth_date'] = $details->birth_date?->format('Y-m-d');
            $data['age'] = EmployeeAgeService::calculateAge($details->birth_date);
        }

        $data['name_en'] = $employee->metadata['name_en'] ?? null;
        $data['registration_source'] = $employee->metadata['registration_source'] ?? 'manual';
        $data['selected_owner_id'] = $employee->metadata['source_owner_id'] ?? null;
        $data['selected_saudi_employee_id'] = $employee->metadata['source_employee_id'] ?? null;
        $data['termination_reason'] = $employee->termination_reason;
        $data['termination_reason_other'] = $employee->termination_reason_other;

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $employee = $this->record;
        $userId = $employee->user_id;

        EmployeeIdentityService::ensureAvailable(
            'national_id',
            $this->form->getRawState()['national_id'] ?? null,
            $employee,
            $userId,
        );

        $this->assertUniqueUserContact($data, $userId);
        $data['metadata'] = $this->mergeMetadata($employee->metadata, $data);

        unset(
            $data['name_en'],
            $data['registration_source'],
            $data['selected_owner_id'],
            $data['selected_saudi_employee_id'],
            $data['days_served'],
            $data['time_since_termination'],
            $data['user_name'],
            $data['user_email'],
            $data['user_phone'],
            $data['user_password'],
            $data['roles'],
        );

        return $data;
    }

    protected function afterSave(): void
    {
        $data = $this->form->getRawState();
        $employee = $this->record;

        if ($employee->user) {
            $this->syncLinkedUser($employee->user, $data);
        }

        $detailsMetadata = $employee->details?->metadata ?? [];
        if (is_string($detailsMetadata)) {
            $detailsMetadata = json_decode($detailsMetadata, true) ?? [];
        }

        if (! empty($data['birth_date'])) {
            $detailsMetadata['age'] = EmployeeAgeService::calculateAge($data['birth_date']);
        } else {
            unset($detailsMetadata['age']);
        }

        $employee->details()->updateOrCreate(
            ['employee_id' => $employee->id],
            [
                'nationality' => 'saudi',
                'national_id' => $data['national_id'] ?? null,
                'profession' => $data['profession'] ?? null,
                'birth_date' => $data['birth_date'] ?? null,
                'metadata' => $detailsMetadata !== [] ? $detailsMetadata : null,
                'address' => $data['address'] ?? null,
            ]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function mergeMetadata(mixed $existing, array $data): array
    {
        $metadata = is_string($existing) ? (json_decode($existing, true) ?? []) : (is_array($existing) ? $existing : []);

        foreach (['name_en', 'termination_reason', 'termination_reason_other'] as $key) {
            if (! array_key_exists($key, $data)) {
                continue;
            }

            $value = is_string($data[$key]) ? trim($data[$key]) : $data[$key];
            if (! empty($value)) {
                $metadata[$key] = $value;
            } else {
                unset($metadata[$key]);
            }
        }

        return $metadata;
    }

    private function assertUniqueUserContact(array $data, ?int $userId): void
    {
        if (! empty($data['user_email'])) {
            $email = trim((string) $data['user_email']);
            if (User::where('email', $email)->where('id', '!=', $userId)->exists()) {
                throw ValidationException::withMessages([
                    'user_email' => __('employees.fields.errors.email_exists'),
                ]);
            }
        }

        if (! empty($data['user_phone'])) {
            $normalizedPhone = PhoneService::normalize($data['user_phone']);
            if ($normalizedPhone && User::where('phone', $normalizedPhone)->where('id', '!=', $userId)->exists()) {
                throw ValidationException::withMessages([
                    'user_phone' => __('validation.unique', ['attribute' => __('employees.fields.phone')]),
                ]);
            }
        }
    }

    private function syncLinkedUser(User $user, array $data): void
    {
        $canManageRoles = TemporaryEmployeeForm::canManageAccountAccess(auth()->user());

        $userUpdate = [
            'name' => $data['user_name'] ?? $user->name,
            'email' => ! empty($data['user_email']) ? trim((string) $data['user_email']) : $user->email,
            'phone' => PhoneService::normalize($data['user_phone'] ?? $user->phone),
        ];

        if ($canManageRoles && ! empty($data['user_password'])) {
            $userUpdate['password'] = Hash::make((string) $data['user_password']);
        }

        $user->update($userUpdate);

        if ($canManageRoles && is_array($data['roles'] ?? null)) {
            $roles = TemporaryEmployeeForm::sanitizeEditableRoles($data['roles']);
            if ($user->hasRole('Super Admin')) {
                $roles[] = 'Super Admin';
            }
            $user->syncRoles(array_values(array_unique($roles)));
        }
    }
}
