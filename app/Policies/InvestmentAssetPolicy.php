<?php

namespace App\Policies;

use App\Models\InvestmentAsset;
use App\Models\User;

class InvestmentAssetPolicy
{
    public function view(User $user, InvestmentAsset $asset): bool
    {
        return $asset->user_id === $user->id;
    }

    public function update(User $user, InvestmentAsset $asset): bool
    {
        return $asset->user_id === $user->id;
    }

    public function delete(User $user, InvestmentAsset $asset): bool
    {
        return $asset->user_id === $user->id;
    }
}
