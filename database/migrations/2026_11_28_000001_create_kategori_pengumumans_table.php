<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Master Kategori Pengumuman (sebelumnya konstanta di kode). Kode "info" dikunci sebagai kategori bawaan sistem. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kategori_pengumumans', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 30)->unique();
            $table->string('label', 60);
            $table->string('ikon', 40)->default('bi-megaphone');
            $table->string('badge', 30)->default('text-bg-info');
            $table->boolean('aktif')->default(true);
            $table->unsignedSmallInteger('urutan')->default(0);
            $table->boolean('sistem')->default(false); // tidak bisa dihapus / dinonaktifkan
            $table->timestamps();
        });

        $awal = [
            ['kegiatan', 'Kegiatan', 'bi-people', 'text-bg-primary', false],
            ['kajian', 'Kajian / Ibadah', 'bi-book', 'text-bg-success', false],
            ['acara', 'Acara Besar', 'bi-stars', 'text-bg-warning', false],
            ['duka', 'Kabar Duka', 'bi-flower1', 'text-bg-secondary', false],
            ['info', 'Info', 'bi-megaphone', 'text-bg-info', true],
        ];
        foreach ($awal as $i => [$kode, $label, $ikon, $badge, $sistem]) {
            DB::table('kategori_pengumumans')->insert([
                'kode' => $kode, 'label' => $label, 'ikon' => $ikon, 'badge' => $badge, 'urutan' => $i + 1, 'sistem' => $sistem,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('kategori_pengumumans');
    }
};
