<?php

namespace App\Models;

use App\Enums\AssetType;
use Database\Factories\InvestmentAssetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Ativo da carteira de um usuário (uma linha por ticker).
 *
 * @property int $id
 * @property int $user_id
 * @property string $ticker
 * @property AssetType $type
 * @property string|null $name
 * @property int|null $manual_price Cotação digitada pelo usuário, em centavos.
 * @property Carbon|null $manual_price_at
 * @property string $currency BRL ou USD.
 * @property string|null $fi_kind Renda fixa: cdb, lci, lca, tesouro_selic, tesouro_ipca, tesouro_pre, debenture, other.
 * @property string|null $fi_index Renda fixa: cdi, pre, ipca ou selic.
 * @property float|null $fi_rate Renda fixa: % do CDI (pós) ou % a.a. (pré, IPCA+ e Selic+).
 * @property Carbon|null $maturity_on
 * @property bool $tax_exempt
 */
#[Fillable(['user_id', 'ticker', 'type', 'currency', 'name', 'manual_price', 'manual_price_at', 'fi_kind', 'fi_index', 'fi_rate', 'maturity_on', 'tax_exempt'])]
class InvestmentAsset extends Model
{
    /** @use HasFactory<InvestmentAssetFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => AssetType::class,
            'manual_price' => 'integer',
            'manual_price_at' => 'datetime',
            'fi_rate' => 'float',
            'maturity_on' => 'immutable_date:Y-m-d',
            'tax_exempt' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function trades(): HasMany
    {
        return $this->hasMany(InvestmentTrade::class);
    }

    public function dividends(): HasMany
    {
        // Os automáticos que a pessoa excluiu ficam guardados (para não voltarem), mas não aparecem.
        return $this->hasMany(InvestmentDividend::class)->whereNull('dismissed_at');
    }

    /** Cotação mais recente guardada para este ticker. */
    public function latestQuote(): HasOne
    {
        return $this->hasOne(InvestmentQuote::class, 'ticker', 'ticker')->latestOfMany('quoted_on');
    }

    public function isFixedIncome(): bool
    {
        return $this->type === AssetType::FixedIncome;
    }

    public function isUsd(): bool
    {
        return $this->currency === 'USD';
    }

    /** Ticker na tela: a renda fixa usa o nome (o código dela é interno). */
    public function displayName(): string
    {
        return $this->isFixedIncome() ? (string) ($this->name ?: 'Renda fixa') : $this->ticker;
    }

    /** Deixa o ticker sempre em maiúsculas e sem espaços. */
    public static function normalizeTicker(string $ticker): string
    {
        return strtoupper(preg_replace('/\s+/', '', $ticker));
    }
}
