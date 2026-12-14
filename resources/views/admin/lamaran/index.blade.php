@extends('layouts.admin.app')

@section('title', 'Lamaran Masuk')

@section('content')
@php
    $adaFilter = $filter->adaFilter();
    $reset = $filter->urlReset();
    $statusAktif = $filter->hanyaTugas() ? null : (request('status') === \App\Support\FilterDaftar::SEMUA ? '' : (string) request('status'));
    $param = request()->except(['status', 'page']);
    // Kartu angka: klik = saring status (saringan lain tetap).
    $kartu = [
        ['', 'Total lamaran', $hitungStatus['semua'], 'bi-collection', 'primary',
            $hitungStatus['ditolak'] . ' ditolak · ' . $hitungStatus['dibatalkan'] . ' dibatalkan'],
        ['menunggu_verifikasi', 'Baru', $hitungStatus['menunggu_verifikasi'], 'bi-hourglass-split', 'warning', 'Menunggu verifikasi berkas'],
        ['proses', 'Dalam proses', $hitungStatus['proses'], 'bi-arrow-repeat', 'info', 'Interview, onboarding, kontrak'],
        ['diterima', 'Diterima', $hitungStatus['diterima'], 'bi-check2-circle', 'success', 'Direkrut / ditetapkan'],
    ];
