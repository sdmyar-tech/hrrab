<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DataPegawai;
use App\Models\SuratPeringatan;
use App\Models\User;
use App\Support\ExcelExporter;
use App\Support\FilterDaftar;
use App\Support\Notifikasi;
use App\Support\SuratPeringatanAkses;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Surat peringatan: tiap SP berlaku 6 bulan; SP baru saat SP terakhir masih berlaku naik tingkat (maks SP3), selain itu SP1. */
class SuratPeringatanController extends Controller
{
    public function index(Request $request): View
    {
        $user = $this->pengguna();
        abort_unless(SuratPeringatanAkses::bolehMembuka($user), 403, 'Anda tidak berwenang membuka surat peringatan.');

        $bulan = $this->bulan($request->query('bulan'));
        $bolehDiberi = SuratPeringatanAkses::pegawaiBoleh($user);
        $filter = $this->filter($request);
        $daftar = $this->daftar($request, $user, $bolehDiberi)->orderByDesc('tanggal')->orderByDesc('id')->get();

        // SP terbaru per pegawai → pratinjau "akan menjadi SP berapa" di form (dihitung ulang di JS menurut tanggal).
        $spTerakhir = SuratPeringatan::whereIn('data_pegawai_id', $bolehDiberi->pluck('id'))
            ->orderByDesc('tanggal')->orderByDesc('id')->get()->unique('data_pegawai_id')->keyBy('data_pegawai_id');

        return view('admin.surat-peringatan.index', [
            'bulan' => $bulan,
            'filter' => $filter,
            'daftar' => $daftar,
            'pegawai' => $bolehDiberi,
            'spTerakhir' => $spTerakhir,
        ]);
    }

    /** Ekspor SP bulan & pencarian yang sedang dilihat (lingkup sama dengan halaman). */
    public function export(Request $request): BinaryFileResponse
    {
        $user = $this->pengguna();
        abort_unless(SuratPeringatanAkses::bolehMembuka($user), 403, 'Anda tidak berwenang membuka surat peringatan.');

        $bulan = $this->bulan($request->query('bulan'));
        $rows = $this->daftar($request, $user, SuratPeringatanAkses::pegawaiBoleh($user))->orderBy('tanggal')->orderBy('id')->get()
            ->map(fn (SuratPeringatan $sp) => [
                $sp->tanggal->format('d-m-Y'),
                $sp->dataPegawai?->nama_lengkap,
                $sp->dataPegawai?->nip,
                $sp->dataPegawai?->kepegawaian?->jabatan,
                $sp->unit_kerja,
                $sp->label(),
                $sp->alasan,
                $sp->keterangan,
                $sp->pemberi?->name,
            ]);

        return ExcelExporter::download(ExcelExporter::namaFile('surat-peringatan-' . $bulan->format('Y-m')), [
            'Tanggal', 'Pegawai', 'NIP', 'Jabatan', 'Bagian', 'SP', 'Alasan', 'Keterangan', 'Diberikan Oleh',
        ], $rows, 'Surat Peringatan');
    }

    /** Definisi filter halaman ini (dipakai daftar & ekspor): cari, status berlaku, tingkat, bagian, bulan. */
    private function filter(Request $request): FilterDaftar
    {
        return FilterDaftar::untuk($request)
            ->cari(['dataPegawai.nama_lengkap', 'dataPegawai.nip'], 'Cari pegawai, contoh: Siti', 'Cari surat peringatan menurut nama atau NIP pegawai')
            // Masa berlaku 6 bulan (tanggal + 6 bln − 1 hari), sama dengan SuratPeringatan::berlakuSampai().
            ->pilihan('status', 'Masa berlaku', ['berlaku' => 'Masih berlaku', 'kedaluwarsa' => 'Kedaluwarsa'], fn ($q, $v) => $q->whereRaw(
                'DATE_SUB(DATE_ADD(surat_peringatans.tanggal, INTERVAL ' . SuratPeringatan::MASA_BERLAKU_BULAN . ' MONTH), INTERVAL 1 DAY) ' . ($v === 'berlaku' ? '>=' : '<') . ' CURDATE()'
            ))
            ->pilihan('jenis', 'Tingkat', ['1' => 'SP1', '2' => 'SP2', '3' => 'SP3'], null, 'tingkat')
            ->bagian('unit_kerja')
            ->bulan('tanggal')
            ->pertahankan(['bulan']);
    }

