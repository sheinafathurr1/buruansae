@use('App\Enums\DistributionGroup')
@use('App\Enums\HarvestOutcome')
@use('App\Enums\LossCause')
@php
    $term = strtolower($sector->harvestTerm());
    $editing = $harvest->exists;
    $multiple = $production->harvestsRepeatedly($sector);
    $ordinal = $multiple && ($number > 1 || $production->harvest_count > 0) ? ' ke-'.$number : '';
    $title = ($editing ? 'Ubah data ' : 'Catat data ').$term.$ordinal.' '.strtolower($sector->label());
    $decimal = fn ($value) => $value !== null && $value !== '' ? (float) $value : null;

    $rows = $categories->map(function ($category) use ($distributions, $decimal) {
        $existing = $distributions->get($category->id);

        return (object) [
            'category' => $category,
            'group' => DistributionGroup::fromCategoryCode($category->code),
            'quantity' => old("distributions.{$category->code}.quantity", $decimal($existing?->quantity)),
            'households' => old("distributions.{$category->code}.household_count", $existing?->household_count),
            'persons' => old("distributions.{$category->code}.person_count", $existing?->person_count),
        ];
    });
    $initialQuantities = $rows->mapWithKeys(fn ($r) => [$r->category->code => $r->quantity === null ? '' : (string) $r->quantity]);
    $groupDescriptions = [
        DistributionGroup::SelfConsumption->value => 'Hasil yang dikonsumsi sendiri oleh anggota kelompok.',
        DistributionGroup::Shared->value => 'Hasil yang dibagikan gratis kepada penerima manfaat.',
        DistributionGroup::Sold->value => 'Hasil yang dijual.',
    ];

    // ?outcome=total_loss dari tombol "Catat gagal panen" di daftar data tanam.
    $outcome = old('outcome', $editing
        ? ($harvest->outcome?->value ?? HarvestOutcome::Normal->value)
        : (HarvestOutcome::tryFrom((string) request()->query('outcome'))?->value ?? HarvestOutcome::Normal->value));
    // Beberapa kali panen: masih dipanen lagi, kecuali sudah selesai, atau panen baru ini mencapai
    // perkiraan berapa kali panen / perkiraan akhir panen.
    $endDate = $production->estimated_harvest_end_date;
    $lastEstimated = ! $editing && ($production->reachesEstimatedHarvests($number) || $endDate?->lte(today()));
    $completed = old('harvest_completed', ($production->harvest_count > 0 && $production->harvest_completed) || $lastEstimated ? '1' : '0');
    $photoRequired = $production->image === null && $harvest->image === null;
    $cancelUrl = $production->harvest_count > 0
        ? route('admin.productions.harvest.index', [$sector, $production])
        : route('admin.productions.index', $sector);
    $breadcrumbs = [['Data '.$sector->label(), route('admin.productions.index', $sector)]];
    if ($production->harvest_count > 0) {
        $breadcrumbs[] = ['Data '.$term, route('admin.productions.harvest.index', [$sector, $production])];
    }
    $breadcrumbs[] = [($editing ? 'Ubah ' : 'Catat ').$term.$ordinal, null];
