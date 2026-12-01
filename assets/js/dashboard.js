(() => {
  "use strict";
  try {
    const saved = Number(localStorage.getItem("mediraSidebarWidth"));

    const initial =
      saved >= 76 && saved <= 260
        ? saved
        : matchMedia("(max-width: 760px)").matches
          ? 76
          : 244;

    document.documentElement.style.setProperty(
      "--sidebar-width",
      initial + "px",
    );

    document.documentElement.classList.toggle("compact", initial < 150);
  } catch (error) {
    // Gunakan tampilan bawaan jika penyimpanan diblokir.
  }
  function setupDashboard() {
    if (
      document.getElementById("resize-handle") &&
      document.getElementById("sidebar") &&
      document.getElementById("account-menu")
    ) {
      /*
       * Sidebar geser.
       */
      const root = document.documentElement;
      const handle = document.getElementById("resize-handle");
      const sidebar = document.getElementById("sidebar");

      const MIN_WIDTH = 76;
      const MAX_WIDTH = 260;

      let startX = 0;
      let startWidth = 244;
      let dragPointer = null;
      let snapTimer;

      function currentWidth() {
        return (
          parseFloat(
            getComputedStyle(root).getPropertyValue("--sidebar-width"),
          ) || 244
        );
      }

      function setWidth(value, save = false) {
        const width = Math.min(MAX_WIDTH, Math.max(MIN_WIDTH, value));

        root.style.setProperty("--sidebar-width", width + "px");

        root.classList.toggle("compact", width < 150);

        handle.setAttribute("aria-valuenow", String(Math.round(width)));

        handle.setAttribute(
          "aria-valuetext",
          width < 150 ? "Sidebar ikon" : "Sidebar dengan nama menu",
        );

        if (save) {
          try {
            localStorage.setItem("mediraSidebarWidth", String(width));
          } catch (error) {
            // Sidebar tetap bekerja tanpa penyimpanan.
          }
        }
      }

      function finishDrag(cancelled = false) {
        if (dragPointer === null) {
          return;
        }

        const pointer = dragPointer;
        dragPointer = null;

        root.classList.remove("resizing");

        if (handle.hasPointerCapture(pointer)) {
          handle.releasePointerCapture(pointer);
        }

        root.classList.add("snapping");

        const targetWidth = cancelled
          ? startWidth
          : currentWidth() < 150
            ? 76
            : 244;

        setWidth(targetWidth, true);

        clearTimeout(snapTimer);

        snapTimer = setTimeout(() => {
          root.classList.remove("snapping");
        }, 230);
      }

      handle.addEventListener("pointerdown", (event) => {
        if (!event.isPrimary || event.button !== 0) {
          return;
        }

        event.preventDefault();

        clearTimeout(snapTimer);

        root.classList.remove("snapping");

        startX = event.clientX;
        startWidth = currentWidth();
        dragPointer = event.pointerId;

        handle.setPointerCapture(event.pointerId);

        root.classList.add("resizing");
      });

      handle.addEventListener("pointermove", (event) => {
        if (event.pointerId !== dragPointer) {
          return;
        }

        setWidth(startWidth + event.clientX - startX);
      });

      handle.addEventListener("pointerup", () => {
        finishDrag();
      });

      handle.addEventListener("pointercancel", () => {
        finishDrag(true);
      });

      handle.addEventListener("lostpointercapture", () => {
        finishDrag(true);
      });

      /*
       * Alternatif keyboard pada garis sidebar:
       * panah kiri/kanan, Home, atau End.
       */
      handle.addEventListener("keydown", (event) => {
        let value;

        if (event.key === "ArrowLeft") {
          value = currentWidth() - 24;
        }

        if (event.key === "ArrowRight") {
          value = currentWidth() + 24;
        }

        if (event.key === "Home") {
          value = MIN_WIDTH;
        }

        if (event.key === "End") {
          value = 244;
        }

        if (value !== undefined) {
          event.preventDefault();
          setWidth(value, true);
        }
      });

      setWidth(currentWidth());

      /*
       * Menu akun.
       */
      const account = document.getElementById("account-menu");

      document.addEventListener("click", (event) => {
        if (!account.contains(event.target)) {
          account.open = false;
        }

        if (
          matchMedia("(max-width: 760px)").matches &&
          !sidebar.contains(event.target) &&
          currentWidth() >= 150
        ) {
          setWidth(76, true);
        }
      });

      document.addEventListener("keydown", (event) => {
        if (event.key === "Escape" && account.open) {
          account.open = false;
          account.querySelector("summary").focus();
        }
      });
    }
    if (
      document.getElementById("export-dialog") &&
      document.getElementById("open-export")
    ) {
      const dialog = document.getElementById("export-dialog");
      const openExport = document.getElementById("open-export");

      openExport.addEventListener("click", () => {
        dialog.showModal();
      });

      document.getElementById("close-export").addEventListener("click", () => {
        dialog.close();
      });

      document.getElementById("cancel-export").addEventListener("click", () => {
        dialog.close();
      });

      dialog.addEventListener("close", () => {
        openExport.focus();
      });

      dialog.addEventListener("click", (event) => {
        const rect = dialog.getBoundingClientRect();

        const outside =
          event.clientX < rect.left ||
          event.clientX > rect.right ||
          event.clientY < rect.top ||
          event.clientY > rect.bottom;

        if (event.target === dialog && outside) {
          dialog.close();
        }
      });

      /*
       * Tanggal laporan.
       */
      const jenis = document.getElementById("jenis");
      const mulai = document.getElementById("mulai");
      const akhir = document.getElementById("akhir");

      function aturTanggal() {
        const stok = jenis.value === "stok";

        mulai.disabled = stok;
        akhir.disabled = stok;
        mulai.required = !stok;
        akhir.required = !stok;
      }

      jenis.addEventListener("change", aturTanggal);
      aturTanggal();
    }
  }
  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", setupDashboard, {
      once: true,
    });
  } else {
    setupDashboard();
  }
})();
