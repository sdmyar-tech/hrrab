<?php

namespace App\Support\Absensi;

use App\Models\DataPegawai;
use App\Models\PengajuanCuti;

/** Kolom ekspor absensi yang sama untuk Rekap, Harian, per Pegawai, dan Absensi Saya. */
class EksporAbsensi
{
    public const HEADER_REKAP = [
        'Nama', 'NIP', 'Finger ID', 'Bagian', 'Jadwal', 'Hari Kerja', 'Hadir',
        'Telat (kali)', 'Telat (menit)', 'Izin (Tidak Masuk)', 'Izin Kuliah', 'Alpa', 'Sakit Tanpa Surat', 'Sakit Bersurat', 'Cuti', 'Dinas Luar',
        'Tidak Scan Pulang', 'Pulang Cepat', 'Keterangan (Tanggal & Keterangan)',
    ];

    public const HEADER_DETAIL = [
        'Tanggal', 'Hari', 'Nama', 'Finger ID', 'Bagian', 'Jadwal', 'Masuk', 'Keluar', 'Status', 'Telat (menit)', 'Pulang Cepat (menit)',
        'Tidak Scan Pulang', 'Dikoreksi', 'Keterangan', 'Catatan',
    ];

    /** Satu baris rekap untuk satu pegawai, dari hasil PenilaianAbsensi::rentang miliknya. */
    public static function rekap(DataPegawai $p, array $hari): array
    {
        $r = PenilaianAbsensi::rekap($hari);

        return [
            $p->nama_lengkap, $p->nip, $p->finger_id, $p->kepegawaian?->unit_kerja, $p->jadwalKerja?->ringkas() ?? 'Belum diatur',
            $r['hari_kerja'], $r['hadir_total'],
            $r['telat'], $r['telat_menit'], $r['izin'], $r['izin_kuliah'], $r['alpa'], $r['sakit'], $r['sakit_surat'], $r['cuti'], $r['dinas_luar'],
            $r['tanpa_scan_pulang'], $r['pulang_cepat'], self::keterangan($hari),
        ];
    }

    /**
     * Satu poin per tanggal yang punya keterangan: tidak masuk (termasuk Alpa), telat berizin, atau dikoreksi.
     * Contoh: "• 03-11-2026: Sakit Tanpa Surat - demam". Cuti hanya jenisnya (tahunan / khusus), tanpa alasan.
     * Telat & pulang cepat biasa cukup di kolom angkanya.
     */
    private static function keterangan(array $hari): string
    {
        $dicatat = [...PenilaianAbsensi::STATUS_BERHALANGAN, 'alpa', 'telat_izin'];
        $baris = [];
        foreach ($hari as $h) {
            if (! $h['dikoreksi'] && ! in_array($h['status'], $dicatat, true)) {
                continue;
            }
            if ($h['cuti']) {
                $teks = $h['cuti']->jenis_cuti === PengajuanCuti::JENIS_BESAR ? 'Cuti Khusus' : 'Cuti Tahunan';
            } else {
                // Alasan koreksi SDM didahulukan; selain itu catatan dari izin yang disetujui.
                $alasan = $h['absensi']?->alasan_koreksi ?: implode(' ', $h['catatan']);
                $teks = $h['label'] . ($alasan ? ' - ' . preg_replace('/\s+/u', ' ', trim($alasan)) : '');
            }
            $baris[] = '• ' . $h['tanggal']->format('d-m-Y') . ': ' . $teks;
        }

        return implode("\n", $baris);
    }

    /** Satu baris hari (hasil PenilaianAbsensi::rentang) untuk satu pegawai. */
    public static function detail(DataPegawai $p, array $h): array
    {
        return [
            $h['tanggal']->format('d-m-Y'), $h['tanggal']->translatedFormat('l'), $p->nama_lengkap, $p->finger_id, $p->kepegawaian?->unit_kerja,
            $h['jadwal'] ? $h['jadwal']['masuk'] . '-' . $h['jadwal']['pulang'] : '-', $h['masuk'], $h['keluar'],
            $h['label'], $h['telat_menit'] ?: null, $h['pulang_cepat_menit'] ?: null, $h['tanpa_scan_pulang'] ? 'Ya' : null,
            $h['dikoreksi'] ? 'Ya' : null,
            $h['absensi']?->alasan_koreksi, implode(' ', $h['catatan']),
        ];
    }

    /** Ekspor satu pegawai: lembar ringkasan + detail per hari (urut tanggal naik). */
    public static function satuPegawai(DataPegawai $p, array $hari): array
    {
        return [
            ['name' => 'Ringkasan', 'headers' => self::HEADER_REKAP, 'rows' => [self::rekap($p, $hari)]],
            ['name' => 'Detail Harian', 'headers' => self::HEADER_DETAIL, 'rows' => array_map(fn (array $h) => self::detail($p, $h), array_values($hari))],
        ];
    }
}
