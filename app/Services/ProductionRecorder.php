<?php

namespace App\Services;

use App\Enums\ActivityAction;
use App\Enums\HarvestOutcome;
use App\Enums\InputType;
use App\Enums\SectorType;
use App\Models\ActivityLog;
use App\Models\Commodity;
use App\Models\Harvest;
use App\Models\Production;
use App\Models\RecipientCategory;
use App\Models\Sector;
use App\Support\Format;
use App\Support\ImageStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pencatatan siklus produksi dari dashboard pengelola (tanam → panen).
 *
 * Alur sama dengan aplikasi CodeIgniter lama: data tanam dicatat dulu, lalu
 * "data panen" diisi terpisah. Jumlah panen = total seluruh penyaluran
 * (konsumsi pribadi + dibagikan + dijual), sesuai perubahan terakhir di
 * aplikasi lama.
 *
 * Satu data tanam bisa dipanen berkali-kali (cabai, tomat, pohon buah): tiap
 * kali panen satu baris harvests, termasuk catatan gagal panen. Kolom
 * harvest_* di productions adalah ringkasannya (refreshSummary()).
 *
 * Setiap pencatatan masuk ke riwayat aktivitas (activity_logs) atas nama akun
 * yang login, untuk memantau kinerja petugas.
 */
class ProductionRecorder
{
    /** @param  array<string, mixed>  $data  hasil ProductionRequest::validated() */
    public function create(SectorType $sector, array $data): Production
    {
        return DB::transaction(function () use ($sector, $data) {
            $production = Production::create($this->productionAttributes($sector, $data));
            $this->syncSectorDetails($sector, $production, $data);
            ActivityLog::record(ActivityAction::PlantingCreated, $sector, $production, $this->plantingDetail($sector, $production));

            return $production;
        });
    }

    /** @param  array<string, mixed>  $data  hasil ProductionRequest::validated() */
    public function update(SectorType $sector, Production $production, array $data): Production
    {
        return DB::transaction(function () use ($sector, $production, $data) {
            $production->update($this->productionAttributes($sector, $data, $production));
            $this->syncSectorDetails($sector, $production, $data);
            ActivityLog::record(ActivityAction::PlantingUpdated, $sector, $production, $this->plantingDetail($sector, $production));

            return $production;
        });
    }

    /**
     * Simpan satu kali panen (baru bila $harvest null), lalu perbarui ringkasan
     * panen di data tanamnya.
     *
     * @param  array<string, mixed>  $data  hasil HarvestRequest::validated()
     */
    public function recordHarvest(SectorType $sector, Production $production, array $data, ?UploadedFile $photo, ?Harvest $harvest = null): Harvest
    {
        $newImage = $photo ? ImageStore::store($photo, Production::IMAGE_DIRECTORY) : null;
        $oldImage = $harvest?->image;
        $action = $harvest === null ? ActivityAction::HarvestRecorded : ActivityAction::HarvestUpdated;
        $harvest ??= new Harvest(['production_id' => $production->id]);

        try {
            DB::transaction(function () use ($sector, $production, $data, $newImage, $action, $harvest) {
                $outcome = HarvestOutcome::tryFrom($data['outcome'] ?? '') ?? HarvestOutcome::Normal;
                $totalLoss = $outcome === HarvestOutcome::TotalLoss;

                $harvest->fill([
                    'harvest_date' => $data['harvest_date'],
                    'head_count' => $sector->tracksHeadCount() && ! $totalLoss ? ($data['harvest_head_count'] ?? null) : null,
                    'selling_price' => $totalLoss ? null : ($data['selling_price'] ?? null),
                    'outcome' => $outcome,
                    'loss_cause' => $outcome->isLoss() ? $data['loss_cause'] : null,
                    'lost_quantity' => $outcome->isLoss() ? self::nullableNumber($data['lost_quantity'] ?? null) : null,
                    'notes' => $data['notes'] ?? null,
                ]);

                if ($newImage) {
                    $harvest->image = $newImage;
                }

                $harvest->save();

                if ($totalLoss) {
                    // Tidak ada hasil yang bisa dimanfaatkan → tidak ada penyaluran.
                    $harvest->distributions()->delete();
                } else {
                    $this->syncDistributions($sector, $harvest, $data['distributions'] ?? []);
                }

                $harvest->update(['quantity' => round((float) $harvest->distributions()->sum('quantity'), 3)]);

                if ($sector->tracksFertilizer()) {
                    $this->syncInput($production, InputType::Fertilizer, $data['fertilizer'] ?? []);
                }

                if (array_key_exists('harvest_completed', $data)) {
                    $production->harvest_completed = (bool) $data['harvest_completed'];
                }

                $this->refreshSummary($production);
                ActivityLog::record($action, $sector, $production, $this->harvestDetail($sector, $production, $harvest));
            });
        } catch (\Throwable $e) {
            ImageStore::delete($newImage, Production::IMAGE_DIRECTORY);

            throw $e;
        }

        if ($newImage && $oldImage && $oldImage !== $newImage) {
            ImageStore::delete($oldImage, Production::IMAGE_DIRECTORY);
        }

        return $harvest;
    }

