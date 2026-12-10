<?php

namespace App\Http\Controllers;

use App\Enums\SectorType;
use App\Http\Requests\SectorDashboardRequest;
use App\Models\Production;
use App\Models\Village;
use App\Services\SectorDashboard;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Rincian per kelurahan (isi modal pada dashboard sektor).
 * Diminta lewat fetch → hanya potongan HTML; dibuka langsung → halaman penuh.
 */
class SectorVillageController extends Controller
{
    private const PER_PAGE = 20;

    public function harvested(SectorDashboardRequest $request, SectorType $sector, Village $village): View
    {
        $dashboard = new SectorDashboard($sector, $request->sector(), $request->filters());
        $ids = $dashboard->harvested($dashboard->base())->where('g.village_id', $village->id)->select('p.id');

        // Per data tanam, hanya kali panen dalam periode filter (cabai bisa dipanen berkali-kali).
        $productions = $this->paginate($ids, ['last_harvest_date', 'id'], [
            'harvests' => fn ($q) => $dashboard->filters->applyDateRange($q->chronological(), 'harvest_date'),
            'harvests.distributions.recipientCategory',
        ]);

        return $this->respond($request, 'harvested', compact('sector', 'village', 'productions') + [
            'unit' => $request->sector()->harvest_unit,
            'filters' => $dashboard->filters,
        ]);
    }

    public function pending(SectorDashboardRequest $request, SectorType $sector, Village $village): View
    {
        abort_unless($sector->tracksHarvestEstimate(), 404);

        $dashboard = new SectorDashboard($sector, $request->sector(), $request->filters());
        $ids = $dashboard->pending($dashboard->base())->where('g.village_id', $village->id)->select('p.id');

        $productions = $this->paginate($ids, ['estimated_harvest_date', 'id'], ascending: true);

        // Lama masa tanam: dari durasi tanam komoditas, atau rata-rata dari data.
        $averageGrowingDays = $productions->getCollection()
            ->map(fn (Production $p) => $p->commodity->growing_days
                ?? ($p->start_date && $p->estimated_harvest_date ? $p->start_date->diffInDays($p->estimated_harvest_date) : null))
            ->filter()
            ->avg();

        return $this->respond($request, 'pending', compact('sector', 'village', 'productions', 'averageGrowingDays') + [
            'unit' => $request->sector()->harvest_unit,
            'filters' => $dashboard->filters,
        ]);
    }

    private function paginate($ids, array $orderColumns, array $relations = [], bool $ascending = false): LengthAwarePaginator
    {
        $relations = [
            'farmerGroup:id,name,rw', 'commodity:id,name,growing_days', 'processedProductDetail', 'seedlingDetail',
            ...$relations,
        ];

        $query = Production::query()->whereIn('id', $ids)->with($relations);
        foreach ($orderColumns as $column) {
            $ascending ? $query->orderBy($column) : $query->orderByDesc($column);
        }

        return $query->paginate(self::PER_PAGE)->withQueryString();
    }

    private function respond(Request $request, string $kind, array $data): View
    {
        $data['kind'] = $kind;

        return $request->ajax()
            ? view("sectors.partials.village-{$kind}", $data)
            : view('sectors.village', $data);
    }
}
