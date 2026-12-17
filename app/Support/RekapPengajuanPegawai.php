<?php

namespace App\Support;

use App\Models\DataPegawai;
use App\Models\PengajuanCuti;
use App\Models\PengajuanIzinKeluar;
use App\Models\PengajuanLembur;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Ekspor "Rekap" cuti, lembur & izin: setiap kejadian yang DISETUJUI dirinci per pegawai (bukan sekadar hitungan).
 *  - Cuti Tahunan: satu baris per pegawai, kolom Cuti 1..6 (tanggal), total & sisa jatah 12 hari.
 *  - Cuti Besar / Lembur / Izin (keluar, telat masuk, tidak masuk): nama pegawai digabung, tiap kejadian satu baris,
 *    subtotal per pegawai, dan total seluruh pegawai di baris paling bawah.
 * Pegawai & isi mengikuti hak lihat dan filter yang sedang aktif di halamannya (status diabaikan: hanya yang disetujui).
 */
class RekapPengajuanPegawai
{
    public const CUTI_JENIS = ['tahunan' => 'Cuti Tahunan', 'besar' => 'Cuti Besar'];

    private const BULAN = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    private const SEMUA_PEGAWAI = 'SELURUH PEGAWAI';

    /** Tahun rekap dari ?tahun=; bawaan tahun berjalan, dibatasi agar tidak ngawur. */
    public static function tahun(Request $request): int
    {
        $tahun = (int) $request->query('tahun', now()->year);

        return $tahun >= 2000 && $tahun <= now()->year + 1 ? $tahun : now()->year;
    }

    /**
     * Tahun yang punya data disetujui di $pengajuanTerlihat (terbaru dulu) untuk menu pilihan tahun; kosong bila belum ada data.
     * $saring: batasan tambahan (mis. hanya satu jenis), berupa Closure($query).
     *
     * @return list<int>
     */
    public static function tahunTersedia(Builder $pengajuanTerlihat, string $kolomTanggal, ?\Closure $saring = null): array
    {
        $model = $pengajuanTerlihat->getModel();
        $kolom = $model->qualifyColumn($kolomTanggal);

        return (clone $pengajuanTerlihat)->reorder()->where($model->qualifyColumn('status'), 'approved')
            ->when($saring, fn ($q) => $q->where($saring))
            ->selectRaw("YEAR({$kolom}) as tahun_rekap")->distinct()->pluck('tahun_rekap')
            ->filter()->map(fn ($t) => (int) $t)->sortDesc()->values()->all();
    }

    /**
     * Tahun tersedia per jenis cuti (sama dengan isi rekapnya: Umrah masuk Cuti Tahunan dan Cuti Besar).
     *
     * @return array<string, list<int>>
     */
    public static function tahunCuti(Builder $pengajuanTerlihat): array
    {
        return [
            'tahunan' => self::tahunTersedia($pengajuanTerlihat, 'tanggal_mulai', fn ($q) => $q->where('jenis_cuti', PengajuanCuti::JENIS_TAHUNAN)
                ->orWhereIn('kategori_cuti_besar', PengajuanCuti::KATEGORI_HABISKAN_TAHUNAN)),
            'besar' => self::tahunTersedia($pengajuanTerlihat, 'tanggal_mulai', fn ($q) => $q->where('jenis_cuti', PengajuanCuti::JENIS_BESAR)),
        ];
    }

    /**
     * Tahun tersedia per jenis izin (data lama tanpa jenis dihitung Izin Keluar).
     *
     * @return array<string, list<int>>
     */
    public static function tahunIzin(Builder $pengajuanTerlihat): array
    {
        $hasil = [];
        foreach (array_keys(PengajuanIzinKeluar::JENIS) as $jenis) {
            $hasil[$jenis] = self::tahunTersedia($pengajuanTerlihat, 'tanggal', fn ($q) => $jenis === PengajuanIzinKeluar::JENIS_JAM
                ? $q->where('jenis', $jenis)->orWhereNull('jenis')
                : $q->where('jenis', $jenis));
        }

        return $hasil;
    }

    // ---------------------------------------------------------------- Cuti

