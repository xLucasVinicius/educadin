<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Valor de uma série do mercado num dia, vindo da brapi: selic (% a.a.),
 * ipca (% acumulado em 12 meses, no 1º dia do mês) e usd (R$ por US$).
 * Vale para todos os usuários.
 *
 * @property string $series
 * @property CarbonImmutable $on
 * @property float $value
 */
#[Fillable(['series', 'on', 'value'])]
class InvestmentRate extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'on' => 'immutable_date:Y-m-d',
            'value' => 'float',
        ];
    }
}
