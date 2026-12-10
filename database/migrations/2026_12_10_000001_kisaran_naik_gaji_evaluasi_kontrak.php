<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Usulan naik gaji berupa kisaran kenaikan: naik_gaji_min (dari) – naik_gaji_nominal (sampai). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('evaluasi_kontraks', function (Blueprint $table) {
            $table->unsignedInteger('naik_gaji_min')->nullable()->after('naik_gaji');
        });
    }

    public function down(): void
    {
        Schema::table('evaluasi_kontraks', function (Blueprint $table) {
            $table->dropColumn('naik_gaji_min');
        });
    }
};
