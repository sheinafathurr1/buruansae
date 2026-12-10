<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Masa panen untuk tanaman yang dipanen beberapa kali:
 * - commodities.harvest_period_days: lama dari panen pertama sampai panen
 *   terakhir (mis. cabai ± 90 hari);
 * - productions.estimated_harvest_end_date: perkiraan akhir panen = perkiraan
 *   panen pertama + masa panen; dihitung otomatis dan boleh diubah.
 *
 * Sayuran yang umum dipanen berulang langsung mendapat angka bawaan (berapa
 * kali panen & masa panen) bila belum diisi admin. Angkanya perkiraan kasar
 * untuk pekarangan dan bisa diubah di menu Komoditas. Buah tidak diisi karena
 * sangat beragam (melon vs pohon buah).
 */
return new class extends Migration
{
    /** nama => [berapa kali panen, masa panen (hari)]; cocok persis atau "NAMA ..." */
    private const VEGETABLE_DEFAULTS = [
        'CABAI' => [12, 90], 'CABE' => [12, 90],
        'TOMAT' => [10, 45],
        'TERONG' => [12, 60], 'TERUNG' => [12, 60],
        'KACANG PANJANG' => [10, 30],
        'BUNCIS' => [7, 21],
        'MENTIMUN' => [8, 25], 'TIMUN' => [8, 25],
        'PARE' => [10, 45],
        'OKRA' => [15, 45],
        'PAPRIKA' => [6, 60],
        'KECIPIR' => [10, 60],
        'LABU SIAM' => [12, 120],
    ];

    public function up(): void
    {
        Schema::table('commodities', function (Blueprint $table) {
            $table->unsignedSmallInteger('harvest_period_days')->nullable()->after('estimated_harvest_count');
        });

        Schema::table('productions', function (Blueprint $table) {
            $table->date('estimated_harvest_end_date')->nullable()->after('estimated_harvest_date');
        });

        $vegetables = DB::table('sectors')->where('code', 'SAYUR')->value('id');

        foreach (self::VEGETABLE_DEFAULTS as $name => [$count, $days]) {
            $commodities = fn () => DB::table('commodities')
                ->where('sector_id', $vegetables ?? 0)
                ->where('multi_harvest', true)
                ->where(fn (Builder $q) => $q->where('name', $name)->orWhere('name', 'like', $name.' %'));

            $commodities()->whereNull('estimated_harvest_count')->update(['estimated_harvest_count' => $count]);
            $commodities()->whereNull('harvest_period_days')->update(['harvest_period_days' => $days]);
        }

        // Data tanam beberapa kali panen yang masih berjalan ikut mendapat perkiraannya.
        $open = fn (int $commodityId) => DB::table('productions')
            ->where('commodity_id', $commodityId)
            ->where('multi_harvest', true)
            ->where('harvest_completed', false);

        $commodities = DB::table('commodities')
            ->where('multi_harvest', true)
            ->where(fn (Builder $q) => $q->whereNotNull('estimated_harvest_count')->orWhereNotNull('harvest_period_days'))
            ->get(['id', 'estimated_harvest_count', 'harvest_period_days']);

        foreach ($commodities as $commodity) {
            if ($commodity->estimated_harvest_count) {
                $open($commodity->id)->whereNull('estimated_harvest_count')
                    ->update(['estimated_harvest_count' => $commodity->estimated_harvest_count]);
            }

            if ($commodity->harvest_period_days) {
                $open($commodity->id)->whereNull('estimated_harvest_end_date')->whereNotNull('estimated_harvest_date')
                    ->update(['estimated_harvest_end_date' => DB::raw($this->addDays('estimated_harvest_date', (int) $commodity->harvest_period_days))]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('productions', function (Blueprint $table) {
            $table->dropColumn('estimated_harvest_end_date');
        });

        Schema::table('commodities', function (Blueprint $table) {
            $table->dropColumn('harvest_period_days');
        });
    }

    private function addDays(string $column, int $days): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "date({$column}, '+{$days} days')"
            : "DATE_ADD({$column}, INTERVAL {$days} DAY)";
    }
};