    public static function cuti(Builder $pengajuanTerlihat, Request $request): BinaryFileResponse
    {
        $tahun = self::tahun($request);

        return $request->query('rekap_jenis') === 'besar'
            ? self::cutiBesar($pengajuanTerlihat, $tahun)
            : self::cutiTahunan($pengajuanTerlihat, $tahun, $request);
    }

    /**
     * Cuti tahunan: Nama | Cuti 1 | Total Cuti 1 | Sisa | … sampai Cuti 6 | Total Cuti Pegawai | Sisa Cuti Pegawai.
     * Umrah (cuti besar yang memotong jatah tahunan) ikut mengisi kolom Cuti dengan keterangan "(Umrah)".
     * Daftar pegawai mengikuti filter; isi tiap pegawai adalah SELURUH cuti disetujuinya pada tahun itu (agar sisanya benar).
     */
    private static function cutiTahunan(Builder $pengajuanTerlihat, int $tahun, Request $request): BinaryFileResponse
    {
        $idPegawai = self::idPegawai($pengajuanTerlihat, $request);
        $kuota = PengajuanCuti::ANNUAL_QUOTA;

        $cuti = PengajuanCuti::whereIn('data_pegawai_id', $idPegawai)
            ->where('status', PengajuanCuti::STATUS_APPROVED)->whereYear('tanggal_mulai', $tahun)
            ->where(fn ($q) => $q->where('jenis_cuti', PengajuanCuti::JENIS_TAHUNAN)
                ->orWhereIn('kategori_cuti_besar', PengajuanCuti::KATEGORI_HABISKAN_TAHUNAN))
            ->orderBy('tanggal_mulai')->orderBy('id')->get()->groupBy('data_pegawai_id');

        // Maksimum 6 pengajuan per tahun; kolom bertambah bila Admin pernah melampaui batas itu.
        $jumlahKolom = max(PengajuanCuti::MAX_PENGAJUAN_PER_TAHUN, (int) $cuti->map->count()->max());

        $judul = ['Nama Pegawai'];
        for ($i = 1; $i <= $jumlahKolom; $i++) {
            array_push($judul, "Cuti {$i}", "Total Cuti {$i}", 'Sisa');
        }
        array_push($judul, 'Total Cuti Pegawai', 'Sisa Cuti Pegawai');

        $baris = [];
        $totalKolom = array_fill(0, $jumlahKolom, 0);
        $totalSemua = 0;
        foreach (DataPegawai::whereIn('id', $idPegawai)->orderBy('nama_lengkap')->get() as $pegawai) {
            $sisa = $kuota;
            $total = 0;
            $isi = [$pegawai->nama_lengkap];
            $daftar = $cuti->get($pegawai->id, collect())->values();
            for ($i = 0; $i < $jumlahKolom; $i++) {
                $c = $daftar->get($i);
                if (! $c) {
                    array_push($isi, '', '', '');

                    continue;
                }
                $sisa = max(0, $sisa - (int) $c->lama_cuti);
                $total += (int) $c->lama_cuti;
                $totalKolom[$i] += (int) $c->lama_cuti;
                $umrah = in_array($c->kategori_cuti_besar, PengajuanCuti::KATEGORI_HABISKAN_TAHUNAN, true) ? ' (Umrah)' : '';
                array_push($isi, self::rentang($c->tanggal_mulai, $c->tanggal_selesai) . $umrah, (int) $c->lama_cuti, $sisa);
            }
            array_push($isi, $total, $sisa);
            $totalSemua += $total;
            $baris[] = $isi;
        }

        $akhir = [self::SEMUA_PEGAWAI];
        foreach ($totalKolom as $t) {
            array_push($akhir, '', $t ?: '', '');
        }
        array_push($akhir, $totalSemua, '');
        $baris[] = $akhir;

        return self::unduh("rekap-cuti-tahunan-{$tahun}", "Cuti Tahunan {$tahun}", $judul, $baris, [
            'gayaBaris' => [count($baris) - 1 => XlsxWriter::GAYA_TOTAL],
        ]);
    }

