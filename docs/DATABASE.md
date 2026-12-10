# Struktur database Buruan SAE

Struktur hasil redesign (fase 2) yang dulu dikirim di folder `newdb/`, kini sudah menjadi bagian aplikasi:

```
app/Enums/PlantingCategory.php, InputType.php   PHP enum + label Indonesia
app/Models/                                     12 model + User (username, role, is_active)
database/migrations/2026_09_26_*                13 migration struktur baru
database/migrations/2026_10_20_*                peran akun, kelompok binaan staf, pencatat data produksi
database/migrations/2026_10_21_*                riwayat aktivitas pencatatan (activity_logs)
database/migrations/2026_10_30_*                hapus kolom penyuluh/pendamping (diganti petugas yang ditugaskan)
database/migrations/2026_12_08_*                email akun boleh kosong
database/seeders/SectorSeeder.php               8 sektor (data acuan)
database/seeders/RecipientCategorySeeder.php    10 kategori penerima (data acuan)
database/seeders/DemoSeeder.php                 data contoh untuk lokal/staging
database/sql/import_data_lama.sql               pemindahan data dari database lama
database/sql/persiapan_data_lama.sql            pembersihan salinan database lama sebelum impor
database/sql/rapikan_gambar_lama.sql            arahkan data panen ke foto lama yang sudah dirapikan (sekali, di hosting)
```

Perbedaan dari paket `newdb/` asli:

- Paket asli ditulis untuk Laravel 13 (atribut `#[Fillable]` / `#[Hidden]`). Laravel 12 belum mengenal atribut
  itu, jadi model memakai properti `$fillable` / `$hidden`. Isi kolomnya sama persis.
- Model yang punya factory memakai trait `HasFactory` (untuk pengujian & data contoh).
- `RecipientCategorySeeder` sudah memakai kepanjangan resmi yang dipakai tampilan aplikasi lama:
  KP = **Konsumsi Pribadi**, MM = **Masyarakat Miskin**, MS = **Masyarakat Sekitar**. Nama ikut diperbarui bila
  seeder dijalankan ulang.
- Migration, enum, dan skrip impor tidak diubah.

## Konvensi

- **Nama tabel** jamak berbahasa Inggris (`farmer_groups`, `productions`), primary key `id` BIGINT UNSIGNED,
  foreign key `{nama_tunggal}_id`.
- **Timestamps** di semua tabel, plus `deleted_at` (soft delete) di `farmer_groups`. Kelompok yang di-soft delete
  tidak ikut dihitung di dashboard maupun peta.
- **Kolom tanggal** berakhiran `_date`, kolom waktu berakhiran `_at`.
- **Enum**: nilai di database berbahasa Inggris (`seed`), label tampilan berbahasa Indonesia (`->label()` → "Benih").
- **CHECK constraint** ditambahkan lewat `DB::statement` (Laravel belum punya API-nya). Di SQLite (pengujian)
  dilewati; di MariaDB/MySQL berlaku — sudah diverifikasi di MariaDB 10.11.

## Tabel

| Tabel | Isi |
|---|---|
| `districts` | Kecamatan |
| `villages` | Kelurahan (+ `district_id`, `latitude`, `longitude`) |
| `farmer_groups` | Kelompok Buruan SAE (RW, ketua, kontak, luas & status lahan, `is_active`). Penanggung jawabnya: petugas di `farmer_group_user` |
| `sectors` | 8 sektor + `harvest_unit` (satuan hasil: `kg`, atau `pohon` untuk bibit) |
| `commodities` | Komoditas per sektor (+ `growing_days`, `image`, `multi_harvest` = dipanen berkali-kali, `estimated_harvest_count` = perkiraan berapa kali panen, `harvest_period_days` = lama masa panen dari panen pertama sampai terakhir) |
| `productions` | Satu siklus tanam → panen untuk **semua** sektor. Kolom `harvest_*` = ringkasan semua panennya (lihat di bawah) |
| `harvests` | Tiap kali panen satu siklus: tanggal, hasil (`quantity`), ekor, harga jual, foto, dan kondisi: `outcome` (`normal` / `partial_loss` gagal sebagian / `total_loss` gagal total), `loss_cause` (hama, penyakit, cuaca, banjir, kekeringan, dicuri, lainnya), `lost_quantity` (perkiraan hasil yang hilang), `notes` |
| `recipient_categories` | Kategori penerima hasil (KP, Stunting, MM, Lansia, Posyandu, ..., Dijual) |
| `distributions` | Hasil satu kali panen yang disalurkan per kategori (`harvest_id` + `recipient_category_id` unik; `production_id` ikut disimpan): jumlah, KK, orang |
| `production_inputs` | Pemupukan (buah) dan pemberian pakan (ikan, ternak) |
| `processed_product_details` | Detail produk olahan: bahan dasar, merek, resep, uji lab, halal, PIRT |
| `seedling_details` | Detail bibit: asal bibit |
| `monthly_distribution_recaps` | Rekap distribusi bulanan per kelurahan |
| `users` | Akun dashboard: `username`, `email` (opsional), `role` (`admin` / `staff`), `is_active`, `must_change_password` (kata sandi sementara dari admin), `last_login_at` |
| `farmer_group_user` | Kelompok binaan staf (banyak ke banyak: satu kelompok boleh dipegang beberapa staf) |
| `activity_logs` | Riwayat pencatatan per akun: `action` (catat/ubah data tanam, catat/ubah/hapus panen, hapus data), sektor, produksi, kelompok, salinan nama komoditas & keterangan (mis. "Panen ke-2 · 8,5 kg", "Gagal total (banjir)") |

