# Audit Konsistensi UI — Fase 1 (Audit) & Fase 2 (Desain)

Status: **disetujui, Fase 3 berjalan.** Keputusan: (1) pencarian memakai **debounce 1,5 dtk** (Enter / tombol Cari = seketika) — bukan Enter-saja; (2)–(5) sesuai usulan: filter Bagian di semua daftar pegawai-terkait, master baru Status Kerja (terkunci sebagian) & Kategori Pengumuman, migrasi dijalankan pengguna, Editor Data dikecualikan.

Progres Fase 3: ✅ `FilterDaftar` + `x-filter-bar :filter` + `[data-kirim-otomatis]`. ✅ Sudah dimigrasi: Pengajuan Lembur, Cuti, Izin, Formasi; Mutasi & Rangkap; Surat Peringatan; Evaluasi Kontrak; Riwayat Kontrak; Lamaran; Lowongan; Kelola Akun; Data Pegawai; Log Aktivitas; Pengaturan Absensi; Izin Telat & Pulang Cepat; Permintaan Ganti Sandi; riwayat pengajuan di portal pegawai (Cuti, Lembur, Izin — kini ada filter + paginasi). Semua pilihan filter memakai `data-kirim-otomatis` (tak ada lagi `onchange` inline). Semuanya kini punya filter Bagian (bila relevan), "per halaman" 15/30/50, dan Reset seragam. ⏳ Sengaja tidak dimigrasi: Absensi Harian & Rekap (hasil hitungan, bukan query; kontrol tanggal/periode khusus), Pengumuman & Notifikasi (umpan kartu, bukan tabel), Editor Data (alat Admin). ✅ Master: aktif/nonaktif untuk Bagian, Unit, Lokasi Kerja (nonaktif = tidak jadi pilihan baru; nilai lama tetap tampil di form ubah lewat `PilihanMaster`); master baru **Kategori Pengumuman** (CRUD + aktif/nonaktif, kategori `info` dikunci); saring klien master kini ikut ke URL (`?q=`); Status Kerja disatukan ke konstanta (bukan master, lihat 4b). ✅ Jabatan juga sudah punya aktif/nonaktif (nonaktif keluar dari peta jabatan per bagian; nilai lama tetap sah). ✅ Halaman daftar yang kosong karena baris terakhirnya dihapus otomatis menampilkan halaman terakhir. ⏳ Tersisa hanya halaman yang sengaja berbeda: Notifikasi, Editor Data, Pengumuman (umpan), Absensi Harian & Rekap.
Catatan konvensi: parameter lama dipertahankan di Data Pegawai (`unit_kerja`, `unit_organisasi`, `status_rekrutmen`) karena dipakai tautan dashboard; Log memakai `tanggal_dari/sampai` (sebelumnya `dari/sampai`).

**Stack nyata:** Laravel + Blade (komponen `<x-…>`), Bootstrap 5, tanpa React/Vue. Karena itu "komponen" di dokumen ini = komponen Blade (`resources/views/components`) + helper PHP, bukan `<PageLayout>` ala React.

**Cara audit:** pemindaian statis semua view (`resources/views`, 245 berkas) + pembacaan controller/model. Belum dilihat di browser, jadi temuan visual (spasi, warna) di bawah ini hanya yang bisa dipastikan dari kode.

---

## Ringkasan temuan (baca ini dulu)

