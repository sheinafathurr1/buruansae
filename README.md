# Buruan SAE — Portal Publik & Dashboard Pengelola

Aplikasi program **Buruan SAE**, urban farming terintegrasi Dinas Ketahanan Pangan dan Pertanian (DKPP) Kota Bandung.
Satu aplikasi **Laravel 12** (PHP ≥ 8.3) berisi:

- **Portal publik** — pengganti aplikasi Laravel 8 lama di repo ini.
- **Dashboard pengelola** (`/admin`) — pengganti aplikasi CodeIgniter 4 `caatis-coe/buruansae-dashboard`.

Keduanya memakai struktur database baru (dulu di folder `newdb/`, lihat [`docs/DATABASE.md`](docs/DATABASE.md)),
sehingga data yang diinput di dashboard langsung tampil di portal publik.

## Portal publik

| Halaman | URL | Isi |
|---|---|---|
| Beranda | `/` | Profil program, angka ringkas (kelompok, kelurahan, hasil panen & penerima manfaat tahun berjalan), 8 sektor, berita terbaru |
| Dashboard sektor | `/vegetable`, `/medicalplant`, `/fruit`, `/livestock`, `/fish`, `/processed-products`, `/waste-processing`, `/nursery` | Filter komoditas, kecamatan, dan rentang tanggal; total panen; belum panen; terlambat panen 7 hari terakhir; akan panen 7 hari ke depan; grafik & tabel per kecamatan → per kelurahan; rincian per kelompok (modal) termasuk penyaluran hasil |
| Peta sebaran | `/map` | Peta Leaflet jumlah kelompok per kelurahan, filter kecamatan & pencarian. **Gunakan lokasi saya**: kelurahan terdekat yang punya kelompok + jarak, dihitung di browser (lokasi tidak dikirim ke server; perlu HTTPS). `/map?lokasi=saya` langsung mencari |
| Berita | `/news`, `/news/{slug}` | Artikel kegiatan kelompok |
| API peta | `/api/locations` | JSON kelurahan + jumlah kelompok (kunci lama `total_kelompok` tetap ada) |

URL lama dipertahankan, jadi tautan yang sudah beredar tetap berfungsi. Yang berubah/bertambah:

- Semua angka dihitung langsung di database (SUM/GROUP BY), bukan memuat seluruh baris ke memori.
- Tanpa filter kecamatan, rincian ditampilkan **per kecamatan**; klik kecamatan untuk turun ke **per kelurahan**, lalu klik kelurahan untuk rincian kelompok.
- Kartu **Penyaluran hasil** (konsumsi pribadi / dibagikan / dijual, termasuk jumlah KK & orang penerima) dari tabel `distributions`.
- Sektor **Olahan Hasil** kini aktif (dulu "Coming soon"), lengkap dengan merek, bahan dasar, izin PIRT, sertifikat halal, dan uji lab.
- Filter yang tidak valid diabaikan dan pesannya ditampilkan (tidak ada halaman error).

## Dashboard pengelola (`/admin`)

Fitur sama dengan aplikasi CodeIgniter `buruansae-dashboard`, disesuaikan dengan struktur database baru:

| Menu | URL | Isi |
|---|---|---|
| Masuk / keluar | `/admin/masuk` | Login dengan username **atau** email |
| Ringkasan | `/admin` | Angka ringkas, kartu input per sektor (berjalan / terlambat / kali panen bulan ini), daftar siklus yang perlu dicatat panennya |
| Data produksi | `/admin/produksi/{sektor}` | Per sektor (8 sektor, termasuk Pembibitan): daftar dengan tab Semua / Belum panen / Terlambat / Masih dipanen / Sudah panen / Gagal panen, pencarian kelompok, filter komoditas & kecamatan |
| Tambah / ubah data tanam | `…/tambah`, `…/{id}/ubah` | Kelompok (dengan info petugas, kelurahan, kecamatan), komoditas, kategori tanam, jumlah, perkiraan panen. **Perkiraan tanggal panen dihitung otomatis** dari tanggal tanam + durasi tanam komoditas. **Jenis panen (sekali / beberapa kali panen) otomatis mengikuti komoditas**, dengan **perkiraan berapa kali panen** untuk yang dipanen beberapa kali (terisi dari komoditas, boleh disesuaikan). Ikan/ternak: pakan. Olahan hasil: bahan dasar, merek, resep, PIRT, halal, uji lab. Pembibitan: asal bibit |
| Data panen / produksi | `…/{id}/panen` | Daftar tiap kali panen satu data tanam (panen ke-1, ke-2, …), total hasil dibanding perkiraan, status **masih dipanen / selesai** (bisa ditandai selesai atau dibuka lagi), ringkasan gagal panen |
| Catat / ubah panen | `…/{id}/panen/catat`, `…/{id}/panen/{panen}/ubah` | Tanggal panen, foto (wajib untuk panen pertama), **kondisi panen: normal / gagal sebagian / gagal total** dengan penyebab (hama, penyakit, cuaca ekstrem, banjir, kekeringan, dicuri, lainnya), perkiraan hasil yang hilang & keterangan gagal panen, penyaluran per kategori (jumlah, KK, orang), harga jual, dan **apakah masih akan dipanen lagi** (hanya untuk data tanam beberapa kali panen; sekali panen langsung selesai; panen yang mencapai perkiraan berapa kali panen otomatis memilih "selesai"). Data tanam yang terlambat punya tombol **Gagal panen** untuk langsung mencatat gagal total beserta keterangannya. **Jumlah panen = total konsumsi pribadi + dibagikan + dijual** (sama dengan perubahan terakhir di aplikasi lama); gagal total = 0 tanpa penyaluran. Ikan/ternak: jumlah ekor. Buah: pemupukan |
| Kelompok | `/admin/kelompok` | Tambah/ubah/hapus kelompok: kelurahan, RW, petugas (staf) yang bertanggung jawab, ketua, kontak, lahan, status keaktifan, foto lahan & ketua |
| Komoditas | `/admin/komoditas` | Tambah/ubah/hapus komoditas per sektor dengan durasi tanam, tanda **dipanen berkali-kali** dan perkiraan berapa kali panen (menentukan jenis panen data tanam), dan gambar (gambar tampil di portal publik) |
| Aktivitas petugas | `/admin/aktivitas` | Riwayat pencatatan (catat/ubah data tanam, catat/ubah panen, hapus) per akun, dengan filter petugas, jenis, dan tanggal, plus ringkasan per petugas: tanam dicatat, panen dicatat, perubahan, dihapus |
| Pengguna & petugas | `/admin/pengguna` | Akun admin & staf: peran, status aktif, kata sandi sementara, kelompok binaan staf (cari, pilih per kecamatan) |
| Profil | `/admin/profil` | Ubah nama, email, dan kata sandi sendiri |

### Peran: admin dan staf

| | Admin | Staf (pegawai DKPP / penyuluh) |
|---|---|---|
| Ringkasan | Seluruh kota, ditambah pemantauan petugas (kelompok tanpa petugas; per staf: tanam & panen yang dicatat bulan ini, panen terlambat) dan aktivitas terbaru | Hanya kelompok binaannya: daftar kelompok dengan status, siklus yang perlu dicatat panennya |
| Data tanam, panen, penyaluran | Semua kelompok | Hanya kelompok binaan; kelompok lain tidak terlihat |
| Hapus data produksi / catatan panen | Semua | Hanya data yang ia catat sendiri |
| Profil kelompok | Tambah, ubah, hapus | Ubah kelompok binaan, kecuali nama & wilayah (kelurahan, RW) |
| Komoditas, Pengguna, Aktivitas petugas | Ya | Tidak ada akses |

- Satu kelompok boleh dipegang beberapa staf. Hak akses mengikuti **penugasan saat ini**, bukan siapa yang dulu
  mencatat: petugas pengganti bisa melanjutkan dan memperbaiki data lama kelompok itu.
- Pembatasan dicek di server (`app/Policies`, query yang dibatasi per peran, dan validasi pilihan kelompok), jadi
  mengganti ID di alamat URL atau mengirim form untuk kelompok lain ditolak (403).