`productions.created_by` / `updated_by` (→ `users`, kosong untuk data impor) mencatat siapa yang mengisi dan terakhir
mengubah data. Bila akun dihapus nilainya menjadi NULL, tetapi dashboard hanya mengizinkan hapus akun yang belum pernah
mencatat data.

`activity_logs` diisi oleh `App\Services\ProductionRecorder` atas nama akun yang login (impor & seeder tidak
tercatat). Nama komoditas dan keterangan disalin saat dicatat, jadi riwayat tetap terbaca walau datanya kemudian
dihapus (`production_id` menjadi NULL).

Relasi utama: `districts` → `villages` → `farmer_groups` → `productions` ← `commodities` ← `sectors`;
`productions` → `harvests` → `distributions` ← `recipient_categories`.

### Panen bertahap & gagal panen

Cabai, tomat, pohon buah, dan sejenisnya dipanen berkali-kali dari satu kali tanam: satu baris `productions`
punya beberapa baris `harvests`. Gagal panen dicatat pada baris panen yang sama: gagal sebagian (hasil yang masih
bisa dimanfaatkan tetap dicatat dan disalurkan) atau gagal total (hasil 0, tanpa penyaluran).

Kolom di `productions` adalah **ringkasan** yang diperbarui `ProductionRecorder::refreshSummary()` setiap kali panen
dicatat, diubah, atau dihapus:

| Kolom | Isi |
|---|---|
| `harvest_date` | Tanggal panen **pertama** (kosong = belum panen) |
| `last_harvest_date` | Tanggal panen terakhir |
| `harvest_count` | Berapa kali dipanen |
| `harvest_quantity`, `harvest_head_count`, `selling_price` | Total semua panen |
| `harvest_completed` | `1` = selesai (tidak dipanen lagi), `0` = belum panen atau masih akan dipanen lagi |
| `multi_harvest` | Jenis panen, **otomatis dari `commodities.multi_harvest`**: `0` = sekali panen (panen pertama langsung menutup siklus), `1` = beberapa kali panen. Tidak berubah lagi setelah mulai dipanen; olahan hasil selalu `0` |
| `estimated_harvest_count` | Perkiraan berapa kali panen (hanya beberapa kali panen). Terisi dari `commodities.estimated_harvest_count`, boleh diubah di form data tanam |
| `estimated_harvest_end_date` | Perkiraan akhir panen (hanya beberapa kali panen) = `estimated_harvest_date` (untuk jenis ini berarti perkiraan panen **pertama**) + `commodities.harvest_period_days`; boleh diubah. Sudah lewat → form panen menyarankan "Selesai" |
| `harvest_outcome` | `normal`, `partial_loss` (ada panen yang gagal), atau `total_loss` (semua panennya gagal total) |
| `image` | Foto panen terbaru |

Migration `2026_12_09_000100_add_multiple_harvests_and_crop_failure` memindahkan panen yang sudah ada menjadi panen
ke-1 (`outcome` normal, ditandai selesai) dan mengisi `distributions.harvest_id`. Semua komoditas buah dan sayuran
seperti cabai, tomat, terong, kacang panjang, buncis, mentimun ditandai `multi_harvest` (bisa diubah di menu
Komoditas).

