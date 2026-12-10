{{--
    Modal "Tetapkan Absen" (satu untuk seluruh halaman). Dibuka oleh tombol ber-atribut data-koreksi='{...}'
    (lihat _tombol-koreksi). Alur: 1) pilih satu → 2) tulis keterangan.
    Yang bisa dipilih hanya yang memang diisi manual; Hadir, Telat, Izin, Cuti, Alpa, dst. terisi otomatis.
    Form di badan modal; tombol Simpan di kaki memakai form="formKoreksi" (pola x-modal Batch 4).
--}}
@php
    $ikAbs = \App\Support\Absensi\TampilanAbsensi::IKON;
    // status_manual => [judul, penjelasan, ikon]. Kosong = isi jam (status dihitung otomatis dari jam).
    $opsiTetapkan = ['' => ['Jam masuk / pulang', 'Lupa finger atau jam di mesin keliru', 'bi-clock']];
    $penjelasan = [
        \App\Models\Absensi::MANUAL_IZIN_KULIAH => ['Tidak masuk karena kuliah', 'bi-mortarboard'],
        \App\Models\Absensi::MANUAL_SAKIT => ['Tidak masuk karena sakit', 'bi-thermometer-half'],
        \App\Models\Absensi::MANUAL_SAKIT_SURAT => ['Ada surat dokter', 'bi-file-earmark-medical'],
        \App\Models\Absensi::MANUAL_DINAS_LUAR => ['Tugas di luar kantor', 'bi-briefcase'],
    ];
    foreach (\App\Models\Absensi::STATUS_DIISI as $kunci) {
        $opsiTetapkan[$kunci] = [\App\Models\Absensi::STATUS_MANUAL[$kunci], ...$penjelasan[$kunci]];
    }
@endphp
<x-modal id="modalKoreksi" title="Tetapkan Absen" :icon="$ikAbs['koreksi']" size="lg" scrollable>
    <form method="POST" id="formKoreksi" novalidate>
        @csrf
        <input type="hidden" name="tanggal">
        <input type="hidden" name="aksi" value="simpan">

        <dl class="hr-konteks mb-4">
            <dt>Tanggal</dt><dd data-k="judul"></dd>
            <dt>Jam kerja</dt><dd data-k="jadwal"></dd>
            <dt><i class="bi {{ $ikAbs['mesin'] }} me-1" aria-hidden="true"></i>Jam di mesin</dt><dd><span class="abs-jam" data-k="scan"></span></dd>
            <dt>Status sekarang</dt><dd data-k="status"></dd>
        </dl>

        <fieldset class="mb-3">
            <legend class="abs-langkah-form">1. Tetapkan Absen</legend>
            <div class="hr-opsi-grup abs-opsi-tetapkan">
                @foreach ($opsiTetapkan as $nilai => [$judulOpsi, $teks, $ikon])
                    <label class="hr-opsi {{ $nilai === '' ? 'abs-opsi-lebar' : '' }}" for="km-{{ $nilai ?: 'jam' }}">
                        <input class="form-check-input" type="radio" name="status_manual" value="{{ $nilai }}" id="km-{{ $nilai ?: 'jam' }}">
                        <span><strong><i class="bi {{ $ikon }}" aria-hidden="true"></i>{{ $judulOpsi }}</strong><small>{{ $teks }}</small></span>
                    </label>
                @endforeach
            </div>
        </fieldset>

        <div class="row g-3 mb-3" data-k="isian-jam">
            <div class="col-6"><x-input type="time" name="jam_masuk" id="k-masuk" label="Jam masuk" field-class="mb-0" /></div>
            <div class="col-6"><x-input type="time" name="jam_keluar" id="k-keluar" label="Jam pulang" field-class="mb-0" /></div>
        </div>

        <details class="abs-otomatis mb-4">
            <summary><i class="bi bi-info-circle" aria-hidden="true"></i>Status lain terisi otomatis, tidak perlu dipilih</summary>
            <dl>
                <dt>Hadir, Telat, Pulang Cepat, Tidak Scan Pulang</dt><dd>dihitung dari jam finger atau jam yang diisi di atas</dd>
                <dt>Izin (Tidak Masuk)</dt><dd>dari menu Izin yang sudah disetujui</dd>
                <dt>Cuti</dt><dd>dari pengajuan cuti yang sudah disetujui</dd>
                <dt>Alpa</dt><dd>hari kerja tanpa scan dan tanpa keterangan</dd>
            </dl>
        </details>

        <label class="form-label abs-langkah-form required d-block" for="k-alasan">2. Keterangan</label>
        @foreach (\App\Support\Absensi\TampilanAbsensi::ALASAN_CEPAT as $nilai => $daftar)
            <div class="abs-chip-baris mb-2" role="group" aria-label="Keterangan cepat" data-untuk="{{ $nilai }}">
                @foreach ($daftar as $a)
                    <button type="button" class="hr-chip" data-alasan="{{ $a }}" aria-pressed="false">{{ $a }}</button>
                @endforeach
            </div>
        @endforeach
        <x-textarea name="alasan" id="k-alasan" rows="2" maxlength="500" placeholder="Contoh: lupa scan pulang" required />
        <p class="form-text mb-0">Keterangan ini ikut tampil di file ekspor.</p>
    </form>

    <x-slot:footer>
        <x-button variant="ghost" icon="bi-arrow-counterclockwise" class="me-auto" data-k="reset">Kembalikan ke otomatis</x-button>
        <x-button variant="secondary" data-bs-dismiss="modal">Batal</x-button>
        <x-button type="submit" form="formKoreksi" icon="bi-check-lg">Simpan</x-button>
    </x-slot:footer>
