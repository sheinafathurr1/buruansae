<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Panen bertahap & gagal panen.
 *
 * - harvests: satu baris per kali panen. Tanaman seperti cabai atau tomat
 *   dipanen berkali-kali dari satu kali tanam. Baris yang sama mencatat gagal
 *   panen: sebagian (hasil berkurang) atau total (tidak bisa dimanfaatkan).
 * - distributions.harvest_id: penyaluran milik panen yang mana.
 * - productions: kolom harvest_* tetap ada sebagai ringkasan semua panennya
 *   (harvest_date = panen pertama, harvest_quantity = total, image = foto
 *   terbaru), ditambah jumlah panen, tanggal panen terakhir, status selesai,
 *   dan ringkasan gagal panen. Diperbarui oleh App\Services\ProductionRecorder.
 * - commodities.multi_harvest: komoditas yang biasanya dipanen berkali-kali
 *   (pilihan awal "masih akan dipanen lagi" di form panen).
 *
 * Data panen yang sudah ada menjadi panen ke-1 dan ditandai selesai.
 */
return new class extends Migration
{
    /** Sayuran yang lazim dipanen berkali-kali. Semua komoditas buah juga ditandai. */
    private const MULTI_HARVEST_VEGETABLES = [
        'CABAI', 'CABE', 'TOMAT', 'TERONG', 'TERUNG', 'KACANG PANJANG', 'BUNCIS', 'MENTIMUN', 'TIMUN',
        'PARE', 'OKRA', 'PAPRIKA', 'KECIPIR', 'LABU SIAM',
    ];

    public function up(): void
    {
        Schema::create('harvests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_id')->constrained()->cascadeOnUpdate()->cascadeOnDelete();
            $table->date('harvest_date')->comment('tanggal panen / tanggal gagal panen');
            $table->decimal('quantity', 12, 3)->nullable()->comment('hasil yang dimanfaatkan = total penyaluran; satuan = sectors.harvest_unit');
            $table->decimal('head_count', 12, 2)->nullable()->comment('jumlah ekor (ikan/ternak)');
            $table->unsignedBigInteger('selling_price')->nullable();
            $table->string('outcome', 20)->default('normal')->comment('App\Enums\HarvestOutcome');
            $table->string('loss_cause', 20)->nullable()->comment('App\Enums\LossCause');
            $table->decimal('lost_quantity', 12, 3)->nullable()->comment('perkiraan hasil yang rusak/hilang');
            $table->string('notes', 500)->nullable();
            $table->string('image')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['production_id', 'harvest_date']);
            $table->index('harvest_date');
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE harvests ADD CONSTRAINT harvests_quantities_check CHECK (
                quantity >= 0 AND head_count >= 0 AND lost_quantity >= 0)');
        }

        // Indeks production_id tersendiri lebih dulu: indeks unik lama ikut menopang foreign key-nya.
        Schema::table('distributions', function (Blueprint $table) {
            $table->index('production_id');
        });
        Schema::table('distributions', function (Blueprint $table) {
            $table->dropUnique(['production_id', 'recipient_category_id']);
            $table->foreignId('harvest_id')->nullable()->after('production_id')->constrained()->cascadeOnUpdate()->cascadeOnDelete();
            $table->unique(['harvest_id', 'recipient_category_id']);
        });

        Schema::table('productions', function (Blueprint $table) {
            $table->unsignedSmallInteger('harvest_count')->default(0)->after('harvest_head_count')->comment('berapa kali dipanen');
            $table->date('last_harvest_date')->nullable()->after('harvest_count');
            $table->boolean('harvest_completed')->default(false)->after('last_harvest_date')->comment('selesai, tidak dipanen lagi');
            $table->string('harvest_outcome', 20)->nullable()->after('harvest_completed')->comment('ringkasan App\Enums\HarvestOutcome');
        });

        Schema::table('commodities', function (Blueprint $table) {
            $table->boolean('multi_harvest')->default(false)->after('growing_days')->comment('biasanya dipanen berkali-kali');
        });

        $this->moveExistingHarvests();
        $this->markMultiHarvestCommodities();
    }

    public function down(): void
    {
        // Penyaluran dari beberapa kali panen digabung per kategori supaya indeks unik lama bisa dipasang lagi.
        $duplicates = DB::table('distributions')
            ->select('production_id', 'recipient_category_id')
            ->selectRaw('MIN(id) AS keep_id, SUM(quantity) AS quantity, SUM(household_count) AS households, SUM(person_count) AS persons')
            ->groupBy('production_id', 'recipient_category_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $row) {
            DB::table('distributions')->where('id', $row->keep_id)
                ->update(['quantity' => $row->quantity, 'household_count' => $row->households, 'person_count' => $row->persons]);
            DB::table('distributions')
                ->where('production_id', $row->production_id)
                ->where('recipient_category_id', $row->recipient_category_id)
                ->where('id', '<>', $row->keep_id)
                ->delete();
        }

        Schema::table('distributions', function (Blueprint $table) {
            $table->dropForeign(['harvest_id']);
            $table->dropUnique(['harvest_id', 'recipient_category_id']);
        });
        Schema::table('distributions', function (Blueprint $table) {
            $table->dropColumn('harvest_id');
            $table->unique(['production_id', 'recipient_category_id']);
        });
        Schema::table('distributions', function (Blueprint $table) {
            $table->dropIndex(['production_id']);
        });

        Schema::dropIfExists('harvests');

        Schema::table('productions', function (Blueprint $table) {
            $table->dropColumn(['harvest_count', 'last_harvest_date', 'harvest_completed', 'harvest_outcome']);
        });

        Schema::table('commodities', function (Blueprint $table) {
            $table->dropColumn('multi_harvest');
        });
    }

    /**
     * Panen yang sudah tercatat → panen ke-1. Pencatatnya diambil dari riwayat
     * aktivitas "catat panen" pertama, atau pengubah terakhir data tersebut.
     */
    private function moveExistingHarvests(): void
    {
        DB::statement(<<<'SQL'
            INSERT INTO harvests
                (production_id, harvest_date, quantity, head_count, selling_price, outcome, image,
                 created_by, updated_by, created_at, updated_at)
            SELECT p.id, p.harvest_date, p.harvest_quantity, p.harvest_head_count, p.selling_price, 'normal', p.image,
                   COALESCE((SELECT a.user_id FROM activity_logs a
                             WHERE a.production_id = p.id AND a.action = 'harvest_recorded'
                             ORDER BY a.id LIMIT 1), p.updated_by),
                   p.updated_by, COALESCE(p.updated_at, p.created_at), COALESCE(p.updated_at, p.created_at)
            FROM productions p
            WHERE p.harvest_date IS NOT NULL
            ORDER BY p.id
            SQL);

        DB::statement(<<<'SQL'
            UPDATE distributions
            SET harvest_id = (SELECT h.id FROM harvests h WHERE h.production_id = distributions.production_id)
            WHERE harvest_id IS NULL
            SQL);

        DB::table('productions')->whereNotNull('harvest_date')->update([
            'harvest_count' => 1,
            'last_harvest_date' => DB::raw('harvest_date'),
            'harvest_completed' => true,
            'harvest_outcome' => 'normal',
        ]);
    }

    private function markMultiHarvestCommodities(): void
    {
        $sectors = DB::table('sectors')->whereIn('code', ['SAYUR', 'BUAH'])->pluck('id', 'code');

        DB::table('commodities')->where('sector_id', $sectors['BUAH'] ?? 0)->update(['multi_harvest' => true]);

        DB::table('commodities')
            ->where('sector_id', $sectors['SAYUR'] ?? 0)
            ->where(function ($query) {
                foreach (self::MULTI_HARVEST_VEGETABLES as $name) {
                    $query->orWhere('name', $name)->orWhere('name', 'like', $name.' %');
                }
            })
            ->update(['multi_harvest' => true]);
    }
};