1. **Kondisinya lebih rapi dari yang dikira.** 23 halaman daftar admin sudah memakai `x-filter-bar` (dan hampir semuanya juga `x-page-header`, `x-table`, `x-table-empty`, `x-pagination`): `x-page-header`, `x-filter-bar`, `x-table` (+ `x-table-empty`, `x-pagination`). Perombakan UI Batch 1–4 sudah menyatukan kerangkanya. Jadi pekerjaan terbesar **bukan** membuat layout baru, melainkan menutup celah: filter yang tidak lengkap, 5 halaman yang masih "pola sendiri", ukuran halaman yang tidak seragam, dan master data yang tidak setara.
2. **Masalah terbesar ada di isi filter, bukan di kerangka.** Setiap halaman menulis ulang `<select … onchange="this.form.submit()">` sendiri (±35 tempat) dan controller menyaring query dengan kodenya sendiri. Akibatnya halaman kembar punya filter berbeda (lihat matriks 3).
3. **Master data tidak setara:** dari 6 master referensi (Bagian, Unit, Jabatan, Lokasi, Role, Hari libur), semuanya sudah punya jejak audit (`DicatatLog`; koreksi dari versi awal dokumen ini), tetapi hanya Role & Hari libur yang punya aktif/nonaktif.
4. **Ada satu benturan dengan permintaan Anda sebelumnya** (debounce vs cari manual) — lihat "Keputusan yang saya butuhkan".

---

## FASE 1 — AUDIT

### 1. Peta halaman

| Pola | Halaman | Kerangka sekarang |
|---|---|---|
| **Daftar admin (server-side, paginasi)** | Data Pegawai, Mutasi & Rangkap, Evaluasi Kontrak, Riwayat Kontrak, Kelola Akun, Izin, Pengajuan Cuti, Pengajuan Lembur, Pengajuan Formasi, Lamaran, Lowongan, Log Aktivitas, Pengaturan Absensi, Import Data Mesin | header → (stat) → kartu → `x-filter-bar` → `x-table` → `x-pagination` |
| **Daftar admin (tanpa paginasi)** | Absensi Harian, Rekap Absensi, Izin Telat & Pulang Cepat, Surat Peringatan | sama, tetapi semua baris dimuat sekaligus |
| **Master data** | Bagian & Koordinator, Master Unit, Master Jabatan, Master Lokasi Kerja, Master Role, Tangga Alur, Kalender (hari libur) | header → kartu → `x-filter-bar` (saring di sisi klien) → tabel → modal tambah/ubah |
| **Form** | Pegawai (tambah/ubah), Mutasi (tambah/ubah), Lowongan, Akun, Role, Tangga Alur, Pengajuan Formasi, Lamaran internal, Pengumuman, Editor Data | `x-form-section` di dalam kartu |
| **Detail** | Pegawai, Lamaran, Evaluasi Kontrak, Cuti/Lembur/Izin, Absensi per pegawai | header + kolom kiri/kanan |
| **Dashboard** | Admin, Pegawai | kartu statistik + tabel ringkas |
| **Portal pegawai** | Pengajuan Cuti, Lembur, Izin, Data Saya, Absensi Saya | header → statistik → form → tabel riwayat |
| **Publik / tamu / pelamar** | Lowongan publik, Jadwal kandidat, Lamaran pelamar, login/daftar | layout terpisah (tanpa panel admin) |
| **Di luar pola** | Editor Data (daftar), Notifikasi, Pengumuman (daftar & absen), Permintaan Ganti Sandi, Dashboard (filter unit) | lihat matriks 2 |

### 2. Matriks konsistensi halaman ("kembar")

**A. Pengajuan sisi admin — Cuti, Lembur, Izin (kembar paling jelas)**

| Aspek | Cuti | Lembur | Izin | Formasi |
|---|---|---|---|---|
| Kerangka (header→kartu→filter→tabel→paginasi) | ✅ | ✅ | ✅ | ✅ |
| Eyebrow | Data Pengajuan | Data Pengajuan | Data Pengajuan | Rekrutmen |
| Chip tab bidang GM | ✅ | ✅ | ✅ | ❌ |
| Filter status | ✅ | ✅ | ✅ | ✅ |
| Filter jenis | ✅ (`jenis_cuti`) | — (tidak ada jenis) | ✅ (`jenis`) | — |
| Filter tanggal | mulai **+ selesai** | tanggal | tanggal | diajukan |
| Label tanggal | "Tgl mulai"/"Tgl selesai" | "Tanggal" | "Tanggal" | "Diajukan" |
| Filter **bagian/unit** | ❌ | ❌ | ❌ | ❌ |
| Jumlah kolom tabel | 6 | 6 | 5 | 6 |
| Nama parameter jenis | `jenis_cuti` | – | `jenis` | – |