- Setiap data produksi mencatat **siapa yang mengisi dan terakhir mengubah** (`created_by`, `updated_by`), dan setiap
  pencatatan masuk ke **riwayat aktivitas** (`activity_logs`) untuk mengukur kinerja petugas. Riwayat dimulai sejak fitur
  ini dipasang; data impor dari aplikasi lama tidak punya riwayat.
- Akun baru dan kata sandi yang disetel ulang admin bersifat **sementara**: pengguna wajib menggantinya sebelum
  bisa membuka halaman lain.
- Akun yang sudah pernah mencatat data tidak bisa dihapus (agar riwayatnya jelas); nonaktifkan saja. Admin tidak bisa
  menurunkan peran, menonaktifkan, atau menghapus akunnya sendiri.

Perbedaan dari aplikasi CodeIgniter:

- **Keamanan login**: dibatasi 5 percobaan per menit per akun (+20 per menit per IP), akun bisa dinonaktifkan, tidak ada
  pendaftaran akun publik. Akun dibuat admin dari menu Pengguna (akun admin pertama lewat perintah `buruansae:user`).
- **Peran admin & staf** dengan kelompok binaan (aplikasi lama: semua akun punya akses yang sama).
- **Halaman kedaluwarsa (419)**: form yang dibuka terlalu lama atau sesinya berganti (masuk/keluar di tab lain)
  tidak lagi menampilkan halaman error. Pengguna dikembalikan ke form dengan pesan; username/isian tetap terisi, kecuali
  kata sandi. Halaman dashboard & masuk dikirim dengan `Cache-Control: no-store` agar tombol Back tidak memunculkan form
  lama (dan data dashboard tidak terlihat lagi setelah keluar).
- **Hapus kelompok** kini *soft delete*: data produksinya tetap tersimpan tetapi tidak lagi dihitung di portal
  (dulu seluruh data produksi kelompok ikut terhapus permanen).
- **Komoditas yang sudah dipakai** tidak bisa dihapus atau dipindah sektor.
- **Foto** boleh sampai 8 MB; foto dari ponsel otomatis diperkecil ke lebar 1.600 px.
- Olahan Hasil & Pengolahan Sampah memakai form penyaluran yang sama dengan sektor lain (sesuai data produksi di
  database), bukan kolom lama seperti "lokasi pembeli".
- Tampilan responsif (daftar berubah menjadi kartu di ponsel) dan lolos audit aksesibilitas axe-core.

### Membuat akun pengelola

Akun staf dan admin lain dibuat dari menu **Pengguna & petugas**. Perintah server dipakai untuk akun admin pertama
atau bila tidak ada admin yang bisa masuk:

```bash
php artisan buruansae:user admin --email=admin@bandung.go.id --name="Admin DKPP"   # akun baru = admin (kata sandi ditanyakan)
php artisan buruansae:user admin                                                   # setel ulang kata sandi
php artisan buruansae:user budi --role=staff                                       # ubah peran (admin | staff)
php artisan buruansae:user penyuluh1 --deactivate                                  # nonaktifkan (--activate untuk mengaktifkan)
```

Kata sandi minimal 8 karakter berisi huruf dan angka. Email akun boleh kosong (petugas masuk dengan username).

### Membuat banyak akun petugas sekaligus (dari Surat Perintah)

Daftar petugas & kelompok binaannya disimpan sebagai CSV, satu baris per kelompok:

```
wilayah,nama,kecamatan,kelurahan,rw,kelompok
Bojonegara,"Ahmad Wahyudin, SP., M.I.L",Sukajadi,Sukawarna,RW 03,Kebun Kita
```

```bash
php artisan buruansae:impor-petugas petugas.csv --dry-run   # cek pencocokan kelompok dulu
php artisan buruansae:impor-petugas petugas.csv             # buat akun & tugaskan kelompok
```

- Kelompok dicocokkan lewat kecamatan + kelurahan, lalu nama kelompok (persis, atau mirip di RW yang sama). Yang tidak
  cocok tidak ditugaskan; daftarnya tampil di layar dan di `storage/app/private/impor-petugas-laporan-*.csv` untuk
  ditugaskan manual dari menu Pengguna & petugas.
