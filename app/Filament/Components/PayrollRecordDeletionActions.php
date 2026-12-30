<?php

namespace App\Filament\Components;

use App\Filament\Resources\PayrollRecords\PayrollRecordResource;
use App\Models\Payroll\PayrollRecord;
use App\Services\Payroll\PayrollRecordDeletionService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class PayrollRecordDeletionActions
{
    public static function canUsePermanentDeletion(): bool
    {
        $user = auth()->user();

        return $user !== null && Gate::forUser($user)->allows('deletePermanently', PayrollRecord::class);
    }

    public static function makeSingleAction(bool $redirectToIndex = false): Action
    {
        return Action::make('delete_permanently')
            ->label(__('finance.payroll_records.permanent_deletion.action_label'))
            ->icon('heroicon-o-shield-exclamation')
            ->color('danger')
            ->visible(fn (?PayrollRecord $record): bool => $record !== null && self::canUsePermanentDeletion())
            ->modalWidth('4xl')
            ->modalHeading(__('finance.payroll_records.permanent_deletion.modal_heading_single'))
            ->modalSubmitActionLabel(__('finance.payroll_records.permanent_deletion.confirm_btn'))
            ->modalCancelActionLabel(__('finance.payroll_records.permanent_deletion.cancel_btn'))
            ->modalContent(function (PayrollRecord $record): View {
                $preview = self::safePreview([(int) $record->id]);

                return view('filament.payroll-records.deletion-preview', ['preview' => $preview]);
            })
            ->fillForm(function (PayrollRecord $record): array {
                $preview = self::safePreview([(int) $record->id]);

                return [
                    'preview_fingerprint' => $preview['fingerprint'],
                ];
            })
            ->modalSubmitAction(function (Action $action, PayrollRecord $record): Action {
                $preview = self::safePreview([(int) $record->id]);

                return $preview['has_blockers'] ? $action->disabled() : $action;
            })
            ->form([
                Hidden::make('preview_fingerprint'),

                Textarea::make('deletion_reason')
                    ->label(__('finance.payroll_records.permanent_deletion.reason_label'))
                    ->placeholder(__('finance.payroll_records.permanent_deletion.reason_placeholder'))
                    ->required()
                    ->rows(3),

                Checkbox::make('acknowledge_permanent_deletion')
                    ->label(__('finance.payroll_records.permanent_deletion.acknowledge_label'))
                    ->accepted()
                    ->required(),
            ])
            ->action(function (PayrollRecord $record, array $data, Action $action) use ($redirectToIndex) {
                $number = (string) ($record->record_number ?? '#'.$record->id);

                try {
                    PayrollRecordDeletionService::execute(
                        recordIds: [(int) $record->id],
                        reason: (string) ($data['deletion_reason'] ?? ''),
                        user: auth()->user(),
                        expectedFingerprint: (string) ($data['preview_fingerprint'] ?? ''),
                    );
                } catch (ValidationException $e) {
                    Notification::make()
                        ->title($e->validator?->errors()->first() ?? $e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (AuthorizationException $e) {
                    Notification::make()
                        ->title($e->getMessage() ?: __('financial.errors.unauthorized_action'))
                        ->danger()
                        ->send();

                    $action->halt();
                }

                Notification::make()
                    ->title(__('finance.payroll_records.permanent_deletion.success_single', ['number' => $number]))
                    ->success()
                    ->send();

                if ($redirectToIndex) {
                    return redirect()->to(PayrollRecordResource::getUrl('index'));
                }
            });
    }

    public static function makeBulkAction(): BulkAction
    {
        return BulkAction::make('delete_permanently_bulk')
            ->label(__('finance.payroll_records.permanent_deletion.bulk_action_label'))
            ->icon('heroicon-o-shield-exclamation')
            ->color('danger')
            ->visible(fn (): bool => self::canUsePermanentDeletion())
            ->modalWidth('4xl')
            ->modalHeading(__('finance.payroll_records.permanent_deletion.modal_heading_bulk'))
            ->modalSubmitActionLabel(__('finance.payroll_records.permanent_deletion.confirm_btn'))
            ->modalCancelActionLabel(__('finance.payroll_records.permanent_deletion.cancel_btn'))
            ->deselectRecordsAfterCompletion()
            ->modalContent(function (Collection $records): ?View {
                if ($records->isEmpty()) {
                    return null;
                }

                $ids = $records->pluck('id')->map(fn ($id): int => (int) $id)->all();
                $preview = self::safePreview($ids);

                return view('filament.payroll-records.deletion-preview', ['preview' => $preview]);
            })
            ->fillForm(function (Collection $records): array {
                if ($records->isEmpty()) {
                    return ['preview_fingerprint' => null];
                }

                $ids = $records->pluck('id')->map(fn ($id): int => (int) $id)->all();
                $preview = self::safePreview($ids);

                return [
                    'preview_fingerprint' => $preview['fingerprint'],
                ];
            })
            ->modalSubmitAction(function (Action $action, Collection $records): Action {
                if ($records->isEmpty()) {
                    return $action->disabled();
                }

                $ids = $records->pluck('id')->map(fn ($id): int => (int) $id)->all();
                $preview = self::safePreview($ids);

                return $preview['has_blockers'] ? $action->disabled() : $action;
            })
            ->form([
                Hidden::make('preview_fingerprint'),

                Textarea::make('deletion_reason')
                    ->label(__('finance.payroll_records.permanent_deletion.reason_label'))
                    ->placeholder(__('finance.payroll_records.permanent_deletion.reason_placeholder'))
                    ->required()
                    ->rows(3),

                Checkbox::make('acknowledge_permanent_deletion')
                    ->label(__('finance.payroll_records.permanent_deletion.acknowledge_label'))
                    ->accepted()
                    ->required(),
            ])
            ->action(function (Collection $records, array $data, BulkAction $action): void {
                if ($records->isEmpty()) {
                    return;
                }

                $ids = $records->pluck('id')->map(fn ($id): int => (int) $id)->all();

                try {
                    $result = PayrollRecordDeletionService::execute(
                        recordIds: $ids,
                        reason: (string) ($data['deletion_reason'] ?? ''),
                        user: auth()->user(),
                        expectedFingerprint: (string) ($data['preview_fingerprint'] ?? ''),
                    );
                } catch (ValidationException $e) {
                    Notification::make()
                        ->title($e->validator?->errors()->first() ?? $e->getMessage())
                        ->danger()
                        ->send();

                    $action->halt();
                } catch (AuthorizationException $e) {
                    Notification::make()
                        ->title($e->getMessage() ?: __('financial.errors.unauthorized_action'))
                        ->danger()
                        ->send();

                    $action->halt();
                }

                Notification::make()
                    ->title(__('finance.payroll_records.permanent_deletion.success_bulk', [
                        'count' => $result['deleted_count'],
                    ]))
                    ->success()
                    ->send();
            });
    }

    /**
     * Invoke preview() and gracefully convert pre-load ValidationExceptions
     * (such as exceeding the batch limit) into a blocker preview payload for the modal.
     *
     * @param  array<int, int>  $ids
     * @return array<string, mixed>
     */
    private static function safePreview(array $ids): array
    {
        // Filament resolves form defaults, content and submit state separately.
        // Only reuse the displayed preview. Execution always locks and re-analyzes.
        $ids = array_values(array_unique($ids));
        sort($ids);
        $attributes = request()->attributes;
        $key = self::class.':'.auth()->id().':'.implode(',', $ids);
        if ($attributes->has($key) && self::canUsePermanentDeletion()) {
            return $attributes->get($key);
        }

        try {
            $preview = PayrollRecordDeletionService::preview($ids, auth()->user());
            $attributes->set($key, $preview);

            return $preview;
        } catch (ValidationException $e) {
            return [
                'fingerprint' => '',
                'can_proceed' => false,
                'has_blockers' => true,
                'blockers' => [[
                    'code' => 'validation_error',
                    'message' => $e->validator?->errors()->first() ?? $e->getMessage(),
                    'record_id' => null,
                    'record_number' => null,
                ]],
                'record_count' => count(array_unique($ids)),
                'max_batch_size' => PayrollRecordDeletionService::maxBatchSize(),
                'records' => [],
                'surviving_counterparts' => [],
                'counts' => [],
                'company_impacts' => [],
            ];
        }
    }
}