→ Kerangka sama; selisihnya ada di **filter** (bagian tidak ada di keempatnya) dan penamaan.

**B. Pengajuan sisi pegawai — Cuti, Lembur, Izin**

| Aspek | Cuti | Lembur | Izin |
|---|---|---|---|
| Kartu statistik | 5 | 3 | 3 |
| Jumlah `x-card` | 5 | 4 | 4 |
| Filter / cari / urut riwayat | ❌ | ❌ | ❌ |
| Paginasi riwayat | ❌ | ❌ | ❌ |

→ Tiga halaman satu pola (statistik → form → riwayat) tetapi jumlah kartu & statistik berbeda dan **riwayatnya tak bisa disaring/dipaginasi** (akan panjang seiring waktu).

**C. Master data — Unit, Unit Organisasi, Jabatan, Lokasi Kerja, Role**

| Aspek | Bagian | Unit | Jabatan | Lokasi | Role |
|---|---|---|---|---|---|
| Kolom "No" | ✅ | ✅ | ❌ | ✅ | ❌ |
| Chip saring | ❌ | ❌ | ✅ (dipakai) | ❌ | ✅ (jenis) |
| Kartu statistik | ❌ | ❌ | ❌ | ❌ | ✅ |
| Kolom "dipakai/jumlah" | Pegawai | Pegawai Aktif | Dipakai | Pegawai Aktif + Lowongan | Akun |
| Aktif/nonaktif | ❌ | ❌ | ❌ | ❌ | ✅ |
| Log perubahan (`DicatatLog`) | ✅ | ✅ | ✅ | ✅ | ✅ |
| Hapus bila dipakai | diblokir | diblokir | diblokir | diblokir | akun dipindah ke role pengganti |
| Cari | klien | klien | klien | klien | klien |

**D. Halaman yang memakai pola sendiri (tidak lewat komponen standar)**

| Halaman | Penyimpangan |
|---|---|
| Editor Data (daftar) | `<table>` mentah, panel manual, form filter manual |
| Notifikasi | form GET manual, tanpa kolom cari |
| Pengumuman (daftar & absen acara) | form GET manual |
| Permintaan Ganti Sandi | tanpa filter/cari (hanya paginasi 20) |
| Dashboard Admin | filter unit manual |
| Lowongan publik | filter manual (layout publik; wajar berbeda) |
| `admin/partials/keluar-masuk`, `partials/viz/kolom` | `<table>` mentah (potongan kecil) |

### 3. Matriks filter & search

Legenda: ✅ ada · ❌ belum ada padahal relevan · — tidak relevan · (K) saring di sisi klien tanpa muat ulang.

