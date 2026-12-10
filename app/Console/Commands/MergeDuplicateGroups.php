<?php

namespace App\Console\Commands;

use App\Models\FarmerGroup;
use App\Support\NameKey;
use App\Support\PublicDataCache;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Menggabungkan kelompok yang tercatat lebih dari sekali (data aplikasi lama):
 * nama sama di kelurahan yang sama, dan RW sama atau salah satunya kosong.
 *
 * Yang dipertahankan: salinan dengan data produksi terbanyak (lalu profil paling
 * lengkap, lalu id terkecil). Data produksi, riwayat aktivitas, dan petugas dari
 * salinan lain dipindahkan ke sana; isian profil yang masih kosong dilengkapi
 * dari salinan lain; salinannya lalu dihapus (soft delete, bisa dipulihkan).
 * Nama sama di RW yang berbeda tidak digabung, hanya dilaporkan; setelah dicek,
 * gabungkan dengan --gabung (id pertama yang dipertahankan, harus satu kelurahan).
 *
 *     php artisan buruansae:gabung-kelompok-dobel --dry-run
 *     php artisan buruansae:gabung-kelompok-dobel
 *     php artisan buruansae:gabung-kelompok-dobel --gabung=456,477 --gabung=406,417
 */
class MergeDuplicateGroups extends Command
{
    protected $signature = 'buruansae:gabung-kelompok-dobel
        {--dry-run : Hanya tampilkan yang akan digabung}
        {--gabung=* : Gabungkan id tertentu, mis. 456,477 (id pertama dipertahankan)}
        {--force : Jalankan tanpa konfirmasi}';

    protected $description = 'Gabungkan kelompok yang tercatat dobel (nama & kelurahan sama)';

    /** Isian profil yang dilengkapi dari salinan bila kosong di kelompok yang dipertahankan. */
    private const PROFILE = ['rw', 'leader_name', 'phone', 'land_area_m2', 'land_status', 'is_active',
        'status_note', 'land_photo', 'leader_photo', 'description_url'];

    public function handle(): int
    {
        if ($this->option('gabung') !== []) {
            return $this->mergeChosen();
        }

        $sets = FarmerGroup::query()
            ->with(['village:id,name,district_id', 'village.district:id,name', 'staff:id,name'])
            ->withCount('productions')
            ->get()
            ->groupBy(fn (FarmerGroup $g) => $g->village_id.'|'.NameKey::of($g->name))
            ->filter(fn (Collection $set) => $set->count() > 1)
            ->sortBy(fn (Collection $set) => $set->first()->village?->district?->name.$set->first()->village?->name.$set->first()->name);

        [$mergeable, $review] = $sets->partition(fn (Collection $set) => $set->pluck('rw')->filter()->unique()->count() <= 1);

        $plan = $mergeable->map(function (Collection $set) {
            $primary = $set->sort(fn ($a, $b) => [$b->productions_count, $this->filled($b), $a->id] <=> [$a->productions_count, $this->filled($a), $b->id])->first();

            return (object) ['primary' => $primary, 'copies' => $set->reject(fn ($g) => $g->is($primary))->values()];
        })->values();

        if ($plan->isEmpty() && $review->isEmpty()) {
            $this->info('Tidak ada kelompok yang tercatat dobel.');

            return self::SUCCESS;
        }

        if ($plan->isNotEmpty()) {
            $this->table(
                ['Kelurahan', 'Kelompok', 'Dipertahankan', 'Digabungkan & dihapus', 'Petugas'],
                $plan->map(fn ($p) => [
                    $this->place($p->primary), $p->primary->name,
                    $this->describe($p->primary),
                    $p->copies->map(fn ($g) => $this->describe($g))->implode(', '),
                    $p->primary->staff->merge($p->copies->flatMap->staff)->pluck('name')->unique()->implode(', ') ?: '–',
                ])->all(),
            );
            $this->info(sprintf('%d kelompok tercatat dobel: %d salinan akan digabungkan.', $plan->count(), $plan->sum(fn ($p) => $p->copies->count())));
        }

        if ($review->isNotEmpty()) {
            $this->newLine();
            $this->warn('Nama sama tetapi RW berbeda (tidak digabung otomatis; cek apakah memang kelompok yang sama):');
            $this->table(['Kelurahan', 'Kelompok', 'Salinan'], $review->map(fn (Collection $set) => [
                $this->place($set->first()), $set->first()->name, $set->map(fn ($g) => $this->describe($g))->implode(', '),
            ])->values()->all());
        }

        if ($plan->isEmpty()) {
            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->comment('Mode --dry-run: belum ada yang digabung.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Gabungkan kelompok di atas?', true)) {
            return self::FAILURE;
        }

        DB::transaction(fn () => $plan->each(fn ($p) => $this->merge($p->primary, $p->copies)));
        PublicDataCache::flush();

        $this->info(sprintf('Selesai: %d salinan digabungkan ke %d kelompok.', $plan->sum(fn ($p) => $p->copies->count()), $plan->count()));

        return self::SUCCESS;
    }

