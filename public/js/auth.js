(function () {
  "use strict";

  const form = document.getElementById("login-form");
  const alertEl = document.getElementById("login-alert");
  const submitBtn = document.getElementById("login-submit");

  if (!form) return;

  // Already logged in → bounce to app shell
  const existing = window.ScheduleGuardApi.getStoredUser();
  if (existing && window.ScheduleGuardApi.getToken()) {
    window.location.href = "app.html";
    return;
  }

  function showError(message) {
    alertEl.textContent = message;
    alertEl.classList.add("show");
  }

  function hideError() {
    alertEl.textContent = "";
    alertEl.classList.remove("show");
  }

  // Same saved setting as the toggle in shell.js, so the choice carries into the app.
  const THEME_KEY = "scheduleguard-theme";
  const themeBtn = document.getElementById("theme-toggle");
  if (themeBtn) {
    const root = document.documentElement;
    const labelThemeBtn = () => {
      const isDark = root.getAttribute("data-theme") === "dark";
      themeBtn.setAttribute("aria-label", isDark ? "Switch to light theme" : "Switch to dark theme");
      themeBtn.title = isDark ? "Light theme" : "Dark theme";
    };
    themeBtn.addEventListener("click", () => {
      const next = root.getAttribute("data-theme") === "dark" ? "light" : "dark";
      root.setAttribute("data-theme", next);
      try {
        window.localStorage.setItem(THEME_KEY, next);
      } catch {
        // Storage blocked: the theme still changes for this visit.
      }
      labelThemeBtn();
    });
    labelThemeBtn();
  }

  const toggleBtn = document.getElementById("password-toggle");
  if (toggleBtn) {
    toggleBtn.addEventListener("click", () => {
      const reveal = form.password.type === "password";
      form.password.type = reveal ? "text" : "password";
      toggleBtn.textContent = reveal ? "Hide" : "Show";
      toggleBtn.setAttribute("aria-label", reveal ? "Hide password" : "Show password");
    });
  }

  // Testing shortcut: the demo block in index.html can be deleted on its own.
  const demoSelect = document.getElementById("demo-account");
  if (demoSelect) {
    demoSelect.addEventListener("change", () => {
      hideError();
      form.email.value = demoSelect.value;
      form.password.value = demoSelect.value ? demoSelect.dataset.password : "";
    });
  }

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    hideError();

    const email = form.email.value.trim();
    const password = form.password.value;

    if (!email || !password) {
      showError("Email and password are required.");
      return;
    }

    submitBtn.disabled = true;
    submitBtn.textContent = "Signing in…";

    try {
      const result = await window.ScheduleGuardApi.api("/auth/login.php", {
        method: "POST",
        body: JSON.stringify({ email, password }),
      });

      const user = result.data.user;
      const token = result.data.token;
      window.ScheduleGuardApi.setSession(user, token);
      window.location.href = "app.html";
    } catch (err) {
      showError(err.message || "Login failed.");
      submitBtn.disabled = false;
      submitBtn.textContent = "Sign in";
    }
  });
})();
