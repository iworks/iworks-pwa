if ("serviceWorker" in navigator) {
  /**
   * Admin pages always auto-activate a waiting worker: an admin must not
   * work behind an outdated service worker (e.g. one that still intercepts
   * wp-admin requests).
   */
  function is_admin_page() {
    return (
      window.iworks_pwa.isAdmin ||
      "/wp-admin/" === location.pathname.slice(0, 9)
    );
  }
  /**
   * Activate a waiting worker and reload once it takes control.
   */
  function activate(worker) {
    worker.addEventListener("statechange", function () {
      if ("activated" === worker.state) {
        window.location.reload();
      }
    });
    worker.postMessage({ type: "SKIP_WAITING" });
  }
  navigator.serviceWorker
    .register(window.iworks_pwa.serviceWorkerUri)
    .then(function (reg) {
      // "New version available" toast (feature: SKIP_WAITING prompt).
      function showUpdateToast(worker) {
        if (!worker || document.getElementById("iworks-pwa-update-toast")) {
          return;
        }
        var container = document.createElement("div");
        container.id = "iworks-pwa-update-toast";
        container.setAttribute("role", "alert");
        var message = document.createElement("span");
        message.className = "iworks-pwa-update-toast__message";
        message.textContent =
          window.iworks_pwa.updateMessage || "New version available.";
        var button = document.createElement("button");
        button.type = "button";
        button.className = "iworks-pwa-update-toast__button";
        button.textContent = window.iworks_pwa.updateButtonLabel || "Refresh";
        button.addEventListener("click", function () {
          if (!worker) {
            return;
          }
          activate(worker);
          container.remove();
        });
        container.appendChild(message);
        container.appendChild(button);
        document.body.appendChild(container);
      }
      if (reg.waiting && navigator.serviceWorker.controller) {
        if (window.iworks_pwa.autoUpdate || is_admin_page()) {
          activate(reg.waiting);
          return;
        }
        showUpdateToast(reg.waiting);
      }
      reg.addEventListener("updatefound", function () {
        var installing = reg.installing;
        if (!installing) {
          return;
        }
        installing.addEventListener("statechange", function () {
          if (
            "installed" === installing.state &&
            navigator.serviceWorker.controller
          ) {
            if (window.iworks_pwa.autoUpdate || is_admin_page()) {
              activate(installing);
              return;
            }
            showUpdateToast(installing);
          }
        });
      });
    })
    .catch(function (err) {});
}
