{{-- Jendela per tanggal: dibuka dari kotak kalender. Berisi tanggal merah & dispensasi masuk hari itu. --}}
@php
    $liburTanggal = $libur->map(fn ($h) => ['nama' => $h->nama, 'jenis' => $h->jenis, 'keterangan' => $h->keterangan, 'aktif' => $h->aktif]);
    $tanggalBerisi = $libur->keys()->merge($dispensasi->keys())->unique();
    $tabAwal = $bisaKelola ? 'merah' : 'dispensasi';
@endphp
<x-modal id="modalHari" title="Atur Tanggal" icon="bi-calendar-event" scrollable>
    <x-input type="date" name="hari_tanggal" id="hari-tanggal" label="Tanggal" :value="now()->toDateString()" required />

    {{-- Yang sudah ada di tanggal tersebut. --}}
    @foreach ($tanggalBerisi as $iso)
        <div data-isi-tanggal="{{ $iso }}" hidden>
            @if ($h = $libur->get($iso))
                <div class="kl-ada">
                    <div class="min-w-0">
                        <span class="d-block fw-semibold">{{ $h->nama }}</span>
                        <small class="text-muted">{{ $h->jenisLabel() }}{{ $h->aktif ? '' : ' · nonaktif (tetap masuk)' }}</small>
                    </div>
                    @if ($bisaKelola)
                        <div class="d-flex gap-1">
                            <form action="{{ route('kalender.alih', $h) }}" method="POST" class="m-0"
                                data-confirm="{{ $h->aktif ? 'Nonaktifkan ' . $h->nama . '? Tanggal ini dihitung hari kerja biasa.' : 'Aktifkan lagi ' . $h->nama . ' sebagai tanggal merah?' }}">
                                @csrf
                                <x-icon-button type="submit" :icon="$h->aktif ? 'bi-toggle-on' : 'bi-toggle-off'" :label="$h->aktif ? 'Nonaktifkan tanggal merah' : 'Aktifkan tanggal merah'" />
                            </form>
                            @unless ($h->dariApi())
                                <form action="{{ route('kalender.destroy', $h) }}" method="POST" class="m-0" data-confirm="Hapus tanggal merah {{ $h->nama }}?">
                                    @csrf @method('DELETE')
                                    <x-icon-button type="submit" icon="bi-trash" label="Hapus tanggal merah" tone="danger" />
                                </form>
                            @endunless
                        </div>
                    @endif
                </div>
            @endif
            @foreach ($dispensasi[$iso] ?? [] as $z)
                <div class="kl-ada">
                    <div class="min-w-0">
                        <span class="d-block fw-semibold">{{ $z->jam_sampai ? 'Masuk sampai ' . $z->jamSampai() : 'Izin telat ' . $z->menit . ' menit' }}</span>
                        <small class="text-muted">{{ $z->sasaranLabel() }} · {{ $z->alasan }}</small>
                    </div>
                    @if ($bisaDispensasi)
                        <form action="{{ route('admin.absensi.izin.destroy', $z) }}" method="POST" class="m-0"
                            data-confirm="Hapus dispensasi ini? Status absensi tanggal tersebut dihitung ulang.">
                            @csrf @method('DELETE')
                            <x-icon-button type="submit" icon="bi-trash" label="Hapus dispensasi" tone="danger" />
                        </form>
                    @endif
                </div>
            @endforeach
        </div>
    @endforeach

    @if ($bisaKelola && $bisaDispensasi)
        <div class="hr-segmen mb-3" role="radiogroup" aria-label="Yang ditambahkan">
            <input type="radio" class="btn-check" name="tab_hari" value="merah" id="tab-merah" checked>
            <label for="tab-merah">Tanggal merah</label>
            <input type="radio" class="btn-check" name="tab_hari" value="dispensasi" id="tab-dispensasi">
            <label for="tab-dispensasi">Dispensasi masuk</label>
        </div>
    @endif

    @if ($bisaKelola)
        <form action="{{ route('kalender.store') }}" method="POST" id="formMerah" data-tab="merah" data-confirm="Simpan tanggal merah ini?" @if ($tabAwal !== 'merah') hidden @endif>
            @csrf
            <input type="hidden" name="mulai" data-salin-tanggal>
            <x-input name="nama" id="kl-nama" label="Nama" maxlength="150" placeholder="Contoh: Milad Yayasan Abdurrab" required />
            <x-select name="jenis" id="kl-jenis" label="Jenis" :options="\App\Models\HariLibur::JENIS" selected="yayasan" placeholder="Pilih jenis" required />
            <x-input name="selesai" id="kl-selesai" type="date" label="Sampai tanggal" optional help="Isi bila liburnya lebih dari satu hari." />
            <x-input name="keterangan" id="kl-keterangan" label="Keterangan" optional maxlength="255" placeholder="Contoh: cuti bersama" field-class="mb-0" />
        </form>
    @endif

    @if ($bisaDispensasi)
        <form action="{{ route('kalender.dispensasi') }}" method="POST" id="formDispensasi" data-tab="dispensasi" data-confirm="Simpan dispensasi masuk ini?" @if ($tabAwal !== 'dispensasi') hidden @endif>
            @csrf
            <input type="hidden" name="tanggal" data-salin-tanggal>
            <x-input type="time" name="jam_sampai" id="kl-jam-sampai" label="Boleh datang sampai jam" required
                help="Datang sampai jam ini dicatat Telat Izin, tidak dihitung Telat. Lewat dari itu dihitung telat seperti biasa." />
            <x-select name="sasaran" id="kl-sasaran" label="Berlaku untuk" :options="['semua' => 'Semua pegawai', 'unit' => 'Satu bagian']" selected="semua" required />
            <div data-bagian hidden>
                <x-select name="unit_kerja" id="kl-unit" label="Bagian" :options="$unitOpsi" placeholder="Pilih bagian" />
            </div>
            <x-input name="alasan" id="kl-alasan" label="Alasan" maxlength="255" placeholder="Contoh: Hujan deras" list="kl-alasan-umum" required field-class="mb-0" />
            <datalist id="kl-alasan-umum">
                @foreach (['Hujan deras', 'Banjir / jalan tergenang', 'Gangguan listrik', 'Acara yayasan', 'Rapat di luar'] as $a)<option value="{{ $a }}"></option>@endforeach
            </datalist>
            <p class="form-text mb-0 mt-2">Untuk pegawai tertentu atau izin pulang cepat, gunakan menu <a href="{{ route('admin.absensi.izin') }}" class="link-primary text-decoration-underline">Absensi → Izin Telat</a>.</p>
        </form>
    @endif

    <x-slot:footer>
        <x-button variant="secondary" data-bs-dismiss="modal">Batal</x-button>
        <x-button type="submit" :form="$tabAwal === 'merah' ? 'formMerah' : 'formDispensasi'" icon="bi-check-lg" data-simpan-hari>Simpan</x-button>
    </x-slot:footer>
