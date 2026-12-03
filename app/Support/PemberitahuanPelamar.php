<?php

namespace App\Support;

use App\Mail\KeputusanBerkasMail;
use App\Models\Lamaran;
use App\Models\PemberitahuanLamaran as Catatan;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Pemberitahuan hasil verifikasi berkas (diterima / ditolak) ke pelamar lewat EMAIL dan WHATSAPP pribadi
 * yang didaftarkan saat melamar. Tiap saluran dicatat di pemberitahuan_lamarans; kegagalan tidak membatalkan verifikasi.
 * WhatsApp otomatis memakai gateway Fonnte bila FONNTE_TOKEN diisi; bila tidak, admin memakai tautan wa.me (kirim manual).
 */
final class PemberitahuanPelamar
{
    /** Jenis pemberitahuan menurut keadaan lamaran sekarang; null bila verifikasi belum diputuskan. */
    public static function jenisSaatIni(Lamaran $lamaran): ?string
    {
        if ($lamaran->isMenungguVerifikasi() || $lamaran->diverifikasi_pada === null) {
            return null;
        }

        return $lamaran->keputusan === Lamaran::KEPUTUSAN_TOLAK_ADMIN && $lamaran->status === Lamaran::STATUS_DITOLAK
            ? Catatan::JENIS_DITOLAK
            : Catatan::JENIS_DITERIMA;
    }

    /**
     * Kirim lewat semua saluran dan catat hasilnya.
     *
     * @return Collection<int, Catatan>
     */
    public static function kirim(Lamaran $lamaran, string $jenis, ?User $oleh = null): Collection
    {
        $lamaran->loadMissing(['dataPelamar', 'dataPegawai', 'lowongan']);
        $orang = $lamaran->dataPelamar ?? $lamaran->dataPegawai;
        $isi = self::pesan($lamaran, $jenis);
        $teksWa = self::teksWhatsApp($isi);

        return collect([
            self::kirimEmail($lamaran, $jenis, $orang?->email, $isi, $oleh),
            self::kirimWhatsApp($lamaran, $jenis, $orang?->no_hp, $teksWa, $oleh),
        ]);
    }

    /** @return array{judul: string, nama: string, paragraf: list<string>, tautan: ?string} */
    public static function pesan(Lamaran $lamaran, string $jenis): array
    {
        $nama = $lamaran->namaKandidat() ?: 'Pelamar';
        $posisi = $lamaran->judulPosisi() ?: 'posisi yang Anda lamar';
        $bagian = $lamaran->unitKerjaTujuan();
        $lembaga = config('app.lembaga');
        $untuk = $posisi . ($bagian ? " ({$bagian})" : '');
        $tautan = $lamaran->data_pegawai_id ? null : route('pelamar.lamaran.show', $lamaran);

        if ($jenis === Catatan::JENIS_DITERIMA) {
            return [
                'judul' => "Berkas lamaran Anda lolos verifikasi — {$posisi}",
                'nama' => $nama,
                'paragraf' => [
                    "Terima kasih telah melamar sebagai {$untuk} di {$lembaga}.",
                    'Kabar baik: berkas dan data lamaran Anda sudah kami periksa dan dinyatakan LENGKAP (lolos verifikasi).',
                    'Tahap berikutnya adalah Interview 1. Jadwalnya akan kami sampaikan lewat email, WhatsApp, dan halaman Lamaran Saya. Mohon pastikan email dan nomor WhatsApp Anda tetap aktif.',
                ],
                'tautan' => $tautan,
            ];
        }

        $alasan = trim((string) $lamaran->catatan_admin);

        return [
            'judul' => "Hasil verifikasi berkas lamaran — {$posisi}",
            'nama' => $nama,
            'paragraf' => array_values(array_filter([
                "Terima kasih telah melamar sebagai {$untuk} di {$lembaga}.",
                'Setelah berkas Anda kami periksa, mohon maaf, lamaran Anda belum dapat dilanjutkan ke tahap berikutnya.',
                $alasan !== '' ? "Alasan: {$alasan}" : null,
                'Anda dapat melengkapi data lalu melamar kembali pada lowongan yang masih dibuka. Terima kasih atas minat dan waktu Anda.',
            ])),
            'tautan' => $tautan,
        ];
    }

    /** Teks WhatsApp dari isi pesan (judul tebal, paragraf per baris, tautan di akhir). */
    public static function teksWhatsApp(array $isi): string
    {
        $baris = ["Halo, {$isi['nama']}.", '', '*' . $isi['judul'] . '*', ''];
        foreach ($isi['paragraf'] as $p) {
            $baris[] = $p;
            $baris[] = '';
        }
        if ($isi['tautan']) {
            $baris[] = 'Pantau lamaran Anda: ' . $isi['tautan'];
            $baris[] = '';
        }
        $baris[] = 'Salam hangat,';
        $baris[] = 'Tim Rekrutmen ' . config('app.lembaga');

        return implode("\n", $baris);
    }

