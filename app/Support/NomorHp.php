<?php

namespace App\Support;

/** Nomor HP Indonesia untuk WhatsApp: 0812-xxx / +62 812 xxx / 812xxx → 62812xxx. */
class NomorHp
{
    public static function keWhatsApp(?string $nomor): ?string
    {
        $angka = preg_replace('/\D+/', '', (string) $nomor);
        if ($angka === '') {
            return null;
        }
        $angka = match (true) {
            str_starts_with($angka, '62') => $angka,
            str_starts_with($angka, '0') => '62' . substr($angka, 1),
            str_starts_with($angka, '8') => '62' . $angka,
            default => $angka,
        };

        // Nomor seluler Indonesia: 62 8xx + 7–11 angka. Selain itu dianggap tidak valid.
        return preg_match('/^628\d{7,11}$/', $angka) === 1 ? $angka : null;
    }
}
