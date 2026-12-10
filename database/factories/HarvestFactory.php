<?php

namespace Database\Factories;

use App\Enums\HarvestOutcome;
use App\Enums\LossCause;
use App\Models\Harvest;
use App\Models\Production;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<Harvest>
 */
class HarvestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'production_id' => Production::factory()->pending(Carbon::today()->subDays(5)->toDateString()),
            'harvest_date' => Carbon::today()->subDays(fake()->numberBetween(0, 30)),
            'quantity' => fake()->randomFloat(3, 1, 20),
            'outcome' => HarvestOutcome::Normal,
        ];
    }

    public function partialLoss(LossCause $cause = LossCause::Pest, float $lost = 2): static
    {
        return $this->state(fn () => ['outcome' => HarvestOutcome::PartialLoss, 'loss_cause' => $cause, 'lost_quantity' => $lost]);
    }

    public function totalLoss(LossCause $cause = LossCause::Flood): static
    {
        return $this->state(fn () => ['outcome' => HarvestOutcome::TotalLoss, 'loss_cause' => $cause, 'quantity' => 0]);
    }
}
