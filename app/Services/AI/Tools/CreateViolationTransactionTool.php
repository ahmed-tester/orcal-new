<?php

namespace App\Services\AI\Tools;

use App\Services\AI\Contracts\GeminiToolInterface;

class CreateViolationTransactionTool implements GeminiToolInterface
{
    public function getName(): string
    {
        return 'create_violation_transaction';
    }

    public function getDeclaration(): array
    {
        return [
            'name' => $this->getName(),
            'description' => __('smart_import.tools.create_violation_transaction.description'),
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'amount' => [
                        'type' => 'NUMBER',
                        'description' => __('smart_import.tools.create_violation_transaction.amount_desc'),
                    ],
                    'violation_identifier' => [
                        'type' => 'STRING',
                        'description' => __('smart_import.tools.create_violation_transaction.violation_identifier_desc'),
                    ],
                    'transaction_type' => [
                        'type' => 'STRING',
                        'description' => __('smart_import.tools.create_violation_transaction.transaction_type_desc'),
                    ],
                    'transaction_date' => [
                        'type' => 'STRING',
                        'description' => __('smart_import.tools.create_violation_transaction.transaction_date_desc'),
                    ],
                    'description' => [
                        'type' => 'STRING',
                        'description' => __('smart_import.tools.create_violation_transaction.description_desc'),
                    ],
                ],
                'required' => ['amount'],
            ],
        ];
    }

    public function execute(array $arguments): array
    {
        return [
            'success' => false,
            'message' => __('violations.transactions.errors.ai_direct_creation_blocked'),
        ];
    }
}