@endphp
<main class="dashboard-content">
    <div class="container-fluid">
        <x-page-header title="Lamaran Masuk" eyebrow="Rekrutmen" subtitle="Verifikasi, interview, kontrak, hingga keputusan akhir.">
            <x-slot:actions>
                @if ($canReview)
                    <x-button :href="route('admin.lamaran.internal.create')" icon="bi-person-plus">Tambah Kandidat Internal</x-button>
                @endif
            </x-slot:actions>
        </x-page-header>

        <section class="row g-3 mb-4" aria-label="Ringkasan status lamaran">
            @foreach ($kartu as [$status, $label, $angka, $ikon, $tone, $meta])
                <div class="col-6 col-xl-3">
                    <x-stat-card :label="$label" :value="$angka" :icon="$ikon" :tone="$tone" :meta="$meta"
                        :href="route('admin.lamaran.index', $param + ['status' => $status === '' ? \App\Support\FilterDaftar::SEMUA : $status])"
                        @class(['hr-stat-aktif' => $statusAktif === $status]) />
                </div>
            @endforeach
        </section>

        <x-card :padding="false" aria-label="Daftar lamaran">
            <x-filter-bar :filter="$filter" :count="$lamarans->total()" unit="lamaran">
                <x-slot:ekspor>
                    @include('partials.tombol-ekspor', ['eksporRoute' => 'admin.lamaran.export'])
                    @include('partials.tombol-ekspor', ['eksporRoute' => 'admin.lamaran.export-jadwal', 'eksporTeks' => 'Ekspor Jadwal'])
                </x-slot:ekspor>
            </x-filter-bar>

            @if ($canReview)
                {{-- Jadwal interview banyak pelamar sekaligus: centang pelamar yang sedang di tahap Interview, lalu "Jadwalkan Interview". --}}
                <div class="hr-bilah-pilih" id="bilahPilihLamaran" role="region" aria-label="Aksi untuk pelamar terpilih" hidden>
                    <span><i class="bi bi-check2-square" aria-hidden="true"></i> <strong data-jumlah-pilih>0</strong> pelamar dipilih</span>
                    <div class="d-flex flex-wrap gap-2 ms-auto">
                        <x-button size="sm" variant="secondary" type="button" data-bersihkan-pilih>Batal pilih</x-button>
                        <x-button size="sm" icon="bi-calendar-plus" type="button" data-bs-toggle="modal" data-bs-target="#modalInterviewMassal">Jadwalkan Interview</x-button>
                    </div>
                </div>
            @endif

            <x-table caption="Daftar lamaran" id="tabelLamaran" sticky striped scroll>
                <x-slot:head>
                    <tr>
                        @if ($canReview)
                            <th class="hr-kolom-cek">
                                <input type="checkbox" class="form-check-input" id="pilihSemuaLamaran" aria-label="Pilih semua pelamar yang bisa dijadwalkan interview di halaman ini"
                                    title="Pilih semua pelamar yang bisa dijadwalkan interview di halaman ini">
                            </th>
                        @endif
                        <th>Kandidat</th>
                        <th>Lowongan / Posisi</th>
                        {{-- Disembunyikan di tablet (768–1199) agar kolom aksi tidak terpotong; tanggal tetap tampil di bawah posisi. --}}
                        <th class="d-md-none d-xl-table-cell">Tanggal Lamar</th>
                        <th>Status</th>
                        <th class="hr-kolom-aksi">Aksi</th>
                    </tr>
                </x-slot:head>
                @forelse ($lamarans as $item)
                    @php
                        $sudahKaryawan = $item->dataPelamar?->user?->role === \App\Models\User::ROLE_STAFF;
                        $riwayat = $sudahKaryawan
                            ? collect()
                            : ($item->dataPelamar?->lamarans->where('id', '!=', $item->id) ?? collect());
                        $foto = $item->dataPelamar?->foto_path ? \App\Support\Berkas::url($item->dataPelamar->foto_path) : null;
                        $nama = $item->namaKandidat() ?? '-';
                        // Konteks dialog Tolak: jelas siapa & posisi apa yang ditolak.
                        $konteks = [
                            ['Kandidat', $nama . ($item->emailKandidat() ? ' · ' . $item->emailKandidat() : '')],
                            ['Posisi', $item->judulPosisi() . ($item->unitKerjaTujuan() ? ' · ' . $item->unitKerjaTujuan() : '')],
                            ['Tahap', $item->statusLabel()],
                        ];
                        // Bisa dijadwalkan interview (tahap interview, tak ada jadwal berjalan): baris ini boleh dicentang.
                        $bisaDijadwalkan = $canReview && \App\Support\InterviewFlow::bisaJadwalkan($item);
                    @endphp
                    <tr>
                        @if ($canReview)
                            <td class="hr-kolom-cek">
                                @if ($bisaDijadwalkan)
                                    <input type="checkbox" class="form-check-input" data-pilih-lamaran value="{{ $item->id }}" data-nama="{{ $nama }}"
                                        data-posisi="{{ $item->judulPosisi() }}" data-saran="{{ \App\Support\InterviewFlow::tahapBerikutnya($item) }}"
                                        aria-label="Pilih {{ $nama }} untuk dijadwalkan interview">
                                @endif
                            </td>
                        @endif
                        <td>
                            <div class="hr-sel-utama align-items-start">
                                <x-avatar :src="$foto" :name="$nama" size="sm" />
                                <div class="min-w-0">
                                    <a href="{{ route('admin.lamaran.show', $item) }}" class="hr-sel-judul">{{ $nama }}</a>
                                    <span class="hr-sel-sub">{{ $item->emailKandidat() ?? '-' }}</span>
                                    @if ($item->isJalurInternal())
                                        <span class="hr-sel-badge">
                                            <x-badge tone="info" icon="bi-person-check">Jalur Langsung</x-badge>
                                            @if ($item->isKandidatPegawai())<x-badge tone="info">Pegawai Yayasan</x-badge>@endif
                                        </span>
                                    @endif
                                    @if ($riwayat->isNotEmpty())
                                        <button type="button" class="btn btn-link btn-sm rk-riwayat-buka" data-bs-toggle="collapse" data-bs-target="#riwayat-{{ $item->id }}"
                                            aria-expanded="false" aria-controls="riwayat-{{ $item->id }}">
                                            <i class="bi bi-clock-history" aria-hidden="true"></i>{{ $riwayat->count() }}x lamaran sebelumnya
                                            <i class="bi bi-chevron-down rk-riwayat-panah" aria-hidden="true"></i>
                                        </button>
                                        <div class="collapse" id="riwayat-{{ $item->id }}">
                                            <ul class="rk-riwayat">
                                                @foreach ($riwayat as $r)
                                                    <li>
                                                        <div class="min-w-0">
                                                            <span class="d-block">{{ $r->lowongan?->judul ?? $r->judulPosisi() }}</span>
                                                            @if ($r->catatan_admin)<span class="hr-sel-sub fst-italic">{{ $r->catatan_admin }}</span>@endif
                                                        </div>
                                                        <x-status-badge :badge="$r->badgeClass()">{{ $r->statusLabel() }}</x-status-badge>
                                                    </li>
                                                @endforeach
                                            </ul>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </td>
                        <td>
                            <span class="d-block">{{ $item->judulPosisi() ?? '-' }}</span>
                            <span class="hr-sel-sub">{{ $item->unitKerjaTujuan() }}{{ $item->lowongan ? '' : ' · tanpa lowongan' }}</span>
                            <span class="hr-sel-sub d-none d-md-block d-xl-none">Masuk {{ optional($item->created_at)->translatedFormat('d M Y') }}</span>
                        </td>
                        <td class="d-md-none d-xl-table-cell">
                            <span class="text-nowrap">{{ optional($item->created_at)->translatedFormat('d M Y') }}</span>
                            <span class="hr-sel-sub">{{ optional($item->created_at)->diffForHumans() }}</span>
                        </td>
                        <td>
                            {{-- Status + tahap dalam satu kolom: tahap hanya relevan saat lamaran sedang diproses. --}}
                            <x-status-badge :badge="$item->badgeClass()" dot>{{ $item->isProses() ? 'Proses' : $item->statusLabel() }}</x-status-badge>
                            @if ($item->isProses())
                                <span class="hr-sel-sub mt-1">Tahap: {{ $item->tahapLabel() }}</span>
                            @endif
                        </td>
                        <td class="text-end hr-kolom-aksi">
                            {{-- Ubah status langsung (endpoint yang sudah ada): Terima verifikasi · Tolak — lalu Lihat detail. Pengganti menjaga ikon sejajar. --}}
                            <div class="hr-aksi-baris">
                                @if ($canReview)
                                    @if ($item->isMenungguVerifikasi())
                                        <form action="{{ route('admin.lamaran.verifikasi.terima', $item) }}" method="POST">
                                            @csrf
                                            <x-icon-button type="submit" icon="bi-check-lg" tone="success" label="Terima verifikasi"
                                                data-confirm="true" data-title="Terima verifikasi lamaran?" data-confirm-text="Ya, Terima" data-cancel-text="Batal"
                                                :data-text="$nama . ' — ' . $item->judulPosisi() . '. Berkas dinyatakan lengkap dan kandidat lanjut ke tahap Interview 1.'" />
                                        </form>
                                    @else
                                        <span class="hr-ikon-btn invisible" aria-hidden="true"></span>
                                    @endif
                                    @if ($item->isMenungguVerifikasi() || $item->isProses())
                                        <x-icon-button icon="bi-x-lg" tone="danger" label="Tolak lamaran" data-tolak-lamaran
                                            :data-url="$item->isMenungguVerifikasi() ? route('admin.lamaran.verifikasi.tolak', $item) : route('admin.lamaran.tolak', $item)"
                                            :data-konteks="json_encode($konteks, JSON_UNESCAPED_UNICODE)" />
                                    @else
                                        <span class="hr-ikon-btn invisible" aria-hidden="true"></span>
                                    @endif
                                @endif
                                <x-icon-button icon="bi-eye" label="Lihat detail" :href="route('admin.lamaran.show', $item)" />
                            </div>
                        </td>
                    </tr>
                @empty
                    <x-table-empty :colspan="$canReview ? 6 : 5" :icon="$adaFilter ? 'bi-search' : 'bi-inbox'"
                        :title="$adaFilter ? 'Tidak ada lamaran yang cocok' : 'Belum ada lamaran masuk'">
                        {{ $adaFilter ? 'Coba kata kunci lain atau reset filter untuk melihat semua lamaran.' : 'Lamaran dari halaman karier dan kandidat yang ditambahkan langsung akan tampil di sini.' }}
                        <x-slot:action>
                            @if ($adaFilter)
                                <x-button :href="$reset" variant="secondary" icon="bi-x-circle">Reset filter</x-button>
                            @elseif ($canReview)
                                <x-button :href="route('admin.lamaran.internal.create')" icon="bi-person-plus">Tambah Kandidat Internal</x-button>
                            @endif
                        </x-slot:action>
                    </x-table-empty>
                @endforelse
            </x-table>

            @if ($lamarans->hasPages())
                <x-slot:footer><x-pagination :paginator="$lamarans" /></x-slot:footer>
            @endif
        </x-card>
    </div>