Migration `2026_12_10_000100_add_multi_harvest_to_productions` mengisi `productions.multi_harvest` dari komoditasnya;
data tanam yang sudah dipanen lebih dari sekali atau sedang "masih dipanen" selalu menjadi beberapa kali panen.
Migration `2026_12_11_000100_add_estimated_harvest_count` menambah perkiraan berapa kali panen dan menyamakan lagi
jenis panen data tanam yang belum dipanen dengan komoditasnya. Mengubah tanda "Dipanen berkali-kali" atau perkiraannya
di menu Komoditas ikut memperbarui data tanam yang belum dipanen (perkiraan juga mengisi siklus berjalan yang masih
kosong); yang sudah dipanen tidak berubah jenisnya.

Migration `2026_12_12_000100_add_harvest_period` menambah `commodities.harvest_period_days` dan
`productions.estimated_harvest_end_date`. Sayuran yang umum dipanen berulang mendapat angka bawaan bila admin belum
mengisinya (cocok persis atau "NAMA ...", mis. CABAI RAWIT): cabai/cabe 12× / 90 hari, tomat 10× / 45, terong/terung
12× / 60, kacang panjang 10× / 30, buncis 7× / 21, mentimun/timun 8× / 25, pare 10× / 45, okra 15× / 45, paprika 6× / 60,
kecipir 10× / 60, labu siam 12× / 120. Buah tidak diisi karena sangat beragam. Data tanam beberapa kali panen yang
belum selesai ikut mendapat perkiraan berapa kali panen dan akhir panen yang masih kosong; begitu juga saat angka di
menu Komoditas diubah.

Migration `2026_12_13_000100_add_fruit_harvest_defaults` mengisi angka bawaan buah (sektor Buah yang ditandai dipanen
berkali-kali, hanya yang masih kosong; nama spesifik seperti JAMBU AIR atau JERUK LEMON didahulukan dari JAMBU/JERUK).
Satu siklus buah: buah semusim = satu masa tanam; pepaya & stroberi = masa produktif (dipetik ± seminggu sekali);
pohon buah = satu musim berbuah (musim berikutnya dicatat sebagai data tanam baru); pisang & nanas = buah induk lalu
anakan/ratoon.

| Buah | Kali panen | Masa panen (hari) |
|---|---|---|
| Melon, semangka, blewah | 3 | 14 |
| Stroberi | 52 | 365 |
| Pepaya | 96 | 730 |
| Buah naga | 12 | 180 |
| Markisa | 12 | 90 |
| Jambu kristal, jambu biji, jambu lainnya | 6 | 45 |
| Jambu air | 4 | 30 |
| Jeruk, lemon, jeruk nipis/limau | 6 | 90 |
| Mangga | 5 | 60 |
| Alpukat | 5 | 90 |
| Rambutan | 4 | 45 |
| Durian | 6 | 60 |
| Manggis | 5 | 60 |
| Kelengkeng | 3 | 30 |
| Sawo, salak | 6 | 90 |
| Belimbing | 4 | 30 |
| Sirsak | 8 | 120 |
| Anggur (per pangkas) | 3 | 14 |
| Terong belanda | 8 | 90 |
| Pisang (induk + 2 anakan) | 3 | 365 |
| Nanas (buah utama + ratoon) | 2 | 450 |
| Tin | 12 | 90 |
| Delima | 4 | 45 |
| Apel | 3 | 21 |

Keterangan gagal panen tersimpan di `harvests.notes` (wajib bila penyebabnya "lainnya"), bersama `loss_cause` dan
`lost_quantity`.

## Nama lama → nama baru

| CodeIgniter / Laravel 8 lama | Struktur baru |
|---|---|
| `data_kecamatan` | `districts` |
| `data_kelurahan` | `villages` (+ `district_id`, dulu tidak ada relasinya) |
| `data_kelompok` | `farmer_groups` |
| `data_komoditi` | `commodities` + `sectors` |
| `data_sayur`, `data_buah`, `data_tanaman_obat`, `data_ikan`, `data_ternak`, `data_olahan_hasil`, `data_bibit`, `data_sampah` | `productions` |
| ±20 kolom `jumlah_*_stunting/mm/lansia/…` | `distributions` + `recipient_categories` |
| `jenis_pupuk`, `jumlah_pakan`, `waktu_pakan`, … | `production_inputs` |
| kolom khusus olahan / bibit | `processed_product_details` / `seedling_details` |
| `data_distribusi` | `monthly_distribution_recaps` |
| `users` + 9 tabel `auth_*` (Myth/Auth) | `users`, `sessions`, `password_reset_tokens` (bawaan Laravel) |

