<?php

namespace Database\Factories;

use App\Enums\AssetType;
use App\Models\InvestmentAsset;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvestmentAsset>
 */
class InvestmentAssetFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory()->premium(), // Investimentos é do Premium
            'ticker' => strtoupper(fake()->unique()->lexify('????')).fake()->randomElement(['3', '4']),
            'type' => AssetType::Stock,
            'name' => null,
        ];
    }

    public function fii(): static
    {
        return $this->state(fn () => [
            'ticker' => strtoupper(fake()->unique()->lexify('????')).'11',
            'type' => AssetType::Fii,
        ]);
    }
}
