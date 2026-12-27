<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;

enum RoscaInstallmentType: string implements HasColor, HasIcon, HasLabel
{
    case FIXED = 'fixed';
    case VARIABLE = 'variable';

    public function getLabel(): string
    {
        return match ($this) {
            self::FIXED => __('funds.enums.installment_type.fixed'),
            self::VARIABLE => __('funds.enums.installment_type.variable'),
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::FIXED => 'info',
            self::VARIABLE => 'warning',
        };
    }

    public function getIcon(): ?string
    {
        return match ($this) {
            self::FIXED => 'heroicon-m-lock-closed',
            self::VARIABLE => 'heroicon-m-adjustments-horizontal',
        };
    }
}
