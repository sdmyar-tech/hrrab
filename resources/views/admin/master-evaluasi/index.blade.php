@extends('layouts.admin.app')

@section('title', 'Master Evaluasi')

@section('content')
<main class="dashboard-content">
    <div class="container-fluid">
        <x-page-header title="Master Evaluasi" eyebrow="Sistem"
            subtitle="Aspek dan butir pertanyaan pada formulir penilaian evaluasi kontrak. Setiap butir dinilai 1–4.">
            @if ($siap)
                <x-slot:actions>
                    @include('partials.tombol-ekspor', ['eksporRoute' => 'admin.master-evaluasi.export'])
                    <x-button icon="bi-plus-lg" data-bs-toggle="modal" data-bs-target="#modalTambahAspek">Tambah Aspek</x-button>
                </x-slot:actions>
            @endif
        </x-page-header>

        @unless ($siap)
            <x-alert tone="warning" title="Belum bisa diatur">
                Tabel Master Evaluasi belum ada di database. Jalankan <code>php artisan migrate</code>, lalu muat ulang halaman ini.
            </x-alert>
        @else
            <x-alert tone="info" class="mb-3">
                <strong>{{ count($nomorTampil) }} butir aktif</strong>, skor maksimal {{ $rentang[0][1] ?? 0 }}.
                Keterangan skor: {{ collect($rentang)->map(fn ($r) => $r[0] . '–' . $r[1] . ' ' . $r[2])->implode(' · ') }}.
                <br>Perubahan berlaku untuk penilaian berikutnya; penilaian yang sudah diisi tetap menampilkan butir yang dinilai saat itu.
                Ubah teks hanya untuk memperbaiki kalimat. Bila maksudnya berbeda, nonaktifkan butir lama lalu tambah butir baru.
            </x-alert>

            <div class="d-grid gap-3">
                @foreach ($aspek as $a)
                    <x-card :padding="false" :title="$a->kode . '. ' . $a->judul" :subtitle="$a->butir->count() . ' butir' . ($a->aktif ? '' : ' · aspek nonaktif, tidak ikut dinilai')" aria-label="Aspek {{ $a->judul }}">
                        <x-slot:actions>
                            <div class="hr-aksi-baris">
                                <x-button variant="outline" size="sm" icon="bi-plus-lg" data-bs-toggle="modal" data-bs-target="#modalButir"
                                    data-url="{{ route('admin.master-evaluasi.butir.simpan', $a) }}" data-aspek="{{ $a->id }}" data-judul="Tambah Butir ke {{ $a->kode }}. {{ $a->judul }}">Tambah Butir</x-button>
                                <x-icon-button icon="bi-pencil" label="Ubah aspek" data-bs-toggle="modal" data-bs-target="#modalUbahAspek"
                                    data-url="{{ route('admin.master-evaluasi.aspek.ubah', $a) }}" data-kode="{{ $a->kode }}" data-judul="{{ $a->judul }}" data-posisi="{{ $loop->iteration }}" />
                                <form action="{{ route('admin.master-evaluasi.aspek.aktif', $a) }}" method="POST">
                                    @csrf
                                    @if ($a->aktif)
                                        <x-icon-button type="submit" icon="bi-toggle-on" label="Nonaktifkan aspek" data-confirm="true" data-icon="warning"
                                            data-title="Nonaktifkan aspek?" data-text="Seluruh butir {{ $a->judul }} tidak ikut dinilai lagi. Penilaian lama tetap utuh."
                                            data-confirm-text="Ya, Nonaktifkan" data-cancel-text="Batal" />
                                    @else
                                        <x-icon-button type="submit" icon="bi-toggle-off" tone="warning" label="Aktifkan kembali aspek" />
                                    @endif
                                </form>
                                @if ($a->butir->isEmpty())
                                    <form action="{{ route('admin.master-evaluasi.aspek.hapus', $a) }}" method="POST">
                                        @csrf @method('DELETE')
                                        <x-icon-button type="submit" icon="bi-trash" label="Hapus aspek" tone="danger" data-confirm="true" data-icon="warning"
                                            data-title="Hapus aspek?" data-text="Aspek {{ $a->judul }} akan dihapus." data-confirm-text="Ya, Hapus" data-cancel-text="Batal" />
                                    </form>
                                @endif
                            </div>
                        </x-slot:actions>

                        <x-table caption="Butir aspek {{ $a->judul }}" striped scroll>
                            <x-slot:head>
                                <tr>
                                    <th class="kolom-no">No</th>
                                    <th>Butir Penilaian</th>
                                    <th class="text-end">Dinilai (kali)</th>
                                    <th class="hr-kolom-aksi">Aksi</th>
                                </tr>
                            </x-slot:head>
                            @forelse ($a->butir as $b)
                                <tr>
                                    <td class="kolom-no text-muted hr-angka">{{ $nomorTampil[$b->nomor] ?? '–' }}</td>
                                    <td class="kolom-penuh">
                                        {{ $b->teks }}
                                        @unless ($b->aktif)<x-badge tone="neutral" icon="bi-pause-circle">Nonaktif</x-badge>@endunless
                                        @if ($b->kelompok)<span class="hr-sel-sub">Kelompok: {{ $b->kelompok }}</span>@endif
                                    </td>
                                    <td class="text-end hr-angka">{{ $dipakai->get($b->nomor, 0) }}</td>
                                    <td class="text-end hr-kolom-aksi">
                                        <div class="hr-aksi-baris">
                                            <x-icon-button icon="bi-pencil" label="Ubah butir" data-bs-toggle="modal" data-bs-target="#modalButir"
                                                data-url="{{ route('admin.master-evaluasi.butir.ubah', $b) }}" data-ubah="1" data-aspek="{{ $a->id }}" data-judul="Ubah Butir"
                                                data-teks="{{ $b->teks }}" data-kelompok="{{ $b->kelompok }}"
                                                data-posisi="{{ $a->butir->where('kelompok', $b->kelompok)->values()->search(fn ($x) => $x->id === $b->id) + 1 }}" />
                                            <form action="{{ route('admin.master-evaluasi.butir.aktif', $b) }}" method="POST">
                                                @csrf
                                                @if ($b->aktif)
                                                    <x-icon-button type="submit" icon="bi-toggle-on" label="Nonaktifkan butir" data-confirm="true" data-icon="warning"
                                                        data-title="Nonaktifkan butir?" data-text="Butir ini tidak ikut dinilai lagi. Penilaian lama tetap utuh."
                                                        data-confirm-text="Ya, Nonaktifkan" data-cancel-text="Batal" />
                                                @else
                                                    <x-icon-button type="submit" icon="bi-toggle-off" tone="warning" label="Aktifkan kembali butir" />
                                                @endif
                                            </form>
                                            @unless ($dipakai->get($b->nomor))
                                                <form action="{{ route('admin.master-evaluasi.butir.hapus', $b) }}" method="POST">
                                                    @csrf @method('DELETE')
                                                    <x-icon-button type="submit" icon="bi-trash" label="Hapus butir" tone="danger" data-confirm="true" data-icon="warning"
                                                        data-title="Hapus butir?" data-text="Butir ini belum pernah dinilai dan akan dihapus." data-confirm-text="Ya, Hapus" data-cancel-text="Batal" />
                                                </form>
                                            @endunless
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <x-table-empty :colspan="4" icon="bi-ui-checks" title="Belum ada butir">Aspek tanpa butir tidak muncul di formulir.</x-table-empty>
                            @endforelse
                        </x-table>
                    </x-card>
                @endforeach
            </div>
        @endunless
    </div>
