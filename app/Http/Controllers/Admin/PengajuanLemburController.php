<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PengajuanLembur;
use App\Models\User;
use App\Support\ExcelExporter;
use App\Support\FilterDaftar;
use App\Support\HitungStatus;
use App\Support\Notifikasi;
use App\Support\PengajuanWorkflow;
use App\Support\RekapPengajuanPegawai;
use App\Support\Urutan;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PengajuanLemburController extends Controller
{
    public function index(Request $request): View
    {
        $filter = $this->filter($request);
        $query = $filter->terapkan($this->dasar($request));
        $urut = Urutan::terapkan($query, [
            ...Urutan::tanggal('tgl', 'Tanggal lembur', 'pengajuan_lemburs.tanggal'),
            ...Urutan::tanggal('diajukan', 'Diajukan', 'pengajuan_lemburs.created_at'),
            ...Urutan::abjad('nama', 'Nama', Urutan::namaPegawai('pengajuan_lemburs')),
        ]);
        $filter->urut($urut);
        $pengajuanLemburs = $filter->paginasi($query);
        $bidangTabs = PengajuanWorkflow::gmTabCounts(PengajuanLembur::class, Auth::user());
        // Kartu angka: saringan yang sama tanpa status (baca-saja).
        $hitungStatus = HitungStatus::dari($this->filteredQuery(FilterDaftar::semuaStatus($request, paksa: true)));

        return view('admin.pengajuan-lembur.index', compact('pengajuanLemburs', 'bidangTabs', 'hitungStatus', 'filter') + $urut);
    }

    public function show(PengajuanLembur $pengajuanLembur): View
    {
        /** @var User $user */
        $user = Auth::user();

        $visible = PengajuanLembur::whereKey($pengajuanLembur->id);
        PengajuanWorkflow::scopeVisibleTo($visible, $user);

        if (! $visible->exists()) {
            abort(403, 'Anda tidak berwenang melihat pengajuan ini.');
        }

        $pengajuanLembur->load('dataPegawai.kepegawaian', 'approvedBy', 'kepalaApprovedBy', 'gmApprovedBy');

        return view('admin.pengajuan-lembur.show', compact('pengajuanLembur'));
    }

    public function export(Request $request): BinaryFileResponse
    {
        $pengajuanLemburs = $this->filteredQuery(FilterDaftar::semuaStatus($request))->reorder('id')->get();

        $filename = ExcelExporter::namaFile('pengajuan-lembur');

        $headers = [
            'Nama Pegawai', 'NIP', 'Bagian', 'Tanggal', 'Hari', 'Uraian Tugas',
            'Jam Mulai', 'Jam Selesai', 'Jumlah Jam', 'Status', 'Tahap Saat Ini', 'Catatan Admin', 'Tanggal Pengajuan',
        ];

        $rows = $pengajuanLemburs->map(fn ($item) => [
            $item->dataPegawai?->nama_lengkap,
            $item->dataPegawai?->nip,
            $item->unit_kerja ?? $item->dataPegawai?->kepegawaian?->unit_kerja,
            optional($item->tanggal)->format('d-m-Y'),
            $item->hari,
            $item->uraian_tugas,
            $item->jam_mulai,
            $item->jam_selesai,
            $item->jumlah_jam,
            $item->statusLabel(),
            $item->isPending() ? $item->currentLevelLabel() : '-',
            $item->catatan_admin,
            optional($item->created_at)->format('d-m-Y H:i'),
        ]);

        return ExcelExporter::download($filename, $headers, $rows, 'Pengajuan Lembur');
    }

    /** Rekap per pegawai (jumlah pengajuan & jam lembur disetujui) untuk satu tahun; pegawai mengikuti hak lihat & filter aktif. */
    public function exportRekap(Request $request): BinaryFileResponse
    {
        return RekapPengajuanPegawai::lembur($this->filteredQuery(FilterDaftar::semuaStatus($request)), RekapPengajuanPegawai::tahun($request));
    }

    /** @return list<int> pengajuan di daftar ini yang menunggu persetujuan pengguna */
    private function idTugas(Request $request): array
    {
        return PengajuanWorkflow::idMenunggu($this->dasar($request), Auth::user());
    }

    /** Definisi filter halaman ini (dipakai daftar & ekspor): cari, status, bagian, rentang tanggal lembur. */
    private function filter(Request $request): FilterDaftar
    {
        return FilterDaftar::untuk($request)
            ->cari(['dataPegawai.nama_lengkap', 'dataPegawai.nip'], 'Cari pegawai, contoh: Siti', 'Cari pengajuan lembur menurut nama atau NIP pegawai')
            ->statusTugas(['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak'], $this->idTugas($request))
            ->bagian('unit_kerja')
            ->rentangTanggal('tanggal', 'Tanggal')
            ->pertahankan(['bidang']);
    }

    /** Query dasar: hanya yang boleh dilihat pengguna (+ bidang GM), belum disaring. */
    private function dasar(Request $request)
    {
        $query = PengajuanLembur::with('dataPegawai.kepegawaian')->latest('tanggal')->latest('id');
        PengajuanWorkflow::scopeVisibleTo($query, Auth::user());
        PengajuanWorkflow::scopeBidangGm($query, Auth::user(), $request->query('bidang', 'saya'));

        return $query;
    }

    private function filteredQuery(Request $request)
    {
        return $this->filter($request)->terapkan($this->dasar($request));
    }

    public function approve(PengajuanLembur $pengajuanLembur): RedirectResponse
    {
        /** @var User $approver */
        $approver = Auth::user();

        if (! PengajuanWorkflow::canAct($approver, $pengajuanLembur)) {
            abort(403, 'Anda tidak berwenang menyetujui pengajuan ini pada tahap ini.');
        }

        $updates = PengajuanWorkflow::setujui($approver, $pengajuanLembur);
        Notifikasi::pengajuanDiproses($pengajuanLembur);

        return redirect()
            ->route('admin.pengajuan-lembur.index')
            ->with('success', $updates['current_level'] === null
                ? 'Pengajuan lembur berhasil disetujui.'
                : 'Pengajuan lembur disetujui dan ' . PengajuanWorkflow::keteranganLanjut($pengajuanLembur) . '.');
    }

    public function reject(Request $request, PengajuanLembur $pengajuanLembur): RedirectResponse
    {
        /** @var User $approver */
        $approver = Auth::user();

        if (! PengajuanWorkflow::canAct($approver, $pengajuanLembur)) {
            abort(403, 'Anda tidak berwenang menolak pengajuan ini pada tahap ini.');
        }

        $validated = $request->validate([
            'catatan_admin' => ['required', 'string', 'max:1000'],
        ], [
            'catatan_admin.required' => 'Alasan penolakan wajib diisi.',
        ]);

        $pengajuanLembur->update([
            'status' => PengajuanLembur::STATUS_REJECTED,
            'catatan_admin' => $validated['catatan_admin'],
            'approved_by' => $approver->id,
            'approved_at' => now(),
            'current_level' => null,
        ]);
        Notifikasi::pengajuanDiproses($pengajuanLembur);

        return redirect()
            ->route('admin.pengajuan-lembur.index')
            ->with('success', 'Pengajuan lembur ditolak.');
    }

    /** Admin: ubah langsung data & status pengajuan tanpa mengikuti tahapan persetujuan. */
    public function ubahAdmin(Request $request, PengajuanLembur $pengajuanLembur): RedirectResponse
    {
        $v = $request->validate([
            'status' => ['required', Rule::in([PengajuanLembur::STATUS_PENDING, PengajuanLembur::STATUS_APPROVED, PengajuanLembur::STATUS_REJECTED])],
            'current_level' => ['nullable', 'required_if:status,pending', Rule::in(array_keys(PengajuanWorkflow::pilihanTahapAdmin($pengajuanLembur)))],
            'tanggal' => ['required', 'date'],
            'uraian_tugas' => ['required', 'string', 'max:2000'],
            'jam_mulai' => ['required', 'date_format:H:i'],
            'jam_selesai' => ['required', 'date_format:H:i', 'after:jam_mulai'],
            'catatan_admin' => ['nullable', 'string', 'max:1000'],
        ], ['jam_selesai.after' => 'Jam selesai harus setelah jam mulai.']);
        // Jumlah jam selalu otomatis dari jam mulai–selesai (sama dengan pengajuan pegawai), tidak diisi manual.
        $v['jumlah_jam'] = round(Carbon::createFromFormat('H:i', $v['jam_mulai'])->diffInMinutes(Carbon::createFromFormat('H:i', $v['jam_selesai'])) / 60, 2);

        $statusLama = $pengajuanLembur->status;
        $pengajuanLembur->update([
            ...$v,
            'hari' => Carbon::parse($v['tanggal'])->translatedFormat('l'),
            ...PengajuanWorkflow::statusAdmin($pengajuanLembur, $v['status'], $v['current_level'] ?? null, Auth::user()),
        ]);

        if ($statusLama !== $pengajuanLembur->status || $pengajuanLembur->wasChanged(['current_level', 'tahap_ke'])) {
            Notifikasi::pengajuanDiproses($pengajuanLembur);
        }

        return back()->with('success', 'Pengajuan lembur diperbarui langsung oleh Admin.');
    }

    public function destroy(PengajuanLembur $pengajuanLembur): RedirectResponse
    {
        $nama = $pengajuanLembur->dataPegawai?->nama_lengkap;
        $pengajuanLembur->delete();

        return redirect()->route('admin.pengajuan-lembur.index')->with('success', "Pengajuan lembur {$nama} dihapus.");
    }
}
