<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Master Evaluasi: satu butir penilaian. "nomor" adalah kunci nilai di evaluasi_kontraks.nilai, jadi tidak pernah diubah. */
class ButirEvaluasi extends Model
{
    use Concerns\DicatatLog;

    protected $table = 'butir_evaluasis';

    protected $fillable = ['aspek_evaluasi_id', 'nomor', 'kelompok', 'teks', 'urutan', 'aktif'];

    protected $casts = ['aktif' => 'boolean', 'nomor' => 'integer', 'urutan' => 'integer'];

    public function aspek(): BelongsTo
    {
        return $this->belongsTo(AspekEvaluasi::class, 'aspek_evaluasi_id');
    }
}
