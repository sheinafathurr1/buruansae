@php
    $editing = $commodity->exists;
    $title = $editing ? 'Ubah komoditas' : 'Tambah komoditas';
@endphp
<x-layouts.admin :title="$title">
    <x-admin.page-header :title="$title" :breadcrumbs="[['Komoditas', route('admin.komoditas.index')], [$editing ? display_name($commodity->name) : 'Tambah', null]]" />

    <form method="POST" enctype="multipart/form-data" novalidate
          action="{{ $editing ? route('admin.komoditas.update', $commodity) : route('admin.komoditas.store') }}" class="max-w-3xl space-y-6">
        @csrf
        @if ($editing) @method('PUT') @endif

        <section class="card grid gap-5 p-5 sm:grid-cols-2 sm:p-6" aria-label="Data komoditas">
            <x-form.select name="sector_id" label="Sektor" required>
                <option value="">Pilih sektor</option>
                @foreach ($sectors as $sector)
                    <option value="{{ $sector->id }}" @selected((int) old('sector_id', $commodity->sector_id) === $sector->id)>{{ $sector->name }}</option>
                @endforeach
            </x-form.select>
            <x-form.input name="name" label="Nama komoditas" :value="old('name', $commodity->name)" required maxlength="150" hint="Disimpan dengan huruf besar, mis. KANGKUNG." />
            <x-form.input name="growing_days" label="Durasi tanam" type="number" min="1" max="3650" inputmode="numeric" suffix="hari"
                          :value="old('growing_days', $commodity->growing_days)" hint="Wajib untuk semua sektor kecuali Olahan Hasil." />
            <div class="grid gap-4 sm:col-span-2 sm:grid-cols-2" x-data="{ multi: @js((bool) old('multi_harvest', $commodity->multi_harvest)) }">
                <label class="flex items-start gap-3 text-sm sm:col-span-2">
                    <input type="checkbox" name="multi_harvest" value="1" x-model="multi" @checked(old('multi_harvest', $commodity->multi_harvest))
                           class="mt-0.5 size-4 rounded border-slate-300 text-brand-600 focus:ring-brand-500">
                    <span>
                        <span class="font-semibold text-slate-900">Dipanen berkali-kali</span>
                        <span class="block text-slate-600">Mis. cabai, tomat, terong, pohon buah. Data tanam komoditas ini otomatis menjadi "beberapa kali panen"; tanpa tanda ini "sekali panen". Data tanam yang belum dipanen ikut menyesuaikan saat tanda ini diubah.</span>
                    </span>
                </label>
                <div x-show="multi" @if (! old('multi_harvest', $commodity->multi_harvest)) x-cloak @endif>
                    <x-form.input name="estimated_harvest_count" label="Perkiraan berapa kali panen" type="number" min="2" max="365" inputmode="numeric" suffix="kali"
                                  :value="old('estimated_harvest_count', $commodity->estimated_harvest_count)"
                                  hint="Dalam satu siklus tanam (pohon buah: satu musim berbuah), mis. cabai ± 12. Terisi otomatis di data tanam baru." />
                </div>
                <div x-show="multi" @if (! old('multi_harvest', $commodity->multi_harvest)) x-cloak @endif>
                    <x-form.input name="harvest_period_days" label="Lama masa panen" type="number" min="1" max="3650" inputmode="numeric" suffix="hari"
                                  :value="old('harvest_period_days', $commodity->harvest_period_days)"
                                  hint="Dari panen pertama sampai panen terakhir, mis. cabai ± 90 hari, mangga ± 60 hari semusim. Dipakai menghitung perkiraan akhir panen." />
                </div>
            </div>
            <x-form.photo name="image" label="Gambar komoditas" :current="$commodity->image_url" removable class="sm:col-span-2" hint="Tampil di dashboard publik saat komoditas dipilih. JPG/PNG/WebP, maks. 4 MB." />
        </section>

        <div class="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
            <a href="{{ route('admin.komoditas.index') }}" class="btn btn-secondary">Batal</a>
            <button type="submit" class="btn btn-primary"><x-heroicon-o-check class="size-5" aria-hidden="true" /> Simpan komoditas</button>
        </div>
    </form>
</x-layouts.admin>
