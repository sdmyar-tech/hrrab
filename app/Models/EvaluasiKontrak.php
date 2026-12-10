<?php

namespace App\Models;

use App\Models\Concerns\DicatatLog;
use App\Support\FormulirEvaluasi;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Evaluasi kontrak pegawai menjelang habis: penilaian & rekomendasi kepala bagian → keputusan akhir Kepala SDM. */
class EvaluasiKontrak extends Model
{
    use DicatatLog;

    public const STATUS_MENUNGGU_ATASAN = 'menunggu_atasan';

    public const STATUS_MENUNGGU_SDM = 'menunggu_sdm';

    public const STATUS_SELESAI = 'selesai';

    public const PERPANJANG = 'perpanjang';

    public const TETAP = 'tetap';

    public const TIDAK = 'tidak';

    public const PILIHAN = [
        self::TIDAK => 'Tidak dilanjutkan',
        self::PERPANJANG => 'Lanjut kontrak',
        self::TETAP => 'Pegawai tetap',
    ];

    /** Lama perpanjangan yang bisa dipilih (bulan) — sama dengan masa kontrak saat rekrut. */
    public const LAMA_BULAN = [3, 6, 9, 12, 15, 18, 21, 24, 27, 30, 33, 36];

    /** Lokasi bawaan penandatanganan kontrak. */
    public const TTD_LOKASI_BAWAAN = 'Ruangan SDM';

    /** Hari sebelum habis kontrak saat evaluasi dibuat (H-1 bulan). */
    public const HARI_SEBELUM = 30;

    protected $fillable = [
        'data_pegawai_id', 'unit_kerja', 'status_kerja', 'tanggal_habis_kontrak', 'status',
        'rekomendasi', 'lama_bulan', 'naik_gaji', 'naik_gaji_min', 'naik_gaji_nominal', 'naik_gaji_keterangan', 'nilai', 'total_nilai', 'rata_nilai', 'periode_mulai', 'periode_selesai', 'catatan', 'kelebihan', 'kekurangan', 'diisi_oleh', 'diisi_pada',
        'keputusan', 'keputusan_lama_bulan', 'keputusan_naik_gaji', 'keputusan_naik_gaji_nominal', 'catatan_sdm', 'diputuskan_oleh', 'diputuskan_pada', 'ttd_jadwal', 'ttd_lokasi',
    ];

    protected $casts = [
        'tanggal_habis_kontrak' => 'date',
        'diisi_pada' => 'datetime',
        'diputuskan_pada' => 'datetime',
        'ttd_jadwal' => 'datetime',
        'lama_bulan' => 'integer',
        'keputusan_lama_bulan' => 'integer',
        'naik_gaji' => 'boolean',
        'keputusan_naik_gaji' => 'boolean',
        'naik_gaji_min' => 'integer',
        'naik_gaji_nominal' => 'integer',
        'keputusan_naik_gaji_nominal' => 'integer',
        'nilai' => 'array',
        'total_nilai' => 'integer',
        'rata_nilai' => 'float',
        'periode_mulai' => 'date',
        'periode_selesai' => 'date',
    ];

    protected static function booted(): void
    {
        // Nilai yang diubah langsung (Editor Data) ikut menghitung ulang total & rata-rata, kecuali keduanya diisi sendiri.
        static::saving(function (self $e) {
            if ($e->isDirty('nilai') && ! $e->isDirty(['total_nilai', 'rata_nilai'])) {
                $nilai = collect($e->nilai ?? []);
                $e->total_nilai = $nilai->isEmpty() ? null : (int) $nilai->sum();
                $e->rata_nilai = $nilai->isEmpty() ? null : round($nilai->avg(), 2);
            }
        });
    }

    public function dataPegawai(): BelongsTo
    {
        return $this->belongsTo(DataPegawai::class);
    }

    public function pengisi(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diisi_oleh');
    }