| Kolom lama | Kolom baru |
|---|---|
| `nama_ketua` | `leader_name` |
| `penyuluh`, `pendamping` | tidak dipindah: diganti petugas (akun staf) yang ditugaskan admin, tabel `farmer_group_user` |
| `status_keaktifan` ('Aktif') | `is_active` (true / false / NULL = belum diketahui) |
| `tanggal_tanam`, `tanggal_produksi`, `tanggal_masuk` | `start_date` |
| `jumlah_tanam`, `jumlah_ikan`, `jumlah_ternak`, `jumlah_semai`, `jumlah_sampah` | `initial_quantity` |
| `waktu_prakiraan_panen`, `prakiraan_jumlah_panen` | `estimated_harvest_date`, `estimated_harvest_quantity` |
| `waktu_panen`, `jumlah_panen`, `jumlah_panen_kg` | `harvest_date`, `harvest_quantity` (satuan dari `sectors.harvest_unit`) |
| `jumlah_panen_ekor` | `harvest_head_count` |
| `jumlah_kepala_keluarga_*` | `distributions.household_count` |
| `jumlah_orang_*` | `distributions.person_count` |

## Bagaimana dashboard membaca data

Didefinisikan di `app/Services/SectorDashboard.php` (sama dengan logika aplikasi lama):

| Angka | Kondisi | Filter tanggal memakai |
|---|---|---|
| Sudah panen | tiap baris `harvests` (cabai yang dipanen Januari & Februari terbagi ke dua bulan itu) | `harvests.harvest_date` |
| Belum panen | `harvest_date` kosong | `estimated_harvest_date` |
| Terlambat panen | belum panen & `estimated_harvest_date` dalam 7 hari terakhir (7 hari lalu s.d. kemarin). Dashboard pengelola (tab Terlambat) tetap menampilkan semua yang lewat perkiraan | – |
| Akan panen 7 hari ke depan | belum panen & `estimated_harvest_date` hari ini s.d. +7 hari | – |

Sektor ditentukan dari `productions.commodity_id → commodities.sector_id`.

## Memindahkan data lama

Dikerjakan di komputer lokal (XAMPP/Laragon), lalu hasilnya diunggah ke hosting.

