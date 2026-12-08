<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\District;
use App\Models\FarmerGroup;
use App\Models\User;
use App\Models\Village;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** php artisan buruansae:impor-petugas */
class ImportStaffTest extends TestCase
{
    use RefreshDatabase;

    private string $csv;

    private array $groups;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $andir = District::factory()->create(['name' => 'ANDIR']);
        $maleber = Village::factory()->for($andir)->create(['name' => 'MALEBER']);
        $campaka = Village::factory()->for($andir)->create(['name' => 'CAMPAKA']);
        $sukajadi = District::factory()->create(['name' => 'SUKAJADI']);
        $sukawarna = Village::factory()->for($sukajadi)->create(['name' => 'SUKAWARNA']);

        $this->groups = [
            'rumasa' => FarmerGroup::factory()->for($maleber)->create(['name' => 'Rumasa Berseka', 'rw' => 7]),
            'saung' => FarmerGroup::factory()->for($maleber)->create(['name' => 'Saung Tani', 'rw' => 3]),
            'kwt' => FarmerGroup::factory()->for($campaka)->create(['name' => 'KWT Campaka', 'rw' => 1]),
            'anggrek' => FarmerGroup::factory()->for($campaka)->create(['name' => 'Anggrek Ungu', 'rw' => 5]),
            'kebun' => FarmerGroup::factory()->for($sukawarna)->create(['name' => 'Kebun Kita', 'rw' => 3]),
            'masagi' => FarmerGroup::factory()->for($sukawarna)->create(['name' => 'Masagi Jaya', 'rw' => 4]),
        ];

