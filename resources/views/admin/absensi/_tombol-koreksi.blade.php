{{--
    Tombol pembuka modal "Tetapkan Absen" (_koreksi) ber-atribut data-koreksi='{...}'. Param: $pegawai, $h.
    Bawaan: x-icon-button (kolom aksi tabel). Mode sel kalender: $kelasTombol + $isiTombol (HTML) + (opsional) $judulTombol, $labelTombol.
    Tanggal mendatang hanya untuk Admin; selain itu (mode ikon) diganti pengganti selebar tombol agar ikon antarbaris sejajar.
--}}
@php
    $a = $h['absensi'];
    $dataKoreksi = [
        'url' => route('admin.absensi.koreksi', $pegawai),
        'nama' => $pegawai->nama_lengkap,
        'tanggal' => $h['tanggal']->toDateString(),
        'label' => $h['tanggal']->translatedFormat('l, d F Y'),
        'jadwal' => $h['jadwal'] ? $h['jadwal']['masuk'] . '–' . $h['jadwal']['pulang'] : null,
        'status_kini' => $h['label'],
        'masuk' => $a?->jam_masuk ? substr($a->jam_masuk, 0, 5) : null,
        'keluar' => $a?->jam_keluar ? substr($a->jam_keluar, 0, 5) : null,
        'scan_masuk' => $h['scan_masuk'],
        'scan_keluar' => $h['scan_keluar'],
        'status' => $a?->status_manual,
        'alasan' => $a?->alasan_koreksi,
        'dikoreksi' => (bool) $a?->dikoreksi,
    ];
    $labelBawaan = 'Tetapkan absen ' . $pegawai->nama_lengkap . ' ' . $h['tanggal']->translatedFormat('d M');
@endphp
@if ($h['tanggal']->lte(now()) || auth()->user()->can('sistem.override'))
    @isset($isiTombol)
        <button type="button" class="{{ $kelasTombol ?? 'btn btn-outline-secondary btn-sm' }}" data-koreksi='@json($dataKoreksi)'
            title="{{ $judulTombol ?? $labelBawaan }}" aria-label="{{ $labelTombol ?? $labelBawaan }}">{!! $isiTombol !!}</button>
    @else
        <x-icon-button :icon="\App\Support\Absensi\TampilanAbsensi::IKON['koreksi']" label="Tetapkan absen" tone="primary"
            :aria-label="$labelBawaan" :data-koreksi="json_encode($dataKoreksi)" />
    @endisset
@elseif (! isset($isiTombol))
    <span class="hr-ikon-btn invisible" aria-hidden="true"></span>
@endif
