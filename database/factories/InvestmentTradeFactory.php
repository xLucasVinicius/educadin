<?php

namespace Database\Factories;

use App\Enums\TradeSide;
use App\Models\InvestmentAsset;
use App\Models\InvestmentTrade;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvestmentTrade>
 */
class InvestmentTradeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'investment_asset_id' => InvestmentAsset::factory(),
            'user_id' => fn (array $attributes) => InvestmentAsset::find($attributes['investment_asset_id'])->user_id,
            'side' => TradeSide::Buy,
            'quantity' => fake()->numberBetween(1, 100),
            'unit_price' => fake()->numberBetween(500, 10000),
            'fees' => 0,
            'traded_on' => fake()->dateTimeBetween('-6 months', 'now')->format('Y-m-d'),
        ];
    }

    public function sell(): static
    {
        return $this->state(fn () => ['side' => TradeSide::Sell]);
    }
}
