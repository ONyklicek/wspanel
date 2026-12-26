<?php

namespace App\Enums;

use NyonCode\WireCore\Foundation\Contracts\Enum\HasColor;
use NyonCode\WireCore\Foundation\Contracts\Enum\HasLabel;

/**
 * What a paired phone may do, within what its user may: each includes the
 * ones before it.
 */
enum DeviceAbility: string implements HasColor, HasLabel
{
    case Read = 'read';
    case Operate = 'operate';
    case Manage = 'manage';

    public function allows(self $needed): bool
    {
        return array_search($this, self::cases(), true) >= array_search($needed, self::cases(), true);
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Read => __('Jen čtení'),
            self::Operate => __('Provoz (deploy, restart)'),
            self::Manage => __('Plná správa'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Read => 'gray',
            self::Operate => 'info',
            self::Manage => 'warning',
        };
    }
}
