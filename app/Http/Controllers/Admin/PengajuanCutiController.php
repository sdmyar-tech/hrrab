<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DataPegawai;
use App\Models\PengajuanCuti;
use App\Models\User;
use App\Support\ExcelExporter;
use App\Support\Kalender;
use Carbon\Carbon;
use App\Support\FilterDaftar;
use App\Support\HitungStatus;
use App\Support\Notifikasi;
use App\Support\PengajuanWorkflow;
use App\Support\RekapPengajuanPegawai;
use App\Support\Urutan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use App\Support\Izin;

class PengajuanCutiController extends Controller
{
    public function index(Request $request): View
    {
        $filter = $this->filter($request);
        $query = $filter->terapkan($this->dasar($request));
        $urut = Urutan::terapkan($query, [
            ...Urutan::tanggal('tgl', 'Tanggal cuti', 'pengajuan_cutis.tanggal_mulai'),
            ...Urutan::tanggal('diajukan', 'Diajukan', 'pengajuan_cutis.created_at'),
            ...Urutan::abjad('nama', 'Nama', Urutan::namaPegawai('pengajuan_cutis')),
        ]);
        $filter->urut($urut);
        $pengajuanCutis = $filter->paginasi($query);
        $bidangTabs = PengajuanWorkflow::gmTabCounts(PengajuanCuti::class, Auth::user());
        // Kartu angka: saringan yang sama tanpa status (baca-saja).
        $hitungStatus = HitungStatus::dari($this->filteredQuery(FilterDaftar::semuaStatus($request, paksa: true)));

        // Pilihan tahun menu Ekspor Rekap: hanya tahun yang punya cuti disetujui di data yang boleh dilihat.
        $tahunRekap = RekapPengajuanPegawai::tahunTersedia($this->dasar($request), 'tanggal_mulai');

        return view('admin.pengajuan-cuti.index', compact('pengajuanCutis', 'bidangTabs', 'hitungStatus', 'filter', 'tahunRekap') + $urut);
    }

    public function show(PengajuanCuti $pengajuanCuti): View
    {
        /** @var User $user */
        $user = Auth::user();

        $visible = PengajuanCuti::whereKey($pengajuanCuti->id);
        PengajuanWorkflow::scopeVisibleTo($visible, $user);

        if (! $visible->exists()) {
            abort(403, 'Anda tidak berwenang melihat pengajuan ini.');
        }

        $pengajuanCuti->load('dataPegawai.kepegawaian', 'approvedBy', 'kepalaApprovedBy', 'gmApprovedBy');

        return view('admin.pengajuan-cuti.show', compact('pengajuanCuti'));
    }

    public function export(Request $request): BinaryFileResponse
    {
        $pengajuanCutis = $this->filteredQuery(FilterDaftar::semuaStatus($request))->reorder('id')->get();

        $filename = ExcelExporter::namaFile('pengajuan-cuti');

        $headers = [
            'Nama Pegawai', 'NIP', 'Divisi', 'Jenis Cuti', 'Kategori Cuti Besar',
            'Tanggal Mulai', 'Tanggal Selesai', 'Lama (hari)', 'Pengganti Tugas',
            'Status', 'Tahap Saat Ini', 'Catatan Admin', 'Tanggal Pengajuan',
        ];

        $rows = $pengajuanCutis->map(fn ($item) => [
            $item->dataPegawai?->nama_lengkap,
            $item->dataPegawai?->nip,
            $item->unit_kerja ?? $item->dataPegawai?->kepegawaian?->unit_kerja,
            $item->jenisLabel(),
            $item->kategoriBesarLabel(),
            optional($item->tanggal_mulai)->format('d-m-Y'),
            optional($item->tanggal_selesai)->format('d-m-Y'),
            $item->lama_cuti,
            $item->pengganti_nama,
            $item->statusLabel(),
            $item->isPending() ? $item->currentLevelLabel() : '-',
            $item->catatan_admin,
            optional($item->created_at)->format('d-m-Y'),
        ]);

        return ExcelExporter::download($filename, $headers, $rows, 'Pengajuan Cuti');
    }

    /** Rekap per pegawai (sisa cuti, terpakai, jumlah pengajuan) untuk satu tahun; pegawai mengikuti hak lihat & filter aktif. */
    public function exportRekap(Request $request): BinaryFileResponse
    {
        return RekapPengajuanPegawai::cuti($this->filteredQuery(FilterDaftar::semuaStatus($request->duplicate(array_diff_key($request->query(), ['jenis' => 1])), paksa: true)), $request);
    }

