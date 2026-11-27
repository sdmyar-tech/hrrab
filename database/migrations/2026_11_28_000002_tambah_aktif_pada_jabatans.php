<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Aktif / nonaktif untuk Master Jabatan: nonaktif = tidak jadi pilihan baru; data lama yang memakainya tetap utuh. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('jabatans') && ! Schema::hasColumn('jabatans', 'aktif')) {
            Schema::table('jabatans', fn (Blueprint $t) => $t->boolean('aktif')->default(true)->after('nama'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('jabatans', 'aktif')) {
            Schema::table('jabatans', fn (Blueprint $t) => $t->dropColumn('aktif'));
        }
    }
};
