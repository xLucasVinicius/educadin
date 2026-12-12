<?php

namespace App\Models;

use App\Casts\Quantity;
use App\Enums\DividendKind;
use Carbon\CarbonImmutable;
use Database\Factories\InvestmentDividendFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Provento (dividendo, JCP ou rendimento de FII), lançado à mão ou pela sincronização com a brapi.
 *
 * @property int $id
 * @property int $user_id
 * @property int $investment_asset_id
 * @property DividendKind $kind
 * @property int $amount Centavos, total recebido.
 * @property CarbonImmutable $paid_on
 */
#[Fillable(['user_id', 'investment_asset_id', 'kind', 'source', 'external_key', 'amount', 'per_share', 'quantity', 'record_date', 'paid_on', 'edited_at', 'dismissed_at'])]
class InvestmentDividend extends Model
{
    /** @use HasFactory<InvestmentDividendFactory> */
    use HasFactory;

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_BRAPI = 'brapi';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => DividendKind::class,
            'amount' => 'integer',
            'per_share' => 'decimal:8',
            'quantity' => Quantity::class,
            'record_date' => 'immutable_date:Y-m-d',
            'paid_on' => 'immutable_date:Y-m-d',
            'edited_at' => 'immutable_datetime',
            'dismissed_at' => 'immutable_datetime',
        ];
    }

    /** Lançado pela sincronização com a brapi. */
    public function isAutomatic(): bool
    {
        return $this->source === self::SOURCE_BRAPI;
    }

    /** Ainda não foi pago (anunciado, "a receber"). */
    public function isUpcoming(): bool
    {
        return $this->paid_on->isAfter(today());
    }

    /** Proventos que a pessoa não excluiu. */
    public function scopeVisible(Builder $query): void
    {
        $query->whereNull('dismissed_at');
    }

    /** Já pagos (entram nos totais). */
    public function scopeReceived(Builder $query): void
    {
        $query->whereNull('dismissed_at')->where('paid_on', '<=', today()->toDateString());
    }

    /** Anunciados e ainda não pagos ("a receber"). */
    public function scopeUpcoming(Builder $query): void
    {
        $query->whereNull('dismissed_at')->where('paid_on', '>', today()->toDateString());
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(InvestmentAsset::class, 'investment_asset_id');
    }
}
