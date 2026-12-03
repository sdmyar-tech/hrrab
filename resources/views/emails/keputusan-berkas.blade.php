<x-mail::message>
# Halo, {{ $nama }}

@foreach ($paragraf as $p)
{{ $p }}

@endforeach
@if ($tautan)
<x-mail::button :url="$tautan">
Lihat Lamaran Saya
</x-mail::button>
@endif

Salam hangat,<br>
Tim Rekrutmen {{ config('app.lembaga') }}
</x-mail::message>
