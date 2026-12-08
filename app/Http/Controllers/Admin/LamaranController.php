<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\EksporController;
use App\Models\DataPegawai;
use App\Models\InterviewJadwal;
use App\Models\KontrakJadwal;
use App\Models\Lamaran;
use App\Models\Lowongan;
use App\Models\Penugasan;
use App\Models\ScreeningOnboarding;
use App\Models\User;
use App\Support\ExcelExporter;
use App\Support\FilterDaftar;
use App\Support\InterviewFlow;
use App\Support\Kalender;
use App\Support\Notifikasi;
use App\Support\OnboardingFlow;
use App\Support\PenugasanService;
use App\Models\PemberitahuanLamaran;
use App\Support\PemberitahuanPelamar;
use App\Support\RekrutmenAccess;
use App\Support\Urutan;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use App\Support\Izin;

class LamaranController extends Controller
{
    public function index(Request $request): View
    {
        /** @var User $user */
        $user = Auth::user();

        $filter = $this->filter($request, $user);
        $query = $filter->terapkan($this->dasar($user));
        // Nama kandidat: pelamar umum (data_pelamars) atau kandidat internal (data_pegawais).
        $namaKandidat = 'coalesce((select nama_lengkap from data_pelamars where data_pelamars.id = lamarans.data_pelamar_id), '
            . Urutan::namaPegawai('lamarans') . ')';
        $urut = Urutan::terapkan($query, [
            ...Urutan::tanggal('masuk', 'Lamaran masuk', 'lamarans.created_at'),
            ...Urutan::tanggal('diperbarui', 'Diperbarui', 'lamarans.updated_at'),
            ...Urutan::abjad('nama', 'Nama', $namaKandidat),
            ...Urutan::abjad('jabatan', 'Jabatan', 'lamarans.jabatan_tujuan'),
            ...Urutan::abjad('unit', 'Bagian', 'lamarans.unit_kerja_tujuan'),
        ]);
        $filter->urut($urut);
        $lamarans = $filter->paginasi($query);
        $canReview = RekrutmenAccess::canReview($user);
        // Jadwal interview massal: tandai baris yang bisa dijadwalkan (saran tahap tiap lamaran).
        if ($canReview) {
            $lamarans->getCollection()->load('interviewJadwals');
        }

        // Kartu angka (baca-saja): saringan yang sama tanpa status.
        $perStatus = $this->filteredQuery(FilterDaftar::semuaStatus($request, paksa: true), $user)->toBase()
            ->selectRaw('lamarans.status as status_hitung, count(*) as jumlah')->groupBy('lamarans.status')->pluck('jumlah', 'status_hitung');
        $hitungStatus = ['semua' => (int) $perStatus->sum()] + collect([
            Lamaran::STATUS_MENUNGGU_VERIFIKASI, Lamaran::STATUS_PROSES, Lamaran::STATUS_DITERIMA, Lamaran::STATUS_DITOLAK, Lamaran::STATUS_DIBATALKAN,
        ])->mapWithKeys(fn ($s) => [$s => (int) ($perStatus[$s] ?? 0)])->all();

        return view('admin.lamaran.index', [
            'lamarans' => $lamarans,
            'filter' => $filter,
            'canReview' => $canReview,
            'opsiInterviewerMassal' => $canReview ? InterviewFlow::opsiInterviewerMassal($user) : collect(),
            'hitungStatus' => $hitungStatus,
            ...$urut,
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        /** @var User $user */
        $user = Auth::user();

        $lamarans = $this->filteredQuery(FilterDaftar::semuaStatus($request), $user)
            ->with(['interviewJadwals', 'diverifikasiOleh', 'diputuskanOleh'])->orderBy('id')->get();

        $headers = [
            'Tanggal Melamar', 'Nama Kandidat', 'Email', 'No. HP', 'NIK', 'Jenis Kelamin', 'Pendidikan Terakhir',
            'Jalur', 'Posisi', 'Bagian Tujuan', 'Status', 'Tahap', 'Interview Lulus',
            'Diverifikasi Oleh', 'Diputuskan Oleh', 'Tanggal Keputusan', 'Catatan',
        ];

        $rows = $lamarans->map(function (Lamaran $l) {
            $orang = $l->dataPegawai ?? $l->dataPelamar;

            return [
                optional($l->created_at)->format('d-m-Y H:i'),
                $l->namaKandidat(),
                $l->emailKandidat(),
                $orang?->no_hp,
                $orang?->nik,
                $orang?->jenis_kelamin,
                $orang?->pendidikan_terakhir,
                $l->isJalurInternal() ? 'Jalur Langsung' : 'Lowongan',
                $l->judulPosisi(),
                $l->unitKerjaTujuan(),
                $l->statusLabel(),
                $l->tahapLabel(),
                $l->interviewJadwals->where('hasil_status', InterviewJadwal::HASIL_LULUS)->count(),
                $l->diverifikasiOleh?->name,
                $l->diputuskanOleh?->name,
                optional($l->diputuskan_pada)->format('d-m-Y'),
                $l->catatan_admin,
            ];
        });

        return ExcelExporter::download(ExcelExporter::namaFile('lamaran-masuk'), $headers, $rows, 'Lamaran Masuk');
    }

    /** Semua jadwal rekrutmen (interview, onboarding, kontrak) dari lamaran sesuai filter aktif, satu sheet per jenis. */
    public function exportJadwal(Request $request): BinaryFileResponse
    {
        /** @var User $user */
        $user = Auth::user();

        $lamarans = $this->filteredQuery(FilterDaftar::semuaStatus($request), $user)
            ->with(['interviewJadwals.interviewer', 'screeningOnboardings', 'kontrakJadwals'])->orderBy('id')->get();

        return ExcelExporter::downloadMultiSheet(ExcelExporter::namaFile('jadwal-rekrutmen'), EksporController::sheetJadwal($lamarans));
    }

    /** @return list<int> lamaran yang berkasnya menunggu verifikasi pengguna (sama dengan angka badge sidebar) */
    private function idTugas(User $user): array
    {
        return RekrutmenAccess::canReview($user)
            ? $this->dasar($user)->where('status', Lamaran::STATUS_MENUNGGU_VERIFIKASI)->get()->modelKeys()
            : [];
    }

    /** Definisi filter halaman ini (dipakai daftar & ekspor). */
    private function filter(Request $request, User $user): FilterDaftar
    {
        // Lowongan yang boleh dilihat pengguna ini.
        $lowongan = RekrutmenAccess::scopeUnitKerja(Lowongan::query(), $user)->latest()->get(['id', 'judul', 'unit_kerja'])
            ->mapWithKeys(fn ($l) => [$l->id => $l->judul . ' · ' . $l->unit_kerja])->all();

        return FilterDaftar::untuk($request)
            ->cari(['dataPelamar.nama_lengkap', 'dataPelamar.email', 'dataPegawai.nama_lengkap', 'dataPegawai.email'], 'Cari kandidat, contoh: Budi Santoso', 'Cari lamaran menurut nama atau email kandidat')
            ->statusTugas([
                'menunggu_verifikasi' => 'Menunggu verifikasi', 'proses' => 'Dalam proses', 'diterima' => 'Diterima',
                'ditolak' => 'Ditolak', 'dibatalkan' => 'Dibatalkan pelamar',
            ], $this->idTugas($user), 'Perlu verifikasi saya')
            ->pilihan('lowongan_id', 'Lowongan', $lowongan)
            ->pilihan('jalur', 'Jalur', ['umum' => 'Jalur umum (lowongan)', 'internal' => 'Jalur langsung (internal)'])
            // Bagian = bagian lowongan, atau bagian tujuan untuk kandidat internal tanpa lowongan.
            ->bagian(fn ($q, $v) => $q->where(fn ($w) => $w->whereHas('lowongan', fn ($l) => $l->where('unit_kerja', $v))
                ->orWhere(fn ($t) => $t->whereNull('lowongan_id')->where('unit_kerja_tujuan', $v))))
            ->rentangTanggal('lamarans.created_at', 'Masuk');
    }

    /** Query dasar: lamaran dalam lingkup pengguna, belum disaring. */
    private function dasar(User $user)
    {
        $query = Lamaran::with([
            'dataPelamar.user',
            'dataPelamar.lamarans' => fn ($q) => $q->with('lowongan')->latest(),
            'dataPegawai.kepegawaian',
            'lowongan',
        ]);

        return RekrutmenAccess::scopeLamaran($query, $user);
    }

    private function filteredQuery(Request $request, User $user)
    {
        return $this->filter($request, $user)->terapkan($this->dasar($user));
    }

    public function show(Lamaran $lamaran): View
    {
        $this->authorizeAccess($lamaran);

        $lamaran->load(['dataPelamar.riwayatPekerjaan', 'dataPelamar.riwayatPendidikan', 'dataPegawai.kepegawaian', 'lowongan', 'interviewJadwals.interviewer',
            'screeningOnboardings.pengawas', 'screeningOnboardings.kepala', 'screeningOnboardings.konfirmasiSdmOleh', 'screeningOnboardings.konfirmasiKepalaOleh', 'kontrakJadwals']);

        /** @var User $user */
        $user = Auth::user();

        $tahapBerikutnya = InterviewFlow::tahapBerikutnya($lamaran);
        $onboardingLulus = OnboardingFlow::onboardingLulus($lamaran);

        $pengawasOptions = User::whereIn('role', [User::ROLE_STAFF, User::ROLE_KEPALA_BAGIAN, User::ROLE_KEPALA_SDM, User::ROLE_ADMIN, User::ROLE_GM])
            ->orderBy('name')
            ->get(['id', 'name', 'role']);

        return view('admin.lamaran.show', [
            'lamaran' => $lamaran,
            'canReview' => RekrutmenAccess::canReview($user),
            // Tahap & interviewer diatur penjadwal; ini hanya saran awal.
            'tahapBerikutnya' => $tahapBerikutnya,
            'interviewerBerikutnya' => $tahapBerikutnya ? InterviewFlow::interviewerUntukTahap($lamaran, $tahapBerikutnya) : null,
            'bisaJadwalkan' => InterviewFlow::bisaJadwalkan($lamaran),
            'opsiInterviewer' => InterviewFlow::opsiInterviewer($lamaran, $user),
            'bisaKonfirmasiInterview' => InterviewFlow::bisaKonfirmasiSelesai($lamaran),
            'jumlahInterviewLulus' => InterviewFlow::jumlahLulus($lamaran),
            'pengawasOptions' => $pengawasOptions,
            'kepalaTerkait' => OnboardingFlow::kepalaTerkait($lamaran),
            'onboardingLulus' => $onboardingLulus,
            'tanggalKontrakMinimal' => $onboardingLulus ? OnboardingFlow::tanggalKontrakMinimal($onboardingLulus) : null,
            'admin' => $user->can(Izin::OVERRIDE),
            'opsiInterviewerAdmin' => $user->can(Izin::OVERRIDE) ? InterviewFlow::opsiInterviewerAdmin() : collect(),
        ]);
    }

    public function verifikasiTerima(Lamaran $lamaran): RedirectResponse
    {
        $this->authorizeReview();

        if (! $lamaran->isMenungguVerifikasi()) {
            return redirect()->back()->with('error', 'Lamaran ini sudah diverifikasi.');
        }

        $lamaran->update([
            'status' => Lamaran::STATUS_PROSES,
            'tahap' => Lamaran::TAHAP_INTERVIEW,
            'diverifikasi_oleh' => Auth::id(),
            'diverifikasi_pada' => now(),
        ]);

        $hasil = PemberitahuanPelamar::kirim($lamaran, PemberitahuanLamaran::JENIS_DITERIMA, Auth::user());

        return redirect()->back()->with('success', 'Data pelamar diverifikasi. Silakan jadwalkan Interview 1. ' . PemberitahuanPelamar::ringkasan($hasil));
    }

    /** Kirim ulang pemberitahuan hasil verifikasi berkas (email + WhatsApp otomatis) bila sebelumnya gagal / belum terkirim. */
    public function pemberitahuanKirimUlang(Lamaran $lamaran): RedirectResponse
    {
        $this->authorizeReview();

        $jenis = PemberitahuanPelamar::jenisSaatIni($lamaran);
        if ($jenis === null) {
            return redirect()->back()->with('error', 'Verifikasi berkas belum diputuskan, jadi belum ada pemberitahuan untuk dikirim.');
        }

        return redirect()->back()->with('success', PemberitahuanPelamar::ringkasan(PemberitahuanPelamar::kirim($lamaran, $jenis, Auth::user())));
    }

    public function verifikasiTolak(Request $request, Lamaran $lamaran): RedirectResponse
    {
        $this->authorizeReview();

        if (! $lamaran->isMenungguVerifikasi()) {
            return redirect()->back()->with('error', 'Lamaran ini sudah diverifikasi.');
        }

        $validated = $request->validate([
            'catatan_admin' => ['required', 'string', 'max:1000'],
        ], [
            'catatan_admin.required' => 'Alasan penolakan wajib diisi.',
        ]);

        $lamaran->update([
            'status' => Lamaran::STATUS_DITOLAK,
            'keputusan' => Lamaran::KEPUTUSAN_TOLAK_ADMIN,
            'tahap' => Lamaran::TAHAP_SELESAI,
            'catatan_admin' => $validated['catatan_admin'],
            'diverifikasi_oleh' => Auth::id(),
            'diverifikasi_pada' => now(),
            'diputuskan_oleh' => Auth::id(),
            'diputuskan_pada' => now(),
        ]);

        $hasil = PemberitahuanPelamar::kirim($lamaran->refresh(), PemberitahuanLamaran::JENIS_DITOLAK, Auth::user());

        return redirect()->back()->with('success', 'Lamaran ditolak pada tahap verifikasi. Pelamar kembali ke mode Guest dan bisa melamar ulang. ' . PemberitahuanPelamar::ringkasan($hasil));
    }

    public function interviewStore(Request $request, Lamaran $lamaran): RedirectResponse
    {
        $this->authorizeReview();

        $admin = $this->adminBebas();
        $lamaran->load('lowongan', 'interviewJadwals');

        // Tahap & interviewer dipilih penjadwal (tidak ditentukan otomatis). Admin bebas dari syarat alur lamaran.
        if (! $admin && ! InterviewFlow::bisaJadwalkan($lamaran)) {
            return redirect()->back()->with('error', 'Tidak ada interview yang bisa dijadwalkan saat ini: ' . (InterviewFlow::alasanTidakBisaJadwalkan($lamaran) ?? 'lamaran belum siap') . '.');
        }

        $validated = $request->validate([
            'tahap_interview' => ['required', 'integer', 'between:1,' . InterviewJadwal::TAHAP_MAKS],
            'interviewer_id' => ['required', Rule::in(InterviewFlow::opsiInterviewer($lamaran, Auth::user())->pluck('id'))],
            'tanggal' => ['required', 'date', ...$this->aturanTanggal()],
            'waktu_mulai' => ['required', 'date_format:H:i', $this->aturanJamBelumLewat()],
            'waktu_selesai' => ['nullable', 'date_format:H:i', 'after:waktu_mulai'],
            'lokasi' => ['nullable', 'string', 'max:255'],
            'catatan' => ['nullable', 'string', 'max:1000'],
        ], [
            'tahap_interview.required' => 'Pilih tahap interview.',
            'interviewer_id.required' => 'Pilih interviewer.',
            'interviewer_id.in' => 'Interviewer yang dipilih tidak tersedia untuk kandidat ini.',
            'waktu_selesai.after' => 'Jam selesai harus setelah jam mulai.',
            'tanggal.after_or_equal' => 'Tanggal interview tidak boleh di masa lalu.',
        ]);

        $interviewer = User::findOrFail($validated['interviewer_id']);
        $peringatan = $this->cekBentrok($interviewer, $validated['tanggal'], $validated['waktu_mulai'], $validated['waktu_selesai'] ?? null);
        $tahap = (int) $validated['tahap_interview'];
        unset($validated['interviewer_id'], $validated['tahap_interview']);
        $jadwal = $this->buatJadwal($lamaran, $tahap, $interviewer, $validated);

        return redirect()->back()->with('success', "Jadwal {$jadwal->tahapLabel()} berhasil dibuat dengan interviewer {$interviewer->name}." . $peringatan);
    }

    /**
     * Jadwal interviewer BOLEH tumpang tindih (keputusan pengguna 2026-12-04) — tidak pernah ditolak.
     * Hanya mengembalikan teks peringatan untuk pesan sukses agar penjadwal tahu ada jadwal lain di jam itu.
     */
    private function cekBentrok(User $interviewer, string $tanggal, string $mulai, ?string $selesai, ?int $kecuali = null): string
    {
        $bentrok = InterviewFlow::bentrok($interviewer->id, $tanggal, $mulai, $selesai, $kecuali);

        return $bentrok
            ? " Info: {$interviewer->name} juga punya jadwal di jam itu (" . InterviewFlow::ringkasBentrok($bentrok) . ').'
            : '';
    }

    /**
     * Jadwal interview untuk BANYAK pelamar sekaligus. Satu tahap, satu interviewer (atau kepala bagian tujuan tiap pelamar),
     * satu tanggal & tempat. Jam: berurutan (tiap pelamar mendapat slot sendiri: mulai + durasi + jeda) atau bersamaan.
     * Pelamar yang belum bisa dijadwalkan dilewati dan dilaporkan; sisanya tetap dijadwalkan.
     */
    public function interviewMassal(Request $request): RedirectResponse
    {
        $this->authorizeReview();
        /** @var User $user */
        $user = Auth::user();

        $v = $request->validate([
            'lamaran_ids' => ['required', 'array', 'min:1', 'max:100'],
            'lamaran_ids.*' => ['integer', 'distinct'],
            'tahap_interview' => ['required', 'integer', 'between:1,' . InterviewJadwal::TAHAP_MAKS],
            'interviewer' => ['required', Rule::in(['kepala_bagian', ...InterviewFlow::opsiInterviewerMassal($user)->pluck('id')->map(fn ($i) => (string) $i)->all()])],
            'tanggal' => ['required', 'date', ...$this->aturanTanggal()],
            'waktu_mulai' => ['required', 'date_format:H:i', $this->aturanJamBelumLewat()],
            'mode' => ['required', Rule::in(['berurutan', 'bersamaan'])],
            'durasi' => ['required_if:mode,berurutan', 'nullable', 'integer', 'between:5,240'],
            'jeda' => ['nullable', 'integer', 'between:0,120'],
            'waktu_selesai' => ['nullable', 'date_format:H:i', 'after:waktu_mulai'],
            'lokasi' => ['nullable', 'string', 'max:255'],
            'catatan' => ['nullable', 'string', 'max:1000'],
        ], [
            'lamaran_ids.required' => 'Pilih minimal satu pelamar.',
            'lamaran_ids.max' => 'Maksimal 100 pelamar sekali jadwal.',
            'tahap_interview.required' => 'Pilih tahap interview.',
            'interviewer.required' => 'Pilih interviewer.',
            'interviewer.in' => 'Interviewer yang dipilih tidak tersedia.',
            'durasi.required_if' => 'Isi durasi interview per pelamar (menit).',
            'durasi.between' => 'Durasi per pelamar 5–240 menit.',
            'waktu_selesai.after' => 'Jam selesai harus setelah jam mulai.',
            'tanggal.after_or_equal' => 'Tanggal interview tidak boleh di masa lalu.',
        ]);

        // Urutan jadwal mengikuti urutan pilihan (sama dengan urutan baris di tabel).
        $urutan = array_flip(array_map('intval', $v['lamaran_ids']));
        $lamarans = RekrutmenAccess::scopeLamaran(Lamaran::query(), $user)->whereIn('id', array_keys($urutan))
            ->with(['lowongan', 'interviewJadwals', 'dataPelamar', 'dataPegawai'])->get()->sortBy(fn (Lamaran $l) => $urutan[$l->id])->values();

        $admin = $this->adminBebas();
        $tahap = (int) $v['tahap_interview'];
        $berurutan = $v['mode'] === 'berurutan';
        $durasi = (int) ($v['durasi'] ?? 0);
        $jeda = (int) ($v['jeda'] ?? 0);
        $mulai = Carbon::createFromFormat('H:i', $v['waktu_mulai']);
        $dilewati = [];
        $layak = [];

        foreach ($lamarans as $l) {
            $interviewer = $v['interviewer'] === 'kepala_bagian' ? InterviewFlow::interviewerTahap2($l) : User::find((int) $v['interviewer']);
            $alasan = match (true) {
                ! $admin && InterviewFlow::alasanTidakBisaJadwalkan($l) !== null => InterviewFlow::alasanTidakBisaJadwalkan($l),
                ! $interviewer => 'bagian tujuan belum punya kepala bagian/GM',
                $l->data_pegawai_id && $interviewer->data_pegawai_id === $l->data_pegawai_id => 'interviewer adalah kandidat itu sendiri',
                default => null,
            };
            if ($alasan) {
                $dilewati[] = ($l->namaKandidat() ?? "Lamaran #{$l->id}") . " ({$alasan})";
            } else {
                $layak[] = [$l, $interviewer];
            }
        }
        $dilewati = array_merge($dilewati, collect($v['lamaran_ids'])->map('intval')->diff($lamarans->pluck('id'))->map(fn ($id) => "Lamaran #{$id} (tidak ditemukan / di luar bagian Anda)")->all());

        if (! $layak) {
            return redirect()->back()->with('error', 'Tidak ada pelamar yang bisa dijadwalkan. Dilewati: ' . implode('; ', array_slice($dilewati, 0, 8)) . '.');
        }

        // Pastikan semua slot muat dalam satu hari.
        if ($berurutan && $mulai->copy()->addMinutes(count($layak) * $durasi + (count($layak) - 1) * $jeda)->format('Y-m-d') !== $mulai->format('Y-m-d')) {
            $butuh = count($layak) * $durasi + (count($layak) - 1) * $jeda;

            return redirect()->back()->withInput()->with('error', count($layak) . " pelamar × {$durasi} menit (+ jeda {$jeda} menit) = {$butuh} menit tidak muat sebelum tengah malam dari jam {$v['waktu_mulai']}. Majukan jam mulai atau kurangi durasi/jeda.");
        }

        DB::transaction(function () use ($layak, $berurutan, $mulai, $durasi, $jeda, $v, $tahap) {
            foreach ($layak as $i => [$l, $interviewer]) {
                $awal = $berurutan ? $mulai->copy()->addMinutes($i * ($durasi + $jeda)) : $mulai->copy();
                $akhir = $berurutan ? $awal->copy()->addMinutes($durasi) : ($v['waktu_selesai'] ?? null);
                $this->buatJadwal($l, $tahap, $interviewer, [
                    'tanggal' => $v['tanggal'],
                    'waktu_mulai' => $awal->format('H:i'),
                    'waktu_selesai' => $akhir instanceof Carbon ? $akhir->format('H:i') : $akhir,
                    'lokasi' => $v['lokasi'] ?? null,
                    'catatan' => $v['catatan'] ?? null,
                ]);
            }
        });

        $pesan = count($layak) . ' pelamar dijadwalkan untuk Interview ' . $tahap . ' (' . Carbon::parse($v['tanggal'])->translatedFormat('d M Y') . ', mulai ' . $v['waktu_mulai']
            . ($berurutan ? ", {$durasi} menit per pelamar" : ', jam sama') . ').';
        if ($dilewati) {
            $pesan .= ' Dilewati ' . count($dilewati) . ': ' . implode('; ', array_slice($dilewati, 0, 6)) . (count($dilewati) > 6 ? '; …' : '') . '.';
        }

        return redirect()->back()->with('success', $pesan);
    }

    /** Admin: hapus jadwal interview (status apa pun). */
    public function interviewDestroy(Lamaran $lamaran, InterviewJadwal $interview): RedirectResponse
    {
        abort_unless($this->adminBebas(), 403);
        abort_if($interview->lamaran_id !== $lamaran->id, 404);

        $label = $interview->tahapLabel();
        $interview->delete();

        return redirect()->back()->with('success', "Jadwal {$label} dihapus.");
    }

    private function buatJadwal(Lamaran $lamaran, int $tahap, User $interviewer, array $jadwal): InterviewJadwal
    {
        return tap($lamaran->interviewJadwals()->create([
            ...$jadwal,
            'interviewer_id' => $interviewer->id,
            'pertemuan_ke' => $lamaran->interviewJadwals()->max('pertemuan_ke') + 1,
            'tahap_interview' => $tahap,
            'status' => InterviewJadwal::STATUS_TERJADWAL,
            'dijadwalkan_oleh' => Auth::id(),
        ]), fn (InterviewJadwal $j) => Notifikasi::interviewDijadwalkan($j));
    }

    public function interviewUpdate(Request $request, Lamaran $lamaran, InterviewJadwal $interview): RedirectResponse
    {
        if ($interview->lamaran_id !== $lamaran->id) {
            abort(404);
        }

        /** @var User $user */
        $user = Auth::user();

        if (! InterviewFlow::bisaUbahJadwal($user, $interview)) {
            abort(403, 'Jadwal ini sudah selesai/dibatalkan atau Anda tidak berwenang mengubahnya.');
        }

        // Aturan tanggal/jam hanya berlaku bila jadwalnya dipindah (ubah lokasi/catatan saja tetap boleh).
        $dipindah = $request->input('tanggal') !== $interview->tanggal->toDateString()
            || $request->input('waktu_mulai') !== substr((string) $interview->waktu_mulai, 0, 5);

        $validated = $request->validate([
            'tanggal' => ['required', 'date', ...($dipindah ? $this->aturanTanggal() : [])],
            'waktu_mulai' => ['required', 'date_format:H:i', ...($dipindah ? [$this->aturanJamBelumLewat()] : [])],
            'waktu_selesai' => ['nullable', 'date_format:H:i', 'after:waktu_mulai'],
            'lokasi' => ['nullable', 'string', 'max:255'],
            'catatan' => ['nullable', 'string', 'max:1000'],
            // Khusus Admin: ganti interviewer, tahap, dan status (mis. buka lagi interview yang sudah selesai).
            ...($this->adminBebas() ? [
                'interviewer_id' => ['sometimes', Rule::in(InterviewFlow::opsiInterviewerAdmin()->pluck('id'))],
                'tahap_interview' => ['sometimes', 'integer', 'between:1,' . InterviewJadwal::TAHAP_MAKS],
                'status' => ['sometimes', Rule::in([InterviewJadwal::STATUS_TERJADWAL, InterviewJadwal::STATUS_SELESAI, InterviewJadwal::STATUS_DIBATALKAN])],
            ] : []),
        ], [
            'waktu_selesai.after' => 'Jam selesai harus setelah jam mulai.',
            'tanggal.after_or_equal' => 'Tanggal interview tidak boleh di masa lalu.',
        ]);

        // Kembali ke Terjadwal = hasil dikosongkan (interview diulang).
        if (($validated['status'] ?? null) === InterviewJadwal::STATUS_TERJADWAL && $interview->status !== InterviewJadwal::STATUS_TERJADWAL) {
            $validated += ['hasil_status' => null, 'catatan_hasil' => null, 'diisi_oleh' => null, 'diisi_pada' => null];
        }

        // Cek bentrok hanya bila waktu/interviewer berubah dan jadwal tetap berjalan (ubah lokasi/catatan saja tidak dicek).
        $interviewerBaru = (int) ($validated['interviewer_id'] ?? $interview->interviewer_id);
        $berubah = $dipindah || $interviewerBaru !== $interview->interviewer_id
            || ($validated['waktu_selesai'] ?? null) !== ($interview->waktu_selesai ? substr((string) $interview->waktu_selesai, 0, 5) : null);
        $peringatan = $berubah && ($validated['status'] ?? $interview->status) === InterviewJadwal::STATUS_TERJADWAL
            ? $this->cekBentrok(User::findOrFail($interviewerBaru), $validated['tanggal'], $validated['waktu_mulai'], $validated['waktu_selesai'] ?? null, $interview->id)
            : '';
        $interview->update($validated);

        return redirect()->back()->with('success', "Jadwal {$interview->tahapLabel()} berhasil diperbarui." . $peringatan);
    }

    public function interviewCancel(Request $request, Lamaran $lamaran, InterviewJadwal $interview): RedirectResponse
    {
        $this->authorizeReview();

        if ($interview->lamaran_id !== $lamaran->id) {
            abort(404);
        }

        $validated = $request->validate([
            'catatan' => ['required', 'string', 'max:1000'],
        ], [
            'catatan.required' => 'Alasan pembatalan wajib diisi.',
        ]);

        $interview->update([
            'status' => InterviewJadwal::STATUS_DIBATALKAN,
            'catatan' => $validated['catatan'],
        ]);

        return redirect()->back()->with('success', 'Jadwal interview dibatalkan.');
    }

    public function interviewHasil(Request $request, Lamaran $lamaran, InterviewJadwal $interview): RedirectResponse
    {
        if ($interview->lamaran_id !== $lamaran->id) {
            abort(404);
        }

        /** @var User $user */
        $user = Auth::user();

        if (! InterviewFlow::bisaIsiHasil($user, $interview)) {
            abort(403, 'Hanya interviewer jadwal ini atau Kepala SDM/GM yang bisa mengisi hasil interview.');
        }

        $validated = $request->validate([
            'hasil_status' => ['required', 'in:lulus,dipertimbangkan,tidak_lulus'],
            'catatan_hasil' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($interview->tanggal->isAfter(now()->endOfDay()) && ! $this->adminBebas()) {
            return redirect()->back()->with('error', 'Hasil interview baru bisa diisi pada hari interview ('
                . $interview->tanggal->translatedFormat('l, d M Y') . '). Ubah jadwalnya bila interview dimajukan.');
        }

        $tidakLulus = $validated['hasil_status'] === InterviewJadwal::HASIL_TIDAK_LULUS;
        $hasilLama = $interview->hasil_status;
        // Admin mengubah hasil Tidak Lulus → lamaran yang ditolak karena interview ini dibuka kembali.
        $bukaLagi = $this->adminBebas() && $hasilLama === InterviewJadwal::HASIL_TIDAK_LULUS && ! $tidakLulus
            && $lamaran->status === Lamaran::STATUS_DITOLAK && str_starts_with((string) $lamaran->catatan_admin, 'Tidak lulus ' . $interview->tahapLabel());

        DB::transaction(function () use ($interview, $lamaran, $validated, $user, $tidakLulus, $bukaLagi) {
            if ($bukaLagi) {
                $lamaran->update(['status' => Lamaran::STATUS_PROSES, 'tahap' => Lamaran::TAHAP_INTERVIEW, 'keputusan' => null,
                    'catatan_admin' => null, 'diputuskan_oleh' => null, 'diputuskan_pada' => null]);
            }

            $interview->update([
                ...$validated,
                'status' => InterviewJadwal::STATUS_SELESAI,
                'diisi_oleh' => $user->id,
                'diisi_pada' => now(),
            ]);

            if ($tidakLulus && ! $lamaran->isSelesai()) {
                $catatan = $validated['catatan_hasil'] ?? null;
                $alasan = "Tidak lulus {$interview->tahapLabel()}" . (filled($catatan) ? ": {$catatan}" : '.');

                $lamaran->update([
                    'status' => Lamaran::STATUS_DITOLAK,
                    'keputusan' => Lamaran::KEPUTUSAN_TOLAK_ADMIN,
                    'tahap' => Lamaran::TAHAP_SELESAI,
                    'catatan_admin' => $alasan,
                    'diputuskan_oleh' => $user->id,
                    'diputuskan_pada' => now(),
                ]);
            }
        });

        if ($tidakLulus) {
            return redirect()->back()->with('success', "Hasil {$interview->tahapLabel()}: Tidak Lulus. Lamaran otomatis ditolak.");
        }
        if ($bukaLagi) {
            $lamaran->refresh();
        }

        if ($validated['hasil_status'] !== InterviewJadwal::HASIL_LULUS || $lamaran->tahap !== Lamaran::TAHAP_INTERVIEW) {
            return redirect()->back()->with('success', 'Hasil interview berhasil disimpan.');
        }

        $lamaran->load('lowongan', 'interviewJadwals');

        // Tidak ada interview berikutnya yang dibuat otomatis: penjadwal menentukan tahap & interviewer sendiri.
        return redirect()->back()->with('success', InterviewFlow::bisaKonfirmasiSelesai($lamaran)
            ? "{$interview->tahapLabel()} lulus. Jadwalkan interview berikutnya bila perlu, atau klik \"Konfirmasi Interview Selesai\" untuk lanjut ke onboarding."
            : "{$interview->tahapLabel()} lulus. Jadwalkan interview berikutnya (tahap & interviewer Anda tentukan sendiri).");
    }

    public function interviewSelesai(Lamaran $lamaran): RedirectResponse
    {
        $this->authorizeReview();

        $lamaran->load('lowongan', 'interviewJadwals');

        if (! InterviewFlow::bisaKonfirmasiSelesai($lamaran) && ! $this->adminBebas()) {
            return redirect()->back()->with('error', 'Interview belum bisa dikonfirmasi selesai: minimal ' . InterviewFlow::minLulus()
                . ' interview Lulus dan tidak ada jadwal yang masih berjalan.');
        }

        $lamaran->update(['tahap' => Lamaran::TAHAP_SCREENING]);

        return redirect()->back()->with('success', 'Interview dikonfirmasi selesai (' . InterviewFlow::jumlahLulus($lamaran) . ' interview lulus). Lanjut ke screening/onboarding.');
    }

    public function screeningStore(Request $request, Lamaran $lamaran): RedirectResponse
    {
        $this->authorizeReview();

        if ($lamaran->tahap !== Lamaran::TAHAP_SCREENING && ! $this->adminBebas()) {
            return redirect()->back()->with('error', 'Lamaran belum berada di tahap screening/onboarding.');
        }

        if ($lamaran->screeningOnboardings()->where('status', ScreeningOnboarding::STATUS_BERJALAN)->exists() && ! $this->adminBebas()) {
            return redirect()->back()->with('error', 'Masih ada masa onboarding yang berjalan.');
        }

        $validated = $request->validate([
            'pengawas_id' => ['required', 'exists:users,id'],
            'tanggal_mulai' => ['required', 'date', ...$this->aturanTanggal()],
            'durasi_hari' => ['required', 'integer', 'min:' . OnboardingFlow::DURASI_MIN, 'max:' . ($this->adminBebas() ? 365 : OnboardingFlow::DURASI_MAX)],
            'lokasi' => ['nullable', 'string', 'max:255'],
            'catatan' => ['nullable', 'string', 'max:1000'],
        ], [
            'pengawas_id.required' => 'Pilih pengawas terlebih dahulu.',
        ]);

        $tanggalMulai = Carbon::parse($validated['tanggal_mulai']);
        $kepala = OnboardingFlow::kepalaTerkait($lamaran->loadMissing('lowongan'));

        $screening = $lamaran->screeningOnboardings()->create([
            ...$validated,
            'kepala_id' => $kepala?->id,
            'tanggal_mulai' => $tanggalMulai,
            'tanggal_selesai' => OnboardingFlow::tanggalSelesai($tanggalMulai, (int) $validated['durasi_hari']),
            'status' => ScreeningOnboarding::STATUS_BERJALAN,
            'dijadwalkan_oleh' => Auth::id(),
        ]);
        Notifikasi::onboardingDimulai($screening);

        return redirect()->back()->with('success', "Onboarding {$validated['durasi_hari']} hari dijadwalkan mulai {$tanggalMulai->translatedFormat('d M Y')}. "
            . 'Konfirmasi hasil oleh Kepala SDM' . ($kepala ? " & {$kepala->name} (Kepala Bagian)" : '') . '.');
    }

    public function screeningHasil(Request $request, Lamaran $lamaran, ScreeningOnboarding $screening): RedirectResponse
    {
        if ($screening->lamaran_id !== $lamaran->id) {
            abort(404);
        }

        $validated = $request->validate([
            'sisi' => ['required', Rule::in([OnboardingFlow::SISI_SDM, OnboardingFlow::SISI_KEPALA])],
            'hasil_status' => ['required', Rule::in([ScreeningOnboarding::HASIL_LULUS, ScreeningOnboarding::HASIL_TIDAK_LULUS])],
            'catatan_hasil' => ['nullable', 'string', 'max:1000'],
        ]);

        /** @var User $user */
        $user = Auth::user();
        $screening->setRelation('lamaran', $lamaran);

        if (! OnboardingFlow::bisaKonfirmasi($user, $screening, $validated['sisi'])) {
            abort(403, 'Anda tidak berwenang mengonfirmasi onboarding ini, atau konfirmasinya sudah diisi.');
        }

        if ($validated['hasil_status'] === ScreeningOnboarding::HASIL_LULUS && ! OnboardingFlow::bolehKonfirmasiLulus($screening) && ! $this->adminBebas()) {
            return redirect()->back()->with('error', 'Hasil Lulus baru bisa dikonfirmasi mulai hari terakhir onboarding ('
                . $screening->tanggal_selesai->translatedFormat('l, d M Y') . '). Tidak Lulus bisa dikonfirmasi kapan saja.');
        }

        $pesan = OnboardingFlow::konfirmasi($screening, $validated['sisi'], $validated['hasil_status'], $validated['catatan_hasil'] ?? null, $user);

        return redirect()->back()->with('success', $pesan);
    }

    public function kontrakStore(Request $request, Lamaran $lamaran): RedirectResponse
    {
        $this->authorizeReview();

        $onboarding = OnboardingFlow::onboardingLulus($lamaran->load('screeningOnboardings'));

        if ((! $onboarding || $lamaran->tahap !== Lamaran::TAHAP_KONTRAK) && ! $this->adminBebas()) {
            return redirect()->back()->with('error', 'Jadwal kontrak hanya bisa dibuat setelah onboarding dinyatakan Lulus.');
        }

        if ($lamaran->kontrakJadwals()->where('status', KontrakJadwal::STATUS_TERJADWAL)->exists() && ! $this->adminBebas()) {
            return redirect()->back()->with('error', 'Sudah ada jadwal kontrak. Ubah jadwal yang ada.');
        }

        $validated = $this->validasiKontrak($request, $onboarding);

        $lamaran->kontrakJadwals()->create([
            ...$validated,
            'status' => KontrakJadwal::STATUS_TERJADWAL,
            'dijadwalkan_oleh' => Auth::id(),
        ]);

        return redirect()->back()->with('success', 'Jadwal tanda tangan kontrak berhasil dibuat.');
    }

    public function kontrakUpdate(Request $request, Lamaran $lamaran, KontrakJadwal $kontrak): RedirectResponse
    {
        $this->authorizeReview();

        if ($kontrak->lamaran_id !== $lamaran->id) {
            abort(404);
        }

        $onboarding = OnboardingFlow::onboardingLulus($lamaran->load('screeningOnboardings'));

        if (($kontrak->status !== KontrakJadwal::STATUS_TERJADWAL || ! $onboarding || $lamaran->isSelesai()) && ! $this->adminBebas()) {
            return redirect()->back()->with('error', 'Jadwal kontrak ini tidak bisa diubah lagi.');
        }

        $data = $this->validasiKontrak($request, $onboarding);
        if ($this->adminBebas() && $request->filled('status')) {
            $data['status'] = $request->validate(['status' => [Rule::in([KontrakJadwal::STATUS_TERJADWAL, KontrakJadwal::STATUS_SELESAI, KontrakJadwal::STATUS_DIBATALKAN])]])['status'];
        }
        $kontrak->update($data);

        return redirect()->back()->with('success', 'Jadwal tanda tangan kontrak diperbarui.');
    }

    /** Admin: hapus jadwal kontrak. */
    public function kontrakDestroy(Lamaran $lamaran, KontrakJadwal $kontrak): RedirectResponse
    {
        abort_unless($this->adminBebas(), 403);
        abort_if($kontrak->lamaran_id !== $lamaran->id, 404);
        $kontrak->delete();

        return redirect()->back()->with('success', 'Jadwal kontrak dihapus.');
    }

    /** Admin: ubah onboarding apa pun (tanggal, durasi, pengawas, kepala, status, lokasi, arahan). */
    public function screeningUpdate(Request $request, Lamaran $lamaran, ScreeningOnboarding $screening): RedirectResponse
    {
        abort_unless($this->adminBebas(), 403);
        abort_if($screening->lamaran_id !== $lamaran->id, 404);

        $v = $request->validate([
            'pengawas_id' => ['required', 'exists:users,id'],
            'kepala_id' => ['nullable', 'exists:users,id'],
            'tanggal_mulai' => ['required', 'date'],
            'durasi_hari' => ['required', 'integer', 'min:1', 'max:365'],
            'status' => ['required', Rule::in([ScreeningOnboarding::STATUS_BERJALAN, ScreeningOnboarding::STATUS_SELESAI, ScreeningOnboarding::STATUS_DIBATALKAN])],
            'lokasi' => ['nullable', 'string', 'max:255'],
            'catatan' => ['nullable', 'string', 'max:1000'],
        ]);
        $mulai = Carbon::parse($v['tanggal_mulai']);
        $screening->update([...$v, 'tanggal_mulai' => $mulai, 'tanggal_selesai' => OnboardingFlow::tanggalSelesai($mulai, (int) $v['durasi_hari'])]);

        return redirect()->back()->with('success', 'Onboarding diperbarui: ' . $screening->tanggal_mulai->translatedFormat('d M') . ' – ' . $screening->tanggal_selesai->translatedFormat('d M Y') . '.');
    }

    /** Batalkan onboarding: Kepala SDM/GM saat berjalan; Admin kapan saja. */
    public function screeningCancel(Request $request, Lamaran $lamaran, ScreeningOnboarding $screening): RedirectResponse
    {
        $this->authorizeReview();
        abort_if($screening->lamaran_id !== $lamaran->id, 404);

        if ($screening->status !== ScreeningOnboarding::STATUS_BERJALAN && ! $this->adminBebas()) {
            return redirect()->back()->with('error', 'Hanya onboarding yang sedang berjalan yang bisa dibatalkan.');
        }
        $alasan = $request->validate(['catatan' => ['required', 'string', 'max:1000']], ['catatan.required' => 'Alasan pembatalan wajib diisi.'])['catatan'];
        $screening->update(['status' => ScreeningOnboarding::STATUS_DIBATALKAN, 'catatan_hasil' => 'Dibatalkan: ' . $alasan]);

        return redirect()->back()->with('success', 'Onboarding dibatalkan.');
    }

    /** Admin: hapus onboarding. */
    public function screeningDestroy(Lamaran $lamaran, ScreeningOnboarding $screening): RedirectResponse
    {
        abort_unless($this->adminBebas(), 403);
        abort_if($screening->lamaran_id !== $lamaran->id, 404);
        $screening->delete();

        return redirect()->back()->with('success', 'Data onboarding dihapus.');
    }

    private function validasiKontrak(Request $request, ?ScreeningOnboarding $onboarding): array
    {
        // Admin bebas memilih tanggal; selain admin minimal di hari terakhir onboarding.
        $minimal = $onboarding && ! $this->adminBebas() ? OnboardingFlow::tanggalKontrakMinimal($onboarding) : null;

        return $request->validate([
            'tanggal' => ['required', 'date', ...($minimal ? ['after_or_equal:' . $minimal->toDateString()] : []), ...$this->aturanTanggal(false)],
            // Kontrak kini bisa di hari yang sama: jam yang sudah lewat ditolak.
            'waktu' => ['nullable', 'date_format:H:i', $this->aturanJamBelumLewat()],
            'lokasi' => ['nullable', 'string', 'max:255'],
            'catatan' => ['nullable', 'string', 'max:1000'],
        ], [
            'tanggal.after_or_equal' => 'Tanggal kontrak paling cepat ' . $minimal?->translatedFormat('d M Y') . ' (hari terakhir onboarding).',
        ]);
    }

    public function rekrut(Request $request, Lamaran $lamaran): RedirectResponse
    {
        $this->authorizeReview();

        if ($lamaran->status === Lamaran::STATUS_DITERIMA || ($lamaran->isSelesai() && ! $this->adminBebas())) {
            return redirect()->back()->with('error', 'Lamaran ini sudah memiliki keputusan akhir.');
        }

        $lamaran->load(['dataPelamar.user', 'dataPegawai.kepegawaian', 'lowongan', 'screeningOnboardings']);

        $onboarding = OnboardingFlow::onboardingLulus($lamaran);

        if (! $onboarding && ! $this->adminBebas()) {
            return redirect()->back()->with('error', 'Rekrut hanya bisa dilakukan setelah onboarding dinyatakan Lulus oleh Kepala SDM & Kepala Bagian.');
        }

        if (! $this->adminBebas()) {
            // Rekrut = setelah tanda tangan kontrak: tidak boleh sebelum tanggal kontrak yang dijadwalkan.
            $kontrak = $lamaran->kontrakJadwals()->where('status', KontrakJadwal::STATUS_TERJADWAL)->orderBy('tanggal')->first();
            if ($kontrak && $kontrak->tanggal->gt(now()->startOfDay())) {
                return redirect()->back()->with('error', 'Rekrut dilakukan setelah tanda tangan kontrak. Jadwal kontrak: '
                    . $kontrak->tanggal->translatedFormat('l, d F Y') . '. Majukan jadwal kontrak bila perlu.');
            }

            // Kuota lowongan tidak boleh terlampaui.
            if ($lamaran->lowongan?->isKuotaPenuh()) {
                return redirect()->back()->with('error', 'Kuota lowongan sudah terpenuhi (' . $lamaran->lowongan->jumlah_terisi . '/' . $lamaran->lowongan->jumlah_dibutuhkan
                    . '). Tambah jumlah kebutuhan pada lowongan terlebih dahulu, atau tolak kandidat ini.');
            }
        }

        // Tanggal masuk = hari pertama onboarding; Admin tanpa onboarding mengisi manual.
        if ($onboarding) {
            $request->merge(['tanggal_masuk' => $onboarding->tanggal_mulai->toDateString()]);
        }

        if ($lamaran->isKandidatPegawai()) {
            return $this->tetapkanPosisiPegawai($request, $lamaran);
        }

        $pelamar = $lamaran->dataPelamar;

        if (! $pelamar->nik) {
            return redirect()->back()->with('error', 'Pelamar belum melengkapi NIK pada data pelamar. Minta pelamar melengkapi datanya terlebih dahulu sebelum direkrut.');
        }

        // Mantan pegawai (NIK sama, sudah keluar) melamar lagi: data pegawai lamanya diaktifkan kembali, bukan dibuat baru.
        $mantan = DataPegawai::with('kepegawaian')->where('nik', $pelamar->nik)->first();
        if ($mantan && $mantan->kepegawaian?->status_rekrutmen !== 'Tidak Aktif') {
            return redirect()->back()->with('error', "NIK pelamar ini sudah terdaftar sebagai pegawai aktif ({$mantan->nama_lengkap}, NIP {$mantan->nip}).");
        }

        $validated = $request->validate([
            'nip' => ['required', 'string', 'max:50', Rule::unique('data_pegawais', 'nip')->ignore($mantan?->id)],
            'tanggal_masuk' => ['required', 'date'],
            'status_kerja' => ['required', 'in:' . implode(',', \App\Models\Kepegawaian::STATUS_KERJA)],
            'masa_kontrak_bulan' => ['nullable', 'integer', 'in:3,6,9,12,15,18,21,24,27,30,33,36'],
        ], [
            'nip.unique' => 'NIP sudah digunakan pegawai lain.',
        ]);

        $tanggalHabisKontrak = ! empty($validated['masa_kontrak_bulan'])
            ? Kalender::habisKontrak(Carbon::parse($validated['tanggal_masuk']), (int) $validated['masa_kontrak_bulan'])
            : null;

        DB::transaction(function () use ($validated, $lamaran, $pelamar, $tanggalHabisKontrak, $mantan) {
            $biodata = [
                'email' => $pelamar->email,
                'nip' => $validated['nip'],
                'nama_lengkap' => $pelamar->nama_lengkap,
                'nik' => $pelamar->nik,
                'npwp' => $pelamar->npwp,
                'no_kk' => $pelamar->no_kk,
                'no_hp' => $pelamar->no_hp,
                'tempat_lahir' => $pelamar->tempat_lahir,
                'tanggal_lahir' => $pelamar->tanggal_lahir,
                'jenis_kelamin' => $pelamar->jenis_kelamin,
                'agama' => $pelamar->agama,
                'golongan_darah' => $pelamar->golongan_darah,
                'status_pernikahan' => $pelamar->status_pernikahan,
                'jumlah_tanggungan' => $pelamar->jumlah_tanggungan ?? 0,
                'nama_ibu_kandung' => $pelamar->nama_ibu_kandung,
                'pendidikan_terakhir' => $pelamar->pendidikan_terakhir,
                'alamat_ktp' => $pelamar->alamat_ktp,
                'alamat_domisili' => $pelamar->alamat_domisili,
            ];
            $kepegawaian = [
                'jabatan' => $lamaran->jabatanTujuan(),
                'unit_kerja' => $lamaran->unitKerjaTujuan(),
                'lokasi_kerja' => $lamaran->lokasiKerjaTujuan() ?? $lamaran->unitKerjaTujuan(),
                'tanggal_masuk' => $validated['tanggal_masuk'],
                'status_rekrutmen' => 'Aktif',
                'status_kerja' => $validated['status_kerja'],
                'tanggal_habis_kontrak' => $tanggalHabisKontrak,
            ];

            if ($mantan) {
                // Email pegawai lain tidak ditimpa (kolom unik); status absensi dikembalikan seperti sebelum keluar.
                if (DataPegawai::where('email', $biodata['email'])->whereKeyNot($mantan->id)->exists()) {
                    unset($biodata['email']);
                }
                $ikutAbsensi = (bool) ($mantan->kepegawaian?->keluar_snapshot['ikut_absensi'] ?? false);
                $mantan->update($biodata);
                $mantan->forceFill(['ikut_absensi' => $ikutAbsensi])->save();
                $mantan->kepegawaian()->updateOrCreate(['data_pegawai_id' => $mantan->id], $kepegawaian);
                $pegawai = $mantan;
            } else {
                $pegawai = DataPegawai::create($biodata);
                $pegawai->kepegawaian()->create($kepegawaian);
            }
            PenugasanService::buatUtama($pegawai, $lamaran->unitKerjaTujuan(), $lamaran->jabatanTujuan(), $validated['tanggal_masuk'], oleh: Auth::user());

            if ($pelamar->user) {
                $pelamar->user->update([
                    'role' => User::ROLE_STAFF,
                    'nip' => $validated['nip'],
                    'data_pegawai_id' => $pegawai->id,
                ]);
            }

            $this->tandaiDiterima($lamaran);
        });

        return redirect()
            ->route('admin.lamaran.index')
            ->with('success', 'Pelamar berhasil direkrut dan telah masuk ke Data Pegawai.');
    }

    private function tetapkanPosisiPegawai(Request $request, Lamaran $lamaran): RedirectResponse
    {
        $pegawai = $lamaran->dataPegawai;

        $validated = $request->validate([
            'tanggal_masuk' => ['required', 'date'],
            'status_kerja' => ['required', 'in:' . implode(',', \App\Models\Kepegawaian::STATUS_KERJA)],
            'masa_kontrak_bulan' => ['nullable', 'integer', 'in:3,6,9,12,15,18,21,24,27,30,33,36'],
        ]);

        $tanggalHabisKontrak = ! empty($validated['masa_kontrak_bulan'])
            ? Kalender::habisKontrak(Carbon::parse($validated['tanggal_masuk']), (int) $validated['masa_kontrak_bulan'])
            : null;

        try {
            $peringatan = DB::transaction(function () use ($lamaran, $pegawai, $validated, $tanggalHabisKontrak) {
                $pegawai->kepegawaian()->updateOrCreate(['data_pegawai_id' => $pegawai->id], [
                    'lokasi_kerja' => $lamaran->lokasiKerjaTujuan() ?? $pegawai->kepegawaian?->lokasi_kerja ?? $lamaran->unitKerjaTujuan(),
                    'status_kerja' => $validated['status_kerja'],
                    'tanggal_habis_kontrak' => $tanggalHabisKontrak,
                ]);

                $peringatan = PenugasanService::mutasi($pegawai, [
                    'unit_kerja' => $lamaran->unitKerjaTujuan(),
                    'jabatan' => $lamaran->jabatanTujuan(),
                    'peran' => $pegawai->penugasanAktif->firstWhere('is_utama', true)?->peran ?? Penugasan::PERAN_ANGGOTA,
                    'tanggal_efektif' => $validated['tanggal_masuk'],
                    'keterangan' => "Hasil seleksi jalur langsung (lamaran #{$lamaran->id})",
                ], Auth::user());

                $this->tandaiDiterima($lamaran);

                return $peringatan;
            });
        } catch (ValidationException $e) {
            return redirect()->back()->withInput()->with('error', collect($e->errors())->flatten()->first());
        }

        return redirect()
            ->route('admin.lamaran.index')
            ->with('success', "{$pegawai->nama_lengkap} ditetapkan pada posisi {$lamaran->jabatanTujuan()} ({$lamaran->unitKerjaTujuan()})."
                . ($peringatan ? ' ' . implode(' ', $peringatan) : ''));
    }

    private function tandaiDiterima(Lamaran $lamaran): void
    {
        $lamaran->update([
            'status' => Lamaran::STATUS_DITERIMA,
            'keputusan' => Lamaran::KEPUTUSAN_REKRUT,
            'tahap' => Lamaran::TAHAP_SELESAI,
            'diputuskan_oleh' => Auth::id(),
            'diputuskan_pada' => now(),
        ]);
        // Kontrak sudah ditandatangani: jadwal kontrak yang masih terjadwal ditandai selesai (tidak muncul lagi di agenda).
        $lamaran->kontrakJadwals()->where('status', KontrakJadwal::STATUS_TERJADWAL)->update(['status' => KontrakJadwal::STATUS_SELESAI, 'updated_at' => now()]);

        if (! $lamaran->lowongan) {
            return;
        }

        $lamaran->lowongan()->increment('jumlah_terisi');
        $lamaran->lowongan->refresh();

        if ($lamaran->lowongan->isKuotaPenuh()) {
            $lamaran->lowongan()->update(['status' => Lowongan::STATUS_DITUTUP]);
        }
    }

    /** Admin: pindahkan tahap/status lamaran langsung tanpa mengikuti alur. */
    public function ubahAdmin(Request $request, Lamaran $lamaran): RedirectResponse
    {
        abort_unless($this->adminBebas(), 403);

        $v = $request->validate([
            'tahap' => ['required', Rule::in([Lamaran::TAHAP_VERIFIKASI, Lamaran::TAHAP_INTERVIEW, Lamaran::TAHAP_SCREENING, Lamaran::TAHAP_KONTRAK, Lamaran::TAHAP_SELESAI])],
            'status' => ['required', Rule::in([Lamaran::STATUS_MENUNGGU_VERIFIKASI, Lamaran::STATUS_PROSES, Lamaran::STATUS_DITERIMA, Lamaran::STATUS_DITOLAK, Lamaran::STATUS_DIBATALKAN])],
            'catatan_admin' => ['nullable', 'string', 'max:1000'],
        ]);

        $final = in_array($v['status'], [Lamaran::STATUS_DITERIMA, Lamaran::STATUS_DITOLAK, Lamaran::STATUS_DIBATALKAN], true);

        $lamaran->update([
            ...$v,
            'diputuskan_oleh' => $final ? Auth::id() : null,
            'diputuskan_pada' => $final ? now() : null,
        ]);

        return redirect()->back()->with('success', "Lamaran dipindah ke tahap {$lamaran->tahapLabel()} dengan status {$lamaran->statusLabel()}.");
    }

    /**
     * Aturan tanggal jadwal rekrutmen: hari kerja (bukan akhir pekan/libur) dan tidak di masa lalu. Admin bebas.
     *
     * @return list<mixed>
     */
    private function aturanTanggal(bool $mulaiHariIni = true): array
    {
        if ($this->adminBebas()) {
            return [];
        }

        return [
            ...($mulaiHariIni ? ['after_or_equal:today'] : []),
            function (string $atribut, mixed $nilai, \Closure $gagal) {
                if (strtotime((string) $nilai) !== false && ! Kalender::isHariKerja(Carbon::parse($nilai))) {
                    $gagal('Tanggal ' . Carbon::parse($nilai)->translatedFormat('l, d M Y') . ' bukan hari kerja (' . Kalender::namaHariKerja() . ', di luar hari libur).');
                }
            },
        ];
    }

    /** Untuk jadwal hari ini, jam mulai tidak boleh sudah lewat. */
    private function aturanJamBelumLewat(): \Closure
    {
        return function (string $atribut, mixed $nilai, \Closure $gagal) {
            $tanggal = request('tanggal');
            if (! $this->adminBebas() && $tanggal && Carbon::parse($tanggal)->isToday() && (string) $nilai <= now()->format('H:i')) {
                $gagal('Jam mulai sudah lewat untuk jadwal hari ini (sekarang ' . now()->format('H:i') . ' WIB).');
            }
        };
    }

    /** Admin (super admin) bebas dari aturan urutan tahap rekrutmen. */
    private function adminBebas(): bool
    {
        return (bool) Auth::user()?->can(Izin::OVERRIDE);
    }

    public function tolak(Request $request, Lamaran $lamaran): RedirectResponse
    {
        $this->authorizeReview();

        if ($lamaran->isSelesai() && ! $this->adminBebas()) {
            return redirect()->back()->with('error', 'Lamaran ini sudah memiliki keputusan akhir.');
        }

        $validated = $request->validate([
            'catatan_admin' => ['required', 'string', 'max:1000'],
        ], [
            'catatan_admin.required' => 'Alasan penolakan wajib diisi.',
        ]);

        $lamaran->update([
            'status' => Lamaran::STATUS_DITOLAK,
            'keputusan' => Lamaran::KEPUTUSAN_TOLAK_ADMIN,
            'tahap' => Lamaran::TAHAP_SELESAI,
            'catatan_admin' => $validated['catatan_admin'],
            'diputuskan_oleh' => Auth::id(),
            'diputuskan_pada' => now(),
        ]);

        return redirect()->back()->with('success', 'Lamaran ditolak.');
    }

    private function authorizeAccess(Lamaran $lamaran): void
    {
        /** @var User $user */
        $user = Auth::user();

        if (RekrutmenAccess::canLihatSemua($user)) {
            return;
        }

        $lamaran->loadMissing('lowongan');

        $terlibat = $lamaran->interviewJadwals()->where('interviewer_id', $user->id)->exists()
            || $lamaran->screeningOnboardings()->where('kepala_id', $user->id)->exists();

        if (! $terlibat && ! in_array($lamaran->unitKerjaTujuan(), RekrutmenAccess::unitLamaran($user), true)) {
            abort(403, 'Anda hanya bisa melihat lamaran bagian Anda sendiri.');
        }
    }

    private function authorizeReview(): void
    {
        /** @var User $user */
        $user = Auth::user();

        if (! RekrutmenAccess::canReview($user)) {
            abort(403, 'Hanya Kepala SDM/GM yang berwenang melakukan aksi ini.');
        }
    }
}