| Halaman | Cari | Status | Jenis | Bagian | Tanggal | Urut | Reset | Chip | Ekspor |
|---|---|---|---|---|---|---|---|---|---|
| Data Pegawai | ✅ | ✅ | — | ✅ + Unit | ✅ (masuk, kontrak) | ✅ | ✅ | ✅ | ✅ |
| Mutasi & Rangkap | ✅ | ✅ | ✅ | ❌ | ✅ (mulai, selesai) | ✅ | ✅ | — | ✅ |
| Surat Peringatan | ✅ | — | — | ❌ | bulan | ✅ | ✅ | — | ✅ |
| Evaluasi Kontrak | ✅ | tab | — | ❌ | ✅ (habis) | ✅ | ✅ | ✅ | ✅ |
| Riwayat Kontrak | ✅ | tab | — | ✅ | — | ✅ | ✅ | ✅ | ✅ |
| Kelola Akun | ✅ | — | role | ✅ + Unit | ✅ | ✅ | ✅ | — | ✅ |
| Izin | ✅ | ✅ | ✅ | ❌ | ✅ | ✅ | ✅ | GM | ✅ |
| Pengajuan Cuti | ✅ | ✅ | ✅ | ❌ | ✅ ×2 | ✅ | ✅ | GM | ✅ |
| Pengajuan Lembur | ✅ | ✅ | — | ❌ | ✅ | ✅ | ✅ | GM | ✅ |
| Pengajuan Formasi | ✅ | ✅ | — | ❌ | ✅ | ✅ | ✅ | — | ✅ |
| Lamaran | ✅ | ✅ | jalur | ❌ | ✅ | ✅ | ✅ | — | ✅ |
| Lowongan | ✅ | ✅ | — | ❌ | ✅ | ✅ | ✅ | — | ✅ |
| Log Aktivitas | ✅ | ✅ | aksi, modul, role | — | ✅ (salinan manual komponen tanggal, parameter `dari/sampai`) | ✅ | ✅ | — | ✅ |
| Absensi Harian | ✅ | chip | — | ✅ | satu hari | ✅ | ✅ | ✅ | ✅ |
| Rekap Absensi | ✅ | — | — | ✅ | periode | ✅ | ✅ | — | ✅ |
| Izin Telat/Pulang | ✅ | chip | — | ❌ | bulan | — | ✅ | ✅ | ✅ |
| Pengaturan Absensi | ✅ | ✅ | — | ✅ | — | ✅ | ✅ | ✅ | ✅ |
| Import Data Mesin | ❌ | — | — | — | ❌ | — | — | — | ✅ |
| Master (5 halaman) | ✅ (K) | — | chip (2) | — | — | — | — | — | ✅ |
| Permintaan Ganti Sandi | ❌ | ❌ | — | — | ❌ | — | — | — | ❌ |
| Pengajuan (portal pegawai) ×3 | ❌ | ❌ | ❌ | — | ❌ | — | — | — | — |
| Notifikasi | ❌ | ✅ | ✅ | — | — | — | manual | — | — |
| Pengumuman | ✅ | ✅ | ✅ | — | — | ✅ | manual | ✅ | — |

**Inkonsistensi perilaku (bukan hanya isi):**

| Perilaku | Kondisi sekarang |
|---|---|
| Cara menerapkan | Dropdown: kirim **seketika** (`onchange`, ±35 salinan kode). Cari: Enter/tombol Cari. Tanggal: tunggu tahun valid + 0,9 dtk. Tidak ada tombol "Terapkan" |
| Reset | Tombol "Reset filter" hanya muncul **setelah** ada filter; di halaman manual (Notifikasi, Pengumuman) beda bentuk |
| Sinkron ke URL | ✅ di semua halaman server-side (query string + `withQueryString`). ❌ di 5 master (saring sisi klien, hilang saat muat ulang) |
| Nilai bawaan | tidak seragam: tab bawaan "tugas" bila ada, "menunggu" bila tidak (Evaluasi); `status=Aktif` (Riwayat Kontrak); `bidang=saya` (pengajuan) |
| Penamaan parameter | `jenis_cuti` vs `jenis` vs `kategori`; `unit_kerja` vs `unit` vs `bagian`; `dari/sampai` vs `tanggal_dari/tanggal_sampai` |
| Label tanggal | "Tgl mulai", "Tanggal", "Diajukan", "Habis kontrak", "Tgl masuk" — tanpa aturan |
| Ukuran halaman | 10 (Import), 12 (Pengumuman, Lowongan publik), **15** (±9 halaman), 20 (Mutasi, Riwayat Kontrak, Permintaan Sandi), 25 (Pengaturan Absensi, Editor Data), 30 (Log). Tidak ada pilihan "per halaman" |
| Penyaringan di controller | ditulis ulang per controller (`when(...)`, `whereHas(...)`); tidak ada kelas bersama |

### 4. Matriks tabel & master data

**4a. Tabel referensi yang sudah punya master (CRUD admin)**

