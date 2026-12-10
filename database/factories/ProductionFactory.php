<?php

namespace Database\Factories;

use App\Models\Commodity;
use App\Models\FarmerGroup;
use App\Models\Production;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * Default: siklus yang sudah dipanen.
 *
 * @extends Factory<Production>
 */
class ProductionFactory extends Factory
{
    public function definition(): array
    {
        $start = Carbon::today()->subDays(fake()->numberBetween(40, 160));
        $harvest = $start->copy()->addDays(fake()->numberBetween(25, 35));

        return [
            'farmer_group_id' => FarmerGroup::factory(),
            'commodity_id' => Commodity::factory(),
            'start_date' => $start,
            'initial_quantity' => fake()->numberBetween(10, 200),
            'estimated_harvest_date' => $harvest,
            'estimated_harvest_quantity' => fake()->randomFloat(3, 2, 50),
            'harvest_date' => $harvest,
            'harvest_quantity' => fake()->randomFloat(3, 2, 50),
            'harvest_count' => 1,
            'last_harvest_date' => $harvest,
            'harvest_completed' => true,
            'harvest_outcome' => 'normal',
            // Mengikuti tanda "Dipanen berkali-kali" komoditasnya, seperti form data tanam.
            'multi_harvest' => fn (array $attributes) => (bool) Commodity::query()->whereKey($attributes['commodity_id'])->value('multi_harvest'),
            'selling_price' => fake()->numberBetween(5, 30) * 1000,
        ];
    }

    /** Siklus yang sudah dipanen juga punya baris harvests (panen ke-1), seperti hasil migrasi. */
    public function configure(): static
    {
        return $this->afterCreating(function (Production $production) {
            if ($production->harvest_date === null || $production->harvests()->exists()) {
                return;
            }

            $production->harvests()->create([
                'harvest_date' => $production->harvest_date,
                'quantity' => $production->harvest_quantity,
                'head_count' => $production->harvest_head_count,
                'selling_price' => $production->selling_price,
                'image' => $production->image,
            ]);
        });
    }

    public function harvestedOn(string $date, float $quantity): static
    {
        return $this->state(fn () => ['harvest_date' => $date, 'harvest_quantity' => $quantity, 'last_harvest_date' => $date]);
    }

    /** Belum dipanen dengan perkiraan panen pada tanggal tertentu. */
    public function pending(string $estimatedDate, float $estimatedQuantity = 10, float $initialQuantity = 50): static
    {
        return $this->state(fn () => [
            'start_date' => Carbon::parse($estimatedDate)->subDays(30),
            'initial_quantity' => $initialQuantity,
            'estimated_harvest_date' => $estimatedDate,
            'estimated_harvest_quantity' => $estimatedQuantity,
            'harvest_date' => null,
            'harvest_quantity' => null,
            'harvest_count' => 0,
            'last_harvest_date' => null,
            'harvest_completed' => false,
            'harvest_outcome' => null,
            'selling_price' => null,
        ]);
    }
}
