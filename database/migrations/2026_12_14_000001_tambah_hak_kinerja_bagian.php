<?php

use Database\Seeders\RbacSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Hak baru grup Kinerja: evaluasi_kontrak.bagian & sp.bagian (staf di bagian yang dijabat). Masuk katalog dan dipegang
 * Admin otomatis; role lain TIDAK diubah — Admin yang mencentangnya di Master Role / Kelola Akun.
 */
return new class extends Migration
{
    public function up(): void
    {
        $seeder = new RbacSeeder;
        $seeder->isiKatalog();
        $seeder->isiRole();
    }

    public function down(): void
    {
        // Permission dihapus otomatis oleh RbacSeeder::isiKatalog() bila konstanta dibuang dari katalog.
    }
};
