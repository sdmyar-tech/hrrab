{{-- Tombol "Ekspor Rekap" (rincian per pegawai) — dipasang di slot ekspor bilah filter, bersebelahan dengan "Ekspor Excel".
     Param (berawalan "ekspor" agar tidak tertimpa variabel halaman):
       $eksporRoute  rute unduhan.
       $eksporJenis  (opsional) [kode => label] jenis rekap, mis. cuti tahunan / besar. Dikirim sebagai ?rekap_jenis=.
       $eksporTahun  (opsional, bersama $eksporJenis) [kode => [tahun, …]] tahun yang punya data tiap jenis (terbaru dulu). Dikirim sebagai ?tahun=.
     Tanpa jenis → tombol langsung unduh. Cara kerja: klik tombol → daftar jenis (menempel di bawah tombol) → klik jenis → daftar
     tahun → klik tahun → file terunduh. Filter halaman yang sedang aktif ikut terbawa di tautan. --}}
@php
    $eksporJenis = $eksporJenis ?? null;
    $eksporTahun = $eksporTahun ?? [];
    $eksporBawa = collect(request()->except(['page', 'tahun', 'rekap_jenis']))->filter(fn ($v) => is_scalar($v) && (string) $v !== '')->all();
@endphp
@if (! $eksporJenis)
    <a href="{{ route($eksporRoute, $eksporBawa) }}" class="btn btn-outline-secondary btn-ekspor text-nowrap"
        title="Unduh Excel rekap per pegawai: tiap kejadian yang disetujui beserta total (sesuai filter aktif)">
        <i class="bi bi-person-lines-fill" aria-hidden="true"></i>Ekspor Rekap
    </a>
@else
    <div class="dropdown d-inline-block hr-rekap">
        <button type="button" class="btn btn-outline-secondary btn-ekspor text-nowrap dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside"
            aria-expanded="false" title="Unduh Excel rekap per pegawai: pilih jenis, lalu tahun">
            <i class="bi bi-person-lines-fill" aria-hidden="true"></i>Ekspor Rekap
        </button>
        <div class="dropdown-menu dropdown-menu-end hr-rekap-menu">
            {{-- Langkah 1: pilih jenis --}}
            <div data-rekap-panel="">
                <h6 class="dropdown-header">Pilih jenis rekap</h6>
                @foreach ($eksporJenis as $kode => $label)
                    <button type="button" class="dropdown-item" data-rekap-buka="{{ $kode }}">
                        <span>{{ $label }}</span><i class="bi bi-chevron-right" aria-hidden="true"></i>
                    </button>
                @endforeach
            </div>
            {{-- Langkah 2: pilih tahun (hanya tahun yang ada datanya) --}}
            @foreach ($eksporJenis as $kode => $label)
                <div data-rekap-panel="{{ $kode }}" hidden>
                    <button type="button" class="dropdown-item hr-rekap-kembali" data-rekap-kembali>
                        <i class="bi bi-chevron-left" aria-hidden="true"></i><span>Kembali</span>
                    </button>
                    <h6 class="dropdown-header">{{ $label }} · pilih tahun</h6>
                    @forelse ($eksporTahun[$kode] ?? [] as $t)
                        <a class="dropdown-item" href="{{ route($eksporRoute, array_merge($eksporBawa, ['rekap_jenis' => $kode, 'tahun' => $t])) }}" data-rekap-unduh>
                            <span>{{ $t }}</span><i class="bi bi-file-earmark-arrow-down" aria-hidden="true"></i>
                        </a>
                    @empty
                        <span class="dropdown-item-text small text-muted">Belum ada data disetujui.</span>
                    @endforelse
                </div>
            @endforeach
        </div>
    </div>
    @once
        <style>
            .hr-rekap-menu { min-width: 15rem; }
            .hr-rekap-menu .dropdown-item { display: flex; align-items: center; justify-content: space-between; gap: .75rem; }
            .hr-rekap-menu .dropdown-item > .bi { color: var(--admin-muted, #6b7280); }
            .hr-rekap-menu a.dropdown-item > .bi { color: #198754; }
            .hr-rekap-menu .hr-rekap-kembali { justify-content: flex-start; color: var(--admin-muted, #6b7280); }
            .hr-rekap-menu [data-rekap-panel][hidden] { display: none; }
        </style>
        <script>
            (function () {
                function tampil(menu, kode) {
                    menu.querySelectorAll('[data-rekap-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-rekap-panel') !== kode; });
                }
                document.addEventListener('click', function (e) {
                    var buka = e.target.closest('[data-rekap-buka]');
                    var kembali = e.target.closest('[data-rekap-kembali]');
                    var unduh = e.target.closest('[data-rekap-unduh]');
                    var menu = e.target.closest('.hr-rekap-menu');
                    if (!menu) return;
                    if (buka) { tampil(menu, buka.getAttribute('data-rekap-buka')); }
                    else if (kembali) { tampil(menu, ''); }
                    else if (unduh) {
                        // File terunduh tanpa pindah halaman, jadi daftar ditutup sendiri.
                        var tombol = menu.closest('.hr-rekap').querySelector('[data-bs-toggle="dropdown"]');
                        if (window.bootstrap && tombol) { window.bootstrap.Dropdown.getOrCreateInstance(tombol).hide(); }
                    }
                });
                // Tiap dibuka lagi mulai dari daftar jenis.
                document.addEventListener('hidden.bs.dropdown', function (e) {
                    var menu = e.target.closest && e.target.closest('.hr-rekap') && e.target.closest('.hr-rekap').querySelector('.hr-rekap-menu');
                    if (menu) tampil(menu, '');
                });
            })();
        </script>
    @endonce
@endif
