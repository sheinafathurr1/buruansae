@use('App\Enums\DistributionGroup')
@use('App\Enums\SectorType')
{{-- Rincian hasil panen/produksi satu kelurahan: daftar siklus + penyalurannya. --}}
<div class="space-y-3 p-4 sm:p-6">
    <p class="text-sm text-ink-soft">
        {{ format_number($productions->total(), 0) }} catatan {{ strtolower($sector->harvestTerm()) }}
        di Kel. {{ display_name($village->name) }}
        @if ($filters->hasDateRange()) pada periode yang dipilih @endif
    </p>

    @forelse ($productions as $production)
        @php
            // Hanya kali panen dalam periode filter; cabai dsb. bisa dipanen berkali-kali.
            $harvests = $production->harvests;
            $sumOrNull = fn ($rows, string $column) => $rows->contains(fn ($row) => $row->{$column} !== null)
                ? $rows->sum(fn ($row) => (float) $row->{$column}) : null;
            $quantity = $harvests->sum(fn ($h) => (float) $h->quantity);
            $heads = $sumOrNull($harvests, 'head_count');
            $sellingPrice = $sumOrNull($harvests, 'selling_price');
            $distributions = $harvests->flatMap->distributions
                ->groupBy('recipient_category_id')
                ->map(fn ($rows) => (object) [
                    'recipientCategory' => $rows->first()->recipientCategory,
                    'quantity' => $sumOrNull($rows, 'quantity'),
                    'household_count' => $sumOrNull($rows, 'household_count'),
                    'person_count' => $sumOrNull($rows, 'person_count'),
                ]);
            $byGroup = $distributions
                ->sortBy(fn ($d) => $d->recipientCategory->sort_order)
                ->groupBy(fn ($d) => $d->recipientCategory->group()->value);
            $losses = $harvests->filter(fn ($h) => $h->outcome?->isLoss());
            $detail = $production->processedProductDetail;
            $hasMore = $distributions->isNotEmpty() || $detail || $production->seedlingDetail || $sellingPrice || $harvests->count() > 1 || $losses->isNotEmpty();
        @endphp
        <article class="border-t border-rule pt-4" x-data="{ expanded: false }">
            <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                <div class="min-w-0">
                    <h3 class="font-serif text-lg font-semibold text-ink">{{ $production->farmerGroup->name }}</h3>
                    <p class="mt-0.5 text-xs text-ink-muted">
                        @if ($production->farmerGroup->rw) RW {{ str_pad((string) $production->farmerGroup->rw, 2, '0', STR_PAD_LEFT) }} · @endif
                        {{ display_name($production->commodity->name) }}
                        @if ($production->planting_category) · {{ $production->planting_category->label() }} @endif
                    </p>
                </div>
                <div class="text-right">
                    <p class="figure-number text-xl text-ink">{{ format_quantity($quantity, $unit) }}</p>
                    @if ($heads)
                        <p class="num text-xs text-ink-muted">{{ format_number($heads, 0) }} ekor</p>
                    @endif
                    @if ($harvests->count() > 1)
                        <p class="text-xs text-ink-muted">{{ $harvests->count() }}× {{ strtolower($sector->harvestTerm()) }}, {{ format_date($harvests->first()->harvest_date) }} – {{ format_date($harvests->last()->harvest_date) }}</p>
                    @elseif ($harvests->isNotEmpty())
                        <p class="text-xs text-ink-muted">{{ $sector->harvestTerm() }} {{ format_date($harvests->first()->harvest_date) }}</p>
                    @endif
                </div>
            </div>
            @if ($losses->isNotEmpty())
                <p class="mt-2 text-sm text-amber-800">
                    @if ($losses->count() === 1)
                        {{ $losses->first()->lossSummary() }}
                    @else
                        {{ $losses->count() }}× gagal {{ strtolower($sector->harvestTerm()) }} ({{ $losses->pluck('loss_cause')->filter()->unique()->map->shortLabel()->implode(', ') }})
                    @endif
                    @if ($losses->sum(fn ($h) => (float) $h->lost_quantity) > 0)
                        · ± {{ format_quantity($losses->sum(fn ($h) => (float) $h->lost_quantity), $unit) }} hilang
                    @endif
                </p>
            @endif

            @if ($hasMore)
                <button type="button" @click="expanded = !expanded" :aria-expanded="expanded.toString()" aria-expanded="false"
                        class="mt-3 inline-flex items-center gap-1 text-sm font-semibold text-leaf-700 hover:underline underline-offset-4">
                    <x-heroicon-m-chevron-down class="size-4 transition" ::class="expanded && 'rotate-180'" aria-hidden="true" />
                    <span x-text="expanded ? 'Sembunyikan rincian' : 'Lihat penyaluran & rincian'">Lihat penyaluran &amp; rincian</span>
                </button>
                <div x-show="expanded" x-collapse x-cloak>
                    <div class="mt-3 space-y-3">
                        @if ($distributions->isNotEmpty())
                            <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Tabel penyaluran {{ $production->farmerGroup->name }}">
                                <table class="data-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">Penyaluran</th>
                                            <th scope="col" class="text-right">Jumlah ({{ $unit }})</th>
                                            <th scope="col" class="text-right">KK</th>
                                            <th scope="col" class="text-right">Orang</th>
                                        </tr>
                                    </thead>
                                    @foreach (DistributionGroup::cases() as $group)
                                        @continue(! $byGroup->has($group->value))
                                        <tbody>
                                            <tr>
                                                <th scope="rowgroup" colspan="4" class="border-b border-rule bg-paper py-1.5 text-left text-sm font-semibold text-ink">{{ $group->label() }}</th>
                                            </tr>
                                            @foreach ($byGroup[$group->value] as $distribution)
                                                <tr>
                                                    <th scope="row" class="py-2 pr-3 pl-3 text-left font-normal text-ink-soft">{{ $distribution->recipientCategory->name }}</th>
                                                    <td class="num py-2 text-right">{{ $distribution->quantity !== null ? format_number($distribution->quantity) : '–' }}</td>
                                                    <td class="num py-2 text-right">{{ $distribution->household_count ?? '–' }}</td>
                                                    <td class="num py-2 text-right">{{ $distribution->person_count ?? '–' }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    @endforeach
                                </table>
                            </div>
                        @endif

                        @if ($harvests->count() > 1)
                            <div class="overflow-x-auto" tabindex="0" role="region" aria-label="Rincian per {{ strtolower($sector->harvestTerm()) }} {{ $production->farmerGroup->name }}">
                                <table class="data-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">{{ $sector->harvestTerm() }}</th>
                                            <th scope="col" class="text-right">Hasil ({{ $unit }})</th>
                                            <th scope="col">Kondisi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($harvests as $harvest)
                                            <tr>
                                                <th scope="row" class="py-2 pr-3 pl-3 text-left font-normal text-ink-soft">{{ format_date($harvest->harvest_date) }}</th>
                                                <td class="num py-2 text-right">{{ format_number($harvest->quantity) }}</td>
                                                <td class="py-2 text-sm text-ink-soft">{{ $harvest->lossSummary() ?? 'Normal' }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif

                        <dl class="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
                            @if ($sellingPrice)
                                <div class="flex justify-between gap-3 sm:block"><dt class="text-ink-muted">Harga jual</dt><dd class="font-semibold text-ink">{{ format_rupiah($sellingPrice) }}</dd></div>
                            @endif
                            @if ($production->start_date)
                                <div class="flex justify-between gap-3 sm:block"><dt class="text-ink-muted">{{ $sector->startDateLabel() }}</dt><dd class="font-semibold text-ink">{{ format_date($production->start_date) }}</dd></div>
                            @endif
                            @if ($production->seedlingDetail?->origin)
                                <div class="flex justify-between gap-3 sm:block"><dt class="text-ink-muted">Asal bibit</dt><dd class="font-semibold text-ink">{{ $production->seedlingDetail->origin }}</dd></div>
                            @endif
                            @if ($detail)
                                @foreach ([
                                    'Merek' => $detail->brand,
                                    'Bahan dasar' => $detail->base_ingredient,
                                    'Izin PIRT' => $detail->pirt_permit,
                                    'Sertifikat halal' => $detail->halal_permit,
                                    'Uji laboratorium' => $detail->lab_test,
                                ] as $label => $value)
                                    <div class="flex justify-between gap-3 sm:block"><dt class="text-ink-muted">{{ $label }}</dt><dd class="font-semibold text-ink">{{ $value ?: 'Belum ada' }}</dd></div>
                                @endforeach
                            @endif
                        </dl>
                    </div>
                </div>
            @endif
        </article>
    @empty
        <x-empty-state title="Tidak ada data" icon="heroicon-o-inbox">Tidak ada hasil {{ strtolower($sector->harvestTerm()) }} di kelurahan ini untuk filter yang dipilih.</x-empty-state>
    @endforelse

    {{ $productions->links('partials.pagination') }}
</div>