| Data | Halaman | Tabel DB | Aktif/Nonaktif | Log perubahan | Dilindungi saat dipakai |
|---|---|---|---|---|---|
| Bagian | Bagian & Koordinator | `units` | ❌ | ✅ | ✅ |
| Unit | Master Unit | `unit_organisasis` | ❌ | ✅ | ✅ |
| Jabatan | Master Jabatan | `jabatans` | ❌ | ✅ | ✅ |
| Lokasi kerja | Master Lokasi Kerja | `lokasi_kerjas` | ❌ | ✅ | ✅ |
| Role & hak akses | Master Role | `roles`, `permissions` | ✅ | ✅ | ✅ |
| Hari libur | Kalender | `hari_liburs` | ✅ | ✅ | — |
| Tangga alur persetujuan | Tangga Alur | `tangga_alurs` | — | ✅ | — |
| Riwayat kontrak pegawai | Riwayat Kontrak | `kontrak_pegawais` | — | ✅ | — |

Catatan: `config('kepegawaian.unit_kerja|lokasi_kerja|jabatan')` masih ada tetapi `AppServiceProvider` menggantinya dengan isi database saat berjalan — jadi berfungsi sebagai cadangan, bukan sumber ganda.

**4b. Daftar referensi yang BELUM punya master (hard-code)**

| Data | Di mana | Dipakai oleh logika? | Rekomendasi |
|---|---|---|---|
| Status kerja (Tetap, Kontrak, Magang, Harian Lepas, Probation) | tertulis di `pegawai/create` & `edit` | **Ya** — kode membandingkan teks `'Tetap'` | ~~Master terkunci sebagian~~ **Diputuskan TIDAK dijadikan master**: kolom `status_kerja` bertipe enum di database dan dipakai ±12 tempat (validasi, dashboard, ekspor, logika kontrak). Daftarnya disatukan jadi satu konstanta `Kepegawaian::STATUS_KERJA` |
| Kategori pengumuman (5 + ikon + warna) | `Pengumuman::KATEGORI` | Tidak (hanya tampilan) | **Master biasa** — aman, nilai tinggi untuk admin |
| Jenis kontrak (Training, PKWT 1–6, PKWTT, Magang, Lainnya) | `KontrakPegawai::JENIS` | Ya (hitungan "kontrak ke-N") | **Tetap konstanta** — terikat aturan hitung |
| Jenis cuti besar + durasi + aturan | `PengajuanCuti::KATEGORI_*` | **Ya, sangat** (UU 13/2003, batas hari, gender) | **Jangan dijadikan master bebas.** Cukup halaman referensi hanya-baca "Aturan Cuti"; ubah lewat kode |
| Jenis izin (keluar/telat/tidak masuk) | `PengajuanIzinKeluar::JENIS` | Ya | Tetap konstanta |
| Jenis hari libur | `HariLibur::JENIS` | Ringan | Tetap konstanta |
| Agama, pendidikan, status nikah | `ProfilController::AGAMA` dll. | Tidak | **Tidak perlu master**; cukup satu daftar konstanta bersama (hilangkan salinan ganda) |
| 50 butir penilaian kontrak | `config/penilaian_kontrak.php` | Ya (nomor = kunci data tersimpan) | Tetap config; halaman hanya-baca bila perlu |
| Aturan unit: `unit_tanpa_pengajuan`, `unit_langsung_pembina`, `jabatan_tanpa_lembur`, `gm_bidang` | `config/kepegawaian.php` | **Ya** (aturan alur) | Calon master "Aturan Bagian" — **keputusan di bawah** |

**4c. Tabel transaksional (bukan master — jangan diubah polanya):** pengajuan cuti/lembur/izin/formasi, lamaran, absensi, log aktivitas, notifikasi, evaluasi, SP, penugasan, import absensi.

### 5. Prioritas refactor (dampak vs usaha)

