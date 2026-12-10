<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EvaluasiKontrak;
use App\Models\PengajuanCuti;
use App\Models\SuratPeringatan;
use App\Models\User;
use App\Support\Absensi\PenilaianAbsensi;
use App\Support\EvaluasiKontrakAlur;
use App\Support\ExcelExporter;
use App\Support\FilterDaftar;
use App\Support\FilterTanggal;
use App\Support\FormulirEvaluasi;
use App\Support\Notifikasi;
use App\Support\RiwayatKontrak;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Evaluasi kontrak: penilai (kepala bagian) memberi nilai, kelebihan, kekurangan & rekomendasi (H-30); pemutus
 * (Kepala SDM; GM untuk Kepala SDM) memberi keputusan akhir. Penilai yang sekaligus pemutus mengisi sekali jalan.
 */
class EvaluasiKontrakController extends Controller
{
    public const TAB = ['tugas' => 'Perlu tindakan saya', 'menunggu' => 'Sedang berjalan', 'selesai' => 'Selesai', 'semua' => 'Semua'];

    public function index(Request $request): View
    {
        $user = $this->pengguna();
        abort_unless(EvaluasiKontrakAlur::bolehMembuka($user), 403, 'Anda tidak berwenang membuka evaluasi kontrak.');

        // Jaring pengaman bila penjadwal harian belum jalan: buat evaluasi yang sudah jatuh tempo (H-30).
        EvaluasiKontrakAlur::buatJatuhTempo();
        EvaluasiKontrakAlur::kirimTugasTertunda();

        [$daftar, $tab, $kelompok] = $this->daftar($request, $user);

        return view('admin.evaluasi-kontrak.index', [
            'filter' => $this->filter($request),
            'daftar' => $daftar,
            'tab' => $tab,
            'jumlahTab' => array_map(fn ($c) => $c->count(), $kelompok),
            'nomorKontrak' => $this->nomorKontrak(),
        ]);
    }

    /** Ekspor tab & pencarian yang sedang dilihat: lembar ringkasan + nilai per butir. */
    public function export(Request $request): BinaryFileResponse
    {
        $user = $this->pengguna();
        abort_unless(EvaluasiKontrakAlur::bolehMembuka($user), 403, 'Anda tidak berwenang membuka evaluasi kontrak.');

        [$daftar, $tab] = $this->daftar($request, $user);
        $daftar->load('pemutus');
        // Kolom nilai = butir aktif + butir lama yang masih punya nilai di daftar ini.
        $formulir = FormulirEvaluasi::untuk(array_merge(
            array_keys(EvaluasiKontrak::butir()),
            $daftar->flatMap(fn (EvaluasiKontrak $e) => array_keys($e->nilai ?? []))->all(),
        ));
        $butir = FormulirEvaluasi::butir($formulir);
        $bagian = array_column($formulir, 'kode');

        $nomor = $this->nomorKontrak();
        $ringkas = $daftar->map(fn (EvaluasiKontrak $e) => [
            $e->dataPegawai?->nama_lengkap, $e->dataPegawai?->nip, $e->unit_kerja, $e->status_kerja,
            'Ke-' . ($nomor[$e->id] ?? 1), $e->tanggal_habis_kontrak->format('d-m-Y'), $e->sisaHari(), $e->statusLabel(),
            $e->pengisi?->name, $e->diisi_pada?->format('d-m-Y H:i'), $e->total_nilai, $e->rataNilai(), $e->predikatNilai(),
            $e->kelebihan, $e->kekurangan, $e->rekomendasi || $e->naik_gaji ? $e->labelRekomendasi() : null, $e->catatan,
            $e->keputusan ? $e->labelKeputusan() : null, $e->pemutus?->name, $e->diputuskan_pada?->format('d-m-Y H:i'), $e->catatan_sdm, $e->labelTtd(),
        ]);
        $nilai = $daftar->filter(fn (EvaluasiKontrak $e) => $e->nilai)->map(fn (EvaluasiKontrak $e) => [
            $e->dataPegawai?->nama_lengkap, $e->unit_kerja, $e->total_nilai,
            ...array_values($e->rataBagian($formulir)),
            ...array_map(fn ($no) => $e->nilai[$no] ?? null, array_keys($butir)),
        ]);

        return ExcelExporter::downloadMultiSheet(ExcelExporter::namaFile('evaluasi-kontrak-' . $tab), [
            ['name' => 'Evaluasi Kontrak', 'headers' => [
                'Pegawai', 'NIP', 'Bagian', 'Status Kerja', 'Kontrak Ke-', 'Habis Kontrak', 'Sisa Hari', 'Status', 'Penilai', 'Dinilai Pada', 'Total Nilai', 'Rata-rata',
                'Predikat', 'Kelebihan Pegawai', 'Kekurangan Pegawai', 'Rekomendasi Penilai', 'Catatan Penilai', 'Keputusan Akhir', 'Diputuskan Oleh', 'Diputuskan Pada', 'Catatan SDM', 'Jadwal TTD',
            ], 'rows' => $ringkas],
            ['name' => 'Nilai per Butir', 'headers' => [
                'Pegawai', 'Bagian', 'Total', ...array_map(fn ($k) => "Rata {$k}", $bagian), ...array_map(fn ($teks, $i) => ($i + 1) . '. ' . Str::limit($teks, 40), array_values($butir), range(0, max(count($butir) - 1, 0))),
            ], 'rows' => $nilai],
        ]);
    }

