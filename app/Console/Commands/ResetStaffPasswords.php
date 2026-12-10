<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\TemporaryPassword;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

/**
 * Menyetel ulang kata sandi sementara akun staf yang BELUM menggantinya
 * (must_change_password masih aktif), mis. setelah impor petugas. Akun yang
 * sudah memakai kata sandinya sendiri dan akun admin tidak disentuh.
 *
 *     php artisan buruansae:sandi-sementara                    # "kebun4821", beda tiap akun
 *     php artisan buruansae:sandi-sementara --sandi=rahasia    # sama untuk semua (tidak disarankan)
 */
class ResetStaffPasswords extends Command
{
    protected $signature = 'buruansae:sandi-sementara
        {--sandi= : Satu kata sandi yang sama untuk semua akun (tidak disarankan)}
        {--force : Jalankan tanpa konfirmasi}';

    protected $description = 'Setel ulang kata sandi sementara staf yang belum menggantinya';

    public function handle(): int
    {
        $shared = $this->option('sandi');

        if ($shared !== null && mb_strlen($shared) < 6) {
            $this->error('Kata sandi minimal 6 karakter.');

            return self::FAILURE;
        }

        $users = User::query()
            ->where('role', UserRole::Staff)
            ->where('is_active', true)
            ->where('must_change_password', true)
            ->orderBy('name')
            ->get(['id', 'name', 'username']);

        if ($users->isEmpty()) {
            $this->info('Tidak ada akun staf yang masih memakai kata sandi sementara.');

            return self::SUCCESS;
        }

        $this->line("{$users->count()} akun staf belum mengganti kata sandi sementaranya dan akan disetel ulang.");
        $this->line('Akun yang sudah memakai kata sandinya sendiri, akun nonaktif, dan admin tidak diubah.');

        if ($shared !== null) {
            $this->warn('Semua akun ini akan memakai kata sandi yang SAMA. Username petugas mudah ditebak dari namanya,');
            $this->warn('jadi siapa pun yang tahu kata sandi itu bisa masuk sebagai petugas mana saja sebelum ia menggantinya.');
        }

        if (! $this->option('force') && ! $this->confirm('Lanjutkan?', $shared === null)) {
            return self::FAILURE;
        }

        // Kata sandi yang sama cukup di-hash sekali (bcrypt sengaja lambat).
        $sharedHash = $shared !== null ? Hash::make($shared) : null;
        $rows = [];

        $this->withProgressBar($users, function (User $user) use ($shared, $sharedHash, &$rows) {
            $password = $shared ?? TemporaryPassword::generate();
            $user->forceFill(['password' => $sharedHash ?? $password, 'must_change_password' => true])->save();
            $rows[] = [$user->name, $user->username, $password];
        });
        $this->newLine(2);

        $path = 'akun-petugas-sandi-'.now()->format('Ymd-His').'.csv';
        Storage::disk('local')->put($path, $this->toCsv(['nama', 'username', 'kata_sandi_sementara'], $rows));

        $this->info("Selesai: {$users->count()} akun disetel ulang. Petugas tetap wajib mengganti kata sandi saat pertama masuk.");
        $this->warn("Daftar username & kata sandi: storage/app/private/{$path}");
        $this->warn('Bagikan ke petugas, lalu HAPUS file itu (dan file akun-petugas-*.csv yang lama) dari server.');

        return self::SUCCESS;
    }

    private function toCsv(array $header, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF"); // BOM agar terbaca rapi di Excel
        fputcsv($handle, $header, escape: '');
        foreach ($rows as $row) {
            fputcsv($handle, $row, escape: '');
        }
        rewind($handle);

        return stream_get_contents($handle);
    }
}