- Akun baru: peran staf, username dari dua kata pertama nama tanpa gelar (`ahmadwahyudin`; ditambah angka bila sudah
  dipakai), tanpa email, kata sandi sementara yang mudah diketik (`kebun4821`, beda tiap akun) dan wajib diganti saat
  pertama masuk. Username & kata sandinya ditulis ke `storage/app/private/akun-petugas-*.csv`: bagikan ke petugas,
  lalu **hapus file itu** dari server.
- Menyetel ulang kata sandi sementara staf yang **belum** menggantinya (yang sudah mengganti & admin tidak disentuh):

  ```bash
  php artisan buruansae:sandi-sementara                   # kata sandi mudah, beda tiap akun (disarankan)
  php artisan buruansae:sandi-sementara --sandi=rahasia   # satu kata sandi untuk semua (tidak disarankan)
  ```
- Akun yang sudah ada (nama sama) dipakai ulang tanpa mengubah kata sandinya, dan penugasan yang sudah ada tidak dihapus,
  jadi perintah ini aman dijalankan lagi setelah CSV diperbaiki.
- Kelompok yang tercatat dobel di dashboard ditugaskan semua salinannya; ejaan kelurahan yang sedikit berbeda
  (mis. "Cijawura" untuk CIJAURA) dikenali. Kolom opsional `id_kelompok` memaksa pilihan: id kelompok dashboard
  (beberapa id dipisah spasi), atau `baru` untuk kelompok yang belum terdaftar, yang dibuat hanya bila perintah
  dijalankan dengan `--buat-kelompok` (status keaktifan "belum diketahui"; tidak dibuat dua kali bila diulang). Akun hasil impor data lama wajib disetel ulang kata sandinya
karena format hash Myth/Auth berbeda (lihat `docs/DATABASE.md`).

## Aplikasi di ponsel (PWA)

Portal dan dashboard bisa dipasang di layar utama ponsel sebagai aplikasi:

| Aplikasi | Dibuka dari | Membuka | Manifest |
|---|---|---|---|
| **Buruan SAE** | portal publik | beranda | `/manifest.webmanifest` |
| **Buruan SAE Petugas** (ikon berlatar hijau tua) | halaman masuk / dashboard | `/admin` | `/admin/manifest.webmanifest` |

- Android (Chrome/Edge): Ringkasan dashboard menampilkan kartu **Pasang aplikasi**; di portal, browser menawarkan
  "Instal aplikasi" sendiri. iPhone (Safari): kartu yang sama menjelaskan **Bagikan → Tambahkan ke Layar Utama**.
- `public/sw.js` menyimpan tampilan (CSS/JS/font hasil build) dan gambar di ponsel agar cepat dibuka. **Halaman selalu
  diambil dari server** (data dashboard tidak disimpan di ponsel); tanpa koneksi tampil `public/offline.html`, yang
  otomatis memuat ulang begitu koneksi kembali. Form (POST) dan API tidak melewati cache.
- Butuh HTTPS (atau `localhost`). Ubah `VERSION` di `public/sw.js` bila daftar file yang disimpan berubah.

## Teknologi

- Laravel 12, PHP 8.3+ (lockfile dikunci ke platform PHP 8.3)
- MariaDB 10.6+ / MySQL 8 (produksi), SQLite (pengujian)
- Blade + Tailwind CSS 4 + Alpine.js, dibundel dengan Vite
- Chart.js (grafik), Leaflet + OpenStreetMap (peta), Tom Select (pilihan dengan pencarian)
- Ikon: Blade Heroicons · Huruf (di-hosting sendiri): portal publik memakai Fraunces untuk judul (serif lembut seperti tulisan logo) dan Public Sans untuk teks & angka; dashboard pengelola memakai Plus Jakarta Sans
- Gaya portal publik diturunkan dari logo Buruan Saé Utama (`public/images/brand/`): warna langit, air, daun, dan tanah (token `sky-*`, `water`, `leaf-*`, `soil-*` di `resources/css/app.css`), bingkai lengkung `.arch` (siluet emblem), dan lapisan gelombang `<x-strata>` sebagai peralih bagian. Foto pembuka beranda diatur di `config/buruansae.php` (`hero`)