    /** @return list<int> pengajuan di daftar ini yang menunggu persetujuan pengguna */
    private function idTugas(Request $request): array
    {
        return PengajuanWorkflow::idMenunggu($this->dasar($request), Auth::user());
    }

    /** Definisi filter halaman ini (dipakai daftar & ekspor). */
    private function filter(Request $request): FilterDaftar
    {
        return FilterDaftar::untuk($request)
            ->cari(['dataPegawai.nama_lengkap', 'dataPegawai.nip'], 'Cari pegawai, contoh: Siti', 'Cari pengajuan cuti menurut nama atau NIP pegawai')
            ->statusTugas(['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak'], $this->idTugas($request))
            ->pilihan('jenis', 'Jenis', ['tahunan' => 'Cuti Tahunan', 'besar' => 'Cuti Besar'], null, 'jenis_cuti')
            ->bagian('unit_kerja')
            ->periode('tanggal_mulai', 'tanggal_selesai', 'Periode cuti')
            ->pertahankan(['bidang']);
    }

    /** Query dasar: hanya yang boleh dilihat pengguna (+ bidang GM), belum disaring. */
    private function dasar(Request $request)
    {
        $query = PengajuanCuti::with('dataPegawai.kepegawaian')->latest('tanggal_mulai')->latest('id');
        PengajuanWorkflow::scopeVisibleTo($query, Auth::user());
        PengajuanWorkflow::scopeBidangGm($query, Auth::user(), $request->query('bidang', 'saya'));

        // Dari kartu dashboard "Cuti Hari Ini": cuti disetujui yang sedang berlangsung.
        if ($request->boolean('berlangsung')) {
            $query->where('status', PengajuanCuti::STATUS_APPROVED)
                ->whereDate('tanggal_mulai', '<=', now())->whereDate('tanggal_selesai', '>=', now());
        }

        return $query;
    }

    private function filteredQuery(Request $request)
    {
        return $this->filter($request)->terapkan($this->dasar($request));
    }

    public function approve(Request $request, PengajuanCuti $pengajuanCuti): RedirectResponse
    {
        /** @var User $approver */
        $approver = Auth::user();

        if (! PengajuanWorkflow::canAct($approver, $pengajuanCuti)) {
            abort(403, 'Anda tidak berwenang menyetujui pengajuan ini pada tahap ini.');
        }

        $tambahan = [];
        if ($pengajuanCuti->perluPengganti()) {
            $validated = $request->validate([
                'pengganti_nama' => ['required', 'array', 'min:1', 'max:5'],
                'pengganti_nama.*' => ['required', 'string', 'max:150', 'distinct'],
            ], [
                'pengganti_nama.required' => 'Nama pengganti tugas wajib dipilih sebelum pengajuan diteruskan.',
                'pengganti_nama.*.required' => 'Pilih pegawai pada setiap kolom pengganti, atau hapus kolom yang kosong.',
                'pengganti_nama.*.distinct' => 'Pengganti yang sama dipilih lebih dari sekali.',
            ]);

            $opsi = $pengajuanCuti->substituteOptions();
            foreach ($validated['pengganti_nama'] as $nama) {
                if (! $opsi->contains($nama) && ! $approver->can(Izin::OVERRIDE)) {
                    return redirect()->back()->with('error', "Pengganti {$nama} harus berasal dari divisi yang sama dengan pemohon.");
                }
            }

            $tambahan['pengganti_nama'] = PengajuanCuti::gabungPengganti($validated['pengganti_nama']);
        }

        $updates = PengajuanWorkflow::setujui($approver, $pengajuanCuti, $tambahan);
        Notifikasi::pengajuanDiproses($pengajuanCuti);

        return redirect()
            ->route('admin.pengajuan-cuti.index')
            ->with('success', $updates['current_level'] === null
                ? 'Pengajuan cuti berhasil disetujui.'
                : 'Pengajuan cuti disetujui dan ' . PengajuanWorkflow::keteranganLanjut($pengajuanCuti) . '.');
    }

