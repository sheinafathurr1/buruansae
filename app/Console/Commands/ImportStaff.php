<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\FarmerGroup;
use App\Models\User;
use App\Models\Village;
use App\Support\TemporaryPassword;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Membuat akun staf dan menugaskan kelompok binaannya dari daftar petugas
 * (mis. Surat Perintah Monitoring), satu baris per kelompok:
 *
 *     wilayah,nama,kecamatan,kelurahan,rw,kelompok[,id_kelompok]
 *
 *     php artisan buruansae:impor-petugas petugas.csv --dry-run   # cek pencocokan dulu
 *     php artisan buruansae:impor-petugas petugas.csv
 *
 * Kelompok dicocokkan ke data di dashboard lewat kecamatan + kelurahan (ejaan
 * kelurahan yang sedikit berbeda masih dikenali), lalu nama kelompok: persis
 * (kelompok yang tercatat dobel ditugaskan semua salinannya), atau mirip di
 * RW yang sama. Kolom opsional id_kelompok memaksa pilihan: satu/lebih id
 * kelompok dashboard, atau "baru" untuk kelompok yang belum terdaftar (dibuat
 * hanya dengan --buat-kelompok). Yang tidak cocok tidak ditugaskan dan dicatat
 * di laporan. Akun yang sudah ada (nama sama) dipakai ulang tanpa mengubah kata
 * sandinya, jadi perintah ini aman dijalankan lagi setelah CSV diperbaiki.
 */
class ImportStaff extends Command
{
    protected $signature = 'buruansae:impor-petugas
        {file : File CSV: wilayah,nama,kecamatan,kelurahan,rw,kelompok}
        {--dry-run : Hanya tampilkan hasil pencocokan, tanpa membuat akun}
        {--buat-kelompok : Buat kelompok yang ditandai "baru" di kolom id_kelompok}
        {--force : Jalankan tanpa konfirmasi}';

    protected $description = 'Buat akun staf & tugaskan kelompok binaannya dari daftar petugas (CSV)';

    private const COLUMNS = ['wilayah', 'nama', 'kecamatan', 'kelurahan', 'rw', 'kelompok'];

    /** Kecocokan nama kelompok minimum (persen) untuk dianggap "mirip" di RW yang sama. */
    private const SIMILARITY = 80;

    /** @var array<string, list<object>> kelompok per kunci kecamatan|kelurahan */
    private array $groupsByVillage = [];

    /** @var array<string, list<string>> kunci kecamatan|kelurahan per nama kelurahan */
    private array $villageKeysByName = [];

    /** @var array<string, list<string>> kunci kecamatan|kelurahan per kecamatan */
    private array $villageKeysByDistrict = [];

    /** @var array<string, int> id kelurahan per kunci kecamatan|kelurahan */
    private array $villageIds = [];

    /** @var array<int, object> kelompok per id */
    private array $groupsById = [];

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
                'groupIds' => $rows->pluck('group_ids')->flatten()->unique()->values()->all(),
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

        $createdBefore = FarmerGroup::query()->count();
        $credentials = DB::transaction(fn () => $this->apply($plan));
        if (($created = FarmerGroup::query()->count() - $createdBefore) > 0) {
            $this->info("{$created} kelompok baru ditambahkan ke dashboard.");
        }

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

