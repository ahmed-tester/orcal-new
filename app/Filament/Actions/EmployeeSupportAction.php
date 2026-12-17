<?php

namespace App\Filament\Actions;

use App\Models\Employee;
use App\Services\Employees\EmployeeSupportSession;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Livewire\Component;

class EmployeeSupportAction
{
    public static function make(string $resource): Action
    {
        return Action::make('employeeSupport')
            ->label(__('employee_support.start'))
            ->icon('heroicon-o-arrow-right-end-on-rectangle')
            ->hiddenLabel()
            ->visible(fn (Employee $record): bool => app(EmployeeSupportSession::class)->canStart(auth()->user(), $record->user))
            ->action(function (Employee $record, Component $livewire, EmployeeSupportSession $support) use ($resource): void {
                $panel = Filament::getPanel('admin');

                $support->start($record->user()->first(), $resource::getUrl('index', panel: $panel->getId()));

                $livewire->redirect($panel->getUrl());
            });
    }
}
