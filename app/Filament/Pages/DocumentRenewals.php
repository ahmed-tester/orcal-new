<?php

namespace App\Filament\Pages;

use App\Filament\Components\SectionSubNavigationActions;
use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\UnifiedDeficiencyTask;
use App\Services\CompanyAuthorizationService;
use App\Services\CompanyFormService;
use App\Services\Panel\SectionNavigationService;
use App\Services\Tasks\EmployeePerformanceAccessService;
use App\Services\Tasks\Renewals\DocumentRenewalAccessService;
use App\Services\Tasks\Renewals\DocumentRenewalApprovalService;
use App\Services\Tasks\Renewals\DocumentRenewalClaimService;
use App\Services\Tasks\Renewals\RenewalDocumentRegistry;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class DocumentRenewals extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-check';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'document-renewals';

    protected string $view = 'filament.pages.document-renewals';

    /** @var array<string, mixed>|null */
    private ?array $rowContextCache = null;

    /** @var (\Closure(int, string=): Collection<int, Employee>)|null */
    private ?\Closure $v2ClaimantsResolverCache = null;

    /** @var array<int, array<int, true>> */
    private array $v2EligibleEmployeeIdsByCompany = [];

    public static function getNavigationGroup(): ?string
    {
        return __('navigation.tasks_group');
    }

    public static function getNavigationLabel(): string
    {
        return __('document_renewals.navigation_label');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return SectionNavigationService::shouldRegisterSubResource(TaskResource::class, static::class);
    }

    public function getTitle(): string|Htmlable
    {
        return __('document_renewals.title');
    }

    protected function getHeaderActions(): array
    {
        return SectionSubNavigationActions::tasks('renewals');
    }

    public static function canAccess(): bool
    {
        if (! config('document_renewals.enabled', false)) {
            return false;
        }

        $user = auth()->user();
        if (! $user) {
            return false;
        }

        return DocumentRenewalAccessService::canAccessPage($user);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query($this->getTableQuery())
            ->defaultSort('id', 'desc')
            ->striped()
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading(__('document_renewals.empty_state.heading'))
            ->emptyStateDescription(__('document_renewals.empty_state.description'))
            ->columns([
                TextColumn::make('task_code')
                    ->label(__('document_renewals.columns.task_code'))
                    ->weight('bold')
                    ->copyable()
                    ->searchable()
                    ->sortable()
                    ->description(function (UnifiedDeficiencyTask $record): string {
                        $label = $record->isRenewalV2()
                            ? __('document_renewals.workflow.v2_badge')
                            : __('document_renewals.workflow.v1_badge');

                        if (($record->metadata['assignment_mode'] ?? null) === 'auto_sole_candidate') {
                            return $label.' · '.__('document_renewals.workflow.auto_assigned_badge');
                        }

                        return $label;
                    }),

                TextColumn::make('company.trade_name')
                    ->label(__('document_renewals.columns.company'))
                    ->wrap()
                    ->searchable()
                    ->sortable(),

                TextColumn::make('document_type')
                    ->label(__('document_renewals.columns.document_type'))
                    ->badge()
                    ->color('info')
                    ->state(function (UnifiedDeficiencyTask $record): string {
                        $type = (string) ($record->metadata['document_type'] ?? '');

                        return RenewalDocumentRegistry::isValidType($type)
                            ? RenewalDocumentRegistry::label($type)
                            : $type;
                    }),

                TextColumn::make('source_label')
                    ->label(__('document_renewals.columns.target'))
                    ->wrap()
                    ->state(fn (UnifiedDeficiencyTask $record): string => (string) ($record->metadata['source_label'] ?? '—')),

                TextColumn::make('cycle_expiry')
                    ->label(__('document_renewals.columns.cycle_expiry'))
                    ->badge()
                    ->color('gray')
                    ->state(fn (UnifiedDeficiencyTask $record): string => (string) ($record->metadata['cycle_expiry_date'] ?? '—')),

                TextColumn::make('due_date')
                    ->label(__('document_renewals.columns.due_date'))
                    ->date('Y-m-d')
                    ->placeholder('—')
                    ->toggleable()
                    ->sortable(),

                TextColumn::make('status')
                    ->label(__('document_renewals.columns.status'))
                    ->badge()
                    ->formatStateUsing(function (?string $state, UnifiedDeficiencyTask $record): string {
                        if ($state === UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE && ! empty($record->metadata['unassignable'])) {
                            return __('document_renewals.statuses.unassignable');
                        }

                        return $state ? __('document_renewals.statuses.'.$state) : '—';
                    })
                    ->color(function (?string $state, UnifiedDeficiencyTask $record): string {
                        if ($state === UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE && ! empty($record->metadata['unassignable'])) {
                            return 'danger';
                        }

                        return match ($state) {
                            UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE => 'warning',
                            UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED => 'info',
                            UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY => 'primary',
                            UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER => 'info',
                            UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED => 'danger',
                            UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED => 'success',
                            default => 'gray',
                        };
                    }),

                TextColumn::make('responsibleEmployee.user.name')
                    ->label(__('document_renewals.columns.assignee'))
                    ->placeholder('—')
                    ->description(fn (UnifiedDeficiencyTask $record): ?string => $this->isV2AssigneeIneligible($record)
                        ? __('document_renewals.workflow.assignee_lost_eligibility')
                        : null)
                    ->color(fn (UnifiedDeficiencyTask $record): ?string => $this->isV2AssigneeIneligible($record) ? 'danger' : null)
                    ->toggleable(),

                TextColumn::make('fee_summary')
                    ->label(__('document_renewals.columns.fee_summary'))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->state(function (UnifiedDeficiencyTask $record): string {
                        $mode = $record->metadata['renewal_fee_mode'] ?? null;
                        if ($mode === Invoice::RENEWAL_FEE_NO_FEE) {
                            return __('document_renewals.invoice.no_fee_badge');
                        }
                        $amount = $record->metadata['latest_submission']['amount'] ?? null;

                        return $amount !== null ? number_format((float) $amount, 2) : '—';
                    }),

                TextColumn::make('proposed_expiry')
                    ->label(__('document_renewals.columns.proposed_expiry'))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->state(fn (UnifiedDeficiencyTask $record): string => (string) ($record->metadata['applied_expiry_date'] ?? $record->metadata['proposed_new_expiry_date'] ?? '—')),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('document_renewals.filters.status'))
                    ->options([
                        UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE => __('document_renewals.statuses.available'),
                        UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED => __('document_renewals.statuses.claimed'),
                        UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY => __('document_renewals.statuses.pending_treasury'),
                        UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER => __('document_renewals.statuses.pending_manager'),
                        UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED => __('document_renewals.statuses.returned'),
                        UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED => __('document_renewals.statuses.completed'),
                    ]),

                SelectFilter::make('document_type')
                    ->label(__('document_renewals.filters.document_type'))
                    ->options(function (): array {
                        $opts = [];
                        foreach (RenewalDocumentRegistry::allTypes() as $type) {
                            $opts[$type] = RenewalDocumentRegistry::label($type);
                        }

                        return $opts;
                    })
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where('metadata->document_type', $data['value'])
                        : $query),

                TernaryFilter::make('mine_only')
                    ->label(__('document_renewals.filters.mine_only'))
                    ->queries(
                        true: fn (Builder $query): Builder => $query->where('responsible_employee_id', auth()->user()?->employee?->id ?? 0),
                        false: fn (Builder $query): Builder => $query,
                    ),
            ])
            ->recordActions([
                Action::make('view_details')
                    ->label(__('document_renewals.actions.view_details'))
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->modalHeading(__('document_renewals.details.modal_heading'))
                    ->modalWidth('2xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('document_renewals.details.close'))
                    ->modalContent(function (UnifiedDeficiencyTask $record) {
                        $user = auth()->user();
                        abort_unless($user !== null && DocumentRenewalAccessService::canViewRequest($user, $record), 403);

                        return view('filament.modals.document-renewal-details', [
                            'record' => $record,
                        ]);
                    }),

                Action::make('claim')
                    ->label(__('document_renewals.actions.claim'))
                    ->icon('heroicon-o-hand-raised')
                    ->color('warning')
                    ->button()
                    ->size('sm')
                    ->requiresConfirmation()
                    ->visible(fn (UnifiedDeficiencyTask $record): bool => $this->canClaimRow($record))
                    ->action(function (UnifiedDeficiencyTask $record, Action $action): void {
                        $this->runRenewalAction($action, function () use ($record): void {
                            $result = DocumentRenewalClaimService::claim(auth()->user(), $record);

                            Notification::make()
                                ->title($result['already_claimed_by_user']
                                    ? __('document_renewals.actions.claim_already_yours')
                                    : __('document_renewals.actions.claim_success'))
                                ->success()
                                ->send();
                        });
                    }),

                Action::make('submit_treasury')
                    ->label(__('document_renewals.actions.submit_treasury'))
                    ->icon('heroicon-o-paper-airplane')
                    ->color('primary')
                    ->modalWidth('2xl')
                    ->visible(fn (UnifiedDeficiencyTask $record): bool => $this->canEditRow($record))
                    ->form(fn (UnifiedDeficiencyTask $record): array => [
                        Grid::make(['default' => 1, 'md' => 2])
                            ->schema([
                                Radio::make('fee_mode')
                                    ->label(__('document_renewals.fields.fee_mode'))
                                    ->options([
                                        Invoice::RENEWAL_FEE_WITH_FEE => __('document_renewals.fee_modes.with_fee'),
                                        Invoice::RENEWAL_FEE_NO_FEE => __('document_renewals.fee_modes.no_fee'),
                                    ])
                                    ->inline()
                                    ->default($record->metadata['renewal_fee_mode'] ?? Invoice::RENEWAL_FEE_WITH_FEE)
                                    ->required()
                                    ->live()
                                    ->columnSpanFull(),

                                DatePicker::make('new_expiry_date')
                                    ->label(__('document_renewals.fields.new_expiry_date'))
                                    ->default($record->metadata['proposed_new_expiry_date'] ?? null)
                                    ->required()
                                    ->columnSpan(fn ($get): int => $get('fee_mode') === Invoice::RENEWAL_FEE_WITH_FEE ? 1 : 2),

                                TextInput::make('amount')
                                    ->label(__('document_renewals.fields.amount'))
                                    ->numeric()
                                    ->minValue(0)
                                    ->live()
                                    ->default($record->metadata['latest_submission']['amount'] ?? null)
                                    ->visible(fn ($get): bool => $get('fee_mode') === Invoice::RENEWAL_FEE_WITH_FEE)
                                    ->required(fn ($get): bool => $get('fee_mode') === Invoice::RENEWAL_FEE_WITH_FEE),

                                Select::make('already_paid_treasury_transaction_id')
                                    ->label(__('document_renewals.fields.already_paid_treasury_transaction_id'))
                                    ->placeholder(__('document_renewals.fields.already_paid_treasury_transaction_placeholder'))
                                    ->options(function ($get) use ($record): array {
                                        $user = auth()->user();
                                        if (! $user) {
                                            return [];
                                        }
                                        $rawAmount = $get('amount');
                                        $amount = is_numeric($rawAmount) && (float) $rawAmount > 0 ? (float) $rawAmount : null;

                                        return DocumentRenewalAccessService::linkableTreasuryTransactionOptions($user, $record, $amount);
                                    })
                                    ->default($record->metadata['latest_submission']['already_paid_treasury_transaction_id'] ?? null)
                                    ->searchable()
                                    ->nullable()
                                    ->hidden()
                                    ->columnSpanFull(),

                                Select::make('payment_method')
                                    ->label(__('document_renewals.fields.payment_method'))
                                    ->options([
                                        'cash' => __('document_renewals.payment_methods.cash'),
                                        'bank_transfer' => __('document_renewals.payment_methods.bank_transfer'),
                                    ])
                                    ->default($record->metadata['latest_submission']['payment_method'] ?? 'cash')
                                    ->visible(fn ($get): bool => $get('fee_mode') === Invoice::RENEWAL_FEE_WITH_FEE),

                                TextInput::make('reference_number')
                                    ->label(__('document_renewals.fields.reference_number'))
                                    ->default($record->metadata['latest_submission']['reference_number'] ?? null)
                                    ->visible(fn ($get): bool => $get('fee_mode') === Invoice::RENEWAL_FEE_WITH_FEE),

                                FileUpload::make('proof_path')
                                    ->label(__('document_renewals.fields.proof_path'))
                                    ->directory('document-renewals/proofs')
                                    ->visible(fn ($get): bool => $get('fee_mode') === Invoice::RENEWAL_FEE_WITH_FEE),

                                FileUpload::make('document_attachment')
                                    ->label(__('document_renewals.fields.document_attachment'))
                                    ->directory('document-renewals/documents')
                                    ->columnSpan(fn ($get): int => $get('fee_mode') === Invoice::RENEWAL_FEE_WITH_FEE ? 1 : 2),

                                Textarea::make('notes')
                                    ->label(__('document_renewals.fields.notes'))
                                    ->rows(2)
                                    ->default($record->metadata['latest_submission']['notes'] ?? null)
                                    ->columnSpanFull(),
                            ]),
                    ])
                    ->action(function (UnifiedDeficiencyTask $record, array $data, Action $action): void {
                        $this->runRenewalAction($action, function () use ($record, $data): void {
                            DocumentRenewalApprovalService::submitForTreasury(
                                user: auth()->user(),
                                request: $record,
                                payload: [
                                    'fee_mode' => $data['fee_mode'],
                                    'amount' => $data['fee_mode'] === Invoice::RENEWAL_FEE_NO_FEE ? 0 : ($data['amount'] ?? 0),
                                    'new_expiry_date' => $data['new_expiry_date'],
                                    'payment_method' => $data['payment_method'] ?? null,
                                    'reference_number' => $data['reference_number'] ?? null,
                                    'proof_path' => $data['proof_path'] ?? null,
                                    'document_attachment' => $data['document_attachment'] ?? null,
                                    'notes' => $data['notes'] ?? null,
                                    'already_paid_treasury_transaction_id' => $record->isRenewalV2() && $data['fee_mode'] === Invoice::RENEWAL_FEE_WITH_FEE
                                        ? ($data['already_paid_treasury_transaction_id'] ?? null)
                                        : null,
                                ],
                            );

                            Notification::make()
                                ->title(__('document_renewals.actions.submit_success'))
                                ->success()
                                ->send();
                        });
                    }),

                Action::make('approve_treasury')
                    ->label(__('document_renewals.actions.approve_treasury'))
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->modalWidth('lg')
                    ->visible(fn (UnifiedDeficiencyTask $record): bool => ! $record->isRenewalV2() && $this->canApproveRow($record))
                    ->form([
                        Hidden::make('expected_version')
                            ->default(fn (UnifiedDeficiencyTask $record): int => (int) ($record->metadata['submission_version'] ?? 0)),
                        Textarea::make('note')
                            ->label(__('document_renewals.fields.approval_note'))
                            ->rows(2),
                    ])
                    ->action(function (UnifiedDeficiencyTask $record, array $data, Action $action): void {
                        $this->runRenewalAction($action, function () use ($record, $data): void {
                            DocumentRenewalApprovalService::approve(
                                reviewer: auth()->user(),
                                request: $record,
                                expectedVersion: (int) ($data['expected_version'] ?? 0),
                                note: $data['note'] ?? null,
                            );

                            Notification::make()
                                ->title(__('document_renewals.actions.approve_success'))
                                ->success()
                                ->send();
                        });
                    }),

                Action::make('approve_treasury_v2')
                    ->label(__('document_renewals.actions.approve_treasury_v2'))
                    ->icon('heroicon-o-check-circle')
                    ->color('primary')
                    ->modalWidth('lg')
                    ->visible(fn (UnifiedDeficiencyTask $record): bool => $record->isRenewalV2() && $this->canApproveRow($record))
                    ->form([
                        Hidden::make('expected_version')
                            ->default(fn (UnifiedDeficiencyTask $record): int => (int) ($record->metadata['submission_version'] ?? 0)),
                        Textarea::make('note')
                            ->label(__('document_renewals.fields.approval_note'))
                            ->rows(2),
                    ])
                    ->action(function (UnifiedDeficiencyTask $record, array $data, Action $action): void {
                        $this->runRenewalAction($action, function () use ($record, $data): void {
                            DocumentRenewalApprovalService::approveTreasuryReview(
                                reviewer: auth()->user(),
                                request: $record,
                                expectedVersion: (int) ($data['expected_version'] ?? 0),
                                note: $data['note'] ?? null,
                            );

                            Notification::make()
                                ->title(__('document_renewals.actions.approve_treasury_v2_success'))
                                ->success()
                                ->send();
                        });
                    }),

                Action::make('approve_manager')
                    ->label(__('document_renewals.actions.approve_manager'))
                    ->icon('heroicon-o-shield-check')
                    ->color('success')
                    ->modalWidth('lg')
                    ->visible(fn (UnifiedDeficiencyTask $record): bool => $this->canApproveManagerRow($record))
                    ->form([
                        Hidden::make('expected_version')
                            ->default(fn (UnifiedDeficiencyTask $record): int => (int) ($record->metadata['submission_version'] ?? 0)),
                        Textarea::make('note')
                            ->label(__('document_renewals.fields.approval_note'))
                            ->rows(2),
                    ])
                    ->action(function (UnifiedDeficiencyTask $record, array $data, Action $action): void {
                        $this->runRenewalAction($action, function () use ($record, $data): void {
                            DocumentRenewalApprovalService::approveByManager(
                                manager: auth()->user(),
                                request: $record,
                                expectedVersion: (int) ($data['expected_version'] ?? 0),
                                note: $data['note'] ?? null,
                            );

                            Notification::make()
                                ->title(__('document_renewals.actions.approve_manager_success'))
                                ->success()
                                ->send();
                        });
                    }),

                Action::make('return_treasury')
                    ->label(__('document_renewals.actions.return_treasury'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('danger')
                    ->modalWidth('lg')
                    ->visible(fn (UnifiedDeficiencyTask $record): bool => $this->canApproveRow($record) || $this->canApproveManagerRow($record))
                    ->form([
                        Hidden::make('expected_version')
                            ->default(fn (UnifiedDeficiencyTask $record): int => (int) ($record->metadata['submission_version'] ?? 0)),
                        Textarea::make('reason')
                            ->label(__('document_renewals.fields.return_reason'))
                            ->required()
                            ->rows(3),
                    ])
                    ->action(function (UnifiedDeficiencyTask $record, array $data, Action $action): void {
                        $this->runRenewalAction($action, function () use ($record, $data): void {
                            DocumentRenewalApprovalService::returnForCorrection(
                                reviewer: auth()->user(),
                                request: $record,
                                reason: (string) $data['reason'],
                                expectedVersion: (int) ($data['expected_version'] ?? 0),
                            );

                            Notification::make()
                                ->title(__('document_renewals.actions.return_success'))
                                ->warning()
                                ->send();
                        });
                    }),

                Action::make('reassign')
                    ->label(__('document_renewals.actions.reassign'))
                    ->icon('heroicon-o-arrows-right-left')
                    ->color('gray')
                    ->modalWidth('lg')
                    ->visible(fn (UnifiedDeficiencyTask $record): bool => $this->canReassignRow($record))
                    ->form(fn (UnifiedDeficiencyTask $record): array => [
                        Select::make('target_employee_id')
                            ->label(__('document_renewals.fields.target_employee'))
                            ->options(fn (): array => DocumentRenewalAccessService::reassignTargetOptions($record))
                            ->searchable()
                            ->preload()
                            ->required(),
                        Textarea::make('reason')
                            ->label(__('document_renewals.fields.reassignment_reason'))
                            ->required()
                            ->rows(2),
                    ])
                    ->action(function (UnifiedDeficiencyTask $record, array $data, Action $action): void {
                        $this->runRenewalAction($action, function () use ($record, $data): void {
                            $target = Employee::with('user')->findOrFail((int) $data['target_employee_id']);
                            DocumentRenewalClaimService::reassign(
                                actor: auth()->user(),
                                request: $record,
                                targetEmployee: $target,
                                reason: (string) $data['reason'],
                            );

                            Notification::make()
                                ->title(__('document_renewals.actions.reassign_success'))
                                ->success()
                                ->send();
                        });
                    }),
            ]);
    }

    private function runRenewalAction(Action $action, callable $callback): void
    {
        try {
            $callback();
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->filter()->first() ?: $e->getMessage();

            Notification::make()
                ->title((string) $message)
                ->danger()
                ->send();

            $action->halt();
        } catch (AuthorizationException $e) {
            Notification::make()
                ->title($e->getMessage() ?: __('document_renewals.errors.cannot_submit'))
                ->danger()
                ->send();

            $action->halt();
        }
    }

    protected function getTableQuery(): Builder
    {
        $query = UnifiedDeficiencyTask::query()
            ->documentRenewals()
            ->with(['company', 'responsibleEmployee.user', 'responsibleEmployee.department']);

        $user = auth()->user();
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        return DocumentRenewalAccessService::scopeVisibleRequestsQuery($query, $user);
    }

    /**
     * Memoize user-level permissions and scope once per Livewire render to prevent N+1 row checks.
     *
     * @return array{
     *     user_id: int,
     *     employee_id: ?int,
     *     is_active: bool,
     *     is_saudi_eligible: bool,
     *     is_super_admin: bool,
     *     is_owner: bool,
     *     has_treasury: bool,
     *     branch_id: ?int,
     *     managed_companies: array<int, int>,
     *     owner_authorized_companies: array<int, int>,
     *     authorized_companies: array<int, int>,
     *     covered_companies: array<int, int>,
     *     allowed_doc_types: array<string, bool>
     * }
     */
    private function rowContext(): array
    {
        $user = auth()->user();
        if (! $user) {
            return [
                'user_id' => 0,
                'employee_id' => null,
                'is_active' => false,
                'is_saudi_eligible' => false,
                'is_super_admin' => false,
                'is_owner' => false,
                'has_treasury' => false,
                'branch_id' => null,
                'managed_companies' => [],
                'owner_authorized_companies' => [],
                'authorized_companies' => [],
                'covered_companies' => [],
                'v2_manager_dept_map' => [],
                'allowed_doc_types' => [],
            ];
        }

        if ($this->rowContextCache !== null && $this->rowContextCache['user_id'] === (int) $user->id) {
            return $this->rowContextCache;
        }

        $isActive = DocumentRenewalAccessService::isUserActive($user);
        $employee = $user->employee;
        $isSaudiEligible = $isActive
            && $employee instanceof Employee
            && EmployeePerformanceAccessService::isEligibleSaudiTaskEmployee($employee);

        $allowedDocTypes = [];
        $explicitRenewalPerms = array_flip(array_merge(
            DocumentRenewalAccessService::directRenewalPermissions($user),
            DocumentRenewalAccessService::roleInheritedRenewalPermissions($user),
        ));
        foreach (RenewalDocumentRegistry::allTypes() as $type) {
            if (isset($explicitRenewalPerms[RenewalDocumentRegistry::permissionFor($type)])) {
                $allowedDocTypes[$type] = true;
            }
        }

        $isSuperAdmin = $isActive && $user->isSuperAdmin();
        $isOwner = $isActive && $user->isOwner();
        $managedCompanies = $isActive ? DocumentRenewalAccessService::v2ResponsibleCompanyIdsForUser($user) : [];
        $hasTreasury = $isActive && ($isSuperAdmin
            || app(CompanyAuthorizationService::class)->hasExplicitPermission($user, 'update_treasury_transaction'));
        $authorizedCompanies = ($isOwner || $hasTreasury) ? CompanyFormService::getAuthorizedCompanyIds($user) : [];

        return $this->rowContextCache = [
            'user_id' => (int) $user->id,
            'employee_id' => $employee?->id ? (int) $employee->id : null,
            'is_active' => $isActive,
            'is_saudi_eligible' => $isSaudiEligible,
            'is_super_admin' => $isSuperAdmin,
            'is_owner' => $isOwner,
            'has_treasury' => $hasTreasury,
            'branch_id' => DocumentRenewalAccessService::userRestrictedBranchId($user),
            'managed_companies' => $managedCompanies,
            'owner_authorized_companies' => $isOwner ? $authorizedCompanies : [],
            'authorized_companies' => $hasTreasury ? $authorizedCompanies : [],
            'covered_companies' => ($isSaudiEligible && $employee) ? DocumentRenewalAccessService::coveredCompanyIdsForManager($employee) : [],
            'v2_manager_dept_map' => ($isSaudiEligible && $employee) ? DocumentRenewalAccessService::v2ManagedDepartmentCompanyMapForManager($employee) : [],
            'allowed_doc_types' => $allowedDocTypes,
        ];
    }

    private function canClaimRow(UnifiedDeficiencyTask $record): bool
    {
        if ($record->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE || $record->responsible_employee_id !== null) {
            return false;
        }

        $ctx = $this->rowContext();
        if (! $ctx['is_active'] || ! $ctx['is_saudi_eligible']) {
            return false;
        }

        $type = (string) ($record->metadata['document_type'] ?? '');
        if (! RenewalDocumentRegistry::isValidType($type)) {
            return false;
        }

        if ($record->isRenewalV2()) {
            return in_array((int) $record->company_id, $ctx['managed_companies'], true);
        }

        return isset($ctx['allowed_doc_types'][$type])
            && in_array((int) $record->company_id, $ctx['covered_companies'], true);
    }

    private function canEditRow(UnifiedDeficiencyTask $record): bool
    {
        if (! in_array($record->status, [
            UnifiedDeficiencyTask::RENEWAL_STATUS_CLAIMED,
            UnifiedDeficiencyTask::RENEWAL_STATUS_RETURNED,
        ], true)) {
            return false;
        }

        $ctx = $this->rowContext();
        if (! $ctx['is_active'] || ! $ctx['is_saudi_eligible'] || $ctx['employee_id'] !== (int) $record->responsible_employee_id) {
            return false;
        }

        $type = (string) ($record->metadata['document_type'] ?? '');
        if (! RenewalDocumentRegistry::isValidType($type)) {
            return false;
        }

        if ($record->isRenewalV2()) {
            return in_array((int) $record->company_id, $ctx['managed_companies'], true);
        }

        return isset($ctx['allowed_doc_types'][$type])
            && in_array((int) $record->company_id, $ctx['covered_companies'], true);
    }

    private function canApproveRow(UnifiedDeficiencyTask $record): bool
    {
        if ($record->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_TREASURY) {
            return false;
        }

        $ctx = $this->rowContext();
        if (! $ctx['is_active'] || ! $ctx['has_treasury']) {
            return false;
        }

        if ($ctx['employee_id'] !== null && $ctx['employee_id'] === (int) $record->responsible_employee_id) {
            return false;
        }

        if ((int) ($record->metadata['submitted_by_user_id'] ?? 0) === $ctx['user_id']) {
            return false;
        }

        $companyId = (int) $record->company_id;
        if (! $ctx['is_super_admin'] && ! in_array($companyId, $ctx['authorized_companies'], true)) {
            return false;
        }

        // Owners and Layer 3 supervisors have all-branches access on their managed companies for V2 requests only.
        if ($ctx['is_super_admin'] || ($record->isRenewalV2() && in_array($companyId, $ctx['managed_companies'], true))) {
            return true;
        }

        $reqBranch = filled($record->metadata['branch_id'] ?? null) ? (int) $record->metadata['branch_id'] : null;

        return ! ($reqBranch !== null && $ctx['branch_id'] !== null && $ctx['branch_id'] !== $reqBranch);
    }

    private function canApproveManagerRow(UnifiedDeficiencyTask $record): bool
    {
        if (! $record->isRenewalV2() || $record->status !== UnifiedDeficiencyTask::RENEWAL_STATUS_PENDING_MANAGER) {
            return false;
        }

        $ctx = $this->rowContext();
        if (! $ctx['is_active'] || ! $ctx['is_saudi_eligible'] || $ctx['v2_manager_dept_map'] === []) {
            return false;
        }

        if ($ctx['employee_id'] !== null && $ctx['employee_id'] === (int) $record->responsible_employee_id) {
            return false;
        }

        if ((int) ($record->metadata['submitted_by_user_id'] ?? 0) === $ctx['user_id']) {
            return false;
        }

        $assigneeDeptId = (int) ($record->responsibleEmployee?->department_id ?? 0);
        if ($assigneeDeptId <= 0 || ! isset($ctx['v2_manager_dept_map'][$assigneeDeptId])) {
            return false;
        }

        $recordedAssigneeDeptId = filled($record->metadata['assignee_department_id'] ?? null)
            ? (int) $record->metadata['assignee_department_id']
            : null;
        if ($recordedAssigneeDeptId !== null && $recordedAssigneeDeptId !== $assigneeDeptId) {
            return false;
        }

        $deptInfo = $ctx['v2_manager_dept_map'][$assigneeDeptId];
        $recordedRootId = filled($record->metadata['manager_root_department_id'] ?? null)
            ? (int) $record->metadata['manager_root_department_id']
            : null;
        if ($recordedRootId !== null && $recordedRootId !== $deptInfo['root_id']) {
            return false;
        }

        return in_array((int) $record->company_id, $deptInfo['company_ids'], true);
    }

    private function canReassignRow(UnifiedDeficiencyTask $record): bool
    {
        if ($record->responsible_employee_id === null || in_array($record->status, [
            UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE,
            UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED,
            UnifiedDeficiencyTask::RENEWAL_STATUS_CANCELLED,
        ], true)) {
            return false;
        }

        $ctx = $this->rowContext();
        if (! $ctx['is_active']) {
            return false;
        }

        if ($ctx['is_super_admin']) {
            return true;
        }

        if ($record->isRenewalV2()) {
            return in_array((int) $record->company_id, $ctx['managed_companies'], true);
        }

        return $ctx['is_owner']
            && in_array((int) $record->company_id, $ctx['owner_authorized_companies'], true);
    }

    /**
     * Batched check (zero per-row queries) for open claimed V2 requests whose
     * assignee currently lost ownership/Layer 3 supervision eligibility.
     * Visible only to viewers who can reassign the request.
     */
    public function isV2AssigneeIneligible(UnifiedDeficiencyTask $record): bool
    {
        if (
            ! $record->isRenewalV2()
            || $record->responsible_employee_id === null
            || in_array($record->status, [
                UnifiedDeficiencyTask::RENEWAL_STATUS_AVAILABLE,
                UnifiedDeficiencyTask::RENEWAL_STATUS_COMPLETED,
                UnifiedDeficiencyTask::RENEWAL_STATUS_CANCELLED,
            ], true)
            || ! $this->canReassignRow($record)
        ) {
            return false;
        }

        $companyId = (int) $record->company_id;
        if (! array_key_exists($companyId, $this->v2EligibleEmployeeIdsByCompany)) {
            $this->v2ClaimantsResolverCache ??= DocumentRenewalAccessService::buildEligibleClaimantsResolver();
            $claimants = ($this->v2ClaimantsResolverCache)($companyId, '');
            $this->v2EligibleEmployeeIdsByCompany[$companyId] = $claimants
                ->pluck('id')
                ->mapWithKeys(fn ($id): array => [(int) $id => true])
                ->all();
        }

        return ! isset($this->v2EligibleEmployeeIdsByCompany[$companyId][(int) $record->responsible_employee_id]);
    }
}
