(function () {
  var toastEl = document.getElementById('toast');
  var toastTimer = null;

  // ---------- toast ----------
  // Display a temporary message in the site toast.
  function showToast(message) {
    if (!toastEl) return;
    toastEl.textContent = message;
    toastEl.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(
      // Hide the toast after its display interval.
      function () {
        toastEl.classList.remove('show');
      },
      3800
    );
  }

  // ---------- action menu (Report / Block dropdown) ----------
  // Close open action menus and reset their accessibility state.
  function closeAllActionMenus() {
    document.querySelectorAll('.action-menu.open').forEach(
      // Close each open menu and reset its trigger state.
      function (menu) {
        menu.classList.remove('open');
        var trigger = menu.querySelector('.action-menu-trigger');
        if (trigger) trigger.setAttribute('aria-expanded', 'false');
      }
    );
  }

  window.DeadstockUI = {
    showToast: showToast,
    closeAllActionMenus: closeAllActionMenus
  };

  document.querySelectorAll('.action-menu-trigger').forEach(
    // Register the click behavior for each action-menu trigger.
    function (trigger) {
      trigger.addEventListener('click',
        // Toggle this menu while closing any others.
        function (e) {
          e.stopPropagation();
          var menu = trigger.closest('.action-menu');
          var isOpen = menu.classList.contains('open');
          closeAllActionMenus();
          if (!isOpen) {
            menu.classList.add('open');
            trigger.setAttribute('aria-expanded', 'true');
          }
        }
      );
    }
  );

  document.addEventListener('click', closeAllActionMenus);
  document.addEventListener('keydown',
    // Close action menus when the Escape key is pressed.
    function (e) {
      if (e.key === 'Escape') closeAllActionMenus();
    }
  );
})();
