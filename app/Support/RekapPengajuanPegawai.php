<?php

namespace App\Support;

use App\Models\DataPegawai;
use App\Models\PengajuanCuti;
use App\Models\PengajuanIzinKeluar;
use App\Models\PengajuanLembur;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Ekspor rekap PER PEGAWAI untuk cuti, lembur & izin (satu baris = satu pegawai, dihitung untuk satu tahun).
 * Daftar pegawai = pegawai yang muncul di daftar pengajuan menurut hak lihat & filter aktif pengguna
 * (sama dengan ekspor biasa); angkanya dihitung ulang dari seluruh pengajuan pegawai itu pada tahun terpilih.
 */
class RekapPengajuanPegawai
{
    /** Tahun rekap dari ?tahun=; bawaan tahun berjalan, dibatasi agar tidak ngawur. */
    public static function tahun(Request $request): int
    {
        $tahun = (int) $request->query('tahun', now()->year);

        return $tahun >= 2000 && $tahun <= now()->year + 1 ? $tahun : now()->year;
    }

    /** Pilihan tahun untuk menu tombol: tahun berjalan dan 2 tahun sebelumnya. */
    public static function pilihanTahun(): array
    {
        return [now()->year, now()->year - 1, now()->year - 2];
    }

    public static function cuti(Builder $pengajuanTerlihat, Request $request): BinaryFileResponse
    {
        $tahun = self::tahun($request);
        $baris = self::perPegawai($pengajuanTerlihat, PengajuanCuti::class, 'tanggal_mulai', $tahun, $request)->map(function (array $p) {
            /** @var Collection<int, PengajuanCuti> $cuti */
            $cuti = $p['pengajuan'];
            $disetujui = $cuti->where('status', PengajuanCuti::STATUS_APPROVED);
            $tahunan = (int) $disetujui->where('jenis_cuti', PengajuanCuti::JENIS_TAHUNAN)->sum('lama_cuti');
            // Sama dengan PengajuanCuti::sisaCutiTahunan(): Umrah (cuti besar) ikut memotong jatah tahunan.
            $umrah = (int) $disetujui->where('jenis_cuti', PengajuanCuti::JENIS_BESAR)
                ->whereIn('kategori_cuti_besar', PengajuanCuti::KATEGORI_HABISKAN_TAHUNAN)->sum('lama_cuti');
            $besar = (int) $disetujui->where('jenis_cuti', PengajuanCuti::JENIS_BESAR)->sum('lama_cuti');

            return [
                ...self::identitas($p['pegawai']),
                PengajuanCuti::ANNUAL_QUOTA,
                $tahunan,
                $umrah,
                max(0, PengajuanCuti::ANNUAL_QUOTA - $tahunan - $umrah),
                $besar,
                $cuti->whereIn('status', [PengajuanCuti::STATUS_PENDING, PengajuanCuti::STATUS_APPROVED])->count() . '/' . PengajuanCuti::MAX_PENGAJUAN_PER_TAHUN,
                $cuti->count(),
                $cuti->where('status', PengajuanCuti::STATUS_PENDING)->count(),
                $disetujui->count(),
                $cuti->where('status', PengajuanCuti::STATUS_REJECTED)->count(),
            ];
        });

        return ExcelExporter::download(ExcelExporter::namaFile("rekap-cuti-{$tahun}"), [
            'Nama Pegawai', 'NIP', 'Bagian',
            'Jatah Cuti Tahunan (hari)', 'Cuti Tahunan Terpakai (hari)', 'Umrah yang Memotong Jatah (hari)', 'Sisa Cuti Tahunan (hari)', 'Cuti Besar Disetujui (hari)',
            'Pengajuan Aktif / Batas Per Tahun', 'Total Pengajuan', 'Menunggu', 'Disetujui', 'Ditolak',
        ], $baris, "Rekap Cuti {$tahun}");
    }

    public static function lembur(Builder $pengajuanTerlihat, Request $request): BinaryFileResponse
    {
        $tahun = self::tahun($request);
        $baris = self::perPegawai($pengajuanTerlihat, PengajuanLembur::class, 'tanggal', $tahun, $request)->map(function (array $p) {
            /** @var Collection<int, PengajuanLembur> $lembur */
            $lembur = $p['pengajuan'];
            $disetujui = $lembur->where('status', PengajuanLembur::STATUS_APPROVED);

            return [
                ...self::identitas($p['pegawai']),
                $lembur->count(),
                $lembur->where('status', PengajuanLembur::STATUS_PENDING)->count(),
                $disetujui->count(),
                $lembur->where('status', PengajuanLembur::STATUS_REJECTED)->count(),
                round((float) $disetujui->sum('jumlah_jam'), 2),
                round((float) $lembur->where('status', PengajuanLembur::STATUS_PENDING)->sum('jumlah_jam'), 2),
            ];
        });

        return ExcelExporter::download(ExcelExporter::namaFile("rekap-lembur-{$tahun}"), [
            'Nama Pegawai', 'NIP', 'Bagian',
            'Total Pengajuan', 'Menunggu', 'Disetujui', 'Ditolak', 'Jam Lembur Disetujui', 'Jam Lembur Menunggu',
        ], $baris, "Rekap Lembur {$tahun}");
    }

