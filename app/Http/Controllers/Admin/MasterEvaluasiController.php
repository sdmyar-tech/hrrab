<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AspekEvaluasi;
use App\Models\ButirEvaluasi;
use App\Models\EvaluasiKontrak;
use App\Support\ExcelExporter;
use App\Support\FormulirEvaluasi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Master Evaluasi: aspek & butir formulir penilaian kontrak. Butir yang sudah pernah dinilai tidak bisa dihapus. */
class MasterEvaluasiController extends Controller
{
    public function index(): View
    {
        $siap = FormulirEvaluasi::tersedia();
        $formulir = FormulirEvaluasi::aktif();

        return view('admin.master-evaluasi.index', [
            'siap' => $siap,
            'aspek' => $siap ? AspekEvaluasi::with('butir')->orderBy('urutan')->orderBy('kode')->get() : collect(),
            'nomorTampil' => FormulirEvaluasi::nomorTampil($formulir),
            'rentang' => EvaluasiKontrak::rentangPredikat(),
            'dipakai' => $this->nomorDipakai(),
        ]);
    }

    public function export(): BinaryFileResponse
    {
        $nomor = FormulirEvaluasi::nomorTampil(FormulirEvaluasi::aktif());
        $rows = AspekEvaluasi::with('butir')->orderBy('urutan')->orderBy('kode')->get()->flatMap(
            fn (AspekEvaluasi $a) => $a->butir->map(fn (ButirEvaluasi $b) => [
                $nomor[$b->nomor] ?? null, $a->kode . '. ' . $a->judul, $b->kelompok, $b->teks, $a->aktif && $b->aktif ? 'Aktif' : 'Nonaktif',
            ])
        );

        return ExcelExporter::download(ExcelExporter::namaFile('master-evaluasi'), ['No', 'Aspek', 'Kelompok', 'Butir Penilaian', 'Status'], $rows, 'Master Evaluasi');
    }

    /* ---------- Aspek ---------- */

    public function simpanAspek(Request $request): RedirectResponse
    {
        $data = $this->validasiAspek($request);
        $aspek = AspekEvaluasi::create($data + ['urutan' => (int) AspekEvaluasi::max('urutan') + 1]);

        return $this->kembali("Aspek {$aspek->kode}. {$aspek->judul} ditambahkan. Tambahkan butirnya agar muncul di formulir.");
    }

    public function ubahAspek(Request $request, AspekEvaluasi $aspek): RedirectResponse
    {
        $data = $this->validasiAspek($request, $aspek);
        $posisi = (int) $request->validate(['posisi' => ['required', 'integer', 'min:1', 'max:999']])['posisi'];
        $aspek->update($data);
        $this->pindahkan(AspekEvaluasi::orderBy('urutan')->orderBy('kode')->get(), $aspek, $posisi);

        return $this->kembali("Aspek {$aspek->kode}. {$aspek->judul} diperbarui.");
    }

    public function aktifAspek(AspekEvaluasi $aspek): RedirectResponse
    {
        if ($aspek->aktif && ! ButirEvaluasi::where('aktif', true)->where('aspek_evaluasi_id', '!=', $aspek->id)->whereHas('aspek', fn ($q) => $q->where('aktif', true))->exists()) {
            return back()->with('error', 'Formulir harus punya minimal satu butir aktif.');
        }
        $aspek->update(['aktif' => ! $aspek->aktif]);

        return $this->kembali($aspek->aktif ? "Aspek {$aspek->judul} diaktifkan kembali." : "Aspek {$aspek->judul} dinonaktifkan: tidak ikut dinilai lagi.");
    }

    public function hapusAspek(AspekEvaluasi $aspek): RedirectResponse
    {
        if ($aspek->butir()->exists()) {
            return back()->with('error', "Aspek {$aspek->judul} masih berisi butir. Hapus butirnya dulu atau nonaktifkan aspeknya.");
        }
        $aspek->delete();

        return $this->kembali("Aspek {$aspek->judul} dihapus.");
    }

    /* ---------- Butir ---------- */

    public function simpanButir(Request $request, AspekEvaluasi $aspek): RedirectResponse
    {
        $data = $this->validasiButir($request);
        // Nomor = kunci nilai tersimpan: selalu nomor baru, tidak pernah memakai ulang nomor yang punya nilai.
        $nomor = max((int) ButirEvaluasi::max('nomor'), (int) max($this->nomorDipakai()->keys()->all() ?: [0])) + 1;
        $aspek->butir()->create($data + ['nomor' => $nomor, 'urutan' => (int) $aspek->butir()->max('urutan') + 1]);
        $this->rapikanButir($aspek->id);

        return $this->kembali("Butir ditambahkan ke aspek {$aspek->kode}. {$aspek->judul}.");
    }

