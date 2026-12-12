<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Cotação de fechamento (ou a última do dia) de um ticker, vinda da brapi.dev.
 * Fica uma linha por ticker por dia; a atualização do mesmo dia sobrescreve.
 *
 * @property int $id
 * @property string $ticker
 * @property int $price Centavos, na moeda do ativo (US$ para Stocks fora da B3).
 * @property float|null $change_pct Variação do dia, em %.
 * @property CarbonImmutable $quoted_on
 * @property CarbonImmutable|null $market_time
 */
#[Fillable(['ticker', 'price', 'change_pct', 'quoted_on', 'market_time'])]
class InvestmentQuote extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'change_pct' => 'float',
            'quoted_on' => 'immutable_date:Y-m-d',
            'market_time' => 'immutable_datetime',
        ];
    }
}
