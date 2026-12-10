<?php

namespace Database\Factories;

use App\Models\Distribution;
use App\Models\Harvest;
use App\Models\Production;
use App\Models\RecipientCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Distribution>
 */
class DistributionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'production_id' => Production::factory(),
            // Panen pertama siklusnya (ProductionFactory membuatnya untuk siklus yang sudah dipanen).
            'harvest_id' => fn (array $attributes) => Harvest::query()
                ->where('production_id', $attributes['production_id'])->orderBy('harvest_date')->orderBy('id')->value('id'),
            'recipient_category_id' => fn () => RecipientCategory::query()->inRandomOrder()->value('id'),
            'quantity' => fake()->randomFloat(3, 0.5, 10),
            'household_count' => fake()->numberBetween(1, 10),
            'person_count' => fake()->numberBetween(1, 30),
        ];
    }
}
