<?php

namespace App\Console\Commands;

use App\Services\Tasks\Renewals\DocumentRenewalMigrationService;
use Illuminate\Console\Command;

class MigrateDocumentRenewalsToV2Command extends Command
{
    protected $signature = 'documents:migrate-to-v2
                            {--dry-run : Preview without writes (default)}
                            {--apply : Explicitly migrate eligible requests}
                            {--request=* : Restrict to exact request codes}';

    protected $description = 'Migrate pristine unclaimed V1 renewal requests and their draft invoices to V2';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $codes = array_values(array_unique((array) $this->option('request')));
        if (($apply && $this->option('dry-run')) || array_filter($codes, fn ($code) => ! is_string($code) || ! preg_match('/^TSK-C\d+-\d+$/D', $code))) {
            $this->error('Invalid or conflicting options. Provide exact request codes.');

            return self::INVALID;
        }
        if (! DocumentRenewalMigrationService::isEnabled()) {
            $this->error('Document renewals and workflow V2 must be enabled.');

            return self::FAILURE;
        }

        $this->info($apply ? '[APPLY]' : '[DRY-RUN] No writes or notifications.');
        $summary = DocumentRenewalMigrationService::run($codes, $apply, function (string $code, array $result): void {
            $this->line($code.' | '.$result['outcome'].' | '.($result['reason'] ?? 'eligible: '.$result['eligible_count']));
        });
        foreach ($summary['missing'] as $code) {
            $this->warn('Request not found: '.$code);
        }
        unset($summary['missing']);
        $this->line(json_encode($summary, JSON_THROW_ON_ERROR));

        return $summary['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