    /** SP dalam lingkup pengguna, disaring filter halaman (termasuk bulan terpilih). */
    private function daftar(Request $request, User $user, $bolehDiberi): Builder
    {
        $lingkup = SuratPeringatanAkses::lihatSemua($user) ? null : $bolehDiberi->pluck('id');

        return $this->filter($request)->terapkan(
            SuratPeringatan::with('dataPegawai.kepegawaian', 'pemberi')->when($lingkup, fn ($q) => $q->whereIn('data_pegawai_id', $lingkup))
        );
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->pengguna();
        $data = $request->validate([
            'data_pegawai_id' => ['required', 'integer', 'exists:data_pegawais,id'],
            'tanggal' => ['required', 'date', 'before_or_equal:today'],
            'alasan' => ['required', 'string', 'max:255'],
            'keterangan' => ['nullable', 'string', 'max:2000'],
        ], [
            'data_pegawai_id.required' => 'Pilih pegawai.',
            'tanggal.before_or_equal' => 'Tanggal SP tidak boleh di masa depan.',
            'alasan.required' => 'Tulis alasan / pelanggaran.',
        ]);
        $pegawai = DataPegawai::with('kepegawaian')->findOrFail($data['data_pegawai_id']);
        abort_unless(SuratPeringatanAkses::bisaBeri($user, $pegawai), 403, 'Anda tidak berwenang memberi SP untuk pegawai ini.');

        $tanggal = Carbon::parse($data['tanggal']);
        // Tingkat dihitung dari SP terbaru, jadi SP baru tidak boleh bertanggal sebelum SP terbaru.
        $terakhir = SuratPeringatan::terakhirUntuk($pegawai->id);
        if ($terakhir && $tanggal->lt($terakhir->tanggal)) {
            throw ValidationException::withMessages(['tanggal' => "Tanggal tidak boleh sebelum {$terakhir->label()} terakhir ({$terakhir->tanggal->translatedFormat('d M Y')})."]);
        }
        $tingkat = SuratPeringatan::tingkatBerikut($pegawai->id, $tanggal);
        if (! $tingkat) {
            throw ValidationException::withMessages(['data_pegawai_id' => "{$pegawai->nama_lengkap} masih dalam masa SP3 sampai " . $terakhir->berlakuSampai()->translatedFormat('d M Y') . ' (maksimal SP3).']);
        }

        $sp = SuratPeringatan::create([
            ...$data,
            'unit_kerja' => $pegawai->kepegawaian?->unit_kerja,
            'tingkat' => $tingkat,
            'diberikan_oleh' => $user->id,
        ]);
        Notifikasi::spDiberikan($sp);

        return redirect()->route('admin.surat-peringatan.index', ['bulan' => $tanggal->format('Y-m')])
            ->with('success', "SP{$tingkat} untuk {$pegawai->nama_lengkap} tersimpan, berlaku sampai " . $sp->berlakuSampai()->translatedFormat('d M Y') . '.');
    }

    public function destroy(SuratPeringatan $suratPeringatan): RedirectResponse
    {
        abort_unless(SuratPeringatanAkses::bisaHapus($this->pengguna(), $suratPeringatan), 403, 'Hanya SP terbaru pegawai yang bisa dihapus (oleh pemberi, Kepala SDM, atau Admin).');
        $bulan = $suratPeringatan->tanggal->format('Y-m');
        $suratPeringatan->delete();

        return redirect()->route('admin.surat-peringatan.index', ['bulan' => $bulan])->with('success', 'Surat peringatan dihapus.');
    }

    /** Bulan dari "YYYY-MM" (bawaan bulan ini). */
    private function bulan(?string $nilai): Carbon
    {
        return $nilai && preg_match('/^\d{4}-\d{2}$/', $nilai) ? Carbon::createFromFormat('Y-m-d', $nilai . '-01')->startOfDay() : now()->startOfMonth();
    }

    private function pengguna(): User
    {
        /** @var User */
        return Auth::user();
    }
}
