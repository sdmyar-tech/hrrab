<?php

namespace App\Http\Controllers;

use App\Models\HariLibur;
use App\Models\IzinAbsensi;
use App\Models\PengajuanCuti;
use App\Models\PengajuanIzinKeluar;
use App\Models\Unit;
use App\Models\User;
use App\Support\ExcelExporter;
use App\Support\Kalender;
use App\Support\SinkronLibur;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use App\Support\Izin;

/**
 * Kalender pegawai: tanggal merah (manual + hasil sinkron API), hari kerja, serta cuti & izin keluar milik pegawai yang login.
 * Semua akun internal melihat; hanya Super Admin & Kepala SDM (kelola-kalender) yang mengatur tanggal merah.
 */
class KalenderController extends Controller
{
    public function index(Request $request): View
    {
        /** @var User $user */
        $user = Auth::user();
        $bulan = rescue(fn () => Carbon::createFromFormat('Y-m', (string) $request->query('bulan'))->startOfMonth(), now()->startOfMonth(), false);
        $awalGrid = $bulan->copy()->startOfWeek(Carbon::MONDAY);
        $akhirGrid = $bulan->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY);

        $libur = HariLibur::whereBetween('tanggal', [$awalGrid->toDateString(), $akhirGrid->toDateString()])->get()
            ->keyBy(fn (HariLibur $h) => $h->tanggal->toDateString());

        // Agenda pribadi: cuti & izin (menunggu/disetujui) milik pegawai yang login.
        $agenda = [];
        if ($pegawai = $user->dataPegawai) {
            PengajuanCuti::where('data_pegawai_id', $pegawai->id)->whereIn('status', [PengajuanCuti::STATUS_PENDING, PengajuanCuti::STATUS_APPROVED])
                ->whereDate('tanggal_mulai', '<=', $akhirGrid)->whereDate('tanggal_selesai', '>=', $awalGrid)->get()
                ->each(function (PengajuanCuti $c) use (&$agenda, $awalGrid, $akhirGrid) {
                    foreach (CarbonPeriod::create($c->tanggal_mulai->max($awalGrid), $c->tanggal_selesai->min($akhirGrid)) as $t) {
                        $agenda[$t->toDateString()][] = ['jenis' => 'cuti', 'teks' => $c->jenisLabel(), 'menunggu' => $c->isPending()];
                    }
                });
            PengajuanIzinKeluar::where('data_pegawai_id', $pegawai->id)->bertumpuk($awalGrid->toDateString(), $akhirGrid->toDateString())->get()
                ->each(function (PengajuanIzinKeluar $i) use (&$agenda, $awalGrid, $akhirGrid, $pegawai) {
                    $teks = match (true) {
                        $i->isHarian() => 'Izin ' . mb_strtolower($i->keperluanLabel()),
                        $i->isTelat() => 'Izin telat s/d ' . $i->jamTiba(),
                        default => 'Izin keluar ' . substr((string) $i->jam_keluar, 0, 5),
                    };
                    foreach (CarbonPeriod::create($i->tanggal->max($awalGrid), $i->tanggalAkhir()->min($akhirGrid)) as $t) {
                        // Izin tidak masuk hanya ditandai di hari kerja pegawai (di luar jadwal/tanggal merah tidak dihitung).
                        if (! $i->isHarian() || Kalender::isHariKerja($t, $pegawai)) {
                            $agenda[$t->toDateString()][] = ['jenis' => 'izin', 'teks' => $teks, 'menunggu' => $i->isPending()];
                        }
                    }
                });
        }

        // Dispensasi / izin telat hari itu: pengelola absensi melihat semua yang umum; pegawai hanya yang berlaku untuknya.
        $kelolaAbsensi = $user->can(Izin::ABSENSI_MANAGE);
        $unit = $pegawai?->kepegawaian?->unit_kerja;
        $dispensasi = IzinAbsensi::with('pembuat')->where('jenis', IzinAbsensi::JENIS_TELAT)
            ->whereBetween('tanggal', [$awalGrid->toDateString(), $akhirGrid->toDateString().' 23:59:59'])->orderBy('id')->get()
            ->filter(fn (IzinAbsensi $z) => ($kelolaAbsensi && ! $z->data_pegawai_id) || $z->berlakuUntuk((int) $pegawai?->id, $unit))
            ->groupBy(fn (IzinAbsensi $z) => $z->tanggal->toDateString());

