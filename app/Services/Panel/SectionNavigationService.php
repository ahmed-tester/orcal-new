<?php

namespace App\Services\Panel;

use App\Filament\Pages\LoanFundPolicyPage;
use App\Filament\Pages\LoanFundStatement;
use App\Filament\Pages\RoscaFundPolicyPage;
use App\Filament\Pages\RoscaFundStatement;
use App\Filament\Resources\LoanFundLoanPayments\LoanFundLoanPaymentResource;
use App\Filament\Resources\LoanFundLoans\LoanFundLoanResource;
use App\Filament\Resources\LoanFundMemberPayments\LoanFundMemberPaymentResource;
use App\Filament\Resources\LoanFundMembers\LoanFundMemberResource;
use App\Filament\Resources\LoanFunds\LoanFundResource;
use App\Filament\Resources\Mail\MailAccounts\MailAccountResource;
use App\Filament\Resources\Mail\MailMessages\MailMessageResource;
use App\Filament\Resources\Mail\MailTrustedDomains\MailTrustedDomainResource;
use App\Filament\Resources\Mail\MailTrustedEmails\MailTrustedEmailResource;
use App\Filament\Resources\RoscaFundMembers\RoscaFundMemberResource;
use App\Filament\Resources\RoscaFundPayments\RoscaFundPaymentResource;
use App\Filament\Resources\RoscaFunds\RoscaFundResource;
use Filament\Pages\Page;
use Filament\Resources\Resource;

class SectionNavigationService
{
    /**
     * Check whether the authenticated user can access a Filament resource or page.
     */
    public static function canAccessClass(string $class): bool
    {
        if (! auth()->check()) {
            return false;
        }

        if (is_subclass_of($class, Resource::class)) {
            return (bool) $class::canViewAny();
        }

        if (is_subclass_of($class, Page::class)) {
            return (bool) $class::canAccess();
        }

        return false;
    }

    /**
     * Hide a sub-resource from the sidebar when the user can access its parent entry,
     * while preserving sidebar access for users who only hold the sub-resource permission.
     */
    public static function shouldRegisterSubResource(string $parentClass, string $currentClass): bool
    {
        if (! auth()->check()) {
            return false;
        }

        if (static::canAccessClass($parentClass)) {
            return false;
        }

        return static::canAccessClass($currentClass);
    }

    /**
     * Fallback sidebar visibility for mail sub-resources when the user cannot access mail accounts.
     */
    public static function shouldRegisterMailSubResource(string $currentClass): bool
    {
        if (! auth()->check()) {
            return false;
        }

        if (static::canAccessClass(MailAccountResource::class)) {
            return false;
        }

        $fallbackOrder = [
            MailMessageResource::class,
            MailTrustedEmailResource::class,
            MailTrustedDomainResource::class,
        ];

        foreach ($fallbackOrder as $candidate) {
            if (static::canAccessClass($candidate)) {
                return $candidate === $currentClass;
            }
        }

        return false;
    }

    /**
     * Fallback sidebar visibility for a sub-resource group using an ordered priority list
     * when the user cannot access the parent entry.
     *
     * @param  array<int, class-string>  $fallbackOrder
     */
    public static function shouldRegisterFirstAccessibleSubResource(
        string $parentClass,
        array $fallbackOrder,
        string $currentClass,
    ): bool {
        if (! auth()->check()) {
            return false;
        }

        if (static::canAccessClass($parentClass)) {
            return false;
        }

        foreach ($fallbackOrder as $candidate) {
            if (static::canAccessClass($candidate)) {
                return $candidate === $currentClass;
            }
        }

        return false;
    }

    /**
     * Fallback sidebar visibility for Salifni loan fund sub-resources when the user cannot access loan funds.
     */
    public static function shouldRegisterLoanFundSubResource(string $currentClass): bool
    {
        return static::shouldRegisterFirstAccessibleSubResource(
            LoanFundResource::class,
            [
                LoanFundMemberResource::class,
                LoanFundMemberPaymentResource::class,
                LoanFundLoanResource::class,
                LoanFundLoanPaymentResource::class,
                LoanFundStatement::class,
                LoanFundPolicyPage::class,
            ],
            $currentClass,
        );
    }

    /**
     * Fallback sidebar visibility for ROSCA fund sub-resources when the user cannot access ROSCA funds.
     */
    public static function shouldRegisterRoscaFundSubResource(string $currentClass): bool
    {
        return static::shouldRegisterFirstAccessibleSubResource(
            RoscaFundResource::class,
            [
                RoscaFundMemberResource::class,
                RoscaFundPaymentResource::class,
                RoscaFundStatement::class,
                RoscaFundPolicyPage::class,
            ],
            $currentClass,
        );
    }
}
