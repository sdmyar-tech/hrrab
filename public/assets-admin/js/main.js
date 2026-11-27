"use strict";

(function () {
  var sidebarStorageKey = "adminHMD.sidebarMini";
  var themeStorageKey = "adminHMD.colorTheme";
  var desktopMedia = "(min-width: 992px)";

  function onReady(callback) {
    if (document.readyState === "loading") {
      document.addEventListener("DOMContentLoaded", callback);
      return;
    }

    callback();
  }

  function isDesktop() {
    return window.matchMedia(desktopMedia).matches;
  }

  function canUseStorage() {
    try {
      var testKey = sidebarStorageKey + ".test";
      window.localStorage.setItem(testKey, "1");
      window.localStorage.removeItem(testKey);
      return true;
    } catch (error) {
      return false;
    }
  }

  function getSavedMiniState(storageAvailable) {
    if (!storageAvailable) {
      return false;
    }

    return window.localStorage.getItem(sidebarStorageKey) === "true";
  }

  function saveMiniState(storageAvailable, isMini) {
    if (storageAvailable) {
      window.localStorage.setItem(sidebarStorageKey, String(isMini));
    }
  }

  function getPreferredTheme(storageAvailable) {
    var savedTheme = storageAvailable ? window.localStorage.getItem(themeStorageKey) : "";

    if (savedTheme === "dark" || savedTheme === "light") {
      return savedTheme;
    }

    if (window.matchMedia && window.matchMedia("(prefers-color-scheme: dark)").matches) {
      return "dark";
    }

    return "light";
  }

  onReady(function () {
    var body = document.body;
    var sidebarToggle = document.querySelector("[data-sidebar-toggle]");
    var themeToggles = document.querySelectorAll("[data-theme-toggle]");
    var themeIcons = document.querySelectorAll("[data-theme-icon]");
    var closeButtons = document.querySelectorAll("[data-sidebar-close]");
    // Hanya link tujuan yang menutup drawer (mobile); tombol menu induk pembuka submenu tidak.
    var sidebarLinks = document.querySelectorAll(".app-nav a.app-nav-item");
    var mediaQuery = window.matchMedia(desktopMedia);
    var storageAvailable = canUseStorage();

    function initValidation() {
      var forms = document.querySelectorAll(".needs-validation");

      Array.prototype.forEach.call(forms, function (form) {
        form.addEventListener("submit", function (event) {
          if (!form.checkValidity()) {
            event.preventDefault();
            event.stopPropagation();
          }

          form.classList.add("was-validated");
        });
      });
    }

    function initTableSearch() {
      var searchInputs = document.querySelectorAll("[data-table-search]");

      Array.prototype.forEach.call(searchInputs, function (input) {
        var tableId = input.getAttribute("data-table-search");
        var table = document.getElementById(tableId);

        if (!table) {
          return;
        }

        input.addEventListener("input", function () {
          var query = input.value.trim().toLowerCase();
          var rows = table.querySelectorAll("tbody tr");

          Array.prototype.forEach.call(rows, function (row) {
            row.hidden = query !== "" && row.textContent.toLowerCase().indexOf(query) === -1;
          });
        });
      });
    }

    function updateThemeControls(theme) {
      var label = theme === "dark" ? "Ganti ke mode terang" : "Ganti ke mode gelap";
      var iconClass = theme === "dark" ? "bi bi-sun" : "bi bi-moon-stars";

      Array.prototype.forEach.call(themeToggles, function (button) {
        button.setAttribute("aria-label", label);
        button.setAttribute("title", label);
      });

      Array.prototype.forEach.call(themeIcons, function (icon) {
        icon.className = iconClass;
      });
    }

    function applyTheme(theme) {
      document.documentElement.setAttribute("data-theme", theme);
      document.documentElement.setAttribute("data-bs-theme", theme);

      if (storageAvailable) {
        window.localStorage.setItem(themeStorageKey, theme);
      }

      updateThemeControls(theme);
    }

    function initThemeToggle() {
      applyTheme(getPreferredTheme(storageAvailable));

      Array.prototype.forEach.call(themeToggles, function (button) {
        button.addEventListener("click", function () {
          var currentTheme = document.documentElement.getAttribute("data-theme") === "dark" ? "dark" : "light";
          applyTheme(currentTheme === "dark" ? "light" : "dark");
        });
      });
    }

    function initResponsiveTables() {
      var tables = document.querySelectorAll(".table-responsive table");

      Array.prototype.forEach.call(tables, function (table) {
        var headers = table.querySelectorAll("thead th");

        if (!headers.length) {
          return;
        }

        var labels = Array.prototype.map.call(headers, function (th) {
          return th.textContent.trim();
        });

        table.classList.add("table-mobile-cards");

        var rows = table.querySelectorAll("tbody tr");

        Array.prototype.forEach.call(rows, function (row) {
          var cells = row.children;

          if (cells.length !== labels.length) {
            return;
          }

          Array.prototype.forEach.call(cells, function (cell, index) {
            if (labels[index]) {
              cell.setAttribute("data-label", labels[index]);
            }
          });
        });
      });
    }

    // Dropdown di dalam tabel memakai posisi fixed agar menu tidak terpotong oleh wadah tabel.
    function initTableDropdowns() {
      var toggles = document.querySelectorAll(".table-responsive [data-bs-toggle='dropdown'], .panel [data-bs-toggle='dropdown']");

      Array.prototype.forEach.call(toggles, function (toggle) {
        if (!toggle.hasAttribute("data-bs-popper-config")) {
          toggle.setAttribute("data-bs-popper-config", '{"strategy":"fixed"}');
        }
      });
    }

    // Kolom lokasi: tampilkan tautan cek ke Google Maps (atau link meeting) sesuai isian.
    function initLokasiMaps() {
      var inputs = document.querySelectorAll("input[name='lokasi']");

      Array.prototype.forEach.call(inputs, function (input) {
        var link = document.createElement("a");
        link.target = "_blank";
        link.rel = "noopener noreferrer";
        link.className = "small d-inline-block mt-1";
        var jangkar = input.parentElement.classList.contains("input-group") ? input.parentElement : input;
        jangkar.insertAdjacentElement("afterend", link);

        function perbarui() {
          var nilai = input.value.trim();
          var url = /^https?:\/\//i.test(nilai);
          var peta = !url || /google\.[a-z.]+\/maps|maps\.google\.|maps\.app\.goo\.gl|goo\.gl\/maps/i.test(nilai);

          link.hidden = nilai === "";
          link.href = url ? nilai : "https://www.google.com/maps/search/?api=1&query=" + encodeURIComponent(nilai);
          link.innerHTML = peta
            ? '<i class="bi bi-map me-1"></i>Cek lokasi di Google Maps'
            : '<i class="bi bi-box-arrow-up-right me-1"></i>Buka link meeting';
        }

        input.addEventListener("input", perbarui);
        perbarui();
      });
    }

    // Kotak cari daftar ([data-cari-otomatis]): form dikirim 0,5 detik setelah pengguna berhenti mengetik.
    function initCariOtomatis() {
      var inputs = document.querySelectorAll("input[data-cari-otomatis]");
      // Halaman dimuat ulang tiap kali cari dikirim: ingat kotak yang sedang diketik agar fokus & kursor kembali
      // (tanpa ini pengguna harus mengklik kotak lagi setelah tiap pencarian).
      var KUNCI = "hrrab.cariFokus";
      var kunciKotak = function (input) {
        return location.pathname + "|" + (input.name || "") + "|" + Array.prototype.indexOf.call(inputs, input);
      };
      try {
        var simpan = JSON.parse(sessionStorage.getItem(KUNCI) || "null");
        sessionStorage.removeItem(KUNCI);
        if (simpan && Date.now() - simpan.waktu < 15000) {
          Array.prototype.forEach.call(inputs, function (input) {
            if (kunciKotak(input) === simpan.kunci) {
              var akhir = input.value.length;
              input.focus({ preventScroll: true });
              try { input.setSelectionRange(akhir, akhir); } catch (e) { /* type=search: abaikan */ }
            }
          });
        }
      } catch (e) { /* penyimpanan diblokir: fokus tidak dipulihkan */ }

      Array.prototype.forEach.call(inputs, function (input) {
        var timer;
        var terakhir = input.value;
        function kirim() {
          if (!input.form) {
            return;
          }
          clearTimeout(timer);
          try { sessionStorage.setItem(KUNCI, JSON.stringify({ kunci: kunciKotak(input), waktu: Date.now() })); } catch (e) { /* abaikan */ }
          input.form.requestSubmit ? input.form.requestSubmit() : input.form.submit();
        }
        // Debounce: dikirim 1,5 detik setelah BERHENTI mengetik (jeda panjang agar nama yang sedang diketik tidak
        // dicari setengah jalan); tidak dikirim bila isinya kembali seperti semula. Enter / tombol "Cari" / ✕ = seketika.
        input.addEventListener("input", function (event) {
          if (event.isComposing || !input.form) {
            return;
          }
          clearTimeout(timer);
          timer = setTimeout(function () {
            if (input.value !== terakhir) {
              terakhir = input.value;
              kirim();
            }
          }, 1500);
        });
        var tombolCari = input.form && input.form.querySelector("[data-tombol-cari]");
        if (tombolCari) {
          tombolCari.addEventListener("click", function (event) {
            event.preventDefault();
            terakhir = input.value;
            kirim();
          });
        }
        // Enter = kirim sekarang juga; tombol ✕ bawaan kotak cari juga langsung mengirim.
        input.addEventListener("keydown", function (event) {
          if (event.key === "Enter" && !event.isComposing) {
            event.preventDefault();
            terakhir = input.value;
            kirim();
          }
        });
        input.addEventListener("search", function () {
          if (input.value === "" && terakhir !== "") {
            terakhir = "";
            kirim();
          }
        });
      });
    }

    // Filter tanggal/bulan ([data-kirim-tanggal]): Chrome memicu "change" di tiap angka tahun yang diketik
    // (0002, 0020, 0202, 2026 ...). Dikirim hanya bila tanggalnya wajar (tahun 1990–2100) dan sudah diam 0,9 detik,
    // atau seketika saat kolom ditinggalkan. Memilih dari kalender tetap terasa cepat.
    function initKirimTanggal() {
      Array.prototype.forEach.call(document.querySelectorAll("input[data-kirim-tanggal]"), function (input) {
        var timer;
        var awal = input.value;
        function wajar() {
          if (input.value === "") { return true; } // mengosongkan = hapus filter
          var tahun = parseInt(input.value.slice(0, 4), 10);
          return tahun >= 1990 && tahun <= 2100;
        }
        function kirim() {
          clearTimeout(timer);
          if (!input.form || input.value === awal || !wajar()) { return; }
          awal = input.value;
          input.form.requestSubmit ? input.form.requestSubmit() : input.form.submit();
        }
        input.addEventListener("change", function () {
          clearTimeout(timer);
          if (wajar()) { timer = setTimeout(kirim, 900); }
        });
        input.addEventListener("blur", kirim);
        input.addEventListener("keydown", function (event) {
          if (event.key === "Enter") { event.preventDefault(); kirim(); }
        });
      });
    }

    // Umpan balik saat filter daftar dikirim (cari, pilihan, urutan): daftar meredup & ikon cari berputar
    // sampai halaman baru tampil. Pilihan memanggil form.submit() (tanpa event submit) → ditangkap lewat "change".
    function initFilterMemuat() {
      var forms = document.querySelectorAll("form.panel-filter, form[data-filter-daftar]");

      function tandai(form) {
        var panel = form.closest(".panel, .hr-card");
        if (panel) {
          panel.classList.add("memuat");
          panel.setAttribute("aria-busy", "true");
        }
        var ikon = form.querySelector(".input-group-text .bi-search");
        if (ikon) {
          ikon.className = "spinner-border spinner-border-sm";
          ikon.setAttribute("role", "status");
          ikon.setAttribute("aria-label", "Memuat");
        }
      }

      Array.prototype.forEach.call(forms, function (form) {
        form.addEventListener("submit", function (event) {
          setTimeout(function () {
            if (!event.defaultPrevented) {
              tandai(form);
            }
          }, 0);
        });
        form.addEventListener("change", function (event) {
          if (event.target.matches("select")) {
            tandai(form);
          }
        });
      });

      // Kembali lewat tombol Back (halaman dari cache): hapus tanda memuat.
      window.addEventListener("pageshow", function (event) {
        if (!event.persisted) {
          return;
        }
        Array.prototype.forEach.call(document.querySelectorAll(".panel.memuat, .hr-card.memuat"), function (panel) {
          panel.classList.remove("memuat");
          panel.removeAttribute("aria-busy");
        });
        Array.prototype.forEach.call(document.querySelectorAll("form.panel-filter .input-group-text .spinner-border, form[data-filter-daftar] .input-group-text .spinner-border"), function (ikon) {
          ikon.className = "bi bi-search";
          ikon.removeAttribute("role");
          ikon.removeAttribute("aria-label");
        });
      });
    }

    // Tooltip tombol ikon ([data-hr-tooltip], komponen x-icon-button). Memakai atribut sendiri agar tombol
    // tetap bisa membuka modal/dropdown lewat data-bs-toggle.
    function initTooltipIkon() {
      if (!window.bootstrap || !bootstrap.Tooltip) {
        return;
      }
      Array.prototype.forEach.call(document.querySelectorAll("[data-hr-tooltip]"), function (el) {
        bootstrap.Tooltip.getOrCreateInstance(el, { title: el.getAttribute("data-hr-tooltip"), trigger: "hover focus", container: "body" });
        // Tombol yang membuka modal/konfirmasi: tutup tooltip agar tidak tertinggal di atas dialog.
        el.addEventListener("click", function () {
          var tip = bootstrap.Tooltip.getInstance(el);
          if (tip) {
            tip.hide();
          }
        });
      });
    }

    // Saring langsung di halaman (tanpa muat ulang): input[data-saring="#idDaftar"] menyembunyikan baris [data-cari]
    // yang tidak cocok, memperbarui [data-saring-jumlah="#idDaftar"], dan menampilkan [data-saring-kosong="#idDaftar"].
    function initSaringLangsung() {
      var inputs = document.querySelectorAll("input[data-saring]");

      Array.prototype.forEach.call(inputs, function (input) {
        var sasaran = input.getAttribute("data-saring");
        var daftar = document.querySelector(sasaran);
        if (!daftar) {
          return;
        }
        var jumlah = document.querySelector('[data-saring-jumlah="' + sasaran + '"]');
        var kosong = document.querySelector('[data-saring-kosong="' + sasaran + '"]');

        function saring() {
          var kata = input.value.trim().toLowerCase();
          var tampil = 0;
          Array.prototype.forEach.call(daftar.querySelectorAll("[data-cari]"), function (baris) {
            var cocok = baris.getAttribute("data-cari").indexOf(kata) !== -1;
            baris.hidden = !cocok;
            if (cocok) {
              tampil++;
            }
          });
          if (jumlah) {
            jumlah.textContent = tampil;
          }
          if (kosong) {
            kosong.hidden = tampil > 0;
          }
        }

        // Kotak cari di bilah filter halaman: kata kunci ikut ke URL (?q=) supaya bisa dibagikan / tetap saat dimuat ulang.
        var sinkronUrl = Boolean(input.closest(".hr-filter-bar"));
        if (sinkronUrl && !input.value) {
          var awal = new URLSearchParams(location.search).get("q");
          if (awal) {
            input.value = awal;
          }
        }
        input.addEventListener("input", function () {
          saring();
          if (sinkronUrl && window.history && history.replaceState) {
            var url = new URL(location.href);
            if (input.value.trim()) {
              url.searchParams.set("q", input.value.trim());
            } else {
              url.searchParams.delete("q");
            }
            history.replaceState(null, "", url);
          }
        });
        if (input.value) {
          saring();
        }
      });
    }

    // Aksesibilitas isian: label .form-label tanpa for= dihubungkan ke isian sesudahnya (pembaca layar membacakan label),
    // dan isian yang tetap tanpa label diberi aria-label dari placeholder (bagian sebelum "contoh:").
    function initLabelIsian() {
      var nomor = 0;
      var KONTROL = "input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=submit]):not([type=button]), select, textarea";

      Array.prototype.forEach.call(document.querySelectorAll("label.form-label:not([for])"), function (label) {
        if (label.querySelector("input, select, textarea")) {
          return;
        }
        var isian = null;
        var el = label.nextElementSibling;
        for (var i = 0; el && i < 3 && !isian; i++, el = el.nextElementSibling) {
          if (el.tagName === "LABEL") {
            break; // sudah masuk label isian berikutnya
          }
          isian = el.matches(KONTROL) ? el : el.querySelector(KONTROL);
        }
        if (!isian || (isian.labels && isian.labels.length)) {
          return;
        }
        if (!isian.id) {
          do {
            nomor++;
          } while (document.getElementById("isian-otomatis-" + nomor));
          isian.id = "isian-otomatis-" + nomor;
        }
        label.htmlFor = isian.id;
      });

      Array.prototype.forEach.call(document.querySelectorAll("input[placeholder], textarea[placeholder]"), function (isian) {
        if (isian.hasAttribute("aria-label") || isian.hasAttribute("aria-labelledby") || (isian.labels && isian.labels.length)) {
          return;
        }
        var teks = isian.getAttribute("placeholder").split(/,?\s*contoh:/i)[0].trim();
        if (teks) {
          isian.setAttribute("aria-label", teks);
        }
      });
    }

    // Fokus awal: isian galat pertama yang terlihat (setelah validasi server); bila tidak ada,
    // isian pertama form [data-fokus-awal] — hanya di perangkat bermouse agar keyboard ponsel tidak langsung terbuka.
    function initFokusAwal() {
      var terlihat = function (el) { return el.offsetParent !== null && !el.disabled; };
      var galat = Array.prototype.find.call(
        document.querySelectorAll(".dashboard-content :is(input, select, textarea).is-invalid"), terlihat
      );
      if (galat) {
        galat.focus({ preventScroll: true });
        galat.scrollIntoView({ block: "center" });
        return;
      }
      if (document.querySelector("[autofocus]") || !window.matchMedia("(pointer: fine)").matches) {
        return;
      }
      var form = document.querySelector("form[data-fokus-awal]");
      var isian = form && Array.prototype.find.call(
        form.querySelectorAll("input:not([type=hidden]):not([readonly]), select, textarea:not([readonly])"), terlihat
      );
      if (isian) {
        isian.focus({ preventScroll: true });
      }
    }

    initValidation();
    initLabelIsian();
    initFokusAwal();
    initLokasiMaps();
    initSaringLangsung();
    initCariOtomatis();
    initKirimTanggal();
    // Pilihan filter ([data-kirim-otomatis]): kirim form begitu nilainya berubah (menggantikan onchange="this.form.submit()").
    document.addEventListener("change", function (event) {
      var el = event.target;
      if (el.matches && el.matches("[data-kirim-otomatis]") && el.form) {
        el.form.requestSubmit ? el.form.requestSubmit() : el.form.submit();
      }
    });
    initFilterMemuat();
    initTooltipIkon();
    initTableDropdowns();
    initTableSearch();
    initResponsiveTables();
    initThemeToggle();

    // Nama & foto akun dirender server (layouts.partials.navbar / sidebar): tidak perlu diisi lewat JS.

    if (!sidebarToggle) {
      return;
    }

    function setClass(element, className, enabled) {
      if (enabled) {
        element.classList.add(className);
      } else {
        element.classList.remove(className);
      }
    }

    function setToggleExpanded() {
      var expanded = isDesktop()
        ? !body.classList.contains("sidebar-mini")
        : body.classList.contains("sidebar-open");

      sidebarToggle.setAttribute("aria-expanded", String(expanded));
    }

    function closeMobileSidebar() {
      body.classList.remove("sidebar-open");
      setToggleExpanded();
    }

    function toggleSidebar() {
      if (isDesktop()) {
        body.classList.toggle("sidebar-mini");
        saveMiniState(storageAvailable, body.classList.contains("sidebar-mini"));
      } else {
        body.classList.toggle("sidebar-open");
      }

      setToggleExpanded();
    }

    function addCloseHandlers(items) {
      Array.prototype.forEach.call(items, function (item) {
        item.addEventListener("click", function () {
          if (!isDesktop()) {
            closeMobileSidebar();
          }
        });
      });
    }

    if (getSavedMiniState(storageAvailable) && isDesktop()) {
      body.classList.add("sidebar-mini");
    }

    sidebarToggle.addEventListener("click", toggleSidebar);
    addCloseHandlers(closeButtons);
    addCloseHandlers(sidebarLinks);
    setToggleExpanded();

    function handleBreakpointChange() {
      if (isDesktop()) {
        body.classList.remove("sidebar-open");
        setClass(body, "sidebar-mini", getSavedMiniState(storageAvailable));
      } else {
        body.classList.remove("sidebar-mini");
      }

      setToggleExpanded();
    }

    // Dialog konfirmasi (data-confirm) ditangani satu tempat: layouts/partials/sweetalert.blade.php.

    if (mediaQuery.addEventListener) {
      mediaQuery.addEventListener("change", handleBreakpointChange);
    } else if (mediaQuery.addListener) {
      mediaQuery.addListener(handleBreakpointChange);
    }
  });
})();
