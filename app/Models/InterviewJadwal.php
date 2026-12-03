<?php

namespace App\Models;

use App\Support\Notifikasi;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InterviewJadwal extends Model
{
    use \App\Models\Concerns\DicatatLog, HasFactory;

    protected static function booted(): void
    {
        static::created(fn (self $jadwal) => Notifikasi::jadwalKandidat($jadwal));
        static::updated(function (self $jadwal) {
            if ($jadwal->wasChanged(['tanggal', 'waktu_mulai', 'lokasi']) && $jadwal->status === self::STATUS_TERJADWAL) {
                Notifikasi::jadwalKandidat($jadwal);
            }
        });
    }

    protected $table = 'interview_jadwals';

    public const STATUS_TERJADWAL = 'terjadwal';

    public const STATUS_SELESAI = 'selesai';

    public const STATUS_DIBATALKAN = 'dibatalkan';

    public const HASIL_LULUS = 'lulus';

    public const HASIL_DIPERTIMBANGKAN = 'dipertimbangkan';

    public const HASIL_TIDAK_LULUS = 'tidak_lulus';

    public const TAHAP_KEPALA_SDM = 1;

    public const TAHAP_KEPALA_BAGIAN = 2;

    public const TAHAP_LANJUTAN = 3;

    protected $fillable = [
        'lamaran_id',
        'interviewer_id',
        'pertemuan_ke',
        'tahap_interview',
        'tanggal',
        'waktu_mulai',
        'waktu_selesai',
        'lokasi',
        'catatan',
        'status',
        'hasil_status',
        'catatan_hasil',
        'diisi_oleh',
        'diisi_pada',
        'dijadwalkan_oleh',
    ];

    protected $casts = [
        'pertemuan_ke' => 'integer',
        'tahap_interview' => 'integer',
        'tanggal' => 'date',
        'diisi_pada' => 'datetime',
    ];

    public function lamaran(): BelongsTo
    {
        return $this->belongsTo(Lamaran::class);
    }

    public function interviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'interviewer_id');
    }

    public function diisiOleh(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diisi_oleh');
    }

    public function dijadwalkanOleh(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dijadwalkan_oleh');
    }

    /** Tahap interview bisa diatur bebas (1–9); interviewer dipilih saat menjadwalkan, bukan ditentukan tahapnya. */
    public const TAHAP_MAKS = 9;

    /** @return array<int, string> [nomor => "Interview n"] untuk pilihan tahap */
    public static function tahapPilihan(): array
    {
        return collect(range(1, self::TAHAP_MAKS))->mapWithKeys(fn ($n) => [$n => "Interview {$n}"])->all();
    }

    public function tahapLabel(): string
    {
        return 'Interview ' . max(1, (int) $this->tahap_interview);
    }

    public function isTerjadwal(): bool
    {
        return $this->status === self::STATUS_TERJADWAL;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_SELESAI => 'Selesai',
            self::STATUS_DIBATALKAN => 'Dibatalkan',
            default => 'Terjadwal',
        };
    }

    public function hasilLabel(): string
    {
        return match ($this->hasil_status) {
            self::HASIL_LULUS => 'Lulus',
            self::HASIL_DIPERTIMBANGKAN => 'Dipertimbangkan',
            self::HASIL_TIDAK_LULUS => 'Tidak Lulus',
            default => 'Belum Diisi',
        };
    }

    public function hasilBadgeClass(): string
    {
        return match ($this->hasil_status) {
            self::HASIL_LULUS => 'text-bg-success',
            self::HASIL_TIDAK_LULUS => 'text-bg-danger',
            self::HASIL_DIPERTIMBANGKAN => 'text-bg-warning',
            default => 'text-bg-light border',
        };
    }
}
