<?php

namespace App\Support;

use App\Models\Unit;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Satu definisi filter untuk halaman daftar: dipakai controller (menyaring query) DAN tampilan (`<x-filter-bar :filter>`).
 *
 *   $filter = FilterDaftar::untuk($request)
 *       ->cari(['dataPegawai.nama_lengkap', 'dataPegawai.nip'], 'Cari pegawai, contoh: Siti')
 *       ->pilihan('status', 'Status', ['pending' => 'Menunggu', ...])
 *       ->bagian('unit_kerja')
 *       ->rentangTanggal('tanggal', 'Tanggal')
 *       ->pertahankan(['bidang']);
 *   $query = $filter->terapkan($query);          // + $filter->paginasi($query)
 *
 * Konvensi parameter URL (satu kamus untuk semua halaman): q, status, jenis, bagian, tanggal_dari/tanggal_sampai
 * (rentang lain: {nama}_dari/{nama}_sampai), urut, per_page, page. Nilai di luar pilihan diabaikan.
 */
final class FilterDaftar
{
    /** Ukuran halaman bawaan & pilihan "per halaman" (daftar putih). */
    public const PER_HALAMAN = 15;

    public const PILIHAN_PER_HALAMAN = [15, 30, 50];

    /** @var list<array<string, mixed>> */
    private array $kontrol = [];

    /** @var array{kolom: list<string>, placeholder: string, label: string, nama: string}|null */
    private ?array $cari = null;

    /** @var list<string> parameter lain yang ikut terbawa saat kirim & reset (mis. bidang, tab) */
    private array $pertahankan = [];

    private int $bawaanPerHalaman = self::PER_HALAMAN;

    /** @var list<string> parameter yang ikut terkirim bersama form tetapi DIBUANG saat Reset (mis. filter dari grafik dashboard) */
    private array $hanyaKirim = [];

    /** @var array{urutOpsi: array<string,string>, urutAktif: string}|null */
    private ?array $urut = null;

    private function __construct(private readonly Request $request) {}

    public static function untuk(Request $request): self
    {
        return new self($request);
    }

    /** Kotak cari. Kolom boleh berelasi: 'dataPegawai.nama_lengkap'. */
    public function cari(array $kolom, string $placeholder, ?string $label = null, string $nama = 'q'): self
    {
        $this->cari = ['kolom' => $kolom, 'placeholder' => $placeholder, 'label' => $label ?? $placeholder, 'nama' => $nama];

        return $this;
    }

    /**
     * Pilihan tunggal. $terapkan: Closure($query, $nilai) bila bukan kolom biasa; $kolom: nama kolom (bawaan = $nama).
     *
     * @param  array<string, string>  $opsi  nilai => label
     */
    public function pilihan(string $nama, string $label, array $opsi, ?Closure $terapkan = null, ?string $kolom = null, ?string $bawaan = null): self
    {
        $this->kontrol[] = ['tipe' => 'pilihan', 'nama' => $nama, 'label' => $label, 'opsi' => $opsi, 'terapkan' => $terapkan, 'kolom' => $kolom ?? $nama, 'bawaan' => $bawaan];

        return $this;
    }

    /** Nilai filter Status khusus halaman persetujuan. */
    public const TUGAS = 'perlu_saya';

    public const SEMUA = 'semua';

    /**
     * Filter Status untuk daftar persetujuan: bila ada yang menunggu tindakan pengguna ($idTugas), bawaannya HANYA itu
     * (pilihan "Semua status" tetap tersedia); bila tidak ada, bawaannya semua seperti filter biasa.
     *
     * @param  array<string, string>  $opsi  nilai status => label
     * @param  list<int>  $idTugas  id baris yang bisa diproses pengguna ini
     */
    public function statusTugas(array $opsi, array $idTugas, string $labelTugas = 'Perlu persetujuan saya'): self
    {
        if (! $idTugas) {
            return $this->pilihan('status', 'Status', $opsi);
        }

        return $this->pilihan(
            'status',
            'Status',
            [self::TUGAS => $labelTugas . ' (' . count($idTugas) . ')', self::SEMUA => 'Semua status'] + $opsi,
            fn ($query, string $nilai) => match ($nilai) {
                self::TUGAS => $query->whereKey($idTugas),
                self::SEMUA => $query,
                default => $query->where('status', $nilai),
            },
            bawaan: self::TUGAS,
        );
    }