        $this->csv = tempnam(sys_get_temp_dir(), 'petugas').'.csv';
        file_put_contents($this->csv, "\xEF\xBB\xBF".implode("\n", [
            'wilayah,nama,kecamatan,kelurahan,rw,kelompok',
            'Bojonegara,"Ahmad Wahyudin, SP., M.I.L",Sukajadi,Sukawarna,RW 03,Kebun Kita',
            'Bojonegara,"Ahmad Wahyudin, SP., M.I.L",Sukajadi,Sukawarna,RW 04,Rooftop Garden',   // nama beda, RW sama → cek manual
            'Bojonegara,"Dewi Widuri Sukahati, S. Pi",Andir,Maleber,RW 07,rumasa  berseka',       // beda huruf/spasi → cocok
            'Bojonegara,"Dewi Widuri Sukahati, S. Pi",Andir,Maleber ,RW 03,Saung Tani',
            'Bojonegara,"Dewi Widuri Sukahati, S. Pi",Andir,Campaka,RW 05,Anggrek',               // mirip di RW yang sama
            'Bojonegara,"Dewi Widuri Sukahati, S. Pi",Andir,Campaka,RW 01,KWT Campaka',
            'Bojonegara,"Dewi Widuri Sukahati, S. Pi",Andir,Kebon Jeruk,RW 05,Repeh Rapih',       // kelurahan tidak ada
            'Bojonegara,"Ahmad Wahyudin Saleh, S.P.",Sukajadi,Sukawarna,RW 03,Kebun Kita',        // username bentrok
            'Karees,Drh. Setiati Gita Pergiwa,Sukajadi,Sukawarna,RW 04,Masagi Jaya',             // gelar di depan
        ]));
    }

    protected function tearDown(): void
    {
        @unlink($this->csv);
        parent::tearDown();
    }

    public function test_dry_run_reports_matches_without_creating_accounts(): void
    {
        $this->artisan('buruansae:impor-petugas', ['file' => $this->csv, '--dry-run' => true])
            ->expectsOutputToContain('4 petugas (4 akun baru), 9 baris kelompok: 7 bisa ditugaskan, 2 perlu ditugaskan manual.')
            ->expectsOutputToContain('kelurahan tidak ditemukan')
            ->expectsOutputToContain('cek: nama beda, RW sama')
            ->expectsOutputToContain('Mode --dry-run')
            ->assertSuccessful();

        $this->assertSame(0, User::count());

        $report = Storage::disk('local')->get(collect(Storage::disk('local')->files())->first(fn ($f) => str_contains($f, 'laporan')));
        $this->assertStringContainsString('Masagi Jaya', $report, 'Saran kelompok di RW yang sama ikut di laporan.');
    }

    public function test_accounts_are_created_and_groups_assigned(): void
    {
        $this->artisan('buruansae:impor-petugas', ['file' => $this->csv])
            ->expectsConfirmation('Buat akun & tugaskan kelompok seperti di atas?', 'yes')
            ->expectsOutputToContain('Selesai: 4 akun baru, 0 akun lama diperbarui.')
            ->assertSuccessful();

        $dewi = User::firstWhere('name', 'Dewi Widuri Sukahati, S. Pi');
        $this->assertSame('dewiwiduri', $dewi->username);
        $this->assertSame(UserRole::Staff, $dewi->role);
        $this->assertTrue($dewi->must_change_password);
        $this->assertNull($dewi->email);
        $this->assertEqualsCanonicalizing(
            [$this->groups['rumasa']->id, $this->groups['saung']->id, $this->groups['anggrek']->id, $this->groups['kwt']->id],
            $dewi->farmerGroups()->pluck('farmer_groups.id')->all(),
        );

        $ahmad = User::firstWhere('name', 'Ahmad Wahyudin, SP., M.I.L');
        $this->assertSame('ahmadwahyudin', $ahmad->username);
        $this->assertSame([$this->groups['kebun']->id], $ahmad->farmerGroups()->pluck('farmer_groups.id')->all());
        $this->assertSame('ahmadwahyudin2', User::firstWhere('name', 'Ahmad Wahyudin Saleh, S.P.')->username);
        $this->assertSame('setiatigita', User::firstWhere('name', 'Drh. Setiati Gita Pergiwa')->username);

        // File kredensial berisi kata sandi sementara yang benar-benar bisa dipakai.
        $file = collect(Storage::disk('local')->files())->first(fn ($f) => str_starts_with($f, 'akun-petugas-'));
        $rows = array_map('str_getcsv', array_filter(explode("\n", ltrim(Storage::disk('local')->get($file), "\xEF\xBB\xBF"))));
        $this->assertSame(['nama', 'wilayah', 'username', 'kata_sandi_sementara', 'jumlah_kelompok'], $rows[0]);
        $dewiRow = collect($rows)->firstWhere(2, 'dewiwiduri');
        $this->assertMatchesRegularExpression('/^[a-z]{5}\d{4}$/', $dewiRow[3], 'Kata sandi sementara mudah diketik, mis. kebun4821.');
        $this->assertTrue(Hash::check($dewiRow[3], $dewi->password));
        $this->assertSame('4', $dewiRow[4]);
    }

    public function test_running_again_reuses_accounts_and_keeps_passwords(): void
    {
        $this->artisan('buruansae:impor-petugas', ['file' => $this->csv, '--force' => true])->assertSuccessful();
        $dewi = User::firstWhere('username', 'dewiwiduri');
        $hash = $dewi->password;
        $dewi->farmerGroups()->attach($this->groups['masagi']);   // ditugaskan manual oleh admin

        $this->artisan('buruansae:impor-petugas', ['file' => $this->csv, '--force' => true])
            ->expectsOutputToContain('Selesai: 0 akun baru, 4 akun lama diperbarui.')
            ->assertSuccessful();

        $this->assertSame(4, User::count());
        $this->assertSame($hash, $dewi->fresh()->password);
        $this->assertSame(5, $dewi->farmerGroups()->count(), 'Penugasan manual tidak dihapus.');
    }

    public function test_follow_up_csv_with_ids_duplicates_spelling_and_new_groups(): void
    {
        $buahbatu = District::factory()->create(['name' => 'BUAHBATU']);
        $cijaura = Village::factory()->for($buahbatu)->create(['name' => 'CIJAURA']);
        $ratu = FarmerGroup::factory()->for($cijaura)->create(['name' => 'Pokbun Ratu', 'rw' => 13]);
        $kencana = FarmerGroup::factory()->for($cijaura)->create(['name' => 'KWT Kencana Arum', 'rw' => 9]);
        // Tercatat dobel di dashboard (data lama).
        $teratai = FarmerGroup::factory()->count(2)->for($cijaura)->create(['name' => 'Teratai', 'rw' => 6]);
        // Nama sama di dua RW berbeda: jangan ditebak.
        FarmerGroup::factory()->for($cijaura)->create(['name' => 'Mawar', 'rw' => 1]);
        FarmerGroup::factory()->for($cijaura)->create(['name' => 'Mawar', 'rw' => 2]);

        file_put_contents($this->csv, implode("\n", [
            'wilayah,nama,kecamatan,kelurahan,rw,kelompok,id_kelompok',
            'Gedebage,Yongki Dendadipura,Buah Batu,Cijawura,RW 09,KWT Kencana Arum,',          // ejaan kelurahan beda
            'Gedebage,Yongki Dendadipura,Buah Batu,Cijawura,RW 06,Teratai,',                   // dobel → semua
            "Gedebage,Yongki Dendadipura,Buah Batu,Cijawura,RW 13,Ratu,{$ratu->id}",            // id eksplisit
            'Gedebage,Yongki Dendadipura,Buah Batu,Cijawura,RW 05,Kebun Baru,baru',            // belum terdaftar
            'Gedebage,Suhana,Buah Batu,Cijawura,RW 05,Kebun Baru,baru',                        // kelompok baru yang sama
            'Gedebage,Suhana,Buah Batu,Cijawura,RW 03,Mawar,',
            'Gedebage,Suhana,Buah Batu,Cijawura,RW 13,Ratu,99999',
        ]));

        $this->artisan('buruansae:impor-petugas', ['file' => $this->csv, '--dry-run' => true])
            ->expectsOutputToContain('3 bisa ditugaskan, 4 perlu ditugaskan manual')
            ->expectsOutputToContain('1 kelompok bertanda "baru" belum terdaftar di dashboard. Tambahkan --buat-kelompok')
            ->expectsOutputToContain('cek: nama sama di beberapa RW')
            ->expectsOutputToContain('id_kelompok tidak ada di dashboard')
            ->assertSuccessful();

        $this->artisan('buruansae:impor-petugas', ['file' => $this->csv, '--buat-kelompok' => true, '--force' => true])
            ->expectsOutputToContain('1 kelompok baru ditambahkan ke dashboard.')
            ->assertSuccessful();

        $new = FarmerGroup::firstWhere('name', 'Kebun Baru');
        $this->assertSame([$cijaura->id, 5, null], [$new->village_id, $new->rw, $new->is_active]);
        $this->assertEqualsCanonicalizing(
            [$kencana->id, ...$teratai->pluck('id'), $ratu->id, $new->id],
            User::firstWhere('name', 'Yongki Dendadipura')->farmerGroups()->pluck('farmer_groups.id')->all(),
        );
        $this->assertSame([$new->id], User::firstWhere('name', 'Suhana')->farmerGroups()->pluck('farmer_groups.id')->all());

        // Dijalankan lagi: kelompok baru tidak dibuat dua kali.
        $this->artisan('buruansae:impor-petugas', ['file' => $this->csv, '--buat-kelompok' => true, '--force' => true])->assertSuccessful();
        $this->assertSame(1, FarmerGroup::where('name', 'Kebun Baru')->count());
    }

    public function test_invalid_files_are_rejected(): void
    {
        $this->artisan('buruansae:impor-petugas', ['file' => '/tidak/ada.csv'])->assertFailed();

        file_put_contents($this->csv, "nama,kelompok\nBudi,Mawar\n");
        $this->artisan('buruansae:impor-petugas', ['file' => $this->csv])
            ->expectsOutputToContain('Kolom CSV harus')
            ->assertFailed();
    }
}