    public function deleteHarvest(SectorType $sector, Harvest $harvest): void
    {
        $production = $harvest->production;
        $image = $harvest->image;

        DB::transaction(function () use ($sector, $production, $harvest) {
            ActivityLog::record(ActivityAction::HarvestDeleted, $sector, $production, $this->harvestDetail($sector, $production, $harvest));
            // Penyalurannya ikut terhapus (cascadeOnDelete).
            $harvest->delete();
            $this->refreshSummary($production);
        });

        ImageStore::delete($image, Production::IMAGE_DIRECTORY);
    }

    public function delete(SectorType $sector, Production $production): void
    {
        $images = $production->harvests()->whereNotNull('image')->pluck('image')
            ->push($production->image)->filter()->unique();

        DB::transaction(function () use ($sector, $production) {
            ActivityLog::record(ActivityAction::ProductionDeleted, $sector, $production, $this->plantingDetail($sector, $production));
            // harvests, distributions, production_inputs, dan detail ikut terhapus (cascadeOnDelete).
            $production->delete();
        });

        $images->each(fn (string $image) => ImageStore::delete($image, Production::IMAGE_DIRECTORY));
    }

    /** Tandai tanaman selesai berproduksi (tidak dipanen lagi), atau buka lagi. */
    public function setHarvestCompleted(SectorType $sector, Production $production, bool $completed): void
    {
        DB::transaction(function () use ($sector, $production, $completed) {
            $production->update(['harvest_completed' => $completed]);
            ActivityLog::record(ActivityAction::HarvestUpdated, $sector, $production, $completed ? 'Ditandai selesai' : 'Dibuka lagi: masih dipanen');
        });
    }