        $tahun = (int) $request->query('tahun', $bulan->year);

        return view('kalender.index', [
            'bulan' => $bulan,
            'hari' => CarbonPeriod::create($awalGrid, $akhirGrid),
            'libur' => $libur,
            'agenda' => $agenda,
            // Hari & jam kerja mengikuti Atur Jam Kerja di Absensi milik yang login (bawaan yayasan bila belum diatur).
            'jadwal' => $user->dataPegawai?->jadwalKerja,
            'hariKerja' => Kalender::hariKerja($user->dataPegawai),
            'hariKerjaBulan' => Kalender::jumlahHariKerja($bulan, $bulan->copy()->endOfMonth(), $user->dataPegawai),
            'tahun' => $tahun,
            'daftarTahun' => HariLibur::whereYear('tanggal', $tahun)->orderBy('tanggal')->get(),
            'bisaKelola' => $user->can(Izin::KALENDER_MANAGE),
            'dispensasi' => $dispensasi,
            'bisaDispensasi' => $kelolaAbsensi && IzinAbsensi::bisaSampaiJam(),
            'unitOpsi' => $kelolaAbsensi ? DB::table('kepegawaians')->join('data_pegawais', 'data_pegawais.id', '=', 'kepegawaians.data_pegawai_id')
                ->where('data_pegawais.ikut_absensi', true)->whereIn('unit_kerja', Unit::daftar())->distinct()->orderBy('unit_kerja')->pluck('unit_kerja', 'unit_kerja')->all() : [],
            'sinkronTerakhir' => SinkronLibur::terakhir(),
        ]);
    }

    /** Ekspor daftar tanggal merah setahun (?tahun=, bawaan tahun ini). */
    public function export(Request $request): BinaryFileResponse
    {
        $tahun = (int) $request->query('tahun', now()->year);
        $rows = HariLibur::with('pembuat')->whereYear('tanggal', $tahun)->orderBy('tanggal')->get()->map(fn (HariLibur $h) => [
            $h->tanggal->format('d-m-Y'),
            $h->tanggal->translatedFormat('l'),
            $h->nama,
            $h->jenisLabel(),
            $h->dariApi() ? 'Sinkron API' : 'Manual',
            $h->aktif ? 'Libur' : 'Tidak diliburkan',
            $h->keterangan,
            $h->pembuat?->name,
        ]);

        return ExcelExporter::download(ExcelExporter::namaFile("kalender-libur-{$tahun}"), [
            'Tanggal', 'Hari', 'Nama', 'Jenis', 'Sumber', 'Status', 'Keterangan', 'Diatur Oleh',
        ], $rows, "Tanggal Merah {$tahun}");
    }

    /** Tambah tanggal merah manual (satu tanggal atau rentang); tanggal yang sudah ada diambil alih menjadi manual. */
    public function store(Request $request): RedirectResponse
    {
        $v = $request->validate([
            'mulai' => ['required', 'date'],
            'selesai' => ['nullable', 'date', 'after_or_equal:mulai'],
            'nama' => ['required', 'string', 'max:150'],
            'jenis' => ['required', Rule::in(array_keys(HariLibur::JENIS))],
            'keterangan' => ['nullable', 'string', 'max:255'],
        ], ['selesai.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.']);

        $periode = CarbonPeriod::create($v['mulai'], $v['selesai'] ?? $v['mulai']);
        if ($periode->count() > 31) {
            return back()->withInput()->with('error', 'Rentang tanggal merah paling panjang 31 hari.');
        }
        DB::transaction(function () use ($periode, $v) {
            foreach ($periode as $t) {
                HariLibur::updateOrCreate(['tanggal' => $t->toDateString()], [
                    'nama' => $v['nama'], 'jenis' => $v['jenis'], 'keterangan' => $v['keterangan'] ?? null,
                    'sumber' => HariLibur::SUMBER_MANUAL, 'aktif' => true, 'dibuat_oleh' => Auth::id(),
                ]);
            }
        });

        return $this->kembali($periode->getStartDate(), "Tanggal merah \"{$v['nama']}\" ditambahkan ({$periode->count()} hari).");
    }

    /** Dispensasi masuk: pada tanggal itu boleh datang sampai jam tertentu (semua pegawai atau satu bagian). */
    public function dispensasi(Request $request): RedirectResponse
    {
        $v = $request->validate([
            'tanggal' => ['required', 'date'],
            'jam_sampai' => ['required', 'date_format:H:i'],
            'sasaran' => ['required', Rule::in(['semua', 'unit'])],
            'unit_kerja' => ['required_if:sasaran,unit', 'nullable', 'string', 'max:255'],
            'alasan' => ['required', 'string', 'max:255'],
        ], [
            'jam_sampai.required' => 'Isi sampai jam berapa pegawai boleh datang.',
            'unit_kerja.required_if' => 'Pilih bagian.',
            'alasan.required' => 'Isi alasan, mis. "Hujan deras".',
        ]);
        $tanggal = Carbon::parse($v['tanggal'])->startOfDay();
        $unit = $v['sasaran'] === 'unit' ? $v['unit_kerja'] : null;

        // Satu dispensasi per tanggal & sasaran: mengisi lagi berarti mengubahnya.
        $lama = IzinAbsensi::where('jenis', IzinAbsensi::JENIS_TELAT)->whereNotNull('jam_sampai')->whereNull('data_pegawai_id')
            ->whereDate('tanggal', $tanggal)->where(fn ($q) => $unit === null ? $q->whereNull('unit_kerja') : $q->where('unit_kerja', $unit))->first();
        ($lama ?? new IzinAbsensi())->fill([
            'tanggal' => $tanggal, 'jenis' => IzinAbsensi::JENIS_TELAT, 'menit' => null, 'jam_sampai' => $v['jam_sampai'],
            'unit_kerja' => $unit, 'alasan' => $v['alasan'], 'dibuat_oleh' => Auth::id(),
        ])->save();

        return $this->kembali($tanggal, "Dispensasi masuk sampai {$v['jam_sampai']} pada {$tanggal->translatedFormat('d M Y')} untuk "
            . ($unit ? "bagian {$unit}" : 'semua pegawai') . ' disimpan.');
    }

    /** Ubah tanggal merah; libur hasil API yang diubah menjadi manual agar tidak tertimpa sinkron berikutnya. */
    public function update(Request $request, HariLibur $hariLibur): RedirectResponse
    {
        $v = $request->validate([
            'nama' => ['required', 'string', 'max:150'],
            'jenis' => ['required', Rule::in(array_keys(HariLibur::JENIS))],
            'keterangan' => ['nullable', 'string', 'max:255'],
        ]);
        $hariLibur->update($v + ['sumber' => HariLibur::SUMBER_MANUAL]);

        return $this->kembali($hariLibur->tanggal, "Tanggal merah {$hariLibur->tanggal->translatedFormat('d M Y')} diperbarui.");
    }

    /** Aktif/nonaktifkan (mis. yayasan tetap masuk saat cuti bersama). Status ini tidak diubah sinkron API. */
    public function alih(HariLibur $hariLibur): RedirectResponse
    {
        $hariLibur->update(['aktif' => ! $hariLibur->aktif]);

        return $this->kembali($hariLibur->tanggal, "{$hariLibur->nama} ({$hariLibur->tanggal->translatedFormat('d M Y')}) "
            . ($hariLibur->aktif ? 'kembali menjadi tanggal merah.' : 'dinonaktifkan — dihitung hari kerja biasa.'));
    }

    /** Hanya tanggal merah manual yang bisa dihapus; libur API cukup dinonaktifkan (kalau dihapus akan muncul lagi saat sinkron). */
    public function destroy(HariLibur $hariLibur): RedirectResponse
    {
        abort_if($hariLibur->dariApi(), 422, 'Libur hasil sinkron tidak dihapus — nonaktifkan saja.');
        $hariLibur->delete();

        return $this->kembali($hariLibur->tanggal, "Tanggal merah {$hariLibur->nama} dihapus.");
    }

    public function sinkron(): RedirectResponse
    {
        try {
            $h = SinkronLibur::jalankan();
        } catch (Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Sinkron dari {$h['sumber']} (" . implode(', ', $h['tahun']) . "): {$h['tambah']} baru, {$h['ubah']} diperbarui, "
            . "{$h['hapus']} dihapus" . ($h['dilewati'] ? ", {$h['dilewati']} dilewati karena diatur manual" : '') . '.');
    }

    private function kembali(CarbonInterface $tanggal, string $pesan): RedirectResponse
    {
        return redirect()->route('kalender.index', ['bulan' => $tanggal->format('Y-m'), 'tahun' => $tanggal->year])->with('success', $pesan);
    }
}
