<?php

namespace App\Services\AI\Security;

use App\Models\Company;

/**
 * Resolves a target company for Smart Import strictly within the actor's authorized scope.
 * Never falls back to Company::first() and never leaks existence of unauthorized companies.
 */
final class SmartImportCompanyResolver
{
    /**
     * @param  array<string, mixed>  $arguments
     */
    public function resolve(
        SmartImportUserContext $context,
        array $arguments,
        bool $required = true,
    ): SmartImportCompanyResolution {
        if (! $context->isActive) {
            return SmartImportCompanyResolution::fail(
                'inactive_user',
                'User account is not active.',
            );
        }

        // 1. Explicit company_id
        if (array_key_exists('company_id', $arguments) && $arguments['company_id'] !== null && $arguments['company_id'] !== '') {
            if (filter_var($arguments['company_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                return SmartImportCompanyResolution::fail(
                    'invalid_company_id',
                    'Invalid company_id provided.',
                );
            }

            $companyId = (int) $arguments['company_id'];
            if (! $context->canAccessCompany($companyId)) {
                return SmartImportCompanyResolution::fail(
                    'company_out_of_scope',
                    'The specified company is outside your authorized scope.',
                );
            }

            if (! Company::query()->whereKey($companyId)->exists()) {
                return SmartImportCompanyResolution::fail(
                    'company_not_found',
                    'The specified company was not found.',
                );
            }

            return SmartImportCompanyResolution::ok($companyId);
        }

        // 2. Explicit company_name (strictly scoped to accessible companies)
        $companyName = isset($arguments['company_name']) ? trim((string) $arguments['company_name']) : '';
        if ($companyName !== '') {
            if (! $context->isSuperAdmin && $context->accessibleCompanyIds === []) {
                return SmartImportCompanyResolution::fail(
                    'company_out_of_scope',
                    'No accessible companies are available for this user.',
                );
            }

            $baseQuery = Company::query()
                ->when(! $context->isSuperAdmin, fn ($q) => $q->whereIn('id', $context->accessibleCompanyIds));

            $exactMatches = (clone $baseQuery)
                ->where(function ($q) use ($companyName): void {
                    $q->where('trade_name', $companyName)
                        ->orWhere('legal_name', $companyName);
                })
                ->limit(2)
                ->pluck('id')
                ->all();

            if (count($exactMatches) === 1) {
                return SmartImportCompanyResolution::ok((int) $exactMatches[0]);
            }

            if (count($exactMatches) > 1) {
                return SmartImportCompanyResolution::fail(
                    'company_ambiguous',
                    'Multiple accessible companies match the provided company name.',
                );
            }

            $escaped = addcslashes($companyName, '%_\\');
            $partialMatches = (clone $baseQuery)
                ->where(function ($q) use ($escaped): void {
                    $q->where('trade_name', 'like', "%{$escaped}%")
                        ->orWhere('legal_name', 'like', "%{$escaped}%");
                })
                ->limit(2)
                ->pluck('id')
                ->all();

            if (count($partialMatches) === 1) {
                return SmartImportCompanyResolution::ok((int) $partialMatches[0]);
            }

            if (count($partialMatches) > 1) {
                return SmartImportCompanyResolution::fail(
                    'company_ambiguous',
                    'Multiple accessible companies match the provided company name.',
                );
            }

            return SmartImportCompanyResolution::fail(
                'company_not_found_in_scope',
                'No accessible company matched the provided company name.',
            );
        }

        // 3. Implicit resolution: only unambiguous single accessible company for non-super-admin
        if ($context->hasSingleAccessibleCompany()) {
            return SmartImportCompanyResolution::ok($context->singleAccessibleCompanyId());
        }

        if (! $required) {
            return SmartImportCompanyResolution::ok(null);
        }

        return SmartImportCompanyResolution::fail(
            'company_required',
            'A target company must be explicitly specified.',
        );
    }
}
