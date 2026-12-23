<?php

namespace App\Services\Tasks\Renewals\Requests;

use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RenewalReevaluationScheduler
{
    /** @var \WeakMap<DatabaseTransactionRecord, object>|null */
    private static ?\WeakMap $transactionBuckets = null;

    /** @var (\Closure(?array): array)|null */
    private static ?\Closure $reevaluationRunnerForTesting = null;

    /**
     * Test-only hook to observe scheduled re-evaluation invocations and company scopes.
     *
     * @param  (\Closure(?array): array)|null  $runner
     */
    public static function setReevaluationRunnerForTesting(?\Closure $runner): void
    {
        self::$reevaluationRunnerForTesting = $runner;
    }

    /**
     * Schedule bounded re-evaluation of open available v2 requests AFTER the active
     * outer database transaction commits. Coalesces only contributions from transaction
     * levels that actually commit, and cleans up safely on full or nested rollback.
     *
     * @param  array<int, int>|null  $companyIds  Null means all companies with open available v2 requests
     */
    public static function scheduleReevaluationAfterCommit(?array $companyIds = null): void
    {
        if (! Schema::hasTable('unified_deficiency_tasks')) {
            return;
        }

        $isAll = $companyIds === null;
        $normalizedIds = $isAll
            ? []
            : array_values(array_unique(array_filter(array_map('intval', $companyIds), static fn (int $cid): bool => $cid > 0)));

        if (! $isAll && $normalizedIds === []) {
            return;
        }

        $manager = app()->bound('db.transactions') ? app('db.transactions') : null;
        if (! $manager instanceof DatabaseTransactionsManager) {
            DB::afterCommit(static function () use ($isAll, $normalizedIds): void {
                self::executeScheduledReevaluation($isAll ? null : $normalizedIds);
            });

            return;
        }

        $transactions = self::resolveApplicableTransactions($manager);
        if ($transactions === null) {
            self::executeScheduledReevaluation($isAll ? null : $normalizedIds);

            return;
        }

        [$current, $root] = $transactions;

        self::ensureRootBucketRegistered($root);
        self::recordIntoBucket($current, $root, $isAll, $normalizedIds);
    }

    /**
     * Resolve the current and root applicable transaction records for the active connection.
     *
     * @return array{0: DatabaseTransactionRecord, 1: DatabaseTransactionRecord}|null
     */
    private static function resolveApplicableTransactions(DatabaseTransactionsManager $manager): ?array
    {
        $connectionName = DB::connection()->getName();
        $pending = $manager->callbackApplicableTransactions()
            ->filter(static fn (DatabaseTransactionRecord $t): bool => $t->connection === $connectionName)
            ->values();

        if ($pending->isEmpty()) {
            return null;
        }

        $applicableIds = [];
        foreach ($pending as $record) {
            $applicableIds[spl_object_id($record)] = true;
        }

        /** @var DatabaseTransactionRecord $current */
        $current = $pending->last();
        $root = $current;
        while ($root->parent instanceof DatabaseTransactionRecord && isset($applicableIds[spl_object_id($root->parent)])) {
            $root = $root->parent;
        }

        return [$current, $root];
    }

    /**
     * Initialize the root transaction bucket and attach its commit/rollback callbacks once.
     */
    private static function ensureRootBucketRegistered(DatabaseTransactionRecord $root): void
    {
        self::$transactionBuckets ??= new \WeakMap;

        if (isset(self::$transactionBuckets[$root])) {
            return;
        }

        self::$transactionBuckets[$root] = (object) [
            'all' => false,
            'companyIds' => [],
        ];

        $root->addCallback(static function () use ($root): void {
            if (self::$transactionBuckets === null || ! isset(self::$transactionBuckets[$root])) {
                return;
            }

            $state = self::$transactionBuckets[$root];
            unset(self::$transactionBuckets[$root]);

            $targetIds = $state->all ? null : array_keys($state->companyIds);
            if (! $state->all && $targetIds === []) {
                return;
            }

            self::executeScheduledReevaluation($targetIds);
        });

        $root->addCallbackForRollback(static function () use ($root): void {
            if (self::$transactionBuckets !== null) {
                unset(self::$transactionBuckets[$root]);
            }
        });
    }

    /**
     * Record scheduled scope into the root bucket immediately for root transactions,
     * or defer merging via a nested-transaction commit callback so rolled-back nested
     * transactions never leak their scope into the outer transaction.
     *
     * @param  array<int, int>  $normalizedIds
     */
    private static function recordIntoBucket(
        DatabaseTransactionRecord $current,
        DatabaseTransactionRecord $root,
        bool $isAll,
        array $normalizedIds,
    ): void {
        if ($current === $root) {
            self::mergeIntoRootBucket($root, $isAll, $normalizedIds);

            return;
        }

        $current->addCallback(static function () use ($root, $isAll, $normalizedIds): void {
            self::mergeIntoRootBucket($root, $isAll, $normalizedIds);
        });
    }

    /**
     * @param  array<int, int>  $normalizedIds
     */
    private static function mergeIntoRootBucket(DatabaseTransactionRecord $root, bool $isAll, array $normalizedIds): void
    {
        if (self::$transactionBuckets === null || ! isset(self::$transactionBuckets[$root])) {
            return;
        }

        $state = self::$transactionBuckets[$root];
        if ($isAll) {
            $state->all = true;
        } else {
            foreach ($normalizedIds as $cid) {
                $state->companyIds[$cid] = true;
            }
        }
    }

    /**
     * @param  array<int, int>|null  $companyIds
     */
    private static function executeScheduledReevaluation(?array $companyIds): void
    {
        if (self::$reevaluationRunnerForTesting !== null) {
            (self::$reevaluationRunnerForTesting)($companyIds);

            return;
        }

        if (! RenewalReevaluationService::hasOpenAvailableV2Requests($companyIds)) {
            return;
        }

        RenewalReevaluationService::reevaluateAvailableRequests($companyIds);
    }
}