    /** Cuti besar: Nama (digabung) | Cuti Besar (kategori) | Tanggal | Total Hari — subtotal per pegawai & total semua pegawai. */
    private static function cutiBesar(Builder $pengajuanTerlihat, int $tahun): BinaryFileResponse
    {
        $daftar = (clone $pengajuanTerlihat)->reorder()->with('dataPegawai')
            ->where('status', PengajuanCuti::STATUS_APPROVED)->where('jenis_cuti', PengajuanCuti::JENIS_BESAR)
            ->whereYear('tanggal_mulai', $tahun)->orderBy('tanggal_mulai')->orderBy('id')->get();

        return self::rekapBergabung(
            "rekap-cuti-besar-{$tahun}", "Cuti Besar {$tahun}",
            ['Nama Pegawai', 'Cuti Besar', 'Tanggal Cuti', 'Total Hari'],
            $daftar,
            fn (PengajuanCuti $c) => [$c->kategoriBesarLabel() ?: 'Cuti Besar', self::rentang($c->tanggal_mulai, $c->tanggal_selesai), (float) $c->lama_cuti],
            'Total Hari Cuti Besar',
            fn (float $n) => self::angka($n),
        );
    }

    // -------------------------------------------------------------- Lembur

    /** Lembur: Nama (digabung) | Kegiatan | Tanggal | Jenis Hari | Dari | Sampai | Total Jam. Mengikuti filter halaman (mis. rentang tanggal lembur). */
    public static function lembur(Builder $pengajuanTerlihat, Request $request): BinaryFileResponse
    {
        $daftar = (clone $pengajuanTerlihat)->reorder()->with('dataPegawai.jadwalKerja')
            ->where('status', PengajuanLembur::STATUS_APPROVED)->orderBy('tanggal')->orderBy('jam_mulai')->orderBy('id')->get();

        return self::rekapBergabung(
            'rekap-lembur', 'Rekap Lembur',
            ['Nama Pegawai', 'Lembur (Kegiatan)', 'Tanggal Lembur', 'Jenis Hari Lembur', 'Dari', 'Sampai', 'Total Jam Lembur'],
            $daftar,
            fn (PengajuanLembur $l) => [
                $l->uraian_tugas,
                self::tgl($l->tanggal),
                self::jenisHariLembur($l),
                self::jam($l->jam_mulai),
                self::jam($l->jam_selesai),
                (float) $l->jumlah_jam,
            ],
            'Total Jam Lembur',
            fn (float $n) => self::angka($n),
        );
    }

    /** "Hari Libur" bila tanggal merah atau bukan hari kerja pegawai (jadwal kerja, bawaan Sen–Jum); selain itu "Hari Kerja". */
    private static function jenisHariLembur(PengajuanLembur $l): string
    {
        if (in_array($l->tanggal->toDateString(), config('hrrab.hari_libur', []), true)) {
            return 'Hari Libur';
        }

        $hariKerja = $l->dataPegawai?->jadwalKerja?->hariKerja() ?? array_map('intval', config('hrrab.hari_kerja', [1, 2, 3, 4, 5]));

        return in_array($l->tanggal->dayOfWeekIso, $hariKerja, true) ? 'Hari Kerja' : 'Hari Libur';
    }

    // ---------------------------------------------------------------- Izin

