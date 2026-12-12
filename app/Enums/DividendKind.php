<?php

namespace App\Enums;

enum DividendKind: string
{
    case Dividend = 'dividend';
    case Jcp = 'jcp';
    case Income = 'income';

    public function label(): string
    {
        return match ($this) {
            self::Dividend => 'Dividendo',
            self::Jcp => 'JCP',
            self::Income => 'Rendimento',
        };
    }
}