    public function reject(Request $request, PengajuanCuti $pengajuanCuti): RedirectResponse
    {
        /** @var User $approver */
        $approver = Auth::user();

        if (! PengajuanWorkflow::canAct($approver, $pengajuanCuti)) {
            abort(403, 'Anda tidak berwenang menolak pengajuan ini pada tahap ini.');
        }

        $validated = $request->validate([
            'catatan_admin' => ['required', 'string', 'max:1000'],
        ], [
            'catatan_admin.required' => 'Alasan penolakan wajib diisi.',
        ]);

        $pengajuanCuti->update([
            'status' => PengajuanCuti::STATUS_REJECTED,
            'catatan_admin' => $validated['catatan_admin'],
            'approved_by' => $approver->id,
            'approved_at' => now(),
            'current_level' => null,
        ]);
        Notifikasi::pengajuanDiproses($pengajuanCuti);

        return redirect()
            ->route('admin.pengajuan-cuti.index')
            ->with('success', 'Pengajuan cuti ditolak.');
    }

    /** Admin: ubah langsung data & status pengajuan tanpa mengikuti tahapan persetujuan. */
    public function ubahAdmin(Request $request, PengajuanCuti $pengajuanCuti): RedirectResponse
    {
        $v = $request->validate([
            'status' => ['required', Rule::in([PengajuanCuti::STATUS_PENDING, PengajuanCuti::STATUS_APPROVED, PengajuanCuti::STATUS_REJECTED])],
            'current_level' => ['nullable', 'required_if:status,pending', Rule::in(array_keys(PengajuanWorkflow::pilihanTahapAdmin($pengajuanCuti)))],
            'jenis_cuti' => ['required', Rule::in([PengajuanCuti::JENIS_TAHUNAN, PengajuanCuti::JENIS_BESAR])],
            'kategori_cuti_besar' => ['nullable', 'required_if:jenis_cuti,besar', Rule::in([...array_keys(PengajuanCuti::KATEGORI_BESAR_OPTIONS), $pengajuanCuti->kategori_cuti_besar])],
            'tanggal_mulai' => ['required', 'date'],
            'tanggal_selesai' => ['required', 'date', 'after_or_equal:tanggal_mulai'],
            // Pengganti tugas: dipilih dari daftar pegawai aktif (nilai lama tetap boleh dipertahankan).
            'pengganti_nama' => ['nullable', 'array', 'max:5'],
            'pengganti_nama.*' => ['nullable', 'string', 'max:150', 'distinct:ignore_case',
                Rule::in([...DataPegawai::opsiPilihan()->pluck('nama'), ...$pengajuanCuti->penggantiDaftar()])],
            'keterangan' => ['nullable', 'string', 'max:1000'],
            'catatan_admin' => ['nullable', 'string', 'max:1000'],
        ], ['pengganti_nama.in' => 'Pilih pengganti tugas dari daftar pegawai.']);

        $statusLama = $pengajuanCuti->status;
        $pengajuanCuti->update([
            ...$v,
            'kategori_cuti_besar' => $v['jenis_cuti'] === PengajuanCuti::JENIS_BESAR ? $v['kategori_cuti_besar'] : null,
            'pengganti_nama' => PengajuanCuti::gabungPengganti($v['pengganti_nama'] ?? []),
            // Lama cuti selalu otomatis (hari kerja, sama dengan pengajuan pegawai), tidak diisi manual.
            'lama_cuti' => max(1, Kalender::jumlahHariKerja(Carbon::parse($v['tanggal_mulai']), Carbon::parse($v['tanggal_selesai']), $pengajuanCuti->dataPegawai)),
            ...PengajuanWorkflow::statusAdmin($pengajuanCuti, $v['status'], $v['current_level'] ?? null, Auth::user()),
        ]);

        if ($statusLama !== $pengajuanCuti->status || $pengajuanCuti->wasChanged(['current_level', 'tahap_ke'])) {
            Notifikasi::pengajuanDiproses($pengajuanCuti);
        }

        return back()->with('success', 'Pengajuan cuti diperbarui langsung oleh Admin.');
    }

    public function destroy(PengajuanCuti $pengajuanCuti): RedirectResponse
    {
        $nama = $pengajuanCuti->dataPegawai?->nama_lengkap;
        $pengajuanCuti->delete();

        return redirect()->route('admin.pengajuan-cuti.index')->with('success', "Pengajuan cuti {$nama} dihapus.");
    }
}
