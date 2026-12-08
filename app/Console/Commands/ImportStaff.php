<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\FarmerGroup;
use App\Models\User;
use App\Models\Village;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Membuat akun staf dan menugaskan kelompok binaannya dari daftar petugas
 * (mis. Surat Perintah Monitoring), satu baris per kelompok:
 *
 *     wilayah,nama,kecamatan,kelurahan,rw,kelompok
 *
 *     php artisan buruansae:impor-petugas petugas.csv --dry-run   # cek pencocokan dulu
 *     php artisan buruansae:impor-petugas petugas.csv
 *
 * Kelompok dicocokkan ke data di dashboard lewat kecamatan + kelurahan, lalu
 * nama kelompok (persis, atau mirip di RW yang sama). Yang tidak cocok tidak
 * ditugaskan dan dicatat di laporan untuk ditugaskan manual. Akun yang sudah
 * ada (nama sama) dipakai ulang tanpa mengubah kata sandinya, jadi perintah
 * ini aman dijalankan lagi setelah CSV diperbaiki.
 */
class ImportStaff extends Command
{
    protected $signature = 'buruansae:impor-petugas
        {file : File CSV: wilayah,nama,kecamatan,kelurahan,rw,kelompok}
        {--dry-run : Hanya tampilkan hasil pencocokan, tanpa membuat akun}
        {--force : Jalankan tanpa konfirmasi}';

    protected $description = 'Buat akun staf & tugaskan kelompok binaannya dari daftar petugas (CSV)';

    private const COLUMNS = ['wilayah', 'nama', 'kecamatan', 'kelurahan', 'rw', 'kelompok'];

    /** Kecocokan nama kelompok minimum (persen) untuk dianggap "mirip" di RW yang sama. */
    private const SIMILARITY = 80;

    /** @var array<string, list<object>> kelompok per kunci kecamatan|kelurahan */
    private array $groupsByVillage = [];

    /** @var array<string, list<string>> kunci kecamatan|kelurahan per nama kelurahan */
    private array $villageKeysByName = [];

    public function handle(): int
    {
        $rows = $this->readCsv($this->argument('file'));
        if ($rows === null) {
            return self::FAILURE;
        }

        $this->loadGroups();

        $matches = array_map(fn (array $row) => $row + $this->match($row), $rows);
        $staff = collect($matches)->groupBy('nama');
        $existing = User::query()->whereIn('name', $staff->keys())->get()->keyBy(fn (User $u) => mb_strtolower($u->name));
        $usernames = User::query()->pluck('username')->filter()->map(fn ($u) => mb_strtolower($u))->flip()->all();

        $plan = $staff->map(function (Collection $rows, string $name) use ($existing, &$usernames) {
            $user = $existing->get(mb_strtolower($name));
            $username = $user?->username ?? $this->uniqueUsername($name, $usernames);

            return (object) [
                'name' => $name,
                'wilayah' => $rows->first()['wilayah'],
                'user' => $user,
                'username' => $username,
                'groupIds' => $rows->pluck('group_id')->filter()->unique()->values()->all(),
                'rows' => $rows,
            ];
        });

        $this->summarize($plan, $matches);
        $reportPath = $this->writeReport($matches);
        $this->line("Laporan pencocokan per baris: storage/app/private/{$reportPath}");

        if ($this->option('dry-run')) {
            $this->comment('Mode --dry-run: belum ada akun yang dibuat atau ditugaskan.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Buat akun & tugaskan kelompok seperti di atas?', true)) {
            return self::FAILURE;
        }

        $credentials = DB::transaction(fn () => $this->apply($plan));

        if ($credentials !== []) {
            $path = 'akun-petugas-'.now()->format('Ymd-His').'.csv';
            Storage::disk('local')->put($path, $this->toCsv(['nama', 'wilayah', 'username', 'kata_sandi_sementara', 'jumlah_kelompok'], $credentials));
            $this->newLine();
            $this->warn("Username & kata sandi sementara akun baru: storage/app/private/{$path}");
            $this->warn('Bagikan ke masing-masing petugas, lalu HAPUS file itu dari server. Kata sandi wajib diganti saat pertama masuk.');
        }

        $this->info(sprintf('Selesai: %d akun baru, %d akun lama diperbarui.', count($credentials), $plan->filter(fn ($p) => $p->user)->count()));

        return self::SUCCESS;
    }