</x-modal>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        const modal = document.getElementById('modalHari');
        const tanggal = document.getElementById('hari-tanggal');
        const merah = document.getElementById('formMerah');
        const LIBUR = @json($liburTanggal);

        // Tanggal dipilih: salin ke form, tampilkan yang sudah ada, dan isi ulang data tanggal merahnya.
        const pilihTanggal = () => {
            modal.querySelectorAll('[data-salin-tanggal]').forEach((i) => { i.value = tanggal.value; });
            modal.querySelectorAll('[data-isi-tanggal]').forEach((el) => { el.hidden = el.dataset.isiTanggal !== tanggal.value; });
            if (merah) {
                const l = LIBUR[tanggal.value];
                merah.nama.value = l ? l.nama : '';
                merah.jenis.value = l ? l.jenis : 'yayasan';
                merah.keterangan.value = l ? (l.keterangan || '') : '';
                merah.selesai.value = '';
                merah.selesai.min = tanggal.value;
            }
        };
        tanggal.addEventListener('change', pilihTanggal);

        modal.querySelectorAll('[name="tab_hari"]').forEach((r) => r.addEventListener('change', () => {
            modal.querySelectorAll('[data-tab]').forEach((f) => { f.hidden = f.dataset.tab !== r.value; });
            modal.querySelector('[data-simpan-hari]').setAttribute('form', r.value === 'merah' ? 'formMerah' : 'formDispensasi');
        }));

        const sasaran = document.getElementById('kl-sasaran');
        if (sasaran) {
            const atur = () => {
                const satu = sasaran.value === 'unit';
                modal.querySelector('[data-bagian]').hidden = !satu;
                document.getElementById('kl-unit').required = satu;
            };
            sasaran.addEventListener('change', atur);
            atur();
        }

        // Klik / Enter pada kotak kalender → buka jendela untuk tanggal itu.
        const buka = (sel) => {
            tanggal.value = sel.dataset.tanggal;
            pilihTanggal();
            bootstrap.Modal.getOrCreateInstance(modal).show();
        };
        document.querySelectorAll('.kl-sel.bisa-pilih').forEach((sel) => {
            sel.addEventListener('click', () => buka(sel));
            sel.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); buka(sel); } });
        });
        // Tombol "Atur Tanggal" di kepala halaman memakai tanggal yang sedang terisi (bawaan hari ini).
        modal.addEventListener('show.bs.modal', pilihTanggal);
    });
</script>
<style>
    .kl-ada { display: flex; align-items: center; justify-content: space-between; gap: var(--hr-space-3); padding: var(--hr-space-2) var(--hr-space-3); border: 1px solid var(--admin-border); border-radius: 8px; background: var(--admin-surface-soft); margin-bottom: var(--hr-space-2); font-size: var(--hr-text-sm); }
</style>
