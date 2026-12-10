{{-- Ringkasan data tanam (kolom samping form panen & daftar panen). --}}
<aside class="card p-5 xl:sticky xl:top-24" aria-labelledby="siklus-title">
    <h2 id="siklus-title" class="text-sm font-bold tracking-wide text-slate-500 uppercase">Data tanam</h2>
    <dl class="mt-4 space-y-3 text-sm">
        <div><dt class="text-xs text-slate-500">{{ $sector->commodityLabel() }}</dt><dd class="font-semibold text-slate-900">{{ display_name($production->commodity->name) }}</dd></div>
        <div>
            <dt class="text-xs text-slate-500">Kelompok</dt>
            <dd class="font-semibold text-slate-900">{{ $production->farmerGroup->name }}</dd>
            <dd class="text-xs text-slate-500">Kel. {{ display_name($production->farmerGroup->village?->name) }}, Kec. {{ display_name($production->farmerGroup->village?->district?->name) }}</dd>
        </div>
        <div><dt class="text-xs text-slate-500">{{ $sector->startDateLabel() }}</dt><dd class="font-semibold text-slate-900">{{ format_date($production->start_date) }}</dd></div>
        @if ($sector->initialQuantityLabel() && $production->initial_quantity !== null)
            <div><dt class="text-xs text-slate-500">{{ $sector->initialQuantityLabel() }}</dt><dd class="font-semibold text-slate-900">{{ format_quantity($production->initial_quantity, $sector->initialQuantityUnit()) }}</dd></div>
        @endif
        @if ($production->estimated_harvest_date)
            <div>
                <dt class="text-xs text-slate-500">Perkiraan {{ strtolower($sector->harvestTerm()) }}{{ $production->multi_harvest ? ' pertama' : '' }}</dt>
                <dd class="font-semibold text-slate-900">{{ format_date($production->estimated_harvest_date) }}</dd>
                @if ($production->estimated_harvest_quantity !== null)
                    <dd class="text-xs text-slate-500">± {{ format_quantity($production->estimated_harvest_quantity, $unit) }}{{ $production->multi_harvest ? ' (total semua '.strtolower($sector->harvestTerm()).')' : '' }}</dd>
                @endif
            </div>
        @endif
        @if ($production->multi_harvest && $production->estimated_harvest_end_date)
            <div>
                <dt class="text-xs text-slate-500">Perkiraan akhir {{ strtolower($sector->harvestTerm()) }}</dt>
                <dd @class(['font-semibold', 'text-amber-700' => $production->harvestPeriodEnded() && ! $production->harvest_completed, 'text-slate-900' => ! $production->harvestPeriodEnded() || $production->harvest_completed])>{{ format_date($production->estimated_harvest_end_date) }}</dd>
            </div>
        @endif
        @if ($sector->allowsMultipleHarvests())
            <div>
                <dt class="text-xs text-slate-500">Jenis {{ strtolower($sector->harvestTerm()) }}</dt>
                <dd class="font-semibold text-slate-900">{{ $production->multi_harvest ? 'Beberapa kali' : 'Sekali' }} {{ strtolower($sector->harvestTerm()) }}</dd>
                @if ($production->multi_harvest && $production->estimated_harvest_count)
                    <dd class="text-xs text-slate-500">perkiraan ± {{ $production->estimated_harvest_count }}×</dd>
                @endif
            </div>
        @endif
        @if ($production->harvest_count > 0)
            <div>
                <dt class="text-xs text-slate-500">Hasil sejauh ini</dt>
                <dd class="font-semibold text-slate-900">{{ format_quantity($production->harvest_quantity, $unit) }}</dd>
                <dd class="text-xs text-slate-500">dari {{ $production->harvest_count }}× {{ strtolower($sector->harvestTerm()) }}</dd>
            </div>
        @endif
    </dl>
    <div class="mt-5 flex flex-col items-start gap-2">
        @if (! request()->routeIs('admin.productions.harvest.index') && $production->harvest_count > 0)
            <a href="{{ route('admin.productions.harvest.index', [$sector, $production]) }}" class="inline-flex items-center gap-1 text-sm font-semibold text-brand-700 hover:underline">
                <x-heroicon-o-list-bullet class="size-4" aria-hidden="true" /> Semua catatan {{ strtolower($sector->harvestTerm()) }}
            </a>
        @endif
        <a href="{{ route('admin.productions.edit', [$sector, $production]) }}" class="inline-flex items-center gap-1 text-sm font-semibold text-brand-700 hover:underline">
            <x-heroicon-o-pencil-square class="size-4" aria-hidden="true" /> Ubah data tanam
        </a>
    </div>
</aside>
