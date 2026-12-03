<?php

namespace App\Support;

use App\Models\InterviewJadwal;
use App\Models\Lamaran;
use App\Models\Penugasan;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Alur interview rekrutmen. Tahap (Interview 1–9) dan interviewer DIATUR saat menjadwalkan — tidak ada urutan atau jadwal
 * yang dibuat otomatis. Sistem hanya memberi SARAN awal (tahap berikutnya; Kepala SDM untuk Interview 1, kepala bagian
 * tujuan untuk Interview 2) yang boleh diganti. Satu lamaran satu jadwal berjalan; Tidak Lulus menolak lamaran.
 */
class InterviewFlow
{
    /** Jumlah interview Lulus minimal untuk "Konfirmasi Interview Selesai" (config hrrab.rekrutmen.min_interview_lulus). */
    public static function minLulus(): int
    {
        return max(1, (int) config('hrrab.rekrutmen.min_interview_lulus', 1));
    }

    public static function interviewerTahap1(): ?User
    {
        return User::where('role', User::ROLE_KEPALA_SDM)->orderBy('id')->first();
    }

    /** Kepala unit tujuan (saran interviewer; juga pilihan "Kepala Bagian tujuan" pada jadwal massal). */
    public static function interviewerTahap2(Lamaran $lamaran): ?User
    {
        $unit = $lamaran->unitKerjaTujuan();
        $kepala = self::kepalaUnit($unit);

        if ($kepala && $kepala->id !== self::interviewerTahap1()?->id) {
            return $kepala;
        }

        return User::gmUtamaUntuk($unit)->first();
    }

    public static function kepalaUnit(?string $unit): ?User
    {
        if ($unit === null) {
            return null;
        }

        $pegawaiIds = Penugasan::aktif()->kepala()->where('unit_kerja', $unit)->pluck('data_pegawai_id');

        return User::whereIn('data_pegawai_id', $pegawaiIds)
            ->whereIn('role', [User::ROLE_KEPALA_BAGIAN, User::ROLE_KEPALA_SDM, User::ROLE_GM])
            ->orderBy('id')
            ->first()
            ?? User::gmKepalaTanpaPegawai($unit)->orderBy('id')->first(); // GM tanpa Data Pegawai yang memimpin unit
    }

    /** Saran nomor tahap berikutnya (tahap terbesar yang pernah dijadwalkan + 1); null bila belum boleh menjadwalkan. */
    public static function tahapBerikutnya(Lamaran $lamaran): ?int
    {
        if (! self::bisaJadwalkan($lamaran)) {
            return null;
        }
        $terakhir = (int) $lamaran->interviewJadwals->where('status', '!=', InterviewJadwal::STATUS_DIBATALKAN)->max('tahap_interview');

        return min(InterviewJadwal::TAHAP_MAKS, $terakhir + 1);
    }

    /** Saran interviewer untuk suatu tahap (hanya saran; pilihan akhir ada pada penjadwal). */
    public static function interviewerUntukTahap(Lamaran $lamaran, int $tahap): ?User
    {
        return match ($tahap) {
            1 => self::interviewerTahap1(),
            2 => self::interviewerTahap2($lamaran),
            default => null,
        };
    }

    /** Pilihan interviewer: Kepala SDM, GM & Kepala Bagian — kecuali kandidat sendiri. Admin: semua akun internal. */
    public static function opsiInterviewer(Lamaran $lamaran, ?User $pengguna = null): Collection
    {
        if ($pengguna?->can(Izin::OVERRIDE)) {
            return self::opsiInterviewerAdmin();
        }

        return User::whereIn('role', [User::ROLE_KEPALA_SDM, User::ROLE_GM, User::ROLE_KEPALA_BAGIAN])
            ->when($lamaran->data_pegawai_id, fn ($q) => $q->where(fn ($w) => $w->whereNull('data_pegawai_id')->orWhere('data_pegawai_id', '!=', $lamaran->data_pegawai_id)))
            ->orderByRaw("FIELD(role, 'kepala_sdm', 'gm', 'kepala_bagian')")->orderBy('name')
            ->get(['id', 'name', 'role']);
    }

