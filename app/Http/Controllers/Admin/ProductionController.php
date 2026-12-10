<?php

namespace App\Http\Controllers\Admin;

use App\Enums\HarvestOutcome;
use App\Enums\SectorType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ProductionRequest;
use App\Models\Commodity;
use App\Models\District;
use App\Models\FarmerGroup;
use App\Models\Production;
use App\Models\Sector;
use App\Models\User;
use App\Services\ProductionRecorder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * Data produksi per sektor (pengganti DataSayur, DataIkan, ... di aplikasi lama).
 * Staf hanya melihat & mengisi data kelompok binaannya (app/Policies/ProductionPolicy).
 */
class ProductionController extends Controller
{
    /** pending/late: belum panen; ongoing: sudah panen, masih dipanen lagi; harvested: selesai; failed: ada gagal panen. */
    public const STATUSES = ['all', 'pending', 'late', 'ongoing', 'harvested', 'failed'];

    public function __construct(private readonly ProductionRecorder $recorder) {}

    public function index(Request $request, SectorType $sector): View
    {
        $user = $request->user();
        $sectorModel = $this->sectorModel($sector);
        $today = Carbon::today()->toDateString();
        $status = in_array($request->query('status'), self::STATUSES, true) ? $request->query('status') : 'all';
        $search = trim((string) $request->query('q', ''));
        $commodityId = $request->integer('commodity') ?: null;
        $districtId = $request->integer('district') ?: null;

        $base = fn () => Production::query()
            ->managedBy($user)
            ->whereHas('commodity', fn (Builder $q) => $q->where('sector_id', $sectorModel->id))
            ->whereHas('farmerGroup', fn (Builder $q) => $q
                ->when($search !== '', fn ($q) => $q->where('name', 'like', "%{$search}%"))
                ->when($districtId, fn ($q, $id) => $q->whereHas('village', fn ($q) => $q->where('district_id', $id))))
            ->when($commodityId, fn ($q, $id) => $q->where('commodity_id', $id));

        $counts = $base()
            ->toBase()
            ->selectRaw('COUNT(*) AS total_count')
            ->selectRaw('SUM(CASE WHEN harvest_date IS NULL THEN 1 ELSE 0 END) AS pending_count')
            ->selectRaw('SUM(CASE WHEN harvest_date IS NULL AND estimated_harvest_date < ? THEN 1 ELSE 0 END) AS late_count', [$today])
            ->selectRaw('SUM(CASE WHEN harvest_date IS NOT NULL AND harvest_completed = 0 THEN 1 ELSE 0 END) AS ongoing_count')
            ->selectRaw('SUM(CASE WHEN harvest_date IS NOT NULL AND harvest_completed = 1 THEN 1 ELSE 0 END) AS harvested_count')
            ->selectRaw('SUM(CASE WHEN harvest_outcome IN (?, ?) THEN 1 ELSE 0 END) AS failed_count', [HarvestOutcome::PartialLoss->value, HarvestOutcome::TotalLoss->value])
            ->first();

        $productions = $base()
            ->when($status === 'pending', fn ($q) => $q->whereNull('harvest_date'))
            ->when($status === 'late', fn ($q) => $q->whereNull('harvest_date')->where('estimated_harvest_date', '<', $today))
            ->when($status === 'ongoing', fn ($q) => $q->whereNotNull('harvest_date')->where('harvest_completed', false))
            ->when($status === 'harvested', fn ($q) => $q->whereNotNull('harvest_date')->where('harvest_completed', true))
            ->when($status === 'failed', fn ($q) => $q->whereIn('harvest_outcome', [HarvestOutcome::PartialLoss, HarvestOutcome::TotalLoss]))
            ->with([
                'commodity:id,name',
                'farmerGroup:id,name,rw,village_id',
                'farmerGroup.village:id,name,district_id',
                'farmerGroup.village.district:id,name',
                'creator:id,name',
            ])
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return view('admin.productions.index', [
            'sector' => $sector,
            'unit' => $sectorModel->harvest_unit,
            'productions' => $productions,
            'counts' => [
                'all' => (int) $counts->total_count,
                'pending' => (int) $counts->pending_count,
                'late' => (int) $counts->late_count,
                'ongoing' => (int) $counts->ongoing_count,
                'harvested' => (int) $counts->harvested_count,
                'failed' => (int) $counts->failed_count,
            ],
            'status' => $status,
            'search' => $search,
            'commodityId' => $commodityId,
            'districtId' => $districtId,
            'commodities' => Commodity::query()->where('sector_id', $sectorModel->id)->orderBy('name')->get(['id', 'name']),
            'districts' => District::query()->withGroupsManagedBy($user)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function create(Request $request, SectorType $sector): View
    {
        Gate::authorize('create', Production::class);

        return $this->form($request->user(), $sector, new Production);
    }

    public function store(ProductionRequest $request, SectorType $sector): RedirectResponse
    {
        $production = $this->recorder->create($sector, $request->validated());

        return redirect()
            ->route('admin.productions.index', $sector)
            ->with('success', 'Data '.strtolower($sector->label()).' berhasil ditambahkan.')
            ->with('highlight', $production->id);
    }

    public function edit(Request $request, SectorType $sector, Production $production): View
    {
        $this->ensureBelongsToSector($sector, $production);
        Gate::authorize('update', $production);

        return $this->form($request->user(), $sector, $production->load(['processedProductDetail', 'seedlingDetail', 'inputs', 'creator:id,name', 'editor:id,name']));
    }

    public function update(ProductionRequest $request, SectorType $sector, Production $production): RedirectResponse
    {
        $this->ensureBelongsToSector($sector, $production);
        $this->recorder->update($sector, $production, $request->validated());

        return redirect()
            ->route('admin.productions.index', $sector)
            ->with('success', 'Data '.strtolower($sector->label()).' berhasil diperbarui.');
    }

    public function destroy(SectorType $sector, Production $production): RedirectResponse
    {
        $this->ensureBelongsToSector($sector, $production);
        Gate::authorize('delete', $production);
        $this->recorder->delete($sector, $production);

        return back()->with('success', 'Data '.strtolower($sector->label()).' berhasil dihapus.');
    }

    private function form(User $user, SectorType $sector, Production $production): View
    {
        $sectorModel = $this->sectorModel($sector);

        return view('admin.productions.form', [
            'sector' => $sector,
            'unit' => $sectorModel->harvest_unit,
            'production' => $production,
            'commodities' => Commodity::query()->where('sector_id', $sectorModel->id)->orderBy('name')->get(['id', 'name', 'growing_days', 'multi_harvest', 'estimated_harvest_count', 'harvest_period_days']),
            'groups' => FarmerGroup::query()
                ->managedBy($user)
                ->with(['village:id,name,district_id', 'village.district:id,name', 'staff:id,name'])
                ->orderBy('name')
                ->get(['id', 'name', 'rw', 'village_id']),
        ]);
    }

    private function sectorModel(SectorType $sector): Sector
    {
        return Sector::query()->where('code', $sector->code())->firstOrFail();
    }

    public static function ensureBelongsToSector(SectorType $sector, Production $production): void
    {
        $code = Commodity::query()
            ->join('sectors', 'sectors.id', '=', 'commodities.sector_id')
            ->where('commodities.id', $production->commodity_id)
            ->value('sectors.code');

        abort_unless($code === $sector->code(), 404);
    }
}
