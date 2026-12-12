<?php

namespace App\Services\Portal;

use App\Models\User;
use App\Services\PhoneService;
use Filament\Facades\Filament;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class EmployeePortalAuthService
{
    private const MAX_LOGIN_ATTEMPTS = 5;

    private const DECAY_SECONDS = 60;

    /**
     * Resolve email or phone login credentials from user input.
     *
     * @return array<string, mixed>
     */
    public function resolveCredentials(string $login, string $password): array
    {
        $login = trim($login);

        if (filter_var($login, FILTER_VALIDATE_EMAIL)) {
            $user = User::query()
                ->whereRaw('LOWER(email) = ?', [strtolower($login)])
                ->first();

            if ($user && filled($user->email)) {
                return [
                    'email' => $user->email,
                    'password' => $password,
                ];
            }
        }

        $normalizedPhone = PhoneService::normalize($login);
        $cleanedPhone = PhoneService::clean($login);

        $user = User::query()
            ->where('email', $login)
            ->orWhere('phone', $login)
            ->when($normalizedPhone, fn ($query) => $query->orWhere('phone', $normalizedPhone))
            ->when($cleanedPhone, fn ($query) => $query->orWhere('phone', $cleanedPhone))
            ->first();

        if ($user) {
            if (filled($user->email)) {
                return [
                    'email' => $user->email,
                    'password' => $password,
                ];
            }

            return [
                'phone' => $user->phone,
                'password' => $password,
            ];
        }

        return [
            'email' => $login,
            'password' => $password,
        ];
    }

    /**
     * Authenticate an active user on the portal without redirecting away from it.
     *
     * @return array{user: array{name: string, can_access_panel: bool}, dashboard_url: ?string, csrf_token: string}
     */
    public function attemptLogin(Request $request, string $login, string $password): array
    {
        $throttleKey = $this->throttleKey($request, $login);

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_LOGIN_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'login' => [__('portal.auth.too_many_attempts', [
                    'seconds' => RateLimiter::availableIn($throttleKey),
                ])],
            ]);
        }

        $credentials = $this->resolveCredentials($login, $password);

        /** @var SessionGuard $guard */
        $guard = Filament::auth();

        if (! $guard->validate($credentials)) {
            RateLimiter::hit($throttleKey, self::DECAY_SECONDS);

            throw ValidationException::withMessages([
                'login' => [__('portal.auth.invalid_credentials')],
            ]);
        }

        $user = $guard->getProvider()->retrieveByCredentials($credentials);

        if (! $user instanceof User || $user->status !== 'active') {
            RateLimiter::hit($throttleKey, self::DECAY_SECONDS);

            throw ValidationException::withMessages([
                'login' => [__('portal.auth.inactive_account')],
            ]);
        }

        $guard->login($user);
        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();

        $panel = Filament::getPanel('admin');
        $canAccessPanel = $user->canAccessPanel($panel);

        return [
            'user' => [
                'name' => $user->name,
                'can_access_panel' => $canAccessPanel,
            ],
            'dashboard_url' => $canAccessPanel ? $panel->getUrl() : null,
            'csrf_token' => csrf_token(),
        ];
    }

    /**
     * Log the user out and return a fresh CSRF token for subsequent portal requests.
     */
    public function logout(Request $request): string
    {
        Filament::auth()->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return csrf_token();
    }

    private function throttleKey(Request $request, string $login): string
    {
        return sha1(mb_strtolower(trim($login)).'|'.$request->ip());
    }
}
