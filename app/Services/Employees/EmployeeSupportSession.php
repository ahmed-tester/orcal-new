<?php

namespace App\Services\Employees;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

class EmployeeSupportSession
{
    private const SESSION_KEY = 'employee_support';

    private const DURATION_MINUTES = 15;

    public function active(): bool
    {
        return session()->has(self::SESSION_KEY);
    }

    public function canStart(?User $administrator, ?User $employee): bool
    {
        return config('app.employee_support_enabled') === true
            && ! $this->active()
            && $this->isAdministrator($administrator)
            && $employee?->status === 'active'
            && ! $employee->isSuperAdmin();
    }

    public function start(?User $employee, string $returnUrl): void
    {
        $guard = $this->guard();
        $administrator = $guard->user()?->fresh();

        abort_unless($this->canStart($administrator, $employee) && $this->isEligibleEmployee($employee), 403);

        $state = [
            'administrator_id' => $administrator->getKey(),
            'administrator_password_hash' => $guard->hashPasswordForCookie($administrator->getAuthPassword()),
            'employee_id' => $employee->getKey(),
            'expires_at' => now()->addMinutes(self::DURATION_MINUTES)->timestamp,
            'return_url' => $returnUrl,
        ];

        $cookies = $guard->getCookieJar();
        $cookies->queue($cookies->forget($guard->getRecallerName()));

        $this->switchTo($employee);
        session()->put(self::SESSION_KEY, $state);
    }

    public function administrator(): ?User
    {
        $administrator = User::find(session()->get(self::SESSION_KEY.'.administrator_id'));

        if (! $this->isAdministrator($administrator)) {
            return null;
        }

        $passwordHash = $this->guard()->hashPasswordForCookie($administrator->getAuthPassword());

        return hash_equals($passwordHash, (string) session()->get(self::SESSION_KEY.'.administrator_password_hash'))
            ? $administrator
            : null;
    }

    public function expired(): bool
    {
        return now()->timestamp >= session()->get(self::SESSION_KEY.'.expires_at');
    }

    public function hasEmployeeIdentity(): bool
    {
        return session()->get($this->guard()->getName()) === session()->get(self::SESSION_KEY.'.employee_id');
    }

    public function employeeCanContinue(): bool
    {
        $guard = $this->guard();
        $employee = $guard->user();

        if (! $this->isEligibleEmployee($employee)) {
            return false;
        }

        $passwordHash = $employee->getAuthPassword();
        $sessionHash = (string) session()->get($this->passwordHashKey());

        return hash_equals($guard->hashPasswordForCookie($passwordHash), $sessionHash)
            || hash_equals($passwordHash, $sessionHash);
    }

    public function finish(): RedirectResponse
    {
        abort_unless($this->active(), 403);

        $administrator = $this->administrator();

        return $administrator ? $this->resume($administrator) : $this->signOut();
    }

    public function resume(User $administrator): RedirectResponse
    {
        $returnUrl = session()->get(self::SESSION_KEY.'.return_url');

        $this->switchTo($administrator);

        return redirect()->to($returnUrl, 303);
    }

    public function signOut(): RedirectResponse
    {
        $this->guard()->logoutCurrentDevice();
        session()->invalidate();
        session()->regenerateToken();

        return redirect()->route('filament.admin.auth.login', status: 303);
    }

    private function switchTo(User $user): void
    {
        $guard = $this->guard();

        session()->invalidate();
        $guard->login($user);
        session()->put($this->passwordHashKey(), $guard->hashPasswordForCookie($user->getAuthPassword()));
    }

    private function isAdministrator(?User $user): bool
    {
        return $user && $user->status === 'active' && $user->isSuperAdmin();
    }

    private function isEligibleEmployee(?User $user): bool
    {
        return $user && ! $user->isSuperAdmin() && $user->canAccessPanel(Filament::getPanel('admin'));
    }

    private function guard(): SessionGuard
    {
        return Auth::guard(Filament::getPanel('admin')->getAuthGuard());
    }

    private function passwordHashKey(): string
    {
        return 'password_hash_'.Filament::getPanel('admin')->getAuthGuard();
    }
}
