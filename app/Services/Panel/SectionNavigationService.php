<?php

namespace App\Services\Panel;

use App\Filament\Resources\Mail\MailAccounts\MailAccountResource;
use App\Filament\Resources\Mail\MailMessages\MailMessageResource;
use App\Filament\Resources\Mail\MailTrustedDomains\MailTrustedDomainResource;
use App\Filament\Resources\Mail\MailTrustedEmails\MailTrustedEmailResource;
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
}
