<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Dispensasi masuk dari Kalender: kelonggaran berupa jam ("boleh datang sampai 09:00"), selain berupa menit. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('izin_absensis', function (Blueprint $table) {
            $table->unsignedSmallInteger('menit')->nullable()->change();
            $table->time('jam_sampai')->nullable()->after('menit');
        });
    }

    public function down(): void
    {
        Schema::table('izin_absensis', function (Blueprint $table) {
            $table->dropColumn('jam_sampai');
        });
    }
};
