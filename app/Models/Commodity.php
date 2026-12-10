<?php

namespace App\Models;

use App\Enums\SectorType;
use App\Support\ImageStore;
use Database\Factories\CommodityFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Komoditas.
 *
 * multi_harvest, estimated_harvest_count & harvest_period_days menentukan jenis
 * panen data tanamnya: sekali panen, atau beberapa kali panen dengan perkiraan
 * berapa kalinya dan lama masa panennya (panen pertama s.d. terakhir).
 */
class Commodity extends Model
{
    /** @use HasFactory<CommodityFactory> */
    use HasFactory;

    /** Folder gambar komoditas di disk "public" (sama dengan aplikasi lama: storage/images). */
    public const IMAGE_DIRECTORY = 'images';

    protected $fillable = ['sector_id', 'name', 'growing_days', 'multi_harvest', 'estimated_harvest_count', 'harvest_period_days', 'image'];

    protected function casts(): array
    {
        return [
            'growing_days' => 'integer',
            'multi_harvest' => 'boolean',
            'estimated_harvest_count' => 'integer',
            'harvest_period_days' => 'integer',
        ];
    }

    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class);
    }

    public function productions(): HasMany
    {
        return $this->hasMany(Production::class);
    }

    /** Data tanamnya dipanen beberapa kali (olahan hasil selalu sekali produksi). */
    public function harvestsRepeatedly(): bool
    {
        if (! $this->multi_harvest) {
            return false;
        }

        $code = $this->relationLoaded('sector') ? $this->sector?->code : Sector::query()->whereKey($this->sector_id)->value('code');

        return SectorType::fromCode((string) $code)?->allowsMultipleHarvests() ?? false;
    }

    /**
     * Samakan data tanam yang belum dipanen dengan jenis panen komoditas ini, dan
     * isi perkiraan berapa kali panen & akhir panen yang masih kosong pada siklus
     * yang berjalan. Yang sudah dipanen tidak diubah jenisnya. updated_at data
     * tanam tidak diubah.
     */
    public function syncOpenPlantings(): void
    {
        $repeated = $this->harvestsRepeatedly();

        $this->productions()->toBase()
            ->where('harvest_count', 0)
            ->update(['multi_harvest' => $repeated] + ($repeated ? [] : ['estimated_harvest_count' => null, 'estimated_harvest_end_date' => null]));

        $open = fn () => $this->productions()->toBase()->where('multi_harvest', true)->where('harvest_completed', false);

        if ($repeated && $this->estimated_harvest_count) {
            $open()->whereNull('estimated_harvest_count')->update(['estimated_harvest_count' => $this->estimated_harvest_count]);
        }

        if ($repeated && $this->harvest_period_days) {
            $open()->whereNull('estimated_harvest_end_date')->whereNotNull('estimated_harvest_date')->update([
                'estimated_harvest_end_date' => DB::raw(Production::addDaysExpression('estimated_harvest_date', $this->harvest_period_days)),
            ]);
        }
    }

    /** URL gambar komoditas, atau null bila belum ada gambar atau filenya tidak ada. */
    protected function imageUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => ImageStore::url($this->image, self::IMAGE_DIRECTORY));
    }
}
