<?php

namespace Tests\Feature;

use App\Enums\ActivityAction;
use App\Enums\SectorType;
use App\Models\ActivityLog;
use App\Models\Commodity;
use App\Models\FarmerGroup;
use App\Models\Production;
use App\Models\User;
use App\Models\Village;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** php artisan buruansae:gabung-kelompok-dobel & pencegahan kelompok dobel. */
class MergeDuplicateGroupsTest extends TestCase
{
    use RefreshDatabase;

    public function test_copies_are_merged_into_the_group_with_the_most_data(): void
    {
        $village = Village::factory()->create(['name' => 'PASIRKALIKI']);
        $hany = User::factory()->create(['name' => 'Hany Suningsih']);
        $budi = User::factory()->create(['name' => 'Budi']);
        $commodity = Commodity::factory()->inSector('SAYUR')->create();

        $a = FarmerGroup::factory()->for($village)->create(['name' => 'My Green', 'rw' => 8, 'leader_name' => null, 'phone' => '0812']);
        $b = FarmerGroup::factory()->for($village)->create(['name' => 'My Green', 'rw' => 8, 'leader_name' => 'Ibu Euis', 'phone' => null]);
        $c = FarmerGroup::factory()->for($village)->create(['name' => 'MY GREEN', 'rw' => null]);
        Production::factory()->count(1)->for($a)->for($commodity)->create();
        Production::factory()->count(2)->for($b)->for($commodity)->create();   // paling banyak data → dipertahankan
        $hany->farmerGroups()->attach([$a->id, $b->id, $c->id]);
        $budi->farmerGroups()->attach($c);
        ActivityLog::forceCreate(['user_id' => $hany->id, 'action' => ActivityAction::PlantingCreated, 'sector' => SectorType::Vegetable, 'farmer_group_id' => $a->id]);

        // Nama sama di RW berbeda: hanya dilaporkan.
        $arjuna4 = FarmerGroup::factory()->for($village)->create(['name' => 'Arjuna 45', 'rw' => 4]);
        $arjuna2 = FarmerGroup::factory()->for($village)->create(['name' => 'Arjuna 45', 'rw' => 2]);

        $this->artisan('buruansae:gabung-kelompok-dobel', ['--dry-run' => true])
            ->expectsOutputToContain('1 kelompok tercatat dobel: 2 salinan akan digabungkan.')
            ->expectsOutputToContain('Nama sama tetapi RW berbeda')
            ->assertSuccessful();
        $this->assertSame(5, FarmerGroup::count());

        $this->artisan('buruansae:gabung-kelompok-dobel', ['--force' => true])
            ->expectsOutputToContain('Selesai: 2 salinan digabungkan ke 1 kelompok.')
            ->assertSuccessful();

        $b->refresh();
        $this->assertSame(3, $b->productions()->count(), 'Semua data produksi pindah ke kelompok yang dipertahankan.');
        $this->assertSame(['Ibu Euis', '0812'], [$b->leader_name, $b->phone], 'Isian kosong dilengkapi dari salinan.');
        $this->assertEqualsCanonicalizing([$hany->id, $budi->id], $b->staff()->pluck('users.id')->all());
        $this->assertSame([$b->id], $hany->farmerGroups()->pluck('farmer_groups.id')->all(), 'Petugas tidak lagi melihat kelompok dobel.');
        $this->assertSame($b->id, ActivityLog::sole()->farmer_group_id);
        $this->assertSoftDeleted($a);
        $this->assertSoftDeleted($c);
        $this->assertNotSoftDeleted($arjuna4);
        $this->assertNotSoftDeleted($arjuna2);

        $this->artisan('buruansae:gabung-kelompok-dobel', ['--force' => true])
            ->doesntExpectOutputToContain('akan digabungkan')
            ->assertSuccessful();
    }

    public function test_chosen_groups_can_be_merged_after_checking(): void
    {
        $village = Village::factory()->create();
        $keep = FarmerGroup::factory()->for($village)->create(['name' => 'Arjuna 45', 'rw' => 4]);
        $copy = FarmerGroup::factory()->for($village)->create(['name' => 'Arjuna 45', 'rw' => 2]);
        $elsewhere = FarmerGroup::factory()->create(['name' => 'Arjuna 45']);
        Production::factory()->for($copy)->for(Commodity::factory()->inSector('SAYUR'))->create();

        $this->artisan('buruansae:gabung-kelompok-dobel', ['--gabung' => ["{$keep->id},{$elsewhere->id}"], '--force' => true])
            ->expectsOutputToContain('harus di kelurahan yang sama')
            ->assertFailed();
        $this->artisan('buruansae:gabung-kelompok-dobel', ['--gabung' => ["{$keep->id}"], '--force' => true])->assertFailed();

        $this->artisan('buruansae:gabung-kelompok-dobel', ['--gabung' => ["{$keep->id},{$copy->id}"], '--force' => true])
            ->expectsOutputToContain('Selesai: 1 salinan digabungkan ke 1 kelompok.')
            ->assertSuccessful();

        $this->assertSame(1, $keep->productions()->count());
        $this->assertSame(4, $keep->fresh()->rw, 'RW kelompok yang dipertahankan tidak berubah.');
        $this->assertSoftDeleted($copy);
        $this->assertNotSoftDeleted($elsewhere);
    }

    public function test_group_form_rejects_a_duplicate_in_the_same_village(): void
    {
        $village = Village::factory()->create();
        $existing = FarmerGroup::factory()->for($village)->create(['name' => 'My Green', 'rw' => 8]);
        $this->actingAs(User::factory()->admin()->create());

        $this->post('/admin/kelompok', ['name' => 'MY  green', 'village_id' => $village->id, 'rw' => 8])
            ->assertSessionHasErrors(['name' => 'Kelompok "My Green" RW 8 sudah terdaftar di kelurahan ini.']);
        $this->post('/admin/kelompok', ['name' => 'My Green', 'village_id' => $village->id])
            ->assertSessionHasErrors('name');

        // RW lain atau kelurahan lain boleh; mengubah kelompok itu sendiri juga boleh.
        $this->post('/admin/kelompok', ['name' => 'My Green', 'village_id' => $village->id, 'rw' => 9])->assertSessionHasNoErrors();
        $this->post('/admin/kelompok', ['name' => 'My Green', 'village_id' => Village::factory()->create()->id, 'rw' => 8])->assertSessionHasNoErrors();
        $this->put("/admin/kelompok/{$existing->id}", ['name' => 'My Green', 'village_id' => $village->id, 'rw' => 8, 'phone' => '0812'])->assertSessionHasNoErrors();
    }
}