    /** Tautan wa.me berisi pesan siap kirim (cadangan bila gateway belum diatur / pesan otomatis gagal); null bila nomor tidak valid. */
    public static function tautanWhatsApp(Lamaran $lamaran, string $jenis): ?string
    {
        $lamaran->loadMissing(['dataPelamar', 'dataPegawai', 'lowongan']);
        $nomor = NomorHp::keWhatsApp(($lamaran->dataPelamar ?? $lamaran->dataPegawai)?->no_hp);

        return $nomor ? 'https://wa.me/' . $nomor . '?text=' . rawurlencode(self::teksWhatsApp(self::pesan($lamaran, $jenis))) : null;
    }

    /** Ringkasan satu kalimat untuk pesan sukses setelah verifikasi. */
    public static function ringkasan(Collection $hasil): string
    {
        $bagian = $hasil->map(fn (Catatan $c) => $c->saluranLabel() . ' ' . Str::lower($c->statusLabel()))->implode(', ');

        return 'Pemberitahuan ke pelamar: ' . $bagian . '.';
    }

    private static function kirimEmail(Lamaran $lamaran, string $jenis, ?string $email, array $isi, ?User $oleh): Catatan
    {
        $email = trim((string) $email);
        $status = Catatan::STATUS_TERKIRIM;
        $galat = null;

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            [$status, $galat] = [Catatan::STATUS_GAGAL, 'Email pelamar kosong atau tidak valid.'];
        } else {
            try {
                Mail::to($email)->send(new KeputusanBerkasMail($isi['judul'], $isi['nama'], $isi['paragraf'], $isi['tautan']));
            } catch (\Throwable $e) {
                Log::warning('Email keputusan berkas gagal: ' . $e->getMessage());
                [$status, $galat] = [Catatan::STATUS_GAGAL, Str::limit($e->getMessage(), 450)];
            }
        }

        return self::catat($lamaran, $jenis, Catatan::SALURAN_EMAIL, $email ?: null, $status, $isi['judul'] . "\n\n" . implode("\n\n", $isi['paragraf']), $galat, $oleh);
    }

    private static function kirimWhatsApp(Lamaran $lamaran, string $jenis, ?string $noHp, string $teks, ?User $oleh): Catatan
    {
        $nomor = NomorHp::keWhatsApp($noHp);
        $token = config('services.whatsapp.token');
        $status = Catatan::STATUS_TERKIRIM;
        $galat = null;

        if ($nomor === null) {
            [$status, $galat] = [Catatan::STATUS_GAGAL, 'Nomor WhatsApp pelamar kosong atau tidak valid.'];
        } elseif (blank($token)) {
            [$status, $galat] = [Catatan::STATUS_BELUM, 'Gateway WhatsApp belum diatur (FONNTE_TOKEN). Kirim manual lewat tombol WhatsApp.'];
        } else {
            try {
                $respons = Http::withHeaders(['Authorization' => $token])->timeout(15)->asForm()
                    ->post(config('services.whatsapp.url'), ['target' => $nomor, 'message' => $teks, 'countryCode' => '62']);
                if (! $respons->successful() || $respons->json('status') !== true) {
                    [$status, $galat] = [Catatan::STATUS_GAGAL, Str::limit((string) ($respons->json('reason') ?: 'Gateway WhatsApp menolak pesan (HTTP ' . $respons->status() . ').'), 450)];
                }
            } catch (\Throwable $e) {
                Log::warning('WhatsApp keputusan berkas gagal: ' . $e->getMessage());
                [$status, $galat] = [Catatan::STATUS_GAGAL, 'Gateway WhatsApp tidak terjangkau. Coba lagi atau kirim manual.'];
            }
        }

        return self::catat($lamaran, $jenis, Catatan::SALURAN_WHATSAPP, $nomor ?? ($noHp ?: null), $status, $teks, $galat, $oleh);
    }

    private static function catat(Lamaran $lamaran, string $jenis, string $saluran, ?string $tujuan, string $status, string $pesan, ?string $galat, ?User $oleh): Catatan
    {
        return Catatan::create([
            'lamaran_id' => $lamaran->id, 'jenis' => $jenis, 'saluran' => $saluran, 'tujuan' => $tujuan ? Str::limit($tujuan, 150, '') : null,
            'status' => $status, 'pesan' => $pesan, 'galat' => $galat, 'dikirim_oleh' => $oleh?->id,
        ]);
    }
}
