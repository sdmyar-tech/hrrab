<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu pemberitahuan ke pelamar lewat satu saluran (email / WhatsApp). Lihat App\Support\PemberitahuanPelamar. */
class PemberitahuanLamaran extends Model
{
    public const JENIS_DITERIMA = 'berkas_diterima';

    public const JENIS_DITOLAK = 'berkas_ditolak';

    public const SALURAN_EMAIL = 'email';

    public const SALURAN_WHATSAPP = 'whatsapp';

    public const STATUS_TERKIRIM = 'terkirim';

    public const STATUS_GAGAL = 'gagal';

    /** Belum terkirim otomatis (mis. gateway WhatsApp belum diatur) — bisa dikirim manual lewat tombol WhatsApp. */
    public const STATUS_BELUM = 'belum';

    protected $fillable = ['lamaran_id', 'jenis', 'saluran', 'tujuan', 'status', 'pesan', 'galat', 'dikirim_oleh'];

    public function lamaran(): BelongsTo
    {
        return $this->belongsTo(Lamaran::class);
    }

    public function pengirim(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dikirim_oleh');
    }

    public function saluranLabel(): string
    {
        return $this->saluran === self::SALURAN_EMAIL ? 'Email' : 'WhatsApp';
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_TERKIRIM => 'Terkirim',
            self::STATUS_GAGAL => 'Gagal',
            default => 'Belum terkirim',
        };
    }

    public function statusTone(): string
    {
        return match ($this->status) {
            self::STATUS_TERKIRIM => 'success',
            self::STATUS_GAGAL => 'danger',
            default => 'warning',
        };
    }
}