    /**
     * Salin ringkasan semua panen ke data tanam: panen pertama & terakhir,
     * jumlah panen, total hasil/ekor/harga, kondisi, dan foto terbaru.
     */
    public function refreshSummary(Production $production): void
    {
        $summary = $production->harvests()->toBase()
            ->selectRaw('COUNT(*) AS harvest_count, MIN(harvest_date) AS first_date, MAX(harvest_date) AS last_date')
            ->selectRaw('SUM(quantity) AS quantity, SUM(head_count) AS heads, SUM(selling_price) AS price')
            ->selectRaw('SUM(CASE WHEN outcome = ? THEN 1 ELSE 0 END) AS total_losses', [HarvestOutcome::TotalLoss->value])
            ->selectRaw('SUM(CASE WHEN outcome <> ? THEN 1 ELSE 0 END) AS losses', [HarvestOutcome::Normal->value])
            ->first();

        $count = (int) $summary->harvest_count;
        $outcome = match (true) {
            $count === 0 => null,
            (int) $summary->total_losses === $count => HarvestOutcome::TotalLoss,
            (int) $summary->losses > 0 => HarvestOutcome::PartialLoss,
            default => HarvestOutcome::Normal,
        };

        $production->fill([
            'harvest_count' => $count,
            'harvest_date' => $count ? substr((string) $summary->first_date, 0, 10) : null,
            'last_harvest_date' => $count ? substr((string) $summary->last_date, 0, 10) : null,
            'harvest_quantity' => $count ? round((float) $summary->quantity, 3) : null,
            'harvest_head_count' => $summary->heads,
            'selling_price' => $summary->price !== null ? (int) $summary->price : null,
            'harvest_outcome' => $outcome,
            'harvest_completed' => $count > 0 && $production->harvest_completed,
            'image' => $production->harvests()->whereNotNull('image')
                ->orderByDesc('harvest_date')->orderByDesc('id')->value('image'),
        ])->save();
    }

    /**
     * Perkiraan tanggal panen = tanggal tanam + durasi tanam komoditas; juga
     * perkiraan akhir panen = panen pertama + lama masa panen.
     */
    public static function estimateHarvestDate(?string $startDate, ?int $growingDays): ?string
    {
        if (! $startDate || ! $growingDays) {
            return null;
        }

        return Carbon::parse($startDate)->addDays($growingDays)->toDateString();
    }

    /**
     * Keterangan riwayat panen, mis. "8,5 kg", "Panen ke-2 · 8,5 kg",
     * atau "Gagal total (banjir)".
     */
    private function harvestDetail(SectorType $sector, Production $production, Harvest $harvest): string
    {
        $parts = [];
        $number = $production->harvests()->chronological()->pluck('id')->search($harvest->id) + 1;

        if ($production->harvest_count > 1 || $number > 1) {
            $parts[] = strtolower($sector->harvestTerm()) === 'panen' ? "Panen ke-{$number}" : "Produksi ke-{$number}";
        }

        if ($harvest->outcome !== HarvestOutcome::TotalLoss) {
            $unit = Sector::query()->where('code', $sector->code())->value('harvest_unit');
            $parts[] = Format::quantity($harvest->quantity, $unit);
        }

        if ($loss = $harvest->lossSummary()) {
            $parts[] = $harvest->outcome === HarvestOutcome::TotalLoss ? $loss : lcfirst($loss);
        }

        return Str::limit(implode(' · ', $parts), 150, '…');
    }

    /** Keterangan riwayat, mis. "120 tanaman". */
    private function plantingDetail(SectorType $sector, Production $production): ?string
    {
        return $production->initial_quantity !== null
            ? Format::quantity($production->initial_quantity, $sector->initialQuantityUnit())
            : null;
    }

    private function productionAttributes(SectorType $sector, array $data, ?Production $production = null): array
    {
        $commodity = Commodity::query()->findOrFail($data['commodity_id'], ['id', 'growing_days', 'multi_harvest', 'estimated_harvest_count', 'harvest_period_days']);

        // Jenis panen otomatis mengikuti komoditas; setelah mulai dipanen tidak berubah lagi.
        $repeated = $sector->allowsMultipleHarvests() && ($production?->harvest_count > 0
            ? $production->multi_harvest
            : $commodity->multi_harvest);

        $attributes = [
            'farmer_group_id' => $data['farmer_group_id'],
            'commodity_id' => $data['commodity_id'],
            'planting_category' => $sector->plantingCategories() ? $data['planting_category'] : null,
            'start_date' => $data['start_date'],
            'initial_quantity' => $sector->initialQuantityLabel() ? $data['initial_quantity'] : null,
            'notes' => $data['notes'] ?? null,
            'multi_harvest' => $repeated,
            // Tidak dikirim → angka bawaan komoditas; dikosongkan → tidak diketahui.
            'estimated_harvest_count' => $repeated
                ? (array_key_exists('estimated_harvest_count', $data) ? $data['estimated_harvest_count'] : $commodity->estimated_harvest_count)
                : null,
        ];

        if ($sector->tracksHarvestEstimate()) {
            $attributes['estimated_harvest_quantity'] = $data['estimated_harvest_quantity'];
            $attributes['estimated_harvest_date'] = $data['estimated_harvest_date']
                ?? self::estimateHarvestDate($data['start_date'], $commodity->growing_days);
            // Dipanen beberapa kali: tanggal di atas = panen pertama, ini = perkiraan panen terakhir.
            $attributes['estimated_harvest_end_date'] = $repeated
                ? ($data['estimated_harvest_end_date'] ?? self::estimateHarvestDate($attributes['estimated_harvest_date'], $commodity->harvest_period_days))
                : null;
        }

        return $attributes;
    }

