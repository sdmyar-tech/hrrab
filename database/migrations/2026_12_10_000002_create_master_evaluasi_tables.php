<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Master Evaluasi: aspek & butir formulir penilaian kontrak yang bisa diatur dari halaman master.
 * Isi awal = config/penilaian_kontrak.php; nomor butir dipertahankan karena menjadi kunci nilai tersimpan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('aspek_evaluasis', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 5)->unique();
            $table->string('judul', 100);
            $table->unsignedSmallInteger('urutan')->default(0);
            $table->boolean('aktif')->default(true);
            $table->timestamps();
        });
        Schema::create('butir_evaluasis', function (Blueprint $table) {
            $table->id();
            $table->foreignId('aspek_evaluasi_id')->constrained('aspek_evaluasis');
            $table->unsignedSmallInteger('nomor')->unique();
            $table->string('kelompok', 60)->nullable();
            $table->string('teks', 300);
            $table->unsignedSmallInteger('urutan')->default(0);
            $table->boolean('aktif')->default(true);
            $table->timestamps();
        });

        $sekarang = now();
        foreach (array_values(config('penilaian_kontrak.bagian', [])) as $i => $aspek) {
            $id = DB::table('aspek_evaluasis')->insertGetId([
                'kode' => $aspek['kode'], 'judul' => $aspek['judul'], 'urutan' => $i + 1, 'created_at' => $sekarang, 'updated_at' => $sekarang,
            ]);
            $urutan = 0;
            foreach ($aspek['kelompok'] as $kelompok) {
                foreach ($kelompok['butir'] as $nomor => $teks) {
                    DB::table('butir_evaluasis')->insert([
                        'aspek_evaluasi_id' => $id, 'nomor' => $nomor, 'kelompok' => $kelompok['judul'], 'teks' => $teks,
                        'urutan' => ++$urutan, 'created_at' => $sekarang, 'updated_at' => $sekarang,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('butir_evaluasis');
        Schema::dropIfExists('aspek_evaluasis');
    }
};
