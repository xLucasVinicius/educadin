<?php

namespace App\Casts;

use App\Support\Qty;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Quantidade com até 8 casas: inteira volta como int (ações, FIIs), fracionada como float (cripto).
 *
 * @implements CastsAttributes<int|float|null, int|float|string|null>
 */
class Quantity implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): int|float|null
    {
        return $value === null ? null : Qty::norm((float) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : number_format(Qty::norm((float) $value), 8, '.', '');
    }
}