    private function syncSectorDetails(SectorType $sector, Production $production, array $data): void
    {
        if ($sector === SectorType::ProcessedProduct) {
            $production->processedProductDetail()->updateOrCreate([], [
                'base_ingredient' => $data['base_ingredient'] ?? null,
                'brand' => $data['brand'] ?? null,
                'recipe' => $data['recipe'] ?? null,
                'pirt_permit' => $data['pirt_permit'] ?? null,
                'halal_permit' => $data['halal_permit'] ?? null,
                'lab_test' => $data['lab_test'] ?? null,
            ]);
        }

        if ($sector === SectorType::Nursery) {
            $production->seedlingDetail()->updateOrCreate([], ['origin' => $data['origin'] ?? null]);
        }

        if ($sector->tracksFeed()) {
            $this->syncInput($production, InputType::Feed, $data['feed'] ?? []);
        }
    }

    /**
     * Satu catatan pakan/pupuk per siklus (seperti form lama). Dihapus bila
     * semua isian dikosongkan.
     *
     * @param  array{name?: ?string, quantity?: ?string, applied_date?: ?string}  $values
     */
    private function syncInput(Production $production, InputType $type, array $values): void
    {
        $values = array_intersect_key($values, array_flip(['name', 'quantity', 'applied_date']));
        $existing = $production->inputs()->where('type', $type)->orderBy('id')->first();

        if (array_filter($values, fn ($v) => $v !== null && $v !== '') === []) {
            $existing?->delete();

            return;
        }

        $existing
            ? $existing->update($values)
            : $production->inputs()->create($values + ['type' => $type]);
    }

    /**
     * Simpan penyaluran satu kali panen per kategori. Kategori yang tidak ada di
     * form sektor ini (mis. rekap data lama) dibiarkan apa adanya; kategori form
     * yang dikosongkan dihapus.
     *
     * @param  array<string, array{quantity?: ?string, household_count?: ?string, person_count?: ?string}>  $rows
     */
    private function syncDistributions(SectorType $sector, Harvest $harvest, array $rows): void
    {
        $categories = RecipientCategory::query()
            ->whereIn('code', $sector->recipientCategoryCodes())
            ->pluck('id', 'code');

        foreach ($categories as $code => $categoryId) {
            $row = $rows[$code] ?? [];
            $values = [
                'quantity' => self::nullableNumber($row['quantity'] ?? null),
                'household_count' => self::nullableNumber($row['household_count'] ?? null),
                'person_count' => self::nullableNumber($row['person_count'] ?? null),
            ];

            if (array_filter($values, fn ($v) => $v !== null && (float) $v > 0) === []) {
                $harvest->distributions()->where('recipient_category_id', $categoryId)->delete();

                continue;
            }

            $harvest->distributions()->updateOrCreate(
                ['recipient_category_id' => $categoryId],
                $values + ['production_id' => $harvest->production_id],
            );
        }
    }

    private static function nullableNumber(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}
