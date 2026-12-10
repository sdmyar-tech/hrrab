{{--
    Keputusan akhir evaluasi kontrak (Kepala SDM; GM untuk Kepala SDM). $e = EvaluasiKontrak, $form = id form pemilik
    (atribut form="…", untuk input yang ditaruh di luar <form>-nya) atau null bila berada di dalam form.
    Jadwal TTD & catatan boleh dikosongkan (jadwal bisa diatur setelahnya). Kotak [data-isian-keputusan] diatur
    skrip di show.blade.php: [data-jika] / [data-jika-bukan] tampil sesuai keputusan.
--}}
@php
    use App\Models\EvaluasiKontrak as EK;
    $ttdAwal = old('ttd_jadwal', $e->ttd_jadwal?->format('Y-m-d\TH:i'));
    $lamaOpsi = collect(EK::LAMA_BULAN)->mapWithKeys(fn ($bln) => [$bln => $bln . ' bulan'])->all();
    $bukaTambahan = $ttdAwal || $e->catatan_sdm || old('catatan_sdm') || $errors->hasAny(['ttd_jadwal', 'ttd_lokasi', 'catatan_sdm']);
@endphp
<div class="row g-3" data-isian-keputusan>
    <div class="col-md-6">
        <x-select name="keputusan" :id="'keputusan-' . $e->id" label="Keputusan Akhir" :options="EK::PILIHAN" :selected="$e->keputusan"
            placeholder="Pilih keputusan akhir" required :form="$form" data-keputusan field-class="mb-0" />
    </div>
    <div class="col-md-6" data-jika="perpanjang">
        <x-select name="keputusan_lama_bulan" :id="'lama-' . $e->id" label="Lanjut Kontrak Selama" :options="$lamaOpsi"
            :selected="$e->keputusan_lama_bulan ?? $e->lama_bulan ?? 12" :form="$form" field-class="mb-0" />
    </div>

    <div class="col-12">
        <details class="ek-ttd" @if ($bukaTambahan) open @endif>
            <summary class="fw-semibold"><i class="bi bi-calendar-check me-1" aria-hidden="true"></i>Jadwal tanda tangan kontrak &amp; catatan (opsional)</summary>
            <div class="row g-3 mt-1">
                <div class="col-md-6" data-jika-bukan="tidak">
                    <x-input type="datetime-local" name="ttd_jadwal" :id="'ttd-jadwal-' . $e->id" label="Tanggal & Jam TTD" :value="$ttdAwal"
                        :form="$form" field-class="mb-0" />
                </div>
                <div class="col-md-6" data-jika-bukan="tidak">
                    <x-input name="ttd_lokasi" :id="'ttd-lokasi-' . $e->id" label="Lokasi TTD" icon="bi-geo-alt" maxlength="150"
                        :value="$e->ttd_lokasi ?? EK::TTD_LOKASI_BAWAAN" placeholder="Tempat tanda tangan, contoh: Ruangan SDM"
                        :form="$form" data-lokasi-peta field-class="mb-0" />
                </div>
                <div class="col-12">
                    <x-textarea name="catatan_sdm" :id="'catatan-sdm-' . $e->id" label="Catatan Keputusan" rows="2" maxlength="1000" :value="$e->catatan_sdm"
                        placeholder="Contoh: kinerja di bawah target" :form="$form" field-class="mb-0" />
                </div>
            </div>
        </details>
    </div>
</div>