## Menjalankan di komputer lokal

Prasyarat: PHP 8.3+ (ekstensi `pdo_mysql`, `mbstring`; `gd` untuk memperkecil foto), Composer 2, MariaDB/MySQL.
Node.js 20+ hanya perlu bila mengubah tampilan.

```bash
composer install
cp .env.example .env
php artisan key:generate

# Buat database kosong "buruansae", isi DB_* di .env, lalu:
php artisan migrate --seed               # tabel + data acuan (sektor & kategori penerima)
php artisan db:seed --class=DemoSeeder   # opsional: data contoh untuk mencoba
php artisan storage:link                 # agar foto unggahan bisa ditampilkan
php artisan buruansae:user admin --email=admin@example.com

php artisan serve
```

Buka `http://localhost:8000` (portal) dan `http://localhost:8000/admin` (dashboard).

Hasil build tampilan (`public/build`) sudah ada di repo, jadi `npm` tidak wajib. Bila mengubah Blade/CSS/JS,
jalankan `npm install` lalu `npm run dev` (selama mengembangkan) atau `npm run build` (sebelum commit).

> `DemoSeeder` berisi data **buatan** (nama wilayah asli, angka fiktif). Seeder ini menolak berjalan di
> `APP_ENV=production` atau bila tabel kelompok sudah berisi data.

## Pengujian

```bash
php artisan test
```

142 pengujian (unit + fitur) memakai SQLite in-memory, antara lain:

- **Portal**: perhitungan dashboard terhadap data yang totalnya dihitung manual (termasuk kelompok yang sudah dihapus
  & sektor lain yang tidak boleh ikut terhitung), validasi filter, semua halaman, API peta, header keamanan.
- **Dashboard**: login (username/email, akun nonaktif, pembatasan percobaan), CRUD kelompok & komoditas (termasuk foto),
  input tanam per sektor, input panen (total = jumlah penyaluran, validasi tanggal/foto/harga), panen bertahap
  (panen ke-2 dst., tandai selesai/buka lagi, hapus panen menghitung ulang ringkasan), gagal panen sebagian/total,
  jenis panen otomatis dari komoditas & perkiraan berapa kali panen serta akhir panen (sekali panen langsung selesai), statistik per tanggal tiap kali
  panen, terlambat panen 7 hari terakhir di portal, hapus data, dan pengosongan cache portal setelah data berubah.
- **Peran**: staf tidak bisa melihat, mengisi, mengubah, atau menghapus data kelompok lain (termasuk lewat URL/form
  yang diubah), hanya menghapus data yang ia catat, tidak bisa mengubah nama/wilayah kelompok atau membuka menu admin;
  akses mengikuti penugasan terbaru; menu Pengguna (kata sandi sementara, penugasan, admin tidak bisa mengunci diri);
  riwayat aktivitas (setiap langkah tercatat atas nama pencatatnya, ringkasan & filter per petugas).

Pengujian yang sama juga lolos di MariaDB 10.11.

## Deploy ke hosting

Folder `public/build` (hasil `npm run build`) **ikut di-commit**, jadi server tidak memerlukan Node.js.
Jalankan ulang `npm run build` dan commit hasilnya setiap kali mengubah tampilan (Blade/CSS/JS).

```bash
composer install --no-dev --optimize-autoloader
cp .env.example .env     # lalu isi: APP_ENV=production, APP_DEBUG=false, APP_URL, DB_*
php artisan key:generate
php artisan migrate --force --seed
php artisan storage:link
php artisan buruansae:user admin --email=...   # akun pengelola pertama
php artisan optimize        # cache config, route, view
php artisan icons:cache
```

- Idealnya document root domain diarahkan ke folder `public/`. Bila hosting memaksa document root di folder proyek,
  file `.htaccess` di root meneruskan semua permintaan ke `public/` dan menolak akses ke file sensitif.
