@if (app(\App\Services\Employees\EmployeeSupportSession::class)->active())
    <div role="status" style="position: sticky; top: 0; z-index: 45; display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: .5rem 1rem; padding: .5rem 1rem; background: #fef3c7; color: #451a03; font-size: .875rem;">
        <span>{{ __('employee_support.active_as', ['name' => auth()->user()?->name]) }}</span>

        <form method="POST" action="{{ route('employee-support.return') }}">
            @csrf
            <x-filament::button type="submit" color="gray" size="sm">
                {{ __('employee_support.return') }}
            </x-filament::button>
        </form>
    </div>
@endif
