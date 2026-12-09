<?php

namespace App\Services\Invoices;

use App\Enums\GeneralStatus;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceType;
use App\Models\User;
use App\Services\CompanyFormService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class InvoiceTypeService
{
    /**
     * Fields editable from the invoice type forms.
     *
     * @var array<int, string>
     */
    public const EDITABLE_FIELDS = ['company_id', 'name', 'code', 'status', 'description'];

    /**
     * Per-request cache of loaded invoice types keyed by ID.
     *
     * @var array<int, ?InvoiceType>
     */
    private static array $cache = [];

    /**
     * @return array<int, string>
     */
    public static function optionsForCompany(
        mixed $companyId,
        bool $onlyActive = true,
        ?int $includeId = null,
        ?User $user = null,
    ): array {
        $user ??= auth()->user();

        if ($user === null) {
            return [];
        }

        $query = InvoiceType::query();

        if (filled($companyId)) {
            $cid = (int) $companyId;

            if (! $user->isSuperAdmin() && ! in_array($cid, CompanyFormService::getAuthorizedCompanyIds($user), true)) {
                return [];
            }

            $query->where(function ($q) use ($cid): void {
                $q->where('company_id', $cid)
                    ->orWhereNull('company_id');
            });
        } else {
            static::visibleTo($query, $user);
        }

        $query->when($onlyActive, function ($q) use ($includeId): void {
            $q->where(function ($inner) use ($includeId): void {
                $inner->where('status', GeneralStatus::ACTIVE->value);

                if ($includeId !== null) {
                    $inner->orWhere('id', $includeId);
                }
            });
        });

        return $query->orderBy('name')->pluck('name', 'id')->all();
    }

    public static function visibleTo(Builder $query, ?User $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperAdmin()) {
            return $query;
        }

        $companyIds = CompanyFormService::getAuthorizedCompanyIds($user);

        return $query->where(fn (Builder $scope) => $scope->whereIn('company_id', $companyIds)->orWhereNull('company_id'));
    }

    /**
     * @return array<int, string>
     */
    public static function companySelectOptions(?User $user = null): array
    {
        $user ??= auth()->user();

        if ($user === null) {
            return [];
        }

        $query = Company::query()->orderBy('trade_name');

        if (! $user->isSuperAdmin()) {
            $authorizedIds = CompanyFormService::getAuthorizedCompanyIds($user);

            if ($authorizedIds === []) {
                return [];
            }

            $query->whereIn('id', $authorizedIds);
        }

        return $query->pluck('trade_name', 'id')->all();
    }

    public static function isSelectableForCompany(
        InvoiceType $invoiceType,
        mixed $companyId,
        ?int $savedInvoiceTypeId = null,
    ): bool {
        $isActiveOrSaved = $invoiceType->status === GeneralStatus::ACTIVE
            || ($savedInvoiceTypeId !== null && (int) $invoiceType->id === $savedInvoiceTypeId);

        if (! $isActiveOrSaved) {
            return false;
        }

        if ($invoiceType->company_id === null) {
            return true;
        }

        if (blank($companyId)) {
            return true;
        }

        return (int) $invoiceType->company_id === (int) $companyId;
    }

    public static function isValidSelectionForInvoice(
        mixed $invoiceTypeId,
        mixed $companyId,
        ?int $savedInvoiceTypeId = null,
        ?User $user = null,
    ): bool {
        if (blank($invoiceTypeId)) {
            return true;
        }

        $user ??= auth()->user();
        if ($user === null) {
            return false;
        }

        $invoiceType = static::load((int) $invoiceTypeId);
        if ($invoiceType === null) {
            return false;
        }

        if (
            $invoiceType->company_id !== null
            && ! $user->isSuperAdmin()
            && ! in_array((int) $invoiceType->company_id, CompanyFormService::getAuthorizedCompanyIds($user), true)
        ) {
            return false;
        }

        if (
            filled($companyId)
            && $invoiceType->company_id !== null
            && (int) $invoiceType->company_id !== (int) $companyId
        ) {
            return false;
        }

        return $invoiceType->status === GeneralStatus::ACTIVE
            || ($savedInvoiceTypeId !== null && (int) $invoiceType->id === $savedInvoiceTypeId);
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public static function create(array $data, ?Invoice $invoice = null): InvoiceType
    {
        if (! static::canCreate($invoice)) {
            throw new AuthorizationException;
        }

        return static::createFromCatalog($data);
    }

    public static function createFromCatalog(array $data): InvoiceType
    {
        if (! static::canCreateFromCatalog()) {
            throw new AuthorizationException;
        }

        $companyId = static::assertCompanyAllowed($data['company_id'] ?? null);
        $invoiceType = InvoiceType::create(static::normalize($data, $companyId));
        static::$cache[$invoiceType->id] = $invoiceType;

        return $invoiceType;
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public static function update(InvoiceType $invoiceType, array $data, ?Invoice $invoice = null): InvoiceType
    {
        if (! static::canUpdate($invoiceType, $invoice)) {
            throw new AuthorizationException;
        }

        return static::updateFromCatalog($invoiceType, $data);
    }

    public static function updateFromCatalog(InvoiceType $invoiceType, array $data): InvoiceType
    {
        if (! static::canUpdateFromCatalog($invoiceType)) {
            throw new AuthorizationException;
        }

        $merged = array_replace(static::formData($invoiceType), $data);
        $companyId = static::assertCompanyAllowed($merged['company_id'] ?? null);
        $invoiceType->update(static::normalize($merged, $companyId));
        static::$cache[$invoiceType->id] = $invoiceType;

        return $invoiceType;
    }

    public static function findEditable(mixed $invoiceTypeId, ?Invoice $invoice): ?InvoiceType
    {
        if (blank($invoiceTypeId)) {
            return null;
        }

        $invoiceType = static::load((int) $invoiceTypeId);

        return $invoiceType !== null && static::canUpdate($invoiceType, $invoice) ? $invoiceType : null;
    }

    /**
     * @throws AuthorizationException
     */
    public static function findEditableOrFail(mixed $invoiceTypeId, ?Invoice $invoice): InvoiceType
    {
        return static::findEditable($invoiceTypeId, $invoice) ?? throw new AuthorizationException;
    }

    /**
     * @return array<string, mixed>
     */
    public static function formData(InvoiceType $invoiceType): array
    {
        return Arr::only($invoiceType->attributesToArray(), static::EDITABLE_FIELDS);
    }

    public static function canManageGlobal(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user !== null && $user->isSuperAdmin();
    }

    public static function canCreate(?Invoice $invoice): bool
    {
        $user = auth()->user();

        return $user !== null && static::canUseInvoiceForm($user, $invoice) && static::canCreateFromCatalog();
    }

    public static function canCreateFromCatalog(): bool
    {
        $user = auth()->user();

        if ($user === null || ! $user->can('create', InvoiceType::class)) {
            return false;
        }

        return static::canManageGlobal($user) || CompanyFormService::getAuthorizedCompanyIds($user) !== [];
    }

    public static function canUpdate(InvoiceType $invoiceType, ?Invoice $invoice): bool
    {
        $user = auth()->user();

        return $user !== null && static::canUseInvoiceForm($user, $invoice) && static::canUpdateFromCatalog($invoiceType);
    }

    public static function canUpdateFromCatalog(InvoiceType $invoiceType): bool
    {
        $user = auth()->user();

        if ($user === null || ! $user->can('update', $invoiceType)) {
            return false;
        }

        if ($invoiceType->company_id === null) {
            return static::canManageGlobal($user);
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        return in_array((int) $invoiceType->company_id, CompanyFormService::getAuthorizedCompanyIds($user), true);
    }

    private static function canUseInvoiceForm(User $user, ?Invoice $invoice): bool
    {
        return $user->can('viewAny', Invoice::class)
            && ($invoice ? $user->can('update', $invoice) : $user->can('create', Invoice::class));
    }

    public static function clearCache(): void
    {
        static::$cache = [];
    }

    private static function load(int $id): ?InvoiceType
    {
        if (! array_key_exists($id, static::$cache)) {
            static::$cache[$id] = InvoiceType::find($id);
        }

        return static::$cache[$id];
    }

    /**
     * @throws AuthorizationException
     * @throws ValidationException
     */
    private static function assertCompanyAllowed(mixed $companyId, ?User $user = null): ?int
    {
        $user ??= auth()->user();

        if (blank($companyId)) {
            if (! static::canManageGlobal($user)) {
                throw new AuthorizationException;
            }

            return null;
        }

        $id = (int) $companyId;

        if ($user === null || (! $user->isSuperAdmin() && ! in_array($id, CompanyFormService::getAuthorizedCompanyIds($user), true))) {
            throw new AuthorizationException;
        }

        if (! Company::whereKey($id)->exists()) {
            throw ValidationException::withMessages([
                'company_id' => __('invoices.type_actions.invalid_company'),
            ]);
        }

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private static function normalize(array $data, ?int $companyId): array
    {
        $code = isset($data['code']) ? trim((string) $data['code']) : null;
        $description = isset($data['description']) ? trim((string) $data['description']) : null;
        $rawStatus = $data['status'] ?? GeneralStatus::ACTIVE->value;

        $status = $rawStatus instanceof GeneralStatus
            ? $rawStatus->value
            : (GeneralStatus::tryFrom((string) $rawStatus)?->value ?? GeneralStatus::ACTIVE->value);

        return [
            'company_id' => $companyId,
            'name' => trim((string) ($data['name'] ?? '')),
            'code' => $code !== '' ? $code : null,
            'status' => $status,
            'description' => $description !== '' ? $description : null,
        ];
    }
}
