<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Master Evaluasi: aspek penilaian (mis. "A. RAB Value") beserta butirnya. */
class AspekEvaluasi extends Model
{
    use Concerns\DicatatLog;

    protected $table = 'aspek_evaluasis';

    protected $fillable = ['kode', 'judul', 'urutan', 'aktif'];

    protected $casts = ['aktif' => 'boolean', 'urutan' => 'integer'];

    public function butir(): HasMany
    {
        return $this->hasMany(ButirEvaluasi::class)->orderBy('urutan')->orderBy('nomor');
    }
}
