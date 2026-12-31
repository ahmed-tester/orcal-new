<?php

namespace App\Services\AI\Security;

final readonly class SmartImportToolDefinition
{
    public function __construct(
        public string $name,
        public string $toolClass,
        public ?string $permission,
        public SmartImportToolScope $scope,
        public string $group,
        public bool $registered = true,
        public bool $exposedToGemini = true,
        public bool $requiresApprovalWorkflow = false,
        public ?string $disabledReason = null,
    ) {}

    public function isDisabled(): bool
    {
        return $this->scope === SmartImportToolScope::DISABLED;
    }

    public function requiresCompany(): bool
    {
        return $this->scope === SmartImportToolScope::COMPANY_SCOPED;
    }
}
