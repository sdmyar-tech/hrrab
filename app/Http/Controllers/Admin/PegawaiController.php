<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AlurPegawai;
use App\Models\DataPegawai;
use App\Models\DokumenPegawai;
use App\Models\Jabatan;
use App\Models\Penugasan;
use App\Models\Unit;
use App\Models\UnitOrganisasi;
use App\Models\User;
use App\Support\EksporPegawai;
use App\Support\ExcelExporter;
use App\Support\FilterDaftar;
use App\Support\Izin;
use App\Support\KelompokPegawai;
use App\Support\PegawaiKeluar;
use App\Support\PengajuanWorkflow;
use App\Support\PenugasanService;
use App\Support\PesanGalat;
use App\Support\Urutan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PegawaiController extends Controller
{
    private array $dokumenFields = [
        'upload_ktp',
        'upload_kk',
        'upload_cv',
        'upload_ijazah_terakhir',
        'upload_buku_tabungan',
        'pas_foto',
    ];

    public function index(Request $request): View
    {
        // Pilihan unit hanya yang terlihat oleh pengguna ini (kepala bagian: unit pegawai di bagian yang dipimpin).
        $lingkup = $this->lingkupUnit();
        $unitOrgOptions = $lingkup === null ? UnitOrganisasi::daftar()
            : DB::table('kepegawaians')->whereIn('data_pegawai_id', $this->dasar()->select('data_pegawais.id'))
                ->whereNotNull('unit_organisasi')->distinct()->orderBy('unit_organisasi')->pluck('unit_organisasi')->all();

        $filter = $this->filter($request, $unitOrgOptions);
        $query = $filter->terapkan($this->dasar());
        $saringanDashboard = KelompokPegawai::terapkan($query, $request->query());

        $kepeg = fn (string $kolom) => "(select {$kolom} from kepegawaians where kepegawaians.data_pegawai_id = data_pegawais.id limit 1)";
        $urut = Urutan::terapkan($query, [
            ...Urutan::tanggal('dibuat', 'Ditambahkan', 'data_pegawais.created_at'),
            ...Urutan::abjad('nama', 'Nama', 'data_pegawais.nama_lengkap'),
            ...Urutan::tanggal('masuk', 'Tanggal masuk', $kepeg('tanggal_masuk')),
            ...Urutan::abjad('jabatan', 'Jabatan', $kepeg('jabatan')),
            ...Urutan::abjad('unit', 'Bagian', $kepeg('unit_kerja')),
            ...Urutan::tanggal('diperbarui', 'Diperbarui', 'data_pegawais.updated_at'),
        ]);
        $filter->urut($urut);
        $pegawais = $filter->paginasi($query);

        return view('admin.pegawai.index', compact('pegawais', 'filter', 'saringanDashboard') + $urut);
    }

    /** Bagian yang boleh dilihat di Data Pegawai: kepala bagian = bagian yang dipimpin; selain itu null (semua bagian). */
    private function lingkupUnit(): ?array
    {
        $user = Auth::user();

        return $user instanceof User && $user->isKepalaBagian() ? $user->unitsDipimpin() : null;
    }

    public function export(Request $request): BinaryFileResponse
    {
        $pegawais = $this->filteredQuery($request)->orderBy('id')->get();

        $filename = ExcelExporter::namaFile('data-pegawai');

        $headers = [
            'NIP', 'Nama Lengkap', 'Email', 'NIK', 'Jenis Kelamin', 'Tempat Lahir', 'Tanggal Lahir', 'Agama',
            'Status Pernikahan', 'Pendidikan Terakhir', 'No. HP', 'Alamat Domisili',
            'Jabatan', 'Jabatan Tambahan', 'Bagian', 'Rangkap Tugas', 'Unit', 'Lokasi Kerja',
            'Status Rekrutmen', 'Status Kerja', 'Tanggal Masuk', 'Habis Kontrak',
            'BPJS Ketenagakerjaan', 'BPJS Kesehatan', 'Kontak Darurat',
        ];

        $rows = $pegawais->map(function ($p) {
            $kepegawaian = $p->kepegawaian;
            $kontak = $p->kontakDarurat;

            return [
                $p->nip,
                $p->nama_lengkap,
                $p->email,
                $p->nik,
                $p->jenis_kelamin,
                $p->tempat_lahir,
                optional($p->tanggal_lahir)->format('d-m-Y'),
                $p->agama,
                $p->status_pernikahan,
                $p->pendidikan_terakhir,
                $p->no_hp,
                $p->alamat_domisili ?: $p->alamat_ktp,
                $kepegawaian?->jabatan,
                $kepegawaian?->jabatan_tambahan,
                $kepegawaian?->unit_kerja,
                $p->penugasanAktif->where('is_utama', false)->pluck('unit_kerja')->implode(', '),
                $kepegawaian?->unit_organisasi,
                $kepegawaian?->lokasi_kerja,
                $kepegawaian?->status_rekrutmen,
                $kepegawaian?->status_kerja,
                optional($kepegawaian?->tanggal_masuk)->format('d-m-Y'),
                optional($kepegawaian?->tanggal_habis_kontrak)->format('d-m-Y'),
                $p->bpjs?->no_bpjs_ketenagakerjaan,
                $p->bpjs?->no_bpjs_kesehatan,
                $kontak ? trim("{$kontak->nama_kerabat} ({$kontak->hubungan_kerabat}) {$kontak->no_hp_kerabat}") : null,
            ];
        });

        return ExcelExporter::download($filename, $headers, $rows, 'Data Pegawai');
    }

    /** Ekspor lengkap satu pegawai: biodata, kepegawaian, riwayat penugasan, cuti, lembur (satu sheet per bagian). */
    public function exportDetail(string $id): BinaryFileResponse
    {
        $p = DataPegawai::with(['kepegawaian', 'kontakDarurat', 'bpjs', 'penugasans.dibuatOleh', 'pengajuanCutis', 'pengajuanLemburs'])->findOrFail($id);
        $this->authorizeDivisi($p);

        return ExcelExporter::downloadMultiSheet(ExcelExporter::namaFile('pegawai-' . str($p->nama_lengkap)->slug()), EksporPegawai::lembar($p));
    }

    /**
     * Definisi filter halaman ini (dipakai daftar & ekspor). Nama parameter lama dipertahankan (unit_kerja, unit_organisasi,
     * status_rekrutmen) karena dipakai tautan dashboard. $opsiUnit: pilihan unit (daftar memberi yang sudah disempitkan menurut lingkup).
     */
    private function filter(Request $request, ?array $opsiUnit = null): FilterDaftar
    {
        $opsiUnit ??= UnitOrganisasi::daftar();
        $filter = FilterDaftar::untuk($request)
            ->cari(['nama_lengkap', 'nip', 'email', 'kepegawaian.jabatan'], 'Cari pegawai, contoh: Siti atau 115010920001', 'Cari pegawai menurut nama, NIP, email, atau jabatan');

        // Satu bagian saja (mis. kepala satu bagian) tidak perlu disaring. Bertugas di bagian itu atau bagian kepegawaiannya.
        if (count(FilterDaftar::daftarBagian()) > 1) {
            $filter->bagian(fn ($q, $v) => $q->where(fn ($w) => $w->whereHas('penugasanAktif', fn ($p) => $p->where('unit_kerja', $v))
                ->orWhereHas('kepegawaian', fn ($k) => $k->where('unit_kerja', $v))), 'Bagian', 'unit_kerja');
        }

        $filter->pilihan('status_rekrutmen', 'Status', ['Aktif' => 'Aktif', 'Tidak Aktif' => 'Tidak aktif'],
            fn ($q, $v) => $q->whereHas('kepegawaian', fn ($k) => $k->where('status_rekrutmen', $v)));

        if ($opsiUnit) {
            $filter->pilihan('unit_organisasi', 'Unit', ['-' => 'Belum ada unit'] + array_combine($opsiUnit, $opsiUnit),
                fn ($q, $v) => $q->whereHas('kepegawaian', fn ($k) => $v === '-' ? $k->whereNull('unit_organisasi') : $k->where('unit_organisasi', $v)));
        }

        return $filter
            // Tanggal masuk & habis kontrak ada di tabel kepegawaian (pegawai tanpa tanggal kontrak/tetap tidak ikut rentang kontrak).
            ->rentangRelasi('kepegawaian', 'tanggal_masuk', 'Tgl masuk')
            ->rentangRelasi('kepegawaian', 'tanggal_habis_kontrak', 'Habis kontrak', 'kontrak')
            // Filter dari grafik dashboard ikut terkirim saat mencari, tetapi dibuang saat Reset.
            ->pertahankan(array_keys(KelompokPegawai::LABEL), false);
    }

    /** Query dasar: pegawai dalam lingkup pengguna, belum disaring. */
    private function dasar()
    {
        $query = DataPegawai::with(['kepegawaian', 'kontakDarurat', 'bpjs', 'dokumen', 'penugasanAktif']);

        /** @var User|null $user */
        $user = Auth::user();

        if ($user?->isKepalaBagian()) {
            // Anggota bagian = bertugas di bagian yang dipimpin (penugasan aktif, termasuk rangkap) ATAU bagian di data
            // kepegawaiannya (penempatan yang belum tercatat sebagai penugasan tetap terlihat oleh kepalanya).
            $units = $user->unitsDipimpinUntukQuery();
            $query->where(fn ($w) => $w->whereHas('penugasanAktif', fn ($q) => $q->whereIn('unit_kerja', $units))
                ->orWhereHas('kepegawaian', fn ($q) => $q->whereIn('unit_kerja', $units)));
        }

        return $query;
    }

    private function filteredQuery(Request $request, ?array &$saringan = null, ?array $opsiUnit = null)
    {
        $query = $this->filter($request, $opsiUnit)->terapkan($this->dasar());

        // Filter dari grafik dashboard (status kerja, jenis kelamin, masa kerja, usia, pendidikan, area, bulan masuk/keluar, kontrak).
        $saringan = KelompokPegawai::terapkan($query, $request->query());

        return $query;
    }

    public function create(): View
    {
        $this->authorizeManage(Izin::PEGAWAI_CREATE);

        return view('admin.pegawai.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManage(Izin::PEGAWAI_CREATE);

        $validated = $this->validateRequest($request);

        try {
            $pegawai = DB::transaction(function () use ($request, $validated) {
                $pegawai = DataPegawai::create($validated['biodata']);

                $pegawai->kepegawaian()->create($validated['kepegawaian']);
                PenugasanService::buatUtama($pegawai, $validated['kepegawaian']['unit_kerja'], $validated['kepegawaian']['jabatan'],
                    $validated['kepegawaian']['tanggal_masuk'] ?? null, oleh: Auth::user());
                $pegawai->kontakDarurat()->create($validated['kontak_darurat']);

                $pegawai->bpjs()->create($validated['bpjs']);

                $dokumenPaths = $this->handleFileUploads($request, $pegawai);
                $pegawai->dokumen()->create($dokumenPaths);

                return $pegawai;
            });
        } catch (\Throwable $e) {
            return redirect()->back()->withInput()->with('error', PesanGalat::untukPengguna($e, 'Gagal menyimpan data pegawai.'));
        }

        return redirect()->route('admin.pegawai.show', $pegawai->id)->with('success', 'Data pegawai berhasil ditambahkan.');
    }

    /** Pertahanan lapis kedua (rute sudah dijaga can:pegawai.*). */
    private function authorizeManage(string $izin): void
    {
        abort_unless(Auth::user()?->can($izin), 403, 'Anda tidak memiliki izin ' . Izin::nama($izin) . '.');
    }

    private function authorizeDivisi(DataPegawai $pegawai): void
    {
        /** @var User|null $user */
        $user = Auth::user();

        if (! $user || ! $user->isKepalaBagian()) {
            return;
        }

        $unitsPegawai = $pegawai->penugasanAktif->pluck('unit_kerja')->push($pegawai->kepegawaian?->unit_kerja)->filter()->all();
        if (! array_intersect($unitsPegawai, $user->unitsDipimpin())) {
            abort(403, 'Anda hanya bisa melihat data pegawai divisi Anda sendiri.');
        }
    }

    public function show(string $id): View
    {
        $pegawai = DataPegawai::with(['kepegawaian', 'kontakDarurat', 'bpjs', 'dokumen', 'penugasanAktif', 'penugasans.dibuatOleh'])
            ->findOrFail($id);

        $this->authorizeDivisi($pegawai);

        return view('admin.pegawai.show', [
            'pegawai' => $pegawai,
            ...$this->alurApproval($pegawai),
            // Tombol & dialog "Proses Keluar": hanya pegawai aktif, untuk pengelola data pegawai.
            'dampakKeluar' => $pegawai->kepegawaian?->status_rekrutmen === 'Aktif' && Auth::user()->can(Izin::PEGAWAI_UPDATE)
                ? PegawaiKeluar::dampak($pegawai) : null,
        ]);
    }

    /**
     * @return array{akun: ?User, alurApproval: list<array{jenis: string, unit: ?string, tahap: array}>, unitsDisetujui: list<string>}
     */
    private function alurApproval(DataPegawai $pegawai): array
    {
        $akun = User::where('data_pegawai_id', $pegawai->id)
            ->orderByRaw('role = ? asc', [User::ROLE_ADMIN])
            ->first();

        if (! $akun) {
            return ['akun' => null, 'semuaAkun' => collect(), 'alurApproval' => [], 'unitsDisetujui' => [], 'alurKhusus' => null, 'bolehAturAkun' => false, 'pilihanAlur' => null];
        }

        $akun->setRelation('dataPegawai', $pegawai);
        $alur = [];

        if ($akun->hasAbility(User::ABILITY_AJUKAN_CUTI)) {
            $alur[] = ['jenis' => 'Cuti', 'unit' => $akun->unitKerja(), 'tahap' => PengajuanWorkflow::rute($akun, $akun->unitKerja())];
        }
        if ($akun->hasAbility(User::ABILITY_AJUKAN_LEMBUR)) {
            foreach ($akun->unitsLembur() as $unit) {
                $alur[] = ['jenis' => 'Lembur', 'unit' => $unit, 'tahap' => PengajuanWorkflow::rute($akun, $unit, lembur: true)];
            }
        }

        $semuaAkun = User::where('data_pegawai_id', $pegawai->id)->orderBy('id')->get()->each->setRelation('dataPegawai', $pegawai);
        $unitsDisetujui = $semuaAkun
            ->filter(fn (User $u) => $u->hasAbility(Izin::PENGAJUAN_APPROVE))
            ->flatMap(fn (User $u) => $u->unitsDipimpin())
            ->unique()->values()->all();

        // Pengaturan alur khusus & wajib ganti password (Kepala SDM/Admin).
        $bolehAtur = Auth::user()->can(Izin::PEGAWAI_ALUR);

        return [
            'akun' => $akun,
            'semuaAkun' => $semuaAkun,
            'alurApproval' => $alur,
            'unitsDisetujui' => $unitsDisetujui,
            'alurKhusus' => AlurPegawai::with(['atasan', 'gm', 'pengubah'])->where('data_pegawai_id', $pegawai->id)->first(),
            'bolehAturAkun' => $bolehAtur,
            'pilihanAlur' => $bolehAtur ? AlurPegawaiController::pilihan($pegawai) : null,
        ];
    }

    public function edit(string $id): View
    {
        $this->authorizeManage(Izin::PEGAWAI_UPDATE);

        $pegawai = DataPegawai::with(['kepegawaian', 'kontakDarurat', 'bpjs', 'dokumen'])
            ->findOrFail($id);

        return view('admin.pegawai.edit', compact('pegawai'));
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->authorizeManage(Izin::PEGAWAI_UPDATE);

        $pegawai = DataPegawai::with(['dokumen', 'bpjs', 'kepegawaian'])->findOrFail($id);
        $validated = $this->validateRequest($request, $pegawai->id);

        // Aktif ⇄ Tidak Aktif lewat form ini memakai proses keluar yang sama (akun jadi pelamar / dikembalikan).
        $statusLama = $pegawai->kepegawaian?->status_rekrutmen;
        $statusBaru = $validated['kepegawaian']['status_rekrutmen'] ?? $statusLama;
        $keluar = $statusLama === 'Aktif' && $statusBaru === 'Tidak Aktif';
        $batalKeluar = $statusLama === 'Tidak Aktif' && $statusBaru === 'Aktif' && $pegawai->kepegawaian?->keluar_snapshot;
        $tanggalKeluar = $validated['kepegawaian']['tanggal_keluar'] ?? null;
        if ($keluar || $batalKeluar) {
            unset($validated['kepegawaian']['status_rekrutmen'], $validated['kepegawaian']['tanggal_keluar']);
        }

        // Bagian utama diatur di sini juga (satu tempat dengan Penugasan): penempatan pertama langsung jadi penugasan utama;
        // pindah bagian setelahnya otomatis dicatat sebagai Mutasi berlaku hari ini. Mode Admin boleh koreksi tanpa riwayat.
        $penempatanPertama = ! PenugasanService::punyaPenempatanUtama($pegawai);
        if ($penempatanPertama && ! Auth::user()->can(Izin::OVERRIDE) && empty($validated['kepegawaian']['unit_kerja']) && ! $pegawai->kepegawaian?->unit_kerja) {
            throw ValidationException::withMessages(['unit_kerja' => 'Pilih bagian penempatan pegawai ini.']);
        }
        $bisaPindah = $penempatanPertama || Auth::user()->can(Izin::OVERRIDE) || Auth::user()->can(Izin::PENUGASAN_MANAGE);
        $unitBaru = $bisaPindah ? ($validated['kepegawaian']['unit_kerja'] ?? null) : null;
        unset($validated['kepegawaian']['unit_kerja']);
        $utama = $pegawai->penugasans()->aktif()->where('is_utama', true)->first();
        // Mutasi butuh penempatan lama yang mulai sebelum hari ini; selain itu (atau koreksi Admin) bagian diganti langsung.
        $mutasi = $unitBaru && $utama && $utama->unit_kerja !== $unitBaru && $utama->tanggal_mulai->lt(today())
            && ! (Auth::user()->can(Izin::OVERRIDE) && $request->boolean('koreksi_bagian'));
        $peringatan = [];

        try {
            DB::transaction(function () use ($request, $validated, $pegawai, $unitBaru, $penempatanPertama, $mutasi, $utama, &$peringatan) {
                $pegawai->update($validated['biodata']);

                // Penempatan yang sedang berjalan ikut diperbarui (jabatan, lokasi; bagian bila diganti langsung).
                if (! $mutasi) {
                    $pegawai->penugasans()->aktif()->where('is_utama', true)->update(array_filter([
                        'jabatan' => $validated['kepegawaian']['jabatan'],
                        'unit_kerja' => $penempatanPertama ? null : $unitBaru,
                        // Lokasi penugasan disamakan agar sinkron mutasi tidak menimpa lokasi yang diubah di sini.
                        'lokasi_kerja' => $validated['kepegawaian']['lokasi_kerja'] ?? null,
                    ]));
                }
                if ($unitBaru) {
                    $validated['kepegawaian']['unit_kerja'] = $unitBaru;
                }

                $pegawai->kepegawaian()->updateOrCreate(
                    ['data_pegawai_id' => $pegawai->id],
                    $validated['kepegawaian']
                );
                // Belum punya penempatan utama: bagian & jabatan di data kepegawaian langsung menjadi penugasan utama.
                PenugasanService::pastikanPenempatanUtama($pegawai, Auth::user());
                if ($mutasi) {
                    $peringatan = PenugasanService::mutasi($pegawai, [
                        'unit_kerja' => $unitBaru,
                        'jabatan' => $validated['kepegawaian']['jabatan'],
                        'lokasi_kerja' => $validated['kepegawaian']['lokasi_kerja'] ?? null,
                        'peran' => Penugasan::PERAN_ANGGOTA,
                        'tanggal_efektif' => today()->toDateString(),
                        'keterangan' => "Pindah dari {$utama->unit_kerja} lewat Ubah Data Pegawai.",
                    ], Auth::user());
                } elseif ($unitBaru) {
                    $peringatan = PenugasanService::sinkron($pegawai);
                }

                $pegawai->kontakDarurat()->updateOrCreate(
                    ['data_pegawai_id' => $pegawai->id],
                    $validated['kontak_darurat']
                );

                $pegawai->bpjs()->updateOrCreate(
                    ['data_pegawai_id' => $pegawai->id],
                    $validated['bpjs']
                );

                $dokumenPaths = $this->handleFileUploads($request, $pegawai, $pegawai->dokumen);
                if (! empty($dokumenPaths)) {
                    $pegawai->dokumen()->updateOrCreate(
                        ['data_pegawai_id' => $pegawai->id],
                        $dokumenPaths
                    );
                }
            });
        } catch (ValidationException $e) {
            throw $e; // mis. mutasi ditolak (masih ada mutasi terjadwal): tampil di isian, bukan galat umum
        } catch (\Throwable $e) {
            return redirect()->back()->withInput()->with('error', PesanGalat::untukPengguna($e, 'Gagal memperbarui data pegawai.'));
        }

        if ($keluar || $batalKeluar) {
            $pegawai->unsetRelation('kepegawaian');
            $hasil = $keluar
                ? PegawaiKeluar::proses($pegawai, $tanggalKeluar ?? now()->toDateString(), 'lainnya', 'Dinonaktifkan lewat Edit Data Pegawai.', Auth::user())
                : PegawaiKeluar::batalkan($pegawai);

            return redirect()->route('admin.pegawai.show', $pegawai->id)
                ->with('success', 'Data pegawai berhasil diperbarui' . ($keluar ? ' dan diproses keluar.' : '; proses keluar dibatalkan.'))
                ->with('peringatan_keluar', $hasil);
        }

        return redirect()->route('admin.pegawai.show', ['pegawai' => $pegawai->id] + ($peringatan || $mutasi ? ['tab' => 'penugasan'] : []))
            ->with('success', $mutasi ? "Data pegawai diperbarui; pindah ke bagian {$unitBaru} dicatat sebagai mutasi mulai hari ini." : 'Data pegawai berhasil diperbarui.')
            ->with('peringatan_penugasan', $peringatan);
    }

    public function destroy(string $id): RedirectResponse
    {
        $this->authorizeManage(Izin::PEGAWAI_DELETE);

        $pegawai = DataPegawai::with(['dokumen', 'bpjs'])->findOrFail($id);

        try {
            DB::transaction(function () use ($pegawai) {
                if ($pegawai->dokumen) {
                    foreach ($this->dokumenFields as $field) {
                        if ($pegawai->dokumen->{$field}) {
                            Storage::disk('public')->delete($pegawai->dokumen->{$field});
                        }
                    }
                }

                $pegawai->delete();
            });
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', PesanGalat::untukPengguna($e, 'Gagal menghapus data pegawai.'));
        }

        return redirect()->route('admin.pegawai.index')->with('success', 'Data pegawai berhasil dihapus.');
    }

    private function validateRequest(Request $request, ?int $ignoreId = null): array
    {
        $aturan = [
            'email' => [
                'required', 'email', 'max:255',
                Rule::unique('data_pegawais', 'email')->ignore($ignoreId),
            ],
            'nip' => [
                'nullable', 'string', 'max:50',
                Rule::unique('data_pegawais', 'nip')->ignore($ignoreId),
            ],
            'nama_lengkap' => ['required', 'string', 'max:255'],
            'nik' => [
                'required', 'string', 'size:16',
                Rule::unique('data_pegawais', 'nik')->ignore($ignoreId),
            ],
            'npwp' => ['nullable', 'string', 'max:25'],
            'no_kk' => ['required', 'string', 'max:20'],
            'no_hp' => ['required', 'string', 'max:20'],
            'tempat_lahir' => ['required', 'string', 'max:255'],
            'tanggal_lahir' => ['required', 'date', 'before:today'],
            'jenis_kelamin' => ['required', Rule::in(['Laki-laki', 'Perempuan'])],
            'agama' => ['required', 'string', 'max:50'],
            'golongan_darah' => ['nullable', Rule::in(DataPegawai::GOLONGAN_DARAH)],
            'status_pernikahan' => ['required', Rule::in(['Belum Menikah', 'Menikah', 'Cerai Hidup', 'Cerai Mati'])],
            'jumlah_tanggungan' => ['nullable', 'integer', 'min:0', 'max:20'],
            'nama_ibu_kandung' => ['required', 'string', 'max:255'],
            'pendidikan_terakhir' => ['required', 'string', 'max:100'],
            'alamat_ktp' => ['required', 'string'],
            'alamat_domisili' => ['nullable', 'string'],
            'jabatan' => ['required', 'string', Rule::in(Jabatan::daftar())],
            'jabatan_tambahan' => ['nullable', 'string', Rule::in(Jabatan::daftar())],
            'unit_kerja' => [$ignoreId ? 'nullable' : 'required', 'string', Rule::in(config('kepegawaian.unit_kerja'))],
            'lokasi_kerja' => ['required', 'string', Rule::in(config('kepegawaian.lokasi_kerja'))],
            'unit_organisasi' => ['nullable', 'string', Rule::in(UnitOrganisasi::daftar())],
            'tanggal_masuk' => ['required', 'date'],
            'status_rekrutmen' => ['required', 'string', 'max:100'],
            'status_kerja' => ['required', Rule::in(['Tetap', 'Kontrak', 'Magang', 'Harian Lepas', 'Probation'])],
            'tanggal_habis_kontrak' => ['nullable', 'date', 'after_or_equal:tanggal_masuk'],
            'tanggal_keluar' => ['nullable', 'date', 'after_or_equal:tanggal_masuk', 'before_or_equal:today'],
            'no_hp_kerabat' => ['required', 'string', 'max:20'],
            'nama_kerabat' => ['required', 'string', 'max:255'],
            'hubungan_kerabat' => ['required', 'string', 'max:100'],
            'no_bpjs_ketenagakerjaan' => ['nullable', 'string', 'max:30'],
            'no_bpjs_kesehatan' => ['nullable', 'string', 'max:30'],
            'faskes_tingkat_1' => ['nullable', 'string', 'max:255'],
            'upload_ktp' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:2048'],
            'upload_kk' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:2048'],
            'upload_cv' => ['nullable', 'file', 'mimes:pdf', 'max:2048'],
            'upload_ijazah_terakhir' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:2048'],
            'upload_buku_tabungan' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:2048'],
            'pas_foto' => ['nullable', 'file', 'mimes:jpg,jpeg,png', 'max:2048'],
        ];

        // Admin boleh menyimpan data yang belum lengkap (mis. data lama): hanya kolom yang wajib di database tetap wajib.
        if (Auth::user()?->can(Izin::OVERRIDE)) {
            // status_rekrutmen & status_kerja NOT NULL di database (pilihan form selalu terisi).
            $tetapWajib = ['nama_lengkap', 'jabatan', 'status_rekrutmen', 'status_kerja', ...($ignoreId ? [] : ['unit_kerja'])];
            foreach ($aturan as $kolom => $r) {
                if (! in_array($kolom, $tetapWajib, true)) {
                    $aturan[$kolom] = array_map(fn ($x) => $x === 'required' ? 'nullable' : $x, $r);
                }
            }
            $aturan['tanggal_lahir'] = ['nullable', 'date'];
        }

        $validated = $request->validate($aturan, [
            'nik.size' => 'NIK harus terdiri dari 16 digit.',
            'tanggal_lahir.before' => 'Tanggal lahir tidak boleh lebih dari hari ini.',
            'tanggal_habis_kontrak.after_or_equal' => 'Tanggal habis kontrak tidak boleh sebelum tanggal masuk.',
            'tanggal_keluar.after_or_equal' => 'Tanggal keluar tidak boleh sebelum tanggal masuk.',
            'tanggal_keluar.before_or_equal' => 'Tanggal keluar tidak boleh di masa depan.',
        ]);

        // Lokasi kerja harus lokasi yang ditautkan ke jabatan di bagiannya (Master Jabatan → Atur lokasi). Dicek bila
        // lokasi/jabatan/bagian berubah, agar data lama yang belum sesuai tetap bisa disimpan. Mode Admin bebas.
        $lama = $ignoreId ? DataPegawai::find($ignoreId)?->kepegawaian : null;
        $unit = ($validated['unit_kerja'] ?? null) ?: $lama?->unit_kerja;
        $bebas = (bool) Auth::user()?->can(Izin::OVERRIDE);
        // Jabatan (utama & tambahan) harus jabatan bagiannya (Master Jabatan), dicek bila jabatan/bagian berubah.
        foreach (['jabatan' => 'Jabatan utama', 'jabatan_tambahan' => 'Jabatan tambahan'] as $kolom => $label) {
            $nilai = $validated[$kolom] ?? null;
            if (! $bebas && (! $lama || $nilai !== $lama->{$kolom} || $unit !== $lama->unit_kerja) && ! Jabatan::jabatanSah($unit, $nilai)) {
                throw ValidationException::withMessages([$kolom => "{$label} harus jabatan di bagian {$unit}: " . implode(', ', Jabatan::perUnit()[$unit] ?? []) . '.']);
            }
        }
        $berubah = ! $lama || ($validated['lokasi_kerja'] ?? null) !== $lama->lokasi_kerja
            || ($validated['jabatan'] ?? null) !== $lama->jabatan || $unit !== $lama->unit_kerja;
        if ($berubah && ! $bebas && ! Jabatan::lokasiSah($unit, $validated['jabatan'] ?? null, $validated['lokasi_kerja'] ?? null)) {
            throw ValidationException::withMessages(['lokasi_kerja' => 'Lokasi kerja untuk ' . $validated['jabatan'] . ' di bagian ' . $unit . ': '
                . implode(', ', Jabatan::lokasiUntuk($unit, $validated['jabatan'])) . '.']);
        }

        // Unit (Master Unit) mengikuti bagian bila bagiannya sudah dimasukkan ke sebuah unit.
        if ($unitOrg = Unit::unitOrganisasiDari($unit)) {
            $validated['unit_organisasi'] = $unitOrg;
        }

        return [
            'biodata' => collect($validated)->only([
                'email', 'nip', 'nama_lengkap', 'nik', 'npwp', 'no_kk', 'no_hp',
                'tempat_lahir', 'tanggal_lahir', 'jenis_kelamin', 'agama',
                'golongan_darah', 'status_pernikahan', 'jumlah_tanggungan',
                'nama_ibu_kandung', 'pendidikan_terakhir', 'alamat_ktp', 'alamat_domisili',
            ])->toArray(),
            'kepegawaian' => collect($validated)->only([
                'jabatan', 'jabatan_tambahan', 'unit_kerja', 'unit_organisasi', 'lokasi_kerja',
                'tanggal_masuk', 'status_rekrutmen', 'status_kerja',
                'tanggal_habis_kontrak', 'tanggal_keluar',
            ])->toArray(),
            'kontak_darurat' => collect($validated)->only([
                'no_hp_kerabat', 'nama_kerabat', 'hubungan_kerabat',
            ])->toArray(),
            'bpjs' => collect($validated)->only([
                'no_bpjs_ketenagakerjaan', 'no_bpjs_kesehatan', 'faskes_tingkat_1',
            ])->toArray(),
        ];
    }

    private function handleFileUploads(Request $request, DataPegawai $pegawai, ?DokumenPegawai $existing = null): array
    {
        $paths = [];

        foreach ($this->dokumenFields as $field) {
            if ($request->hasFile($field)) {
                if ($existing && $existing->{$field}) {
                    Storage::disk('public')->delete($existing->{$field});
                }

                $paths[$field] = $request->file($field)->store($pegawai->folderDokumen(), 'public');
            }
        }

        return $paths;
    }
}
