<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Evaluasi kontrak: penilai juga menulis kelebihan & kekurangan pegawai (rekomendasi memakai kolom lama). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('evaluasi_kontraks', function (Blueprint $table) {
            $table->text('kelebihan')->nullable()->after('catatan');
            $table->text('kekurangan')->nullable()->after('kelebihan');
        });
    }

    public function down(): void
    {
        Schema::table('evaluasi_kontraks', function (Blueprint $table) {
            $table->dropColumn(['kelebihan', 'kekurangan']);
        });
    }
};
