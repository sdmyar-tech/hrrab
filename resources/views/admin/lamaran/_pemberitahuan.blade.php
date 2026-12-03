{{--
    Pemberitahuan hasil verifikasi berkas ke pelamar (email + WhatsApp yang didaftarkan saat melamar).
    Tampil setelah verifikasi diputuskan. Kirim ulang = coba lagi semua saluran; "Kirim lewat WhatsApp" = buka WhatsApp dengan pesan terisi
    (cadangan bila gateway belum diatur). Lihat App\Support\PemberitahuanPelamar.
--}}
@php
    $PP = \App\Support\PemberitahuanPelamar::class;
    $jenisPemberitahuan = $PP::jenisSaatIni($lamaran);
    $riwayatPemberitahuan = $jenisPemberitahuan ? $lamaran->pemberitahuans->where('jenis', $jenisPemberitahuan)->take(6) : collect();
    $tautanWa = $jenisPemberitahuan ? $PP::tautanWhatsApp($lamaran, $jenisPemberitahuan) : null;
@endphp
@if ($jenisPemberitahuan)
    <section class="mt-4 pt-3 border-top" aria-labelledby="judul-pemberitahuan">
        <h3 class="hr-subbagian-judul" id="judul-pemberitahuan"><i class="bi bi-send-check" aria-hidden="true"></i> Pemberitahuan ke Pelamar</h3>
        <p class="small text-muted mt-1 mb-2">
            Berkas {{ $jenisPemberitahuan === \App\Models\PemberitahuanLamaran::JENIS_DITOLAK ? 'ditolak' : 'diterima' }} — kabar dikirim ke email dan WhatsApp yang didaftarkan pelamar saat melamar.
        </p>
        @forelse ($riwayatPemberitahuan as $p)
            <div class="d-flex flex-wrap align-items-center gap-2 small mb-1">
                <strong>{{ $p->saluranLabel() }}</strong>
                <span class="text-muted text-break">{{ $p->tujuan ?? 'tidak ada tujuan' }}</span>
                <x-badge :tone="$p->statusTone()">{{ $p->statusLabel() }}</x-badge>
                <span class="text-muted">{{ $p->created_at->translatedFormat('d M Y H:i') }}</span>
            </div>
            @if ($p->galat && $p->status !== \App\Models\PemberitahuanLamaran::STATUS_TERKIRIM)
                <div class="small text-muted mb-1 ms-1"><i class="bi bi-info-circle" aria-hidden="true"></i> {{ $p->galat }}</div>
            @endif
        @empty
            <p class="small text-muted mb-2">Belum ada pemberitahuan tercatat (mis. verifikasi dilakukan sebelum fitur ini ada).</p>
        @endforelse
        <div class="d-flex flex-wrap gap-2 mt-2">
            <form action="{{ route('admin.lamaran.pemberitahuan.kirim-ulang', $lamaran) }}" method="POST"
                data-confirm="Kirim ulang pemberitahuan hasil verifikasi ke email dan WhatsApp pelamar?">
                @csrf
                <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Kirim ulang</button>
            </form>
            @if ($tautanWa)
                <a href="{{ $tautanWa }}" target="_blank" rel="noopener noreferrer" class="btn btn-sm btn-outline-success">
                    <i class="bi bi-whatsapp" aria-hidden="true"></i> Kirim lewat WhatsApp
                </a>
            @else
                <span class="small text-muted align-self-center">Nomor WhatsApp pelamar kosong atau tidak valid.</span>
            @endif
        </div>
    </section>
@endif
