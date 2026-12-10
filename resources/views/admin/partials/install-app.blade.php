{{-- Tawaran memasang dashboard sebagai aplikasi di ponsel (PWA). Tampil hanya bila browser mendukung dan belum terpasang. --}}
<section x-data="installApp" x-show="visible" x-cloak aria-labelledby="pasang-title"
         class="card mb-8 flex flex-col gap-4 p-4 sm:flex-row sm:items-center sm:p-5">
    <img src="{{ asset('images/brand/petugas-icon-192.png') }}" alt="" width="56" height="56" class="size-14 shrink-0 rounded-2xl">
    <div class="min-w-0 flex-1">
        <h2 id="pasang-title" class="font-bold text-slate-900">Pasang aplikasi Buruan SAE Petugas</h2>
        <p class="mt-0.5 text-sm text-slate-600" x-show="canPrompt">Buka dashboard langsung dari layar utama ponsel, tanpa mengetik alamat.</p>
        <p class="mt-0.5 text-sm text-slate-600" x-show="! canPrompt && ios">
            Di iPhone: ketuk tombol <span class="font-semibold">Bagikan</span>
            <x-heroicon-o-arrow-up-on-square class="inline size-4 align-text-bottom" aria-hidden="true" />
            di Safari, lalu pilih <span class="font-semibold">Tambahkan ke Layar Utama</span>.
        </p>
    </div>
    <div class="flex shrink-0 gap-2">
        <button type="button" class="btn btn-primary px-4 py-2" x-show="canPrompt" @click="install()">
            <x-heroicon-o-arrow-down-tray class="size-4" aria-hidden="true" /> Pasang
        </button>
        <button type="button" class="btn btn-secondary px-4 py-2" @click="dismiss()">Nanti saja</button>
    </div>
</section>
