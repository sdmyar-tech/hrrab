{{--
    Bilah filter daftar (Batch 4): cari + saringan (pilihan/chip/tanggal/urutan) + ringkasan jumlah + Reset filter.
    Dipasang paling atas di dalam <x-card :padding="false">, tepat sebelum <x-table>.

    Mode konfigurasi (disarankan): <x-filter-bar :filter="$filter" :count="$daftar->total()" unit="pengajuan" /> — $filter = App\Support\FilterDaftar;
        slot opsional: chips, summary, hidden. Kontrol dipasang otomatis & dikirim lewat [data-kirim-otomatis].
    Server (form GET; cari dikirim otomatis setelah berhenti mengetik ±1,5 dtk atau lewat Enter):
        <x-filter-bar :action="route('admin.pegawai.index')" id="filterPegawai" search="Cari pegawai, contoh: Siti"
            :count="$pegawais->total()" unit="pegawai" :filtered="$adaFilter" :reset="route('admin.pegawai.index')">
            <select name="status" class="form-select form-select-sm" data-kirim-otomatis>…</select>
        </x-filter-bar>
    Klien (tanpa muat ulang, baris [data-cari] di dalam target):
        <x-filter-bar target="#daftar-unit" search="Cari unit, contoh: TK" :count="$unit->count()" unit="unit" />
    Slot opsional: chips (baris chip saring cepat), hidden (input tersembunyi), summary (isi tambahan di baris ringkasan),
    ekspor (tombol unduh Excel di ujung kanan baris ringkasan, tepat di atas tabel — bukan di kepala halaman).
    search-id: id kotak cari (untuk skrip halaman sendiri; tanpa target maka tidak memakai data-saring global).
--}}
@props([
    'action' => null,
    'id' => null,
    'search' => null,
    'searchLabel' => null,
    'searchName' => 'q',
    'searchId' => null,
    'target' => null,
    'count' => null,
    'unit' => 'data',
    'filtered' => false,
    'reset' => null,
    'filter' => null,
    'perHalaman' => true,
])
@php
    // Mode konfigurasi: seluruh bilah dirakit dari objek App\Support\FilterDaftar (definisi yang sama dengan penyaring query).
    $data = $filter?->untukTampilan();
    if ($filter) {
        $action = $action ?? request()->url();
        $id = $id ?? 'filterDaftar';
        $search = $data['cari']['placeholder'] ?? null;
        $searchLabel = $data['cari']['label'] ?? null;
        $searchName = $data['cari']['nama'] ?? 'q';
        $filtered = $filter->adaFilter();
        $reset = $filter->urlReset();
    }
    $tag = $action ? 'form' : 'div';
    $kataCari = $action ? (string) request($searchName) : '';
