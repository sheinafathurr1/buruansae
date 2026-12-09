<?php

namespace App\Policies;

use App\Models\Harvest;
use App\Models\User;

/** Satu kali panen: aturannya sama dengan data tanamnya (ProductionPolicy). */
class HarvestPolicy
{
    public function update(User $user, Harvest $harvest): bool
    {
        return $user->managesGroup($harvest->production->farmer_group_id);
    }

    /** Staf hanya boleh menghapus catatan panen yang ia catat sendiri; sisanya lewat admin. */
    public function delete(User $user, Harvest $harvest): bool
    {
        return $user->isAdmin()
            || ($harvest->created_by === $user->id && $user->managesGroup($harvest->production->farmer_group_id));
    }
}
