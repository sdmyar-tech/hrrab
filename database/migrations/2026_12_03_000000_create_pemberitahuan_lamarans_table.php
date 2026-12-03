<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Riwayat pemberitahuan ke pelamar (email / WhatsApp) saat berkas diterima atau ditolak pada tahap verifikasi. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pemberitahuan_lamarans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lamaran_id')->constrained()->cascadeOnDelete();
            $table->string('jenis', 30)->comment('berkas_diterima | berkas_ditolak');
            $table->string('saluran', 20)->comment('email | whatsapp');
            $table->string('tujuan', 150)->nullable()->comment('alamat email / nomor WhatsApp yang didaftarkan pelamar');
            $table->string('status', 20)->comment('terkirim | gagal | belum');
            $table->text('pesan');
            $table->string('galat', 500)->nullable();
            $table->foreignId('dikirim_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['lamaran_id', 'jenis']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pemberitahuan_lamarans');
    }
};