| # | Pekerjaan | Dampak | Usaha | Catatan |
|---|---|---|---|---|
| 1 | **`FilterDaftar` (kelas PHP) + `x-filter-bar` berbasis konfigurasi** — satu definisi filter dipakai controller & view | Tinggi | Sedang | Menghapus ±35 salinan `onchange`, menyatukan nama parameter, label, reset |
| 2 | Tambah filter **Bagian** di Cuti, Lembur, Izin, Formasi, Mutasi, SP, Evaluasi | Tinggi | Rendah (setelah #1) | Celah terbesar yang terasa pengguna |
| 3 | Ukuran halaman seragam (15) + pilihan "per halaman" | Sedang | Rendah | Satu konstanta + satu komponen |
| 4 | Pengajuan sisi pegawai: filter status + paginasi riwayat; samakan jumlah kartu | Sedang | Rendah–sedang | |
| 5 | Master: tambahkan aktif/nonaktif + log ke Bagian, Unit, Lokasi, Role; samakan kolom (No, Dipakai, Status, Aksi) | Sedang | Sedang | Perlu migrasi |
| 6 | Master baru: Status Kerja (terkunci sebagian), Kategori Pengumuman | Sedang | Sedang | |
| 7 | Rapikan 5 halaman di luar pola (Notifikasi, Pengumuman, Permintaan Sandi, Editor Data, Dashboard) | Rendah–sedang | Sedang | Editor Data sengaja berbeda (alat Admin) — boleh dikecualikan |
| 8 | Keadaan memuat: skeleton/redup seragam; saat ini hanya meredup | Rendah | Rendah | |
| 9 | Master data klien (K) ikut sinkron URL (`?q=`) | Rendah | Rendah | |

---

## FASE 2 — DESAIN SOLUSI

### 1. Komponen yang dibuat / diubah

Prinsip: **pakai yang sudah ada**, hanya tambah yang benar-benar kurang.

| Komponen | Status | Props / peran |
|---|---|---|
| `x-page-header` | ada | tetap |
| `x-card`, `x-table`, `x-table-empty`, `x-pagination`, `x-chip`, `x-badge` | ada | tetap; `x-pagination` ditambah pilihan "per halaman" |
| **`x-filter-bar`** | **diubah** | tambah prop `:filter="$filter"` (objek `FilterDaftar`) yang merender kontrol otomatis; mode lama (slot) tetap berjalan agar halaman lain tidak patah |
| **`App\Support\FilterDaftar`** | **baru** | definisi filter fluent; `terapkan($query)`, `kontrol()` untuk view, `adaFilter()`, `urlReset()` |
| **`x-daftar-halaman`** (opsional) | baru | pembungkus header→kartu→filter→tabel→paginasi supaya halaman daftar baru cukup ±15 baris |
| **`x-master-halaman`** | baru | kerangka master: kolom No/Nama/Dipakai/Status/Aksi + modal tambah/ubah + hapus terlindungi |
| `App\Models\Concerns\MasterData` | baru | `aktif`, `urutan`, `dipakai()`, `scopeAktif`, + `DicatatLog` |

### 2. Konvensi filter & search

| Aturan | Keputusan usulan |
|---|---|
| Urutan kontrol | Cari → Status → Jenis → Bagian → Rentang tanggal → Urut → (chip tab) |
| Filter **wajib** di halaman daftar pegawai-terkait | Cari + Status + **Bagian** + Rentang tanggal utama |
| Penamaan parameter | `q`, `status`, `jenis`, `bagian`, `tanggal_dari`, `tanggal_sampai`, `urut`, `arah`, `per_page`, `page` — satu kamus, tidak boleh `jenis_cuti`/`unit_kerja` baru |
| Label tanggal | "Tanggal" bila satu; bila dua: "Tgl mulai"/"Tgl selesai" |
| Terapkan | Dropdown & tanggal: otomatis. Cari: **lihat keputusan #1**. Tombol Terapkan tidak dipakai (tidak perlu) |
| Reset | Selalu tampil di kanan bilah, nonaktif bila tidak ada filter |
| Sinkron URL | Semua (server-side sudah; master klien ditambah `?q=` lewat `history.replaceState`) |
| Ukuran halaman | 15 bawaan; pilihan 15/30/50 (daftar putih); Log 30 tetap |
| Keadaan | kosong: `x-table-empty` (dengan "Reset filter" bila sedang menyaring); memuat: panel meredup + skeleton baris; galat: banner "Coba lagi" yang sudah ada |

### 3. Konvensi master table

Kolom standar: **No · Nama · (kolom spesifik) · Dipakai · Status (Aktif/Nonaktif) · Aksi (Ubah, Nonaktifkan/Aktifkan, Hapus)**.
- Tambah/ubah lewat modal (pola sekarang), galat tampil di dalam modal (sudah ada).
- **Hapus** hanya bila tidak dipakai; bila dipakai → tombol Nonaktifkan (data lama tetap utuh, tidak muncul di pilihan baru).
- Semua master memakai `DicatatLog` (jejak: siapa, kapan, sebelum/sesudah).
- Urutan manual (`urutan`) + saring (cari + chip Aktif/Nonaktif).
- Master yang terkunci sebagian: baris bersistem tidak bisa dihapus/diganti kodenya.

### 4. Contoh migrasi satu halaman — Pengajuan Lembur (admin)

**Sebelum** (`admin/pengajuan-lembur/index.blade.php`, bilah filter; controller menyaring sendiri):

```blade
<x-filter-bar :action="route('admin.pengajuan-lembur.index')"
    search="Cari pegawai, contoh: Siti" search-label="Cari pengajuan lembur menurut nama atau NIP pegawai"
    :count="$pengajuanLemburs->total()" unit="pengajuan" :filtered="$adaFilter" :reset="$reset">
    <select name="status" class="form-select form-select-sm" aria-label="Saring status" onchange="this.form.submit()">
        <option value="">Semua status</option>
        @foreach ($statusOptions as $k => $v)<option value="{{ $k }}" @selected(request('status') === $k)>{{ $v }}</option>@endforeach
    </select>
    @include('partials.filter-tanggal', ['tanggalLabel' => 'Tanggal'])
    <x-slot:hidden><input type="hidden" name="bidang" value="{{ request('bidang', 'saya') }}"></x-slot:hidden>
    <x-slot:chips>@include('admin.partials.gm-bidang-tabs', [...])</x-slot:chips>
</x-filter-bar>
```
```php
// Controller: when(status) + when(q → whereHas...) + FilterTanggal::terapkan(...) ditulis tangan
```

**Sesudah:**

```php
// Controller
$filter = FilterDaftar::untuk($request)
    ->cari(['dataPegawai.nama_lengkap', 'dataPegawai.nip'], 'Cari pegawai, contoh: Siti')
    ->pilihan('status', 'Status', PengajuanLembur::STATUS_LABEL)
    ->pilihan('bagian', 'Bagian', Unit::daftar(), fn ($q, $v) => $q->whereHas('dataPegawai.kepegawaian', fn ($k) => $k->where('unit_kerja', $v)))
    ->rentangTanggal('tanggal', 'Tanggal', 'tanggal_lembur');
$pengajuanLemburs = $filter->terapkan($query)->paginate(FilterDaftar::PER_HALAMAN)->withQueryString();
```
```blade
<x-filter-bar :filter="$filter" :count="$pengajuanLemburs->total()" unit="pengajuan">
    <x-slot:chips>@include('admin.partials.gm-bidang-tabs', [...])</x-slot:chips>
</x-filter-bar>
```
Hasil: ±20 baris view → 4; filter **Bagian** ikut muncul otomatis; parameter, label, Reset, dan `per_page` seragam. Halaman Cuti/Izin/Formasi/Mutasi/SP/Evaluasi dimigrasi dengan pola yang sama, satu per satu.

### 5. Rencana Fase 3 (bertahap, 1 commit per langkah)

1. `FilterDaftar` + `x-filter-bar` mode konfigurasi (kode baru, tanpa memindah halaman) → uji dengan Pengajuan Lembur.
2. Migrasi halaman daftar (urut: Lembur → Cuti → Izin → Formasi → Mutasi → SP → Evaluasi → Riwayat Kontrak → sisanya) + filter Bagian.
3. Ukuran halaman & pilihan "per halaman".
4. Portal pegawai: filter + paginasi riwayat.
5. Master: migrasi `aktif` + log, `x-master-halaman`, samakan kolom.
6. Master baru (Status Kerja, Kategori Pengumuman).
7. Rapikan halaman di luar pola.
