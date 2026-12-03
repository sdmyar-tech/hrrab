{{-- Teks manual: tampil biasa (tidak bisa diklik). Dipilih dari peta / link: ada tautan "Maps" / "Buka". Lihat App\Support\Lokasi. --}}
@if (filled($lokasi ?? null))
    @php
        $tautan = \App\Support\Lokasi::url($lokasi);
        $online = \App\Support\Lokasi::isLinkOnline($lokasi);
    @endphp
    <span class="lokasi-teks">
        @unless ($tanpaIkon ?? false)<i class="bi {{ $online ? 'bi-camera-video' : 'bi-geo-alt' }} me-1 text-muted" aria-hidden="true"></i>@endunless{{ \App\Support\Lokasi::label($lokasi) }}
        @if ($tautan)
            <a href="{{ $tautan }}" target="_blank" rel="noopener noreferrer" class="ms-1 small text-nowrap position-relative" style="z-index: 2;"
                title="{{ $online ? 'Buka link' : 'Buka di Google Maps' }}">
                <i class="bi {{ $online ? 'bi-box-arrow-up-right' : 'bi-map' }}" aria-hidden="true"></i> {{ $online ? 'Buka' : 'Maps' }}
            </a>
        @endif
    </span>
@endif
