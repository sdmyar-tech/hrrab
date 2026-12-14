{{-- Tombol "Ekspor Rekap" (rincian per pegawai) — dipasang di slot ekspor bilah filter, bersebelahan dengan "Ekspor Excel".
     Param (berawalan "ekspor" agar tidak tertimpa variabel halaman):
       $eksporRoute  rute unduhan.
       $eksporJenis  (opsional) [kode => label] pilihan jenis rekap, mis. cuti tahunan / besar. Dikirim sebagai ?rekap_jenis=.
       $eksporTahun  (opsional) daftar tahun yang tersedia di data (terbaru dulu). Dikirim sebagai ?tahun=.
     Tanpa jenis & tahun → tombol langsung unduh. Filter halaman yang sedang aktif ikut terbawa (hidden). --}}
@php
    $eksporJenis = $eksporJenis ?? null;
    $eksporTahun = $eksporTahun ?? null;
    $eksporAda = $eksporJenis || $eksporTahun;
    $eksporBawa = collect(request()->except(['page', 'tahun', 'rekap_jenis']))->filter(fn ($v) => is_scalar($v) && (string) $v !== '');
@endphp
@if (! $eksporAda)
    <a href="{{ route($eksporRoute, $eksporBawa->all()) }}" class="btn btn-outline-secondary btn-ekspor text-nowrap"
        title="Unduh Excel rekap per pegawai: tiap lembur yang disetujui beserta total jam (sesuai filter aktif)">
        <i class="bi bi-person-lines-fill" aria-hidden="true"></i>Ekspor Rekap
    </a>
@else
    <div class="dropdown d-inline-block">
        <button type="button" class="btn btn-outline-secondary btn-ekspor text-nowrap dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside"
            data-bs-popper-config='{"strategy":"fixed"}' aria-expanded="false" title="Unduh Excel rekap per pegawai: pilih jenis dan tahun">
            <i class="bi bi-person-lines-fill" aria-hidden="true"></i>Ekspor Rekap
        </button>
        <form method="GET" action="{{ route($eksporRoute) }}" class="dropdown-menu dropdown-menu-end p-3" style="min-width: 17rem;">
            @foreach ($eksporBawa as $nama => $nilai)<input type="hidden" name="{{ $nama }}" value="{{ $nilai }}">@endforeach
            <p class="small text-muted mb-2">Rekap pengajuan yang <strong>disetujui</strong>, dirinci per pegawai.</p>
            @if ($eksporJenis)
                <label class="form-label small fw-semibold mb-1" for="rekapJenis{{ md5($eksporRoute) }}">Jenis</label>
                <select name="rekap_jenis" id="rekapJenis{{ md5($eksporRoute) }}" class="form-select form-select-sm mb-2">
                    @foreach ($eksporJenis as $kode => $label)<option value="{{ $kode }}">{{ $label }}</option>@endforeach
                </select>
            @endif
            @if ($eksporTahun)
                <label class="form-label small fw-semibold mb-1" for="rekapTahun{{ md5($eksporRoute) }}">Tahun</label>
                <select name="tahun" id="rekapTahun{{ md5($eksporRoute) }}" class="form-select form-select-sm mb-3">
                    @foreach ($eksporTahun as $t)<option value="{{ $t }}">{{ $t }}</option>@endforeach
                </select>
            @endif
            <button type="submit" class="btn btn-primary btn-sm w-100"><i class="bi bi-file-earmark-arrow-down me-1" aria-hidden="true"></i>Unduh Rekap</button>
        </form>
    </div>
@endif
