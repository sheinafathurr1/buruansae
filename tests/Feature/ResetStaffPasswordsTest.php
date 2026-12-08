<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** php artisan buruansae:sandi-sementara */
class ResetStaffPasswordsTest extends TestCase
{
    use RefreshDatabase;

    private User $pending;

    private User $changed;

    private User $admin;

    private User $inactive;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->pending = User::factory()->mustChangePassword()->create(['name' => 'Dewi Widuri', 'username' => 'dewiwiduri', 'password' => 'dkKuujx577']);
        $this->changed = User::factory()->create(['username' => 'sudahganti', 'password' => 'SandiSendiri45']);
        $this->admin = User::factory()->admin()->mustChangePassword()->create(['password' => 'AdminSementara1']);
        $this->inactive = User::factory()->inactive()->mustChangePassword()->create(['password' => 'Nonaktif123']);
    }

    private function untouched(): void
    {
        $this->assertTrue(Hash::check('SandiSendiri45', $this->changed->fresh()->password), 'Kata sandi yang sudah diganti petugas tidak boleh disetel ulang.');
        $this->assertTrue(Hash::check('AdminSementara1', $this->admin->fresh()->password));
        $this->assertTrue(Hash::check('Nonaktif123', $this->inactive->fresh()->password));
    }

    public function test_easy_unique_passwords_for_staff_who_have_not_changed_theirs(): void
    {
        $this->artisan('buruansae:sandi-sementara', ['--force' => true])
            ->expectsOutputToContain('1 akun staf belum mengganti')
            ->expectsOutputToContain('Selesai: 1 akun disetel ulang.')
            ->assertSuccessful();

        $file = collect(Storage::disk('local')->files())->first(fn ($f) => str_starts_with($f, 'akun-petugas-sandi-'));
        $rows = array_map('str_getcsv', array_filter(explode("\n", ltrim(Storage::disk('local')->get($file), "\xEF\xBB\xBF"))));
        $this->assertSame(['nama', 'username', 'kata_sandi_sementara'], $rows[0]);
        [$name, $username, $password] = $rows[1];
        $this->assertSame(['Dewi Widuri', 'dewiwiduri'], [$name, $username]);
        $this->assertMatchesRegularExpression('/^[a-z]{5}\d{4}$/', $password);

        $this->pending->refresh();
        $this->assertTrue(Hash::check($password, $this->pending->password));
        $this->assertTrue($this->pending->must_change_password, 'Tetap wajib diganti saat pertama masuk.');
        $this->untouched();
    }

    public function test_one_shared_password_when_asked_explicitly(): void
    {
        // Tanpa --force, kata sandi bersama harus dikonfirmasi (bawaan: tidak).
        $this->artisan('buruansae:sandi-sementara', ['--sandi' => 'password'])
            ->expectsConfirmation('Lanjutkan?', 'no')
            ->assertFailed();
        $this->assertTrue(Hash::check('dkKuujx577', $this->pending->fresh()->password));

        $this->artisan('buruansae:sandi-sementara', ['--sandi' => 'password'])
            ->expectsOutputToContain('kata sandi yang SAMA')
            ->expectsConfirmation('Lanjutkan?', 'yes')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('password', $this->pending->fresh()->password));
        $this->assertTrue($this->pending->fresh()->must_change_password);
        $this->untouched();

        // Petugas masuk dengan kata sandi itu, lalu langsung diminta menggantinya.
        $this->post('/admin/masuk', ['login' => 'dewiwiduri', 'password' => 'password'])->assertRedirect('/admin');
        $this->get('/admin')->assertRedirect('/admin/profil');
    }

    public function test_too_short_or_nothing_to_reset(): void
    {
        $this->artisan('buruansae:sandi-sementara', ['--sandi' => '123', '--force' => true])->assertFailed();

        $this->pending->update(['must_change_password' => false]);
        $this->artisan('buruansae:sandi-sementara', ['--force' => true])
            ->expectsOutputToContain('Tidak ada akun staf yang masih memakai kata sandi sementara.')
            ->assertSuccessful();
    }
}