    /** @return list<array<string, string>>|null */
    private function readCsv(string $file): ?array
    {
        if (! is_readable($file)) {
            $this->error("File tidak ditemukan: {$file}");

            return null;
        }

        $handle = fopen($file, 'r');
        $header = fgetcsv($handle, escape: '');
        $header = array_map(fn ($h) => mb_strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header ?: []);

        if (array_diff(self::COLUMNS, $header) !== []) {
            fclose($handle);
            $this->error('Kolom CSV harus: '.implode(',', self::COLUMNS));

            return null;
        }

        $rows = [];
        $line = 1;
        while (($values = fgetcsv($handle, escape: '')) !== false) {
            $line++;
            if ($values === [null] || count($values) !== count($header)) {
                continue;
            }
            $row = array_map(fn ($v) => trim(preg_replace('/\s+/u', ' ', (string) $v)), array_combine($header, $values));
            if ($row['nama'] === '' || $row['kelompok'] === '') {
                continue;
            }
            $rows[] = ['baris' => $line] + array_intersect_key($row, array_flip(self::COLUMNS));
        }
        fclose($handle);

        if ($rows === []) {
            $this->error('CSV tidak berisi data petugas.');

            return null;
        }

        return $rows;
    }

    private function loadGroups(): void
    {
        $villages = Village::query()->with('district:id,name')->get(['id', 'name', 'district_id']);
        $keyById = [];
        foreach ($villages as $village) {
            $key = self::norm($village->district?->name).'|'.self::norm($village->name);
            $keyById[$village->id] = $key;
            $this->villageKeysByName[self::norm($village->name)][] = $key;
        }

        foreach (FarmerGroup::query()->get(['id', 'name', 'rw', 'village_id']) as $group) {
            if (isset($keyById[$group->village_id])) {
                $this->groupsByVillage[$keyById[$group->village_id]][] = (object) [
                    'id' => $group->id, 'name' => $group->name, 'norm' => self::norm($group->name), 'rw' => $group->rw,
                ];
            }
        }
    }

    /**
     * @param  array<string, string>  $row
     * @return array{group_id: ?int, group_name: ?string, hasil: string}
     */
    private function match(array $row): array
    {
        $none = fn (string $why) => ['group_id' => null, 'group_name' => null, 'hasil' => $why];

        $key = self::norm($row['kecamatan']).'|'.self::norm($row['kelurahan']);
        if (! isset($this->groupsByVillage[$key])) {
            // Ejaan kecamatan berbeda: pakai nama kelurahan saja bila hanya ada satu di kota.
            $candidates = $this->villageKeysByName[self::norm($row['kelurahan'])] ?? [];
            if (count($candidates) !== 1) {
                return $none('kelurahan tidak ditemukan');
            }
            $key = $candidates[0];
        }

        $groups = collect($this->groupsByVillage[$key] ?? []);
        $name = self::norm($row['kelompok']);
        $rw = preg_match('/\d+/', $row['rw'], $m) ? (int) $m[0] : null;
        $found = fn ($group, $how) => ['group_id' => $group->id, 'group_name' => $group->name, 'hasil' => $how];

        $exact = $groups->where('norm', $name);
        if ($exact->count() > 1 && $rw !== null) {
            $exact = $exact->where('rw', $rw);
        }
        if ($exact->count() === 1) {
            return $found($exact->first(), 'cocok');
        }

        if ($rw === null) {
            return $none('tidak ditemukan');
        }

        $sameRw = $groups->where('rw', $rw);
        $similar = $sameRw->filter(function ($group) use ($name) {
            similar_text($group->norm, $name, $percent);

            return $percent >= self::SIMILARITY
                || (strlen($name) >= 4 && (str_contains($group->norm, $name) || str_contains($name, $group->norm)));
        });
        if ($similar->count() === 1) {
            return $found($similar->first(), 'mirip');
        }

        // Nama berbeda: jangan ditugaskan otomatis, cukup sarankan bila RW-nya hanya punya satu kelompok.
        if ($sameRw->count() === 1) {
            return ['group_id' => null, 'group_name' => $sameRw->first()->name, 'hasil' => 'cek: nama beda, RW sama'];
        }

        return $none('tidak ditemukan');
    }

