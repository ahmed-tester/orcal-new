<?php

namespace App\Services\AI\Tools;

use App\Enums\GeneralStatus;
use App\Models\Branch;
use App\Services\AI\Contracts\GeminiToolInterface;
use App\Services\AI\SmartImportFailure;

class CreateBranchTool implements GeminiToolInterface
{
    public function getName(): string
    {
        return 'create_branch_record';
    }

    public function getDeclaration(): array
    {
        return [
            'name' => $this->getName(),
            'description' => 'إدراج فرع أو موقع عمل جديد للمنشأة.',
            'parameters' => [
                'type' => 'OBJECT',
                'properties' => [
                    'name' => [
                        'type' => 'STRING',
                        'description' => 'اسم الفرع (مثال: فرع الرياض، فرع جدة الرئيسي)',
                    ],
                    'phone' => [
                        'type' => 'STRING',
                        'description' => 'هاتف الفرع',
                    ],
                    'address' => [
                        'type' => 'STRING',
                        'description' => 'عنوان الفرع أو المدينة',
                    ],
                    'email' => [
                        'type' => 'STRING',
                        'description' => 'البريد الإلكتروني للفرع',
                    ],
                ],
                'required' => ['name'],
            ],
        ];
    }

    public function execute(array $arguments): array
    {
        try {
            $name = trim($arguments['name'] ?? '');
            $phone = trim($arguments['phone'] ?? '');
            $address = trim($arguments['address'] ?? '');
            $email = trim($arguments['email'] ?? '');

            if (empty($name)) {
                return ['success' => false, 'message' => 'اسم الفرع مطلوب.'];
            }

            $companyId = ! empty($arguments['company_id']) ? (int) $arguments['company_id'] : null;
            if ($companyId === null) {
                return ['success' => false, 'message' => __('smart_import.security.company_out_of_scope')];
            }

            $existing = Branch::where('company_id', $companyId)
                ->where('name', $name)
                ->first();

            if ($existing) {
                return [
                    'success' => false,
                    'message' => "تنبيه (مكرر): الفرع ({$name}) مسجل مسبقاً بكود #{$existing->branch_code}، تم تخطيه.",
                ];
            }

            $branch = Branch::create([
                'company_id' => $companyId,
                'name' => $name,
                'phone' => $phone ?: null,
                'address' => $address ?: null,
                'email' => $email ?: null,
                'status' => GeneralStatus::ACTIVE,
            ]);

            return [
                'success' => true,
                'message' => "تم تسجيل الفرع ({$name}) بنجاح بكود #{$branch->branch_code}",
                'record_name' => $name,
                'details' => [
                    'branch_code' => $branch->branch_code,
                    'phone' => $phone ?: '--',
                ],
            ];
        } catch (\Throwable $e) {
            return SmartImportFailure::forTool($this->getName(), $e);
        }
    }
}