    /** Definisi filter halaman ini (tampilan + pembacaan nilai); penyaringan dilakukan di koleksi. */
    private function filter(Request $request): FilterDaftar
    {
        return FilterDaftar::untuk($request)
            ->cari(['dataPegawai.nama_lengkap', 'dataPegawai.nip', 'unit_kerja'], 'Cari pegawai, contoh: Siti atau SMK', 'Cari evaluasi kontrak menurut nama, NIP, atau bagian pegawai')
            ->bagian('unit_kerja')
            ->rentangTanggal('tanggal_habis_kontrak', 'Habis kontrak')
            ->pertahankan(['tab']);
    }

    /**
     * Evaluasi yang boleh dilihat pengguna, dikelompokkan per tab, lalu disaring tab & kata pencarian.
     *
     * @return array{0: Collection, 1: string, 2: array<string, Collection>}
     */
    private function daftar(Request $request, User $user): array
    {
        $semua = EvaluasiKontrak::with('dataPegawai.kepegawaian', 'pengisi')->get()
            ->filter(fn (EvaluasiKontrak $e) => EvaluasiKontrakAlur::bisaLihat($user, $e));
        $kelompok = [
            'tugas' => $semua->filter(fn ($e) => EvaluasiKontrakAlur::tugasUntuk($user, $e)),
            'menunggu' => $semua->where('status', '!=', EvaluasiKontrak::STATUS_SELESAI),
            'selesai' => $semua->where('status', EvaluasiKontrak::STATUS_SELESAI),
            'semua' => $semua,
        ];
        // Ada yang menunggu tindakan Anda → bawaannya hanya itu; bila tidak ada → semua.
        $tab = array_key_exists($request->query('tab'), self::TAB) ? $request->query('tab') : ($kelompok['tugas']->isNotEmpty() ? 'tugas' : 'semua');
        // Daftar ini disaring di koleksi (hak lihat dihitung di PHP), jadi FilterDaftar dipakai untuk membaca nilai filter yang sama.
        $filter = $this->filter($request);
        $kata = mb_strtolower($filter->kata());
        $bagian = $filter->nilai('bagian');

        $daftar = $kelompok[$tab]
            ->filter(fn ($e) => $kata === '' || str_contains(mb_strtolower(($e->dataPegawai?->nama_lengkap ?? '') . ' ' . ($e->dataPegawai?->nip ?? '') . ' ' . $e->unit_kerja), $kata))
            ->filter(fn ($e) => ! $bagian || $e->unit_kerja === $bagian)
            // Rentang tanggal habis kontrak.
            ->filter(fn ($e) => FilterTanggal::cocok($e->tanggal_habis_kontrak, $request))
            // Yang berjalan (di atas): paling dekat habis dulu; yang selesai: terbaru dulu.
            ->sortBy(fn ($e) => $e->status === EvaluasiKontrak::STATUS_SELESAI
                ? [1, -($e->diputuskan_pada?->timestamp ?? 0)]
                : [0, $e->tanggal_habis_kontrak->timestamp])
            ->values();

        return [$daftar, $tab, $kelompok];
    }

