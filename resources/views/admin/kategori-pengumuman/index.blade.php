@extends('layouts.admin.app')

@section('title', 'Master Kategori Pengumuman')

@section('content')
<main class="dashboard-content">
    <div class="container-fluid">
        <x-page-header title="Master Kategori Pengumuman" eyebrow="Sistem"
            subtitle="Jenis pengumuman beserta ikon dan warnanya. Kategori menjadi pilihan di form pengumuman dan saringan daftar.">
            <x-slot:actions>
                <x-button icon="bi-plus-lg" data-bs-toggle="modal" data-bs-target="#modalTambahKategori">Tambah Kategori</x-button>
            </x-slot:actions>
        </x-page-header>

        <x-card :padding="false" aria-label="Daftar kategori pengumuman">
            <x-filter-bar target="#kp-daftar" search="Cari kategori, contoh: Kajian" search-label="Cari kategori menurut nama atau kode"
                :count="$kategori->count()" unit="kategori">
                <x-slot:ekspor>
                    @include('partials.tombol-ekspor', ['eksporRoute' => 'admin.kategori-pengumuman.export'])
                </x-slot:ekspor>
            </x-filter-bar>

            <x-table caption="Daftar kategori pengumuman" id="kp-daftar" sticky striped scroll>
                <x-slot:head>
                    <tr>
                        <th class="kolom-no">No</th>
                        <th>Kategori</th>
                        <th>Tampilan</th>
                        <th class="text-end">Dipakai</th>
                        <th class="hr-kolom-aksi">Aksi</th>
                    </tr>
                </x-slot:head>
                @forelse ($kategori as $k)
                    <tr data-cari="{{ mb_strtolower($k->label . ' ' . $k->kode) }}">
                        <td class="kolom-no text-muted hr-angka">{{ $k->urutan }}</td>
                        <td class="kolom-penuh">
                            <span class="hr-sel-judul">{{ $k->label }}</span>
                            @unless ($k->aktif)<x-badge tone="neutral" icon="bi-pause-circle" data-nonaktif>Nonaktif</x-badge>@endunless
                            @if ($k->sistem)<x-badge tone="info" icon="bi-lock">Bawaan sistem</x-badge>@endif
                            <span class="hr-sel-sub">Kode: {{ $k->kode }}</span>
                        </td>
                        <td><span class="badge {{ $k->badge }}"><i class="bi {{ $k->ikon }} me-1" aria-hidden="true"></i>{{ $k->label }}</span></td>
                        <td class="hr-angka">{{ $k->pakai }}</td>
                        <td class="text-end hr-kolom-aksi">
                            <div class="hr-aksi-baris">
                                <x-icon-button icon="bi-pencil" label="Ubah kategori" data-bs-toggle="modal" data-bs-target="#modalUbahKategori"
                                    data-url="{{ route('admin.kategori-pengumuman.update', $k) }}" data-label="{{ $k->label }}" data-ikon="{{ $k->ikon }}"
                                    data-badge="{{ $k->badge }}" data-urutan="{{ $k->urutan }}" />
                                @unless ($k->sistem)
                                    <form action="{{ route('admin.kategori-pengumuman.aktif', $k) }}" method="POST">
                                        @csrf
                                        @if ($k->aktif)
                                            <x-icon-button type="submit" icon="bi-toggle-on" label="Nonaktifkan kategori" data-confirm="true" data-icon="warning"
                                                data-title="Nonaktifkan kategori?" data-text="Kategori {{ $k->label }} tidak akan muncul sebagai pilihan baru. Pengumuman lama tetap utuh."
                                                data-confirm-text="Ya, Nonaktifkan" data-cancel-text="Batal" />
                                        @else
                                            <x-icon-button type="submit" icon="bi-toggle-off" tone="warning" label="Aktifkan kembali kategori" />
                                        @endif
                                    </form>
                                    <form action="{{ route('admin.kategori-pengumuman.destroy', $k) }}" method="POST">
                                        @csrf @method('DELETE')
                                        <x-icon-button type="submit" icon="bi-trash" label="Hapus kategori" tone="danger" data-confirm="true" data-icon="warning"
                                            data-title="Hapus kategori?" data-text="Kategori {{ $k->label }} akan dihapus. Hanya bisa bila tidak dipakai pengumuman mana pun."
                                            data-confirm-text="Ya, Hapus" data-cancel-text="Batal" />
                                    </form>
                                @endunless
                            </div>
                        </td>
                    </tr>
                @empty
                    <x-table-empty :colspan="5" icon="bi-tags" title="Belum ada kategori">
                        <x-slot:action><x-button icon="bi-plus-lg" data-bs-toggle="modal" data-bs-target="#modalTambahKategori">Tambah Kategori</x-button></x-slot:action>
                    </x-table-empty>
                @endforelse
                <x-table-empty :colspan="5" icon="bi-search" title="Tidak ada kategori yang cocok" data-saring-kosong="#kp-daftar" hidden>
                    Coba kata kunci lain.
                </x-table-empty>
            </x-table>
        </x-card>
    </div>
