<?php

namespace Database\Factories;

use App\Enums\AssetType;
use App\Models\InvestmentTarget;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvestmentTarget>
 */
class InvestmentTargetFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'type' => AssetType::Stock,
            'percent' => 5000,
        ];
    }
}
