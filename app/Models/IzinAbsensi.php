<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * Kelonggaran absensi pada satu tanggal (mis. hujan deras → izin telat 60 menit).
 * Sasaran: satu pegawai, satu unit, atau semua pegawai (keduanya kosong).
 */
class IzinAbsensi extends Model
{
    use Concerns\DicatatLog;

    public const JENIS_TELAT = 'telat';

    public const JENIS_PULANG_CEPAT = 'pulang_cepat';

    public const JENIS = [
        self::JENIS_TELAT => 'Izin Telat',
        self::JENIS_PULANG_CEPAT => 'Izin Pulang Cepat',
    ];

    protected $fillable = ['tanggal', 'jenis', 'menit', 'jam_sampai', 'data_pegawai_id', 'unit_kerja', 'alasan', 'dibuat_oleh'];

    protected $casts = [
        'tanggal' => 'date',
        'menit' => 'integer',
    ];

    public function dataPegawai(): BelongsTo
    {
        return $this->belongsTo(DataPegawai::class);
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dibuat_oleh');
    }

    /** Dispensasi "sampai jam" tersedia setelah migrasinya dijalankan. */
    public static function bisaSampaiJam(): bool
    {
        return Schema::hasColumn('izin_absensis', 'jam_sampai');
    }

    /** "09:00" bila kelonggarannya berupa jam. */
    public function jamSampai(): ?string
    {
        return $this->jam_sampai ? substr($this->jam_sampai, 0, 5) : null;
    }

    /** Menit kelonggaran bagi pegawai dengan jam masuk $jamMasuk (menit sejak 00:00). */
    public function menitUntuk(int $jamMasuk): int
    {
        if (! $this->jam_sampai) {
            return (int) $this->menit;
        }
        [$jam, $menit] = array_map('intval', explode(':', $this->jam_sampai));

        return max(0, $jam * 60 + $menit - $jamMasuk);
    }

    /** "sampai 09:00" atau "60 menit". */
    public function kelonggaranLabel(): string
    {
        return $this->jam_sampai ? 'sampai ' . $this->jamSampai() : $this->menit . ' menit';
    }

    public function sasaranLabel(): string
    {
        return $this->dataPegawai?->nama_lengkap ?? ($this->unit_kerja ? 'Bagian ' . $this->unit_kerja : 'Semua pegawai');
    }

    public function berlakuUntuk(int $pegawaiId, ?string $unit): bool
    {
        return $this->data_pegawai_id
            ? $this->data_pegawai_id === $pegawaiId
            : ($this->unit_kerja === null || $this->unit_kerja === $unit);
    }
}