</x-modal>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        const modal = document.getElementById('modalKoreksi');
        const form = document.getElementById('formKoreksi');
        if (!form) return;
        const k = (n) => modal.querySelector('[data-k="' + n + '"]');
        const judul = document.getElementById('modalKoreksi-judul');
        const alasan = form.alasan;
        const radio = form.querySelectorAll('[name="status_manual"]');
        // Chip pilihan: tanda aktif + aria-pressed (dibaca pembaca layar sebagai tombol yang ditekan).
        const tandai = (daftar, pilih) => daftar.forEach((b) => { b.classList.toggle('is-active', b === pilih); b.setAttribute('aria-pressed', b === pilih ? 'true' : 'false'); });

        // Isian jam hanya untuk pilihan "Jam masuk / pulang"; chip keterangan mengikuti pilihan.
        function pilih(status) {
            radio.forEach((r) => { r.checked = r.value === status; });
            k('isian-jam').hidden = status !== '';
            form.querySelectorAll('[data-untuk]').forEach((el) => { el.hidden = el.dataset.untuk !== status; });
            tandai(form.querySelectorAll('[data-alasan]'), null);
        }

        radio.forEach((r) => r.addEventListener('change', () => pilih(r.value)));
        form.querySelectorAll('[data-alasan]').forEach((b) => b.addEventListener('click', function () {
            alasan.value = b.dataset.alasan;
            alasan.dispatchEvent(new Event('input', { bubbles: true })); // perbarui penghitung karakter
            tandai(form.querySelectorAll('[data-alasan]'), b);
        }));

        document.querySelectorAll('[data-koreksi]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                const d = JSON.parse(btn.dataset.koreksi);
                form.action = d.url;
                form.tanggal.value = d.tanggal;
                form.aksi.value = 'simpan';
                judul.textContent = d.nama;
                k('judul').textContent = d.label;
                k('jadwal').textContent = d.jadwal || 'Bukan hari kerja / belum diatur';
                k('scan').innerHTML = (d.scan_masuk || '<span class="abs-jam is-kosong">–</span>') + ' → ' + (d.scan_keluar || '<span class="abs-jam is-kosong">–</span>');
                k('status').textContent = d.status_kini + (d.dikoreksi ? ' (ditetapkan manual)' : ' (otomatis)');
                form.jam_masuk.value = d.masuk || '';
                form.jam_keluar.value = d.keluar || '';
                alasan.value = d.alasan || '';
                alasan.dispatchEvent(new Event('input', { bubbles: true }));
                pilih(Array.from(radio).some((r) => r.value === d.status) ? d.status : '');
                k('reset').hidden = !d.dikoreksi;
                bootstrap.Modal.getOrCreateInstance(modal).show();
            });
        });

        // Validasi di sini (form novalidate) agar pesannya jelas & seragam, bukan tooltip bawaan browser.
        const tahan = function (e, judulPesan, teks, fokus) {
            e.preventDefault();
            e.stopImmediatePropagation();
            Swal.fire({ icon: 'info', title: judulPesan, text: teks || '', confirmButtonColor: '#880f12' }).then(() => fokus && fokus.focus());
        };
        form.addEventListener('submit', function (e) {
            if (form.aksi.value === 'reset') return;
            if (form.querySelector('[name="status_manual"]:checked')?.value === '') {
                if (!form.jam_masuk.value && !form.jam_keluar.value) return tahan(e, 'Isi jam masuk atau pulang', '', form.jam_masuk);
                if (form.jam_masuk.value && form.jam_keluar.value && form.jam_keluar.value <= form.jam_masuk.value) return tahan(e, 'Jam pulang harus setelah jam masuk', '', form.jam_keluar);
            }
            if (!alasan.value.trim()) return tahan(e, 'Isi keterangan', 'Klik salah satu pilihan cepat, atau tulis sendiri.', alasan);
        }, true);

        k('reset').addEventListener('click', function () {
            Swal.fire({
                icon: 'question', title: 'Kembalikan ke otomatis?', text: 'Hari ini kembali mengikuti mesin finger dan pengajuan yang sudah disetujui.',
                showCancelButton: true, confirmButtonColor: '#880f12', confirmButtonText: 'Ya, kembalikan', cancelButtonText: 'Tidak', reverseButtons: true,
            }).then(function (r) {
                if (!r.isConfirmed) return;
                form.aksi.value = 'reset';
                alasan.required = false;
                form.submit();
            });
        });
        modal.addEventListener('hidden.bs.modal', () => { alasan.required = true; });
        // Fokus selalu di dalam modal saat terbuka (Esc & Tab langsung berfungsi walau pop-up lain baru ditutup).
        modal.addEventListener('shown.bs.modal', () => (form.querySelector('[name="status_manual"]:checked') || form.alasan).focus({ preventScroll: true }));
    });
</script>
