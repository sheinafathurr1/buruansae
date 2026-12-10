<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Jenis panen per data tanam: sekali panen (bayam, kangkung) atau beberapa
 * kali panen dalam satu siklus (cabai, tomat, pohon buah). Dipilih saat data
 * tanam dicatat; pilihan awalnya mengikuti tanda "Dipanen berkali-kali" di
 * komoditas.
 *
 * Data yang sudah ada mengikuti komoditasnya. Data tanam yang sudah dipanen
 * lebih dari sekali, atau sedang "masih dipanen", selalu menjadi beberapa
 * kali panen agar tetap bisa dicatat panen berikutnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productions', function (Blueprint $table) {
            $table->boolean('multi_harvest')->default(false)->after('harvest_outcome');
        });

        DB::table('productions')
            ->whereIn('commodity_id', DB::table('commodities')->where('multi_harvest', true)->select('id'))
            ->update(['multi_harvest' => true]);

        DB::table('productions')
            ->where(fn ($query) => $query
                ->where('harvest_count', '>', 1)
                ->orWhere(fn ($q) => $q->where('harvest_count', '>', 0)->where('harvest_completed', false)))
            ->update(['multi_harvest' => true]);
    }

    public function down(): void
    {
        Schema::table('productions', function (Blueprint $table) {
            $table->dropColumn('multi_harvest');
        });
    }
};
