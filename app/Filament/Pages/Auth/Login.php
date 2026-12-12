<?php

namespace App\Filament\Pages\Auth;

use App\Services\Portal\EmployeePortalAuthService;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Validation\ValidationException;

class Login extends BaseLogin
{
    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('login')
            ->label(__('auth.login_label'))
            ->placeholder(__('auth.login_placeholder'))
            ->required()
            ->autocomplete('username')
            ->autofocus();
    }

    protected function throwFailureValidationException(): never
    {
        throw ValidationException::withMessages([
            'data.login' => __('filament-panels::auth/pages/login.messages.failed'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function getCredentialsFromFormData(array $data): array
    {
        $login = (string) ($data['login'] ?? $data['email'] ?? '');
        $password = (string) ($data['password'] ?? '');

        return app(EmployeePortalAuthService::class)->resolveCredentials($login, $password);
    }
}
