<?php

namespace App\Support;

use App\Models\AspekEvaluasi;
use Illuminate\Support\Facades\Schema;

/**
 * Formulir penilaian kontrak menurut Master Evaluasi.
 * Bentuk: [['kode', 'judul', 'kelompok' => [['judul', 'butir' => [nomor => teks]]]]].
 * Sebelum migrasi dijalankan, isinya memakai config/penilaian_kontrak.php.
 */
class FormulirEvaluasi
{
    public static function tersedia(): bool
    {
        return Schema::hasTable('butir_evaluasis');
    }

    /** Formulir yang berlaku sekarang: aspek & butir aktif saja. */
    public static function aktif(): array
    {
        return self::susun(fn (bool $aktif) => $aktif);
    }

    /** Formulir untuk menampilkan nilai tersimpan: hanya butir yang dinilai, termasuk yang kini nonaktif. */
    public static function untuk(array $nomor): array
    {
        $nomor = array_flip($nomor);

        return self::susun(fn (bool $aktif, int $no) => isset($nomor[$no]));
    }

    /** Seluruh butir, aktif maupun nonaktif. */
    public static function semua(): array
    {
        return self::susun(fn () => true);
    }

    /** [nomor => teks] berurutan sesuai formulir. Operator + menjaga nomor butir tetap jadi kunci. */
    public static function butir(array $formulir): array
    {
        $semua = [];
        foreach ($formulir as $aspek) {
            foreach ($aspek['kelompok'] as $kelompok) {
                $semua += $kelompok['butir'];
            }
        }

        return $semua;
    }

    /** [nomor butir => nomor urut tampil 1, 2, 3, …]. */
    public static function nomorTampil(array $formulir): array
    {
        $nomor = array_keys(self::butir($formulir));

        return $nomor ? array_combine($nomor, range(1, count($nomor))) : [];
    }

    private static function susun(callable $ambil): array
    {
        if (! self::tersedia()) {
            // Config: semua dianggap aktif.
            $baris = collect(config('penilaian_kontrak.bagian'))->map(fn ($a) => [
                'kode' => $a['kode'], 'judul' => $a['judul'], 'aktif' => true,
                'butir' => collect($a['kelompok'])->flatMap(fn ($k) => collect($k['butir'])
                    ->map(fn ($teks, $no) => ['nomor' => $no, 'kelompok' => $k['judul'], 'teks' => $teks, 'aktif' => true])->values())->all(),
            ]);
        } else {
            $baris = AspekEvaluasi::with('butir')->orderBy('urutan')->orderBy('kode')->get()->map(fn (AspekEvaluasi $a) => [
                'kode' => $a->kode, 'judul' => $a->judul, 'aktif' => $a->aktif,
                'butir' => $a->butir->map(fn ($b) => ['nomor' => $b->nomor, 'kelompok' => $b->kelompok, 'teks' => $b->teks, 'aktif' => $b->aktif])->all(),
            ]);
        }

        $formulir = [];
        foreach ($baris as $aspek) {
            $kelompok = [];
            foreach ($aspek['butir'] as $b) {
                if ($ambil($aspek['aktif'] && $b['aktif'], (int) $b['nomor'])) {
                    $judul = (string) $b['kelompok'];
                    $kelompok[$judul] ??= ['judul' => $judul === '' ? null : $judul, 'butir' => []];
                    $kelompok[$judul]['butir'][(int) $b['nomor']] = $b['teks'];
                }
            }
            if ($kelompok) {
                $formulir[] = ['kode' => $aspek['kode'], 'judul' => $aspek['judul'], 'kelompok' => array_values($kelompok)];
            }
        }

        return $formulir;
    }
}
