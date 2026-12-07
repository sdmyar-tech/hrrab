<?php

namespace App\Http\Controllers\Pegawai;

use App\Http\Controllers\Controller;
use App\Models\PengajuanCuti;
use App\Models\PengajuanIzinKeluar;
use App\Models\User;
use App\Support\Kalender;
use App\Support\FilterDaftar;
use App\Support\Notifikasi;
use App\Support\PengajuanWorkflow;
use App\Support\Urutan;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class PengajuanCutiController extends Controller
{
    private const MIN_HARI_SEBELUM_CUTI = 7;

    public function index(Request $request): View
    {
        /** @var User $user */
        $user = Auth::user();
        $pegawai = $user->dataPegawai()->with('kepegawaian')->first();
        $kepegawaian = $pegawai?->kepegawaian;

        $masaKerjaCukup = $kepegawaian?->tanggal_masuk
            && Carbon::parse($kepegawaian->tanggal_masuk)->diffInYears(now()) >= 1;

        $sisaCuti = PengajuanCuti::sisaCutiTahunan($pegawai);

        $urut = ['urutOpsi' => [], 'urutAktif' => null];
        $filter = FilterDaftar::untuk($request)
            ->pilihan('status', 'Status', ['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak'])
            ->pilihan('jenis', 'Jenis', ['tahunan' => 'Cuti Tahunan', 'besar' => 'Cuti Besar'], null, 'jenis_cuti')
            ->rentangTanggal('tanggal_mulai', 'Tgl mulai');
        $riwayat = collect();      // satu halaman (tersaring) untuk tabel
        $riwayatSemua = collect(); // seluruh riwayat untuk kartu angka
        if ($pegawai) {
            $riwayatSemua = $pegawai->pengajuanCutis()->get();
            $query = $filter->terapkan($pegawai->pengajuanCutis());
            $urut = Urutan::terapkan($query, [
                ...Urutan::tanggal('tgl', 'Tanggal cuti', 'pengajuan_cutis.tanggal_mulai'),
                ...Urutan::tanggal('diajukan', 'Diajukan', 'pengajuan_cutis.created_at'),
            ]);
            $filter->urut($urut);
            $riwayat = $filter->paginasi($query);
        }

        return view('pegawai.pengajuan-cuti', [
            ...$urut,
            'pegawai' => $pegawai,
            'kepegawaian' => $kepegawaian,
            'eligible' => (bool) $masaKerjaCukup,
            'sisaCuti' => $sisaCuti,
            'annualQuota' => PengajuanCuti::ANNUAL_QUOTA,
            'maxPerRequest' => PengajuanCuti::MAX_PER_REQUEST,
            'jumlahPengajuanTahunIni' => PengajuanCuti::jumlahPengajuanTahunIni($pegawai),
            'maxPengajuanTahunan' => PengajuanCuti::MAX_PENGAJUAN_PER_TAHUN,
            'kategoriBesarOptions' => PengajuanCuti::KATEGORI_BESAR_OPTIONS,
            'riwayat' => $riwayat,
            'riwayatSemua' => $riwayatSemua,
            'filter' => $filter,
            'alur' => PengajuanWorkflow::tahapTampil(PengajuanWorkflow::rute($user, $user->unitKerja())),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $pegawai = $user->dataPegawai()->with('kepegawaian')->first();
        $kepegawaian = $pegawai?->kepegawaian;

        $masaKerjaCukup = $kepegawaian?->tanggal_masuk
            && Carbon::parse($kepegawaian->tanggal_masuk)->diffInYears(now()) >= 1;

        if (! $pegawai) {
            return redirect()->route('pegawai.pengajuan-cuti')->with('error', 'Data pegawai Anda belum tersedia. Hubungi bagian SDM.');
        }

        // Masa kerja 1 tahun hanya syarat cuti tahunan (& izin studi). Cuti alasan penting (duka, menikah, melahirkan, ...) boleh kapan saja.
        $perluMasaKerja = $request->input('jenis_cuti') === PengajuanCuti::JENIS_TAHUNAN
            || in_array($request->input('kategori_cuti_besar'), PengajuanCuti::KATEGORI_PERLU_MASA_KERJA, true);
        if ($perluMasaKerja && ! $masaKerjaCukup) {
            return redirect()
                ->route('pegawai.pengajuan-cuti')
                ->withInput()
                ->with('error', 'Cuti tahunan/izin studi baru bisa diajukan setelah masa kerja 1 tahun. Cuti alasan penting (duka, menikah, melahirkan, dll.) tetap bisa diajukan.');
        }

        // Cuti mendadak (duka, melahirkan, bencana, panggilan) tidak terikat aturan H-7.
        $dadakan = PengajuanCuti::isDadakan($request->input('jenis_cuti'), $request->input('kategori_cuti_besar'));
        $tanggalMinimal = $dadakan
            ? now()
            : now()->addDays(self::MIN_HARI_SEBELUM_CUTI);

        $validated = $request->validate([
            'jenis_cuti' => ['required', 'in:tahunan,besar'],
            'kategori_cuti_besar' => ['required_if:jenis_cuti,besar', 'nullable', 'in:' . implode(',', array_keys(PengajuanCuti::KATEGORI_BESAR_OPTIONS))],
            'tanggal_mulai' => [
                'required',
                'date',
                'after_or_equal:' . $tanggalMinimal->format('Y-m-d'),
            ],
            'tanggal_selesai' => ['required', 'date', 'after_or_equal:tanggal_mulai'],
            'keterangan' => [$dadakan ? 'required' : 'nullable', 'string', 'max:1000'],
        ], [
            'kategori_cuti_besar.required_if' => 'Jenis cuti besar wajib dipilih.',
            'tanggal_mulai.after_or_equal' => $dadakan
                ? 'Cuti mendadak paling cepat dimulai hari ini (tidak bisa untuk tanggal yang sudah lewat).'
                : 'Tanggal mulai cuti minimal ' . self::MIN_HARI_SEBELUM_CUTI . ' hari setelah tanggal pengajuan.',
            'keterangan.required' => 'Keterangan wajib diisi untuk cuti mendadak (mis. nama keluarga & hubungan).',
            'tanggal_selesai.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
        ]);

        // Semua jenis cuti dihitung hari kerja pegawai (jadwal absensi): di luar jadwal & tanggal merah tidak memotong jatah.
        $lamaCuti = Kalender::jumlahHariKerja(Carbon::parse($validated['tanggal_mulai']), Carbon::parse($validated['tanggal_selesai']), $pegawai);
        if ($lamaCuti < 1) {
            return redirect()->back()->withInput()->with(
                'error',
                'Rentang tanggal yang dipilih tidak berisi hari kerja Anda (semuanya di luar jadwal kerja atau tanggal merah).'
            );
        }

        if (PengajuanCuti::jumlahPengajuanTahunIni($pegawai, Carbon::parse($validated['tanggal_mulai'])->year) >= PengajuanCuti::MAX_PENGAJUAN_PER_TAHUN) {
            return redirect()->back()->withInput()->with(
                'error',
                'Pengajuan cuti sudah mencapai batas maksimal ' . PengajuanCuti::MAX_PENGAJUAN_PER_TAHUN . ' kali dalam setahun.'
            );
        }

        if (PengajuanCuti::adaBentrokBerturutTurut($pegawai, $validated['tanggal_mulai'], $validated['tanggal_selesai'])) {
            return redirect()->back()->withInput()->with(
                'error',
                'Tidak bisa mengajukan cuti berturut-turut/bentrok dengan cuti lain yang masih menunggu atau sudah disetujui. Beri jeda minimal 1 hari.'
            );
        }

        $izinBentrok = $pegawai->pengajuanIzinKeluars()->where('jenis', PengajuanIzinKeluar::JENIS_HARIAN)
            ->bertumpuk($validated['tanggal_mulai'], $validated['tanggal_selesai'])->exists();
        if ($izinBentrok) {
            return redirect()->back()->withInput()->with('error', 'Rentang tanggal itu bertumpuk dengan izin tidak masuk Anda (menunggu/disetujui).');
        }

        if ($validated['jenis_cuti'] === PengajuanCuti::JENIS_TAHUNAN) {
            if ($lamaCuti > PengajuanCuti::MAX_PER_REQUEST) {
                return redirect()->back()->withInput()->with(
                    'error',
                    'Cuti tahunan maksimal ' . PengajuanCuti::MAX_PER_REQUEST . ' hari kerja per pengajuan.'
                );
            }

            $sisaCuti = PengajuanCuti::sisaCutiTahunan($pegawai);
            if ($lamaCuti > $sisaCuti) {
                return redirect()->back()->withInput()->with(
                    'error',
                    "Sisa cuti tahunan Anda hanya {$sisaCuti} hari."
                );
            }
        } else {
            $durasiTetap = PengajuanCuti::durasiKategoriBesar($validated['kategori_cuti_besar']);
            if ($durasiTetap !== null && $lamaCuti !== $durasiTetap) {
                return redirect()->back()->withInput()->with(
                    'error',
                    'Cuti besar untuk kategori ini harus ' . $durasiTetap . ' hari kerja.'
                );
            }

            $kategori = $validated['kategori_cuti_besar'];
            // Umrah: wajib mengambil seluruh sisa cuti tahunan (jatah tahunan ikut terpotong saat disetujui).
            if (in_array($kategori, PengajuanCuti::KATEGORI_HABISKAN_TAHUNAN, true)) {
                $sisaCuti = PengajuanCuti::sisaCutiTahunan($pegawai);
                if ($sisaCuti < 1) {
                    return redirect()->back()->withInput()->with('error', 'Sisa cuti tahunan Anda sudah habis, cuti Umrah tidak bisa diajukan.');
                }
                if ($lamaCuti !== $sisaCuti) {
                    return redirect()->back()->withInput()->with('error', "Cuti Umrah mengambil seluruh sisa cuti tahunan: harus tepat {$sisaCuti} hari kerja (Anda memilih {$lamaCuti}).");
                }
            }
            if (in_array($kategori, PengajuanCuti::KATEGORI_KHUSUS_PEREMPUAN, true) && $pegawai->jenis_kelamin === 'Laki-laki') {
                return redirect()->back()->withInput()->with('error', 'Kategori ini khusus pegawai perempuan. Untuk istri melahirkan, pilih "Istri Melahirkan/Keguguran Kandungan".');
            }
            // Melahirkan/keguguran: batas dalam hari kalender (UU 13/2003 Pasal 82), boleh lebih pendek.
            $maksKalender = PengajuanCuti::KATEGORI_BESAR_MAKS_KALENDER[$kategori] ?? null;
            if ($maksKalender && Carbon::parse($validated['tanggal_mulai'])->diffInDays(Carbon::parse($validated['tanggal_selesai'])) + 1 > $maksKalender) {
                return redirect()->back()->withInput()->with('error', "Cuti kategori ini paling lama {$maksKalender} hari kalender" . ($kategori === 'haji' ? ' (jatah haji).' : '.'));
            }
        }

        $unit = $user->unitKerja();

        if ($error = PengajuanWorkflow::cekApprover($user, $unit)) {
            return redirect()->back()->withInput()->with('error', $error);
        }

        $pengajuan = $pegawai->pengajuanCutis()->create([
            'unit_kerja' => $unit,
            'jenis_cuti' => $validated['jenis_cuti'],
            'kategori_cuti_besar' => $validated['jenis_cuti'] === PengajuanCuti::JENIS_BESAR
                ? $validated['kategori_cuti_besar']
                : null,
            'tanggal_mulai' => $validated['tanggal_mulai'],
            'tanggal_selesai' => $validated['tanggal_selesai'],
            'lama_cuti' => $lamaCuti,
            'keterangan' => $validated['keterangan'] ?? null,
            'status' => PengajuanCuti::STATUS_PENDING,
            ...PengajuanWorkflow::kolomAwal($user, $unit),
        ]);
        Notifikasi::pengajuanMenunggu($pengajuan);

        return redirect()
            ->route('pegawai.pengajuan-cuti')
            ->with('success', 'Pengajuan cuti berhasil dikirim. Menunggu persetujuan ' . $pengajuan->currentLevelLabel() . '.');
    }
}
