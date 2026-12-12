<?php

namespace App\Models;

use App\Casts\Quantity;
use App\Enums\TradeSide;
use Carbon\CarbonImmutable;
use Database\Factories\InvestmentTradeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Compra ou venda de um ativo.
 *
 * @property int $id
 * @property int $user_id
 * @property int $investment_asset_id
 * @property TradeSide $side
 * @property int|float $quantity Inteira na B3; até 8 casas em cripto e no exterior. Renda fixa: 1.
 * @property int $unit_price Centavos (na moeda do ativo) por ação/cota; na renda fixa, o valor aplicado/resgatado.
 * @property int $fees Centavos, na moeda do ativo.
 * @property float|null $fx_rate R$ por US$ no dia (ativos em dólar).
 * @property CarbonImmutable $traded_on
 */
#[Fillable(['user_id', 'investment_asset_id', 'side', 'quantity', 'unit_price', 'fees', 'fx_rate', 'traded_on'])]
class InvestmentTrade extends Model
{
    /** @use HasFactory<InvestmentTradeFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'side' => TradeSide::class,
            'quantity' => Quantity::class,
            'unit_price' => 'integer',
            'fees' => 'integer',
            'fx_rate' => 'float',
            'traded_on' => 'immutable_date:Y-m-d',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(InvestmentAsset::class, 'investment_asset_id');
    }

    /** Valor da operação sem as taxas, em centavos da moeda do ativo. */
    public function gross(): int
    {
        return (int) round($this->quantity * $this->unit_price);
    }

    /** Câmbio usado para levar a operação a reais (1 para ativos em real). */
    public function fx(): float
    {
        return $this->fx_rate ?: 1.0;
    }

    /** Valor da operação sem as taxas, em centavos de real. */
    public function grossBrl(): int
    {
        return (int) round($this->quantity * $this->unit_price * $this->fx());
    }

    /** Taxas em centavos de real. */
    public function feesBrl(): int
    {
        return (int) round($this->fees * $this->fx());
    }
}
