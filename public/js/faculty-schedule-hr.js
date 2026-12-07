(async function () {
  "use strict";

  // HR Faculty schedule: department cards → cards of faculty who already have
  // classes this term → that person's weekly timetable and subjects.
  // The step lives in the URL (?dept=<uid>&faculty=<uid>) so Back works.

  const Att = window.ScheduleGuardAttendance;
  const Api = window.ScheduleGuardApi;
  const user = await Att.requireRole(["HR"]);
  if (!user) return;

  document.getElementById("user-label").textContent = user.firstName + " " + user.lastName;
  Att.bindLogout(document.getElementById("logout-btn"));

  const $ = function (id) { return document.getElementById(id); };
  const alertEl = $("fsh-alert");
  const searchEl = $("fsh-q");

  const SUBJECT_TONES = 6;
  const DAY_ORDER = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"];

  let departments = []; // active departments, A–Z
  let facultyById = {}; // uid → { uid, name, email, schoolId, type, deptId, deptName, rows: [] }
  let termLabel = "";

  function escapeHtml(value) {
    return String(value == null ? "" : value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function initials(name) {
    const parts = String(name || "").trim().split(/\s+/);
    return ((parts[0] || "").charAt(0) + (parts.length > 1 ? parts[parts.length - 1].charAt(0) : "")).toUpperCase();
  }

  function minutes(t) {
    const p = String(t || "0:0").split(":");
    return Number(p[0]) * 60 + Number(p[1] || 0);
  }

  function to12(t) {
    const m = minutes(t);
    const h = Math.floor(m / 60);
    return (h % 12 || 12) + ":" + String(m % 60).padStart(2, "0") + " " + (h >= 12 ? "PM" : "AM");
  }

  function hoursText(n) {
    const r = Math.round(n * 10) / 10;
    return String(r);
  }

  function plural(n, one, many) {
    return n + " " + (n === 1 ? one : many);
  }

  // ---- data --------------------------------------------------------------

  function summarize(f) {
    const codes = {};
    let mins = 0;
    f.rows.forEach(function (r) {
      codes[r.subjectCode || r.subjectName] = true;
      mins += Math.max(0, minutes(r.endTime) - minutes(r.startTime));
    });
    f.codes = Object.keys(codes).sort();
    f.classes = f.rows.length;
    f.hours = mins / 60;
  }

  async function load() {
    const [view, deps, people] = await Promise.all([
      Api.api("/schedules/faculty-view.php"),
      Api.api("/departments/index.php?active=1"),
      Api.api("/users/list.php?excludeStudents=1&page=1&pageSize=500"),
    ]);

    termLabel = (view.data.term && view.data.term.label) || "";
    departments = (deps.data.departments || []).map(function (d) { return { uid: d.uid, name: d.name }; });

    const users = {};
    (people.data.users || []).forEach(function (u) { users[u.uid] = u; });

    facultyById = {};
    (view.data.schedules || []).forEach(function (r) {
      if (!r.facultyId) return; // TBF: no instructor yet
      let f = facultyById[r.facultyId];
      if (!f) {
        const u = users[r.facultyId] || {};
        f = facultyById[r.facultyId] = {
          uid: r.facultyId,
          name: u.fullName || r.facultyName || "Faculty",
          email: u.email || r.facultyEmail || "",
          schoolId: u.schoolId || "",
          type: u.employmentType === "PartTime" ? "Part-time" : "Regular",
          // The person's own department; the class's department if the account has none.
          deptId: u.departmentId || r.departmentId || "",
          deptName: u.departmentName || r.departmentName || "",
          rows: [],
        };
      }
      f.rows.push(r);
    });
    Object.keys(facultyById).forEach(function (k) { summarize(facultyById[k]); });

    // A department that has scheduled faculty but is not in the active list
    // (inactive, or no department) still gets a card, so nobody is hidden.
    Object.keys(facultyById).forEach(function (k) {
      const f = facultyById[k];
      if (!departments.some(function (d) { return d.uid === f.deptId; })) {
        departments.push({ uid: f.deptId, name: f.deptName || "No department" });
      }
    });
  }

  function facultyIn(deptId) {
    return Object.keys(facultyById)
      .map(function (k) { return facultyById[k]; })
      .filter(function (f) { return f.deptId === deptId; })
      .sort(function (a, b) { return a.name.localeCompare(b.name); });
  }

  // ---- routing -----------------------------------------------------------

  function readStep() {
    const p = new URLSearchParams(location.search);
    return { dept: p.get("dept"), faculty: p.get("faculty") };
  }

  function go(dept, faculty) {
    const p = new URLSearchParams();
    if (dept !== null && dept !== undefined) p.set("dept", dept);
    if (faculty) p.set("faculty", faculty);
    const qs = p.toString();
    history.pushState(null, "", location.pathname + (qs ? "?" + qs : ""));
    render();
    window.scrollTo({ top: 0, behavior: "smooth" });
  }

  window.addEventListener("popstate", render);

  function crumbs(step, dept, fac) {
    const el = $("fsh-crumbs");
    if (step.dept === null) { el.hidden = true; el.innerHTML = ""; return; }
    let html = '<button type="button" data-go-depts>Departments</button>';
    if (dept) {
      html += '<span aria-hidden="true">/</span>';
      html += fac
        ? '<button type="button" data-go-dept="' + escapeHtml(dept.uid) + '">' + escapeHtml(dept.name) + "</button>"
        : '<span aria-current="page">' + escapeHtml(dept.name) + "</span>";
    }
    if (fac) html += '<span aria-hidden="true">/</span><span aria-current="page">' + escapeHtml(fac.name) + "</span>";
    el.innerHTML = html;
    el.hidden = false;
    el.querySelector("[data-go-depts]").addEventListener("click", function () { go(null, null); });
    const back = el.querySelector("[data-go-dept]");
    if (back) back.addEventListener("click", function () { go(back.getAttribute("data-go-dept"), null); });
  }

  function render() {
    const step = readStep();
    const dept = step.dept !== null ? departments.find(function (d) { return d.uid === step.dept; }) : null;
    const fac = step.faculty ? facultyById[step.faculty] : null;

    $("fsh-depts").hidden = !!dept;
    $("fsh-faculty").hidden = !dept || !!fac;
    $("fsh-detail").hidden = !fac;
    crumbs(step, dept, fac);

    if (fac) renderDetail(fac, dept);
    else if (dept) renderFaculty(dept);
    else renderDepts();
  }

  // ---- step 1: departments ----------------------------------------------

  function renderDepts() {
    const total = Object.keys(facultyById).length;
    $("fsh-total").textContent = String(total);
    $("fsh-dept-empty").hidden = departments.length > 0;
    const wrap = $("fsh-dept-cards");
    wrap.innerHTML = departments.map(function (d) {
      const list = facultyIn(d.uid);
      const classes = list.reduce(function (n, f) { return n + f.classes; }, 0);
      const none = list.length === 0;
      return (
        '<button type="button" class="fsh-card fsh-dept' + (none ? " is-empty" : "") + '" data-dept="' + escapeHtml(d.uid) + '"' +
        (none ? " disabled" : "") + ">" +
        '<span class="fsh-dept__top"><span class="fsh-dept__name">' + escapeHtml(d.name) + "</span>" +
        '<span class="fsh-dept__count">' + list.length + "</span></span>" +
        '<span class="fsh-dept__note">' +
        (none ? "No faculty scheduled yet" : plural(list.length, "faculty member", "faculty") + " with a schedule · " + plural(classes, "class", "classes") + " a week") +
        "</span></button>"
      );
    }).join("");
    wrap.querySelectorAll("[data-dept]:not([disabled])").forEach(function (b) {
      b.addEventListener("click", function () { go(b.getAttribute("data-dept"), null); });
    });
  }

  // ---- step 2: faculty cards --------------------------------------------

  function renderFaculty(dept) {
    $("fsh-faculty-title").textContent = dept.name + " faculty";
    const q = searchEl.value.trim().toLowerCase();
    const all = facultyIn(dept.uid);
    const list = all.filter(function (f) {
      if (!q) return true;
      return [f.name, f.email, f.schoolId].concat(f.codes).some(function (v) {
        return String(v || "").toLowerCase().indexOf(q) !== -1;
      });
    });
    $("fsh-faculty-count").textContent = String(all.length);
    const empty = $("fsh-faculty-empty");
    empty.hidden = list.length > 0;
    empty.textContent = q ? "No faculty match “" + searchEl.value.trim() + "”." : "No faculty in " + dept.name + " have classes this term.";

    const wrap = $("fsh-faculty-cards");
    wrap.innerHTML = list.map(function (f) {
      return (
        '<button type="button" class="fsh-card fsh-fac" data-faculty="' + escapeHtml(f.uid) + '">' +
        '<span class="fsh-fac__who"><span class="fsh-avatar" aria-hidden="true">' + escapeHtml(initials(f.name)) + "</span>" +
        '<span><span class="fsh-fac__name">' + escapeHtml(f.name) + "</span>" +
        '<span class="fsh-fac__type">' + escapeHtml(f.type + " faculty" + (f.schoolId ? " · " + f.schoolId : "")) + "</span></span></span>" +
        '<span class="fsh-stats fsh-stats--tiles">' +
        stat(f.codes.length, f.codes.length === 1 ? "subject" : "subjects") +
        stat(f.classes, "classes / wk") +
        stat(hoursText(f.hours), "hours / wk") +
        "</span>" +
        '<span class="fsh-codes">' + f.codes.map(function (c, i) {
          return '<span class="fsh-code fsh-tone-' + (i % SUBJECT_TONES) + '">' + escapeHtml(c) + "</span>";
        }).join("") + "</span>" +
        "</button>"
      );
    }).join("");
    wrap.querySelectorAll("[data-faculty]").forEach(function (b) {
      b.addEventListener("click", function () { go(dept.uid, b.getAttribute("data-faculty")); });
    });
  }

  function stat(value, label) {
    return '<span class="fsh-stat"><strong>' + escapeHtml(value) + "</strong><span>" + escapeHtml(label) + "</span></span>";
  }

  searchEl.addEventListener("input", function () {
    const step = readStep();
    const dept = departments.find(function (d) { return d.uid === step.dept; });
    if (dept) renderFaculty(dept);
  });

  // ---- step 3: one person -----------------------------------------------

  function renderDetail(f, dept) {
    $("fsh-avatar").textContent = initials(f.name);
    $("fsh-name").textContent = f.name;
    $("fsh-meta").textContent = [f.type + " faculty", dept ? dept.name : f.deptName, f.email, termLabel.replace(/\s+Sem\s+/, " · Sem ")]
      .filter(Boolean).join(" · ");
    $("fsh-person-stats").innerHTML =
      '<div><dt>Subjects</dt><dd>' + f.codes.length + "</dd></div>" +
      '<div><dt>Classes / wk</dt><dd>' + f.classes + "</dd></div>" +
      '<div><dt>Hours / wk</dt><dd>' + hoursText(f.hours) + "</dd></div>";

    $("schedule-grid").innerHTML = window.renderScheduleGrid(f.rows.map(function (r) {
      const parts = [r.subjectCode];
      if (r.blockName) parts.push(r.blockName);
      const room = (r.roomLabel || r.roomName || "").trim();
      if (room) parts.push(room);
      return { day: r.day, startTime: r.startTime, endTime: r.endTime, label: parts.join(" · ") };
    }));

    $("fsh-subjects").innerHTML = f.codes.map(function (code, i) {
      const rows = f.rows.filter(function (r) { return (r.subjectCode || r.subjectName) === code; })
        .sort(function (a, b) {
          return DAY_ORDER.indexOf(a.day) - DAY_ORDER.indexOf(b.day) || minutes(a.startTime) - minutes(b.startTime);
        });
      const first = rows[0];
      const blocks = Array.from(new Set(rows.map(function (r) { return r.blockName; }).filter(Boolean)))
        .sort(function (a, b) { return a.localeCompare(b, undefined, { numeric: true }); });
      const split = [first.lectureHours ? first.lectureHours + " lec" : "", first.labHours ? first.labHours + " lab" : ""].filter(Boolean).join(" · ");
      return (
        '<article class="stu-card">' +
        '<div class="stu-card__head">' +
        '<span class="stu-card__code fsh-code fsh-tone-' + (i % SUBJECT_TONES) + '">' + escapeHtml(code) + "</span>" +
        '<span class="stu-card__block">' + escapeHtml(plural(Number(first.subjectUnits) || 0, "unit", "units") + (split ? " · " + split : "")) + "</span>" +
        "</div>" +
        '<h3 class="stu-card__title">' + escapeHtml(first.subjectName || "") + "</h3>" +
        '<p class="stu-card__who">' + escapeHtml(blocks.join(", ") || "—") + "</p>" +
        '<ul class="stu-card__times">' + rows.map(function (r) {
          const room = (r.roomLabel || r.roomName || "").trim();
          return '<li><span class="stu-card__day">' + escapeHtml(String(r.day || "").slice(0, 3)) + "</span>" +
            '<span class="stu-card__time">' + escapeHtml(to12(r.startTime) + " – " + to12(r.endTime)) + "</span>" +
            (room ? '<span class="stu-card__room">' + escapeHtml(room) + "</span>" : "") + "</li>";
        }).join("") + "</ul>" +
        "</article>"
      );
    }).join("");
  }

  $("fsh-download").addEventListener("click", function () { window.print(); });

  try {
    await load();
    render();
  } catch (err) {
    alertEl.textContent = err.message || "Unable to load faculty schedules.";
    alertEl.classList.add("show");
  }
})();
