<?php

namespace App\Models\Concerns;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Status aktif/nonaktif untuk master referensi (Bagian, Unit, Lokasi Kerja).
 * Nonaktif = tidak jadi pilihan baru; data lama yang memakainya tetap utuh. Model wajib punya CACHE_KEY dan daftar().
 */
trait PunyaStatusAktif
{
    public static function bootPunyaStatusAktif(): void
    {
        $lupakan = fn () => Cache::store('array')->forget(static::CACHE_KEY . '.aktif');
        static::saved($lupakan);
        static::deleted($lupakan);
    }

    public function sedangAktif(): bool
    {
        return (bool) ($this->aktif ?? true);
    }

    /** @return list<string> nama yang aktif, berurutan (sebelum kolom `aktif` dimigrasi: semua nama) */
    public static function daftarAktif(): array
    {
        static $kolomAda = null;
        $kolomAda ??= Schema::hasTable((new static)->getTable()) && Schema::hasColumn((new static)->getTable(), 'aktif');

        if (! $kolomAda) {
            return static::daftar();
        }

        return Cache::store('array')->rememberForever(static::CACHE_KEY . '.aktif', fn () => static::where('aktif', true)->orderBy('urutan')->orderBy('nama')->pluck('nama')->all());
    }

    /** @return list<string> nama yang NONAKTIF */
    public static function daftarNonaktif(): array
    {
        return array_values(array_diff(static::daftar(), static::daftarAktif()));
    }
}
