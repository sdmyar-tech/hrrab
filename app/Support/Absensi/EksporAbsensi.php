<?php

namespace App\Support\Absensi;

use App\Models\DataPegawai;

/** Kolom ekspor absensi yang sama untuk Rekap, Harian, per Pegawai, dan Absensi Saya. */
class EksporAbsensi
{
    public const HEADER_REKAP = [
        'Nama', 'NIP', 'Finger ID', 'Bagian', 'Jadwal', 'Hari Kerja', 'Hadir', 'On Time', 'Telat Izin',
        'Telat (kali)', 'Telat (menit)', 'Izin (Tidak Masuk)', 'Izin Kuliah', 'Alpa', 'Sakit Tanpa Surat', 'Sakit Bersurat', 'Cuti', 'Dinas Luar',
        'Tidak Scan Pulang', 'Pulang Cepat',
        'Lembur Terverifikasi (jam)', 'Lembur Surat (jam)', 'Lembur Belum Terverifikasi (hari)', 'Hari Dikoreksi',
        'Keterangan (Tanggal & Keterangan)',
    ];

    public const HEADER_DETAIL = [
        'Tanggal', 'Hari', 'Nama', 'Finger ID', 'Bagian', 'Jadwal', 'Masuk', 'Keluar', 'Status', 'Telat (menit)', 'Pulang Cepat (menit)',
        'Tidak Scan Pulang', 'Lembur (jam)', 'Status Lembur', 'Dikoreksi', 'Alasan Koreksi', 'Catatan',
    ];

    /** Satu baris rekap untuk satu pegawai, dari hasil PenilaianAbsensi::rentang miliknya. */
    public static function rekap(DataPegawai $p, array $hari): array
    {
        $r = PenilaianAbsensi::rekap($hari);

        return [
            $p->nama_lengkap, $p->nip, $p->finger_id, $p->kepegawaian?->unit_kerja, $p->jadwalKerja?->ringkas() ?? 'Belum diatur',
            $r['hari_kerja'], $r['hadir_total'], $r['on_time'], $r['telat_izin'],
            $r['telat'], $r['telat_menit'], $r['izin'], $r['izin_kuliah'], $r['alpa'], $r['sakit'], $r['sakit_surat'], $r['cuti'], $r['dinas_luar'],
            $r['tanpa_scan_pulang'], $r['pulang_cepat'],
            self::jam($r['lembur_menit']), self::jam($r['lembur_surat_menit']), $r['lembur_belum'], $r['dikoreksi'],
            self::keterangan($hari),
        ];
    }

    /**
     * Tanggal yang punya keterangan: tidak masuk (termasuk Alpa), telat berizin, atau dikoreksi.
     * Contoh: "03-11-2026: Sakit - demam". Telat & pulang cepat biasa cukup di kolom angkanya.
     */
    private static function keterangan(array $hari): string
    {
        $dicatat = [...PenilaianAbsensi::STATUS_BERHALANGAN, 'alpa', 'telat_izin'];
        $baris = [];
        foreach ($hari as $h) {
            if (! $h['dikoreksi'] && ! in_array($h['status'], $dicatat, true)) {
                continue;
            }
            // Alasan koreksi SDM didahulukan; selain itu alasan dari cuti / izin yang disetujui.
            $alasan = $h['absensi']?->alasan_koreksi
                ?: ($h['cuti'] ? trim($h['cuti']->jenisLabel() . ' - ' . $h['cuti']->alasan, ' -') : implode(' ', $h['catatan']));
            $baris[] = $h['tanggal']->format('d-m-Y') . ': ' . $h['label'] . ($alasan ? ' - ' . $alasan : '');
        }

        return implode('; ', $baris);
    }

    /** Satu baris hari (hasil PenilaianAbsensi::rentang) untuk satu pegawai. */
    public static function detail(DataPegawai $p, array $h): array
    {
        return [
            $h['tanggal']->format('d-m-Y'), $h['tanggal']->translatedFormat('l'), $p->nama_lengkap, $p->finger_id, $p->kepegawaian?->unit_kerja,
            $h['jadwal'] ? $h['jadwal']['masuk'] . '-' . $h['jadwal']['pulang'] : '-', $h['masuk'], $h['keluar'],
            $h['label'], $h['telat_menit'] ?: null, $h['pulang_cepat_menit'] ?: null, $h['tanpa_scan_pulang'] ? 'Ya' : null,
            $h['lembur_menit'] ? self::jam($h['lembur_menit']) : null, $h['lembur_status'], $h['dikoreksi'] ? 'Ya' : null,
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

    private static function jam(int $menit): float|int
    {
        return $menit ? round($menit / 60, 2) : 0;
    }
}
