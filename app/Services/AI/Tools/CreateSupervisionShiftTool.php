<?php

namespace App\Services\AI\Tools;

use App\Services\AI\Contracts\GeminiToolInterface;

class CreateSupervisionShiftTool implements GeminiToolInterface
{
    public function getName(): string
    {
        return 'create_supervision_shift';
    }

    public function getDeclaration(): array
    {
        return [
            'name' => $this->getName(),
            'description' => 'إدراج وردية أو مناوبة إشرافية جديدة لفرق العمل مع تحديد المشرف والمواعيد والمهام.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'title' => [
                        'type' => 'STRING',
                        'description' => 'عنوان أو مسمى وردية الإشراف / المناوبة',
                    ],
                    'supervisor_identifier' => [
                        'type' => 'STRING',
                        'description' => 'اسم المشرف المسؤول أو رقمه الوظيفي أو هويته',
                    ],
                    'start_date' => [
                        'type' => 'STRING',
                        'description' => 'تاريخ البداية بصيغة YYYY-MM-DD',
                    ],
                    'end_date' => [
                        'type' => 'STRING',
                        'description' => 'تاريخ النهاية بصيغة YYYY-MM-DD',
                    ],
                    'start_time' => [
                        'type' => 'STRING',
                        'description' => 'وقت بداية المناوبة (مثال: 08:00)',
                    ],
                    'end_time' => [
                        'type' => 'STRING',
                        'description' => 'وقت نهاية المناوبة (مثال: 16:00)',
                    ],
                    'tasks' => [
                        'type' => 'STRING',
                        'description' => 'المهام والتكليفات المطلوبة خلال الوردية',
                    ],
                    'notes' => [
                        'type' => 'STRING',
                        'description' => 'ملاحظات إضافية',
                    ],
                ],
                'required' => ['title'],
            ],
        ];
    }

    public function execute(array $arguments): array
    {
        return [
            'success' => false,
            'message' => __('tasks.supervision_shifts.validation.ai_tool_disabled'),
        ];
    }
}
