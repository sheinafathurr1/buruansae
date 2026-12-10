<?php

namespace App\Models;

use App\Enums\HarvestOutcome;
use App\Enums\PlantingCategory;
use App\Enums\SectorType;
use App\Support\ImageStore;
use App\Support\PublicDataCache;
use Database\Factories\ProductionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Satu siklus produksi (semua sektor): data tanam + ringkasan panennya.
 *
 * Tiap kali panen tersimpan di harvests. Kolom harvest_* di sini adalah
 * ringkasannya (panen pertama, total hasil, foto terbaru, dst.) yang diperbarui
 * oleh ProductionRecorder::refreshSummary().
 *
 * multi_harvest: jenis panen, otomatis mengikuti komoditasnya saat data tanam
 * dicatat (dan tetap setelah mulai dipanen). Sekali panen berarti panen pertama
 * langsung menutup siklus; beberapa kali panen (cabai, tomat, pohon buah) terus
 * bisa dicatat panennya sampai ditandai selesai. estimated_harvest_count =
 * perkiraan berapa kali panen dan estimated_harvest_end_date = perkiraan akhir
 * panen (terisi dari komoditas, boleh disesuaikan). Untuk yang dipanen beberapa
 * kali, estimated_harvest_date adalah perkiraan panen pertama.
 */
class Production extends Model
{
    /** @use HasFactory<ProductionFactory> */
    use HasFactory;

    /** Folder foto hasil panen di disk "public". */
    public const IMAGE_DIRECTORY = 'images/panen';

    protected $fillable = [
        'farmer_group_id', 'commodity_id', 'planting_category', 'start_date', 'initial_quantity',
        'estimated_harvest_date', 'estimated_harvest_end_date', 'estimated_harvest_quantity', 'harvest_date', 'harvest_quantity',
        'harvest_head_count', 'harvest_count', 'last_harvest_date', 'harvest_completed', 'harvest_outcome',
        'multi_harvest', 'estimated_harvest_count', 'selling_price', 'notes', 'image',
    ];

    protected function casts(): array
    {
        return [
            'planting_category' => PlantingCategory::class,
            'start_date' => 'date',
            'estimated_harvest_date' => 'date',
            'estimated_harvest_end_date' => 'date',
            'harvest_date' => 'date',
            'initial_quantity' => 'decimal:2',
            'estimated_harvest_quantity' => 'decimal:3',
            'harvest_quantity' => 'decimal:3',
            'harvest_head_count' => 'decimal:2',
            'harvest_count' => 'integer',
            'last_harvest_date' => 'date',
            'harvest_completed' => 'boolean',
            'harvest_outcome' => HarvestOutcome::class,
            'multi_harvest' => 'boolean',
            'estimated_harvest_count' => 'integer',
            'selling_price' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // Jejak pencatat: diisi dari akun yang login (kosong untuk impor/seed).
        static::creating(function (Production $production) {
            $production->created_by ??= Auth::id();
            $production->updated_by ??= Auth::id();
        });
        static::updating(function (Production $production) {
            if (Auth::check()) {
                $production->updated_by = Auth::id();
            }
        });
        static::saved(fn () => PublicDataCache::flush());
        static::deleted(fn () => PublicDataCache::flush());
    }

    public function farmerGroup(): BelongsTo
    {
        return $this->belongsTo(FarmerGroup::class);
    }

    public function commodity(): BelongsTo
    {
        return $this->belongsTo(Commodity::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Semua kali panen; urutkan dengan ->chronological() (tanpa urutan bawaan supaya aman untuk agregat). */
    public function harvests(): HasMany
    {
        return $this->hasMany(Harvest::class);
    }

    /** Penyaluran dari semua kali panen. */
    public function distributions(): HasMany
    {
        return $this->hasMany(Distribution::class);
    }

    public function inputs(): HasMany
    {
        return $this->hasMany(ProductionInput::class);
    }

    public function processedProductDetail(): HasOne
    {
        return $this->hasOne(ProcessedProductDetail::class);
    }

    public function seedlingDetail(): HasOne
    {
        return $this->hasOne(SeedlingDetail::class);
    }

    /** Data produksi milik kelompok yang boleh dikelola $user. */
    public function scopeManagedBy(Builder $query, User $user): void
    {
        if (! $user->isAdmin()) {
            $query->whereIn($query->qualifyColumn('farmer_group_id'), $user->assignedGroupIdsQuery());
        }
    }

    /** Production::inSector('SAYUR')->get() */
    public function scopeInSector(Builder $query, string $sectorCode): void
    {
        $query->whereHas('commodity.sector', fn (Builder $q) => $q->where('code', $sectorCode));
    }

    /** Production::harvestedBetween('2025-01-01', '2025-12-31')->get() */
    public function scopeHarvestedBetween(Builder $query, string $from, string $to): void
    {
        $query->whereBetween('harvest_date', [$from, $to]);
    }

    /**
     * 'harvested' (sudah panen & selesai), 'ongoing' (sudah panen, masih akan
     * dipanen lagi), 'late' (terlambat panen), atau 'pending' (belum panen).
     */
    public function status(?Carbon $today = null): string
    {
        if ($this->harvest_date !== null) {
            return $this->harvest_completed ? 'harvested' : 'ongoing';
        }

        $today ??= Carbon::today();

        return $this->estimated_harvest_date?->lt($today) ? 'late' : 'pending';
    }

    /** Bisa dipanen beberapa kali: jenis panennya "beberapa kali" dan sektornya mengizinkan. */
    public function harvestsRepeatedly(SectorType $sector): bool
    {
        return $sector->allowsMultipleHarvests() && $this->multi_harvest;
    }

    /** Masih boleh mencatat panen baru (panen pertama, atau panen berikutnya untuk tanaman yang dipanen beberapa kali). */
    public function acceptsNewHarvest(SectorType $sector): bool
    {
        return (int) $this->harvest_count === 0 || $this->harvestsRepeatedly($sector);
    }

    /** Panen ke-$number sudah mencapai perkiraan berapa kali panen. */
    public function reachesEstimatedHarvests(int $number): bool
    {
        return $this->estimated_harvest_count !== null && $number >= $this->estimated_harvest_count;
    }

    /** Masih dipanen padahal perkiraan akhir panen sudah lewat. */
    public function harvestPeriodEnded(?Carbon $today = null): bool
    {
        return $this->estimated_harvest_end_date?->lt($today ?? Carbon::today()) ?? false;
    }

    /** Ekspresi SQL "kolom tanggal + N hari" untuk MariaDB/MySQL & SQLite. */
    public static function addDaysExpression(string $column, int $days): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "date({$column}, '+{$days} days')"
            : "DATE_ADD({$column}, INTERVAL {$days} DAY)";
    }

    /** URL foto hasil panen, atau null bila belum ada foto atau filenya tidak ada. */
    protected function imageUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => ImageStore::url($this->image, self::IMAGE_DIRECTORY));
    }

    /** Belum dipanen (tanggal panen belum diisi). */
    public function scopeNotHarvested(Builder $query): void
    {
        $query->whereNull('harvest_date');
    }
}
