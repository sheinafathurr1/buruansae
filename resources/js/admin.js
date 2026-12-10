import { initSearchableSelects } from './searchable-select';

// Tawaran "pasang aplikasi" dari browser (Chrome/Edge Android & desktop) ditahan, lalu ditampilkan
// lewat kartu di Ringkasan (installApp) agar petugas tahu aplikasinya bisa dipasang.
window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    window.buruansaeInstallPrompt = event;
    window.dispatchEvent(new Event('buruansae:installable'));
});

const numberFormat = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 3 });
const pad = (n) => String(n).padStart(2, '0');
const toIsoDate = (date) => `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;

/** Tanggal ISO + N hari, atau '' bila salah satunya kosong. */
const addDays = (isoDate, days) => {
    if (!isoDate || !days) return '';
    const date = new Date(`${isoDate}T00:00:00`);
    date.setDate(date.getDate() + Number(days));
    return toIsoDate(date);
};

/** Form data tanam: info kelompok, jenis panen, dan perkiraan tanggal panen (pertama & akhir) otomatis. */
function productionForm(state, groups, growingDays, harvestDefaults = {}) {
    return {
        ...state,
        groups,
        growingDaysMap: growingDays,
        harvestDefaults,
        autoDate: !state.estimatedDate,
        autoEnd: !state.endDate,
        /** Perkiraan berapa kali panen yang sudah diisi sendiri tidak ditimpa saat komoditas diganti. */
        countTouched: state.estimatedCount !== '',

        /** Jenis panen mengikuti komoditas, kecuali sudah mulai dipanen. */
        get multi() {
            if (this.lockedMulti !== null) return this.lockedMulti;
            return this.harvestDefaults[this.commodityId]?.multi ?? false;
        },

        get group() {
            return this.groups[this.groupId] ?? null;
        },
        get growingDays() {
            return this.growingDaysMap[this.commodityId] ?? null;
        },
        get computedDate() {
            return addDays(this.startDate, this.growingDays);
        },
        /** Perkiraan akhir panen = panen pertama + lama masa panen komoditas. */
        get computedEndDate() {
            return this.multi ? addDays(this.estimatedDate, this.harvestDefaults[this.commodityId]?.period) : '';
        },
        formatDate(value) {
            return value
                ? new Date(`${value}T00:00:00`).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' })
                : '';
        },
        init() {
            // Tanggal yang sudah tersimpan & sama dengan hitungan otomatis tetap ikut berubah.
            if (this.estimatedDate && this.estimatedDate === this.computedDate) this.autoDate = true;
            this.$watch('computedDate', (value) => {
                if (this.autoDate && value) this.estimatedDate = value;
            });
            if (this.autoDate && this.computedDate) this.estimatedDate = this.computedDate;

            if (this.endDate && this.endDate === this.computedEndDate) this.autoEnd = true;
            this.$watch('computedEndDate', (value) => {
                if (this.autoEnd) this.endDate = value;
            });
            if (this.autoEnd && this.computedEndDate) this.endDate = this.computedEndDate;

            // Perkiraan berapa kali panen terisi dari komoditas sampai diisi sendiri.
            this.$watch('commodityId', (id) => {
                if (!this.countTouched) this.estimatedCount = String(this.harvestDefaults[id]?.count ?? '');
            });
        },
    };
}

/** Form panen: total panen = jumlah seluruh penyaluran. */
function harvestForm(quantities, outcome = 'normal') {
    return {
        quantities,
        outcome,
        /** Gagal total: tidak ada hasil yang dimanfaatkan, penyaluran disembunyikan. */
        get totalLoss() {
            return this.outcome === 'total_loss';
        },
        get total() {
            if (this.totalLoss) {
                return 0;
            }

            return Object.values(this.quantities).reduce((sum, value) => sum + (parseFloat(value) || 0), 0);
        },
        get totalLabel() {
            return numberFormat.format(this.total);
        },
    };
}

/** Kata sandi sementara yang mudah diketik di ponsel, mis. "kebun4821" (sama dengan App\Support\TemporaryPassword). */
function passwordGenerator() {
    const words = ['kebun', 'panen', 'tanam', 'sayur', 'benih', 'bibit', 'pupuk', 'bunga', 'subur', 'hijau', 'segar', 'cabai'];

    return {
        generate() {
            const [a, b] = crypto.getRandomValues(new Uint32Array(2));
            // Kata + 4 angka: selalu lolos aturan "min. 8 karakter, huruf dan angka".
            this.$refs.input.value = words[a % words.length] + (1000 + (b % 9000));
            this.$refs.input.focus();
            this.$refs.input.select();
        },
    };
}

const normalize = (value) => value.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');

/** Pilih kelompok binaan staf: cari, tampilkan yang dipilih, pilih semua per kecamatan. */
function groupPicker() {
    return {
        query: '',
        onlySelected: false,
        count: 0,
        noMatches: false,

        init() {
            this.recount();
            this.$watch('query', () => this.filter());
            this.$watch('onlySelected', () => this.filter());
        },
        filter() {
            const query = normalize(this.query.trim());
            const filtering = query !== '' || this.onlySelected;
            let total = 0;

            this.$root.querySelectorAll('[data-district]').forEach((district) => {
                let visible = 0;
                district.querySelectorAll('[data-group]').forEach((row) => {
                    const show = (!query || row.dataset.search.includes(query)) && (!this.onlySelected || row.querySelector('input').checked);
                    row.hidden = !show;
                    if (show) visible += 1;
                });
                district.hidden = visible === 0;
                if (filtering && visible > 0) district.open = true;
                total += visible;
            });
            this.noMatches = total === 0;
        },
        toggleDistrict(button, checked) {
            button.closest('[data-district]').querySelectorAll('[data-group]:not([hidden]) input').forEach((input) => {
                input.checked = checked;
            });
            this.recount();
        },
        recount() {
            this.count = this.$root.querySelectorAll('[data-group] input:checked').length;
            this.$root.querySelectorAll('[data-district]').forEach((district) => {
                district.querySelector('[data-district-count]').textContent = district.querySelectorAll('[data-group] input:checked').length;
            });
        },
    };
}

/** Kartu "Pasang aplikasi" di Ringkasan: tombol pasang (Android/Chrome) atau petunjuk iPhone. */
function installApp() {
    const storage = {
        get: () => { try { return localStorage.getItem('buruansae-install-dismissed') === '1'; } catch { return false; } },
        set: () => { try { localStorage.setItem('buruansae-install-dismissed', '1'); } catch { /* mode privat */ } },
    };

    return {
        canPrompt: Boolean(window.buruansaeInstallPrompt),
        ios: /iphone|ipad|ipod/i.test(navigator.userAgent),
        installed: window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true,
        dismissed: storage.get(),

        get visible() {
            return !this.installed && !this.dismissed && (this.canPrompt || this.ios);
        },
        init() {
            window.addEventListener('buruansae:installable', () => { this.canPrompt = true; });
            window.addEventListener('appinstalled', () => { this.installed = true; });
        },
        async install() {
            const prompt = window.buruansaeInstallPrompt;
            if (!prompt) return;
            prompt.prompt();
            const { outcome } = await prompt.userChoice;
            window.buruansaeInstallPrompt = null;
            this.canPrompt = false;
            if (outcome === 'accepted') this.installed = true;
        },
        dismiss() {
            this.dismissed = true;
            storage.set();
        },
    };
}

document.addEventListener('alpine:init', () => {
    window.Alpine.data('productionForm', productionForm);
    window.Alpine.data('harvestForm', harvestForm);
    window.Alpine.data('passwordGenerator', passwordGenerator);
    window.Alpine.data('groupPicker', groupPicker);
    window.Alpine.data('installApp', installApp);
});

initSearchableSelects();