    /**
     * "Ahmad Wahyudin, SP., M.I.L" → "ahmadwahyudin", "Drh. Setiati Gita" → "setiatigita"
     * (tanpa gelar; ditambah angka bila sudah dipakai).
     */
    private function uniqueUsername(string $name, array &$taken): string
    {
        $words = Str::of(Str::before($name, ','))->ascii()->lower()
            ->replaceMatches('/^((drh|dr|drs|dra|ir|hj|h|prof|ns|apt)\.?\s+)+/', '')
            ->replaceMatches('/[^a-z ]/', '')->squish()->explode(' ')->filter()->values()->all();
        $base = Str::limit(implode('', array_slice($words, 0, 2)) ?: 'petugas', 26, '');

        $username = $base;
        for ($i = 2; isset($taken[$username]); $i++) {
            $username = $base.$i;
        }
        $taken[$username] = true;

        return $username;
    }

    private function summarize(Collection $plan, array $matches): void
    {
        $count = collect($matches)->countBy(fn ($m) => $m['group_id'] ? 'ditugaskan' : 'tidak');

        $this->table(
            ['Petugas', 'Wilayah', 'Username', 'Akun', 'Kelompok cocok'],
            $plan->map(fn ($p) => [
                $p->name, $p->wilayah, $p->username, $p->user ? 'sudah ada' : 'baru',
                count($p->groupIds).' / '.$p->rows->count(),
            ])->values()->all(),
        );

        $this->info(sprintf(
            '%d petugas (%d akun baru), %d baris kelompok: %d bisa ditugaskan, %d perlu ditugaskan manual.',
            $plan->count(), $plan->reject(fn ($p) => $p->user)->count(), count($matches),
            $count['ditugaskan'] ?? 0, $count['tidak'] ?? 0,
        ));

        $unmatched = collect($matches)->whereNull('group_id');
        if ($unmatched->isNotEmpty()) {
            $this->newLine();
            $this->warn('Belum cocok (tugaskan manual dari menu Pengguna & petugas setelah impor):');
            $this->table(
                ['Baris', 'Petugas', 'Kelurahan', 'RW', 'Kelompok di CSV', 'Hasil', 'Saran di dashboard'],
                $unmatched->map(fn ($m) => [$m['baris'], $m['nama'], $m['kelurahan'], $m['rw'], $m['kelompok'], $m['hasil'], $m['group_name'] ?? '–'])->values()->all(),
            );
        }
    }

    private function apply(Collection $plan): array
    {
        $credentials = [];

        foreach ($plan as $p) {
            $user = $p->user;

            if (! $user) {
                $password = self::temporaryPassword();
                $user = User::create([
                    'name' => $p->name,
                    'username' => $p->username,
                    'email' => null,
                    'password' => $password,
                    'role' => UserRole::Staff,
                    'is_active' => true,
                    'must_change_password' => true,
                ]);
                $credentials[] = [$p->name, $p->wilayah, $p->username, $password, count($p->groupIds)];
            }

            // Penugasan yang sudah ada tidak dihapus.
            $user->farmerGroups()->syncWithoutDetaching($p->groupIds);
        }

        return $credentials;
    }

    private function writeReport(array $matches): string
    {
        $path = 'impor-petugas-laporan-'.now()->format('Ymd-His').'.csv';
        Storage::disk('local')->put($path, $this->toCsv(
            ['baris', 'wilayah', 'nama', 'kecamatan', 'kelurahan', 'rw', 'kelompok', 'hasil', 'kelompok_di_dashboard', 'id_kelompok'],
            array_map(fn ($m) => [
                $m['baris'], $m['wilayah'], $m['nama'], $m['kecamatan'], $m['kelurahan'], $m['rw'], $m['kelompok'],
                $m['hasil'], $m['group_name'] ?? '', $m['group_id'] ?? '',
            ], $matches),
        ));

        return $path;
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

    /** Huruf + angka tanpa karakter yang mudah tertukar (l/1, O/0); memenuhi aturan kata sandi. */
    private static function temporaryPassword(): string
    {
        $letters = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ';
        $digits = '23456789';
        $pick = fn (string $chars, int $n) => implode('', array_map(fn () => $chars[random_int(0, strlen($chars) - 1)], range(1, $n)));

        return $pick($letters, 7).$pick($digits, 3);
    }

    /** "Kampung KB Berseri" → "kampungkbberseri"; "Kec. Andir" & "ANDIR" sama. */
    private static function norm(?string $value): string
    {
        return Str::of((string) $value)->ascii()->lower()->replaceMatches('/^(kec|kel|kecamatan|kelurahan)\.?\s+/', '')->replaceMatches('/[^a-z0-9]/', '')->toString();
    }
}
