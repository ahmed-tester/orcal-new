<?php

namespace App\Console\Commands;

use App\Services\Tasks\Renewals\DocumentRenewalObsoleteCleanupService;
use Illuminate\Console\Command;

class CleanupObsoleteV1DocumentRenewalsCommand extends Command
{
    protected $signature = 'documents:cleanup-obsolete-v1
                            {--dry-run : Preview without writes or notifications (default)}
                            {--apply : Explicitly delete approved obsolete V1 renewal pairs}
                            {--request=* : Restrict to exact request codes (required for --apply)}
                            {--confirm-preview= : Preview hash printed by --dry-run (required for --apply)}
                            {--allow-confirmed-review : Explicitly allow needs_confirmation codes included in --request with matching --confirm-preview}';

    protected $description = 'Preview and safely delete obsolete conflicted V1 document renewal requests and their pristine draft invoices';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $dryRun = (bool) $this->option('dry-run');
        $allowConfirmedReview = (bool) $this->option('allow-confirmed-review');
        $confirmPreview = trim((string) ($this->option('confirm-preview') ?? ''));
        $codes = array_values(array_unique((array) $this->option('request')));

        $hasInvalidCodes = array_filter(
            $codes,
            static fn ($code): bool => ! is_string($code) || ! preg_match('/^TSK-C\d+-\d+$/D', $code),
        ) !== [];

        if (($apply && $dryRun) || $hasInvalidCodes) {
            $this->error('Invalid or conflicting options. Provide exact request codes.');

            return self::INVALID;
        }

        if ($apply && ($codes === [] || $confirmPreview === '')) {
            $this->error('--apply requires explicit --request codes and a matching --confirm-preview hash.');

            return self::INVALID;
        }

        if (! $apply && ($confirmPreview !== '' || $allowConfirmedReview)) {
            $this->error('--confirm-preview and --allow-confirmed-review are only valid with --apply.');

            return self::INVALID;
        }

        if (! DocumentRenewalObsoleteCleanupService::isEnabled()) {
            $this->error('Document renewals and workflow V2 must be enabled.');

            return self::FAILURE;
        }

        if (! $apply) {
            $this->info('[DRY-RUN] No writes or notifications.');
            $preview = DocumentRenewalObsoleteCleanupService::preview($codes);

            foreach ($preview['items'] as $item) {
                $flags = [];
                if (! empty($item['source_soft_deleted'])) {
                    $flags[] = 'source_soft_deleted';
                }
                if (! empty($item['employee_soft_deleted'])) {
                    $flags[] = 'employee_soft_deleted';
                }

                $line = sprintf(
                    '%s | %s | %s | req:%d | inv:%s | %s | co:%s->%s | exp:%s->%s',
                    $item['task_code'],
                    $item['classification'],
                    $item['reason'],
                    $item['request_id'],
                    $item['invoice_id'] !== null ? (string) $item['invoice_id'] : 'none',
                    $item['document_type'] !== '' ? $item['document_type'] : 'unknown',
                    $item['request_company_id'] !== null ? (string) $item['request_company_id'] : 'none',
                    $item['source_company_id'] !== null ? (string) $item['source_company_id'] : 'none',
                    $item['request_expiry'] ?? 'none',
                    $item['current_expiry'] ?? 'none',
                );

                if ($flags !== []) {
                    $line .= ' | flags:'.implode(',', $flags);
                }

                $this->line($line);
            }

            foreach ($preview['not_found'] as $code) {
                $this->warn('Request not found: '.$code);
            }

            if ($preview['deletable_codes'] !== []) {
                $this->line('Deletable codes: '.implode(', ', $preview['deletable_codes']));
            }

            if ($preview['needs_confirmation_codes'] !== []) {
                $this->line('Needs confirmation codes: '.implode(', ', $preview['needs_confirmation_codes']));
            }

            $this->line('Preview hash: '.$preview['preview_hash']);

            $summary = [
                'checked' => $preview['checked'],
                'deletable' => $preview['deletable'],
                'needs_confirmation' => $preview['needs_confirmation'],
                'skipped' => $preview['skipped'],
                'not_found' => count($preview['not_found']),
                'preview_hash' => $preview['preview_hash'],
            ];
            $this->line(json_encode($summary, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info('[APPLY] Deleting explicitly approved obsolete V1 renewal pairs.');

        $summary = DocumentRenewalObsoleteCleanupService::apply(
            codes: $codes,
            confirmPreviewHash: $confirmPreview,
            allowConfirmedReview: $allowConfirmedReview,
            report: function (string $code, array $result): void {
                $line = $code.' | '.$result['outcome'].' | '.($result['reason'] ?? 'ok');
                if (isset($result['invoice_id'])) {
                    $line .= ' | inv:'.$result['invoice_id'];
                }
                if (isset($result['audit_log_id'])) {
                    $line .= ' | audit:'.$result['audit_log_id'];
                }
                $this->line($line);
            },
        );

        if (! empty($summary['preview_mismatch'])) {
            $this->error('Preview hash mismatch. Request list or state changed since preview. Re-run --dry-run with the exact --request list.');

            return self::FAILURE;
        }

        foreach ($summary['not_found'] as $code) {
            $this->warn('Request not found: '.$code);
        }

        $outputSummary = [
            'checked' => $summary['checked'],
            'deletable' => $summary['deletable'],
            'needs_confirmation' => $summary['needs_confirmation'],
            'deleted' => $summary['deleted'],
            'skipped' => $summary['skipped'],
            'failed' => $summary['failed'],
            'not_found' => count($summary['not_found']),
            'preview_hash' => $summary['preview_hash'],
        ];
        $this->line(json_encode($outputSummary, JSON_THROW_ON_ERROR));

        return $summary['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