    public function ubahButir(Request $request, ButirEvaluasi $butir): RedirectResponse
    {
        $data = $this->validasiButir($request) + $request->validate(['aspek_evaluasi_id' => ['required', Rule::exists('aspek_evaluasis', 'id')]]);
        $posisi = (int) $request->validate(['posisi' => ['required', 'integer', 'min:1', 'max:999']])['posisi'];
        $butir->update($data);
        $this->rapikanButir($butir->aspek_evaluasi_id, $butir, $posisi);

        return $this->kembali('Butir penilaian diperbarui.');
    }

    public function aktifButir(ButirEvaluasi $butir): RedirectResponse
    {
        if ($butir->aktif && count(FormulirEvaluasi::butir(FormulirEvaluasi::aktif())) <= 1 && $butir->aspek->aktif) {
            return back()->with('error', 'Formulir harus punya minimal satu butir aktif.');
        }
        $butir->update(['aktif' => ! $butir->aktif]);

        return $this->kembali($butir->aktif ? 'Butir diaktifkan kembali.' : 'Butir dinonaktifkan: tidak ikut dinilai lagi, penilaian lama tetap utuh.');
    }

    public function hapusButir(ButirEvaluasi $butir): RedirectResponse
    {
        if ($n = $this->nomorDipakai()->get($butir->nomor)) {
            return back()->with('error', "Butir ini sudah dinilai pada {$n} evaluasi. Nonaktifkan saja agar riwayat tetap utuh.");
        }
        if ($butir->aktif && $butir->aspek->aktif && count(FormulirEvaluasi::butir(FormulirEvaluasi::aktif())) <= 1) {
            return back()->with('error', 'Formulir harus punya minimal satu butir aktif.');
        }
        $butir->delete();

        return $this->kembali('Butir dihapus.');
    }

    /** [nomor butir => banyaknya evaluasi yang menilainya]. */
    private function nomorDipakai(): Collection
    {
        return EvaluasiKontrak::whereNotNull('nilai')->get(['id', 'nilai'])->flatMap(fn (EvaluasiKontrak $e) => array_keys($e->nilai ?? []))->countBy();
    }

    /** Taruh $item di posisi ke-$posisi lalu rapikan kolom urutan 1..n. */
    private function pindahkan(Collection $daftar, $item, int $posisi): void
    {
        $this->nomoriUrutan($this->sisipkan($daftar, $item, $posisi));
    }

    /**
     * Urutan butir = urutan di formulir: butir sekelompok selalu berdampingan.
     * $posisi (bila diisi) adalah urutan $item di dalam kelompoknya.
     */
    private function rapikanButir(int $aspekId, ?ButirEvaluasi $item = null, ?int $posisi = null): void
    {
        $semua = ButirEvaluasi::where('aspek_evaluasi_id', $aspekId)->orderBy('urutan')->orderBy('nomor')->get();
        // Letak kelompok ditentukan anggota lainnya, supaya memindah satu butir tidak memindah seluruh kelompok.
        $kelompok = $semua->groupBy(fn (ButirEvaluasi $b) => (string) $b->kelompok)
            ->sortBy(fn (Collection $g) => $g->reject(fn ($b) => $b->id === $item?->id)->min('urutan') ?? $g->min('urutan'));

        $this->nomoriUrutan($kelompok->flatMap(
            fn (Collection $g) => $item && $posisi && $g->contains('id', $item->id) ? $this->sisipkan($g, $item, $posisi) : $g
        ));
    }

    private function sisipkan(Collection $daftar, $item, int $posisi): Collection
    {
        $lain = $daftar->reject(fn ($x) => $x->id === $item->id)->values();
        $lain->splice(min($posisi, $lain->count() + 1) - 1, 0, [$daftar->firstWhere('id', $item->id)]);

        return $lain;
    }

    private function nomoriUrutan(Collection $daftar): void
    {
        $daftar->values()->each(fn ($x, $i) => $x->urutan === $i + 1 ? null : $x->update(['urutan' => $i + 1]));
    }

    private function validasiAspek(Request $request, ?AspekEvaluasi $aspek = null): array
    {
        $request->merge(['kode' => mb_strtoupper(trim((string) $request->input('kode')))]);

        return $request->validate([
            'kode' => ['required', 'string', 'max:5', 'regex:/^[A-Z0-9]+$/', Rule::unique('aspek_evaluasis', 'kode')->ignore($aspek?->id)],
            'judul' => ['required', 'string', 'max:100'],
        ], [
            'kode.required' => 'Isi kode aspek, contoh: N.',
            'kode.regex' => 'Kode aspek hanya huruf dan angka.',
            'kode.unique' => 'Kode aspek ini sudah dipakai.',
            'judul.required' => 'Isi nama aspek.',
        ]);
    }

    private function validasiButir(Request $request): array
    {
        return $request->validate([
            'teks' => ['required', 'string', 'max:300'],
            'kelompok' => ['nullable', 'string', 'max:60'],
        ], ['teks.required' => 'Tulis butir penilaian.']) + ['kelompok' => null];
    }

    private function kembali(string $pesan): RedirectResponse
    {
        return redirect()->route('admin.master-evaluasi.index')->with('success', $pesan);
    }
}
