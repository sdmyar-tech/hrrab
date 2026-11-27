<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DataPegawai;
use App\Models\Jabatan;
use App\Models\PengajuanCuti;
use App\Models\PengajuanLembur;
use App\Models\Penugasan;
use App\Support\ExcelExporter;
use App\Support\FilterDaftar;
use App\Support\Izin;
use App\Support\Notifikasi;
use App\Support\PenugasanService;
use App\Support\Urutan;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PenugasanController extends Controller
{
    private const JENIS_FORM = ['mutasi', 'rangkap'];

    public function index(Request $request): View
    {
        $hariIni = now()->toDateString();
        $filter = $this->filter($request);
        $query = $filter->terapkan($this->dasar());
        $urut = Urutan::terapkan($query, [
            ...Urutan::tanggal('diperbarui', 'Diperbarui', 'penugasans.updated_at'),
            ...Urutan::tanggal('mulai', 'Tanggal mulai', 'penugasans.tanggal_mulai'),
            ...Urutan::abjad('nama', 'Nama', Urutan::namaPegawai('penugasans')),
            ...Urutan::abjad('unit', 'Bagian', 'penugasans.unit_kerja'),
        ]);
        $filter->urut($urut);

        return view('admin.penugasan.index', [
            ...$urut,
            'penugasans' => $filter->paginasi($query),
            'filter' => $filter,
            'unitsTanpaKepala' => PenugasanService::unitsTanpaKepala(),
            'jumlahRangkapAktif' => Penugasan::aktif()->where('is_utama', false)->count(),
            'jumlahTerjadwal' => Penugasan::where('tanggal_mulai', '>', $hariIni)->count(),
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        $rows = $this->filteredQuery($request)->orderBy('id')->get()->map(fn (Penugasan $p) => [
            optional($p->created_at)->format('d-m-Y H:i'),
            $p->dataPegawai?->nip,
            $p->dataPegawai?->nama_lengkap,
            $p->jenisLabel(),
            $p->unit_kerja,
            $p->jabatan,
            $p->peranLabel(),
            optional($p->tanggal_mulai)->format('d-m-Y'),
            optional($p->tanggal_selesai)->format('d-m-Y'),
            $p->statusLabel(),
            $p->dibuatOleh?->name,
            $p->keterangan,
        ]);

        return ExcelExporter::download(ExcelExporter::namaFile('mutasi-rangkap'), [
            'Dicatat', 'NIP', 'Nama Pegawai', 'Jenis', 'Bagian', 'Jabatan', 'Peran',
            'Mulai', 'Selesai', 'Status', 'Dicatat Oleh', 'Keterangan',
        ], $rows, 'Mutasi & Rangkap');
    }

    /** Definisi filter halaman ini (dipakai daftar & ekspor). */
    private function filter(Request $request): FilterDaftar
    {
        $hariIni = now()->toDateString();

        return FilterDaftar::untuk($request)
            ->cari(['unit_kerja', 'dataPegawai.nama_lengkap', 'dataPegawai.nip'], 'Cari pegawai atau bagian, contoh: Siti atau SMK', 'Cari mutasi/rangkap menurut nama pegawai, NIP, atau bagian')
            ->pilihan('status', 'Status', ['berlaku' => 'Berlaku', 'terjadwal' => 'Terjadwal', 'selesai' => 'Selesai'], fn ($q, $v) => match ($v) {
                'berlaku' => $q->aktif(),
                'terjadwal' => $q->where('tanggal_mulai', '>', $hariIni),
                'selesai' => $q->where('tanggal_selesai', '<', $hariIni),
            })
            ->pilihan('jenis', 'Jenis', [Penugasan::JENIS_MUTASI => 'Mutasi', Penugasan::JENIS_RANGKAP => 'Rangkap'])
            ->bagian('unit_kerja')
            ->rentangTanggal('tanggal_mulai', 'Mulai')
            ->rentangTanggal('tanggal_selesai', 'Selesai', 'selesai');
    }

    /** Query dasar: seluruh mutasi/rangkap (tanpa catatan awal), belum disaring. */
    private function dasar()
    {
        return Penugasan::with(['dataPegawai.kepegawaian', 'dibuatOleh'])->where('jenis', '!=', Penugasan::JENIS_AWAL);
    }

    private function filteredQuery(Request $request)
    {
        return $this->filter($request)->terapkan($this->dasar());
    }

    /** Dari detail pegawai: pegawai sudah tetap. */
    public function create(Request $request, DataPegawai $pegawai): View
    {
        return $this->formulir($request, $pegawai, $request->query('asal') === 'daftar');
    }

    /** Dari halaman Mutasi & Rangkap: pegawai dipilih lewat dropdown di form itu sendiri (?pegawai=ID). */
    public function tambah(Request $request): View
    {
        $pegawai = DataPegawai::whereKey((int) $request->query('pegawai'))->first();

        return $this->formulir($request, $pegawai, true);
    }

    private function formulir(Request $request, ?DataPegawai $pegawai, bool $dariDaftar): View
    {
        $jenis = in_array($request->query('jenis'), self::JENIS_FORM, true) ? $request->query('jenis') : 'mutasi';
        $pegawai?->load(['kepegawaian', 'penugasanAktif']);

        $pending = fn (string $model) => $pegawai ? $model::where('data_pegawai_id', $pegawai->id)->where('status', $model::STATUS_PENDING)->count() : 0;

        return view('admin.penugasan.create', [
            'pegawai' => $pegawai,
            'jenis' => $jenis,
            'dariDaftar' => $dariDaftar,
            'utama' => $pegawai?->penugasanAktif->firstWhere('is_utama', true),
            'jumlahPending' => $pending(PengajuanCuti::class) + $pending(PengajuanLembur::class),
        ]);
    }

    public function store(Request $request, DataPegawai $pegawai): RedirectResponse
    {
        $jenis = $request->input('jenis');
        abort_unless(in_array($jenis, self::JENIS_FORM, true), 422);

        $units = config('kepegawaian.unit_kerja');
        $umum = [
            'unit_kerja' => ['required', 'string', Rule::in($units)],
            'jabatan' => [$jenis === 'mutasi' ? 'required' : 'nullable', 'string', Rule::in(Jabatan::daftar())],
            'peran' => ['required', Rule::in([Penugasan::PERAN_ANGGOTA, Penugasan::PERAN_KEPALA])],
            'no_sk' => ['nullable', 'string', 'max:100'],
            'keterangan' => ['nullable', 'string', 'max:1000'],
        ];

        $validated = $request->validate($jenis === 'mutasi'
            ? [...$umum,
                'tanggal_efektif' => ['required', 'date'],
                // Lokasi kerja baru (kosong = ikut tautan jabatan bila satu lokasi, atau tetap).
                'lokasi_kerja' => ['nullable', 'string', Rule::in(config('kepegawaian.lokasi_kerja'))],
                'pengajuan_pending' => ['required', Rule::in([PenugasanService::PENDING_LANJUT, PenugasanService::PENDING_TOLAK])]]
            : [...$umum,
                'tanggal_mulai' => ['required', 'date'],
                'tanggal_selesai' => ['nullable', 'date', 'after_or_equal:tanggal_mulai']],
            ['tanggal_selesai.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.']);

        $validated['jabatan'] = isset($validated['jabatan']) ? mb_strtoupper(trim($validated['jabatan'])) : null;
        // Jabatan harus jabatan bagian tujuan, lokasi harus lokasi jabatan itu (Master Jabatan). Mode Admin bebas.
        if (! Auth::user()->can(Izin::OVERRIDE)) {
            if (! Jabatan::jabatanSah($validated['unit_kerja'], $validated['jabatan'])) {
                throw ValidationException::withMessages(['jabatan' => "Jabatan harus jabatan di bagian {$validated['unit_kerja']}: "
                    . implode(', ', Jabatan::perUnit()[$validated['unit_kerja']] ?? []) . '.']);
            }
            if (! Jabatan::lokasiSah($validated['unit_kerja'], $validated['jabatan'], $validated['lokasi_kerja'] ?? null)) {
                throw ValidationException::withMessages(['lokasi_kerja' => "Lokasi kerja untuk {$validated['jabatan']} di bagian {$validated['unit_kerja']}: "
                    . implode(', ', Jabatan::lokasiUntuk($validated['unit_kerja'], $validated['jabatan'])) . '.']);
            }
        }

        $peringatan = $jenis === 'mutasi'
            ? PenugasanService::mutasi($pegawai, $validated, Auth::user())
            : PenugasanService::tambahRangkap($pegawai, $validated, Auth::user());

        $pesan = $jenis === 'mutasi'
            ? "{$pegawai->nama_lengkap} dimutasi ke {$validated['unit_kerja']} mulai " . Carbon::parse($validated['tanggal_efektif'])->format('d-m-Y') . '.'
            : "Rangkap tugas {$pegawai->nama_lengkap} di {$validated['unit_kerja']} ditambahkan.";

        Notifikasi::penugasanBerubah($pegawai->id,
            $jenis === 'mutasi' ? "Anda dimutasi ke {$validated['unit_kerja']}" : "Rangkap tugas di {$validated['unit_kerja']}",
            $jenis === 'mutasi'
                ? 'Berlaku mulai ' . Carbon::parse($validated['tanggal_efektif'])->translatedFormat('d F Y') . ($validated['jabatan'] ? " sebagai {$validated['jabatan']}." : '.')
                : 'Mulai ' . Carbon::parse($validated['tanggal_mulai'])->translatedFormat('d F Y') . '. Lembur di unit ini diajukan dengan memilih unit tersebut.');

        // Dibuat dari halaman Mutasi & Rangkap: kembali ke daftar, peringatan digabung ke pesan.
        if ($request->input('asal') === 'daftar') {
            return redirect()->route('admin.penugasan.index')->with('success', trim($pesan . ' ' . implode(' ', $peringatan)));
        }

        return $this->kembali($pegawai, $pesan, $peringatan);
    }

    public function edit(Penugasan $penugasan): View
    {
        return view('admin.penugasan.edit', ['penugasan' => $penugasan->load('dataPegawai')]);
    }

    /** Admin: koreksi langsung satu baris penugasan tanpa aturan mutasi/rangkap. */
    public function update(Request $request, Penugasan $penugasan): RedirectResponse
    {
        $v = $request->validate([
            'unit_kerja' => ['required', Rule::in(config('kepegawaian.unit_kerja'))],
            'jabatan' => ['nullable', 'string', 'max:255'],
            'peran' => ['required', Rule::in([Penugasan::PERAN_ANGGOTA, Penugasan::PERAN_KEPALA])],
            'tanggal_mulai' => ['required', 'date'],
            'tanggal_selesai' => ['nullable', 'date', 'after_or_equal:tanggal_mulai'],
            'no_sk' => ['nullable', 'string', 'max:100'],
            'keterangan' => ['nullable', 'string', 'max:1000'],
        ], ['tanggal_selesai.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.']);

        $v['jabatan'] = filled($v['jabatan'] ?? null) ? mb_strtoupper(trim($v['jabatan'])) : null;
        $peringatan = PenugasanService::ubahLangsung($penugasan, $v);

        return $this->kembali($penugasan->dataPegawai, "{$penugasan->jenisLabel()} di {$penugasan->unit_kerja} diperbarui langsung oleh Admin.", $peringatan);
    }

    public function akhiri(Request $request, Penugasan $penugasan): RedirectResponse
    {
        $validated = $request->validate(['tanggal_selesai' => ['required', 'date']]);

        $peringatan = PenugasanService::akhiri($penugasan, $validated['tanggal_selesai']);

        return $this->kembali($penugasan->dataPegawai, "Rangkap tugas di {$penugasan->unit_kerja} diakhiri.", $peringatan);
    }

    public function destroy(Request $request, Penugasan $penugasan): RedirectResponse
    {
        $pegawai = $penugasan->dataPegawai;

        try {
            $peringatan = PenugasanService::hapus($penugasan, (bool) Auth::user()?->can(Izin::OVERRIDE));
        } catch (ValidationException $e) {
            return back()->with('error', collect($e->errors())->flatten()->first());
        }

        $pesan = "{$penugasan->jenisLabel()} {$pegawai?->nama_lengkap} ke {$penugasan->unit_kerja} dihapus."
            . ($penugasan->is_utama ? ' Pegawai dikembalikan ke penempatan sebelumnya.' : '');

        // Dari halaman daftar Mutasi & Rangkap: tetap di daftar, peringatan digabung ke pesan.
        if ($request->input('kembali') === 'daftar') {
            return back()->with('success', trim($pesan . ' ' . implode(' ', $peringatan)));
        }

        return $this->kembali($pegawai, $pesan, $peringatan);
    }

    /**
     * @param  list<string>  $peringatan
     */
    private function kembali(DataPegawai $pegawai, string $pesan, array $peringatan): RedirectResponse
    {
        return redirect()
            ->route('admin.pegawai.show', ['pegawai' => $pegawai, 'tab' => 'penugasan'])
            ->with('success', $pesan)
            ->with('peringatan_penugasan', $peringatan);
    }
}
