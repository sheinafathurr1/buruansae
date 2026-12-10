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

/**
 * Komoditas.
 *
 * multi_harvest & estimated_harvest_count menentukan jenis panen data tanamnya:
 * sekali panen, atau beberapa kali panen dengan perkiraan berapa kalinya.
 */
class Commodity extends Model
{
    /** @use HasFactory<CommodityFactory> */
    use HasFactory;

    /** Folder gambar komoditas di disk "public" (sama dengan aplikasi lama: storage/images). */
    public const IMAGE_DIRECTORY = 'images';

    protected $fillable = ['sector_id', 'name', 'growing_days', 'multi_harvest', 'estimated_harvest_count', 'image'];

    protected function casts(): array
    {
        return [
            'growing_days' => 'integer',
            'multi_harvest' => 'boolean',
            'estimated_harvest_count' => 'integer',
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
     * isi perkiraan berapa kali panen yang masih kosong pada siklus yang berjalan.
     * Yang sudah dipanen tidak diubah jenisnya. updated_at data tanam tidak diubah.
     */
    public function syncOpenPlantings(): void
    {
        $repeated = $this->harvestsRepeatedly();

        $this->productions()->toBase()
            ->where('harvest_count', 0)
            ->update(['multi_harvest' => $repeated] + ($repeated ? [] : ['estimated_harvest_count' => null]));

        if ($repeated && $this->estimated_harvest_count) {
            $this->productions()->toBase()
                ->where('multi_harvest', true)
                ->where('harvest_completed', false)
                ->whereNull('estimated_harvest_count')
                ->update(['estimated_harvest_count' => $this->estimated_harvest_count]);
        }
    }

    /** URL gambar komoditas, atau null bila belum ada gambar atau filenya tidak ada. */
    protected function imageUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => ImageStore::url($this->image, self::IMAGE_DIRECTORY));
    }
}
