<?php

namespace App\Models;

use App\Enums\HarvestOutcome;
use App\Enums\LossCause;
use App\Support\ImageStore;
use App\Support\PublicDataCache;
use Database\Factories\HarvestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

/**
 * Satu kali panen dari satu siklus tanam. Tanaman seperti cabai punya
 * beberapa baris; gagal panen juga dicatat di sini (outcome + loss_cause).
 * Ringkasannya disalin ke productions oleh ProductionRecorder::refreshSummary().
 */
class Harvest extends Model
{
    /** @use HasFactory<HarvestFactory> */
    use HasFactory;

    protected $fillable = [
        'production_id', 'harvest_date', 'quantity', 'head_count', 'selling_price',
        'outcome', 'loss_cause', 'lost_quantity', 'notes', 'image',
    ];

    protected $attributes = [
        'outcome' => 'normal',
    ];

    protected function casts(): array
    {
        return [
            'harvest_date' => 'date',
            'quantity' => 'decimal:3',
            'head_count' => 'decimal:2',
            'selling_price' => 'integer',
            'outcome' => HarvestOutcome::class,
            'loss_cause' => LossCause::class,
            'lost_quantity' => 'decimal:3',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Harvest $harvest) {
            $harvest->created_by ??= Auth::id();
            $harvest->updated_by ??= Auth::id();
        });
        static::updating(function (Harvest $harvest) {
            if (Auth::check()) {
                $harvest->updated_by = Auth::id();
            }
        });
        static::saved(fn () => PublicDataCache::flush());
        static::deleted(fn () => PublicDataCache::flush());
    }

    public function production(): BelongsTo
    {
        return $this->belongsTo(Production::class);
    }

    public function distributions(): HasMany
    {
        return $this->hasMany(Distribution::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Urutan panen ke-1, ke-2, dst. */
    public function scopeChronological(Builder $query): void
    {
        $query->orderBy('harvest_date')->orderBy('id');
    }

    /** URL foto, atau null bila belum ada foto atau filenya tidak ada. */
    protected function imageUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => ImageStore::url($this->image, Production::IMAGE_DIRECTORY));
    }

    /** Ringkasan gagal panen, mis. "Gagal sebagian (hama)". Null bila normal. */
    public function lossSummary(): ?string
    {
        if (! $this->outcome?->isLoss()) {
            return null;
        }

        return $this->outcome->label().($this->loss_cause ? ' ('.$this->loss_cause->shortLabel().')' : '');
    }
}
