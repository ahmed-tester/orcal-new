<?php

namespace Tests\Feature;

use App\Services\Tasks\Renewals\DocumentRenewalRequestService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tests real outer/nested transaction commit and rollback semantics WITHOUT
 * RefreshDatabase's outer transaction wrapper (per plan Section 2.5).
 */
class DocumentRenewalRollbackReevaluationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('unified_deficiency_tasks')) {
            Schema::create('unified_deficiency_tasks', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('company_id')->nullable();
                $table->string('deficiency_type')->nullable();
                $table->string('status')->nullable();
                $table->unsignedBigInteger('responsible_employee_id')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
            });
        }
    }

    public function test_issue5_full_rollback_does_not_block_subsequent_scheduling(): void
    {
        $recorded = [];
        DocumentRenewalRequestService::setReevaluationRunnerForTesting(function (?array $companyIds) use (&$recorded): array {
            $recorded[] = $companyIds;

            return ['checked' => 0, 'auto_assigned' => 0, 'unassignable' => 0, 'available_multiple' => 0, 'source_conflicts' => 0];
        });

        try {
            try {
                DB::transaction(function (): void {
                    DocumentRenewalRequestService::scheduleReevaluationAfterCommit([101]);
                    throw new \RuntimeException('Force rollback');
                });
            } catch (\RuntimeException) {
                // expected
            }

            $this->assertSame([], $recorded, 'Rolled-back transaction must not run reevaluation');

            DB::transaction(function (): void {
                DocumentRenewalRequestService::scheduleReevaluationAfterCommit([102]);
            });

            $this->assertSame([[102]], $recorded, 'Subsequent transaction after rollback must run only its own company');
        } finally {
            DocumentRenewalRequestService::setReevaluationRunnerForTesting(null);
        }
    }

    public function test_issue5_nested_commit_then_outer_rollback_leaves_no_stale_state(): void
    {
        $recorded = [];
        DocumentRenewalRequestService::setReevaluationRunnerForTesting(function (?array $companyIds) use (&$recorded): array {
            $recorded[] = $companyIds;

            return ['checked' => 0, 'auto_assigned' => 0, 'unassignable' => 0, 'available_multiple' => 0, 'source_conflicts' => 0];
        });

        try {
            try {
                DB::transaction(function (): void {
                    // Inner commits, outer rolls back; nothing scheduled directly on outer
                    DB::transaction(function (): void {
                        DocumentRenewalRequestService::scheduleReevaluationAfterCommit([201]);
                    });
                    throw new \RuntimeException('Force outer rollback');
                });
            } catch (\RuntimeException) {
                // expected
            }

            $this->assertSame([], $recorded);

            // Next transaction must only process 202 (no leakage of 201)
            DB::transaction(function (): void {
                DocumentRenewalRequestService::scheduleReevaluationAfterCommit([202]);
            });

            $this->assertSame([[202]], $recorded);
        } finally {
            DocumentRenewalRequestService::setReevaluationRunnerForTesting(null);
        }
    }

    public function test_issue5_inner_rollback_outer_commit_processes_only_outer(): void
    {
        $recorded = [];
        DocumentRenewalRequestService::setReevaluationRunnerForTesting(function (?array $companyIds) use (&$recorded): array {
            $recorded[] = $companyIds;

            return ['checked' => 0, 'auto_assigned' => 0, 'unassignable' => 0, 'available_multiple' => 0, 'source_conflicts' => 0];
        });

        try {
            DB::transaction(function (): void {
                DocumentRenewalRequestService::scheduleReevaluationAfterCommit([301]);

                try {
                    DB::transaction(function (): void {
                        DocumentRenewalRequestService::scheduleReevaluationAfterCommit([302]);
                        throw new \RuntimeException('Inner rollback');
                    });
                } catch (\RuntimeException) {
                    // expected
                }
            });

            $this->assertSame([[301]], $recorded);
        } finally {
            DocumentRenewalRequestService::setReevaluationRunnerForTesting(null);
        }
    }

    public function test_issue5_level3_commit_level2_rollback_level1_commit_processes_only_level1(): void
    {
        $recorded = [];
        DocumentRenewalRequestService::setReevaluationRunnerForTesting(function (?array $companyIds) use (&$recorded): array {
            $recorded[] = $companyIds;

            return ['checked' => 0, 'auto_assigned' => 0, 'unassignable' => 0, 'available_multiple' => 0, 'source_conflicts' => 0];
        });

        try {
            DB::transaction(function (): void {
                DocumentRenewalRequestService::scheduleReevaluationAfterCommit([401]);

                try {
                    DB::transaction(function (): void {
                        DocumentRenewalRequestService::scheduleReevaluationAfterCommit([402]);

                        DB::transaction(function (): void {
                            DocumentRenewalRequestService::scheduleReevaluationAfterCommit([403]);
                        });

                        throw new \RuntimeException('Level 2 rollback');
                    });
                } catch (\RuntimeException) {
                    // expected
                }
            });

            $this->assertSame([[401]], $recorded);
        } finally {
            DocumentRenewalRequestService::setReevaluationRunnerForTesting(null);
        }
    }

    public function test_issue5_multiple_successful_schedules_coalesce_into_single_run(): void
    {
        $recorded = [];
        DocumentRenewalRequestService::setReevaluationRunnerForTesting(function (?array $companyIds) use (&$recorded): array {
            $recorded[] = $companyIds;

            return ['checked' => 0, 'auto_assigned' => 0, 'unassignable' => 0, 'available_multiple' => 0, 'source_conflicts' => 0];
        });

        try {
            DB::transaction(function (): void {
                DocumentRenewalRequestService::scheduleReevaluationAfterCommit([501]);
                DB::transaction(function (): void {
                    DocumentRenewalRequestService::scheduleReevaluationAfterCommit([502]);
                });
                DocumentRenewalRequestService::scheduleReevaluationAfterCommit([503]);
            });

            $this->assertCount(1, $recorded);
            $ids = $recorded[0];
            sort($ids);
            $this->assertSame([501, 502, 503], $ids);
        } finally {
            DocumentRenewalRequestService::setReevaluationRunnerForTesting(null);
        }
    }

    public function test_issue5_outside_transaction_and_exception_during_processing_do_not_break_next_schedule(): void
    {
        $calls = 0;
        DocumentRenewalRequestService::setReevaluationRunnerForTesting(function (?array $companyIds) use (&$calls): array {
            $calls++;
            if ($calls === 1) {
                throw new \RuntimeException('Transient failure in runner');
            }

            return ['checked' => 0, 'auto_assigned' => 0, 'unassignable' => 0, 'available_multiple' => 0, 'source_conflicts' => 0];
        });

        try {
            try {
                DB::transaction(function (): void {
                    DocumentRenewalRequestService::scheduleReevaluationAfterCommit([601]);
                });
            } catch (\RuntimeException) {
                // expected
            }

            // Outside any transaction -> runs immediately and succeeds
            DocumentRenewalRequestService::scheduleReevaluationAfterCommit([602]);
            $this->assertSame(2, $calls);
        } finally {
            DocumentRenewalRequestService::setReevaluationRunnerForTesting(null);
        }
    }
}