    public function show(EvaluasiKontrak $evaluasiKontrak): View
    {
        $user = $this->pengguna();
        $e = $evaluasiKontrak->load('dataPegawai.kepegawaian', 'pengisi', 'pemutus');
        abort_unless(EvaluasiKontrakAlur::bisaLihat($user, $e), 403, 'Anda tidak berwenang melihat evaluasi ini.');

        $pegawai = $e->dataPegawai;
        $k = $pegawai?->kepegawaian;
        // Data pendukung: absensi 6 bulan terakhir (sejak masuk bila lebih baru), cuti tahun ini, SP selama kontrak.
        $sampai = now()->subDay()->startOfDay();
        $dari = max(now()->subMonths(6)->startOfDay(), $k?->tanggal_masuk?->copy()->startOfDay() ?? now()->subMonths(6)->startOfDay());
        $absensi = $pegawai && $dari->lte($sampai)
            ? PenilaianAbsensi::rekap(PenilaianAbsensi::rentang(collect([$pegawai]), $dari, $sampai)[$pegawai->id] ?? [])
            : null;
        [$periodeMulai, $periodeSelesai] = $e->periode_mulai ? [$e->periode_mulai, $e->periode_selesai] : $e->periodeBawaan();

        return view('admin.evaluasi-kontrak.show', [
            'e' => $e,
            'absensi' => $absensi,
            'rentangAbsensi' => [$dari, $sampai],
            'periode' => [$periodeMulai, $periodeSelesai],
            'cutiTahunIni' => (int) PengajuanCuti::where('data_pegawai_id', $e->data_pegawai_id)->where('status', PengajuanCuti::STATUS_APPROVED)
                ->whereYear('tanggal_mulai', now()->year)->sum('lama_cuti'),
            // SP selama masa kontrak terakhir (periode penilaian).
            'spKontrak' => SuratPeringatan::with('pemberi')->where('data_pegawai_id', $e->data_pegawai_id)
                ->when($periodeMulai, fn ($q) => $q->whereDate('tanggal', '>=', $periodeMulai))
                ->whereDate('tanggal', '<=', $periodeSelesai ?? $e->tanggal_habis_kontrak)
                ->orderBy('tanggal')->orderBy('tingkat')->get(),
            'riwayat' => EvaluasiKontrak::where('data_pegawai_id', $e->data_pegawai_id)->whereKeyNot($e->id)->latest('tanggal_habis_kontrak')->get(),
            'riwayatKontrak' => $pegawai ? RiwayatKontrak::untuk($pegawai) : [],
            'kontrakKe' => $this->nomorKontrak()[$e->id] ?? 1,
            'penilai' => $pegawai ? EvaluasiKontrakAlur::penilai($pegawai, $e->unit_kerja) : collect(),
            'pemutus' => $pegawai ? EvaluasiKontrakAlur::pemutus($pegawai, $e->unit_kerja) : collect(),
            'bisaIsi' => EvaluasiKontrakAlur::bisaIsi($user, $e),
            'bisaPutuskan' => EvaluasiKontrakAlur::bisaPutuskan($user, $e),
            'satuLangkah' => EvaluasiKontrakAlur::satuLangkah($user, $e) && $e->status !== EvaluasiKontrak::STATUS_SELESAI,
            'bisaAturTtd' => EvaluasiKontrakAlur::bisaAturTtd($user, $e),
        ]);
    }

