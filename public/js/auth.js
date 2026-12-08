(function () {
  "use strict";

  // Used by index.html (landing: choose Student or Staff), login-student.html
  // and login-staff.html. <body data-portal="landing|student|staff">.
  const Api = window.ScheduleGuardApi;
  // Some app pages (Manage subjects, Rooms, System settings) also load this
  // file; on those, do nothing, or a signed-in user is sent back to the dashboard.
  if (!document.body.hasAttribute("data-portal")) return;
  const portal = document.body.getAttribute("data-portal") || "landing";

  // Already signed in → straight to the app.
  if (Api.getStoredUser() && Api.getToken()) {
    window.location.href = "app.html";
    return;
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

  // Active term chip, e.g. "AY2025-2026 · Sem 2". Hidden if it can't load.
  const termEls = document.querySelectorAll("[data-term]");
  if (termEls.length) {
    Api.api("/settings/public-term.php")
      .then((res) => {
        const label = (res.data && res.data.label) || "";
        termEls.forEach((el) => {
          el.textContent = label;
        });
      })
      .catch(() => {});
  }

  const form = document.getElementById("login-form");
  if (!form) return;

  const alertEl = document.getElementById("login-alert");
  const submitBtn = document.getElementById("login-submit");
  const submitLabel = submitBtn.querySelector("[data-label]") || submitBtn;
  const idleLabel = submitLabel.textContent;

  function showError(message, link) {
    alertEl.textContent = message;
    if (link) {
      alertEl.appendChild(document.createTextNode(" "));
      const a = document.createElement("a");
      a.href = link.href;
      a.textContent = link.text;
      alertEl.appendChild(a);
    }
    alertEl.classList.add("show");
  }

  function hideError() {
    alertEl.textContent = "";
    alertEl.classList.remove("show");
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

  // Testing shortcut: the demo block on each sign-in page can be deleted on its own.
  const demoSelect = document.getElementById("demo-account");
  if (demoSelect) {
    demoSelect.addEventListener("change", () => {
      hideError();
      form.email.value = demoSelect.value;
      form.password.value = demoSelect.value ? demoSelect.dataset.password : "";
    });
  }

  // A student account on the staff page (or the reverse) is signed back out
  // and pointed at the right page.
  function wrongPortal(user) {
    const isStudent = user && user.role === "Student";
    if (portal === "student" && !isStudent) {
      return {
        message: "This is a staff account.",
        link: { href: "login-staff.html", text: "Sign in as staff" },
      };
    }
    if (portal === "staff" && isStudent) {
      return {
        message: "This is a student account.",
        link: { href: "login-student.html", text: "Sign in as student" },
      };
    }
    return null;
  }

  function resetButton() {
    submitBtn.disabled = false;
    submitLabel.textContent = idleLabel;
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
    submitLabel.textContent = "Signing in…";

    try {
      const result = await Api.api("/auth/login.php", {
        method: "POST",
        body: JSON.stringify({ email, password }),
      });

      const user = result.data.user;
      const token = result.data.token;
      Api.setSession(user, token);

      const mismatch = wrongPortal(user);
      if (mismatch) {
        try {
          await Api.api("/auth/logout.php", { method: "POST" });
        } catch {
          // The local session is cleared below either way.
        }
        Api.clearSession();
        showError(mismatch.message, mismatch.link);
        resetButton();
        return;
      }

      window.location.href = user.role === "Student" ? "student-schedule.html" : "app.html";
    } catch (err) {
      showError(err.message || "Sign-in failed.");
      resetButton();
    }
  });
})();
