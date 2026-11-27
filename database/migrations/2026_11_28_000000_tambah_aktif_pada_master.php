<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Aktif / nonaktif untuk master Bagian, Unit, dan Lokasi Kerja.
 * Nonaktif = tidak muncul sebagai pilihan BARU di form; data lama yang memakainya tetap utuh dan tetap sah.
 */
return new class extends Migration
{
    private const TABEL = ['units', 'unit_organisasis', 'lokasi_kerjas'];

    public function up(): void
    {
        foreach (self::TABEL as $tabel) {
            if (Schema::hasTable($tabel) && ! Schema::hasColumn($tabel, 'aktif')) {
                Schema::table($tabel, fn (Blueprint $t) => $t->boolean('aktif')->default(true)->after('nama'));
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABEL as $tabel) {
            if (Schema::hasColumn($tabel, 'aktif')) {
                Schema::table($tabel, fn (Blueprint $t) => $t->dropColumn('aktif'));
            }
        }
    }
};
