<?php

namespace App\Filament\Resources\Leaves\Pages;

use App\Enums\LeaveStatus;
use App\Filament\Resources\Leaves\LeaveResource;
use App\Filament\Resources\LeaveTypes\LeaveTypeResource;
use App\Services\Leaves\LeaveTypeService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListLeaves extends ListRecords
{
    protected static string $resource = LeaveResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('summaryView')
                ->label(__('leaves.summary.summary_view'))
                ->icon('heroicon-o-users')
                ->color('gray')
                ->url(fn (): string => LeaveResource::getUrl('index')),

            Action::make('manageLeaveTypes')
                ->label(__('leaves.summary.manage_leave_types'))
                ->icon('heroicon-o-tag')
                ->color('gray')
                ->url(fn (): string => LeaveTypeResource::getUrl('index'))
                ->visible(fn (): bool => LeaveTypeService::canManage()),

            CreateAction::make()->label(__('admin.add_new')),
        ];
    }

    public function getTabs(): array
    {
        $pendingCount = LeaveResource::getEloquentQuery()
            ->where('status', LeaveStatus::PENDING->value)
            ->count();

        return [
            'all' => Tab::make(__('admin.all')),
            'pending' => Tab::make(__('leaves.statuses.pending_short'))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', LeaveStatus::PENDING->value))
                ->badge($pendingCount)
                ->badgeColor('warning'),
            'approved' => Tab::make(__('leaves.statuses.approved_short'))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', LeaveStatus::APPROVED->value))
                ->badgeColor('success'),
            'rejected' => Tab::make(__('leaves.statuses.rejected'))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', LeaveStatus::REJECTED->value))
                ->badgeColor('danger'),
        ];
    }
}
