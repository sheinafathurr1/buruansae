<?php

namespace Tests\Feature;

use App\Models\Commodity;
use App\Models\Production;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Migrasi angka bawaan buah: berapa kali panen & masa panen per jenis buah. */
class FruitHarvestDefaultsTest extends TestCase
{
    use RefreshDatabase;

    private function runMigration(): void
    {
        (require database_path('migrations/2026_12_13_000100_add_fruit_harvest_defaults.php'))->up();
    }

    private function fruit(string $name, array $attributes = []): Commodity
    {
        return Commodity::factory()->inSector('BUAH')->create(['name' => $name, 'multi_harvest' => true, ...$attributes]);
    }

    public function test_fruits_get_defaults_by_name_with_specific_names_first(): void
    {
        $kristal = $this->fruit('JAMBU KRISTAL');
        $air = $this->fruit('JAMBU AIR MADU');
        $jambu = $this->fruit('JAMBU BOL');
        $lemon = $this->fruit('JERUK LEMON');
        $siam = $this->fruit('JERUK SIAM');
        $pepaya = $this->fruit('PEPAYA CALIFORNIA');
        $naga = $this->fruit('BUAH NAGA MERAH');
        $setByAdmin = $this->fruit('MELON', ['estimated_harvest_count' => 2, 'harvest_period_days' => null]);
        $unknown = $this->fruit('NANGKA');
        $single = $this->fruit('SEMANGKA', ['multi_harvest' => false]);
        $vegetable = Commodity::factory()->inSector('SAYUR')->create(['name' => 'MANGGA MUDA', 'multi_harvest' => true]);

        $this->runMigration();

        $defaults = fn (Commodity $c) => [$c->refresh()->estimated_harvest_count, $c->harvest_period_days];
        $this->assertSame([6, 45], $defaults($kristal));
        $this->assertSame([4, 30], $defaults($air));
        $this->assertSame([6, 45], $defaults($jambu));
        $this->assertSame([6, 90], $defaults($lemon));
        $this->assertSame([6, 90], $defaults($siam));
        $this->assertSame([96, 730], $defaults($pepaya));
        $this->assertSame([12, 180], $defaults($naga));
        $this->assertSame([2, 14], $defaults($setByAdmin), 'Isian admin tidak ditimpa; yang kosong diisi.');
        $this->assertSame([null, null], $defaults($unknown));
        $this->assertSame([null, null], $defaults($single), 'Buah yang tidak ditandai dipanen berkali-kali dilewati.');
        $this->assertSame([null, null], $defaults($vegetable), 'Hanya sektor Buah.');
    }

    public function test_open_fruit_plantings_get_count_and_end_date(): void
    {
        $mangga = $this->fruit('MANGGA HARUM MANIS');
        $open = Production::factory()->for($mangga)->pending('2026-09-01')->create();
        $custom = Production::factory()->for($mangga)->pending('2026-09-01')
            ->create(['estimated_harvest_count' => 3, 'estimated_harvest_end_date' => '2026-12-31']);
        $done = Production::factory()->for($mangga)->pending('2026-09-01')->create(['harvest_completed' => true]);

        $this->runMigration();

        $open->refresh();
        $this->assertSame(5, $open->estimated_harvest_count);
        $this->assertSame('2026-10-31', $open->estimated_harvest_end_date->toDateString());

        $custom->refresh();
        $this->assertSame(3, $custom->estimated_harvest_count);
        $this->assertSame('2026-12-31', $custom->estimated_harvest_end_date->toDateString());

        $done->refresh();
        $this->assertNull($done->estimated_harvest_count);
        $this->assertNull($done->estimated_harvest_end_date);
    }
}
