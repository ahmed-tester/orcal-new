<?php

namespace App\Filament\Components;

use App\Filament\Resources\ServiceTransactions\ServiceTransactionResource;
use App\Models\ServiceTransaction;
use App\Services\ServiceTransactions\ServiceTransactionDeletionService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

class ServiceTransactionDeletionActions
{
    public static function canUsePermanentDeletion(): bool
    {
        $user = auth()->user();

        return $user !== null && Gate::forUser($user)->allows('deletePermanently', ServiceTransaction::class);
    }

    public static function makeSingleAction(bool $redirectToIndex = false): Action
    {
        return Action::make('delete_permanently')
            ->label(__('services_tracking.permanent_deletion.action_label'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn (): bool => self::canUsePermanentDeletion())
            ->modalWidth('3xl')
            ->modalHeading(__('services_tracking.permanent_deletion.modal_heading_single'))
            ->modalSubmitActionLabel(__('services_tracking.permanent_deletion.confirm_btn'))
            ->modalCancelActionLabel(__('services_tracking.permanent_deletion.cancel_btn'))
            ->fillForm(function (ServiceTransaction $record): array {
                $preview = ServiceTransactionDeletionService::preview([(int) $record->id], auth()->user());

                return [
                    'preview_fingerprint' => $preview['fingerprint'],
                ];
            })
            ->modalSubmitAction(function (Action $action, ServiceTransaction $record): Action {
                $preview = ServiceTransactionDeletionService::preview([(int) $record->id], auth()->user());

                return $preview['has_blockers'] ? $action->disabled() : $action;
            })
            ->form([
                Placeholder::make('deletion_preview')
                    ->hiddenLabel()
                    ->content(function (ServiceTransaction $record): HtmlString {
                        $preview = ServiceTransactionDeletionService::preview([(int) $record->id], auth()->user());

                        return new HtmlString(
                            view('filament.service-transactions.deletion-preview', ['preview' => $preview])->render()
                        );
                    }),

                Hidden::make('preview_fingerprint'),

                Textarea::make('deletion_reason')
                    ->label(__('services_tracking.permanent_deletion.reason_label'))
                    ->placeholder(__('services_tracking.permanent_deletion.reason_placeholder'))
                    ->required()
                    ->rows(3),

                Checkbox::make('acknowledge_permanent_deletion')
                    ->label(__('services_tracking.permanent_deletion.acknowledge_label'))
                    ->accepted()
                    ->required(),
            ])
            ->action(function (ServiceTransaction $record, array $data, Action $action) use ($redirectToIndex) {
                $number = $record->transaction_number;

                try {
                    ServiceTransactionDeletionService::execute(
                        transactionIds: [(int) $record->id],
                        reason: (string) ($data['deletion_reason'] ?? ''),
                        user: auth()->user(),
                        expectedFingerprint: $data['preview_fingerprint'] ?? null,
                    );
                } catch (ValidationException $e) {
                    Notification::make()
                        ->title($e->validator?->errors()->first() ?? $e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                }

                Notification::make()
                    ->title(__('services_tracking.permanent_deletion.success_single', ['number' => $number]))
                    ->success()
                    ->send();

                if ($redirectToIndex) {
                    return redirect()->to(ServiceTransactionResource::getUrl('index'));
                }
            });
    }

    public static function makeBulkAction(): BulkAction
    {
        return BulkAction::make('delete_permanently_bulk')
            ->label(__('services_tracking.permanent_deletion.bulk_action_label'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn (): bool => self::canUsePermanentDeletion())
            ->modalWidth('3xl')
            ->modalHeading(__('services_tracking.permanent_deletion.modal_heading_bulk'))
            ->modalSubmitActionLabel(__('services_tracking.permanent_deletion.confirm_btn'))
            ->modalCancelActionLabel(__('services_tracking.permanent_deletion.cancel_btn'))
            ->deselectRecordsAfterCompletion()
            ->fillForm(function (Collection $records): array {
                if ($records->isEmpty()) {
                    return ['preview_fingerprint' => null];
                }

                $ids = $records->pluck('id')->map(fn ($id) => (int) $id)->all();
                $preview = ServiceTransactionDeletionService::preview($ids, auth()->user());

                return [
                    'preview_fingerprint' => $preview['fingerprint'],
                ];
            })
            ->modalSubmitAction(function (Action $action, Collection $records): Action {
                if ($records->isEmpty()) {
                    return $action->disabled();
                }

                $ids = $records->pluck('id')->map(fn ($id) => (int) $id)->all();
                $preview = ServiceTransactionDeletionService::preview($ids, auth()->user());

                return $preview['has_blockers'] ? $action->disabled() : $action;
            })
            ->form([
                Placeholder::make('deletion_preview')
                    ->hiddenLabel()
                    ->content(function (Collection $records): HtmlString {
                        if ($records->isEmpty()) {
                            return new HtmlString('');
                        }

                        $ids = $records->pluck('id')->map(fn ($id) => (int) $id)->all();
                        $preview = ServiceTransactionDeletionService::preview($ids, auth()->user());

                        return new HtmlString(
                            view('filament.service-transactions.deletion-preview', ['preview' => $preview])->render()
                        );
                    }),

                Hidden::make('preview_fingerprint'),

                Textarea::make('deletion_reason')
                    ->label(__('services_tracking.permanent_deletion.reason_label'))
                    ->placeholder(__('services_tracking.permanent_deletion.reason_placeholder'))
                    ->required()
                    ->rows(3),

                Checkbox::make('acknowledge_permanent_deletion')
                    ->label(__('services_tracking.permanent_deletion.acknowledge_label'))
                    ->accepted()
                    ->required(),
            ])
            ->action(function (Collection $records, array $data, BulkAction $action): void {
                if ($records->isEmpty()) {
                    return;
                }

                $ids = $records->pluck('id')->map(fn ($id) => (int) $id)->all();

                try {
                    $result = ServiceTransactionDeletionService::execute(
                        transactionIds: $ids,
                        reason: (string) ($data['deletion_reason'] ?? ''),
                        user: auth()->user(),
                        expectedFingerprint: $data['preview_fingerprint'] ?? null,
                    );
                } catch (ValidationException $e) {
                    Notification::make()
                        ->title($e->validator?->errors()->first() ?? $e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                }

                Notification::make()
                    ->title(__('services_tracking.permanent_deletion.success_bulk', [
                        'count' => $result['deleted_count'],
                    ]))
                    ->success()
                    ->send();
            });
    }
}