    /** Daftar sedang dibatasi ke yang menunggu tindakan pengguna? */
    public function hanyaTugas(): bool
    {
        return $this->nilai('status') === self::TUGAS;
    }

    /**
     * Permintaan dengan status "semua" bila status tidak dipilih — untuk kartu angka & ekspor, yang tidak ikut
     * dibatasi tampilan bawaan.
     */
    public static function semuaStatus(Request $request, bool $paksa = false): Request
    {
        return ! $paksa && $request->filled('status') ? $request : $request->duplicate(['status' => self::SEMUA] + $request->query());
    }

    /**
     * Filter Bagian (parameter `bagian`). $kolom = kolom bagian pada tabel utama, atau Closure($query, $nilai) bila lewat relasi.
     * Opsi mengikuti lingkup pengguna (kepala bagian hanya bagian yang dipimpin).
     */
    public function bagian(string|Closure $kolom = 'unit_kerja', string $label = 'Bagian', string $nama = 'bagian'): self
    {
        return $this->pilihan($nama, $label, array_combine(self::daftarBagian(), self::daftarBagian()), $kolom instanceof Closure ? $kolom : null, $kolom instanceof Closure ? null : $kolom);
    }

    /** Rentang tanggal: nama 'tanggal' → tanggal_dari/tanggal_sampai; nama lain → {nama}_dari/{nama}_sampai. */
    public function rentangTanggal(string $kolom, string $label, string $nama = 'tanggal'): self
    {
        $this->kontrol[] = ['tipe' => 'tanggal', 'nama' => $nama, 'label' => $label, 'kolom' => $kolom];

        return $this;
    }

    /**
     * Periode: [dari] s/d [sampai] untuk data yang punya tanggal mulai & selesai (mis. cuti). Yang tampil = data yang
     * rentangnya BERIRISAN dengan periode (cuti yang mulai sebelum periode tapi berlangsung di dalamnya ikut).
     * Parameter URL: {nama}_dari / {nama}_sampai (bawaan periode_dari / periode_sampai).
     */
    public function periode(string $kolomMulai, string $kolomSelesai, string $label, string $nama = 'periode'): self
    {
        $this->kontrol[] = ['tipe' => 'tanggal', 'nama' => $nama, 'label' => $label, 'kolom' => $kolomMulai, 'kolomSelesai' => $kolomSelesai];

        return $this;
    }

    /** Rentang tanggal pada kolom di RELASI (mis. kepegawaian.tanggal_masuk): hanya yang punya relasi & tanggal dalam rentang. */
    public function rentangRelasi(string $relasi, string $kolom, string $label, string $nama = 'tanggal'): self
    {
        $this->kontrol[] = ['tipe' => 'tanggal', 'nama' => $nama, 'label' => $label, 'kolom' => $kolom, 'relasi' => $relasi];

        return $this;
    }

    /** Pilih satu bulan (parameter `bulan`=YYYY-MM, bawaan bulan ini) pada kolom tanggal. Bukan filter "aktif": selalu ada nilainya. */
    public function bulan(string $kolom, string $label = 'Bulan', string $nama = 'bulan'): self
    {
        $this->kontrol[] = ['tipe' => 'bulan', 'nama' => $nama, 'label' => $label, 'kolom' => $kolom];

        return $this;
    }

