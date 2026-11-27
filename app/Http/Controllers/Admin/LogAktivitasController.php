<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LogAktivitas;
use App\Models\User;
use App\Support\ArsipLog;
use App\Support\ExcelExporter;
use App\Support\FilterDaftar;
use App\Support\Urutan;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class LogAktivitasController extends Controller
{
    public function index(Request $request): View
    {
        $hariIni = LogAktivitas::whereDate('created_at', now()->toDateString());
        $filter = $this->filter($request);
        $query = $filter->terapkan(LogAktivitas::query());
        $urut = Urutan::terapkan($query, [
            ...Urutan::tanggal('waktu', 'Waktu', 'log_aktivitas.created_at'),
            ...Urutan::abjad('pengguna', 'Pengguna', 'log_aktivitas.nama_pengguna'),
            ...Urutan::abjad('modul', 'Modul', 'log_aktivitas.modul'),
        ]);
        $filter->urut($urut);

        return view('admin.log.index', [
            ...$urut,
            'logs' => $filter->paginasi($query),
            'filter' => $filter,
            'retensi' => ArsipLog::retensi(),
            'arsip' => ArsipLog::daftarArsip(),
            'ringkas' => [
                'hari_ini' => (clone $hariIni)->count(),
                'pengguna_hari_ini' => (clone $hariIni)->distinct('user_id')->count('user_id'),
                'gagal_hari_ini' => (clone $hariIni)->where('status', 'gagal')->count(),
                'login_hari_ini' => (clone $hariIni)->where('aksi', 'login')->where('status', 'berhasil')->count(),
            ],
        ]);
    }

    public function unduhArsip(string $nama): BinaryFileResponse
    {
        $path = ArsipLog::pathArsip($nama);
        abort_unless($path, 404);

        return response()->download($path, $nama);
    }

    public function export(Request $request): BinaryFileResponse
    {
        $rows = $this->filteredQuery($request)->orderBy('id')->limit(20000)->get()->map(fn (LogAktivitas $l) => [
            $l->created_at->format('d-m-Y H:i:s'),
            $l->nama_pengguna,
            User::roleLabelFor($l->role),
            $l->aksiInfo()[0],
            $l->modul,
            $l->deskripsi,
            $l->status === 'gagal' ? 'Gagal' : 'Berhasil',
            collect($l->perubahan ?? [])->map(fn ($p) => "{$p['model']}: " . collect($p['kolom'] ?? [])
                ->map(fn ($v, $k) => "{$k} " . json_encode($v[0], JSON_UNESCAPED_UNICODE) . ' → ' . json_encode($v[1], JSON_UNESCAPED_UNICODE))->implode('; '))->implode(' | '),
            $l->ip,
        ]);

        return ExcelExporter::download(ExcelExporter::namaFile('log-aktivitas'), [
            'Waktu', 'Pengguna', 'Role', 'Aksi', 'Modul', 'Deskripsi', 'Status', 'Perubahan', 'IP',
        ], $rows, 'Log Aktivitas');
    }

    /** Definisi filter halaman ini (dipakai daftar & ekspor). */
    private function filter(Request $request): FilterDaftar
    {
        $aksi = [];
        foreach (LogAktivitas::AKSI as $kunci => [$label]) {
            if ($kunci !== 'lainnya') {
                $aksi[$kunci] = $label;
            }
        }
        $role = [];
        foreach (array_diff([...User::INTERNAL_ROLES, User::ROLE_PELAMAR], [User::ROLE_ADMIN]) as $r) {
            $role[$r] = User::roleLabelFor($r);
        }
        $modul = LogAktivitas::query()->distinct()->orderBy('modul')->pluck('modul')->mapWithKeys(fn ($m) => [$m => $m])->all();

        return FilterDaftar::untuk($request)
            ->cari(['nama_pengguna', 'deskripsi'], 'Cari aktivitas, contoh: Siti atau cuti', 'Cari log menurut nama pengguna atau deskripsi aktivitas')
            ->pilihan('status', 'Status', ['berhasil' => 'Berhasil', 'gagal' => 'Gagal'])
            ->pilihan('aksi', 'Aksi', $aksi)
            ->pilihan('modul', 'Modul', $modul)
            ->pilihan('role', 'Role', $role)
            ->rentangTanggal('created_at', 'Tanggal')
            ->bawaan(30);
    }

    private function filteredQuery(Request $request)
    {
        return $this->filter($request)->terapkan(LogAktivitas::query());
    }
}