    /** --gabung=456,477: pasangan yang sudah dicek manual (mis. nama sama, RW beda). */
    private function mergeChosen(): int
    {
        $plan = collect();
        foreach ($this->option('gabung') as $value) {
            $ids = array_values(array_unique(array_map('intval', preg_split('/[\s,;]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY))));
            $groups = FarmerGroup::query()->with(['village:id,name,district_id', 'village.district:id,name', 'staff:id,name'])
                ->withCount('productions')->whereKey($ids)->get()->keyBy('id');

            if (count($ids) < 2 || $groups->count() !== count($ids)) {
                $this->error("--gabung={$value}: butuh minimal dua id kelompok yang ada di dashboard.");

                return self::FAILURE;
            }
            if ($groups->pluck('village_id')->unique()->count() !== 1) {
                $this->error("--gabung={$value}: kelompoknya harus di kelurahan yang sama.");

                return self::FAILURE;
            }

            $plan->push((object) ['primary' => $groups[$ids[0]], 'copies' => collect(array_slice($ids, 1))->map(fn ($id) => $groups[$id])]);
        }

        $this->table(['Kelurahan', 'Dipertahankan', 'Digabungkan & dihapus'], $plan->map(fn ($p) => [
            $this->place($p->primary), "{$p->primary->name} ({$this->describe($p->primary)})",
            $p->copies->map(fn ($g) => "{$g->name} ({$this->describe($g)})")->implode(', '),
        ])->all());

        if ($this->option('dry-run')) {
            $this->comment('Mode --dry-run: belum ada yang digabung.');

            return self::SUCCESS;
        }
        if (! $this->option('force') && ! $this->confirm('Gabungkan kelompok di atas?', true)) {
            return self::FAILURE;
        }

        DB::transaction(fn () => $plan->each(fn ($p) => $this->merge($p->primary, $p->copies)));
        PublicDataCache::flush();
        $this->info(sprintf('Selesai: %d salinan digabungkan ke %d kelompok.', $plan->sum(fn ($p) => $p->copies->count()), $plan->count()));

        return self::SUCCESS;
    }

    private function merge(FarmerGroup $primary, Collection $copies): void
    {
        $ids = $copies->pluck('id');

        // Lewat query builder: data produksi tidak dianggap "diubah" (updated_at tetap).
        DB::table('productions')->whereIn('farmer_group_id', $ids)->update(['farmer_group_id' => $primary->id]);
        DB::table('activity_logs')->whereIn('farmer_group_id', $ids)->update(['farmer_group_id' => $primary->id]);

        $primary->staff()->syncWithoutDetaching($copies->flatMap->staff->pluck('id')->unique()->all());
        DB::table('farmer_group_user')->whereIn('farmer_group_id', $ids)->delete();

        foreach (self::PROFILE as $field) {
            if (blank($primary->getAttribute($field))) {
                $value = $copies->map(fn ($g) => $g->getAttribute($field))->first(fn ($v) => filled($v));
                if ($value !== null) {
                    $primary->setAttribute($field, $value);
                }
            }
        }
        $primary->save();

        $copies->each(fn (FarmerGroup $copy) => $copy->delete());
    }

    private function filled(FarmerGroup $group): int
    {
        return collect(self::PROFILE)->filter(fn ($field) => filled($group->getAttribute($field)))->count();
    }

    private function describe(FarmerGroup $group): string
    {
        return "id {$group->id}".($group->rw ? ", RW {$group->rw}" : '').", {$group->productions_count} data";
    }

    private function place(FarmerGroup $group): string
    {
        return 'Kel. '.Str::title((string) $group->village?->name).', Kec. '.Str::title((string) $group->village?->district?->name);
    }
}
