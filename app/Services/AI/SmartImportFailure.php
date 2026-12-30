<?php

namespace App\Services\AI;

use Throwable;

final class SmartImportFailure
{
    /** @return array{success: false, message: string, error_code: string} */
    public static function forTool(string $tool, Throwable $error): array
    {
        // Exception messages may contain SQL, credentials or imported data.
        SmartImportLogger::error('import.tool_failed', [
            'tool' => $tool,
            'exception' => $error::class,
        ]);

        return [
            'success' => false,
            'message' => __('smart_import.security.save_failed'),
            'error_code' => 'save_failed',
        ];
    }
}