    public static function izin(Builder $pengajuanTerlihat, Request $request): BinaryFileResponse
    {
        $tahun = self::tahun($request);
        $baris = self::perPegawai($pengajuanTerlihat, PengajuanIzinKeluar::class, 'tanggal', $tahun, $request)->map(function (array $p) {
            /** @var Collection<int, PengajuanIzinKeluar> $izin */
            $izin = $p['pengajuan'];
            $disetujui = $izin->where('status', PengajuanIzinKeluar::STATUS_APPROVED);

            return [
                ...self::identitas($p['pegawai']),
                $izin->count(),
                $izin->where('status', PengajuanIzinKeluar::STATUS_PENDING)->count(),
                $disetujui->count(),
                $izin->where('status', PengajuanIzinKeluar::STATUS_REJECTED)->count(),
                $disetujui->where('jenis', PengajuanIzinKeluar::JENIS_JAM)->count(),
                $disetujui->where('jenis', PengajuanIzinKeluar::JENIS_TELAT)->count(),
                $disetujui->where('jenis', PengajuanIzinKeluar::JENIS_HARIAN)->count(),
                (int) $disetujui->where('jenis', PengajuanIzinKeluar::JENIS_HARIAN)->sum('lama_hari'),
                $disetujui->where('keperluan', 'sakit')->count(),
            ];
        });

        return ExcelExporter::download(ExcelExporter::namaFile("rekap-izin-{$tahun}"), [
            'Nama Pegawai', 'NIP', 'Bagian',
            'Total Pengajuan', 'Menunggu', 'Disetujui', 'Ditolak',
            'Izin Keluar Disetujui (kali)', 'Izin Telat Masuk Disetujui (kali)', 'Izin Tidak Masuk Disetujui (kali)', 'Izin Tidak Masuk Disetujui (hari kerja)', 'Izin Karena Sakit Disetujui (kali)',
        ], $baris, "Rekap Izin {$tahun}");
    }

    /** @return list<string|null> nama, NIP, bagian */
    private static function identitas(DataPegawai $pegawai): array
    {
        return [$pegawai->nama_lengkap, $pegawai->nip, $pegawai->kepegawaian?->unit_kerja];
    }

    /**
     * Pegawai di $pengajuanTerlihat (query yang sudah disaring hak lihat & filter) beserta SEMUA pengajuannya pada $tahun.
     * Pemegang hak "Lihat semua data pengajuan" juga mendapat pegawai aktif yang belum pernah mengajukan (sisa cuti penuh),
     * disaring oleh kotak cari (q) dan pilihan bagian saja; filter status/tanggal tidak berlaku untuk daftar pegawainya.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $model
     * @return Collection<int, array{pegawai: DataPegawai, pengajuan: Collection}>
     */
    private static function perPegawai(Builder $pengajuanTerlihat, string $model, string $kolomTanggal, int $tahun, Request $request): Collection
    {
        $idPegawai = (clone $pengajuanTerlihat)->reorder()->distinct()->pluck($pengajuanTerlihat->getModel()->qualifyColumn('data_pegawai_id'));

        $user = Auth::user();
        if ($user instanceof User && PengajuanWorkflow::lihatSemua($user)) {
            $kata = trim((string) $request->query('q'));
            $bagian = (string) $request->query('bagian');
            $aktif = DataPegawai::whereHas('kepegawaian', fn ($q) => $q->where('status_rekrutmen', 'Aktif')
                ->when($bagian !== '', fn ($w) => $w->where('unit_kerja', $bagian)))
                ->when($kata !== '', fn ($q) => $q->where(fn ($w) => $w->where('nama_lengkap', 'like', "%{$kata}%")->orWhere('nip', 'like', "%{$kata}%")))
                ->pluck('id');
            $idPegawai = $idPegawai->merge($aktif)->unique()->values();
        }

        $pengajuan = $model::whereIn('data_pegawai_id', $idPegawai)->whereYear($kolomTanggal, $tahun)->get()->groupBy('data_pegawai_id');

        return DataPegawai::with('kepegawaian')->whereIn('id', $idPegawai)->orderBy('nama_lengkap')->get()
            ->map(fn (DataPegawai $p) => ['pegawai' => $p, 'pengajuan' => $pengajuan->get($p->id, collect())])
            ->values();
    }
}