</main>

@if ($siap)
    {{-- Tambah aspek --}}
    <x-modal id="modalTambahAspek" title="Tambah Aspek" icon="bi-ui-checks" subtitle="Setelah dibuat, tambahkan butir pertanyaannya.">
        <form action="{{ route('admin.master-evaluasi.aspek.simpan') }}" method="POST" id="formTambahAspek">
            @csrf
            <div class="row g-3">
                <div class="col-4">
                    <label class="form-label required" for="ev-t-kode">Kode</label>
                    <input type="text" name="kode" id="ev-t-kode" class="form-control text-uppercase" maxlength="5" required autocomplete="off" placeholder="Contoh: N">
                </div>
                <div class="col-8">
                    <label class="form-label required" for="ev-t-judul">Nama aspek</label>
                    <input type="text" name="judul" id="ev-t-judul" class="form-control" maxlength="100" required autocomplete="off" placeholder="Contoh: Kedisiplinan">
                </div>
            </div>
        </form>
        <x-slot:footer>
            <x-button variant="secondary" data-bs-dismiss="modal">Batal</x-button>
            <x-button type="submit" form="formTambahAspek" icon="bi-plus-lg">Tambah Aspek</x-button>
        </x-slot:footer>
    </x-modal>

    {{-- Ubah aspek --}}
    <x-modal id="modalUbahAspek" title="Ubah Aspek" icon="bi-pencil-square">
        <form method="POST" id="formUbahAspek" data-confirm="Simpan perubahan aspek ini?">
            @csrf @method('PUT')
            <div class="row g-3">
                <div class="col-4">
                    <label class="form-label required" for="ev-u-kode">Kode</label>
                    <input type="text" name="kode" id="ev-u-kode" class="form-control text-uppercase" maxlength="5" required>
                </div>
                <div class="col-8">
                    <label class="form-label required" for="ev-u-judul">Nama aspek</label>
                    <input type="text" name="judul" id="ev-u-judul" class="form-control" maxlength="100" required>
                </div>
                <div class="col-4">
                    <label class="form-label required" for="ev-u-posisi">Urutan ke</label>
                    <input type="number" name="posisi" id="ev-u-posisi" class="form-control" min="1" max="999" required>
                </div>
            </div>
        </form>
        <x-slot:footer>
            <x-button variant="secondary" data-bs-dismiss="modal">Batal</x-button>
            <x-button type="submit" form="formUbahAspek" icon="bi-check-lg">Simpan</x-button>
        </x-slot:footer>
    </x-modal>

    {{-- Tambah / ubah butir (satu jendela; judul & tujuan diisi dari tombolnya) --}}
    <x-modal id="modalButir" title="Butir Penilaian" icon="bi-list-check">
        <form method="POST" id="formButir">
            @csrf
            <input type="hidden" name="_method" value="PUT" data-khusus-ubah>
            <div class="row g-3">
                <div class="col-12">
                    <label class="form-label required" for="ev-b-teks">Butir penilaian</label>
                    <textarea name="teks" id="ev-b-teks" class="form-control" rows="3" maxlength="300" required placeholder="Contoh: Menyelesaikan laporan tepat waktu"></textarea>
                </div>
                <div class="col-12">
                    <label class="form-label" for="ev-b-kelompok">Kelompok <span class="hr-field-opsional">(opsional)</span></label>
                    <input type="text" name="kelompok" id="ev-b-kelompok" class="form-control" maxlength="60" list="ev-kelompok" autocomplete="off" placeholder="Contoh: Amanah">
                    <datalist id="ev-kelompok">
                        @foreach ($aspek->flatMap->butir->pluck('kelompok')->filter()->unique() as $kel)<option value="{{ $kel }}"></option>@endforeach
                    </datalist>
                    <div class="form-text">Sub-judul di dalam aspek, seperti Rabbani atau Amanah pada RAB Value.</div>
                </div>
                <div class="col-8" data-khusus-ubah>
                    <label class="form-label required" for="ev-b-aspek">Aspek</label>
                    <select name="aspek_evaluasi_id" id="ev-b-aspek" class="form-select">
                        @foreach ($aspek as $a)<option value="{{ $a->id }}">{{ $a->kode }}. {{ $a->judul }}</option>@endforeach
                    </select>
                </div>
                <div class="col-4" data-khusus-ubah>
                    <label class="form-label required" for="ev-b-posisi">Urutan di kelompok</label>
                    <input type="number" name="posisi" id="ev-b-posisi" class="form-control" min="1" max="999">
                </div>
            </div>
        </form>
        <x-slot:footer>
            <x-button variant="secondary" data-bs-dismiss="modal">Batal</x-button>
            <x-button type="submit" form="formButir" icon="bi-check-lg">Simpan</x-button>
        </x-slot:footer>
    </x-modal>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            document.getElementById('modalUbahAspek').addEventListener('show.bs.modal', function (e) {
                const d = e.relatedTarget?.dataset;
                if (!d) return;
                const form = document.getElementById('formUbahAspek');
                form.action = d.url;
                form.kode.value = d.kode;
                form.judul.value = d.judul;
                form.posisi.value = d.posisi;
            });
            const modal = document.getElementById('modalButir');
            modal.addEventListener('show.bs.modal', function (e) {
                const d = e.relatedTarget?.dataset;
                if (!d) return;
                const form = document.getElementById('formButir');
                const ubah = !!d.ubah;
                form.action = d.url;
                modal.querySelector('.modal-title').textContent = d.judul;
                // Isian khusus ubah (metode PUT, pindah aspek, urutan) tidak ikut terkirim saat menambah.
                form.querySelectorAll('[data-khusus-ubah]').forEach((el) => {
                    el.hidden = !ubah;
                    (el.matches('input, select') ? [el] : el.querySelectorAll('input, select')).forEach((i) => { i.disabled = !ubah; });
                });
                form.teks.value = d.teks || '';
                form.kelompok.value = d.kelompok || '';
                form.aspek_evaluasi_id.value = d.aspek;
                form.posisi.value = d.posisi || '';
            });
        });
    </script>
@endif
@endsection
