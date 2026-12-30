<?php

namespace App\Services\AI\Security;

final readonly class SmartImportAuthorizationDecision
{
    public function __construct(
        public bool $allowed,
        public ?string $errorCode = null,
        public ?string $message = null,
        public ?int $resolvedCompanyId = null,
        public ?SmartImportToolDefinition $definition = null,
    ) {}

    public static function allow(
        SmartImportToolDefinition $definition,
        ?int $resolvedCompanyId = null,
    ): self {
        return new self(
            allowed: true,
            resolvedCompanyId: $resolvedCompanyId,
            definition: $definition,
        );
    }

    public static function deny(
        string $errorCode,
        string $message,
        ?SmartImportToolDefinition $definition = null,
    ): self {
        return new self(
            allowed: false,
            errorCode: $errorCode,
            message: $message,
            definition: $definition,
        );
    }
}