- File unggahan disimpan di `storage/app/public/images/`: `panen/` (foto hasil panen), `kelompok/` (foto lahan & ketua),
  dan langsung di `images/` (gambar komoditas, sama seperti aplikasi lama `storage/images`). Foto dari aplikasi lama
  ikut di repo; unggahan baru tidak. `public/storage` sebaiknya symlink dari `php artisan storage:link` (bukan folder
  biasa); bila hosting tidak mengizinkan symlink, gambar disajikan lewat route cadangan. Rincian di
  [`docs/DATABASE.md`](docs/DATABASE.md#gambar-dari-aplikasi-lama).
- Setelah mengubah `.env` di server, jalankan `php artisan optimize` lagi.
- `composer install` gagal dengan *Your Composer dependencies require a PHP version ">= 8.3.0"* berarti PHP di
  terminal masih versi lama. Pilih PHP 8.3 untuk website (hPanel Hostinger: Websites → Manage → Advanced →
  PHP Configuration), lalu buka ulang SSH. Bila `php -v` tetap versi lama, arahkan `php` & `composer` ke biner 8.3
  lewat alias (di Hostinger umumnya `/opt/alt/php83/usr/bin/php`; cek dengan `ls -d /opt/alt/php8*`). Symlink di
  `~/bin` tidak bisa dipakai di Hostinger: file di folder home tidak boleh dijalankan (*Permission denied*).

  ```bash
  P=/opt/alt/php83/usr/bin/php
  for f in ~/.bashrc ~/.bash_profile; do
    echo "alias php='$P'" >> $f
    echo "alias composer='$P $(command -v composer)'" >> $f
  done
  source ~/.bashrc
  php -v && composer --version    # keduanya harus menyebut PHP 8.3.x
  ```

  Jangan memakai `--ignore-platform-reqs`: kode butuh PHP 8.3, jadi aplikasi tetap akan gagal saat dijalankan.

### Deploy ulang (memperbarui aplikasi yang sudah berjalan)

Lewat SSH, di folder aplikasi:

```bash
php artisan down                                   # halaman "sedang pemeliharaan" selama update
git fetch origin
git reset --hard origin/NAMA_BRANCH                # atau: git pull, bila riwayat branch tidak ditulis ulang
composer install --no-dev --optimize-autoloader
php artisan migrate --force                        # aman walau tidak ada migration baru
php artisan optimize:clear && php artisan optimize # wajib: config, route, dan view di-cache ulang
php artisan icons:cache
php artisan up
```

- Tidak perlu `npm`: hasil build tampilan (`public/build`) ikut di-commit.
- Saat pertama memperbarui ke versi dengan peran admin/staf, `migrate` menjadikan **semua akun yang sudah ada admin**
  (sama seperti hak akses sebelumnya). Setelah itu buat akun staf dan kelompok binaannya dari menu Pengguna & petugas.
- Pembaruan yang menghapus kolom penyuluh & pendamping kelompok (diganti petugas yang ditugaskan): **backup database
  dulu** sebelum `migrate`, karena isi kedua kolom itu ikut terhapus. Nama lamanya tetap ada di database aplikasi lama.
- Pembaruan panen bertahap & gagal panen (migration `2026_12_09_000100_add_multiple_harvests_and_crop_failure`):
  **backup database dulu** sebelum `migrate`. Migration membuat tabel `harvests`, memindahkan setiap panen yang
  sudah tercatat menjadi panen ke-1 (ditandai selesai), dan mengaitkan penyalurannya. Total hasil di portal tidak
  berubah. Komoditas buah dan sayuran seperti cabai/tomat/terong otomatis ditandai "dipanen berkali-kali"; periksa
  di menu Komoditas.
- Database hasil impor data lama yang belum dibersihkan: jalankan sekali `php artisan buruansae:bersihkan-kelompok`
  (lihat [`docs/DATABASE.md`](docs/DATABASE.md#isian-0-di-data-kelompok)).
- `git reset --hard` membuang perubahan file yang tidak di-commit di server. Isi `.env`, `storage/` (unggahan), dan
  `vendor/` tidak ikut git, jadi aman.
- Jika memakai fitur Git di hPanel Hostinger (deploy otomatis), jalankan tetap perintah `composer install` sampai
  `php artisan up` di atas lewat SSH setelah deploy.

### Kelompok yang tercatat dobel

Data aplikasi lama menyimpan beberapa kelompok lebih dari sekali (nama sama di kelurahan yang sama). Gabungkan:

```bash
php artisan buruansae:gabung-kelompok-dobel --dry-run              # lihat dulu
php artisan buruansae:gabung-kelompok-dobel                        # gabungkan (RW sama atau salah satunya kosong)
php artisan buruansae:gabung-kelompok-dobel --gabung=456,477       # pasangan RW berbeda yang sudah dicek (id pertama dipertahankan)
```

Kelompok dengan data produksi terbanyak dipertahankan; data produksi, riwayat aktivitas, dan petugas dari salinan
dipindahkan ke sana, isian profil yang kosong dilengkapi, lalu salinannya dihapus (soft delete). Form kelompok kini
menolak nama yang sudah terdaftar di kelurahan yang sama.

## Memindahkan data dari database lama

Struktur tabel, pemetaan nama kolom lama → baru, dan langkah impor lengkap ada di [`docs/DATABASE.md`](docs/DATABASE.md).
Ringkasnya:

```bash
mysql -u root buruansae_lama < database/sql/persiapan_data_lama.sql   # di salinan database lama
php artisan migrate:fresh --seed
mysql -u root buruansae < database/sql/import_data_lama.sql
php artisan buruansae:bersihkan-kelompok     # kosongkan isian "0" / "-" dari aplikasi lama
php artisan cache:clear
```

## Struktur kode

```
app/Enums/SectorType.php            8 sektor: slug URL ↔ kode sektor di DB, label, satuan, isian form per sektor
app/Enums/UserRole.php              peran akun: admin, staff
app/Services/SectorDashboard.php    angka dashboard sektor publik (query agregat)
app/Services/HomeStatistics.php     angka ringkas beranda (di-cache, dikosongkan otomatis saat data berubah)
app/Services/ProductionRecorder.php simpan data tanam, tiap kali panen (termasuk gagal panen) & penyaluran, ringkasan panen, hapus
app/Http/Controllers/…              portal publik (Home, Sector, SectorVillage, News, Map, Api/Location)
app/Http/Controllers/Admin/…        dashboard pengelola (Auth, Dashboard, FarmerGroup, Commodity, Production, Harvest, User, Activity, Profile)
app/Policies/…                      hak akses per kelompok (staf hanya kelompok binaan); gate "admin" di AppServiceProvider
app/Http/Requests/…                 validasi form (filter publik, login, form dashboard)
app/Console/Commands/…              perintah buruansae:user, impor-petugas, sandi-sementara, bersihkan-kelompok & gabung-kelompok-dobel
app/Support/…                       format angka/tanggal, penyimpanan foto, cache portal
routes/web.php, admin.php, api.php  rute portal, dashboard (/admin), dan API
config/buruansae.php                kontak DKPP & pengaturan peta
resources/content/news.php          isi berita
resources/views/…                   Blade: portal publik, admin/, components/ (layout, form, dll.)
resources/js/…                      app.js (Alpine), dashboard.js (Chart.js), map.js (Leaflet), admin.js
database/migrations, seeders, sql   struktur DB baru, data acuan, data contoh, skrip impor data lama
tests/                              pengujian unit & fitur (portal dan dashboard)
```

## Catatan keamanan

- Repository versi lama menyimpan file `.env` beserta kredensial database. File itu kini tidak lagi dilacak Git
  (ada di `.gitignore`), tetapi masih tersimpan di riwayat commit lama — **segera ganti password database** yang pernah
  tercantum di sana.
- Repository `buruansae-dashboard` lama menyimpan dump database (`db_buruansae.sql`) dan berkas `pwlogin.txt`.
  Setelah dashboard ini dipakai, sebaiknya repository itu dijadikan privat/diarsipkan dan kata sandi yang pernah
  tersimpan di sana diganti.
