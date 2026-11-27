<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DataPegawai;
use App\Models\Penugasan;
use App\Models\Role;
use App\Models\UnitOrganisasi;
use App\Models\User;
use App\Support\ExcelExporter;
use App\Support\FilterDaftar;
use App\Support\PenugasanService;
use App\Support\Urutan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class UserController extends Controller
{
    /** @return list<string> role bawaan yang bisa dipilih: yang masih aktif di Master Role + Pelamar */
    private function roles(): array
    {
        return [...Role::bawaanAktif(), User::ROLE_PELAMAR];
    }

    public function index(Request $request): View
    {
        $filter = $this->filter($request);
        $query = $filter->terapkan($this->dasar());
        $urut = Urutan::terapkan($query, [
            ...Urutan::tanggal('dibuat', 'Dibuat', 'users.created_at'),
            ...Urutan::abjad('nama', 'Nama', 'users.name'),
            ...Urutan::abjad('email', 'Email', 'users.email'),
            ...Urutan::tanggal('diperbarui', 'Diperbarui', 'users.updated_at'),
        ]);
        $filter->urut($urut);

        return view('admin.users.index', [
            'users' => $filter->paginasi($query),
            'filter' => $filter,
            // Kartu angka di atas daftar (baca-saja).
            'ringkas' => [
                'semua' => User::count(),
                'internal' => User::whereIn('role', User::INTERNAL_ROLES)->count(),
                'pelamar' => User::where('role', User::ROLE_PELAMAR)->count(),
                'wajibGanti' => User::where('wajib_ganti_password', true)->count(),
            ],
            ...$urut,
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        $rows = $this->filteredQuery($request)->orderBy('id')->get()->map(fn (User $u) => [
            optional($u->created_at)->format('d-m-Y'),
            $u->name,
            $u->email,
            $u->roleLabel(),
            $u->nip,
            $u->isGm() ? ($u->divisi ? implode(', ', $u->divisi) : 'Semua divisi') : null,
            implode(', ', $u->unitsDipimpin()),
            $u->dataPegawai ? 'Pegawai: ' . $u->dataPegawai->nama_lengkap : ($u->dataPelamar ? 'Pelamar: ' . $u->dataPelamar->nama_lengkap : null),
            $u->google_id ? 'Ya' : 'Tidak',
        ]);

        return ExcelExporter::download(ExcelExporter::namaFile('akun-pengguna'), [
            'Dibuat', 'Nama', 'Email', 'Role', 'NIP', 'Bidang GM', 'Kepala Bagian', 'Terhubung Dengan', 'Login Google',
        ], $rows, 'Akun Pengguna');
    }

    /** Definisi filter halaman ini (dipakai daftar & ekspor). */
    private function filter(Request $request): FilterDaftar
    {
        // "kustom:<id>" = role kustom; role bawaan = akun yang tidak memakai role kustom.
        $opsiRole = [];
        foreach ($this->roles() as $r) {
            $opsiRole[$r] = User::roleLabelFor($r);
        }
        foreach (Role::kustom() as $rk) {
            $opsiRole['kustom:' . $rk->id] = $rk->nama;
        }
        $opsiUnit = UnitOrganisasi::daftar();

        $filter = FilterDaftar::untuk($request)
            ->cari(['name', 'email', 'nip'], 'Cari akun, contoh: Siti atau siti@gmail.com', 'Cari akun menurut nama, email, atau NIP')
            ->pilihan('role', 'Role', $opsiRole, fn ($q, $v) => str_starts_with($v, 'kustom:')
                ? $q->where('role_id', (int) substr($v, 7))
                : $q->where('role', $v)->whereNull('role_id'))
            // Bagian: bagian kepegawaian, penugasan aktif (termasuk rangkap), atau bagian yang dipimpin GM tanpa data pegawai.
            ->bagian(fn ($q, $v) => $q->where(fn ($w) => $w
                ->whereHas('dataPegawai.kepegawaian', fn ($k) => $k->where('unit_kerja', $v))
                ->orWhereHas('dataPegawai.penugasanAktif', fn ($k) => $k->where('unit_kerja', $v))
                ->orWhereJsonContains('kepala_unit_gm', $v)));
        if ($opsiUnit) {
            $filter->pilihan('unit', 'Unit', array_combine($opsiUnit, $opsiUnit), fn ($q, $v) => $q->whereHas('dataPegawai.kepegawaian', fn ($k) => $k->where('unit_organisasi', $v)));
        }

        return $filter->rentangTanggal('users.created_at', 'Dibuat');
    }

    /** Query dasar: semua akun, belum disaring. */
    private function dasar()
    {
        return User::with(['dataPegawai.penugasanAktif', 'dataPegawai.kepegawaian', 'dataPelamar']);
    }

    private function filteredQuery(Request $request)
    {
        return $this->filter($request)->terapkan($this->dasar());
    }

    public function create(): View
    {
        return view('admin.users.create', $this->formOptions());
    }

    public function store(Request $request): RedirectResponse
    {
        $roleId = $this->uraiRole($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
            'role' => ['required', Rule::in($this->roles())],
            'divisi' => ['nullable', 'array'],
            'divisi.*' => ['string', Rule::in(config('kepegawaian.unit_kerja'))],
            'kepala_unit' => ['nullable', 'array'],
            'kepala_unit.*' => ['string', Rule::in(config('kepegawaian.unit_kerja'))],
            'nip' => ['nullable', 'string', 'max:50'],
            'wajib_ganti_password' => ['nullable', 'boolean'],
            'data_pegawai_id' => ['nullable', 'integer', 'exists:data_pegawais,id'],
        ]);

        unset($validated['password_confirmation']);
        $validated['wajib_ganti_password'] = $request->boolean('wajib_ganti_password');
        $validated['role_id'] = $roleId;
        $validated = $this->normalizeDivisi($validated);
        $this->cekBentrok($validated, null);
        [$validated, $kepalaUnit] = $this->pisahkanKepalaUnit($validated);

        DB::transaction(fn () => $this->simpanKepalaUnit(User::create($validated), $kepalaUnit));

        return redirect()->route('admin.users.index')->with('success', 'Akun user berhasil ditambahkan.');
    }

    public function edit(User $user): View
    {
        return view('admin.users.edit', ['user' => $user, ...$this->formOptions($user)]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        // Pilihan "Lepaskan tautan": akun (mis. GM) tidak lagi terhubung ke Data Pegawai.
        $lepasTautan = $request->input('data_pegawai_id') === 'lepas';
        if ($lepasTautan) {
            $request->merge(['data_pegawai_id' => null]);
        }
        $roleId = $this->uraiRole($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', 'min:6', 'confirmed'],
            // Role akun saat ini tetap sah walau sudah dihapus di Master Role (tidak memaksa ganti saat menyimpan hal lain).
            'role' => ['required', Rule::in([...$this->roles(), $user->role])],
            'divisi' => ['nullable', 'array'],
            'divisi.*' => ['string', Rule::in(config('kepegawaian.unit_kerja'))],
            'kepala_unit' => ['nullable', 'array'],
            'kepala_unit.*' => ['string', Rule::in(config('kepegawaian.unit_kerja'))],
            'nip' => ['nullable', 'string', 'max:50'],
            'wajib_ganti_password' => ['nullable', 'boolean'],
            'data_pegawai_id' => ['nullable', 'integer', 'exists:data_pegawais,id'],
        ]);

        if (empty($validated['password'])) {
            unset($validated['password']);
        }
        unset($validated['password_confirmation']);
        // Akun sendiri tidak bisa dikunci dari form ini.
        $validated['wajib_ganti_password'] = $user->id === Auth::id()
            ? $user->wajib_ganti_password
            : $request->boolean('wajib_ganti_password');
        $validated['role_id'] = $roleId;
        $validated = $this->normalizeDivisi($validated);
        $this->cekBentrok($validated, $user);

        if ($user->isAdmin() && $validated['role'] !== User::ROLE_ADMIN && User::where('role', User::ROLE_ADMIN)->count() <= 1) {
            return redirect()->back()->withInput()->with('error', 'Tidak bisa mengubah role — ini Admin terakhir di sistem.');
        }

        if ($lepasTautan) {
            $validated['nip'] = null; // NIP yang tersisa akan menautkan ulang, jadi ikut dikosongkan
        }
        [$validated, $kepalaUnit] = $this->pisahkanKepalaUnit($validated);
        if ($lepasTautan) {
            $validated['data_pegawai_id'] = null;
        }

        DB::transaction(function () use ($user, $validated, $kepalaUnit) {
            $user->update($validated);
            $this->simpanKepalaUnit($user, $kepalaUnit);
        });

        return redirect()->route('admin.users.index')->with('success', 'Akun user berhasil diperbarui.');
    }

    public function destroy(User $user): RedirectResponse
    {
        /** @var User $current */
        $current = Auth::user();

        if ($user->id === $current->id) {
            return redirect()->back()->with('error', 'Anda tidak bisa menghapus akun Anda sendiri.');
        }

        if ($user->isAdmin() && User::where('role', User::ROLE_ADMIN)->count() <= 1) {
            return redirect()->back()->with('error', 'Tidak bisa menghapus — ini Admin terakhir di sistem.');
        }

        $user->delete();

        return redirect()->route('admin.users.index')->with('success', 'Akun user berhasil dihapus.');
    }

    /**
     * Pilihan role "kustom:<id>" → role diganti jenis dasarnya (alur & panel), id role kustom dikembalikan untuk role_id.
     * Role bawaan → null.
     */
    private function uraiRole(Request $request): ?int
    {
        $nilai = (string) $request->input('role');
        if (! str_starts_with($nilai, 'kustom:')) {
            return null;
        }
        $kustom = Role::kustom()->firstWhere('id', (int) substr($nilai, 7));
        if (! $kustom) {
            throw ValidationException::withMessages(['role' => 'Role kustom tidak ditemukan.']);
        }
        $request->merge(['role' => $kustom->jenis_dasar]);

        return $kustom->id;
    }

    private function formOptions(?User $user = null): array
    {
        return [
            'roles' => $this->roles(),
            'rolesKustom' => Role::kustom(),
            'divisiOptions' => config('kepegawaian.unit_kerja'),
            'gmBidang' => config('kepegawaian.gm_bidang'),
            'pegawaiOpsi' => $this->pegawaiOpsi(),
            'kepalaLain' => $this->kepalaLain($user),
            'divisiGmLain' => $this->divisiGmLain($user),
        ];
    }

    /**
     * Bagian yang sudah dipimpin orang lain (kepala/koordinator aktif atau GM tanpa data pegawai) → nama pemimpinnya.
     * Dipakai untuk mengunci centangan "Kepala Bagian" agar satu bagian tidak punya dua kepala.
     *
     * @return array<string, string>
     */
    private function kepalaLain(?User $user): array
    {
        $daftar = Penugasan::aktif()->kepala()->with('dataPegawai:id,nama_lengkap')
            ->when($user?->data_pegawai_id, fn ($q, $id) => $q->where('data_pegawai_id', '!=', $id))
            ->get()
            ->map(fn (Penugasan $p) => [$p->unit_kerja, $p->dataPegawai?->nama_lengkap]);
        $gm = User::gmKepalaTanpaPegawai()->when($user, fn ($q) => $q->whereKeyNot($user->id))->get(['id', 'name', 'kepala_unit_gm'])
            ->flatMap(fn (User $u) => collect((array) $u->kepala_unit_gm)->map(fn ($unit) => [$unit, $u->name]));

        return $daftar->concat($gm)->filter(fn ($x) => $x[1])->groupBy(0)
            ->map(fn ($x) => $x->pluck(1)->unique()->implode(', '))->all();
    }

    /**
     * Divisi yang sudah dipegang GM lain → nama GM-nya (satu divisi satu GM).
     *
     * @return array<string, string>
     */
    private function divisiGmLain(?User $user): array
    {
        return User::where('role', User::ROLE_GM)->whereNotNull('divisi')->when($user, fn ($q) => $q->whereKeyNot($user->id))->get(['id', 'name', 'divisi'])
            ->flatMap(fn (User $u) => collect((array) $u->divisi)->map(fn ($d) => [$d, $u->name]))
            ->groupBy(0)->map(fn ($x) => $x->pluck(1)->implode(', '))->all();
    }

    /**
     * Tolak bagian/divisi baru yang sudah dipegang orang lain (yang sudah tercatat di akun ini tetap boleh disimpan).
     */
    private function cekBentrok(array $validated, ?User $user): void
    {
        $lamaKepala = $user ? $user->unitsDipimpin() : [];
        $bentrok = array_intersect_key($this->kepalaLain($user), array_flip(array_diff($validated['kepala_unit'] ?? [], $lamaKepala)));
        $lamaDivisi = (array) ($user?->divisi ?? []);
        $bentrokGm = array_intersect_key($this->divisiGmLain($user), array_flip(array_diff($validated['divisi'] ?? [], $lamaDivisi)));

        $pesan = [];
        if ($bentrok) {
            $pesan['kepala_unit'] = 'Bagian sudah punya kepala: ' . collect($bentrok)->map(fn ($n, $u) => "{$u} ({$n})")->implode(', ')
                . '. Lepas kepala lamanya dulu di akunnya atau di Master Bagian.';
        }
        if ($bentrokGm) {
            $pesan['divisi'] = 'Divisi sudah dipegang GM lain: ' . collect($bentrokGm)->map(fn ($n, $u) => "{$u} ({$n})")->implode(', ') . '.';
        }
        if ($pesan) {
            throw ValidationException::withMessages($pesan);
        }
    }

    /**
     * Pilihan dropdown "Data Pegawai": nama, NIP, email, unit, dan jumlah akun yang sudah tertaut.
     *
     * @return Collection<int, array{id: int, nama: string, nip: ?string, email: ?string, unit: ?string, akun: int}>
     */
    private function pegawaiOpsi(): Collection
    {
        $akun = User::whereNotNull('data_pegawai_id')->selectRaw('data_pegawai_id, count(*) n')->groupBy('data_pegawai_id')->pluck('n', 'data_pegawai_id');

        return DataPegawai::with('kepegawaian:id,data_pegawai_id,unit_kerja,jabatan')
            ->orderBy('nama_lengkap')
            ->get(['id', 'nama_lengkap', 'nip', 'email'])
            ->map(fn (DataPegawai $p) => [
                'id' => $p->id,
                'nama' => $p->nama_lengkap,
                'nip' => $p->nip,
                'email' => $p->email,
                'unit' => $p->kepegawaian?->unit_kerja,
                'akun' => (int) ($akun[$p->id] ?? 0),
            ]);
    }

    private function normalizeDivisi(array $validated): array
    {
        $divisi = array_values(array_unique($validated['divisi'] ?? []));
        $validated['divisi'] = ($validated['role'] === User::ROLE_GM && $divisi) ? $divisi : null;
        $kepalaUnit = array_values(array_unique($validated['kepala_unit'] ?? []));

        // Staff yang dicentang memimpin unit otomatis naik menjadi Kepala Bagian (sebelumnya centangan diabaikan diam-diam).
        if ($kepalaUnit && $validated['role'] === User::ROLE_STAFF) {
            $validated['role'] = User::ROLE_KEPALA_BAGIAN;
        }

        if ($kepalaUnit && ! in_array($validated['role'], [User::ROLE_GM, User::ROLE_KEPALA_BAGIAN, User::ROLE_KEPALA_SDM], true)) {
            throw ValidationException::withMessages([
                'kepala_unit' => 'Role ' . User::roleLabelFor($validated['role']) . ' tidak bisa memimpin bagian. Pilih role Kepala Bagian, Kepala SDM, GM, atau Staff.',
            ]);
        }

        $validated['kepala_unit'] = $kepalaUnit;

        return $validated;
    }

    /**
     * @return array{0: array, 1: list<string>}
     */
    private function pisahkanKepalaUnit(array $validated): array
    {
        $kepalaUnit = $validated['kepala_unit'];
        unset($validated['kepala_unit']);

        // Utamakan pegawai yang dipilih dari dropdown; bila kosong, cocokkan lewat NIP yang diketik.
        if (! empty($validated['data_pegawai_id'])) {
            $validated['nip'] = $validated['nip'] ?: DataPegawai::whereKey($validated['data_pegawai_id'])->value('nip');
        } elseif (! empty($validated['nip']) && ($pegawaiId = DataPegawai::where('nip', $validated['nip'])->value('id'))) {
            $validated['data_pegawai_id'] = $pegawaiId;
        } else {
            unset($validated['data_pegawai_id']); // jangan memutus tautan lama hanya karena dropdown kosong
        }

        return [$validated, $kepalaUnit];
    }

    /**
     * @param  list<string>  $units
     */
    private function simpanKepalaUnit(User $user, array $units): void
    {
        $user->unsetRelation('dataPegawai'); // tautan bisa baru saja berubah di form ini
        $pegawai = $user->dataPegawai;

        // GM (role tertinggi yang menyetujui) boleh memimpin unit tanpa NIP / Data Pegawai: disimpan di akun.
        if ($user->isGm()) {
            $user->forceFill(['kepala_unit_gm' => $pegawai ? null : ($units ?: null)])->save();
            if (! $pegawai) {
                return;
            }
        } elseif ($user->kepala_unit_gm) {
            $user->forceFill(['kepala_unit_gm' => null])->save(); // role turun dari GM: bersihkan sisa
        }

        if (! $pegawai) {
            if ($units) {
                throw ValidationException::withMessages([
                    'kepala_unit' => 'Akun ini belum tertaut ke Data Pegawai. Untuk role di bawah GM, pilih pegawai (atau isi NIP) agar bisa memimpin bagian.',
                ]);
            }

            return;
        }

        if (! $units && ($user->isKepalaBagian() || $user->isKepalaSdm()) && $pegawai->kepegawaian?->unit_kerja) {
            $units = [$pegawai->kepegawaian->unit_kerja];
        }

        if (in_array($user->role, [User::ROLE_GM, User::ROLE_KEPALA_BAGIAN, User::ROLE_KEPALA_SDM, User::ROLE_STAFF], true)) {
            PenugasanService::aturKepala($pegawai, $units, Auth::user());
        }
    }
}