1. **Siapkan database lama.** Buat database `buruansae_lama`, import dump produksi terbaru ke dalamnya, lalu jalankan
   skrip persiapan (mengubah isi `buruansae_lama` saja — jangan jalankan di database produksi):
   ```bash
   mysql -u root buruansae_lama < database/sql/persiapan_data_lama.sql
   ```
   Di akhir output, `kelompok_tanpa_kelurahan` dan `rekap_tanpa_kelurahan` harus 0 dan daftar `nilai_dibulatkan`
   kosong. Isi skrip dijelaskan di [Persiapan data lama](#persiapan-data-lama).
2. **Siapkan database Laravel** `buruansae` di server MariaDB yang sama:
   ```bash
   php artisan migrate:fresh --seed
   ```
3. **Jalankan skrip impor** (hanya membaca database lama):
   ```bash
   mysql -u root buruansae < database/sql/import_data_lama.sql
   ```
4. **Cek hasil verifikasi** di akhir output: setiap tabel harus `baris_berbeda = 0`, dan query distribusi tidak
   mengembalikan baris sama sekali.
5. **Bersihkan isian "0"** di data kelompok (sesudah verifikasi, karena verifikasi membandingkan dengan data lama apa
   adanya). Lihat [Isian "0" di data kelompok](#isian-0-di-data-kelompok).
   ```bash
   php artisan buruansae:bersihkan-kelompok
   ```
6. **Setel ulang password** (lihat di bawah), lalu `php artisan cache:clear` supaya angka beranda & peta diperbarui.
7. **Unggah ke hosting:** export database `buruansae`, lalu import ke database **baru yang masih kosong** di hosting.
   Jangan import ke database aplikasi lama: nama tabel `users` dan `migrations` sama, dan dump berisi
   `DROP TABLE IF EXISTS`.
8. **File gambar.** Kolom database hanya menyimpan nama file. Foto lama sudah ada di repo (lihat
   [Gambar dari aplikasi lama](#gambar-dari-aplikasi-lama)); setelah deploy, jalankan sekali
   `database/sql/rapikan_gambar_lama.sql` di database hosting, lalu `php artisan storage:link`.

### Gambar dari aplikasi lama

Foto yang disalin dari aplikasi lama (1.126 file, 139 MB) sudah dirapikan di repo menjadi 135 file (17 MB):

| Folder | Isi |
|---|---|
| `storage/app/public/images/` | gambar komoditas (10 file) |
| `storage/app/public/images/panen/` | foto hasil panen (125 file) |
| `storage/app/public/images/kelompok/` | foto lahan & ketua kelompok (data lama tidak punya) |

- **Duplikat:** banyak foto panen sama persis isinya (satu foto diunggah ulang untuk banyak data, sampai
  132 kali). Hanya satu salinan yang disimpan; `database/sql/rapikan_gambar_lama.sql` mengarahkan 939 data panen
  ke salinan itu. Karena satu file bisa dipakai banyak data, `ImageStore::delete()` baru menghapus file bila tidak
  ada baris lain yang masih memakainya.
- **Dihapus karena tidak dipakai database:** gambar tema aplikasi lama (`banner.jpg`, `sayur.jpg`, logo, dsb.) dan
  foto milik data uji yang sudah dihapus.
- **Belum ada filenya:** 54 gambar komoditas dan 4 foto panen dirujuk database tetapi tidak ikut tersalin. Gambar
  komoditas dulu dibaca portal lama dari `storage/app/public/images/` di server portal lama; salin file dengan nama
  yang sama ke `storage/app/public/images/` (atau `images/panen/` untuk foto panen). Sampai filenya ada, gambar itu
  tidak ditampilkan (bukan gambar rusak).
- **Git:** `storage/app/public/.gitignore` hanya memasukkan file bernama gaya lama (`1742111697_9f63….png`).
  Unggahan baru dari dashboard (nama acak 32 karakter) tidak ikut git, jadi tidak tertimpa atau terhapus saat deploy.
- `public/storage` sebaiknya berupa **symlink** hasil `php artisan storage:link`, bukan folder biasa (bila sudah
  terlanjur ada folder `public/storage`, hapus dulu). Kalau hosting tidak mengizinkan symlink (fungsi `symlink()`
  dimatikan), gambar tetap tampil: route `storage/images/{path}` menyajikannya dari `storage/app/public/images/`.
- URL gambar mengikuti alamat situs yang sedang dibuka, bukan `APP_URL`, jadi gambar tidak rusak walau `APP_URL`
  di `.env` hosting keliru.

Id kecamatan, kelurahan, kelompok, komoditas, rekap, dan user dipertahankan; id produksi dibuat baru. Menjalankan
ulang skrip akan gagal dengan "Duplicate entry" (bukan menggandakan data). Untuk mengulang: `migrate:fresh --seed`
lalu impor lagi.

### Persiapan data lama

`database/sql/persiapan_data_lama.sql` menggantikan file `01_perbaikan_fase1.sql` dan `02_laporan_review.sql` yang
dirujuk paket `newdb/` asli tetapi tidak ikut disertakan. Isinya disusun dari pemeriksaan dump produksi
23 September 2026:

| Temuan di data lama | Tindakan |
|---|---|
| Collation tabel campuran (`utf8mb3_general_ci`, `utf8mb4_general_ci`, `utf8mb4_unicode_ci`) → error "Illegal mix of collations" | Semua tabel diubah ke `utf8mb4_unicode_ci` |
| Kelompok uji 566 & 610 (nama "Tes") | Dihapus beserta seluruh datanya |
| Olahan hasil 19, 22, 23 (merk/resep "Tes"), bibit 40 ("Tes Bibit"), sampah 1 (semua angka 1), komoditas "Tes" & "Tes Bibit" | Dihapus. Akibatnya sektor olahan hasil, bibit, dan olahan sampah belum punya data |
| 26 baris sayur milik kelompok yang sudah tidak ada (id 0, 69, 448) | Dihapus (skema baru mewajibkan kelompok) |
| `data_kelurahan` tidak punya relasi ke kecamatan | Kolom `id_kecamatan` ditambahkan dan diisi dari rekap distribusi (tiap kelurahan selalu tercatat di satu kecamatan), cadangannya dari data kelompok. Hasilnya 151 kelurahan di 30 kecamatan |
| Teks kelurahan/kecamatan di kelompok & rekap berbeda ejaan ("Pasir Kaliki", "Buah Batu", karakter BOM di "ANDIR", "Huseinsastranegara 06") | Dicocokkan setelah dinormalkan (huruf besar, hanya A–Z), lalu ditulis ulang memakai nama master. Kecamatan diambil dari kelurahannya |
| Salah ketik kelurahan: Cijawura, Cimincrang, Hegarnanah, Cikadung | Dianggap CIJAURA, CIMENCRANG, HEGARMANAH, CIPADUNG (daftar `_alias_kelurahan`) |
| `rw` berisi "RW 05", "-", "0", "00"; `luas_lahan` berisi "-" | "RW 05" → 5; selain angka 1–255 → NULL |
| Tanggal kosong tersimpan `0000-00-00` | NULL |
| `data_ikan.waktu_pakan` bertipe teks (satu baris "1/13/2024") | Diubah ke DATE |
| Kategori tanaman "BENIIH", "BIBT" | Benih, Bibit |
| Nama komoditas master campuran huruf besar/kecil | Diseragamkan huruf besar |
| Tabel lama tidak punya `created_at`/`updated_at` | Kolom ditambahkan kosong (NULL) |

Beberapa tanggal dengan tahun tidak masuk akal (mis. 0026, 2925, 1900) **tidak diubah** agar tidak menebak; skrip
menampilkan daftarnya (`tanggal_janggal`) untuk dibetulkan lewat dashboard setelah impor. Komoditas yang dipakai data
produksi tetapi belum ada di master (mis. SINGKONG di sektor sayur) ditambahkan otomatis oleh skrip impor.

Angka lama bertipe FLOAT (1.2 tersimpan 1.2000000477), jadi verifikasi skrip impor membandingkan setelah angka lama
dikonversi ke tipe DECIMAL kolom barunya. Skrip persiapan memastikan konversi itu tidak membulatkan nilai apa pun.

### Isian "0" di data kelompok

Aplikasi lama mengisi `0`, `00`, atau `-` sebagai pengganti "kosong". Di data produksi terakhir: 41 kelompok berisi `0`
sekaligus di nama ketua, kontak, luas & status lahan, dan tautan; beberapa kelompok lain berisi `-`/`00` di ketua,
kontak, atau status lahan; dua tautan diawali spasi. Tautan `0` dan tautan berspasi ditolak validasi saat profil
kelompok disimpan dari dashboard.

Impor menyalin isian itu apa adanya (supaya verifikasi baris per baris tetap berlaku), lalu perintah berikut
mengosongkannya (NULL) dan merapikan spasi di awal/akhir:

```bash
php artisan buruansae:bersihkan-kelompok --dry-run   # lihat jumlahnya dulu, tanpa mengubah data
php artisan buruansae:bersihkan-kelompok             # jalankan (minta konfirmasi; --force untuk melewatinya)
```

Yang dibersihkan hanya kolom opsional: nama ketua, nomor kontak, status lahan, tautan, dan luas lahan `0` m². Nama
kelompok dan `updated_at` tidak diubah. Aman dijalankan berulang dan juga di database yang
sudah berjalan di hosting.

### Password lama tidak bisa dipakai

Myth/Auth menyimpan `bcrypt(base64(sha384(password)))`, sedangkan Laravel memakai `bcrypt(password)`. Hash lama tetap
disalin, tetapi login ke dashboard dengan password lama akan gagal. Setel ulang tiap akun:

```bash
php artisan buruansae:user namauser        # kata sandi baru ditanyakan
```

Aplikasi lama tidak membedakan hak akses, jadi semua akun hasil impor menjadi **admin**.

## Hal yang masih perlu diputuskan

- **Aturan tanggal.** CHECK `harvest_date >= start_date` di migration `productions` masih dikomentari karena data lama
  punya ±114 baris panen sebelum tanam. Aktifkan setelah data itu dibetulkan.
- **Data uji** di database lama (mis. `data_sampah` id 1 yang semua nilainya 1) sebaiknya dihapus sebelum impor.
- **Masa transisi.** Selama aplikasi CodeIgniter lama masih dipakai, data yang diinput di sana masuk ke tabel lama.
  Hentikan input di aplikasi lama sebelum impor terakhir, lalu gunakan dashboard `/admin` ini.
- **Wilayah.** Kecamatan & kelurahan (termasuk koordinat peta) berasal dari impor data lama; dashboard belum punya
  menu untuk mengubahnya.