    public static function izin(Builder $pengajuanTerlihat, Request $request): BinaryFileResponse
    {
        $jenis = array_key_exists((string) $request->query('rekap_jenis'), PengajuanIzinKeluar::JENIS) ? $request->query('rekap_jenis') : PengajuanIzinKeluar::JENIS_JAM;
        $tahun = self::tahun($request);

        $daftar = (clone $pengajuanTerlihat)->reorder()->with('dataPegawai.jadwalKerja')
            ->where('status', PengajuanIzinKeluar::STATUS_APPROVED)->whereYear('tanggal', $tahun)
            // Data lama tanpa jenis dianggap Izin Keluar.
            ->where(fn ($q) => $jenis === PengajuanIzinKeluar::JENIS_JAM
                ? $q->where('jenis', $jenis)->orWhereNull('jenis')
                : $q->where('jenis', $jenis))
            ->orderBy('tanggal')->orderBy('id')->get();

        $alasan = fn (PengajuanIzinKeluar $i) => trim($i->keperluanLabel() . ($i->alasan ? ': ' . $i->alasan : ''));

        return match ($jenis) {
            PengajuanIzinKeluar::JENIS_HARIAN => self::rekapBergabung(
                "rekap-izin-tidak-masuk-{$tahun}", "Izin Tidak Masuk {$tahun}",
                ['Nama Pegawai', 'Izin (Alasan)', 'Izin Tidak Masuk', 'Total Hari Izin'],
                $daftar,
                fn (PengajuanIzinKeluar $i) => [$alasan($i), self::rentang($i->tanggal, $i->tanggalAkhir()), (float) ($i->lama_hari ?? 1)],
                'Total Hari Izin Tidak Masuk',
                fn (float $n) => self::angka($n),
            ),
            PengajuanIzinKeluar::JENIS_TELAT => self::rekapBergabung(
                "rekap-izin-telat-masuk-{$tahun}", "Izin Telat Masuk {$tahun}",
                ['Nama Pegawai', 'Izin (Alasan)', 'Izin Telat Masuk', 'Total Jam Izin Telat Masuk'],
                $daftar,
                function (PengajuanIzinKeluar $i) use ($alasan) {
                    // Rentang telat = jam masuk menurut jadwal kerja pegawai → jam tiba.
                    $masuk = $i->dataPegawai?->jadwalKerja?->jamPada($i->tanggal)['masuk'] ?? null;
                    $tiba = self::jam($i->jam_kembali);
                    $menit = $masuk ? self::selisihMenit($masuk, $tiba) : 0;

                    return [$alasan($i), self::tgl($i->tanggal) . ', ' . ($masuk ? "{$masuk} - {$tiba}" : "tiba {$tiba} (jam kerja belum diatur)"), (float) $menit];
                },
                'Total Jam Izin Telat Masuk',
                fn (float $n) => self::durasi((int) $n),
            ),
            default => self::rekapBergabung(
                "rekap-izin-keluar-{$tahun}", "Izin Keluar {$tahun}",
                ['Nama Pegawai', 'Izin (Alasan)', 'Izin Keluar', 'Total Jam Izin Keluar'],
                $daftar,
                function (PengajuanIzinKeluar $i) use ($alasan) {
                    $keluar = self::jam($i->jam_keluar);
                    $kembali = $i->jam_kembali === null ? null : self::jam($i->jam_kembali);

                    return [
                        $alasan($i),
                        self::tgl($i->tanggal) . ', ' . $keluar . ' - ' . ($kembali ?? 'tidak kembali'),
                        (float) ($kembali ? self::selisihMenit($keluar, $kembali) : 0),
                    ];
                },
                'Total Jam Izin Keluar',
                fn (float $n) => self::durasi((int) $n),
            ),
        };
    }

    // ------------------------------------------------------------ Penyusun

    /**
     * Susun lembar "nama digabung": tiap kejadian satu baris, lalu baris subtotal pegawai; paling bawah total semua pegawai.
     * Kolom: A nama (digabung setinggi blok pegawai) | kolom tengah dari $isi | kolom terakhir total ($format).
     *
     * @param  Collection<int, \Illuminate\Database\Eloquent\Model>  $daftar  kejadian (sudah terurut tanggal), punya relasi dataPegawai
     * @param  callable(\Illuminate\Database\Eloquent\Model): array<int, string|float>  $isi  [kolom B, ...kolom tengah, nilai] (nilai = elemen terakhir)
     * @param  callable(float): string  $format  nilai → teks kolom Total
     */
    private static function rekapBergabung(string $namaFile, string $namaSheet, array $judul, Collection $daftar, callable $isi, string $labelSubtotal, callable $format): BinaryFileResponse
    {
        $baris = [];
        $gabung = [];
        $gayaBaris = [];
        $gayaSel = [];
        $totalSemua = 0.0;
        $kosong = array_fill(0, max(count($judul) - 3, 0), ''); // sel kosong antara label subtotal & total

        $perPegawai =$daftar->groupBy('data_pegawai_id')
            ->sortBy(fn (Collection $g) => mb_strtolower((string) $g->first()->dataPegawai?->nama_lengkap));

        foreach ($perPegawai as $kejadian) {
            $nama = $kejadian->first()->dataPegawai?->nama_lengkap ?? '-';
            $awal = count($baris) + 2; // baris 1 = judul
            $subtotal = 0.0;
            foreach ($kejadian as $k) {
                $kolom = $isi($k);
                $nilai = array_pop($kolom);
                $baris[] = [count($baris) + 2 === $awal ? $nama : '', ...$kolom, $format($nilai)];
                $subtotal += $nilai;
            }
            $baris[] = ['', $labelSubtotal, ...$kosong, $format($subtotal)];
            $gayaBaris[count($baris) - 1] = XlsxWriter::GAYA_SUBTOTAL;
            $akhir = count($baris) + 1;
            $gabung[] = "A{$awal}:A{$akhir}";
            $gayaSel["A{$awal}"] = XlsxWriter::GAYA_NAMA;
            $totalSemua += $subtotal;
        }

        $baris[] = [self::SEMUA_PEGAWAI, $labelSubtotal, ...$kosong, $format($totalSemua)];
        $gayaBaris[count($baris) - 1] = XlsxWriter::GAYA_TOTAL;

        return self::unduh($namaFile, $namaSheet, $judul, $baris, ['merges' => $gabung, 'gayaBaris' => $gayaBaris, 'gayaSel' => $gayaSel]);
    }