</main>

{{-- Tambah --}}
<x-modal id="modalTambahKategori" title="Tambah Kategori" icon="bi-tags" subtitle="Kategori baru langsung muncul di form pengumuman.">
    <form action="{{ route('admin.kategori-pengumuman.store') }}" method="POST" id="formTambahKategori">
        @csrf
        <div class="row g-3">
            <div class="col-md-7">
                <label class="form-label required" for="kp-t-label">Nama kategori</label>
                <input type="text" name="label" id="kp-t-label" class="form-control" maxlength="60" required autocomplete="off" placeholder="Contoh: Olahraga" value="{{ old('label') }}">
            </div>
            <div class="col-md-5">
                <label class="form-label required" for="kp-t-kode">Kode</label>
                <input type="text" name="kode" id="kp-t-kode" class="form-control" maxlength="30" required autocomplete="off" placeholder="Contoh: olahraga" value="{{ old('kode') }}">
                <div class="form-text">Huruf kecil, angka, garis bawah. Tidak bisa diubah nanti.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label required" for="kp-t-ikon">Ikon</label>
                <input type="text" name="ikon" id="kp-t-ikon" class="form-control" maxlength="40" required autocomplete="off" placeholder="Contoh: bi-trophy" value="{{ old('ikon', 'bi-megaphone') }}">
                <div class="form-text">Nama ikon Bootstrap Icons (<a href="https://icons.getbootstrap.com" target="_blank" rel="noopener">daftar ikon</a>).</div>
            </div>
            <div class="col-md-6">
                <label class="form-label required" for="kp-t-badge">Warna</label>
                <select name="badge" id="kp-t-badge" class="form-select" required>
                    @foreach (\App\Models\KategoriPengumuman::WARNA as $kelas => $nama)<option value="{{ $kelas }}" @selected(old('badge', 'text-bg-info') === $kelas)>{{ $nama }}</option>@endforeach
                </select>
            </div>
        </div>
    </form>
    <x-slot:footer>
        <x-button variant="secondary" data-bs-dismiss="modal">Batal</x-button>
        <x-button type="submit" form="formTambahKategori" icon="bi-plus-lg">Tambah Kategori</x-button>
    </x-slot:footer>
</x-modal>

{{-- Ubah --}}
<x-modal id="modalUbahKategori" title="Ubah Kategori" icon="bi-pencil-square">
    <form method="POST" id="formUbahKategori" data-confirm="Simpan perubahan kategori ini?">
        @csrf @method('PUT')
        <div class="row g-3">
            <div class="col-8">
                <label class="form-label required" for="kp-u-label">Nama kategori</label>
                <input type="text" name="label" id="kp-u-label" class="form-control" maxlength="60" required>
            </div>
            <div class="col-4">
                <label class="form-label required" for="kp-u-urutan">Urutan</label>
                <input type="number" name="urutan" id="kp-u-urutan" class="form-control" min="0" max="9999" required>
            </div>
            <div class="col-md-6">
                <label class="form-label required" for="kp-u-ikon">Ikon</label>
                <input type="text" name="ikon" id="kp-u-ikon" class="form-control" maxlength="40" required>
            </div>
            <div class="col-md-6">
                <label class="form-label required" for="kp-u-badge">Warna</label>
                <select name="badge" id="kp-u-badge" class="form-select" required>
                    @foreach (\App\Models\KategoriPengumuman::WARNA as $kelas => $nama)<option value="{{ $kelas }}">{{ $nama }}</option>@endforeach
                </select>
            </div>
        </div>
    </form>
    <x-slot:footer>
        <x-button variant="secondary" data-bs-dismiss="modal">Batal</x-button>
        <x-button type="submit" form="formUbahKategori" icon="bi-check-lg">Simpan</x-button>
    </x-slot:footer>
</x-modal>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        const form = document.getElementById('formUbahKategori');
        document.getElementById('modalUbahKategori').addEventListener('show.bs.modal', function (e) {
            const d = e.relatedTarget?.dataset;
            if (!d) return;
            form.action = d.url;
            form.label.value = d.label;
            form.ikon.value = d.ikon;
            form.badge.value = d.badge;
            form.urutan.value = d.urutan;
        });
    });
</script>
@endsection
