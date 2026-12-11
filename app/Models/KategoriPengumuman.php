<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/** Master kategori pengumuman: kode (kunci tersimpan di pengumuman), label, ikon, warna lencana. */
class KategoriPengumuman extends Model
{
    use Concerns\DicatatLog;

    public const CACHE_KEY = 'master.kategori-pengumuman';

    /** Kategori bawaan sistem: dipakai bila kode di pengumuman tidak dikenal. */
    public const BAWAAN = 'info';

    /** Pilihan warna lencana (kelas Bootstrap) → nama warna. */
    public const WARNA = [
        'text-bg-primary' => 'Biru tua',
        'text-bg-success' => 'Hijau',
        'text-bg-warning' => 'Kuning',
        'text-bg-danger' => 'Merah',
        'text-bg-secondary' => 'Abu-abu',
        'text-bg-info' => 'Biru muda',
    ];

    protected $table = 'kategori_pengumumans';

    protected $fillable = ['kode', 'label', 'ikon', 'badge', 'aktif', 'urutan', 'sistem'];

    protected $casts = ['aktif' => 'boolean', 'sistem' => 'boolean', 'urutan' => 'integer'];

    protected static function booted(): void
    {
        $lupakan = fn () => Cache::store('array')->forget(self::CACHE_KEY);
        static::saved($lupakan);
        static::deleted($lupakan);
    }

    /** @return array<string, array{label: string, ikon: string, badge: string, aktif: bool}> semua kategori (kode => info) */
    public static function semua(): array
    {
        if (! Schema::hasTable('kategori_pengumumans')) {
            return array_map(fn ($k) => $k + ['aktif' => true], Pengumuman::KATEGORI);
        }

        return Cache::store('array')->rememberForever(self::CACHE_KEY, fn () => self::orderBy('urutan')->orderBy('label')->get()
            ->mapWithKeys(fn (self $k) => [$k->kode => ['label' => $k->label, 'ikon' => $k->ikon, 'badge' => $k->badge, 'aktif' => $k->aktif]])->all());
    }

    /** @return array<string, array{label: string, ikon: string, badge: string}> hanya yang aktif (pilihan di form) */
    public static function aktifSaja(): array
    {
        return array_filter(self::semua(), fn ($k) => $k['aktif']);
    }

    public function dipakai(): int
    {
        return Pengumuman::where('kategori', $this->kode)->count();
    }
}
