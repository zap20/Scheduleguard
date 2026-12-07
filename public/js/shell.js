(function (window) {
  "use strict";

  const MODULES = {
    Faculty: [
      { href: "app.html", label: "Dashboard" },
      { href: "faculty-schedule.html", label: "Faculty schedule" },
      { href: "attendance-faculty.html", label: "My attendance" },
    ],
    // One page for students: these links scroll to its sections.
    Student: [
      { href: "student-schedule.html#overview", label: "Enrollment status", icon: "evaluation.html" },
      { href: "student-schedule.html#timetable", label: "Student schedule", icon: "student-schedule.html" },
    ],
    Dean: [
      { href: "app.html", label: "Dashboard" },
      { href: "curriculum.html", label: "Manage subjects" },
      { href: "rooms.html", label: "Rooms" },
      {
        label: "Schedules",
        children: [
          { href: "student-schedule-dean.html", label: "Class blocks" },
          { href: "faculty-schedule-dean.html", label: "Faculty schedule" },
          { href: "tbf-schedule-dean.html", label: "TBF (unassigned)" },
        ],
      },
      { href: "users.html", label: "Users" },
      { href: "settings.html", label: "System settings" },
      { href: "audit.html", label: "Audit trail" },
    ],
    HR: [
      { href: "app.html", label: "Dashboard" },
      { href: "users.html", label: "Users" },
      { href: "departments.html", label: "Departments" },
      { href: "attendance-hr.html", label: "Attendance review" },
      { href: "faculty-schedule-hr.html", label: "Faculty schedule" },
    ],
    ProgramHead: [
      { href: "app.html", label: "Dashboard" },
      { href: "subjects.html", label: "Block subjects" },
      { href: "curriculum.html", label: "Manage subjects" },
      { href: "programhead-users.html", label: "Students & faculty" },
      { href: "evaluation.html", label: "Evaluation" },
      { href: "enrollment.html", label: "Class blocks / Enrollment" },
      { href: "irregular-schedule.html", label: "Irregular schedule" },
      { href: "blocking.html", label: "Blocking", icon: "scheduleBlocks" },
    ],
    Checker: [{ href: "app.html", label: "Dashboard" }],
  };

  const SCHEDULE_CHILD_PAGES = {
    "schedules-home.html": true,
    "student-schedule-dean.html": true,
    "faculty-schedule-dean.html": true,
    "tbf-schedule-dean.html": true,
    "schedules.html": true,
    "class-blocks.html": true,
  };

  // Stroke icon paths (24x24) for the sidebar, keyed by page.
  const ICONS = {
    "app.html": '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
    calendar: '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 9h18M8 2v4M16 2v4"/>',
    check: '<path d="M9 11l3 3 8-8"/><path d="M20 12v7a2 2 0 01-2 2H6a2 2 0 01-2-2V5a2 2 0 012-2h9"/>',
    users: '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.8-3.5 3.4-5.5 6.5-5.5s5.7 2 6.5 5.5"/><path d="M16 4.5a3.5 3.5 0 010 7M18 14.8c1.8.7 3 2.4 3.5 5.2"/>',
    block: '<circle cx="12" cy="12" r="9"/><path d="M5.6 5.6l12.8 12.8"/>',
    // Blocking of schedules: time blocks laid out on a calendar.
    scheduleBlocks: '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M3 9h18M8 2v4M16 2v4"/><rect x="7" y="12" width="4" height="6" rx="1"/><rect x="13" y="12" width="4" height="3.5" rx="1"/>',
    "subjects.html": '<path d="M4 19.5V5a2 2 0 012-2h13v16H6a2 2 0 00-2 2z"/><path d="M8 7h7"/>',
    "curriculum.html": '<path d="M9 6h11M9 12h11M9 18h11"/><circle cx="4.5" cy="6" r="1"/><circle cx="4.5" cy="12" r="1"/><circle cx="4.5" cy="18" r="1"/>',
    "rooms.html": '<path d="M3 21h18"/><path d="M5 21V5a2 2 0 012-2h10a2 2 0 012 2v16"/><path d="M14 12h.01"/>',
    "enrollment.html": '<rect x="3" y="3" width="8" height="8" rx="1.5"/><rect x="13" y="3" width="8" height="8" rx="1.5"/><rect x="3" y="13" width="8" height="8" rx="1.5"/><path d="M17 14v6M14 17h6"/>',
    "settings.html": '<path d="M4 7h9M17 7h3M4 17h3M11 17h9"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="17" r="2"/>',
    "audit.html": '<path d="M14 3H6a2 2 0 00-2 2v14a2 2 0 002 2h12a2 2 0 002-2V9z"/><path d="M14 3v6h6M8 13h8M8 17h5"/>',
    signOut: '<path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><path d="M16 17l5-5-5-5M21 12H9"/>',
    menu: '<path d="M4 6h16M4 12h16M4 18h16"/>',
    moon: '<path d="M21 12.8A9 9 0 1111.2 3a7 7 0 009.8 9.8z"/>',
    sun: '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
  };
  ICONS["faculty-schedule.html"] = ICONS["faculty-schedule-hr.html"] = ICONS["student-schedule.html"] = ICONS["irregular-schedule.html"] = ICONS.calendar;
  ICONS["attendance-faculty.html"] = ICONS["attendance-hr.html"] = ICONS["evaluation.html"] = ICONS.check;
  ICONS["users.html"] = ICONS["programhead-users.html"] = ICONS.users;
  ICONS["blocking.html"] = ICONS.block;
  ICONS["departments.html"] = '<path d="M3 21h18"/><path d="M4 21V9l8-5 8 5v12"/><path d="M9 21v-6h6v6"/>';

  function icon(name) {
    return (
      '<svg class="shell-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" ' +
      'stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
      (ICONS[name] || "") +
      "</svg>"
    );
  }

  function currentPage() {
    const path = window.location.pathname.replace(/\\/g, "/");
    const parts = path.split("/");
    return parts[parts.length - 1] || "app.html";
  }

  const THEME_KEY = "scheduleguard-theme";

  function currentTheme() {
    const saved = window.localStorage.getItem(THEME_KEY);
    if (saved === "dark" || saved === "light") return saved;
    return "light";
  }

  function applyTheme(theme) {
    const next = theme === "dark" ? "dark" : "light";
    document.documentElement.setAttribute("data-theme", next);
    window.localStorage.setItem(THEME_KEY, next);
    document.querySelectorAll(".theme-toggle").forEach(function (btn) {
      const isDark = next === "dark";
      btn.setAttribute("aria-pressed", isDark ? "true" : "false");
      btn.setAttribute("aria-label", isDark ? "Switch to light theme" : "Switch to dark theme");
      btn.title = isDark ? "Light theme" : "Dark theme";
      const iconEl = btn.querySelector(".theme-toggle__icon");
      if (iconEl) iconEl.innerHTML = icon(isDark ? "sun" : "moon");
    });
  }

  function toggleTheme() {
    applyTheme(currentTheme() === "dark" ? "light" : "dark");
  }

  // Apply saved theme ASAP to avoid a light flash.
  applyTheme(currentTheme());

  function ensureShellMarkup() {
    if (document.getElementById("app-drawer")) return;

    const drawer = document.createElement("aside");
    drawer.id = "app-drawer";
    drawer.className = "app-drawer";
    drawer.setAttribute("aria-label", "Modules");
    drawer.innerHTML =
      '<div class="drawer-head">' +
      '<img class="brand-logo brand-logo--sg" src="img/scheduleguard-logo.svg" alt="" width="64" height="64" />' +
      '<div class="drawer-title"><span class="drawer-brand">ScheduleGuard</span><span class="drawer-school">SEAIT</span></div>' +
      '<button type="button" class="drawer-icon-btn drawer-menu-btn" aria-label="Menu" aria-expanded="false" aria-controls="drawer-nav">' +
      icon("menu") +
      "</button>" +
      "</div>" +
      '<nav class="drawer-nav" id="drawer-nav" aria-label="Modules"></nav>' +
      '<div class="drawer-foot">' +
      '<span class="drawer-avatar" id="drawer-avatar" aria-hidden="true"></span>' +
      '<div class="drawer-user"><span class="drawer-user__name" id="drawer-user-name"></span><span id="drawer-user-role"></span></div>' +
      '<button type="button" class="drawer-icon-btn" id="drawer-logout-btn" aria-label="Sign out" title="Sign out">' +
      icon("signOut") +
      "</button>" +
      "</div>";

    document.body.classList.add("has-app-drawer");
    document.body.insertBefore(drawer, document.body.firstChild);
    drawer.querySelector(".drawer-menu-btn").addEventListener("click", function () {
      const open = drawer.classList.toggle("is-menu-open");
      this.setAttribute("aria-expanded", open ? "true" : "false");
    });
    decorateTopbars();

    document.querySelectorAll('.topbar a.text-link[href="app.html"]').forEach(function (a) {
      a.hidden = true;
    });

    // Sign out lives in the sidebar only — hide duplicate topbar buttons.
    document.querySelectorAll(".topbar-actions #logout-btn, .topbar #logout-btn").forEach(function (btn) {
      btn.hidden = true;
    });
  }

  // Page headers match the dashboard: eyebrow (department · term), title, one-line blurb.
  const PAGE_HEADERS = {
    "attendance-faculty.html": ["My attendance", "Your time-in records and any late or absent hours."],
    "attendance-hr.html": ["Attendance review", "Faculty attendance and performance records to review."],
    "audit.html": ["Audit trail", "Every change made in ScheduleGuard, newest first."],
    "blocking.html": ["Blocking list", "Students with holds and what they still need to clear."],
    "curriculum.html": ["Manage subjects", "Curriculum subjects by program and year level."],
    "enrollment.html": ["Class blocks / Enrollment", "Build class blocks and enroll students into them."],
    "evaluation.html": ["Evaluation", "Evaluate students before they enroll for the term."],
    "faculty-schedule-dean.html": ["Faculty schedule", "Each faculty member's weekly classes and teaching load."],
    "faculty-schedule.html": ["Faculty schedule", "Your weekly teaching schedule."],
    "faculty-schedule-hr.html": ["Faculty schedule", "Faculty with classes this term, by department, with each person's timetable and subjects."],
    "irregular-schedule.html": ["Irregular schedule", "Custom schedules for irregular students."],
    "programhead-users.html": ["Students & faculty", "Students and faculty in your department."],
    "rooms.html": ["Rooms", "Rooms, their capacity and any restrictions."],
    "schedules.html": ["Timetable builder", "Build and adjust class meetings on the weekly grid."],
    "departments.html": ["Departments", "Add, rename or switch off the departments of the school."],
    "settings.html": ["System settings", "The active term and other system-wide options."],
    "student-schedule-dean.html": ["Class blocks", "Class block schedules for the current term."],
    "student-schedule.html": ["My schedule", "Your enrollment status, weekly timetable and subjects for the term."],
    "subjects.html": ["Block subjects", "Subjects for each class block, with population and instructors."],
    "tbf-schedule-dean.html": ["TBF (unassigned)", "Class meetings that still have no instructor."],
    "users.html": ["Users", "Accounts and roles across ScheduleGuard."],
  };

  function headerEyebrow(user) {
    const parts = [];
    if (user && user.departmentName) parts.push(user.departmentName);
    // Same form as the dashboard: "AY2025-2026 · Sem 2".
    if (user && user.termLabel) parts.push(String(user.termLabel).replace(/\s+Sem\s+/, " · Sem "));
    return parts.length ? parts.join(" · ") : "ScheduleGuard";
  }

  // Page title follows the sidebar label for this page, so both always read the same.
  function setHeaderTitleFromNav(role) {
    const page = currentPage();
    let label = "";
    Object.keys(MODULES).forEach(function (key) {
      if (role && key !== role) return;
      (MODULES[key] || []).forEach(function (link) {
        (link.children || [link]).forEach(function (item) {
          if (!label && item.href === page) label = item.label;
        });
      });
    });
    if (!label || page === "app.html") return;
    document.querySelectorAll(".topbar.db-header [data-shell-title]").forEach(function (h1) {
      h1.textContent = label;
    });
  }

  function setHeaderEyebrows(user) {
    document.querySelectorAll("[data-shell-eyebrow]").forEach(function (el) {
      el.textContent = headerEyebrow(user);
    });
  }

  // Turn an old "ScheduleGuard + meta line" topbar into the dashboard header layout.
  // The old meta line stays in the DOM (hidden) because page scripts write into its spans.
  function upgradeTopbar(topbar) {
    if (topbar.classList.contains("db-header")) return;
    const text = topbar.querySelector(":scope > div:not(.topbar-actions)");
    const h1 = text && text.querySelector("h1");
    if (!h1) return;
    const meta = text.querySelector(".meta");
    const info = PAGE_HEADERS[currentPage()];
    let title = info ? info[0] : "";
    if (!title && meta) {
      const clone = meta.cloneNode(true);
      clone.querySelectorAll("#user-label, #term-label").forEach(function (el) {
        el.remove();
      });
      const parts = clone.textContent.split("·").map(function (p) {
        return p.trim();
      }).filter(Boolean);
      title = parts[parts.length - 1] || "";
    }
    if (!title) return;

    topbar.classList.add("db-header");
    text.classList.add("db-header__text");

    const eyebrow = document.createElement("p");
    eyebrow.className = "db-eyebrow";
    eyebrow.setAttribute("data-shell-eyebrow", "");
    eyebrow.textContent = headerEyebrow(window.ScheduleGuardApi && window.ScheduleGuardApi.getStoredUser());
    text.insertBefore(eyebrow, h1);
    h1.textContent = title;
    h1.setAttribute("data-shell-title", "");

    if (info && info[1]) {
      const blurb = document.createElement("p");
      blurb.className = "db-header__blurb";
      blurb.textContent = info[1];
      h1.after(blurb);
    }
    if (meta) meta.hidden = true;
  }

  function decorateTopbars() {
    document.querySelectorAll(".topbar").forEach(function (topbar) {
      upgradeTopbar(topbar);
      topbar.classList.add("app-bar");
      let actions = topbar.querySelector(".topbar-actions");
      if (!actions) {
        actions = document.createElement("div");
        actions.className = "topbar-actions";
        topbar.appendChild(actions);
      }

      if (!actions.querySelector(".brand-logo--cict")) {
        const logo = document.createElement("img");
        logo.className = "brand-logo brand-logo--cict";
        logo.src = "img/cict-logo.png";
        logo.alt = "CICT";
        logo.width = 96;
        logo.height = 96;
        actions.insertBefore(logo, actions.firstChild);
      }

      if (!actions.querySelector(".brand-logo--seait")) {
        const seait = document.createElement("img");
        seait.className = "brand-logo brand-logo--seait";
        seait.src = "img/seait-logo.png";
        seait.alt = "SEAIT";
        seait.width = 76;
        seait.height = 71;
        actions.insertBefore(seait, actions.querySelector(".brand-logo--cict"));
      }

      if (!actions.querySelector(".theme-toggle")) {
        const toggle = document.createElement("button");
        toggle.type = "button";
        toggle.className = "theme-toggle";
        toggle.innerHTML = '<span class="theme-toggle__icon" aria-hidden="true"></span>';
        toggle.addEventListener("click", toggleTheme);
        // Place to the right of the CICT logo.
        const cict = actions.querySelector(".brand-logo--cict");
        if (cict && cict.nextSibling) {
          actions.insertBefore(toggle, cict.nextSibling);
        } else if (cict) {
          actions.appendChild(toggle);
        } else {
          actions.insertBefore(toggle, actions.firstChild);
        }
      }
    });

    applyTheme(currentTheme());
  }

  function formatLoadChip(value) {
    const n = Number(value);
    if (!Number.isFinite(n) || n <= 0) return "0 load";
    return (Math.round(n * 100) / 100) + " load left";
  }

  function formatNoLoadChip(count) {
    const n = Number(count);
    if (!Number.isFinite(n) || n <= 0) return "0 no load";
    return n + " no load";
  }

  function getSessionRole() {
    if (!window.ScheduleGuardApi || typeof window.ScheduleGuardApi.getStoredUser !== "function") {
      return null;
    }
    const user = window.ScheduleGuardApi.getStoredUser();
    return user && user.role ? user.role : null;
  }

  async function decorateScheduleNavSummaries(role) {
    role = role || getSessionRole();
    if (role !== "Dean" && role !== "ProgramHead") return;
    if (!window.ScheduleGuardApi) return;

    const [tbfResult, facultyResult] = await Promise.allSettled([
      window.ScheduleGuardApi.api("/schedules/tbf-summary.php", { method: "GET" }),
      window.ScheduleGuardApi.api("/schedules/faculty-no-load-summary.php", { method: "GET" }),
    ]);

    if (tbfResult.status === "fulfilled") {
      const tbfLoad =
        tbfResult.value.data &&
        tbfResult.value.data.summary &&
        tbfResult.value.data.summary.totalLoad;
      const tbfLink = document.querySelector('.drawer-sublink[href="tbf-schedule-dean.html"]');
      if (tbfLink && tbfLoad != null) {
        tbfLink.innerHTML =
          'TBF (unassigned) <span class="nav-load-left nav-badge-tbf">' +
          formatLoadChip(tbfLoad) +
          "</span>";
      }
    }

    if (facultyResult.status === "fulfilled") {
      const noLoadCount =
        facultyResult.value.data &&
        facultyResult.value.data.summary &&
        facultyResult.value.data.summary.noLoadCount != null
          ? facultyResult.value.data.summary.noLoadCount
          : null;
      const facultyLink = document.querySelector(
        '.drawer-sublink[href="faculty-schedule-dean.html"]'
      );
      if (facultyLink && noLoadCount != null) {
        facultyLink.innerHTML =
          'Faculty schedule <span class="nav-load-left nav-badge-no-load">' +
          formatNoLoadChip(noLoadCount) +
          "</span>";
      }
    }
  }

  function renderUserCard(user) {
    if (!user) return;
    const first = user.firstName || "";
    const last = user.lastName || "";
    document.getElementById("drawer-avatar").textContent = (first.charAt(0) + last.charAt(0)).toUpperCase();
    document.getElementById("drawer-user-name").textContent = (first + " " + last).trim();
    document.getElementById("drawer-user-role").textContent =
      user.role === "ProgramHead" ? "Program Head" : user.role || "";
  }

  function bindScheduleDrawerToggle(nav, role) {
    nav.querySelectorAll(".drawer-toggle").forEach(function (btn) {
      btn.addEventListener("click", function () {
        const group = btn.closest(".drawer-group");
        if (!group) return;
        const willOpen = !group.classList.contains("is-open");
        group.classList.toggle("is-open", willOpen);
        btn.setAttribute("aria-expanded", willOpen ? "true" : "false");
        if (
          willOpen &&
          group.querySelector('.drawer-sublink[href="faculty-schedule-dean.html"]')
        ) {
          decorateScheduleNavSummaries(role);
        }
      });
    });
  }

  function renderNav(role, user) {
    const nav = document.getElementById("drawer-nav");
    if (!nav) return;
    const page = currentPage();
    let links = (MODULES[role] || MODULES.Checker).slice();

    if (role === "Faculty" && user && user.evaluator) {
      const ev = user.evaluator;
      if (ev.evaluatorCanAddStudent) {
        links.push({ href: "programhead-users.html", label: "Add student" });
      }
      if (ev.evaluatorCanEvaluate) {
        links.push({ href: "evaluation.html", label: "Evaluation" });
      }
      if (ev.evaluatorCanAssignBlock) {
        links.push({ href: "enrollment.html", label: "Class blocks / Enrollment" });
      }
      if (ev.evaluatorCanAssignIrregular) {
        links.push({ href: "irregular-schedule.html", label: "Irregular schedule" });
      }
    }

    nav.innerHTML = links
      .map(function (link, index) {
        if (link.children && link.children.length) {
          const childActive = link.children.some(function (c) {
            return c.href === page;
          });
          const groupActive = childActive || SCHEDULE_CHILD_PAGES[page];
          // The dashboard also shows the group open, so its load badges are visible.
          const expanded = groupActive || page === "app.html";
          const open = expanded ? " is-open" : "";
          const activeParent = groupActive ? " is-active" : "";
          const kids = link.children
            .map(function (child) {
              const active = page === child.href ? " is-active" : "";
              return (
                '<a class="drawer-sublink' +
                active +
                '" href="' +
                child.href +
                '">' +
                child.label +
                "</a>"
              );
            })
            .join("");
          return (
            '<div class="drawer-group' +
            open +
            '" data-drawer-group="' +
            index +
            '">' +
            '<button type="button" class="drawer-link drawer-toggle' +
            activeParent +
            '" aria-expanded="' +
            (expanded ? "true" : "false") +
            '">' +
            '<span class="drawer-link__label">' +
            icon("calendar") +
            link.label +
            "</span>" +
            '<span class="drawer-caret" aria-hidden="true"></span>' +
            "</button>" +
            '<div class="drawer-submenu">' +
            kids +
            "</div>" +
            "</div>"
          );
        }

        // A link to a section of this page ("page.html#id"): the first one starts
        // highlighted; the page itself moves the highlight as it scrolls.
        const sectionOfPage = link.href.indexOf("#") > 0 && link.href.split("#")[0] === page;
        const firstSection = sectionOfPage && links.findIndex(function (l) {
          return l.href && l.href.split("#")[0] === page;
        }) === index;
        const active = page === link.href || firstSection ? " is-active" : "";
        return (
          '<a class="drawer-link' +
          active +
          '" href="' +
          link.href +
          '"' +
          (active ? ' aria-current="page"' : "") +
          ">" +
          icon(link.icon || link.href) +
          link.label +
          "</a>"
        );
      })
      .join("");

    bindScheduleDrawerToggle(nav, role);
  }

  async function bindLogout(button) {
    if (!button) return;
    button.addEventListener("click", async function () {
      button.disabled = true;
      try {
        await window.ScheduleGuardApi.api("/auth/logout.php", {
          method: "POST",
          body: "{}",
        });
      } catch {
        /* ignore */
      }
      window.ScheduleGuardApi.clearSession();
      window.location.href = "index.html";
    });
  }

  async function initShell() {
    if (!document.querySelector(".app-shell")) return;
    if (!window.ScheduleGuardApi || !window.ScheduleGuardApi.getToken()) return;

    ensureShellMarkup();

    try {
      const result = await window.ScheduleGuardApi.api("/auth/me.php", { method: "GET" });
      const user = result.data.user;
      window.ScheduleGuardApi.setSession(user, window.ScheduleGuardApi.getToken());

      renderUserCard(user);
      setHeaderEyebrows(user);
      setHeaderTitleFromNav(user.role);
      renderNav(user.role, user);
      await decorateScheduleNavSummaries(user.role);
      bindLogout(document.getElementById("drawer-logout-btn"));
    } catch {
      const stored = getSessionRole();
      if (stored) {
        renderUserCard(window.ScheduleGuardApi.getStoredUser());
        renderNav(stored, null);
        await decorateScheduleNavSummaries(stored);
        bindLogout(document.getElementById("drawer-logout-btn"));
      }
    }
  }

  window.ScheduleGuardShell = {
    init: initShell,
    refreshScheduleNavSummaries: decorateScheduleNavSummaries,
    modules: MODULES,
    applyTheme: applyTheme,
    toggleTheme: toggleTheme,
    currentTheme: currentTheme,
  };

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initShell);
  } else {
    initShell();
  }
})(window);
