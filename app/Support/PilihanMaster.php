<?php

namespace App\Support;

use App\Models\LokasiKerja;
use App\Models\Unit;
use App\Models\UnitOrganisasi;

/**
 * Pilihan dropdown dari master: hanya yang AKTIF, ditambah nilai yang sedang dipakai data (meski sudah nonaktif)
 * supaya formulir ubah tidak kehilangan nilai lamanya. Validasi tetap memakai seluruh daftar (config / ::daftar()).
 */
final class PilihanMaster
{
    /** @return list<string> bagian aktif (+ $sekarang bila sudah nonaktif) */
    public static function bagian(?string $sekarang = null): array
    {
        return self::gabung(Unit::daftarAktif(), $sekarang);
    }

    /** @return list<string> lokasi kerja aktif (+ $sekarang) */
    public static function lokasi(?string $sekarang = null): array
    {
        return self::gabung(LokasiKerja::daftarAktif(), $sekarang);
    }

    /** @return list<string> unit aktif (+ $sekarang) */
    public static function unit(?string $sekarang = null): array
    {
        return self::gabung(UnitOrganisasi::daftarAktif(), $sekarang);
    }

    /** @return list<string> jabatan aktif (+ $sekarang) */
    public static function jabatan(?string $sekarang = null): array
    {
        return self::gabung(\App\Models\Jabatan::daftarAktif(), $sekarang);
    }

    /** [nilai => nilai] untuk <x-select :options>. */
    public static function peta(array $daftar): array
    {
        return $daftar ? array_combine($daftar, $daftar) : [];
    }

    private static function gabung(array $aktif, ?string $sekarang): array
    {
        $sekarang = trim((string) $sekarang);

        return $sekarang !== '' && ! in_array($sekarang, $aktif, true) ? [...$aktif, $sekarang] : $aktif;
    }
}
