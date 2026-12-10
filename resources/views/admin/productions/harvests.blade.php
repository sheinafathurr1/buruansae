@use('App\Enums\DistributionGroup')
@use('App\Enums\HarvestOutcome')
@php
    $term = strtolower($sector->harvestTerm());
    $commodity = display_name($production->commodity->name);
    $title = 'Data '.$term.' '.$commodity;
    $multiple = $production->harvestsRepeatedly($sector);
    $canAdd = $multiple || $harvests->isEmpty();
    $next = $production->harvest_count + 1;
    $losses = $harvests->filter(fn ($h) => $h->outcome?->isLoss());
    $lost = $losses->sum(fn ($h) => (float) $h->lost_quantity);
    $estimate = $production->estimated_harvest_quantity !== null ? (float) $production->estimated_harvest_quantity : null;
    $percent = $estimate && $production->harvest_quantity !== null ? round((float) $production->harvest_quantity / $estimate * 100) : null;
    $outcomeTones = [
        HarvestOutcome::PartialLoss->value => 'bg-amber-50 text-amber-800 ring-amber-200',
        HarvestOutcome::TotalLoss->value => 'bg-red-50 text-red-700 ring-red-200',
    ];
@endphp
<x-layouts.admin :title="$title">
    <x-admin.page-header :title="$title" :image="$sector->image()"
                         :description="$production->farmerGroup->name.' · '.$sector->startDateLabel().' '.format_date($production->start_date)"
                         :breadcrumbs="[['Data '.$sector->label(), route('admin.productions.index', $sector)], ['Data '.$term, null]]">
        @if ($canAdd)
            <x-slot:actions>
                <a href="{{ route('admin.productions.harvest.create', [$sector, $production]) }}"
                   @class(['btn', 'btn-primary' => ! $production->harvest_completed, 'btn-secondary' => $production->harvest_completed])>
                    <x-heroicon-m-plus class="size-4" aria-hidden="true" />
                    @if ($harvests->isEmpty())
                        Catat {{ $term }}
                    @elseif ($production->harvest_completed)
                        Tambah {{ $term }} lagi
                    @else
                        Catat {{ $term }} ke-{{ $next }}
                    @endif
                </a>
            </x-slot:actions>
        @endif
    </x-admin.page-header>

    <div class="grid gap-6 xl:grid-cols-[1fr_20rem] xl:items-start">
        <div class="min-w-0 space-y-6">
            <section aria-labelledby="ringkasan-title" class="grid gap-4 sm:grid-cols-3">
                <h2 id="ringkasan-title" class="sr-only">Ringkasan</h2>
                <div class="card p-4">
                    <p class="text-xs font-medium text-slate-500">Total hasil</p>
                    <p class="num mt-1 text-2xl font-extrabold text-slate-900">{{ $production->harvest_quantity !== null ? format_quantity($production->harvest_quantity, $unit) : '–' }}</p>
                    <p class="mt-1 text-xs text-slate-600">
                        dari {{ $production->harvest_count }}× {{ $term }}
                        @if ($multiple && $production->estimated_harvest_count)
                            (perkiraan ± {{ $production->estimated_harvest_count }}×)
                        @endif
                        @if ($percent !== null)
                            · <span @class(['font-semibold', 'text-amber-700' => $percent < 80])>{{ $percent }}% dari perkiraan</span>
                        @endif
                    </p>
                </div>

                <div class="card p-4">
                    <p class="text-xs font-medium text-slate-500">Status</p>
                    @if ($harvests->isEmpty())
                        <p class="mt-1 text-lg font-bold text-slate-900">Belum {{ $term }}</p>
                    @elseif ($production->harvest_completed)
                        <p class="mt-1 flex items-center gap-1.5 text-lg font-bold text-slate-900"><x-heroicon-m-check-circle class="size-5 text-brand-600" aria-hidden="true" /> Selesai</p>
                        <p class="text-xs text-slate-600">{{ $term }} terakhir {{ format_date($production->last_harvest_date) }}</p>
                    @else
                        <p class="mt-1 flex items-center gap-1.5 text-lg font-bold text-slate-900"><x-heroicon-m-arrow-path class="size-5 text-teal-600" aria-hidden="true" /> Masih dipanen</p>
                        <p class="text-xs text-slate-600">{{ $term }} terakhir {{ format_date($production->last_harvest_date) }}</p>
                        @if ($production->reachesEstimatedHarvests($production->harvest_count))
                            <p class="mt-1 text-xs font-semibold text-amber-700">Sudah mencapai perkiraan ± {{ $production->estimated_harvest_count }}× {{ $term }}.</p>
                        @endif
                        @if ($production->harvestPeriodEnded())
                            <p class="mt-1 text-xs font-semibold text-amber-700">Perkiraan akhir {{ $term }} ({{ format_date($production->estimated_harvest_end_date) }}) sudah lewat.</p>
                        @elseif ($production->estimated_harvest_end_date)
                            <p class="text-xs text-slate-600">Perkiraan akhir {{ $term }} {{ format_date($production->estimated_harvest_end_date) }}</p>
                        @endif
                    @endif
                    @if ($multiple && $harvests->isNotEmpty())
                        <form method="POST" action="{{ route('admin.productions.harvest.complete', [$sector, $production]) }}" class="mt-2">
                            @csrf
                            @method('PUT')
                            <input type="hidden" name="completed" value="{{ $production->harvest_completed ? 0 : 1 }}">
                            <button type="submit" class="text-sm font-semibold text-brand-700 hover:underline">
                                {{ $production->harvest_completed ? 'Buka lagi (masih dipanen)' : 'Tandai selesai' }}
                            </button>
                        </form>
                    @endif
                </div>

                <div @class(['card p-4', 'ring-amber-200' => $losses->isNotEmpty()])>
                    <p class="text-xs font-medium text-slate-500">Gagal {{ $term }}</p>
                    @if ($losses->isEmpty())
                        <p class="mt-1 text-lg font-bold text-slate-900">Tidak ada</p>
                    @else
                        <p class="num mt-1 text-2xl font-extrabold text-amber-800">{{ $losses->count() }}×</p>
                        <p class="mt-1 text-xs text-slate-600">
                            @if ($lost > 0) ± {{ format_quantity($lost, $unit) }} rusak/hilang · @endif
                            {{ $losses->pluck('loss_cause')->filter()->unique()->map->shortLabel()->implode(', ') }}
                        </p>
                    @endif
                </div>
            </section>

            <section class="card" aria-labelledby="riwayat-title">
                <h2 id="riwayat-title" class="border-b border-slate-100 px-5 py-4 text-base font-bold text-slate-900">Catatan {{ $term }}</h2>
                @if ($harvests->isEmpty())
                    <x-empty-state :title="'Belum ada catatan '.$term" icon="heroicon-o-inbox">
                        Catat {{ $term }} setelah hasilnya didapat, termasuk bila gagal {{ $term }}.
                    </x-empty-state>
                @else
                    <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Tabel catatan {{ $term }}">
                        <table class="table-base table-stack">
                            <thead>
                                <tr>
                                    <th scope="col">{{ $sector->harvestTerm() }}</th>
                                    <th scope="col" class="text-right">Hasil</th>
                                    <th scope="col">Kondisi</th>
                                    <th scope="col">Penyaluran</th>
                                    <th scope="col"><span class="sr-only">Aksi</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($harvests as $harvest)
                                    @php
                                        $shares = $harvest->distributions
                                            ->groupBy(fn ($d) => $d->recipientCategory->group()->value)
                                            ->map(fn ($rows) => $rows->sum(fn ($d) => (float) $d->quantity));
                                    @endphp
                                    <tr class="hover:bg-slate-50">
                                        <td data-label="{{ $sector->harvestTerm() }}">
                                            <div class="flex items-center gap-3">
                                                @if ($harvest->image_url)
                                                    <img src="{{ $harvest->image_url }}" alt="" class="size-12 shrink-0 rounded-xl object-cover ring-1 ring-slate-200" loading="lazy">
                                                @endif
                                                <div>
                                                    <span class="font-semibold text-slate-900">Ke-{{ $loop->iteration }}</span>
                                                    <span class="block text-sm whitespace-nowrap text-slate-700">{{ format_date($harvest->harvest_date) }}</span>
                                                    @if ($harvest->creator)
                                                        <span class="block text-xs text-slate-500">oleh {{ $harvest->creator->name }}</span>
                                                    @endif
                                                </div>
                                            </div>
                                        </td>
                                        <td class="num text-right whitespace-nowrap" data-label="Hasil">
                                            <span class="font-semibold text-slate-900">{{ format_quantity($harvest->quantity, $unit) }}</span>
                                            @if ($harvest->head_count)
                                                <span class="block text-xs text-slate-500">{{ format_number($harvest->head_count, 0) }} ekor</span>
                                            @endif
                                            @if ($harvest->selling_price)
                                                <span class="block text-xs text-slate-500">{{ format_rupiah($harvest->selling_price) }}</span>
                                            @endif
                                        </td>
                                        <td class="min-w-44" data-label="Kondisi">
                                            @if ($harvest->outcome?->isLoss())
                                                <span class="inline-block rounded-full px-2 py-0.5 text-xs font-semibold whitespace-nowrap ring-1 {{ $outcomeTones[$harvest->outcome->value] }}">{{ $harvest->outcome->label() }}</span>
                                                <span class="mt-1 block text-xs text-slate-700">
                                                    {{ $harvest->loss_cause?->label() }}@if ($harvest->lost_quantity !== null) · ± {{ format_quantity($harvest->lost_quantity, $unit) }} hilang @endif
                                                </span>
                                            @else
                                                <span class="text-sm text-slate-600">Normal</span>
                                            @endif
                                            @if ($harvest->notes)
                                                <span class="mt-1 block max-w-xs text-xs text-slate-500">{{ $harvest->notes }}</span>
                                            @endif
                                        </td>
                                        <td class="text-sm text-slate-700" data-label="Penyaluran">
                                            @foreach (DistributionGroup::cases() as $group)
                                                @continue(! $shares->has($group->value))
                                                <span class="block whitespace-nowrap">{{ $group->label() }} <span class="num font-semibold">{{ format_number($shares[$group->value]) }}</span></span>
                                            @endforeach
                                            @if ($shares->isEmpty())<span class="text-slate-400">–</span>@endif
                                        </td>
                                        <td class="table-actions text-right whitespace-nowrap">
                                            <div class="flex flex-wrap gap-1 md:flex-col md:items-end">
                                            @can('update', $harvest)
                                                <a href="{{ route('admin.productions.harvest.edit', [$sector, $production, $harvest]) }}" class="inline-flex items-center gap-1 rounded-lg px-2 py-1.5 text-sm font-semibold text-slate-700 hover:bg-slate-100">
                                                    <x-heroicon-o-pencil-square class="size-4" aria-hidden="true" /> Ubah<span class="sr-only"> {{ $term }} ke-{{ $loop->iteration }}</span>
                                                </a>
                                            @endcan
                                            @can('delete', $harvest)
                                                <x-admin.delete-button :action="route('admin.productions.harvest.destroy', [$sector, $production, $harvest])"
                                                    :confirm="'Hapus catatan '.$term.' ke-'.$loop->iteration.' ('.format_date($harvest->harvest_date).')? Penyalurannya ikut terhapus.'" />
                                            @endcan
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>
        </div>

        @include('admin.productions.partials.planting-summary')
    </div>
</x-layouts.admin>