    /** Isi jendela "Detail" pada kolom Aksi daftar evaluasi: kontrak ke berapa + riwayat & keterangannya (potongan HTML). */
    public function riwayat(EvaluasiKontrak $evaluasiKontrak): View
    {
        $user = $this->pengguna();
        $e = $evaluasiKontrak->load('dataPegawai.kepegawaian');
        abort_unless(EvaluasiKontrakAlur::bisaLihat($user, $e) && $e->dataPegawai, 403, 'Anda tidak berwenang melihat evaluasi ini.');

        return view('admin.riwayat-kontrak._detail', [
            'pegawai' => $e->dataPegawai,
            'rows' => RiwayatKontrak::untuk($e->dataPegawai),
            'saatIni' => $e,
            'urlEvaluasi' => route('admin.evaluasi-kontrak.show', $e),
            'urlLengkap' => $user->can('pegawai.view') ? route('admin.riwayat-kontrak.show', $e->dataPegawai) : null,
        ]);
    }

    /** Penilai memberi nilai tiap butir, kelebihan, kekurangan & rekomendasi. Bila sekaligus pemutus, keputusan akhir ikut diisi. */
    public function isi(Request $request, EvaluasiKontrak $evaluasiKontrak): RedirectResponse
    {
        $user = $this->pengguna();
        $e = $evaluasiKontrak->load('dataPegawai.kepegawaian');
        abort_unless(EvaluasiKontrakAlur::bisaIsi($user, $e), 403, 'Hanya penilai pegawai ini yang dapat mengisi evaluasi.');
        $satuLangkah = EvaluasiKontrakAlur::satuLangkah($user, $e);

        $butir = EvaluasiKontrak::butir();
        $this->angkaSaja($request, 'naik_gaji_min');
        $this->angkaSaja($request, 'naik_gaji_nominal');
        // Kisaran kenaikan hanya diperiksa bila naik gaji direkomendasikan; batas bawah kosong = 0.
        $usulNaik = $request->boolean('naik_gaji') && $request->input($satuLangkah ? 'keputusan' : 'rekomendasi') !== EvaluasiKontrak::TIDAK;
        if ($usulNaik && ! $request->filled('naik_gaji_min')) {
            $request->merge(['naik_gaji_min' => 0]);
        }
        $data = $request->validate([
            'nilai' => ['required', 'array'],
            'nilai.*' => ['integer', Rule::in(array_keys(config('penilaian_kontrak.skala')))],
            'periode_mulai' => ['nullable', 'date'],
            'periode_selesai' => ['nullable', 'date', 'after_or_equal:periode_mulai'],
            'catatan' => ['nullable', 'string', 'max:1000'],
            'kelebihan' => ['required', 'string', 'max:1000'],
            'kekurangan' => ['required', 'string', 'max:1000'],
            // Satu langkah: rekomendasi = keputusan akhir yang diisi di bawahnya.
            'rekomendasi' => [$satuLangkah ? 'nullable' : 'required', Rule::in(array_keys(EvaluasiKontrak::PILIHAN))],
            'lama_bulan' => ['nullable', 'required_if:rekomendasi,' . EvaluasiKontrak::PERPANJANG, 'integer', Rule::in(EvaluasiKontrak::LAMA_BULAN)],
            // Naik gaji: hanya usulan (tidak terhubung ke penggajian).
            'naik_gaji' => ['nullable', 'boolean'],
            'naik_gaji_min' => $usulNaik ? ['required', 'integer', 'min:0', 'max:100000000'] : ['nullable'],
            'naik_gaji_nominal' => $usulNaik ? ['required', 'integer', 'min:1', 'gte:naik_gaji_min', 'max:100000000'] : ['nullable'],
        ], [
            'naik_gaji_nominal.required' => 'Isi batas atas ("sampai") kenaikan gaji.',
            'naik_gaji_nominal.gte' => 'Kisaran kenaikan terbalik: "sampai" tidak boleh lebih kecil dari "dari".',
            'naik_gaji_nominal.min' => 'Batas atas kenaikan gaji harus lebih dari 0.',
            'kelebihan.required' => 'Tulis kelebihan pegawai.',
            'kekurangan.required' => 'Tulis kekurangan pegawai.',
            'rekomendasi.required' => 'Pilih rekomendasi kontrak.',
            'lama_bulan.required_if' => 'Pilih lama lanjut kontrak.',
            'nilai.required' => 'Isi penilaian setiap butir.',
            'nilai.*.in' => 'Nilai hanya 1–4.',
            'periode_selesai.after_or_equal' => 'Akhir periode penilaian tidak boleh sebelum awalnya.',
        ]);

        // Semua butir wajib dinilai (butir di luar formulir diabaikan).
        $nilai = collect($data['nilai'])->only(array_keys($butir))->map(fn ($n) => (int) $n);
        $kosong = array_diff(array_keys($butir), $nilai->keys()->all());
        if ($kosong) {
            $nomor = FormulirEvaluasi::nomorTampil(FormulirEvaluasi::aktif());
            $kosong = array_map(fn ($no) => $nomor[$no] ?? $no, $kosong);
            throw ValidationException::withMessages(['nilai' => 'Masih ada ' . count($kosong) . ' butir belum dinilai (no. ' . implode(', ', array_slice($kosong, 0, 10)) . (count($kosong) > 10 ? ', …' : '') . ').']);
        }
        $keputusan = $satuLangkah ? $this->validasiKeputusan($request) : null;
        $rekomendasi = $keputusan['keputusan'] ?? $data['rekomendasi'];
        $lama = $keputusan ? $keputusan['keputusan_lama_bulan'] : ($rekomendasi === EvaluasiKontrak::PERPANJANG ? (int) $data['lama_bulan'] : null);
        $naik = $rekomendasi !== EvaluasiKontrak::TIDAK && $request->boolean('naik_gaji');

        $baruDiisi = $e->status === EvaluasiKontrak::STATUS_MENUNGGU_ATASAN;
        $e->update([
            'nilai' => $nilai->sortKeys()->all(),
            'total_nilai' => $nilai->sum(),
            'rata_nilai' => round($nilai->avg(), 2),
            'periode_mulai' => $data['periode_mulai'] ?? null,
            'periode_selesai' => $data['periode_selesai'] ?? null,
            'catatan' => $data['catatan'] ?? null,
            'kelebihan' => $data['kelebihan'],
            'kekurangan' => $data['kekurangan'],
            'rekomendasi' => $rekomendasi,
            'lama_bulan' => $lama,
            'naik_gaji' => $naik,
            'naik_gaji_min' => $naik ? (int) $data['naik_gaji_min'] : null,
            'naik_gaji_nominal' => $naik ? (int) $data['naik_gaji_nominal'] : null,
            'diisi_oleh' => $user->id,
            'diisi_pada' => now(),
            'status' => $baruDiisi ? EvaluasiKontrak::STATUS_MENUNGGU_SDM : $e->status,
        ]);

        if ($keputusan) {
            return redirect()->route('admin.evaluasi-kontrak.show', $e)
                ->with('success', 'Penilaian & keputusan tersimpan. ' . $this->simpanKeputusan($e, $keputusan, $user));
        }
        if ($baruDiisi) {
            Notifikasi::evaluasiKontrakDiisi($e);
        }

        return redirect()->route('admin.evaluasi-kontrak.show', $e)
            ->with('success', $baruDiisi ? 'Penilaian terkirim. Menunggu keputusan ' . ($e->dataPegawai && EvaluasiKontrakAlur::pemutus($e->dataPegawai)->every->isGm() ? 'GM.' : 'Kepala SDM.') : 'Penilaian diperbarui.');
    }

