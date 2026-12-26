<?php

namespace App\Filament\Resources\SupervisionShifts\Pages\Concerns;

use App\Models\SupervisionShift;
use App\Services\Tasks\Supervision\SupervisionShiftAccessService;
use App\Services\Tasks\Supervision\SupervisionShiftScheduleService;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait InteractsWithRotationSchedule
{
    private const PREVIEW_PER_PAGE = 15;

    /**
     * Compact preview state synced with Livewire.
     *
     * @var array{
     *     assignments: list<array{start_date: string, end_date: string, employee_id: ?int}>,
     *     exclusions: array<int, list<array<string, mixed>>>,
     *     summary: array<int, array{employee_id: int, periods_count: int, days_count: int}>,
     *     unverifiable: array<int, list<array<string, mixed>>>,
     *     employee_names: array<int, string>,
     *     uncovered_count: int,
     *     is_overnight: bool,
     *     fingerprint: string
     * }
     */
    public array $rotationPreview = [
        'assignments' => [],
        'exclusions' => [],
        'summary' => [],
        'unverifiable' => [],
        'employee_names' => [],
        'uncovered_count' => 0,
        'is_overnight' => false,
        'fingerprint' => '',
    ];

    public bool $confirmUncovered = false;

    public int $previewPage = 1;

    /** @var array{index: ?int, employee_id: ?string, error: ?string} */
    public array $editingRow = [
        'index' => null,
        'employee_id' => null,
        'error' => null,
    ];

    #[Locked]
    public ?string $expectedScheduleVersion = null;

    public function generateRotationPreview(): void
    {
        $state = $this->form->getRawState();

        try {
            $preview = SupervisionShiftScheduleService::generatePreview(
                input: $state,
                viewer: auth()->user(),
                ignoreShiftId: $this->getEditingShiftId()
            );
        } catch (ValidationException $e) {
            $message = (string) (collect($e->errors())->flatten()->first()
                ?: __('tasks.supervision_shifts.validation.conflicts_detected'));

            Notification::make()->danger()->title($message)->send();

            return;
        }

        $this->rotationPreview = [
            'assignments' => $preview['assignments'],
            'exclusions' => $preview['exclusions'],
            'summary' => $preview['summary'],
            'unverifiable' => $preview['unverifiable_conflicts'],
            'employee_names' => $this->resolveEmployeeNames($state, $preview['assignments']),
            'uncovered_count' => (int) $preview['uncovered_count'],
            'is_overnight' => (bool) $preview['is_overnight'],
            'fingerprint' => (string) $preview['input_fingerprint'],
        ];
        $this->confirmUncovered = false;
        $this->previewPage = 1;

        Notification::make()
            ->success()
            ->title(__('tasks.supervision_shifts.schedule.preview_generated_notice'))
            ->send();
    }

    public function setPreviewPage(int $page): void
    {
        $totalPages = max(1, (int) ceil(count($this->rotationPreview['assignments']) / self::PREVIEW_PER_PAGE));
        $this->previewPage = max(1, min($page, $totalPages));
    }

    public function openEditPreviewRow(int $index): void
    {
        $row = $this->rotationPreview['assignments'][$index] ?? null;
        if ($row === null) {
            return;
        }

        $currentEmployeeId = $row['employee_id'] ?? null;
        $this->editingRow = [
            'index' => $index,
            'employee_id' => $currentEmployeeId !== null ? (string) $currentEmployeeId : '',
            'error' => null,
        ];

        $this->dispatch('open-modal', id: 'edit-rotation-row-modal');
    }

    public function saveEditPreviewRow(): void
    {
        $index = $this->editingRow['index'];
        if ($index === null || ! isset($this->rotationPreview['assignments'][$index])) {
            return;
        }

        $state = $this->form->getRawState();
        $rawEmployeeId = $this->editingRow['employee_id'];
        $newEmployeeId = ($rawEmployeeId === null || $rawEmployeeId === '') ? null : (int) $rawEmployeeId;

        $candidateAssignments = $this->rotationPreview['assignments'];
        $candidateAssignments[$index]['employee_id'] = $newEmployeeId;

        try {
            $validation = SupervisionShiftScheduleService::validateAssignments(
                input: $state,
                assignments: $candidateAssignments,
                viewer: auth()->user(),
                ignoreShiftId: $this->getEditingShiftId(),
                forUpdate: false,
                checkConflicts: true
            );
        } catch (ValidationException $e) {
            $this->editingRow['error'] = (string) (collect($e->errors())->flatten()->first()
                ?: __('tasks.supervision_shifts.schedule.row_conflict_error'));

            return;
        }

        if (isset($validation['conflicts'][$index])) {
            $conflict = $validation['conflicts'][$index];
            $employeeName = $this->employeeDisplayName((int) $conflict['employee_id']);
            $this->editingRow['error'] = $this->formatExclusionLine($employeeName, $conflict);

            return;
        }

        $this->rotationPreview['assignments'] = $validation['normalized_assignments'];
        $this->rotationPreview['summary'] = $validation['summary'];
        $this->rotationPreview['uncovered_count'] = (int) $validation['uncovered_count'];
        $this->rotationPreview['unverifiable'] = $validation['unverifiable_conflicts'];
        $this->confirmUncovered = false;
        $this->closeEditPreviewRow();

        Notification::make()
            ->success()
            ->title(__('tasks.supervision_shifts.schedule.row_updated_notice'))
            ->send();
    }

    public function closeEditPreviewRow(): void
    {
        $this->editingRow = ['index' => null, 'employee_id' => null, 'error' => null];
        $this->dispatch('close-modal', id: 'edit-rotation-row-modal');
    }

    /**
     * Prepare all view-ready data for the paginated preview Blade partial so the
     * template stays strictly presentational.
     *
     * @return array<string, mixed>
     */
    public function getPreviewViewData(): array
    {
        $assignments = $this->rotationPreview['assignments'];
        $exclusions = $this->rotationPreview['exclusions'];
        $totalRows = count($assignments);
        $uncoveredCount = (int) $this->rotationPreview['uncovered_count'];
        $totalPages = max(1, (int) ceil($totalRows / self::PREVIEW_PER_PAGE));
        $currentPage = max(1, min($this->previewPage, $totalPages));
        $offset = ($currentPage - 1) * self::PREVIEW_PER_PAGE;
        $slice = array_slice($assignments, $offset, self::PREVIEW_PER_PAGE, true);

        $rows = [];
        foreach ($slice as $rowIndex => $row) {
            $employeeId = $row['employee_id'] ?? null;
            $notes = [];
            foreach ($exclusions[$rowIndex] ?? [] as $exclusion) {
                // Global unverifiable legacy warnings are shown once in the top banner instead of repeating on every row.
                if (($exclusion['reason'] ?? '') === 'legacy_missing_dates') {
                    continue;
                }
                $notes[] = $this->formatExclusionLine($this->employeeDisplayName((int) $exclusion['employee_id']), $exclusion);
            }

            $rows[] = [
                'index' => $rowIndex,
                'number' => $rowIndex + 1,
                'period' => $this->formatPeriodLabel($row['start_date'], $row['end_date']),
                'employee_id' => $employeeId,
                'employee_name' => $employeeId !== null ? $this->employeeDisplayName((int) $employeeId) : null,
                'notes' => $notes,
            ];
        }

        $unverifiableNames = [];
        foreach (array_keys($this->rotationPreview['unverifiable']) as $unverifiableEmpId) {
            $unverifiableNames[] = $this->employeeDisplayName((int) $unverifiableEmpId);
        }

        $summaryRows = [];
        $availableTeamCount = 0;
        $shortDurationUnassignedNames = [];

        foreach ($this->rotationPreview['summary'] as $employeeId => $stats) {
            $isUnverifiable = isset($this->rotationPreview['unverifiable'][$employeeId]);
            $periodsCount = (int) $stats['periods_count'];
            $displayName = $this->employeeDisplayName((int) $employeeId);

            if (! $isUnverifiable) {
                $availableTeamCount++;
                if ($periodsCount === 0) {
                    $shortDurationUnassignedNames[] = $displayName;
                }
            }

            $summaryRows[] = [
                'name' => $displayName,
                'periods_count' => $periodsCount,
                'days_count' => (int) $stats['days_count'],
                'is_unverifiable' => $isUnverifiable,
            ];
        }

        $hasShortDurationNotice = $totalRows > 0
            && $totalRows < $availableTeamCount
            && $shortDurationUnassignedNames !== [];

        $editingIndex = $this->editingRow['index'];
        $editingPeriod = ($editingIndex !== null && isset($assignments[$editingIndex]))
            ? $this->formatPeriodLabel($assignments[$editingIndex]['start_date'], $assignments[$editingIndex]['end_date'])
            : null;

        return [
            'total_rows' => $totalRows,
            'covered_count' => $totalRows - $uncoveredCount,
            'uncovered_count' => $uncoveredCount,
            'is_overnight' => (bool) $this->rotationPreview['is_overnight'],
            'is_stale' => $this->isPreviewStale(),
            'has_unverifiable' => $unverifiableNames !== [],
            'unverifiable_names' => $unverifiableNames,
            'has_short_duration_notice' => $hasShortDurationNotice,
            'available_team_count' => $availableTeamCount,
            'short_duration_unassigned_names' => $shortDurationUnassignedNames,
            'summary_rows' => $summaryRows,
            'rows' => $rows,
            'employee_names' => $this->rotationPreview['employee_names'],
            'current_page' => $currentPage,
            'total_pages' => $totalPages,
            'showing_from' => $totalRows > 0 ? $offset + 1 : 0,
            'showing_to' => min($offset + self::PREVIEW_PER_PAGE, $totalRows),
            'editing_period' => $editingPeriod,
            'editing_error' => $this->editingRow['error'],
        ];
    }

    /**
     * Build the persistence payload merged with the current preview state.
     *
     * @param  array<string, mixed>  $formData
     * @return array<string, mixed>
     */
    protected function buildRotationPersistencePayload(array $formData, bool $includeVersion = false): array
    {
        $payload = array_merge($formData, [
            'schedule_assignments' => $this->rotationPreview['assignments'],
            'preview_fingerprint' => $this->rotationPreview['fingerprint'],
            'confirm_uncovered' => $this->confirmUncovered,
        ]);

        if ($includeVersion) {
            $payload['expected_version'] = $this->expectedScheduleVersion;
        }

        return $payload;
    }

    protected function hydratePreviewFromRecord(SupervisionShift $record): void
    {
        if (! $record->isValidRotationSchedule()) {
            return;
        }

        $teamIds = array_values(array_unique(array_filter(
            array_map('intval', (array) ($record->assigned_employees ?? [])),
            fn (int $id): bool => $id > 0
        )));

        $assignments = array_values((array) ($record->schedule_assignments ?? []));
        $uncoveredCount = count(array_filter($assignments, fn (array $row): bool => empty($row['employee_id'])));

        $this->rotationPreview = [
            'assignments' => $assignments,
            'exclusions' => [],
            'summary' => SupervisionShiftScheduleService::summarizeAssignments($teamIds, $assignments),
            'unverifiable' => [],
            'employee_names' => $this->resolveEmployeeNames(['assigned_employees' => $teamIds], $assignments),
            'uncovered_count' => $uncoveredCount,
            'is_overnight' => $record->start_time && $record->end_time
                ? (substr((string) $record->end_time, 0, 5) < substr((string) $record->start_time, 0, 5))
                : false,
            'fingerprint' => SupervisionShiftScheduleService::inputFingerprint([
                'schedule_type' => $record->schedule_type,
                'start_date' => $record->start_date?->toDateString(),
                'end_date' => $record->end_date?->toDateString(),
                'start_time' => $record->start_time,
                'end_time' => $record->end_time,
                'assigned_employees' => $teamIds,
            ]),
        ];

        $this->expectedScheduleVersion = $record->scheduleVersionToken();
        $this->confirmUncovered = $uncoveredCount > 0;
        $this->previewPage = 1;
    }

    private function isPreviewStale(): bool
    {
        $fingerprint = $this->rotationPreview['fingerprint'];
        if ($this->rotationPreview['assignments'] === [] || $fingerprint === '') {
            return false;
        }

        return ! hash_equals(
            SupervisionShiftScheduleService::inputFingerprint($this->form->getRawState()),
            $fingerprint
        );
    }

    /**
     * @param  array<string, mixed>  $conflict
     */
    private function formatExclusionLine(string $employeeName, array $conflict): string
    {
        if (($conflict['reason'] ?? 'time_overlap') === 'legacy_missing_dates') {
            return __('tasks.supervision_shifts.schedule.excluded_unverifiable', ['employee' => $employeeName]);
        }

        if (empty($conflict['can_view'])) {
            return __('tasks.supervision_shifts.schedule.excluded_hidden', ['employee' => $employeeName]);
        }

        if (! empty($conflict['conservative_full_day'])) {
            return __('tasks.supervision_shifts.schedule.excluded_conservative', [
                'employee' => $employeeName,
                'title' => (string) ($conflict['title'] ?? ''),
            ]);
        }

        return __('tasks.supervision_shifts.schedule.excluded_visible', [
            'employee' => $employeeName,
            'title' => (string) ($conflict['title'] ?? ''),
            'start' => (string) ($conflict['start_time'] ?? ''),
            'end' => (string) ($conflict['end_time'] ?? ''),
        ]);
    }

    private function formatPeriodLabel(string $startDate, string $endDate): string
    {
        return $startDate === $endDate ? $startDate : "{$startDate} ➔ {$endDate}";
    }

    private function employeeDisplayName(int $employeeId): string
    {
        return $this->rotationPreview['employee_names'][$employeeId]
            ?? __('tasks.supervision_shifts.print.employee_prefix', ['id' => $employeeId]);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $assignments
     * @return array<int, string>
     */
    private function resolveEmployeeNames(array $state, array $assignments): array
    {
        $ids = array_values(array_unique(array_filter(array_merge(
            array_map('intval', (array) ($state['assigned_employees'] ?? [])),
            array_map(fn (array $row): int => (int) ($row['employee_id'] ?? 0), $assignments)
        ), fn (int $id): bool => $id > 0)));

        $names = [];
        foreach (SupervisionShiftAccessService::loadEmployeeLookup($ids) as $employeeId => $employee) {
            $names[(int) $employeeId] = $employee->user?->name
                ?? __('tasks.supervision_shifts.print.employee_prefix', ['id' => $employeeId]);
        }

        return $names;
    }

    protected function getEditingShiftId(): ?int
    {
        if (property_exists($this, 'record') && $this->record instanceof SupervisionShift && $this->record->exists) {
            return (int) $this->record->getKey();
        }

        return null;
    }
}