        $columns = in_array('id_kelompok', $header, true) ? [...self::COLUMNS, 'id_kelompok'] : self::COLUMNS;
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
            $rows[] = ['baris' => $line] + array_intersect_key($row, array_flip($columns));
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
            $district = self::norm($village->district?->name);
            $key = $district.'|'.self::norm($village->name);
            $keyById[$village->id] = $key;
            $this->villageIds[$key] = $village->id;
            $this->villageKeysByName[self::norm($village->name)][] = $key;
            $this->villageKeysByDistrict[$district][] = $key;
        }

        foreach (FarmerGroup::query()->get(['id', 'name', 'rw', 'village_id']) as $group) {
            $item = (object) ['id' => $group->id, 'name' => $group->name, 'norm' => self::norm($group->name), 'rw' => $group->rw];
            $this->groupsById[$group->id] = $item;
            if (isset($keyById[$group->village_id])) {
                $this->groupsByVillage[$keyById[$group->village_id]][] = $item;
            }
        }
    }

    /** Kunci kecamatan|kelurahan, termasuk ejaan kelurahan yang sedikit berbeda (Cijawura → CIJAURA). */
    private function villageKey(array $row): ?string
    {
        $district = self::norm($row['kecamatan']);
        $village = self::norm($row['kelurahan']);
        $key = $district.'|'.$village;

        if (isset($this->villageIds[$key])) {
            return $key;
        }

        // Ejaan kecamatan berbeda: pakai nama kelurahan saja bila hanya ada satu di kota.
        $byName = $this->villageKeysByName[$village] ?? [];
        if (count($byName) === 1) {
            return $byName[0];
        }

        $best = null;
        $bestPercent = 0;
        foreach ($this->villageKeysByDistrict[$district] ?? [] as $candidate) {
            similar_text(Str::after($candidate, '|'), $village, $percent);
            if ($percent > $bestPercent) {
                [$best, $bestPercent] = [$candidate, $percent];
            }
        }

        return $bestPercent >= self::SIMILARITY ? $best : null;
    }

    /**
     * @param  array<string, string>  $row
     * @return array{group_ids: list<int>, group_name: ?string, hasil: string, new: ?array}
     */
    private function match(array $row): array
    {
        $none = fn (string $why, ?string $hint = null) => ['group_ids' => [], 'group_name' => $hint, 'hasil' => $why, 'new' => null];
        $found = fn (Collection $groups, string $how) => [
            'group_ids' => $groups->pluck('id')->values()->all(),
            'group_name' => $groups->pluck('name')->unique()->implode(' | '),
            'hasil' => $how,
            'new' => null,
        ];

        $explicit = mb_strtolower(trim($row['id_kelompok'] ?? ''));
        if ($explicit !== '' && $explicit !== 'baru') {
            if (! preg_match('/^\d+(?:[\s;,|]+\d+)*$/', $explicit)) {
                return $none('id_kelompok tidak valid');
            }
            $groups = collect(preg_split('/[\s;,|]+/', $explicit))->map(fn ($id) => $this->groupsById[(int) $id] ?? null);

            return $groups->contains(null) ? $none('id_kelompok tidak ada di dashboard') : $found($groups, 'id dari CSV');
        }

        $key = $this->villageKey($row);
        if ($key === null) {
            return $none('kelurahan tidak ditemukan');
        }

        $groups = collect($this->groupsByVillage[$key] ?? []);
        $name = self::norm($row['kelompok']);
        $rw = preg_match('/\d+/', $row['rw'], $m) ? (int) $m[0] : null;

        $exact = $groups->where('norm', $name);
        if ($exact->isNotEmpty()) {
            $sameRw = $rw === null ? collect() : $exact->where('rw', $rw);
            $pick = match (true) {
                $sameRw->isNotEmpty() => $sameRw,
                $exact->count() === 1 => $exact,
                // Tercatat dobel tanpa RW / dengan RW yang sama: salinan dari kelompok yang sama.
                $exact->pluck('rw')->unique()->count() === 1 => $exact,
                default => null,
            };

            if ($pick === null) {
                return $none('cek: nama sama di beberapa RW', $exact->map(fn ($g) => "{$g->name} (RW {$g->rw})")->implode(' | '));
            }

            // Kelompok yang tercatat dobel di dashboard: semua salinannya ditugaskan.
            return $found($pick->values(), $pick->count() > 1 ? 'cocok (tercatat dobel)' : 'cocok');
        }

        if ($explicit === 'baru') {
            return ['group_ids' => [], 'group_name' => null, 'hasil' => 'kelompok baru', 'new' => [
                'key' => $key.'|'.$name, 'village_id' => $this->villageIds[$key], 'rw' => $rw, 'name' => $row['kelompok'],
            ]];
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
            return $found($similar->values(), 'mirip');
        }

        // Nama berbeda: jangan ditugaskan otomatis, cukup sarankan bila RW-nya hanya punya satu kelompok.
        if ($sameRw->count() === 1) {
            return $none('cek: nama beda, RW sama', $sameRw->first()->name);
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
        $create = (bool) $this->option('buat-kelompok');
        $assignable = fn ($m) => $m['group_ids'] !== [] || ($create && $m['new']);
        $count = collect($matches)->countBy(fn ($m) => $assignable($m) ? 'ditugaskan' : 'tidak');
        $newGroups = collect($matches)->pluck('new')->filter()->unique('key');

        $this->table(
            ['Petugas', 'Wilayah', 'Username', 'Akun', 'Kelompok cocok'],
            $plan->map(fn ($p) => [
                $p->name, $p->wilayah, $p->username, $p->user ? 'sudah ada' : 'baru',
                $p->rows->filter($assignable)->count().' / '.$p->rows->count(),
            ])->values()->all(),
        );

        $this->info(sprintf(
            '%d petugas (%d akun baru), %d baris kelompok: %d bisa ditugaskan, %d perlu ditugaskan manual.',
            $plan->count(), $plan->reject(fn ($p) => $p->user)->count(), count($matches),
            $count['ditugaskan'] ?? 0, $count['tidak'] ?? 0,
        ));

        if ($newGroups->isNotEmpty()) {
            $create
                ? $this->info("{$newGroups->count()} kelompok bertanda \"baru\" akan ditambahkan ke dashboard lalu ditugaskan.")
                : $this->warn("{$newGroups->count()} kelompok bertanda \"baru\" belum terdaftar di dashboard. Tambahkan --buat-kelompok untuk membuatnya.");
        }

        $unmatched = collect($matches)->reject($assignable);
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
        $created = [];

        foreach ($plan as $p) {
            $user = $p->user;

            if (! $user) {
                $password = TemporaryPassword::generate();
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

            $groupIds = $p->groupIds;
            if ($this->option('buat-kelompok')) {
                foreach ($p->rows->pluck('new')->filter() as $new) {
                    // Satu kelompok baru bisa dipegang beberapa petugas: dibuat sekali saja.
                    $created[$new['key']] ??= FarmerGroup::create([
                        'village_id' => $new['village_id'], 'rw' => $new['rw'], 'name' => $new['name'], 'is_active' => null,
                    ])->id;
                    $groupIds[] = $created[$new['key']];
                }
            }

            // Penugasan yang sudah ada tidak dihapus.
            $user->farmerGroups()->syncWithoutDetaching($groupIds);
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
                $m['hasil'], $m['group_name'] ?? '', implode(' ', $m['group_ids']),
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

    /** "Kampung KB Berseri" → "kampungkbberseri"; "Kec. Andir" & "ANDIR" sama. */
    private static function norm(?string $value): string
    {
        return Str::of((string) $value)->ascii()->lower()->replaceMatches('/^(kec|kel|kecamatan|kelurahan)\.?\s+/', '')->replaceMatches('/[^a-z0-9]/', '')->toString();
    }
}
