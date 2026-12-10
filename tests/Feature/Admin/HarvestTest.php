<?php

namespace Tests\Feature\Admin;

use App\Enums\ActivityAction;
use App\Enums\HarvestOutcome;
use App\Enums\LossCause;
use App\Enums\SectorType;
use App\Models\ActivityLog;
use App\Models\Commodity;
use App\Models\Distribution;
use App\Models\FarmerGroup;
use App\Models\Harvest;
use App\Models\Production;
use App\Models\Sector;
use App\Models\User;
use App\Services\HomeStatistics;
use App\Services\ProductionRecorder;
use App\Services\SectorDashboard;
use App\Support\DashboardFilters;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Panen bertahap (cabai dipanen berkali-kali) dan pencatatan gagal panen. "Hari ini" = 15 Jun 2026. */
class HarvestTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private FarmerGroup $group;

    private Commodity $cabai;

    private Production $planting;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15 09:00:00');
        Storage::fake('public');
        $this->admin = User::factory()->admin()->create();
        $this->actingAs($this->admin);

        $this->group = FarmerGroup::factory()->create(['name' => 'Buruan SAE Cabai']);
        $this->cabai = Commodity::factory()->inSector('SAYUR')->create(['name' => 'CABAI RAWIT', 'growing_days' => 75, 'multi_harvest' => true]);
        $this->planting = Production::factory()->for($this->group)->for($this->cabai)
            ->pending('2026-05-20', 30, 40)->create(['start_date' => '2026-03-01']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function url(string $suffix = '', ?Production $production = null, string $sector = 'vegetable'): string
    {
        return "/admin/produksi/{$sector}/".($production ?? $this->planting)->id.'/panen'.$suffix;
    }

    private function harvestData(array $overrides = []): array
    {
        return [
            'harvest_date' => '2026-05-25',
            'harvest_completed' => '0',
            'photo' => UploadedFile::fake()->image('panen.jpg'),
            'distributions' => ['KP' => ['quantity' => '3'], 'DIJUAL' => ['quantity' => '5']],
            'selling_price' => '60000',
            ...$overrides,
        ];
    }

    public function test_a_planting_can_be_harvested_several_times(): void
    {
        $this->get($this->url('/catat'))->assertOk()
            ->assertSee('Catat data panen sayur-sayuran')
            // Komoditas yang dipanen berkali-kali: pilihan awalnya "masih akan dipanen lagi".
            ->assertSee('name="harvest_completed" value="0" checked', false);

        $this->post($this->url(), $this->harvestData())
            ->assertRedirect($this->url())
            ->assertSessionHas('success');

        $this->planting->refresh();
        $this->assertSame('ongoing', $this->planting->status());
        $this->assertSame(1, $this->planting->harvest_count);

        // Panen berikutnya tanpa foto baru.
        $this->get($this->url('/catat'))->assertOk()->assertSee('Catat data panen ke-2');
        $this->post($this->url(), $this->harvestData([
            'harvest_date' => '2026-06-08', 'photo' => null, 'selling_price' => '30000',
            'distributions' => ['STUNTING' => ['quantity' => '2.5', 'person_count' => '4'], 'DIJUAL' => ['quantity' => '2']],
        ]))->assertSessionHasNoErrors();

        $this->planting->refresh();
        $this->assertSame(2, $this->planting->harvest_count);
        $this->assertSame('2026-05-25', $this->planting->harvest_date->toDateString(), 'harvest_date = panen pertama');
        $this->assertSame('2026-06-08', $this->planting->last_harvest_date->toDateString());
        $this->assertEqualsWithDelta(12.5, (float) $this->planting->harvest_quantity, 0.001);
        $this->assertSame(90000, $this->planting->selling_price);
        $this->assertSame(HarvestOutcome::Normal, $this->planting->harvest_outcome);
        $this->assertSame(4, Distribution::count());
        $this->assertNotNull($this->planting->image, 'Foto panen pertama tetap dipakai.');

        $this->get('/admin/produksi/vegetable')->assertOk()
            ->assertViewHas('counts', fn ($counts) => $counts['ongoing'] === 1 && $counts['harvested'] === 0)
            ->assertSee('Masih dipanen')->assertSee('Catat panen ke-3');
        $this->get($this->url())->assertOk()
            ->assertSeeInOrder(['Ke-1', '25 Mei 2026', 'Ke-2', '8 Jun 2026'])
            ->assertSee('42% dari perkiraan');

        // Panen terakhir: tanaman selesai → kembali ke daftar data sektor.
        $this->post($this->url(), $this->harvestData(['harvest_date' => '2026-06-14', 'photo' => null, 'harvest_completed' => '1']))
            ->assertRedirect('/admin/produksi/vegetable?status=harvested');
        $this->planting->refresh();
        $this->assertSame('harvested', $this->planting->status());
        $this->assertSame(3, $this->planting->harvest_count);

        $this->assertSame(
            ['8 kg', 'Panen ke-2 · 4,5 kg', 'Panen ke-3 · 8 kg'],
            ActivityLog::where('action', ActivityAction::HarvestRecorded)->orderBy('id')->pluck('detail')->all(),
        );
    }

    public function test_planting_can_be_marked_finished_and_reopened(): void
    {
        $this->post($this->url(), $this->harvestData())->assertSessionHasNoErrors();

        $this->from($this->url())->put($this->url('/selesai'), ['completed' => '1'])->assertRedirect($this->url());
        $this->assertTrue($this->planting->fresh()->harvest_completed);
        $this->get($this->url())->assertSee('Buka lagi (masih dipanen)')->assertSee('Tambah panen lagi');

        $this->put($this->url('/selesai'), ['completed' => '0']);
        $this->assertFalse($this->planting->fresh()->harvest_completed);
        $this->assertSame(['Ditandai selesai', 'Dibuka lagi: masih dipanen'],
            ActivityLog::where('action', ActivityAction::HarvestUpdated)->orderBy('id')->pluck('detail')->all());
    }

    public function test_partial_crop_failure_needs_a_cause(): void
    {
        $this->post($this->url(), $this->harvestData(['outcome' => 'partial_loss']))
            ->assertSessionHasErrors(['loss_cause' => 'Pilih penyebab gagal panen.']);
        $this->post($this->url(), $this->harvestData(['outcome' => 'partial_loss', 'loss_cause' => 'other']))
            ->assertSessionHasErrors(['notes' => 'Jelaskan penyebabnya di keterangan.']);

        $this->post($this->url(), $this->harvestData([
            'outcome' => 'partial_loss', 'loss_cause' => 'pest', 'lost_quantity' => '12', 'notes' => 'Diserang lalat buah.',
        ]))->assertSessionHasNoErrors();

        $harvest = Harvest::sole();
        $this->assertSame(HarvestOutcome::PartialLoss, $harvest->outcome);
        $this->assertSame(LossCause::Pest, $harvest->loss_cause);
        $this->assertEqualsWithDelta(12, (float) $harvest->lost_quantity, 0.001);
        $this->assertEqualsWithDelta(8, (float) $harvest->quantity, 0.001, 'Hasil yang masih bisa dimanfaatkan tetap dicatat.');
        $this->assertSame(HarvestOutcome::PartialLoss, $this->planting->fresh()->harvest_outcome);
        $this->assertSame('8 kg · gagal sebagian (hama)', ActivityLog::where('action', ActivityAction::HarvestRecorded)->value('detail'));

        $this->get('/admin/produksi/vegetable?status=failed')->assertOk()
            ->assertViewHas('productions', fn ($p) => $p->total() === 1)
            ->assertSee('Ada gagal panen');
        $this->get($this->url())->assertSee('Gagal sebagian')->assertSee('Hama / hewan pengganggu')->assertSee('Diserang lalat buah.');
    }

    public function test_total_crop_failure_records_zero_harvest_without_distributions(): void
    {
        $lele = Commodity::factory()->inSector('IKAN')->create();
        $fish = Production::factory()->for($this->group)->for($lele)->pending('2026-06-01')->create(['start_date' => '2026-04-01']);

        // Gagal total: jumlah ekor & penyaluran tidak wajib; isian yang tersembunyi diabaikan.
        $this->post($this->url('', $fish, 'fish'), [
            'harvest_date' => '2026-06-05', 'harvest_completed' => '1', 'outcome' => 'total_loss', 'loss_cause' => 'flood',
            'lost_quantity' => '40', 'photo' => UploadedFile::fake()->image('kolam.jpg'),
            'distributions' => ['KP' => ['quantity' => '3']], 'selling_price' => '10000',
        ])->assertSessionHasNoErrors();

        $fish->refresh();
        $harvest = $fish->harvests()->sole();
        $this->assertEqualsWithDelta(0, (float) $harvest->quantity, 0.001);
        $this->assertNull($harvest->selling_price);
        $this->assertSame(0, Distribution::count());
        $this->assertSame(HarvestOutcome::TotalLoss, $fish->harvest_outcome);
        $this->assertSame('harvested', $fish->status());
        $this->assertSame('Gagal total (banjir)', ActivityLog::where('action', ActivityAction::HarvestRecorded)->value('detail'));
    }

    public function test_sectors_without_crop_failure_or_repeated_harvests_ignore_those_fields(): void
    {
        $olahan = Commodity::factory()->inSector('OLAHAN_HASIL')->create();
        $processed = Production::factory()->for($this->group)->for($olahan)->pending('2026-06-01')->create(['start_date' => '2026-06-01']);

        $this->get($this->url('/catat', $processed, 'processed-products'))->assertOk()
            ->assertDontSee('name="outcome"', false)->assertDontSee('name="harvest_completed"', false);
        $this->post($this->url('', $processed, 'processed-products'), [
            'harvest_date' => '2026-06-05', 'harvest_completed' => '0', 'outcome' => 'total_loss',
            'photo' => UploadedFile::fake()->image('a.jpg'), 'distributions' => ['KP' => ['quantity' => '2']],
        ])->assertSessionHasNoErrors();

        $processed->refresh();
        $this->assertTrue($processed->harvest_completed, 'Olahan hasil dicatat sekali per produksi.');
        $this->assertSame(HarvestOutcome::Normal, $processed->harvest_outcome);
        $this->put($this->url('/selesai', $processed, 'processed-products'), ['completed' => '0'])->assertNotFound();
    }

    public function test_deleting_a_harvest_recalculates_the_planting(): void
    {
        $this->post($this->url(), $this->harvestData())->assertSessionHasNoErrors();
        $this->post($this->url(), $this->harvestData(['harvest_date' => '2026-06-08', 'photo' => UploadedFile::fake()->image('dua.jpg')]))->assertSessionHasNoErrors();
        [$first, $second] = $this->planting->harvests()->chronological()->get()->all();
        Storage::disk('public')->assertExists(Production::IMAGE_DIRECTORY.'/'.$second->image);

        $this->delete($this->url('/'.$second->id))->assertRedirect($this->url());
        $this->planting->refresh();
        $this->assertSame(1, $this->planting->harvest_count);
        $this->assertSame($first->image, $this->planting->image);
        Storage::disk('public')->assertMissing(Production::IMAGE_DIRECTORY.'/'.$second->image);
        $this->assertSame('Panen ke-2 · 8 kg', ActivityLog::where('action', ActivityAction::HarvestDeleted)->value('detail'));

        // Tanpa catatan panen tersisa → kembali "belum panen".
        $this->delete($this->url('/'.$first->id));
        $this->planting->refresh();
        $this->assertNull($this->planting->harvest_date);
        $this->assertNull($this->planting->harvest_quantity);
        $this->assertFalse($this->planting->harvest_completed);
        $this->assertSame('late', $this->planting->status());
        Storage::disk('public')->assertMissing(Production::IMAGE_DIRECTORY.'/'.$first->image);
    }

    public function test_harvest_of_another_planting_returns_404(): void
    {
        $other = Production::factory()->for($this->group)->for($this->cabai)->create();
        $foreign = $other->harvests()->sole();

        $this->get($this->url("/{$foreign->id}/ubah"))->assertNotFound();
        $this->delete($this->url("/{$foreign->id}"))->assertNotFound();
        $this->assertModelExists($foreign);
    }

    public function test_staff_edit_harvests_of_their_groups_but_delete_only_their_own(): void
    {
        $staff = User::factory()->create();
        $staff->farmerGroups()->attach($this->group);
        $byAdmin = Harvest::factory()->for($this->planting)->create(['created_by' => $this->admin->id]);
        $byStaff = Harvest::factory()->for($this->planting)->create(['created_by' => $staff->id]);

        $this->actingAs($staff);
        $this->get($this->url("/{$byAdmin->id}/ubah"))->assertOk();
        $this->delete($this->url("/{$byAdmin->id}"))->assertForbidden();
        $this->delete($this->url("/{$byStaff->id}"))->assertRedirect();
        $this->assertModelExists($byAdmin);
        $this->assertModelMissing($byStaff);

        $stranger = User::factory()->create();
        $this->actingAs($stranger);
        $this->get($this->url())->assertForbidden();
        $this->get($this->url("/{$byAdmin->id}/ubah"))->assertForbidden();
        $this->put($this->url("/{$byAdmin->id}"), $this->harvestData())->assertForbidden();
        $this->put($this->url('/selesai'), ['completed' => '1'])->assertForbidden();
    }

    public function test_statistics_count_each_harvest_in_its_own_month(): void
    {
        $recorder = app(ProductionRecorder::class);
        $may = Harvest::factory()->for($this->planting)->create(['harvest_date' => '2026-05-25', 'quantity' => 8]);
        Harvest::factory()->for($this->planting)->partialLoss(LossCause::Pest, 3)->create(['harvest_date' => '2026-06-08', 'quantity' => 4.5]);
        Harvest::factory()->for($this->planting)->totalLoss()->create(['harvest_date' => '2026-06-12']);
        $recorder->refreshSummary($this->planting);
        Distribution::factory()->for($this->planting)->create(['harvest_id' => $may->id, 'recipient_category_id' => 1, 'quantity' => 8, 'person_count' => 6]);

        $dashboard = fn (array $filters = []) => new SectorDashboard(
            SectorType::Vegetable, Sector::query()->where('code', 'SAYUR')->firstOrFail(), DashboardFilters::fromArray($filters),
        );

        $all = $dashboard()->summary();
        $this->assertEqualsWithDelta(12.5, $all['harvest']['quantity'], 0.001);
        $this->assertSame(1, $all['harvest']['cycles']);
        $this->assertSame(3, $all['harvest']['harvests']);
        $this->assertSame(['harvests' => 2, 'total' => 1, 'lost' => 3.0], $all['losses']);

        $june = $dashboard(['start_date' => '2026-06-01', 'end_date' => '2026-06-30']);
        $this->assertEqualsWithDelta(4.5, $june->summary()['harvest']['quantity'], 0.001);
        $this->assertSame([], $june->distributionSummary()->all(), 'Penyaluran Mei tidak ikut periode Juni.');
        $this->assertEqualsWithDelta(8, $dashboard(['end_date' => '2026-05-31'])->distributionSummary()->sum('quantity'), 0.001);

        $monthly = collect(app(HomeStatistics::class)->get()['monthly_harvest'])->pluck('total', 'month');
        $this->assertSame(8.0, $monthly['2026-05']);
        $this->assertSame(4.5, $monthly['2026-06']);

        $this->get('/vegetable')->assertOk()->assertSee('Termasuk 2 catatan gagal panen (1 gagal total)');
        $village = $this->group->village_id;
        $this->get("/vegetable/kelurahan/{$village}/panen?start_date=2026-06-01", ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertSee('2× panen')->assertSee('2× gagal panen (hama, banjir)');
    }

    public function test_commodity_form_saves_the_multi_harvest_flag_and_estimate(): void
    {
        $sector = Sector::query()->where('code', 'SAYUR')->value('id');
        $this->get('/admin/komoditas/tambah')->assertOk()->assertSee('Lama masa panen');
        $this->post('/admin/komoditas', [
            'sector_id' => $sector, 'name' => 'Tomat', 'growing_days' => 70, 'multi_harvest' => '1', 'estimated_harvest_count' => '8', 'harvest_period_days' => '45',
        ])->assertSessionHasNoErrors();
        $tomat = Commodity::where('name', 'TOMAT')->sole();
        $this->assertTrue($tomat->multi_harvest);
        $this->assertSame([8, 45], [$tomat->estimated_harvest_count, $tomat->harvest_period_days]);
        $this->get('/admin/komoditas')->assertSee('Dipanen berkali-kali · ± 8× · ± 45 hari');

        // Tanpa tanda dipanen berkali-kali, perkiraan diabaikan.
        $this->post('/admin/komoditas', [
            'sector_id' => $sector, 'name' => 'Kangkung', 'growing_days' => 25, 'estimated_harvest_count' => '5', 'harvest_period_days' => '20',
        ])->assertSessionHasNoErrors();
        $kangkung = Commodity::where('name', 'KANGKUNG')->sole();
        $this->assertFalse($kangkung->multi_harvest);
        $this->assertSame([null, null], [$kangkung->estimated_harvest_count, $kangkung->harvest_period_days]);

        $this->post('/admin/komoditas', [
            'sector_id' => $sector, 'name' => 'Terong', 'growing_days' => 60, 'multi_harvest' => '1', 'estimated_harvest_count' => '1', 'harvest_period_days' => '0',
        ])->assertSessionHasErrors(['estimated_harvest_count', 'harvest_period_days']);
    }

    private function plantingData(Commodity $commodity, array $overrides = []): array
    {
        return [
            'farmer_group_id' => $this->group->id,
            'commodity_id' => $commodity->id,
            'planting_category' => 'seed',
            'start_date' => '2026-06-01',
            'initial_quantity' => '40',
            'estimated_harvest_quantity' => '12',
            'estimated_harvest_date' => '2026-07-01',
            ...$overrides,
        ];
    }

    public function test_harvest_type_follows_the_commodity_automatically(): void
    {
        $this->cabai->update(['estimated_harvest_count' => 10]);
        $kangkung = Commodity::factory()->inSector('SAYUR')->create(['name' => 'KANGKUNG', 'multi_harvest' => false]);

        $this->get('/admin/produksi/vegetable/tambah')->assertOk()
            ->assertDontSee('name="multi_harvest"', false)
            ->assertSee('Perkiraan berapa kali panen')->assertSee('menu Komoditas');

        $create = function (Commodity $commodity, array $overrides = []): Production {
            $this->post('/admin/produksi/vegetable', $this->plantingData($commodity, $overrides))->assertSessionHasNoErrors();

            return Production::query()->latest('id')->firstOrFail();
        };

        // Cabai: beberapa kali panen, perkiraan dari komoditas atau isian sendiri.
        $this->assertSame([true, 10], [$create($this->cabai)->multi_harvest, $create($this->cabai)->estimated_harvest_count]);
        $this->assertSame(6, $create($this->cabai, ['estimated_harvest_count' => '6'])->estimated_harvest_count);
        $this->assertNull($create($this->cabai, ['estimated_harvest_count' => ''])->estimated_harvest_count);

        // Kangkung: sekali panen, pilihan dari form diabaikan.
        $single = $create($kangkung, ['multi_harvest' => '1', 'estimated_harvest_count' => '5']);
        $this->assertFalse($single->multi_harvest);
        $this->assertNull($single->estimated_harvest_count);

        $this->post('/admin/produksi/vegetable', $this->plantingData($this->cabai, ['estimated_harvest_count' => '1']))
            ->assertSessionHasErrors('estimated_harvest_count');

        // Olahan hasil selalu sekali produksi.
        $olahan = Commodity::factory()->inSector('OLAHAN_HASIL')->create(['multi_harvest' => true]);
        $this->post('/admin/produksi/processed-products', [
            'farmer_group_id' => $this->group->id, 'commodity_id' => $olahan->id, 'start_date' => '2026-06-01',
            'base_ingredient' => 'Singkong', 'brand' => 'Renyah',
        ])->assertSessionHasNoErrors();
        $this->assertFalse(Production::query()->where('commodity_id', $olahan->id)->sole()->multi_harvest);
    }

    public function test_a_single_harvest_planting_closes_after_its_harvest(): void
    {
        $this->planting->update(['multi_harvest' => false]);

        $this->post($this->url(), $this->harvestData(['harvest_completed' => '0']))->assertSessionHasNoErrors()
            ->assertRedirect('/admin/produksi/vegetable?status=harvested');
        $this->planting->refresh();
        $this->assertTrue($this->planting->harvest_completed, 'Sekali panen: panen pertama menutup siklus.');
        $this->assertSame('harvested', $this->planting->status());

        $this->get($this->url())->assertOk()->assertSee('Sekali panen')
            ->assertDontSee('Tambah panen lagi')->assertDontSee('Buka lagi');
        $this->get($this->url('/catat'))->assertRedirect($this->url())->assertSessionHas('warning');
        $this->post($this->url(), $this->harvestData(['harvest_date' => '2026-06-01']))->assertRedirect($this->url());
        $this->put($this->url('/selesai'), ['completed' => '0'])->assertNotFound();
        $this->assertSame(1, $this->planting->harvests()->count());
    }

    public function test_changing_the_commodity_updates_plantings_not_yet_harvested(): void
    {
        $kangkung = Commodity::factory()->inSector('SAYUR')->create(['name' => 'KANGKUNG', 'multi_harvest' => false]);
        $pendingCabai = Production::factory()->for($this->group)->for($this->cabai)->pending('2026-07-01')->create();
        $pendingKangkung = Production::factory()->for($this->group)->for($kangkung)->pending('2026-07-01')->create();
        $this->post($this->url(), $this->harvestData())->assertSessionHasNoErrors(); // cabai ini sudah panen ke-1

        $commodity = fn (Commodity $c, array $data) => $this->put("/admin/komoditas/{$c->id}", [
            'sector_id' => $c->sector_id, 'name' => $c->name, 'growing_days' => 60, ...$data,
        ])->assertSessionHasNoErrors();

        // Cabai tidak lagi dipanen berkali-kali: yang belum dipanen ikut, yang sudah dipanen tetap.
        $commodity($this->cabai, []);
        $this->assertFalse($pendingCabai->refresh()->multi_harvest);
        $this->planting->refresh();
        $this->assertTrue($this->planting->multi_harvest);
        $this->assertFalse($this->planting->harvest_completed);

        // Kangkung menjadi dipanen berkali-kali dengan perkiraan 4×.
        $commodity($kangkung, ['multi_harvest' => '1', 'estimated_harvest_count' => '4']);
        $pendingKangkung->refresh();
        $this->assertTrue($pendingKangkung->multi_harvest);
        $this->assertSame(4, $pendingKangkung->estimated_harvest_count);

        // Mengganti komoditas data tanam yang belum dipanen ikut komoditas barunya.
        $this->put("/admin/produksi/vegetable/{$pendingKangkung->id}", $this->plantingData($this->cabai->refresh()))->assertSessionHasNoErrors();
        $this->assertFalse($pendingKangkung->refresh()->multi_harvest);

        $this->get("/admin/produksi/vegetable/{$this->planting->id}/ubah")->assertOk()->assertSee('Sudah 1× panen, jadi jenis panennya tetap.');
    }

    public function test_estimated_harvest_count_guides_the_harvest_form(): void
    {
        $this->planting->update(['estimated_harvest_count' => 2]);
        $this->post($this->url(), $this->harvestData())->assertSessionHasNoErrors();

        $this->get('/admin/produksi/vegetable?status=ongoing')->assertSee('1 dari ±2× panen');
        $this->get($this->url())->assertSee('(perkiraan ± 2×)');
        $this->get($this->url('/catat'))->assertOk()
            ->assertSee('Ini panen ke-2 dari perkiraan ± 2× panen.')
            ->assertSee('Sesuai perkiraan, ini panen terakhir');

        // Tanaman ternyata masih berbuah: tetap bisa dilanjutkan.
        $this->post($this->url(), $this->harvestData(['harvest_date' => '2026-06-01']))->assertSessionHasNoErrors();
        $this->assertFalse($this->planting->refresh()->harvest_completed);
        $this->get($this->url())->assertSee('Sudah mencapai perkiraan ± 2× panen.');
        $this->get($this->url('/catat'))->assertSee('Ini panen ke-3 dari perkiraan ± 2× panen.');
    }

    public function test_harvest_end_date_follows_the_harvest_period_of_the_commodity(): void
    {
        $this->cabai->update(['estimated_harvest_count' => 12, 'harvest_period_days' => 90]);
        $kangkung = Commodity::factory()->inSector('SAYUR')->create(['name' => 'KANGKUNG', 'multi_harvest' => false]);

        $this->get('/admin/produksi/vegetable/tambah')->assertOk()
            ->assertSee('Perkiraan akhir panen')->assertSee('Perkiraan panen pertama');

        $create = function (Commodity $commodity, array $overrides = []): Production {
            $this->post('/admin/produksi/vegetable', $this->plantingData($commodity, $overrides))->assertSessionHasNoErrors();

            return Production::query()->latest('id')->firstOrFail();
        };

        // Akhir panen = panen pertama + 90 hari; tanggal panen pertama kosong → tanggal tanam + 75 hari dulu.
        $this->assertSame('2026-09-29', $create($this->cabai)->estimated_harvest_end_date->toDateString());
        $this->assertSame('2026-11-13', $create($this->cabai, ['estimated_harvest_date' => ''])->estimated_harvest_end_date->toDateString());
        $this->assertSame('2026-08-15', $create($this->cabai, ['estimated_harvest_end_date' => '2026-08-15'])->estimated_harvest_end_date->toDateString());
        $this->assertNull($create($kangkung, ['estimated_harvest_end_date' => '2026-08-15'])->estimated_harvest_end_date, 'Sekali panen tidak punya akhir panen.');

        $this->post('/admin/produksi/vegetable', $this->plantingData($this->cabai, ['estimated_harvest_end_date' => '2026-06-20']))
            ->assertSessionHasErrors('estimated_harvest_end_date');

        // Masa panen komoditas diubah: data tanam berjalan yang belum punya akhir panen ikut terisi.
        $this->assertNull($this->planting->estimated_harvest_end_date);
        $this->put("/admin/komoditas/{$this->cabai->id}", [
            'sector_id' => $this->cabai->sector_id, 'name' => $this->cabai->name, 'growing_days' => 75, 'multi_harvest' => '1', 'estimated_harvest_count' => '12', 'harvest_period_days' => '20',
        ])->assertSessionHasNoErrors();
        $this->assertSame('2026-06-09', $this->planting->refresh()->estimated_harvest_end_date->toDateString());
        $this->assertSame(12, $this->planting->estimated_harvest_count);
    }

    public function test_a_passed_harvest_end_date_suggests_finishing_the_planting(): void
    {
        $this->planting->update(['estimated_harvest_end_date' => '2026-06-10']);
        $this->post($this->url(), $this->harvestData())->assertSessionHasNoErrors();
        $this->assertFalse($this->planting->refresh()->harvest_completed);

        $this->get('/admin/produksi/vegetable?status=ongoing')->assertSee('perkiraan akhir 10 Jun 2026');
        $this->get($this->url())->assertSee('Perkiraan akhir panen (10 Jun 2026) sudah lewat.')
            ->assertSee('Perkiraan panen pertama');
        $this->get($this->url('/catat'))->assertOk()
            ->assertSee('Perkiraan akhir panen: 10 Jun 2026.')
            ->assertSee('Sesuai perkiraan, ini panen terakhir')
            ->assertSee('name="harvest_completed" value="1" checked', false);

        // Akhir panen masih jauh: pilihan bawaan tetap "masih akan dipanen lagi".
        $this->planting->update(['estimated_harvest_end_date' => '2026-08-01']);
        $this->get($this->url('/catat'))->assertOk()
            ->assertSee('Perkiraan akhir panen: 1 Agt 2026.')
            ->assertDontSee('Sesuai perkiraan, ini panen terakhir')
            ->assertSee('name="harvest_completed" value="0" checked', false);
        $this->get($this->url())->assertSee('Perkiraan akhir panen 1 Agt 2026');
    }

    public function test_late_plantings_offer_a_shortcut_to_record_a_crop_failure(): void
    {
        $failureUrl = $this->url('/catat?outcome=total_loss');

        $this->get('/admin/produksi/vegetable?status=late')->assertOk()
            ->assertSee(e($failureUrl), false)->assertSee('Gagal panen');

        $this->get($failureUrl)->assertOk()
            ->assertSee('harvestForm(', false)->assertSee("'total_loss')", false)
            ->assertSee('Keterangan gagal panen');
        $this->get($this->url('/catat?outcome=bukan'))->assertOk()->assertSee("'normal')", false);

        $this->post($this->url(), $this->harvestData([
            'outcome' => 'total_loss', 'loss_cause' => 'disease', 'notes' => 'Layu semua sejak minggu ke-5.', 'distributions' => [],
        ]))->assertSessionHasNoErrors();
        $harvest = $this->planting->harvests()->sole();
        $this->assertSame('Layu semua sejak minggu ke-5.', $harvest->notes);
        $this->get($this->url())->assertSee('Layu semua sejak minggu ke-5.');
    }
}