    /** Pilihan interviewer untuk jadwal massal (banyak lamaran): Kepala SDM, GM & Kepala Bagian (Admin: semua akun internal). */
    public static function opsiInterviewerMassal(?User $pengguna = null): Collection
    {
        if ($pengguna?->can(Izin::OVERRIDE)) {
            return self::opsiInterviewerAdmin();
        }

        return User::whereIn('role', [User::ROLE_KEPALA_SDM, User::ROLE_GM, User::ROLE_KEPALA_BAGIAN])
            ->orderByRaw("FIELD(role, 'kepala_sdm', 'gm', 'kepala_bagian')")->orderBy('name')->get(['id', 'name', 'role']);
    }

    public static function jumlahLulus(Lamaran $lamaran): int
    {
        return $lamaran->interviewJadwals->where('hasil_status', InterviewJadwal::HASIL_LULUS)->count();
    }

    /** Tombol "Konfirmasi Interview Selesai": cukup minimal N interview Lulus (tahap mana pun) & tidak ada jadwal berjalan. */
    public static function bisaKonfirmasiSelesai(Lamaran $lamaran): bool
    {
        return self::bisaJadwalkan($lamaran) && self::jumlahLulus($lamaran) >= self::minLulus();
    }

    /** Masih tahap interview, tidak ada jadwal berjalan, dan interview terakhir bukan Tidak Lulus. */
    public static function bisaJadwalkan(Lamaran $lamaran): bool
    {
        $jadwals = $lamaran->interviewJadwals;
        $terakhir = $jadwals->where('status', InterviewJadwal::STATUS_SELESAI)->sortBy('id')->last();

        return $lamaran->tahap === Lamaran::TAHAP_INTERVIEW
            && $lamaran->isProses()
            && ! $jadwals->contains(fn ($j) => $j->isTerjadwal())
            && $terakhir?->hasil_status !== InterviewJadwal::HASIL_TIDAK_LULUS;
    }

    /** Alasan lamaran belum bisa dijadwalkan (untuk laporan jadwal massal); null bila bisa. */
    public static function alasanTidakBisaJadwalkan(Lamaran $lamaran): ?string
    {
        $jadwals = $lamaran->interviewJadwals;
        $terakhir = $jadwals->where('status', InterviewJadwal::STATUS_SELESAI)->sortBy('id')->last();

        return match (true) {
            ! $lamaran->isProses() => 'lamaran tidak sedang diproses',
            $lamaran->tahap !== Lamaran::TAHAP_INTERVIEW => 'belum/sudah lewat tahap interview',
            $jadwals->contains(fn ($j) => $j->isTerjadwal()) => 'masih ada interview yang terjadwal',
            $terakhir?->hasil_status === InterviewJadwal::HASIL_TIDAK_LULUS => 'interview terakhir tidak lulus',
            default => null,
        };
    }

    /** Jadwal (tanggal/jam/lokasi/catatan) boleh diubah selama interview belum selesai. Admin: kapan saja. */
    public static function bisaUbahJadwal(User $user, InterviewJadwal $jadwal): bool
    {
        return $user->can(Izin::OVERRIDE) || self::bisaIsiHasil($user, $jadwal);
    }

    /** Pilihan interviewer untuk Admin: semua akun internal (Admin bebas memilih siapa pun). */
    public static function opsiInterviewerAdmin(): Collection
    {
        return User::whereIn('role', User::INTERNAL_ROLES)->orderBy('name')->get(['id', 'name', 'role']);
    }

    /** Yang boleh mengisi hasil: reviewer rekrutmen (Kepala SDM/GM) atau interviewer jadwal itu sendiri. */
    public static function bisaIsiHasil(User $user, InterviewJadwal $jadwal): bool
    {
        // Admin boleh mengisi/mengubah hasil kapan saja, termasuk interview yang sudah selesai/dibatalkan.
        if ($user->can(Izin::OVERRIDE)) {
            return true;
        }

        $kandidatSendiri = $user->data_pegawai_id && $user->data_pegawai_id === $jadwal->lamaran?->data_pegawai_id;

        return $jadwal->isTerjadwal()
            && (bool) $jadwal->lamaran?->isProses()
            && ! $kandidatSendiri
            && (RekrutmenAccess::canReview($user) || $jadwal->interviewer_id === $user->id);
    }
}