</main>

@if ($canReview)
    {{-- Dialog Tolak (verifikasi.tolak / tolak): alasan wajib, dikirim sebagai catatan_admin seperti di halaman detail. --}}
    <x-modal id="modalTolakLamaran" title="Tolak lamaran?" icon="bi-x-octagon" tone="danger">
        <form method="POST" id="formTolakLamaran" novalidate>
            @csrf
            <p class="mb-3">Lamaran berikut akan <strong>ditolak</strong> dan prosesnya berhenti. Alasan tersimpan sebagai catatan dan terlihat oleh kandidat.</p>
            <dl class="hr-konteks" data-konteks></dl>
            <div class="mt-3">
                <label class="form-label required" for="tolak-lamaran-alasan">Alasan penolakan</label>
                <textarea name="catatan_admin" id="tolak-lamaran-alasan" class="form-control" rows="3" maxlength="1000" required
                    placeholder="Tulis alasan yang jelas, contoh: kualifikasi pendidikan belum sesuai persyaratan lowongan."></textarea>
                <div class="invalid-feedback">Alasan penolakan wajib diisi.</div>
            </div>
        </form>
        <x-slot:footer>
            <x-button variant="secondary" data-bs-dismiss="modal">Batal</x-button>
            <x-button type="submit" variant="danger" form="formTolakLamaran" icon="bi-x-lg" data-kirim-tolak>Ya, Tolak</x-button>
        </x-slot:footer>
    </x-modal>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const modal = document.getElementById('modalTolakLamaran');
            const form = document.getElementById('formTolakLamaran');
            const alasan = document.getElementById('tolak-lamaran-alasan');
            const kirim = modal.querySelector('[data-kirim-tolak]');
            const dl = modal.querySelector('[data-konteks]');

            // Buka dialog dari ikon Tolak di baris mana pun: isi tujuan form + konteks kandidat.
            document.addEventListener('click', function (e) {
                const tombol = e.target.closest('[data-tolak-lamaran]');
                if (!tombol) return;
                form.action = tombol.dataset.url;
                form.classList.remove('was-validated');
                alasan.value = '';
                let konteks = [];
                try { konteks = JSON.parse(tombol.dataset.konteks || '[]'); } catch (err) { konteks = []; }
                dl.replaceChildren();
                konteks.forEach(function ([label, nilai]) {
                    if (!nilai) return;
                    const dt = document.createElement('dt');
                    const dd = document.createElement('dd');
                    dt.textContent = label;
                    dd.textContent = nilai;
                    dl.append(dt, dd);
                });
                bootstrap.Modal.getOrCreateInstance(modal).show();
            });
            modal.addEventListener('shown.bs.modal', function () { alasan.focus(); });

            // Kirim: alasan wajib diisi, lalu kunci tombol agar tidak terkirim dua kali.
            form.addEventListener('submit', function (e) {
                alasan.value = alasan.value.trim();
                form.classList.add('was-validated');
                if (!form.checkValidity()) {
                    e.preventDefault();
                    alasan.focus();
                    return;
                }
                kirim.disabled = true;
                kirim.setAttribute('aria-busy', 'true');
                kirim.insertAdjacentHTML('afterbegin', '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>');
            });
            // Kembali lewat tombol Back (halaman dari cache): lepas kunci tombol.
            window.addEventListener('pageshow', function (e) {
                if (!e.persisted) return;
                kirim.disabled = false;
                kirim.removeAttribute('aria-busy');
                kirim.querySelector('.spinner-border')?.remove();
            });
        });
    </script>

    {{-- Jadwal interview massal: satu tahap, satu interviewer, satu tanggal & tempat; jam berurutan (slot per pelamar) atau bersamaan. --}}
    <x-modal id="modalInterviewMassal" title="Jadwalkan Interview — Banyak Pelamar" icon="bi-calendar-plus" size="lg" scrollable>
        <form action="{{ route('admin.lamaran.interview.massal') }}" method="POST" id="formInterviewMassal"
            data-confirm="Jadwalkan interview untuk pelamar terpilih? Setiap pelamar dan interviewer mendapat pemberitahuan.">
            @csrf
            <div data-isi-id></div>
            <div class="row g-3">
                <div class="col-12">
                    <div class="hr-subbagian-sub mb-1"><strong data-jumlah-pilih>0</strong> pelamar dipilih (urutan = urutan di tabel):</div>
                    <ol class="hr-daftar-massal small mb-0" data-daftar-pilih aria-live="polite"></ol>
                    <p class="form-text mb-0 mt-1" data-catatan-tahap hidden></p>
                </div>

                <div class="col-6 col-md-4">
                    <label class="form-label required" for="im-tahap">Tahap</label>
                    <select name="tahap_interview" id="im-tahap" class="form-select" required>
                        @foreach (\App\Models\InterviewJadwal::tahapPilihan() as $tv => $tl)
                            <option value="{{ $tv }}" @selected((int) old('tahap_interview', 1) === $tv)>{{ $tl }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-8">
                    <label class="form-label required" for="im-interviewer">Interviewer</label>
                    <select name="interviewer" id="im-interviewer" class="form-select" required>
                        <option value="">Pilih interviewer</option>
                        <option value="kepala_bagian" @selected(old('interviewer') === 'kepala_bagian')>Kepala bagian tujuan tiap pelamar</option>
                        @foreach ($opsiInterviewerMassal as $opt)
                            <option value="{{ $opt->id }}" @selected((string) old('interviewer') === (string) $opt->id)>{{ $opt->name }} ({{ $opt->roleLabel() }})</option>
                        @endforeach
                    </select>
                </div>

                <div class="col-md-6">
                    <label class="form-label required" for="im-tanggal">Tanggal</label>
                    <input type="date" name="tanggal" id="im-tanggal" class="form-control" required
                        value="{{ old('tanggal', \App\Support\Kalender::hariKerjaTerdekat(now())->format('Y-m-d')) }}"
                        @unless (auth()->user()->can('sistem.override')) min="{{ now()->format('Y-m-d') }}" @endunless>
                </div>
                <div class="col-md-6">
                    <label class="form-label required" for="im-mulai">Jam mulai (pelamar pertama)</label>
                    <input type="time" name="waktu_mulai" id="im-mulai" class="form-control" required value="{{ old('waktu_mulai', '08:00') }}">
                </div>

                <div class="col-12">
                    <fieldset class="hr-field mb-0">
                        <legend class="form-label required">Pembagian jam</legend>
                        <div class="hr-opsi-grup">
                            <label class="hr-opsi" for="im-mode-urut">
                                <input type="radio" class="form-check-input" name="mode" id="im-mode-urut" value="berurutan" @checked(old('mode', 'berurutan') === 'berurutan')>
                                <span><strong>Berurutan</strong><small>Tiap pelamar mendapat slot sendiri: jam mulai + durasi + jeda.</small></span>
                            </label>
                            <label class="hr-opsi" for="im-mode-sama">
                                <input type="radio" class="form-check-input" name="mode" id="im-mode-sama" value="bersamaan" @checked(old('mode') === 'bersamaan')>
                                <span><strong>Jam yang sama</strong><small>Semua pelamar jam yang sama (mis. tes/wawancara kelompok).</small></span>
                            </label>
                        </div>
                    </fieldset>
                </div>
                <div class="col-6 col-md-4" data-bagian-urut>
                    <label class="form-label required" for="im-durasi">Durasi per pelamar (menit)</label>
                    <input type="number" name="durasi" id="im-durasi" class="form-control" min="5" max="240" step="5" value="{{ old('durasi', 30) }}">
                </div>
                <div class="col-6 col-md-4" data-bagian-urut>
                    <label class="form-label" for="im-jeda">Jeda antar pelamar (menit)</label>
                    <input type="number" name="jeda" id="im-jeda" class="form-control" min="0" max="120" step="5" value="{{ old('jeda', 0) }}">
                </div>
                <div class="col-md-4" data-bagian-sama hidden>
                    <label class="form-label" for="im-selesai">Jam selesai <span class="hr-field-opsional">(opsional)</span></label>
                    <input type="time" name="waktu_selesai" id="im-selesai" class="form-control" value="{{ old('waktu_selesai') }}">
                </div>

                <div class="col-12">
                    <div class="hr-subbagian-sub mb-1">Pratinjau jam</div>
                    <ol class="hr-daftar-massal small mb-0" data-pratinjau aria-live="polite"></ol>
                </div>

                <div class="col-12">
                    <label class="form-label" for="im-lokasi">Tempat / Link <span class="hr-field-opsional">(opsional)</span></label>
                    <input type="text" name="lokasi" id="im-lokasi" class="form-control" maxlength="255" value="{{ old('lokasi') }}"
                        placeholder="Nama tempat atau link, contoh: Ruang Rapat Lt. 2" data-lokasi-peta>
                </div>
                <div class="col-12">
                    <label class="form-label" for="im-catatan">Catatan untuk pelamar <span class="hr-field-opsional">(opsional)</span></label>
                    <input type="text" name="catatan" id="im-catatan" class="form-control" maxlength="1000" value="{{ old('catatan') }}"
                        placeholder="Pesan untuk kandidat, contoh: bawa berkas asli dan datang 15 menit lebih awal">
                </div>
            </div>
        </form>
        <x-slot:footer>
            <x-button variant="secondary" data-bs-dismiss="modal">Batal</x-button>
            <x-button type="submit" form="formInterviewMassal" icon="bi-calendar-check" data-kirim-massal>Jadwalkan Semua</x-button>
        </x-slot:footer>
    </x-modal>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const tabel = document.getElementById('tabelLamaran');
            const bilah = document.getElementById('bilahPilihLamaran');
            const form = document.getElementById('formInterviewMassal');
            if (!tabel || !bilah || !form) return;
            const semua = document.getElementById('pilihSemuaLamaran');
            const kotak = () => Array.from(tabel.querySelectorAll('[data-pilih-lamaran]'));
            const terpilih = () => kotak().filter((c) => c.checked);
            const f = (n) => form.elements[n];
            const wadahId = form.querySelector('[data-isi-id]');
            const daftar = form.querySelector('[data-daftar-pilih]');
            const pratinjau = form.querySelector('[data-pratinjau]');
            const catatanTahap = form.querySelector('[data-catatan-tahap]');
            const pad = (n) => String(n).padStart(2, '0');
            const jam = (m) => pad(Math.floor(m / 60) % 24) + ':' + pad(m % 60);
            const menit = (s) => { const [h, m] = (s || '').split(':').map(Number); return Number.isFinite(h) && Number.isFinite(m) ? h * 60 + m : null; };
            const item = (teks) => { const li = document.createElement('li'); li.textContent = teks; return li; };

            function pratinjauJam() {
                pratinjau.replaceChildren();
                const dipilih = terpilih();
                const awal = menit(f('waktu_mulai').value);
                const urut = f('mode').value === 'berurutan' || form.querySelector('[name=mode]:checked').value === 'berurutan';
                if (awal === null || !dipilih.length) { pratinjau.append(item('Isi jam mulai untuk melihat pratinjau.')); return; }
                const durasi = +f('durasi').value || 0, jeda = +f('jeda').value || 0;
                dipilih.forEach((c, i) => {
                    const a = urut ? awal + i * (durasi + jeda) : awal;
                    const z = urut ? a + durasi : menit(f('waktu_selesai').value);
                    const lewat = urut && a + durasi >= 24 * 60;
                    pratinjau.append(item(c.dataset.nama + ' — ' + jam(a) + (z !== null ? '–' + jam(z) : '') + (lewat ? ' (melewati tengah malam!)' : '')));
                });
            }

            function segarkan() {
                const dipilih = terpilih();
                bilah.hidden = dipilih.length === 0;
                bilah.querySelectorAll('[data-jumlah-pilih]').forEach((e) => { e.textContent = dipilih.length; });
                form.querySelectorAll('[data-jumlah-pilih]').forEach((e) => { e.textContent = dipilih.length; });
                if (semua) {
                    const semuaKotak = kotak();
                    semua.checked = semuaKotak.length > 0 && dipilih.length === semuaKotak.length;
                    semua.indeterminate = dipilih.length > 0 && dipilih.length < semuaKotak.length;
                }
                // Id pelamar terkirim sebagai lamaran_ids[] (urutan = urutan tabel).
                wadahId.replaceChildren();
                daftar.replaceChildren();
                dipilih.forEach((c) => {
                    const i = document.createElement('input');
                    i.type = 'hidden'; i.name = 'lamaran_ids[]'; i.value = c.value;
                    wadahId.append(i);
                    daftar.append(item(c.dataset.nama + (c.dataset.posisi ? ' — ' + c.dataset.posisi : '')));
                });
                // Tahap awal = saran terkecil di antara pelamar terpilih; beri tahu bila sarannya berbeda-beda.
                const saran = [...new Set(dipilih.map((c) => +c.dataset.saran).filter(Boolean))].sort((a, b) => a - b);
                catatanTahap.hidden = saran.length < 2;
                catatanTahap.textContent = saran.length < 2 ? '' : 'Pelamar terpilih berada di tahap berbeda (saran tahap: ' + saran.join(', ') + '). Satu jadwal massal memakai satu tahap yang sama untuk semua — pilih yang sesuai.';
                pratinjauJam();
            }

            tabel.addEventListener('change', function (e) {
                if (e.target === semua) { kotak().forEach((c) => { c.checked = semua.checked; }); }
                if (e.target === semua || e.target.matches('[data-pilih-lamaran]')) segarkan();
            });
            bilah.querySelector('[data-bersihkan-pilih]').addEventListener('click', function () { kotak().forEach((c) => { c.checked = false; }); segarkan(); });

            // Buka dialog: tahap awal mengikuti saran, bagian durasi/jam selesai mengikuti pilihan pembagian jam.
            const bagianMode = () => {
                const urut = form.querySelector('[name=mode]:checked').value === 'berurutan';
                form.querySelectorAll('[data-bagian-urut]').forEach((e) => { e.hidden = !urut; });
                form.querySelectorAll('[data-bagian-sama]').forEach((e) => { e.hidden = urut; });
                f('durasi').required = urut;
                pratinjauJam();
            };
            document.getElementById('modalInterviewMassal').addEventListener('show.bs.modal', function () {
                const saran = terpilih().map((c) => +c.dataset.saran).filter(Boolean);
                if (saran.length && !@json((bool) old('tahap_interview'))) f('tahap_interview').value = Math.min(...saran);
                bagianMode();
            });
            form.querySelectorAll('[name=mode]').forEach((r) => r.addEventListener('change', bagianMode));
            ['waktu_mulai', 'durasi', 'jeda', 'waktu_selesai'].forEach((n) => f(n).addEventListener('input', pratinjauJam));

            // Cegah kirim ganda.
            form.addEventListener('submit', function () {
                const t = document.querySelector('[data-kirim-massal]');
                if (t) { t.disabled = true; t.setAttribute('aria-busy', 'true'); }
            });
            window.addEventListener('pageshow', function (e) {
                if (!e.persisted) return;
                const t = document.querySelector('[data-kirim-massal]');
                if (t) { t.disabled = false; t.removeAttribute('aria-busy'); }
            });

            // Setelah galat validasi: pilihan semula dikembalikan (dialog dibuka ulang oleh modal-galat).
            const lama = @json(array_map('strval', (array) old('lamaran_ids', [])));
            if (lama.length) kotak().forEach((c) => { c.checked = lama.includes(c.value); });
            bagianMode();
            segarkan();
        });
    </script>
@endif
@endsection