@endphp
<{{ $tag }} {{ $attributes->merge(['class' => 'hr-filter-bar' . ($action ? ' panel-filter' : '')]) }}
    @if ($action) action="{{ $action }}" method="GET" role="search" @endif @if ($id) id="{{ $id }}" @endif>
    {{ $hidden ?? '' }}
    @if ($filter)
        @foreach ($data['pertahankan'] as $namaTetap => $nilaiTetap)<input type="hidden" name="{{ $namaTetap }}" value="{{ $nilaiTetap }}">@endforeach
    @endif
    @if ($search || $filter || trim($slot) !== '')
        <div class="hr-filter-bar-baris">
            @if ($search)
                <div class="input-group input-group-sm hr-filter-cari">
                    <span class="input-group-text"><i class="bi bi-search" aria-hidden="true"></i></span>
                    <input type="search" class="form-control" placeholder="{{ $search }}" aria-label="{{ $searchLabel ?? $search }}"
                        title="{{ $searchLabel ?? $search }}" autocomplete="off" @if ($searchId) id="{{ $searchId }}" @endif
                        @if ($action) name="{{ $searchName }}" value="{{ $kataCari }}" data-cari-otomatis @elseif ($target) data-saring="{{ $target }}" @endif>
                    @if ($action)<button type="submit" class="btn btn-outline-secondary" data-tombol-cari title="Cari (atau tekan Enter)">Cari</button>@endif
                </div>
            @endif
            @if ($filter)
                @foreach ($data['kontrol'] as $k)
                    @if ($k['tipe'] === 'pilihan')
                        <select name="{{ $k['nama'] }}" class="form-select form-select-sm" aria-label="Saring {{ mb_strtolower($k['label']) }}" data-kirim-otomatis>
                            @unless ($k['bawaan'] ?? null)<option value="">Semua {{ mb_strtolower($k['label']) }}</option>@endunless
                            @foreach ($k['opsi'] as $nilaiOpsi => $teksOpsi)<option value="{{ $nilaiOpsi }}" @selected($k['nilai'] === (string) $nilaiOpsi)>{{ $teksOpsi }}</option>@endforeach
                        </select>
                    @elseif ($k['tipe'] === 'bulan')
                        <div class="input-group input-group-sm filter-bulan">
                            <span class="input-group-text"><i class="bi bi-calendar3" aria-hidden="true"></i><span class="ms-1">{{ $k['label'] }}</span></span>
                            <input type="month" name="{{ $k['nama'] }}" class="form-control" value="{{ $k['nilai'] }}" data-kirim-tanggal aria-label="{{ $k['label'] }}">
                        </div>
                    @else
                        @include('partials.filter-tanggal', ['tanggalLabel' => $k['label'], 'tanggalNama' => $k['nama'] === 'tanggal' ? null : $k['nama'], 'tanggalForm' => $id])
                    @endif
                @endforeach
            @endif
            {{ $slot }}
            @if ($filter && $data['urut'])
                @include('partials.urut', ['urutOpsi' => $data['urut']['urutOpsi'], 'urutAktif' => $data['urut']['urutAktif'], 'urutForm' => $id])
            @endif
            @if ($filter && $perHalaman)
                <select name="per_page" class="form-select form-select-sm w-auto" aria-label="Jumlah baris per halaman" title="Jumlah baris per halaman" data-kirim-otomatis>
                    @foreach ($data['pilihanPerHalaman'] as $n)<option value="{{ $n }}" @selected($data['perHalaman'] === $n)>{{ $n }} / halaman</option>@endforeach
                </select>
            @endif
        </div>
    @endif
    @isset($chips)
        <div class="hr-filter-bar-chips" role="group" aria-label="Saring cepat">{{ $chips }}</div>
    @endisset
    @if ($count !== null || isset($summary) || isset($ekspor))
        <div class="hr-filter-bar-ringkas">
            @if ($count !== null)
                <p class="hr-filter-bar-jumlah" aria-live="polite">
                    @if ($target)
                        <strong data-saring-jumlah="{{ $target }}">{{ number_format($count, 0, ',', '.') }}</strong> dari {{ number_format($count, 0, ',', '.') }} {{ $unit }}
                    @else
                        <strong>{{ number_format($count, 0, ',', '.') }}</strong> {{ $unit }}{{ $filtered ? ' ditemukan' : '' }}
                        @if ($kataCari !== '') untuk "<strong>{{ $kataCari }}</strong>" @endif
                    @endif
                </p>
            @endif
            {{ $summary ?? '' }}
            @if ($filter && $filter->hanyaTugas())
                <p class="small text-muted mb-0">
                    <i class="bi bi-funnel" aria-hidden="true"></i> Hanya yang menunggu tindakan Anda ·
                    <a href="{{ request()->fullUrlWithQuery(['status' => \App\Support\FilterDaftar::SEMUA, 'page' => null]) }}">Tampilkan semua</a>
                </p>
            @endif
            @if ($filtered && $reset)
                <a href="{{ $reset }}" class="btn btn-ghost btn-sm hr-filter-reset"><i class="bi bi-x-circle" aria-hidden="true"></i>Reset filter</a>
            @endif
            @isset($ekspor)<div class="hr-filter-bar-ekspor">{{ $ekspor }}</div>@endisset
        </div>
    @endif
</{{ $tag }}>
