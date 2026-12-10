<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Angka bawaan buah: perkiraan berapa kali panen & lama masa panen (hari)
 * untuk komoditas sektor Buah yang ditandai dipanen berkali-kali, hanya bila
 * admin belum mengisinya. Data tanam buah yang masih berjalan ikut mendapat
 * perkiraan berapa kali panen dan akhir panen yang masih kosong.
 *
 * "Satu siklus" untuk buah:
 * - buah semusim (melon, semangka, blewah): satu masa tanam, buahnya matang
 *   tidak bersamaan sehingga dipetik bertahap;
 * - tanaman yang berbuah terus (pepaya, stroberi): masa produktifnya,
 *   dipetik ± seminggu sekali;
 * - pohon buah: satu musim/periode berbuah. Musim berikutnya dicatat sebagai
 *   data tanam baru;
 * - pisang & nanas: buah induk lalu anakan/ratoon.
 *
 * Angkanya perkiraan kasar dari literatur budidaya & kalender musim buah, dan
 * bisa diubah di menu Komoditas. Data saja (tanpa ubah struktur), jadi down()
 * tidak mengembalikan apa pun.
 */
return new class extends Migration
{
    /**
     * nama => [berapa kali panen, masa panen (hari)]; cocok persis atau "NAMA ...".
     * Urutan penting: nama yang lebih spesifik (JAMBU AIR, JERUK LEMON) dulu.
     */
    private const FRUIT_DEFAULTS = [
        'JAMBU KRISTAL' => [6, 45], 'JAMBU BIJI' => [6, 45], 'JAMBU AIR' => [4, 30], 'JAMBU' => [6, 45],
        'JERUK LEMON' => [6, 90], 'JERUK NIPIS' => [6, 90], 'JERUK LIMAU' => [6, 90], 'LEMON' => [6, 90], 'JERUK' => [6, 90],
        'MELON' => [3, 14], 'SEMANGKA' => [3, 14], 'BLEWAH' => [3, 14],
        'STROBERI' => [52, 365], 'STRAWBERRY' => [52, 365], 'STRAWBERI' => [52, 365],
        'PEPAYA' => [96, 730],
        'BUAH NAGA' => [12, 180],
        'MARKISA' => [12, 90],
        'ANGGUR' => [3, 14],
        'MANGGA' => [5, 60],
        'ALPUKAT' => [5, 90],
        'RAMBUTAN' => [4, 45],
        'DURIAN' => [6, 60],
        'MANGGIS' => [5, 60],
        'KELENGKENG' => [3, 30], 'LENGKENG' => [3, 30],
        'SAWO' => [6, 90],
        'SALAK' => [6, 90],
        'BELIMBING' => [4, 30],
        'SIRSAK' => [8, 120],
        'TERONG BELANDA' => [8, 90], 'TERUNG BELANDA' => [8, 90],
        'PISANG' => [3, 365],
        'NANAS' => [2, 450], 'NENAS' => [2, 450],
        'TIN' => [12, 90],
        'DELIMA' => [4, 45],
        'APEL' => [3, 21],
    ];

    public function up(): void
    {
        $fruitSector = DB::table('sectors')->where('code', 'BUAH')->value('id');
        if ($fruitSector === null) {
            return;
        }

        foreach (self::FRUIT_DEFAULTS as $name => [$count, $days]) {
            $commodities = fn () => DB::table('commodities')
                ->where('sector_id', $fruitSector)
                ->where('multi_harvest', true)
                ->where(fn (Builder $q) => $q->where('name', $name)->orWhere('name', 'like', $name.' %'));

            $commodities()->whereNull('estimated_harvest_count')->update(['estimated_harvest_count' => $count]);
            $commodities()->whereNull('harvest_period_days')->update(['harvest_period_days' => $days]);
        }

        // Data tanam buah beberapa kali panen yang masih berjalan.
        $commodities = DB::table('commodities')
            ->where('sector_id', $fruitSector)
            ->where('multi_harvest', true)
            ->where(fn (Builder $q) => $q->whereNotNull('estimated_harvest_count')->orWhereNotNull('harvest_period_days'))
            ->get(['id', 'estimated_harvest_count', 'harvest_period_days']);

        foreach ($commodities as $commodity) {
            $open = fn () => DB::table('productions')
                ->where('commodity_id', $commodity->id)
                ->where('multi_harvest', true)
                ->where('harvest_completed', false);

            if ($commodity->estimated_harvest_count) {
                $open()->whereNull('estimated_harvest_count')
                    ->update(['estimated_harvest_count' => $commodity->estimated_harvest_count]);
            }

            if ($commodity->harvest_period_days) {
                $open()->whereNull('estimated_harvest_end_date')->whereNotNull('estimated_harvest_date')
                    ->update(['estimated_harvest_end_date' => DB::raw($this->addDays('estimated_harvest_date', (int) $commodity->harvest_period_days))]);
            }
        }
    }

    public function down(): void
    {
        // Hanya mengisi angka bawaan; tidak bisa dibedakan dari isian admin.
    }

    private function addDays(string $column, int $days): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "date({$column}, '+{$days} days')"
            : "DATE_ADD({$column}, INTERVAL {$days} DAY)";
    }
};