    /** Bulan yang dipilih (awal bulan); tidak sah/kosong → bulan ini. */
    public function bulanDipilih(string $nama = 'bulan'): \Carbon\Carbon
    {
        $nilai = $this->request->query($nama);

        return is_string($nilai) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $nilai)
            ? \Carbon\Carbon::createFromFormat('Y-m-d', $nilai . '-01')->startOfDay()
            : now()->startOfMonth();
    }

    /** Parameter URL lain yang harus ikut terbawa (hidden) dan tidak hilang saat Reset. */
    public function pertahankan(array $nama, bool $saatReset = true): self
    {
        $this->pertahankan = array_values(array_unique([...$this->pertahankan, ...$nama]));
        if (! $saatReset) {
            $this->hanyaKirim = array_values(array_unique([...$this->hanyaKirim, ...$nama]));
        }

        return $this;
    }

    /** Pilihan urutan dari Urutan::terapkan(). */
    public function urut(array $hasilUrutan): self
    {
        $this->urut = $hasilUrutan;

        return $this;
    }

    /** Terapkan semua filter aktif ke query. */
    public function terapkan($query)
    {
        $this->terapkanCari($query);
        foreach ($this->kontrol as $k) {
            if ($k['tipe'] === 'pilihan') {
                $nilai = $this->nilaiPilihan($k);
                if ($nilai === null) {
                    continue;
                }
                $k['terapkan'] instanceof Closure ? ($k['terapkan'])($query, $nilai) : $query->where($k['kolom'], $nilai);
            } elseif ($k['tipe'] === 'bulan') {
                $awal = $this->bulanDipilih($k['nama']);
                $query->whereBetween($k['kolom'], [$awal->toDateString(), $awal->copy()->endOfMonth()->toDateString()]);
            } elseif (isset($k['kolomSelesai'])) {
                [$dari, $sampai] = FilterTanggal::rentang($this->request, $k['nama'] . '_dari', $k['nama'] . '_sampai');
                $query->when($dari, fn ($q) => $q->whereDate($k['kolomSelesai'], '>=', $dari->toDateString()))
                    ->when($sampai, fn ($q) => $q->whereDate($k['kolom'], '<=', $sampai->toDateString()));
            } elseif (isset($k['relasi'])) {
                if ($this->tanggalAktif($k['nama'])) {
                    $query->whereHas($k['relasi'], fn ($q) => FilterTanggal::terapkanNama($q, $k['kolom'], $this->request, $k['nama']));
                }
            } else {
                FilterTanggal::terapkanNama($query, $k['kolom'], $this->request, $k['nama']);
            }
        }

        return $query;
    }

    public function paginasi($query)
    {
        $hasil = $query->paginate($this->perHalaman());

        // Halaman kosong karena baris terakhirnya baru dihapus (atau URL lama): tampilkan halaman terakhir yang ada.
        if ($hasil->isEmpty() && $hasil->currentPage() > 1 && $hasil->lastPage() >= 1) {
            $hasil = $query->paginate($this->perHalaman(), ['*'], 'page', $hasil->lastPage());
        }

        return $hasil->withQueryString();
    }

    public function perHalaman(): int
    {
        $n = (int) $this->request->query('per_page');

        return in_array($n, self::PILIHAN_PER_HALAMAN, true) ? $n : $this->bawaanPerHalaman;
    }

    /** Ukuran halaman bawaan khusus halaman ini (harus salah satu PILIHAN_PER_HALAMAN), mis. Log = 30. */
    public function bawaan(int $perHalaman): self
    {
        $this->bawaanPerHalaman = in_array($perHalaman, self::PILIHAN_PER_HALAMAN, true) ? $perHalaman : self::PER_HALAMAN;

        return $this;
    }

    /** Ada filter yang sedang dipakai (cari, pilihan, atau tanggal)? Nilai kosong tidak dihitung. */
    public function adaFilter(): bool
    {
        if ($this->cari && trim((string) $this->request->query($this->cari['nama'])) !== '') {
            return true;
        }
        foreach ($this->kontrol as $k) {
            if ($k['tipe'] === 'bulan') {
                continue; // bulan selalu terpilih (bawaan bulan ini): bukan penyaring tambahan
            }
            // Pilihan yang masih bernilai bawaan bukan "filter aktif".
            if ($k['tipe'] === 'pilihan' ? $this->nilaiPilihan($k) !== ($k['bawaan'] ?? null) : $this->tanggalAktif($k['nama'])) {
                return true;
            }
        }

        return false;
    }

    /** Alamat halaman ini tanpa filter (parameter yang dipertahankan & per_page tetap). */
    public function urlReset(): string
    {
        $tetap = array_filter($this->request->only([...array_diff($this->pertahankan, $this->hanyaKirim), 'per_page']), fn ($v) => $v !== null && $v !== '');

        return $this->request->url() . ($tetap ? '?' . http_build_query($tetap) : '');
    }

    /** Data untuk komponen <x-filter-bar>. */
    public function untukTampilan(): array
    {
        $kontrol = array_map(function (array $k) {
            if ($k['tipe'] === 'pilihan') {
                $k['nilai'] = (string) ($this->nilaiPilihan($k) ?? '');
            } elseif ($k['tipe'] === 'bulan') {
                $k['nilai'] = $this->bulanDipilih($k['nama'])->format('Y-m');
            }
            unset($k['terapkan']);

            return $k;
        }, $this->kontrol);

        return [
            'cari' => $this->cari,
            'kataCari' => $this->cari ? (string) $this->request->query($this->cari['nama']) : '',
            'kontrol' => $kontrol,
            'pertahankan' => array_filter($this->request->only($this->pertahankan), fn ($v) => $v !== null && $v !== ''),
            'urut' => $this->urut,
            'perHalaman' => $this->perHalaman(),
            'pilihanPerHalaman' => self::PILIHAN_PER_HALAMAN,
        ];
    }

    /** Daftar bagian yang boleh dipilih pengguna ini (kepala bagian: yang dipimpin; lainnya: semua). */
    public static function daftarBagian(): array
    {
        $user = Auth::user();

        return $user instanceof User && $user->isKepalaBagian() ? array_values($user->unitsDipimpin()) : array_values(Unit::daftar());
    }

    /** Nilai pilihan yang berlaku: dari URL bila sah, kalau tidak nilai bawaan (bila ada), kalau tidak null (= semua). */
    private function nilaiPilihan(array $k): ?string
    {
        $nilai = $this->request->query($k['nama']);

        return is_string($nilai) && $nilai !== '' && array_key_exists($nilai, $k['opsi']) ? $nilai : ($k['bawaan'] ?? null);
    }

    /** Nilai pilihan (sudah divalidasi) untuk penyaringan koleksi di controller; null = tidak menyaring. */
    public function nilai(string $nama): ?string
    {
        foreach ($this->kontrol as $k) {
            if ($k['tipe'] === 'pilihan' && $k['nama'] === $nama) {
                return $this->nilaiPilihan($k);
            }
        }

        return null;
    }

    /** Kata cari yang diketik (kosong bila tidak ada). */
    public function kata(): string
    {
        return $this->cari ? trim((string) $this->request->query($this->cari['nama'])) : '';
    }

    private function tanggalAktif(string $nama): bool
    {
        [$dari, $sampai] = FilterTanggal::rentang($this->request, $nama . '_dari', $nama . '_sampai');

        return $dari !== null || $sampai !== null;
    }

    private function terapkanCari($query): void
    {
        $kata = $this->cari ? trim((string) $this->request->query($this->cari['nama'])) : '';
        if ($kata === '') {
            return;
        }
        $pola = '%' . addcslashes($kata, '%_\\') . '%';

        // Kolom dikelompokkan per relasi: 'a.b.kolom' → relasi 'a.b'.
        $kelompok = [];
        foreach ($this->cari['kolom'] as $kolom) {
            $pos = strrpos($kolom, '.');
            $kelompok[$pos === false ? '' : substr($kolom, 0, $pos)][] = $pos === false ? $kolom : substr($kolom, $pos + 1);
        }

        $query->where(function ($w) use ($kelompok, $pola) {
            foreach ($kelompok as $relasi => $kolom) {
                $isi = function ($q) use ($kolom, $pola) {
                    $q->where(function ($x) use ($kolom, $pola) {
                        foreach ($kolom as $k) {
                            $x->orWhere($k, 'like', $pola);
                        }
                    });
                };
                $relasi === '' ? $w->orWhere($isi) : $w->orWhereHas($relasi, $isi);
            }
        });
    }
}
