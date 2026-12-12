<?php

namespace App\Models;

use App\Enums\AssetType;
use Database\Factories\InvestmentTargetFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Meta de alocação de uma classe de ativo na carteira. percent em centésimos de ponto (3500 = 35%).
 */
class InvestmentTarget extends Model
{
    /** @use HasFactory<InvestmentTargetFactory> */
    use HasFactory;

    protected $fillable = ['user_id', 'type', 'percent'];

    protected function casts(): array
    {
        return [
            'type' => AssetType::class,
            'percent' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
