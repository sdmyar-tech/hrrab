<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PengajuanIzinKeluar;
use App\Models\User;
use App\Support\ExcelExporter;
use App\Support\FilterDaftar;
use App\Support\HitungStatus;
use App\Support\Kalender;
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

/** Persetujuan izin (keluar / telat masuk / tidak masuk); alur sama dengan cuti: atasan langsung → Kepala SDM. */
class IzinKeluarController extends Controller
{
    public function index(Request $request): View
    {
        $filter = $this->filter($request);
        $query = $filter->terapkan($this->dasar($request));
        $urut = Urutan::terapkan($query, [
            ...Urutan::tanggal('tgl', 'Tanggal izin', 'pengajuan_izin_keluars.tanggal'),
            ...Urutan::tanggal('diajukan', 'Diajukan', 'pengajuan_izin_keluars.created_at'),
            ...Urutan::abjad('nama', 'Nama', Urutan::namaPegawai('pengajuan_izin_keluars')),
        ]);
        $filter->urut($urut);
        $izinKeluars = $filter->paginasi($query);
        $bidangTabs = PengajuanWorkflow::gmTabCounts(PengajuanIzinKeluar::class, Auth::user());
        // Kartu angka: saringan yang sama tanpa status (baca-saja).
        $hitungStatus = HitungStatus::dari($this->filteredQuery(FilterDaftar::semuaStatus($request, paksa: true)));

        // Pilihan tahun menu Ekspor Rekap: hanya tahun yang punya izin disetujui di data yang boleh dilihat.
        $tahunRekap = RekapPengajuanPegawai::tahunTersedia($this->dasar($request), 'tanggal');

        return view('admin.izin-keluar.index', compact('izinKeluars', 'bidangTabs', 'hitungStatus', 'filter', 'tahunRekap') + $urut);
    }

    public function show(PengajuanIzinKeluar $izinKeluar): View
    {
        $visible = PengajuanIzinKeluar::whereKey($izinKeluar->id);
        PengajuanWorkflow::scopeVisibleTo($visible, Auth::user());
        abort_unless($visible->exists(), 403, 'Anda tidak berwenang melihat pengajuan ini.');

        $izinKeluar->load('dataPegawai.kepegawaian', 'approvedBy', 'kepalaApprovedBy', 'gmApprovedBy');

        return view('admin.izin-keluar.show', compact('izinKeluar'));
    }

    public function export(Request $request): BinaryFileResponse
    {
        $rows = $this->filteredQuery(FilterDaftar::semuaStatus($request))->reorder('id')->get()->map(fn (PengajuanIzinKeluar $i) => [
            $i->dataPegawai?->nama_lengkap,
            $i->dataPegawai?->nip,
            $i->unit_kerja,
            $i->jenisLabel(),
            optional($i->tanggal)->format('d-m-Y'),
            $i->tanggalAkhir()->format('d-m-Y'),
            $i->isHarian() ? $i->lama_hari : null,
            $i->isKeluar() ? substr((string) $i->jam_keluar, 0, 5) : '-',
            $i->isHarian() ? '-' : ($i->tidakKembali() ? 'Tidak kembali' : substr((string) $i->jam_kembali, 0, 5)),
            $i->keperluanLabel(),
            $i->alasan,
            $i->statusLabel(),
            $i->isPending() ? $i->currentLevelLabel() : '-',
            $i->kode_tiket,
            $i->catatan_admin,
            optional($i->created_at)->format('d-m-Y H:i'),
        ]);

        return ExcelExporter::download(ExcelExporter::namaFile('izin'), [
            'Nama Pegawai', 'NIP', 'Bagian', 'Jenis Izin', 'Tanggal Mulai', 'Tanggal Selesai', 'Lama (hari kerja)', 'Jam Keluar', 'Jam Kembali / Tiba', 'Keperluan', 'Alasan',
            'Status', 'Tahap Saat Ini', 'Kode Tiket', 'Catatan', 'Tanggal Pengajuan',
        ], $rows, 'Izin');
    }

    /** Rekap per pegawai (izin keluar/telat/tidak masuk) untuk satu tahun; pegawai mengikuti hak lihat & filter aktif. */
    public function exportRekap(Request $request): BinaryFileResponse
    {
        return RekapPengajuanPegawai::izin($this->filteredQuery(FilterDaftar::semuaStatus($request->duplicate(array_diff_key($request->query(), ['jenis' => 1])), paksa: true)), $request);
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
            ->cari(['kode_tiket', 'dataPegawai.nama_lengkap', 'dataPegawai.nip'], 'Cari pegawai atau tiket, contoh: Siti', 'Cari izin menurut nama, NIP, atau kode tiket')
            ->statusTugas(['pending' => 'Menunggu', 'approved' => 'Disetujui', 'rejected' => 'Ditolak'], $this->idTugas($request))
            ->pilihan('jenis', 'Jenis', PengajuanIzinKeluar::JENIS)
            ->bagian('unit_kerja')
            ->rentangTanggal('tanggal', 'Tanggal')
            ->pertahankan(['bidang']);
    }

    /** Query dasar: hanya yang boleh dilihat pengguna (+ bidang GM), belum disaring. */
    private function dasar(Request $request)
    {
        $query = PengajuanIzinKeluar::with('dataPegawai.kepegawaian')->latest('tanggal')->latest('id');
        PengajuanWorkflow::scopeVisibleTo($query, Auth::user());
        PengajuanWorkflow::scopeBidangGm($query, Auth::user(), $request->query('bidang', 'saya'));

        return $query;
    }

    private function filteredQuery(Request $request)
    {
        return $this->filter($request)->terapkan($this->dasar($request));
    }

