/*
 * Isian lokasi: ketik manual ATAU pilih titik dari peta.
 * Pasang dengan atribut  data-lokasi-peta  pada <input type="text" name="lokasi">.
 *
 * Nilai yang dikirim tetap SATU kolom teks (aturan sama dengan App\Support\Lokasi):
 *   "Ruang Rapat Lt. 2"                      → teks manual (tidak bisa diklik)
 *   "Kantor SDM | https://www.google.com/maps?q=0.5,101.4" → nama + titik peta (tautan Google Maps)
 *   "https://www.google.com/maps?q=0.5,101.4" → titik peta tanpa nama
 * Isian asli dijadikan hidden; yang tampil: kolom nama tempat + tombol "Peta" + penanda titik terpilih.
 * Peta: Leaflet + OpenStreetMap (tanpa API key), dimuat hanya saat tombol Peta diklik. Hasil = tautan Google Maps.
 */
(function () {
    'use strict';

    var PEMISAH = ' | ';
    var SKRIP = document.currentScript ? document.currentScript.src : '';
    var DASAR = SKRIP.replace(/js\/lokasi-peta\.js.*$/, 'vendors/leaflet/');
    var PUSAT_BAWAAN = [0.5071, 101.4478]; // Pekanbaru
    var TAUTAN_MAPS = function (lat, lng) { return 'https://www.google.com/maps?q=' + lat.toFixed(6) + ',' + lng.toFixed(6); };

    var adaUrl = function (s) { return /^https?:\/\/\S+$/i.test(s); };
    var adaPeta = function (s) { return /(google\.[a-z.]+\/maps|maps\.google\.|maps\.app\.goo\.gl|goo\.gl\/maps)/i.test(s); };

    function pisah(nilai) {
        nilai = (nilai || '').trim();
        if (!nilai) return { nama: '', url: '' };
        if (adaUrl(nilai)) return { nama: '', url: nilai };
        var i = nilai.lastIndexOf(PEMISAH);
        if (i >= 0) {
            var ujung = nilai.slice(i + PEMISAH.length).trim();
            if (adaUrl(ujung)) return { nama: nilai.slice(0, i).trim(), url: ujung };
        }
        return { nama: nilai, url: '' };
    }

    function koordinat(url) {
        var m = /[?&]q=(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/.exec(url || '');
        return m ? [parseFloat(m[1]), parseFloat(m[2])] : null;
    }

    /* ---------- Muat Leaflet sekali, saat pertama dibutuhkan ---------- */
    var janjiLeaflet = null;
    function muatLeaflet() {
        if (window.L && window.L.map) return Promise.resolve(window.L);
        if (janjiLeaflet) return janjiLeaflet;
        janjiLeaflet = new Promise(function (selesai, gagal) {
            var css = document.createElement('link');
            css.rel = 'stylesheet';
            css.href = DASAR + 'leaflet.css';
            document.head.appendChild(css);
            var js = document.createElement('script');
            js.src = DASAR + 'leaflet.js';
            js.onload = function () { window.L.Icon.Default.imagePath = DASAR + 'images/'; selesai(window.L); };
            js.onerror = function () { janjiLeaflet = null; gagal(new Error('Peta gagal dimuat.')); };
            document.head.appendChild(js);
        });
        return janjiLeaflet;
    }

    /* ---------- Jendela pemilih peta ---------- */
    function bukaPemilih(opsi) {
        var inang = opsi.pemicu.closest('.modal') || document.body; // di dalam modal: agar fokus & Esc tidak bentrok
        var el = document.createElement('div');
        el.className = 'hr-peta-overlay';
        el.setAttribute('role', 'dialog');
        el.setAttribute('aria-modal', 'true');
        el.setAttribute('aria-label', 'Pilih lokasi dari peta');
        el.innerHTML =
            '<div class="hr-peta-kotak">' +
            '<div class="hr-peta-kepala"><strong><i class="bi bi-geo-alt me-1" aria-hidden="true"></i>Pilih Lokasi dari Peta</strong>' +
            '<button type="button" class="btn-close" data-tutup aria-label="Tutup"></button></div>' +
            '<div class="hr-peta-cari">' +
            '<input type="search" class="form-control form-control-sm" placeholder="Cari tempat, contoh: Universitas Abdurrab Pekanbaru" aria-label="Cari tempat" autocomplete="off">' +
            '<button type="button" class="btn btn-sm btn-outline-secondary" data-cari><i class="bi bi-search" aria-hidden="true"></i> Cari</button>' +
            '<button type="button" class="btn btn-sm btn-outline-secondary" data-saya title="Pakai lokasi saya saat ini" aria-label="Pakai lokasi saya saat ini"><i class="bi bi-crosshair" aria-hidden="true"></i></button>' +
            '</div>' +
            '<ul class="hr-peta-hasil" hidden></ul>' +
            '<div class="hr-peta-peta" role="application" aria-label="Peta"></div>' +
            '<div class="hr-peta-info" aria-live="polite">Klik peta atau seret pin untuk menentukan titik.</div>' +
            '<div class="hr-peta-aksi">' +
            '<button type="button" class="btn btn-sm btn-secondary" data-tutup>Batal</button>' +
            '<button type="button" class="btn btn-sm btn-primary" data-pakai disabled><i class="bi bi-check-lg" aria-hidden="true"></i> Gunakan Lokasi Ini</button>' +
            '</div></div>';
        inang.appendChild(el);

        var q = function (s) { return el.querySelector(s); };
        var kolom = q('input[type=search]'), hasil = q('.hr-peta-hasil'), info = q('.hr-peta-info'), pakai = q('[data-pakai]');
        var peta = null, pin = null, titik = null, saran = '';

        function pesan(teks, galat) {
            info.textContent = teks;
            info.classList.toggle('is-galat', !!galat);
        }
        function tutup() {
            if (peta) { peta.remove(); peta = null; }
            el.remove();
            try { opsi.pemicu.focus(); } catch (e) {}
        }
        el.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { e.stopPropagation(); e.preventDefault(); tutup(); }
        });
        el.addEventListener('mousedown', function (e) { if (e.target === el) tutup(); });
        el.querySelectorAll('[data-tutup]').forEach(function (b) { b.addEventListener('click', tutup); });

        function setTitik(lat, lng, namaSaran, geser) {
            titik = [lat, lng];
            saran = namaSaran || '';
            if (!pin) {
                pin = L.marker(titik, { draggable: true }).addTo(peta);
                pin.on('dragend', function () { var p = pin.getLatLng(); setTitik(p.lat, p.lng, '', false); cariNama(p.lat, p.lng); });
            } else {
                pin.setLatLng(titik);
            }
            if (geser) peta.setView(titik, Math.max(peta.getZoom(), 17));
            pakai.disabled = false;
            pesan('Titik terpilih: ' + lat.toFixed(6) + ', ' + lng.toFixed(6) + (saran ? ' · ' + saran : ''));
        }

        function pendekkan(item) {
            var bagian = (item.display_name || '').split(',').map(function (s) { return s.trim(); });
            return (item.name || bagian[0] || '').slice(0, 80);
        }

        function cariNama(lat, lng) {
            fetch('https://nominatim.openstreetmap.org/reverse?format=jsonv2&zoom=18&accept-language=id&lat=' + lat + '&lon=' + lng)
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (d) {
                    if (!d || !titik || titik[0] !== lat || titik[1] !== lng) return;
                    saran = pendekkan(d);
                    if (saran) pesan('Titik terpilih: ' + lat.toFixed(6) + ', ' + lng.toFixed(6) + ' · ' + saran);
                })
                .catch(function () { /* nama saran bersifat tambahan; abaikan */ });
        }

        function cari() {
            var kata = kolom.value.trim();
            if (kata.length < 3) { pesan('Ketik minimal 3 huruf untuk mencari tempat.', true); return; }
            pesan('Mencari…');
            hasil.hidden = true;
            fetch('https://nominatim.openstreetmap.org/search?format=jsonv2&limit=6&countrycodes=id&accept-language=id&q=' + encodeURIComponent(kata))
                .then(function (r) { if (!r.ok) throw new Error(); return r.json(); })
                .then(function (daftar) {
                    hasil.innerHTML = '';
                    if (!daftar.length) { pesan('Tempat tidak ditemukan. Coba kata kunci lain, atau klik langsung di peta.', true); return; }
                    daftar.forEach(function (d) {
                        var li = document.createElement('li');
                        var tb = document.createElement('button');
                        tb.type = 'button';
                        tb.textContent = d.display_name;
                        tb.addEventListener('click', function () {
                            hasil.hidden = true;
                            setTitik(parseFloat(d.lat), parseFloat(d.lon), pendekkan(d), true);
                        });
                        li.appendChild(tb);
                        hasil.appendChild(li);
                    });
                    hasil.hidden = false;
                    pesan('Pilih salah satu hasil di bawah, atau klik langsung di peta.');
                })
                .catch(function () { pesan('Pencarian gagal. Periksa koneksi internet, lalu klik Cari lagi.', true); });
        }
        q('[data-cari]').addEventListener('click', cari);
        kolom.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); cari(); } });

        q('[data-saya]').addEventListener('click', function () {
            if (!navigator.geolocation) { pesan('Peramban ini tidak mendukung lokasi saya.', true); return; }
            pesan('Mengambil lokasi Anda…');
            navigator.geolocation.getCurrentPosition(
                function (p) { setTitik(p.coords.latitude, p.coords.longitude, '', true); cariNama(p.coords.latitude, p.coords.longitude); },
                function () { pesan('Lokasi Anda tidak bisa dibaca (izin ditolak atau halaman bukan HTTPS). Cari tempat atau klik peta.', true); },
                { enableHighAccuracy: true, timeout: 10000 }
            );
        });

        pakai.addEventListener('click', function () {
            if (!titik) return;
            opsi.selesai(TAUTAN_MAPS(titik[0], titik[1]), saran);
            tutup();
        });

        pesan('Memuat peta…');
        muatLeaflet().then(function (L) {
            var awal = opsi.awal || PUSAT_BAWAAN;
            peta = L.map(q('.hr-peta-peta'), { center: awal, zoom: opsi.awal ? 17 : 13 });
            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(peta);
            peta.on('click', function (e) { setTitik(e.latlng.lat, e.latlng.lng, '', false); cariNama(e.latlng.lat, e.latlng.lng); });
            if (opsi.awal) setTitik(opsi.awal[0], opsi.awal[1], '', false);
            else pesan('Klik peta atau seret pin untuk menentukan titik.');
            setTimeout(function () { peta && peta.invalidateSize(); }, 50);
        }).catch(function () {
            pesan('Peta tidak bisa dimuat (periksa koneksi internet). Tutup jendela ini lalu coba lagi, atau isi lokasi secara manual.', true);
        });

        kolom.value = opsi.nama || '';
        setTimeout(function () { kolom.focus(); }, 30);
    }

    /* ---------- Pasang pada isian ---------- */
    function pasang(asli) {
        if (asli.dataset.lokasiSiap) return;
        asli.dataset.lokasiSiap = '1';

        var batas = parseInt(asli.getAttribute('maxlength'), 10) || 255;
        var kecil = asli.classList.contains('form-control-sm');
        var teks = document.createElement('input');
        teks.type = 'text';
        teks.className = asli.className;
        teks.placeholder = asli.placeholder || 'Nama tempat, contoh: Ruang Rapat Lt. 2';
        teks.maxLength = batas - 56; // sisakan ruang untuk " | " + tautan peta
        teks.autocomplete = 'off';
        if (asli.required) teks.required = true;
        ['aria-describedby', 'aria-invalid', 'aria-label', 'form'].forEach(function (a) {
            if (asli.hasAttribute(a)) teks.setAttribute(a, asli.getAttribute(a));
        });
        // Atribut data-* (mis. data-wajib-bukan-tidak) ikut ke kolom yang tampil agar skrip halaman tetap bekerja.
        Array.prototype.forEach.call(asli.attributes, function (a) {
            if (/^data-/.test(a.name) && !/^data-lokasi-/.test(a.name)) teks.setAttribute(a.name, a.value);
        });
        if (asli.id) { teks.id = asli.id; asli.id = asli.id + '-nilai'; }

        asli.type = 'hidden';
        asli.removeAttribute('required');
        asli.removeAttribute('maxlength');
        asli.removeAttribute('placeholder');
        asli.className = '';

        var tombol = document.createElement('button');
        tombol.type = 'button';
        tombol.className = 'btn btn-outline-secondary' + (kecil ? ' btn-sm' : '');
        tombol.innerHTML = '<i class="bi bi-map" aria-hidden="true"></i> Peta';
        tombol.title = 'Pilih lokasi dari peta (Google Maps)';

        var induk = asli.parentElement;
        var kelompok;
        if (induk.classList.contains('input-group')) {
            asli.before(teks);
            asli.after(tombol);
            kelompok = induk;
        } else {
            kelompok = document.createElement('div');
            kelompok.className = 'input-group' + (kecil ? ' input-group-sm' : '');
            kelompok.append(teks, tombol);
            asli.before(kelompok);
        }

        var cip = document.createElement('div');
        cip.className = 'hr-lokasi-cip';
        cip.hidden = true;
        cip.innerHTML = '<i class="bi bi-geo-alt-fill" aria-hidden="true"></i><span></span>' +
            '<a href="#" target="_blank" rel="noopener noreferrer">Lihat di Maps</a>' +
            '<button type="button" class="btn btn-link btn-sm p-0" aria-label="Hapus titik peta">Hapus titik</button>';
        kelompok.after(cip);

        var url = '';
        function tulis() {
            var nama = teks.value.trim();
            asli.value = nama && url ? nama + PEMISAH + url : (url || nama);
            cip.hidden = !url;
            if (url) {
                var k = koordinat(url);
                cip.querySelector('span').textContent = k ? 'Titik peta: ' + k[0].toFixed(6) + ', ' + k[1].toFixed(6) : 'Titik peta dari Google Maps';
                cip.querySelector('a').href = url;
            }
        }
        function baca() {
            var p = pisah(asli.value);
            if (p.url && adaPeta(p.url)) { url = p.url; teks.value = p.nama; }
            else { url = ''; teks.value = (asli.value || '').trim(); }
            tulis();
        }

        teks.addEventListener('input', tulis);
        asli.addEventListener('input', baca);   // pemulihan isian oleh modal-galat
        asli.addEventListener('change', baca);
        cip.querySelector('button').addEventListener('click', function () { url = ''; tulis(); teks.focus(); });
        tombol.addEventListener('click', function () {
            bukaPemilih({
                pemicu: tombol,
                awal: url ? koordinat(url) : null,
                nama: teks.value.trim(),
                selesai: function (tautan, saran) {
                    url = tautan;
                    if (!teks.value.trim() && saran) teks.value = saran.slice(0, teks.maxLength);
                    tulis();
                    teks.dispatchEvent(new Event('change', { bubbles: true }));
                }
            });
        });
        if (asli.form) asli.form.addEventListener('reset', function () { setTimeout(baca, 0); });

        baca();
    }

    function pasangSemua(akar) { (akar || document).querySelectorAll('input[data-lokasi-peta]').forEach(pasang); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { pasangSemua(); });
    else pasangSemua();
    window.hrLokasiPeta = pasangSemua; // untuk isian yang ditambahkan belakangan
})();
