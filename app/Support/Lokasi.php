<?php

namespace App\Support;

/**
 * Lokasi (tempat interview, onboarding, kontrak, acara, tanda tangan) dalam satu kolom teks. Tiga bentuk:
 *   - "Ruang Rapat Lt. 2"                       → teks manual: tampil apa adanya, TIDAK bisa diklik
 *   - "Kantor SDM | https://www.google.com/maps?q=-6.2,106.8"  → dipilih dari peta: nama + tautan Google Maps
 *   - "https://meet.google.com/abc"             → link (rapat online / Maps): bisa diklik
 * Pemilih peta ada di public/assets-admin/js/lokasi-peta.js (isian ber-atribut data-lokasi-peta); aturan pemisah ' | ' sama di sana.
 */
class Lokasi
{
    public const PEMISAH = ' | ';

    public static function isUrl(?string $lokasi): bool
    {
        return $lokasi !== null && filter_var(trim($lokasi), FILTER_VALIDATE_URL) !== false;
    }

    public static function isPeta(?string $lokasi): bool
    {
        return self::isUrl($lokasi) && preg_match('~(google\.[a-z.]+/maps|maps\.google\.|maps\.app\.goo\.gl|goo\.gl/maps)~i', $lokasi) === 1;
    }

    /** @return array{nama: ?string, url: ?string} nama tempat (teks) dan tautan (bila ada) */
    public static function pisah(?string $lokasi): array
    {
        $lokasi = trim((string) $lokasi);
        if ($lokasi === '') {
            return ['nama' => null, 'url' => null];
        }
        if (self::isUrl($lokasi)) {
            return ['nama' => null, 'url' => $lokasi];
        }
        $pos = strrpos($lokasi, self::PEMISAH);
        if ($pos !== false && self::isUrl($akhir = trim(substr($lokasi, $pos + strlen(self::PEMISAH))))) {
            return ['nama' => trim(substr($lokasi, 0, $pos)) ?: null, 'url' => $akhir];
        }

        return ['nama' => $lokasi, 'url' => null];
    }

    /** Tautan yang bisa diklik; null untuk teks manual. */
    public static function url(?string $lokasi): ?string
    {
        return self::pisah($lokasi)['url'];
    }

    /** Link rapat online (bukan Google Maps)? */
    public static function isLinkOnline(?string $lokasi): bool
    {
        $url = self::url($lokasi);

        return $url !== null && ! self::isPeta($url);
    }

    /** Teks yang ditampilkan: nama tempat; tanpa nama → "Lokasi di Google Maps" / "Link meeting online". */
    public static function label(?string $lokasi): string
    {
        ['nama' => $nama, 'url' => $url] = self::pisah($lokasi);

        return $nama ?? match (true) {
            $url === null => '',
            self::isPeta($url) => 'Lokasi di Google Maps',
            default => 'Link meeting online',
        };
    }
}
