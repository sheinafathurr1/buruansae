<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Perkiraan berapa kali panen untuk tanaman yang dipanen beberapa kali:
 * - commodities.estimated_harvest_count: angka bawaan (mis. cabai ± 10×),
 *   diisi admin di menu Komoditas;
 * - productions.estimated_harvest_count: perkiraan per data tanam, terisi dari
 *   komoditas dan boleh disesuaikan.
 *
 * Jenis panen data tanam kini otomatis mengikuti komoditas. Data tanam yang
 * belum dipanen disamakan lagi dengan komoditasnya; yang sudah dipanen tetap.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commodities', function (Blueprint $table) {
            $table->unsignedSmallInteger('estimated_harvest_count')->nullable()->after('multi_harvest');
        });

        Schema::table('productions', function (Blueprint $table) {
            $table->unsignedSmallInteger('estimated_harvest_count')->nullable()->after('multi_harvest');
        });

        $processed = DB::table('sectors')->where('code', 'OLAHAN_HASIL')->value('id');

        DB::table('productions')
            ->where('harvest_count', 0)
            ->update(['multi_harvest' => DB::raw(
                '(SELECT CASE WHEN c.multi_harvest = 1 AND c.sector_id <> '.(int) $processed.' THEN 1 ELSE 0 END'
                .' FROM commodities c WHERE c.id = productions.commodity_id)'
            )]);
    }

    public function down(): void
    {
        Schema::table('productions', function (Blueprint $table) {
            $table->dropColumn('estimated_harvest_count');
        });

        Schema::table('commodities', function (Blueprint $table) {
            $table->dropColumn('estimated_harvest_count');
        });
    }
};