    public function pemutus(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diputuskan_oleh');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_MENUNGGU_ATASAN => 'Menunggu penilaian',
            self::STATUS_MENUNGGU_SDM => 'Menunggu keputusan',
            default => 'Selesai',
        };
    }

    public function badgeClass(): string
    {
        return match ($this->status) {
            self::STATUS_MENUNGGU_ATASAN => 'text-bg-warning',
            self::STATUS_MENUNGGU_SDM => 'text-bg-warning',
            default => 'text-bg-success',
        };
    }

    /** "Lanjut kontrak 12 bulan" / "Pegawai tetap" / "Tidak dilanjutkan" (+ naik gaji pada keputusan lama). */
    public static function labelPilihan(?string $pilihan, ?int $lama = null, bool $naikGaji = false, ?int $nominal = null): string
    {
        return ($pilihan ? self::PILIHAN[$pilihan] ?? $pilihan : '-') . ($pilihan === self::PERPANJANG && $lama ? " {$lama} bulan" : '')
            . ($naikGaji && $pilihan !== self::TIDAK ? ' + naik gaji' . ($nominal ? ' ' . self::rupiah($nominal) : '') : '');
    }

    public static function rupiah(?int $n): string
    {
        return $n === null ? '-' : 'Rp ' . number_format($n, 0, ',', '.');
    }

    /** Rekomendasi penilai, mis. "Lanjut kontrak 12 bulan, direkomendasikan naik gaji Rp 0 s.d. Rp 300.000". */
    public function labelRekomendasi(): string
    {
        // Kisaran kenaikan (bukan total gaji). Data lama tanpa batas bawah: satu angka.
        $kisaran = $this->naik_gaji_nominal
            ? ' ' . ($this->naik_gaji_min === null ? '' : self::rupiah($this->naik_gaji_min) . ' s.d. ') . self::rupiah($this->naik_gaji_nominal) : '';
        $naik = $this->naik_gaji && $this->rekomendasi !== self::TIDAK ? 'direkomendasikan naik gaji' . $kisaran : null;

        return implode(', ', array_filter([$this->rekomendasi ? self::labelPilihan($this->rekomendasi, $this->lama_bulan) : null, $naik])) ?: '-';
    }

    /** Label keputusan akhir (naik gaji hanya ada pada keputusan lama). */
    public function labelKeputusan(): string
    {
        return self::labelPilihan($this->keputusan, $this->keputusan_lama_bulan, (bool) $this->keputusan_naik_gaji, $this->keputusan_naik_gaji_nominal);
    }

    /** Butir yang berlaku sekarang: [nomor => teks] menurut Master Evaluasi. */
    public static function butir(): array
    {
        return FormulirEvaluasi::butir(FormulirEvaluasi::aktif());
    }

    /** Predikat evaluasi ini, dihitung dari jumlah butir yang dinilai saat itu (tidak berubah bila master diubah). */
    public function predikatNilai(): string
    {
        return self::predikat($this->total_nilai, count($this->nilai ?? []) ?: null);
    }

    /** Rata-rata nilai 1–4 (null bila belum dinilai). */
    public function rataNilai(): ?float
    {
        return $this->rata_nilai;
    }

    /** Predikat dari total nilai; $jumlah = banyaknya butir yang dinilai (bawaan: butir aktif). */
    public static function predikat(?int $total, ?int $jumlah = null): string
    {
        if ($total === null) {
            return '-';
        }
        foreach (self::rentangPredikat($jumlah) as [$min, , $label]) {
            if ($total >= $min) {
                return $label;
            }
        }

        return '-';
    }

    /**
     * Rentang skor untuk keterangan: [[min, maks, predikat], ...] dari tertinggi; maks teratas = 4 × jumlah butir.
     * Batasnya mengikuti jumlah butir (50 butir: 151–200, 101–150, 51–100, 0–50).
     *
     * @return list<array{0: int, 1: int, 2: string}>
     */
    public static function rentangPredikat(?int $jumlah = null): array
    {
        $maksimal = ($jumlah ?? count(self::butir())) * max(array_keys(config('penilaian_kontrak.skala')));
        $porsi = config('penilaian_kontrak.predikat_porsi');
        krsort($porsi);
        $rentang = [];
        $maks = $maksimal;
        foreach ($porsi as $persen => $label) {
            $min = $persen ? intdiv($maksimal * $persen, 100) + 1 : 0;
            $rentang[] = [$min, $maks, $label];
            $maks = $min - 1;
        }

        return $rentang;
    }

    /** Rata-rata per aspek (A, B, …) untuk ringkasan. @return array<string, float|null> */
    public function rataBagian(?array $formulir = null): array
    {
        $nilai = $this->nilai ?? [];

        return collect($formulir ?? FormulirEvaluasi::untuk(array_keys($nilai)))->mapWithKeys(function ($b) use ($nilai) {
            $isi = collect($b['kelompok'])->flatMap(fn ($k) => array_keys($k['butir']))->map(fn ($no) => $nilai[$no] ?? null)->filter();

            return [$b['kode'] => $isi->isEmpty() ? null : round($isi->avg(), 2)];
        })->all();
    }

    /**
     * Periode penilaian bawaan: sejak kontrak dinilai terakhir (atau TMT) sampai tanggal habis kontrak ini.
     *
     * @return array{0: ?Carbon, 1: Carbon}
     */
    public function periodeBawaan(): array
    {
        $sebelumnya = self::where('data_pegawai_id', $this->data_pegawai_id)->whereKeyNot($this->id)
            ->whereDate('tanggal_habis_kontrak', '<', $this->tanggal_habis_kontrak)->max('tanggal_habis_kontrak');
        $mulai = $sebelumnya ? Carbon::parse($sebelumnya)->addDay() : $this->dataPegawai?->kepegawaian?->tanggal_masuk;

        return [$mulai, $this->tanggal_habis_kontrak];
    }

    /** "Senin, 26 Okt 2026 09:00 · Ruangan SDM" atau null bila belum dijadwalkan. */
    public function labelTtd(): ?string
    {
        return $this->ttd_jadwal ? $this->ttd_jadwal->translatedFormat('l, d M Y H:i') . ' · ' . (\App\Support\Lokasi::label($this->ttd_lokasi) ?: self::TTD_LOKASI_BAWAAN) : null;
    }

    /** Sisa hari menuju habis kontrak (negatif = sudah lewat). */
    public function sisaHari(): int
    {
        return (int) now()->startOfDay()->diffInDays($this->tanggal_habis_kontrak, false);
    }
}
