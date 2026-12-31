<?php

namespace App\Services\AI\Security;

final readonly class SmartImportCompanyResolution
{
    public function __construct(
        public bool $resolved,
        public ?int $companyId = null,
        public ?string $errorCode = null,
        public ?string $message = null,
    ) {}

    public static function ok(?int $companyId): self
    {
        return new self(resolved: true, companyId: $companyId);
    }

    public static function fail(string $errorCode, string $message): self
    {
        return new self(resolved: false, companyId: null, errorCode: $errorCode, message: $message);
    }
}
