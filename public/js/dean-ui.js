(function () {
  "use strict";

  // Example buttons in the command panels fill the command box.
  document.addEventListener("click", function (e) {
    const btn = e.target.closest("[data-fill]");
    if (!btn) return;
    const target = document.getElementById(btn.getAttribute("data-target"));
    if (!target) return;
    target.value = btn.getAttribute("data-fill");
    target.dispatchEvent(new Event("input", { bubbles: true }));
    target.focus();
  });

  // Description button shows or hides the examples and notes of a command panel.
  document.addEventListener("click", function (e) {
    const btn = e.target.closest(".cmd-toggle");
    if (!btn) return;
    const help = document.getElementById(btn.getAttribute("aria-controls"));
    if (!help) return;
    const show = help.hidden;
    help.hidden = !show;
    btn.setAttribute("aria-expanded", show ? "true" : "false");
    btn.textContent = show ? "Hide description" : "Description";
  });
})();
