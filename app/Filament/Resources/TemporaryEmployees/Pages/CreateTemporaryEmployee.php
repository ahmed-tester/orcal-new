<?php

namespace App\Filament\Resources\TemporaryEmployees\Pages;

use App\Enums\EmploymentType;
use App\Enums\UserType;
use App\Filament\Resources\TemporaryEmployees\Schemas\TemporaryEmployeeForm;
use App\Filament\Resources\TemporaryEmployees\TemporaryEmployeeResource;
use App\Models\Branch;
use App\Models\EmployeeDetail;
use App\Models\User;
use App\Services\Employees\EmployeeAgeService;
use App\Services\Employees\EmployeeIdentityService;
use App\Services\PhoneService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateTemporaryEmployee extends CreateRecord
{
    protected static string $resource = TemporaryEmployeeResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $rawState = $this->form->getRawState();
        $registrationSource = (string) ($data['registration_source'] ?? $rawState['registration_source'] ?? 'manual');
        $nationalId = $rawState['national_id'] ?? null;
        $canManageRoles = TemporaryEmployeeForm::canManageAccountAccess(auth()->user());

        $metadata = $this->buildMetadata($data, $registrationSource);
        $data['user_id'] = $this->resolveUserId(
            $data,
            $rawState,
            $registrationSource,
            $nationalId,
            $metadata,
            $canManageRoles,
        );

        $data['employment_type'] = EmploymentType::TEMPORARY->value;
        $data['metadata'] = $metadata;
        $data = $this->resolveCompanyFromBranch($data);

        unset(
            $data['registration_source'],
            $data['selected_owner_id'],
            $data['selected_saudi_employee_id'],
            $data['name_en'],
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

    protected function afterCreate(): void
    {
        $data = $this->form->getRawState();

        EmployeeDetail::create([
            'employee_id' => $this->record->id,
            'nationality' => 'saudi',
            'national_id' => $data['national_id'] ?? null,
            'profession' => $data['profession'] ?? null,
            'birth_date' => $data['birth_date'] ?? null,
            'metadata' => ! empty($data['birth_date'])
                ? ['age' => EmployeeAgeService::calculateAge($data['birth_date'])]
                : null,
            'address' => $data['address'] ?? null,
        ]);

        if (
            TemporaryEmployeeForm::canManageAccountAccess(auth()->user())
            && is_array($data['roles'] ?? null)
            && $data['roles'] !== []
            && $this->record->user
        ) {
            $roles = TemporaryEmployeeForm::sanitizeEditableRoles($data['roles']);
            if ($roles !== []) {
                if ($this->record->user->hasRole('Super Admin')) {
                    $roles[] = 'Super Admin';
                }

                $this->record->user->syncRoles($roles);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMetadata(array $data, string $registrationSource): array
    {
        $metadata = $data['metadata'] ?? [];
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true) ?? [];
        }

        $metadata['registration_source'] = $registrationSource;

        if (! empty($data['name_en'])) {
            $metadata['name_en'] = trim((string) $data['name_en']);
        }
        if (! empty($data['termination_reason'])) {
            $metadata['termination_reason'] = $data['termination_reason'];
        }
        if (! empty($data['termination_reason_other'])) {
            $metadata['termination_reason_other'] = $data['termination_reason_other'];
        }

        return $metadata;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function resolveUserId(
        array $data,
        array $rawState,
        string $registrationSource,
        ?string $nationalId,
        array &$metadata,
        bool $canManageRoles,
    ): int {
        $selectedOwnerId = $data['selected_owner_id'] ?? $rawState['selected_owner_id'] ?? null;
        if ($registrationSource === 'from_owner' && ! empty($selectedOwnerId)) {
            return $this->attachFromOwner($selectedOwnerId, $data, $nationalId, $metadata, $canManageRoles);
        }

        $selectedSaudiEmployeeId = $data['selected_saudi_employee_id'] ?? $rawState['selected_saudi_employee_id'] ?? null;
        if ($registrationSource === 'from_saudi_employee' && ! empty($selectedSaudiEmployeeId)) {
            return $this->attachFromSaudiEmployee($selectedSaudiEmployeeId, $data, $nationalId, $metadata, $canManageRoles);
        }

        return $this->resolveManualUser($data, $nationalId, $canManageRoles);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function attachFromOwner(
        mixed $ownerId,
        array $data,
        ?string $nationalId,
        array &$metadata,
        bool $canManageRoles,
    ): int {
        $owner = TemporaryEmployeeForm::authorizedOwnerQuery()->with('user')->find($ownerId);
        if (! $owner || ! $owner->user) {
            throw ValidationException::withMessages([
                'selected_owner_id' => __('employees.fields.errors.owner_data_unavailable'),
            ]);
        }

        EmployeeIdentityService::ensureAvailable('national_id', $nationalId, sharedUserId: $owner->user->id);
        $metadata['source_owner_id'] = $owner->id;
        $this->updateLinkedUser($owner->user, $data, $canManageRoles);

        return $owner->user->id;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function attachFromSaudiEmployee(
        mixed $employeeId,
        array $data,
        ?string $nationalId,
        array &$metadata,
        bool $canManageRoles,
    ): int {
        $employee = TemporaryEmployeeForm::authorizedSaudiEmployeeQuery()->with('user')->find($employeeId);
        if (! $employee || ! $employee->user) {
            throw ValidationException::withMessages([
                'selected_saudi_employee_id' => __('employees.fields.errors.saudi_employee_data_unavailable'),
            ]);
        }

        EmployeeIdentityService::ensureAvailable('national_id', $nationalId, sharedUserId: $employee->user->id);
        $metadata['source_employee_id'] = $employee->id;
        $this->updateLinkedUser($employee->user, $data, $canManageRoles);

        return $employee->user->id;
    }

    private function resolveManualUser(array $data, ?string $nationalId, bool $canManageRoles): int
    {
        $email = ! empty($data['user_email'])
            ? trim((string) $data['user_email'])
            : ('temp_'.($nationalId ?? uniqid()).'@orcal.sa');

        $normalizedPhone = PhoneService::normalize($data['user_phone'] ?? null);

        $existingUser = User::where('email', $email)
            ->when($normalizedPhone, fn ($q) => $q->orWhere('phone', $normalizedPhone))
            ->first();

        EmployeeIdentityService::ensureAvailable('national_id', $nationalId, sharedUserId: $existingUser?->id);

        if ($existingUser) {
            return $existingUser->id;
        }

        $password = ($canManageRoles && ! empty($data['user_password']))
            ? (string) $data['user_password']
            : Str::random(24);

        $user = User::create([
            'name' => $data['user_name'] ?? 'Temporary Employee',
            'email' => $email,
            'phone' => $normalizedPhone,
            'password' => Hash::make($password),
            'user_type' => UserType::SAUDI_EMPLOYEE,
            'status' => 'active',
        ]);

        return $user->id;
    }

    private function updateLinkedUser(User $user, array $data, bool $canManageRoles): void
    {
        $updates = array_filter([
            'name' => $data['user_name'] ?? null,
            'email' => ! empty($data['user_email']) ? trim((string) $data['user_email']) : null,
            'phone' => ! empty($data['user_phone']) ? PhoneService::normalize($data['user_phone']) : null,
        ]);

        if ($canManageRoles && ! empty($data['user_password'])) {
            $updates['password'] = Hash::make((string) $data['user_password']);
        }

        if ($updates !== []) {
            $user->update($updates);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function resolveCompanyFromBranch(array $data): array
    {
        if (empty($data['company_id']) && ! empty($data['branch_id'])) {
            $branch = Branch::find($data['branch_id']);
            if ($branch) {
                $data['company_id'] = $branch->company_id;
            }
        }

        return $data;
    }
}
