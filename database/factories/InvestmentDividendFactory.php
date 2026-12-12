<?php

namespace Database\Factories;

use App\Enums\DividendKind;
use App\Models\InvestmentAsset;
use App\Models\InvestmentDividend;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvestmentDividend>
 */
class InvestmentDividendFactory extends Factory
{
    public function definition(): array
    {
        return [
            'investment_asset_id' => InvestmentAsset::factory(),
            'user_id' => fn (array $attributes) => InvestmentAsset::find($attributes['investment_asset_id'])->user_id,
            'kind' => DividendKind::Dividend,
            'amount' => fake()->numberBetween(100, 50000),
            'paid_on' => fake()->dateTimeBetween('-6 months', 'now')->format('Y-m-d'),
        ];
    }
}