    /** Pemutus (Kepala SDM; GM untuk Kepala SDM) atau Admin memutuskan; data kontrak & jadwal TTD diperbarui. */
    public function putuskan(Request $request, EvaluasiKontrak $evaluasiKontrak): RedirectResponse
    {
        $user = $this->pengguna();
        $e = $evaluasiKontrak->load('dataPegawai.kepegawaian');
        abort_unless(EvaluasiKontrakAlur::bisaPutuskan($user, $e), 403, 'Keputusan diambil Kepala SDM (GM untuk kontrak Kepala SDM) setelah penilaian masuk.');

        return redirect()->route('admin.evaluasi-kontrak.show', $e)
            ->with('success', 'Keputusan tersimpan. ' . $this->simpanKeputusan($e, $this->validasiKeputusan($request), $user));
    }

    /** Atur / ubah jadwal & lokasi TTD kontrak setelah diputuskan; pegawai dikabari ulang. */
    public function jadwalTtd(Request $request, EvaluasiKontrak $evaluasiKontrak): RedirectResponse
    {
        $user = $this->pengguna();
        $e = $evaluasiKontrak->load('dataPegawai.kepegawaian');
        abort_unless(EvaluasiKontrakAlur::bisaAturTtd($user, $e), 403, 'Jadwal TTD diatur pemutus setelah keputusan lanjut kontrak / pegawai tetap.');

        $data = $request->validate([
            'ttd_jadwal' => ['required', 'date'],
            'ttd_lokasi' => ['required', 'string', 'max:150'],
        ], ['ttd_jadwal.required' => 'Isi tanggal & jam tanda tangan kontrak.', 'ttd_lokasi.required' => 'Isi lokasi tanda tangan kontrak.']);
        $e->update($data);
        Notifikasi::evaluasiKontrakJadwalTtd($e);

        return redirect()->route('admin.evaluasi-kontrak.show', $e)->with('success', 'Jadwal TTD kontrak tersimpan: ' . $e->labelTtd() . '.');
    }

