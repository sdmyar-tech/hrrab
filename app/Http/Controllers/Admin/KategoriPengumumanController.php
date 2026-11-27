<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\KategoriPengumuman;
use App\Support\ExcelExporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Master Kategori Pengumuman: label, ikon, dan warna lencana tiap jenis pengumuman. */
class KategoriPengumumanController extends Controller
{
    public function index(): View
    {
        return view('admin.kategori-pengumuman.index', ['kategori' => $this->daftar()]);
    }

    public function export(): BinaryFileResponse
    {
        $rows = $this->daftar()->values()->map(fn (KategoriPengumuman $k, $i) => [$i + 1, $k->kode, $k->label, $k->ikon, KategoriPengumuman::WARNA[$k->badge] ?? $k->badge, $k->aktif ? 'Aktif' : 'Nonaktif', $k->pakai]);

        return ExcelExporter::download(ExcelExporter::namaFile('master-kategori-pengumuman'), ['No', 'Kode', 'Kategori', 'Ikon', 'Warna', 'Status', 'Dipakai'], $rows, 'Kategori Pengumuman');
    }

    private function daftar()
    {
        $dipakai = \App\Models\Pengumuman::query()->groupBy('kategori')->selectRaw('kategori, count(*) as n')->pluck('n', 'kategori');

        return KategoriPengumuman::orderBy('urutan')->orderBy('label')->get()->each(fn ($k) => $k->pakai = (int) ($dipakai[$k->kode] ?? 0));
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validasi($request) + $request->validate([
            'kode' => ['required', 'string', 'max:30', 'regex:/^[a-z0-9_]+$/', 'unique:kategori_pengumumans,kode'],
        ], ['kode.regex' => 'Kode hanya huruf kecil, angka, dan garis bawah.', 'kode.unique' => 'Kode ini sudah dipakai kategori lain.']);
        $kategori = KategoriPengumuman::create($data + ['urutan' => (int) KategoriPengumuman::max('urutan') + 1]);

        return redirect()->route('admin.kategori-pengumuman.index')->with('success', "Kategori {$kategori->label} ditambahkan.");
    }

    public function update(Request $request, KategoriPengumuman $kategoriPengumuman): RedirectResponse
    {
        $kategoriPengumuman->update($this->validasi($request, $kategoriPengumuman) + $request->validate(['urutan' => ['required', 'integer', 'min:0', 'max:9999']]));

        return redirect()->route('admin.kategori-pengumuman.index')->with('success', "Kategori {$kategoriPengumuman->label} diperbarui.");
    }

    /** Aktifkan / nonaktifkan: nonaktif = tidak jadi pilihan baru; pengumuman lama tetap menampilkannya. */
    public function aktif(KategoriPengumuman $kategoriPengumuman): RedirectResponse
    {
        if ($kategoriPengumuman->sistem) {
            return back()->with('error', "Kategori {$kategoriPengumuman->label} adalah kategori bawaan sistem dan tidak bisa dinonaktifkan.");
        }
        $kategoriPengumuman->update(['aktif' => ! $kategoriPengumuman->aktif]);

        return back()->with('success', $kategoriPengumuman->aktif
            ? "Kategori {$kategoriPengumuman->label} diaktifkan kembali."
            : "Kategori {$kategoriPengumuman->label} dinonaktifkan: tidak muncul sebagai pilihan baru, pengumuman lama tetap utuh.");
    }

    public function destroy(KategoriPengumuman $kategoriPengumuman): RedirectResponse
    {
        if ($kategoriPengumuman->sistem) {
            return back()->with('error', "Kategori {$kategoriPengumuman->label} adalah kategori bawaan sistem dan tidak bisa dihapus.");
        }
        if ($n = $kategoriPengumuman->dipakai()) {
            return back()->with('error', "Kategori {$kategoriPengumuman->label} masih dipakai {$n} pengumuman. Nonaktifkan saja, atau ubah kategori pengumumannya dulu.");
        }
        $kategoriPengumuman->delete();

        return back()->with('success', "Kategori {$kategoriPengumuman->label} dihapus.");
    }

    /** @return array{label: string, ikon: string, badge: string} */
    private function validasi(Request $request, ?KategoriPengumuman $kategori = null): array
    {
        return $request->validate([
            'label' => ['required', 'string', 'max:60', Rule::unique('kategori_pengumumans', 'label')->ignore($kategori?->id)],
            'ikon' => ['required', 'string', 'max:40', 'regex:/^bi-[a-z0-9-]+$/'],
            'badge' => ['required', Rule::in(array_keys(KategoriPengumuman::WARNA))],
        ], [
            'label.required' => 'Nama kategori wajib diisi.',
            'label.unique' => 'Kategori dengan nama ini sudah ada.',
            'ikon.regex' => 'Nama ikon harus berbentuk Bootstrap Icons, contoh: bi-megaphone.',
            'badge.in' => 'Pilih warna dari daftar.',
        ]);
    }
}
