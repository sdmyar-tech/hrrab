<?php

use App\Models\Permission;
use App\Models\Role;
use App\Support\Izin;
use Database\Seeders\RbacSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Hak baru "Lihat semua data pengajuan" (pengajuan.report_all): masuk katalog, dipegang Admin (otomatis) dan
 * Pembina (yang memang sudah melihat semua lewat kode). Role lain TIDAK diubah; Admin yang mencentangnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        $seeder = new RbacSeeder;
        $seeder->isiKatalog();
        $seeder->isiRole();

        $id = Permission::where('kode', Izin::PENGAJUAN_REPORT_ALL)->value('id');
        Role::where('kode', 'pembina')->first()?->permissions()->syncWithoutDetaching([$id]);
        Role::lupakanCache();
    }

    public function down(): void
    {
        // Permission dihapus otomatis oleh RbacSeeder::isiKatalog() bila konstanta dibuang dari katalog.
    }
};