@endphp
<x-layouts.admin :title="$title">
    <x-admin.page-header :title="$title" :image="$sector->image()" :breadcrumbs="$breadcrumbs" />

    <div class="grid gap-6 xl:grid-cols-[1fr_20rem] xl:items-start">
        <form method="POST" enctype="multipart/form-data" novalidate class="min-w-0 space-y-6"
              action="{{ $editing ? route('admin.productions.harvest.update', [$sector, $production, $harvest]) : route('admin.productions.harvest.store', [$sector, $production]) }}"
              x-data="harvestForm(@js($initialQuantities), @js($outcome))">
            @csrf
            @if ($editing) @method('PUT') @endif

            @if ($errors->any())
                <div class="rounded-2xl bg-red-50 p-4 text-sm text-red-900 ring-1 ring-red-200" role="alert">
                    <p>Periksa kembali isian yang ditandai merah ({{ $errors->count() }} galat).</p>
                    @error('distributions')<p class="mt-1 font-semibold">{{ $message }}</p>@enderror
                </div>
            @endif

            <section class="card p-5 sm:p-6" aria-labelledby="hasil-title">
                <h2 id="hasil-title" class="text-base font-bold text-slate-900">Hasil {{ $term }}{{ $ordinal }}</h2>
                <div class="mt-5 grid gap-5 sm:grid-cols-2">
                    <x-form.input name="harvest_date" :label="'Tanggal '.$term" type="date" required
                                  :max="today()->toDateString()" :min="$production->start_date?->toDateString()"
                                  :value="old('harvest_date', $harvest->harvest_date?->toDateString() ?? today()->toDateString())" />
                    @if ($sector->tracksHeadCount())
                        <div x-show="!totalLoss">
                            <x-form.input name="harvest_head_count" label="Jumlah panen (ekor)" type="number" min="0" step="1" inputmode="numeric" suffix="ekor" required
                                          :value="old('harvest_head_count', $decimal($harvest->head_count))" />
                        </div>
                    @endif
                    <x-form.photo name="photo" :label="'Foto hasil '.$term.' atau kondisi tanaman'" :current="$harvest->image_url" :required="$photoRequired" class="sm:col-span-2"
                                  :hint="($errors->any() && $photoRequired ? 'Pilih ulang foto setelah memperbaiki isian lain. ' : '').($photoRequired ? 'Wajib saat pertama kali mencatat. ' : 'Opsional. ').'JPG/PNG/WebP, maks. 8 MB — foto dari ponsel otomatis diperkecil.'" />
                </div>
            </section>

            @if ($sector->tracksCropFailure())
                <section class="card p-5 sm:p-6" aria-labelledby="kondisi-title">
                    <h2 id="kondisi-title" class="text-base font-bold text-slate-900">Kondisi {{ $term }}</h2>
                    <p class="mt-1 text-sm text-slate-500">Pilih gagal {{ $term }} bila hasilnya berkurang dari perkiraan karena hama, cuaca, dan sebagainya.</p>
                    <fieldset class="mt-4">
                        <legend class="sr-only">Kondisi {{ $term }}</legend>
                        <div class="grid gap-3 sm:grid-cols-3">
                            @foreach (HarvestOutcome::cases() as $case)
                                <label @class([
                                    'flex cursor-pointer gap-3 rounded-2xl border border-slate-300 p-4',
                                    'has-[:checked]:border-brand-500 has-[:checked]:bg-brand-50' => $case === HarvestOutcome::Normal,
                                    'has-[:checked]:border-amber-500 has-[:checked]:bg-amber-50' => $case === HarvestOutcome::PartialLoss,
                                    'has-[:checked]:border-red-500 has-[:checked]:bg-red-50' => $case === HarvestOutcome::TotalLoss,
                                ])>
                                    <input type="radio" name="outcome" value="{{ $case->value }}" x-model="outcome" @checked($outcome === $case->value)
                                           class="mt-0.5 size-4 border-slate-300 text-brand-600 focus:ring-brand-500">
                                    <span>
                                        <span class="block font-semibold text-slate-900">{{ $case->label() }}</span>
                                        <span class="mt-0.5 block text-sm text-slate-600">{{ $case->description() }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                        @error('outcome')<p class="mt-1.5 text-sm text-red-700">{{ $message }}</p>@enderror
                    </fieldset>

                    <div x-show="outcome !== 'normal'" @if ($outcome === 'normal') x-cloak @endif class="mt-5 grid gap-5 sm:grid-cols-2">
                        <x-form.select name="loss_cause" label="Penyebab" required>
                            <option value="">Pilih penyebab</option>
                            @foreach (LossCause::cases() as $cause)
                                <option value="{{ $cause->value }}" @selected(old('loss_cause', $harvest->loss_cause?->value) === $cause->value)>{{ $cause->label() }}</option>
                            @endforeach
                        </x-form.select>
                        <x-form.input name="lost_quantity" label="Perkiraan hasil yang rusak/hilang" type="number" min="0" step="any" inputmode="decimal" :suffix="$unit"
                                      :value="old('lost_quantity', $decimal($harvest->lost_quantity))" hint="Opsional. Kira-kira berapa yang tidak bisa dimanfaatkan." />
                        <x-form.textarea name="notes" :label="'Keterangan gagal '.$term" class="sm:col-span-2" maxlength="500" rows="3"
                                         :value="old('notes', $harvest->notes)"
                                         hint="Ceritakan apa yang terjadi, mis. diserang ulat sejak minggu ke-3, terendam banjir 2 hari, tanaman mati semua. Wajib bila penyebabnya Lainnya." />
                    </div>
                    <p x-show="totalLoss" x-cloak class="mt-4 rounded-xl bg-red-50 p-3 text-sm text-red-800 ring-1 ring-red-200">
                        Gagal total: hasil dicatat 0 {{ $unit }} dan penyaluran tidak perlu diisi.
                    </p>
                </section>
            @endif

            @foreach (DistributionGroup::cases() as $group)
                @php($groupRows = $rows->filter(fn ($r) => $r->group === $group))
                @continue($groupRows->isEmpty())
                <section class="card p-5 sm:p-6" aria-labelledby="penyaluran-{{ $group->value }}" x-show="!totalLoss">
                    <h2 id="penyaluran-{{ $group->value }}" class="text-base font-bold text-slate-900">{{ $group->label() }}</h2>
                    <p class="mt-1 text-sm text-slate-500">{{ $groupDescriptions[$group->value] }} Kosongkan kategori yang tidak ada.</p>
                    <div class="mt-4 space-y-4">
                        @foreach ($groupRows as $row)
                            @php($code = $row->category->code)
                            <fieldset class="rounded-2xl border border-slate-200 p-4">
                                <legend @class(['px-1 text-sm font-semibold text-slate-800', 'sr-only' => $groupRows->count() === 1])>{{ $row->category->name }}</legend>
                                <div class="grid gap-4 sm:grid-cols-3">
                                    <x-form.input :name="'distributions['.$code.'][quantity]'" label="Jumlah" type="number" min="0" step="any" inputmode="decimal" :suffix="$unit"
                                                  :value="$row->quantity" x-model="quantities['{{ $code }}']" />
                                    <x-form.input :name="'distributions['.$code.'][household_count]'" label="Jumlah KK" type="number" min="0" step="1" inputmode="numeric" suffix="KK"
                                                  :value="$row->households" />
                                    <x-form.input :name="'distributions['.$code.'][person_count]'" label="Jumlah orang" type="number" min="0" step="1" inputmode="numeric" suffix="orang"
                                                  :value="$row->persons" />
                                </div>
                            </fieldset>
                        @endforeach
                        @if ($group === DistributionGroup::Sold)
                            <x-form.input name="selling_price" label="Total harga jual" type="number" min="0" step="1" inputmode="numeric"
                                          :value="old('selling_price', $harvest->selling_price)" hint="Dalam rupiah, tanpa titik. Wajib bila ada hasil yang dijual." class="sm:max-w-xs" />
                        @endif
                    </div>
                </section>
            @endforeach

            @if ($sector->tracksFertilizer())
                <section class="card p-5 sm:p-6" aria-labelledby="pupuk-title">
                    <h2 id="pupuk-title" class="text-base font-bold text-slate-900">Pemupukan <span class="text-sm font-normal text-slate-500">(opsional)</span></h2>
                    <div class="mt-5 grid gap-5 sm:grid-cols-3">
                        <x-form.input name="fertilizer[applied_date]" label="Tanggal pemupukan" type="date" :value="old('fertilizer.applied_date', $fertilizer?->applied_date?->toDateString())" />
                        <x-form.input name="fertilizer[name]" label="Jenis pupuk" :value="old('fertilizer.name', $fertilizer?->name)" maxlength="150" placeholder="mis. Kompos" />
                        <x-form.input name="fertilizer[quantity]" label="Jumlah pupuk" type="number" min="0" step="any" inputmode="decimal" suffix="kg" :value="old('fertilizer.quantity', $decimal($fertilizer?->quantity))" />
                    </div>
                </section>
            @endif

            @if ($multiple)
                <section class="card p-5 sm:p-6" aria-labelledby="lanjut-title">
                    <h2 id="lanjut-title" class="text-base font-bold text-slate-900">Setelah {{ $term }} ini</h2>
                    @if ($production->estimated_harvest_count || $endDate)
                        <p class="mt-1 text-sm text-slate-600">
                            @if ($production->estimated_harvest_count) Ini {{ $term }} ke-{{ $number }} dari perkiraan ± {{ $production->estimated_harvest_count }}× {{ $term }}. @endif
                            @if ($endDate) Perkiraan akhir {{ $term }}: {{ format_date($endDate) }}. @endif
                            @if ($lastEstimated) Sesuai perkiraan, ini {{ $term }} terakhir; pilih "Masih akan dipanen lagi" bila tanaman masih berproduksi. @endif
                        </p>
                    @endif
                    <fieldset class="mt-4">
                        <legend class="sr-only">Apakah masih akan dipanen lagi?</legend>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <label class="flex cursor-pointer gap-3 rounded-2xl border border-slate-300 p-4 has-[:checked]:border-brand-500 has-[:checked]:bg-brand-50">
                                <input type="radio" name="harvest_completed" value="0" @checked((string) $completed === '0')
                                       class="mt-0.5 size-4 border-slate-300 text-brand-600 focus:ring-brand-500">
                                <span>
                                    <span class="block font-semibold text-slate-900">Masih akan dipanen lagi</span>
                                    <span class="mt-0.5 block text-sm text-slate-600">Tanaman masih berbuah/berproduksi, mis. cabai, tomat, terong, pohon buah.</span>
                                </span>
                            </label>
                            <label class="flex cursor-pointer gap-3 rounded-2xl border border-slate-300 p-4 has-[:checked]:border-brand-500 has-[:checked]:bg-brand-50">
                                <input type="radio" name="harvest_completed" value="1" @checked((string) $completed === '1')
                                       class="mt-0.5 size-4 border-slate-300 text-brand-600 focus:ring-brand-500">
                                <span>
                                    <span class="block font-semibold text-slate-900">Selesai</span>
                                    <span class="mt-0.5 block text-sm text-slate-600">Sudah habis dipanen, dicabut, atau mati. Tidak ada {{ $term }} berikutnya.</span>
                                </span>
                            </label>
                        </div>
                        @error('harvest_completed')<p class="mt-1.5 text-sm text-red-700">{{ $message }}</p>@enderror
                    </fieldset>
                </section>
            @endif

            {{-- Total selalu terlihat saat mengisi form. --}}
            <div class="sticky bottom-[calc(1rem+env(safe-area-inset-bottom))] z-20 flex flex-col gap-3 rounded-2xl bg-brand-950 p-4 text-white shadow-2xl sm:flex-row sm:items-center sm:justify-between">
                <p class="text-sm" aria-live="polite">
                    Hasil {{ $term }}{{ $ordinal }}:
                    <span class="num text-xl font-extrabold" x-text="totalLabel">{{ format_number($outcome === HarvestOutcome::TotalLoss->value ? 0 : $initialQuantities->sum(fn ($v) => (float) $v)) }}</span>
                    <span class="font-semibold">{{ $unit }}</span>
                    <span class="block text-xs text-brand-200" x-text="totalLoss ? 'Gagal total: tidak ada hasil yang dimanfaatkan.' : 'Dihitung dari konsumsi pribadi + dibagikan + dijual.'">Dihitung dari konsumsi pribadi + dibagikan + dijual.</span>
                </p>
                <div class="flex gap-2">
                    <a href="{{ $cancelUrl }}" class="btn border border-white/30 text-white hover:bg-white/10">Batal</a>
                    <button type="submit" class="btn bg-white text-brand-900 hover:bg-brand-50"><x-heroicon-o-check class="size-5" aria-hidden="true" /> Simpan data {{ $term }}</button>
                </div>
            </div>
        </form>

        @include('admin.productions.partials.planting-summary')
    </div>
</x-layouts.admin>