    public function approve(PengajuanIzinKeluar $izinKeluar): RedirectResponse
    {
        /** @var User $approver */
        $approver = Auth::user();
        abort_unless(PengajuanWorkflow::canAct($approver, $izinKeluar), 403, 'Anda tidak berwenang menyetujui pengajuan ini pada tahap ini.');

        $updates = PengajuanWorkflow::setujui($approver, $izinKeluar);
        Notifikasi::pengajuanDiproses($izinKeluar);

        return redirect()->route('admin.izin-keluar.index')->with('success', match (true) {
            $updates['current_level'] !== null => 'Izin disetujui dan ' . PengajuanWorkflow::keteranganLanjut($izinKeluar) . '.',
            $izinKeluar->punyaTiket() => 'Izin disetujui. Tiket keluar sudah terbit untuk pegawai.',
            default => $izinKeluar->jenisLabel() . ' disetujui dan tercatat di absensi pegawai.',
        });
    }

    public function reject(Request $request, PengajuanIzinKeluar $izinKeluar): RedirectResponse
    {
        /** @var User $approver */
        $approver = Auth::user();
        abort_unless(PengajuanWorkflow::canAct($approver, $izinKeluar), 403, 'Anda tidak berwenang menolak pengajuan ini pada tahap ini.');

        $validated = $request->validate(['catatan_admin' => ['required', 'string', 'max:1000']], ['catatan_admin.required' => 'Alasan penolakan wajib diisi.']);

        $izinKeluar->update([
            'status' => PengajuanIzinKeluar::STATUS_REJECTED,
            'catatan_admin' => $validated['catatan_admin'],
            'approved_by' => $approver->id,
            'approved_at' => now(),
            'current_level' => null,
        ]);
        Notifikasi::pengajuanDiproses($izinKeluar);

        return redirect()->route('admin.izin-keluar.index')->with('success', 'Izin ditolak.');
    }

    /** Admin: ubah langsung data & status tanpa mengikuti tahapan persetujuan. */
    public function ubahAdmin(Request $request, PengajuanIzinKeluar $izinKeluar): RedirectResponse
    {
        $tidakKembali = $request->boolean('tidak_kembali');
        $jenis = (string) $request->input('jenis');
        $harian = $jenis === PengajuanIzinKeluar::JENIS_HARIAN;
        $telat = $jenis === PengajuanIzinKeluar::JENIS_TELAT;
        $v = $request->validate([
            'status' => ['required', Rule::in([PengajuanIzinKeluar::STATUS_PENDING, PengajuanIzinKeluar::STATUS_APPROVED, PengajuanIzinKeluar::STATUS_REJECTED])],
            'current_level' => ['nullable', 'required_if:status,pending', Rule::in(array_keys(PengajuanWorkflow::pilihanTahapAdmin($izinKeluar)))],
            'jenis' => ['required', Rule::in(array_keys(PengajuanIzinKeluar::JENIS))],
            'tanggal' => ['required', 'date'],
            'tanggal_selesai' => [$harian ? 'required' : 'nullable', 'date', 'after_or_equal:tanggal'],
            'jam_keluar' => [$harian || $telat ? 'nullable' : 'required', 'date_format:H:i'],
            // Izin telat: jam_kembali = jam tiba.
            'jam_kembali' => [$harian || ($tidakKembali && ! $telat) ? 'nullable' : 'required', 'date_format:H:i', ...($telat ? [] : ['after:jam_keluar'])],
            'keperluan' => ['required', Rule::in(array_keys(PengajuanIzinKeluar::keperluanUntuk($jenis ?: PengajuanIzinKeluar::JENIS_JAM)))],
            'alasan' => ['required', 'string', 'max:500'],
            'catatan_admin' => ['nullable', 'string', 'max:1000'],
        ], [
            'jam_kembali.required' => $telat ? 'Jam tiba wajib diisi.' : 'Isi jam kembali, atau centang "Tidak kembali".',
            'keperluan.in' => 'Keperluan ini tidak tersedia untuk jenis izin yang dipilih.',
        ]);

        // Kolom milik jenis lain dikosongkan; lama izin tidak masuk dihitung ulang dalam hari kerja.
        $kolomJenis = match (true) {
            $harian => ['jam_keluar' => null, 'jam_kembali' => null, 'kode_tiket' => null,
                'lama_hari' => Kalender::jumlahHariKerja(Carbon::parse($v['tanggal']), Carbon::parse($v['tanggal_selesai']), $izinKeluar->dataPegawai)],
            $telat => ['jam_keluar' => null, 'tanggal_selesai' => null, 'lama_hari' => null, 'kode_tiket' => null],
            default => ['tanggal_selesai' => null, 'lama_hari' => null, 'jam_kembali' => $tidakKembali ? null : $v['jam_kembali']],
        };

        $statusLama = $izinKeluar->status;
        $izinKeluar->update([
            ...$v,
            ...$kolomJenis,
            ...PengajuanWorkflow::statusAdmin($izinKeluar, $v['status'], $v['current_level'] ?? null, Auth::user()),
        ]);

        if ($statusLama !== $izinKeluar->status || $izinKeluar->wasChanged(['current_level', 'tahap_ke'])) {
            Notifikasi::pengajuanDiproses($izinKeluar);
        }

        return back()->with('success', 'Izin diperbarui langsung oleh Admin.');
    }

    public function destroy(PengajuanIzinKeluar $izinKeluar): RedirectResponse
    {
        $nama = $izinKeluar->dataPegawai?->nama_lengkap;
        $izinKeluar->delete();

        return redirect()->route('admin.izin-keluar.index')->with('success', "Izin {$nama} dihapus.");
    }
}
