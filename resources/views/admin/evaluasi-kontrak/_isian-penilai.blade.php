{{--
    Bagian penilai (kepala bagian) setelah skor 1–4: kelebihan, kekurangan, rekomendasi, dan usulan naik gaji.
    $e = EvaluasiKontrak, $satuLangkah = penilai sekaligus pemutus (rekomendasi tidak ditanya: keputusannya diisi di bawah).
--}}
@php
    use App\Models\EvaluasiKontrak as EK;
    $lamaOpsi = collect(EK::LAMA_BULAN)->mapWithKeys(fn ($bln) => [$bln => $bln . ' bulan'])->all();
@endphp
<div class="row g-3" data-isian-keputusan>
    <div class="col-md-6">
        <x-textarea name="kelebihan" id="kelebihan" label="Kelebihan Pegawai" required rows="3" maxlength="1000" :value="$e->kelebihan"
            placeholder="Contoh: teliti, cepat tanggap, mudah bekerja sama" field-class="mb-0" />
    </div>
    <div class="col-md-6">
        <x-textarea name="kekurangan" id="kekurangan" label="Kekurangan Pegawai" required rows="3" maxlength="1000" :value="$e->kekurangan"
            placeholder="Contoh: sering terlambat, kurang berinisiatif" field-class="mb-0" />
    </div>

    @unless ($satuLangkah)
        <div class="col-md-6">
            <x-select name="rekomendasi" id="rekomendasi" label="Rekomendasi Kontrak" :options="EK::PILIHAN" :selected="$e->rekomendasi"
                placeholder="Pilih rekomendasi" required data-keputusan field-class="mb-0" />
        </div>
        <div class="col-md-6" data-jika="perpanjang">
            <x-select name="lama_bulan" id="lama-rekomendasi" label="Lanjut Kontrak Selama" :options="$lamaOpsi"
                :selected="$e->lama_bulan ?? 12" field-class="mb-0" />
        </div>
    @endunless

    <div class="col-12" data-jika-bukan="tidak">
        <div class="form-check form-switch mb-0">
            <input class="form-check-input" type="checkbox" role="switch" name="naik_gaji" id="naik-gaji" value="1"
                @checked(old('naik_gaji', $e->naik_gaji)) data-naik>
            <label class="form-check-label fw-semibold" for="naik-gaji">Direkomendasikan naik gaji</label>
        </div>
        <fieldset class="hr-field mb-0 mt-2" data-naik-isi>
            <legend class="form-label">Kisaran kenaikan per bulan <span class="hr-field-opsional">(besar kenaikannya, bukan total gaji)</span></legend>
            <div class="row g-2">
                @foreach (['naik_gaji_min' => ['Dari', $e->naik_gaji_min ?? 0], 'naik_gaji_nominal' => ['Sampai', $e->naik_gaji_nominal]] as $isian => [$labelIsian, $tersimpan])
                    <div class="col-sm-6">
                        <div class="input-group">
                            <label class="input-group-text" for="{{ $isian }}">{{ $labelIsian }} Rp</label>
                            <input type="text" inputmode="numeric" name="{{ $isian }}" id="{{ $isian }}" data-rupiah
                                class="form-control @error($isian) is-invalid @enderror" placeholder="{{ $isian === 'naik_gaji_min' ? '0' : 'Contoh: 500.000' }}"
                                value="{{ old($isian, $tersimpan === null ? '' : number_format($tersimpan, 0, ',', '.')) }}">
                        </div>
                    </div>
                @endforeach
            </div>
            @if ($errors->hasAny(['naik_gaji_min', 'naik_gaji_nominal']))
                <div class="invalid-feedback d-block"><i class="bi bi-exclamation-circle" aria-hidden="true"></i> {{ $errors->first('naik_gaji_min') ?: $errors->first('naik_gaji_nominal') }}</div>
            @else
                <div class="form-text">Hanya usulan; tidak mengubah data penggajian.</div>
            @endif
        </fieldset>
    </div>
</div>