    /** Nominal boleh diketik "Rp 300.000" / "300.000": simpan angkanya saja. */
    private function angkaSaja(Request $request, string $isian): void
    {
        if ($request->filled($isian)) {
            $request->merge([$isian => preg_replace('/\D/', '', (string) $request->input($isian))]);
        }
    }

    /** Validasi keputusan akhir (dipakai form keputusan & form sekali isi). Jadwal TTD & catatan boleh menyusul. */
    private function validasiKeputusan(Request $request): array
    {
        $tidak = $request->input('keputusan') === EvaluasiKontrak::TIDAK;
        $data = $request->validate([
            'keputusan' => ['required', Rule::in(array_keys(EvaluasiKontrak::PILIHAN))],
            'keputusan_lama_bulan' => ['nullable', 'required_if:keputusan,' . EvaluasiKontrak::PERPANJANG, 'integer', Rule::in(EvaluasiKontrak::LAMA_BULAN)],
            'catatan_sdm' => ['nullable', 'string', 'max:1000'],
            'ttd_jadwal' => ['nullable', 'date'],
            'ttd_lokasi' => ['nullable', 'string', 'max:150'],
        ], [
            'keputusan.required' => 'Pilih keputusan akhir.',
            'keputusan_lama_bulan.required_if' => 'Pilih lama lanjut kontrak.',
        ]);
        $jadwal = $tidak ? null : ($data['ttd_jadwal'] ?? null);

        return [
            'keputusan' => $data['keputusan'],
            'keputusan_lama_bulan' => $data['keputusan'] === EvaluasiKontrak::PERPANJANG ? (int) $data['keputusan_lama_bulan'] : null,
            'catatan_sdm' => $data['catatan_sdm'] ?? null,
            'ttd_jadwal' => $jadwal,
            'ttd_lokasi' => $jadwal ? ($data['ttd_lokasi'] ?? EvaluasiKontrak::TTD_LOKASI_BAWAAN) : null,
        ];
    }

    /** Simpan keputusan, terapkan ke data kontrak, kabari penilai & pegawai. @return string ringkasan hasil */
    private function simpanKeputusan(EvaluasiKontrak $e, array $keputusan, User $user): string
    {
        $e->update([...$keputusan, 'diputuskan_oleh' => $user->id, 'diputuskan_pada' => now(), 'status' => EvaluasiKontrak::STATUS_SELESAI]);
        $hasil = EvaluasiKontrakAlur::terapkan($e);
        Notifikasi::evaluasiKontrakDiputuskan($e);

        return $hasil . ($e->labelTtd() ? ' TTD kontrak: ' . $e->labelTtd() . '.' : '');
    }

    /** Kontrak ke-berapa untuk tiap evaluasi: [id evaluasi => N] (dihitung dari seluruh evaluasi pegawai). */
    private function nomorKontrak(): array
    {
        return RiwayatKontrak::nomorPerEvaluasi(EvaluasiKontrak::get(['id', 'data_pegawai_id', 'tanggal_habis_kontrak', 'keputusan']));
    }

    private function pengguna(): User
    {
        /** @var User */
        return Auth::user();
    }
}
