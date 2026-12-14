{{-- Ekspor rekap per pegawai: pilih tahun lewat menu. Filter aktif ikut terbawa (menentukan pegawai yang masuk rekap).
     Parameter berawalan "ekspor" agar tidak tertimpa variabel halaman. --}}
<div class="dropdown d-inline-block">
    <button type="button" class="btn btn-outline-secondary btn-ekspor text-nowrap dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"
        title="Unduh Excel rekap per pegawai untuk satu tahun">
        <i class="bi bi-person-lines-fill" aria-hidden="true"></i>Ekspor Rekap per Pegawai
    </button>
    <ul class="dropdown-menu dropdown-menu-end">
        <li><h6 class="dropdown-header">Rekap tahun</h6></li>
        @foreach (\App\Support\RekapPengajuanPegawai::pilihanTahun() as $eksporTahun)
            <li>
                <a class="dropdown-item" href="{{ route($eksporRoute, array_merge(request()->except('page', 'tahun'), ['tahun' => $eksporTahun])) }}">
                    <i class="bi bi-file-earmark-arrow-down me-1" aria-hidden="true"></i>{{ $eksporTahun }}
                </a>
            </li>
        @endforeach
    </ul>
</div>