    private static function unduh(string $namaFile, string $namaSheet, array $judul, array $baris, array $opsi): BinaryFileResponse
    {
        return ExcelExporter::downloadMultiSheet(ExcelExporter::namaFile($namaFile), [
            ['name' => $namaSheet, 'headers' => $judul, 'rows' => $baris, 'filter' => false, 'kosong' => ''] + $opsi,
        ]);
    }

    /**
     * Pegawai yang masuk rekap cuti tahunan: yang muncul di $pengajuanTerlihat (hak lihat & filter aktif). Pemegang hak
     * "Lihat semua data pengajuan" juga mendapat pegawai aktif yang belum pernah cuti (sisa penuh), disaring kotak cari (q) & bagian.
     *
     * @return Collection<int, int>
     */
    private static function idPegawai(Builder $pengajuanTerlihat, Request $request): Collection
    {
        $id = (clone $pengajuanTerlihat)->reorder()->distinct()->pluck($pengajuanTerlihat->getModel()->qualifyColumn('data_pegawai_id'));

        $user = Auth::user();
        if ($user instanceof User && PengajuanWorkflow::lihatSemua($user)) {
            $kata = trim((string) $request->query('q'));
            $bagian = (string) $request->query('bagian');
            $aktif = DataPegawai::whereHas('kepegawaian', fn ($q) => $q->where('status_rekrutmen', 'Aktif')
                ->when($bagian !== '', fn ($w) => $w->where('unit_kerja', $bagian)))
                ->when($kata !== '', fn ($q) => $q->where(fn ($w) => $w->where('nama_lengkap', 'like', "%{$kata}%")->orWhere('nip', 'like', "%{$kata}%")))
                ->pluck('id');
            $id = $id->merge($aktif)->unique()->values();
        }

        return $id;
    }

    // ------------------------------------------------------------- Format

    /** "12 Jan 2026" (nama bulan sendiri agar tidak bergantung locale server). */
    private static function tgl(CarbonInterface $t): string
    {
        return $t->format('j') . ' ' . self::BULAN[(int) $t->format('n')] . ' ' . $t->format('Y');
    }

    /** "12 Jan 2026" atau "12 Jan 2026 - 14 Jan 2026". */
    private static function rentang(CarbonInterface $mulai, CarbonInterface $selesai): string
    {
        return $mulai->isSameDay($selesai) ? self::tgl($mulai) : self::tgl($mulai) . ' - ' . self::tgl($selesai);
    }

    private static function jam(?string $jam): string
    {
        return substr((string) $jam, 0, 5);
    }

    private static function selisihMenit(string $dari, string $sampai): int
    {
        $menit = fn (string $j) => ((int) substr($j, 0, 2)) * 60 + (int) substr($j, 3, 2);

        return max(0, $menit($sampai) - $menit($dari));
    }

    /** 90 → "1 jam 30 menit". */
    private static function durasi(int $menit): string
    {
        $j = intdiv($menit, 60);
        $m = $menit % 60;

        return $j && $m ? "{$j} jam {$m} menit" : ($j ? "{$j} jam" : "{$m} menit");
    }

    /** 2.5 → "2,5"; 3 → "3". */
    private static function angka(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, ',', ''), '0'), ',');
    }
}
