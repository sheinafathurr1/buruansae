<?php

namespace App\Http\Controllers\Admin;

use App\Enums\InputType;
use App\Enums\SectorType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\HarvestRequest;
use App\Models\Harvest;
use App\Models\Production;
use App\Models\RecipientCategory;
use App\Models\Sector;
use App\Services\ProductionRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Data panen (atau "produksi" untuk olahan hasil) satu data tanam: daftar
 * tiap kali panen, form panen, dan status selesai/masih dipanen.
 */
class HarvestController extends Controller
{
    public function __construct(private readonly ProductionRecorder $recorder) {}

    public function index(SectorType $sector, Production $production): View
    {
        ProductionController::ensureBelongsToSector($sector, $production);
        Gate::authorize('update', $production);

        $this->loadPlanting($production)->load([
            'harvests' => fn ($q) => $q->chronological(),
            'harvests.distributions.recipientCategory',
            'harvests.creator:id,name',
        ]);
        // Dipakai HarvestPolicy (@can per baris) tanpa query tambahan.
        $production->harvests->each->setRelation('production', $production);

        return view('admin.productions.harvests', [
            'sector' => $sector,
            'unit' => $this->unit($sector),
            'production' => $production,
            'harvests' => $production->harvests,
        ]);
    }

    public function create(SectorType $sector, Production $production): View|RedirectResponse
    {
        ProductionController::ensureBelongsToSector($sector, $production);
        Gate::authorize('update', $production);

        if (! $production->acceptsNewHarvest($sector)) {
            return $this->singleHarvestRedirect($sector, $production);
        }

        return $this->form($sector, $production, new Harvest);
    }

    public function store(HarvestRequest $request, SectorType $sector, Production $production): RedirectResponse
    {
        ProductionController::ensureBelongsToSector($sector, $production);

        if (! $production->acceptsNewHarvest($sector)) {
            return $this->singleHarvestRedirect($sector, $production);
        }

        $this->recorder->recordHarvest($sector, $production, $request->validated(), $request->file('photo'));

        return $this->afterSave($sector, $production);
    }

    public function edit(SectorType $sector, Production $production, Harvest $harvest): View
    {
        $this->ensureBelongsTo($sector, $production, $harvest);
        Gate::authorize('update', $harvest);

        return $this->form($sector, $production, $harvest->load('distributions'));
    }

    public function update(HarvestRequest $request, SectorType $sector, Production $production, Harvest $harvest): RedirectResponse
    {
        $this->ensureBelongsTo($sector, $production, $harvest);

        $this->recorder->recordHarvest($sector, $production, $request->validated(), $request->file('photo'), $harvest);

        return $this->afterSave($sector, $production);
    }

    public function destroy(SectorType $sector, Production $production, Harvest $harvest): RedirectResponse
    {
        $this->ensureBelongsTo($sector, $production, $harvest);
        Gate::authorize('delete', $harvest);

        $this->recorder->deleteHarvest($sector, $harvest);

        return redirect()
            ->route('admin.productions.harvest.index', [$sector, $production])
            ->with('success', 'Catatan '.strtolower($sector->harvestTerm()).' berhasil dihapus.');
    }

    /** Tandai selesai (tidak dipanen lagi) atau buka lagi. */
    public function complete(Request $request, SectorType $sector, Production $production): RedirectResponse
    {
        ProductionController::ensureBelongsToSector($sector, $production);
        Gate::authorize('update', $production);
        abort_unless($production->harvestsRepeatedly($sector) && $production->harvest_count > 0, 404);

        $completed = $request->boolean('completed');
        $this->recorder->setHarvestCompleted($sector, $production, $completed);

        return back()->with('success', $completed
            ? 'Ditandai selesai: tanaman ini tidak dipanen lagi.'
            : 'Dibuka lagi: panen berikutnya bisa dicatat.');
    }

    private function form(SectorType $sector, Production $production, Harvest $harvest): View
    {
        $this->loadPlanting($production)->load('inputs');

        $categories = RecipientCategory::query()
            ->whereIn('code', $sector->recipientCategoryCodes())
            ->orderBy('sort_order')
            ->get(['id', 'code', 'name']);

        // Panen ke-berapa: urutan tanggal untuk catatan lama, berikutnya untuk catatan baru.
        $number = $harvest->exists
            ? $production->harvests()->chronological()->pluck('id')->search($harvest->id) + 1
            : $production->harvest_count + 1;

        return view('admin.productions.harvest', [
            'sector' => $sector,
            'unit' => $this->unit($sector),
            'production' => $production,
            'harvest' => $harvest,
            'number' => $number,
            'categories' => $categories,
            'distributions' => $harvest->exists ? $harvest->distributions->keyBy('recipient_category_id') : new Collection,
            'fertilizer' => $production->inputs->first(fn ($input) => $input->type === InputType::Fertilizer),
        ]);
    }

    /**
     * Masih akan dipanen lagi → kembali ke daftar panennya; selesai → ke daftar
     * data sektor seperti alur lama.
     */
    private function afterSave(SectorType $sector, Production $production): RedirectResponse
    {
        $term = strtolower($sector->harvestTerm());

        if (! $production->harvest_completed) {
            return redirect()
                ->route('admin.productions.harvest.index', [$sector, $production])
                ->with('success', "Data {$term} tersimpan. Catat {$term} berikutnya di sini setiap kali dipanen lagi.");
        }

        return redirect()
            ->route('admin.productions.index', ['sector' => $sector, 'status' => 'harvested'])
            ->with('success', "Data {$term} berhasil disimpan.")
            ->with('highlight', $production->id);
    }

    /** Sekali panen dan panennya sudah dicatat: arahkan ke daftar panennya. */
    private function singleHarvestRedirect(SectorType $sector, Production $production): RedirectResponse
    {
        $term = strtolower($sector->harvestTerm());
        $message = $sector->allowsMultipleHarvests()
            ? "Data tanam ini sekali {$term} dan {$term}nya sudah dicatat. Bila tanaman ini dipanen lagi, ubah jenis {$term} di data tanam menjadi \"Beberapa kali {$term}\"."
            : "Data {$term} untuk data ini sudah dicatat; ubah catatan yang ada bila perlu.";

        return redirect()
            ->route('admin.productions.harvest.index', [$sector, $production])
            ->with('warning', $message);
    }

    private function loadPlanting(Production $production): Production
    {
        return $production->load([
            'commodity:id,name,multi_harvest',
            'farmerGroup' => fn ($q) => $q->withTrashed()->select('id', 'name', 'rw', 'village_id'),
            'farmerGroup.village:id,name,district_id',
            'farmerGroup.village.district:id,name',
        ]);
    }

    private function unit(SectorType $sector): ?string
    {
        return Sector::query()->where('code', $sector->code())->value('harvest_unit');
    }

    private function ensureBelongsTo(SectorType $sector, Production $production, Harvest $harvest): void
    {
        ProductionController::ensureBelongsToSector($sector, $production);
        abort_unless($harvest->production_id === $production->id, 404);
    }
}
