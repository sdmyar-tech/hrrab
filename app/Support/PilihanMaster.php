<?php

namespace App\Support;

use App\Models\LokasiKerja;
use App\Models\Unit;
use App\Models\UnitOrganisasi;

/**
 * Pilihan dropdown dari master: hanya yang AKTIF, ditambah nilai yang sedang dipakai data bila ada di master tetapi
 * nonaktif, supaya formulir ubah tidak kehilangan nilai lamanya. Nilai yang TIDAK ada di master tidak ditawarkan
 * (kecuali jabatan: boleh diketik sendiri/lebih dari satu). Validasi tetap memakai seluruh daftar (::daftar()).
 */
final class PilihanMaster
{
    /** @return list<string> bagian aktif (+ $sekarang bila sudah nonaktif) */
    public static function bagian(?string $sekarang = null): array
    {
        return self::gabung(Unit::daftarAktif(), $sekarang, Unit::daftar());
    }

    /** @return list<string> lokasi kerja aktif (+ $sekarang) */
    public static function lokasi(?string $sekarang = null): array
    {
        return self::gabung(LokasiKerja::daftarAktif(), $sekarang, LokasiKerja::daftar());
    }

    /** @return list<string> unit aktif (+ $sekarang) */
    public static function unit(?string $sekarang = null): array
    {
        return self::gabung(UnitOrganisasi::daftarAktif(), $sekarang, UnitOrganisasi::daftar());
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

    /** @param  list<string>|null  $master  null = nilai sekarang selalu ikut ditawarkan */
    private static function gabung(array $aktif, ?string $sekarang, ?array $master = null): array
    {
        $sekarang = trim((string) $sekarang);

        return $sekarang !== '' && ! in_array($sekarang, $aktif, true) && ($master === null || in_array($sekarang, $master, true))
            ? [...$aktif, $sekarang] : $aktif;
    }
}
