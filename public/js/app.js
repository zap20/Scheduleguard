(function () {
  "use strict";

  const Api = window.ScheduleGuardApi;
  const root = document.getElementById("dashboard-root");
  const alertEl = document.getElementById("dash-alert");
  const titleEl = document.getElementById("dash-title");
  const blurbEl = document.getElementById("dash-blurb");
  const eyebrowEl = document.getElementById("dash-eyebrow");

  const PERIODS = [
    ["daily", "Daily"],
    ["weekly", "Weekly"],
    ["monthly", "Monthly"],
    ["semester", "Semester"],
    ["year", "Year"],
  ];
  const STATUS_TONES = { Present: "teal", Late: "amber", Absent: "red" };
  const WEEKDAYS = ["Sunday", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];

  let selectedPeriod = "monthly";
  let hrSelectedDepartmentId = "";
  let currentRole = null;
  let requestId = 0;

  /* ---------- formatting ---------- */

  function escapeHtml(value) {
    return String(value ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function num(value) {
    const n = Number(value);
    return Number.isFinite(n) ? n.toLocaleString("en-US", { maximumFractionDigits: 2 }) : "0";
  }

  function plural(count, one, many) {
    return num(count) + " " + (Number(count) === 1 ? one : many || one + "s");
  }

  function percent(part, total) {
    return total > 0 ? Math.round((part / total) * 100) + "%" : "–";
  }

  function greeting(name) {
    const hour = new Date().getHours();
    const part = hour < 12 ? "morning" : hour < 18 ? "afternoon" : "evening";
    return "Good " + part + ", " + name;
  }

  function todayLabel() {
    return new Date().toLocaleDateString("en-US", { weekday: "long", month: "long", day: "numeric" });
  }

  function timeRange(row) {
    return row.startTime + "–" + row.endTime;
  }

  function joinParts(parts) {
    return parts
      .filter(function (p) {
        return p != null && String(p).trim() !== "";
      })
      .join(" · ");
  }

  function scanTime(value) {
    const date = new Date(String(value || "").replace(" ", "T"));
    if (Number.isNaN(date.getTime())) return String(value || "");
    return date.toLocaleString("en-US", {
      month: "short",
      day: "numeric",
      hour: "numeric",
      minute: "2-digit",
    });
  }

  /* ---------- shared pieces (title, sub and label arguments are escaped here) ---------- */

  function setHeader(eyebrow, title, blurb) {
    eyebrowEl.textContent = eyebrow;
    titleEl.textContent = title;
    blurbEl.textContent = blurb;
  }

  function link(href, label, className) {
    return (
      '<a href="' + escapeHtml(href) + '"' + (className ? ' class="' + className + '"' : "") + ">" +
      escapeHtml(label) +
      "</a>"
    );
  }

  function empty(text) {
    return '<p class="db-empty">' + escapeHtml(text) + "</p>";
  }

  function card(options) {
    return (
      '<section class="db-card"><div class="db-card__head"><div><h2>' +
      escapeHtml(options.title) +
      "</h2>" +
      (options.sub ? '<p class="db-sub">' + escapeHtml(options.sub) + "</p>" : "") +
      "</div>" +
      (options.action || "") +
      "</div>" +
      options.body +
      (options.foot ? '<div class="db-card__foot">' + options.foot + "</div>" : "") +
      "</section>"
    );
  }

  function tile(label, value, note, tone) {
    return (
      '<div class="db-tile ' + (tone || "") + '"><span class="db-tile__label">' +
      escapeHtml(label) +
      '</span><span class="db-tile__value">' +
      escapeHtml(value) +
      '</span><span class="db-tile__note">' +
      escapeHtml(note) +
      "</span></div>"
    );
  }

  function statBox(label, value) {
    return (
      '<div class="db-stat db-stat--box"><span>' + escapeHtml(label) + "</span><strong>" +
      num(value) +
      "</strong></div>"
    );
  }

  /** One segmented bar plus its legend. items: [{label, value, tone, note}] */
  function stackedBar(items) {
    const summary = items
      .map(function (i) {
        return i.label + " " + num(i.value);
      })
      .join(", ");
    return (
      '<div class="db-stack" role="img" aria-label="' + escapeHtml(summary) + '">' +
      items
        .filter(function (i) {
          return Number(i.value) > 0;
        })
        .map(function (i) {
          return '<span class="tone-' + i.tone + '" style="--n:' + Number(i.value) + '"></span>';
        })
        .join("") +
      '</div><div class="db-stats">' +
      items
        .map(function (i) {
          return (
            '<div class="db-stat"><span class="db-key tone-' + i.tone + '">' +
            escapeHtml(i.label) +
            "</span><strong>" +
            num(i.value) +
            "</strong>" +
            (i.note ? "<span>" + escapeHtml(i.note) + "</span>" : "") +
            "</div>"
          );
        })
        .join("") +
      "</div>"
    );
  }

  function table(columns, rows) {
    function cellClass(c) {
      return c.className ? ' class="' + c.className + '"' : "";
    }
    return (
      '<div class="db-scroll"><table class="db-table"><thead><tr>' +
      columns
        .map(function (c) {
          return '<th scope="col"' + cellClass(c) + ">" + escapeHtml(c.label) + "</th>";
        })
        .join("") +
      "</tr></thead><tbody>" +
      rows
        .map(function (row) {
          return (
            "<tr>" +
            columns
              .map(function (c) {
                return "<td" + cellClass(c) + ">" + c.render(row) + "</td>";
              })
              .join("") +
            "</tr>"
          );
        })
        .join("") +
      "</tbody></table></div>"
    );
  }

  function numberColumn(label, key) {
    return {
      label: label,
      className: "is-num",
      render: function (row) {
        return num(row[key]);
      },
    };
  }

  function subjectCell(row) {
    const code = row.subjectCode || row.subjectName;
    return (
      "<strong>" + escapeHtml(code) + "</strong>" +
      (row.subjectName && row.subjectName !== code
        ? ' <span class="db-muted">' + escapeHtml(row.subjectName) + "</span>"
        : "")
    );
  }

  function lines(rows) {
    return (
      '<ul class="db-list">' +
      rows
        .map(function (r) {
          return (
            "<li><span>" + escapeHtml(r[0]) + "</span><strong" +
            (r[2] ? ' class="' + r[2] + '"' : "") +
            ">" +
            escapeHtml(r[1]) +
            "</strong></li>"
          );
        })
        .join("") +
      "</ul>"
    );
  }

  /* ---------- attendance (Faculty, Dean, HR) ---------- */

  function statusItems(chart) {
    const values = (chart && chart.values) || [];
    return ((chart && chart.labels) || []).map(function (label, i) {
      return { label: label, value: values[i] || 0, tone: STATUS_TONES[label] || "navy" };
    });
  }

  function presentCount(chart) {
    const item = statusItems(chart).find(function (i) {
      return i.label === "Present";
    });
    return item ? Number(item.value) : 0;
  }

  function periodButtons(active) {
    return (
      '<div class="db-seg" role="group" aria-label="Attendance period">' +
      PERIODS.map(function (p) {
        return (
          '<button type="button" data-period="' + p[0] + '" aria-pressed="' +
          (p[0] === active ? "true" : "false") +
          '">' +
          p[1] +
          "</button>"
        );
      }).join("") +
      "</div>"
    );
  }

  function rankList(title, rows, emptyText, hoursKey, noteFn) {
    return (
      "<div><h3>" + escapeHtml(title) + "</h3>" +
      (rows.length
        ? '<ul class="db-list">' +
          rows
            .map(function (row) {
              return (
                "<li><span>" + escapeHtml(row.rank) + ". " + escapeHtml(row.faculty.fullName) +
                "<small>" + escapeHtml(joinParts([row.faculty.email, noteFn(row)])) + "</small></span>" +
                "<strong>" + num(row[hoursKey]) + " hrs</strong></li>"
              );
            })
            .join("") +
          "</ul>"
        : empty(emptyText)) +
      "</div>"
    );
  }

  function attendanceCard(d, action) {
    const period = d.period || {};
    const chart = d.attendanceChart || { labels: [], values: [], total: 0 };
    const grace = d.graceMinutes != null ? d.graceMinutes : 20;
    return card({
      title: "Attendance",
      sub: joinParts([period.label, plural(chart.total, "scan"), grace + "-minute grace"]),
      action: action,
      body:
        periodButtons(period.period || selectedPeriod) +
        (chart.total > 0 ? stackedBar(statusItems(chart)) : empty("No attendance scans in this period.")) +
        '<div class="db-cols">' +
        rankList("Most absent hours", d.topAbsent || [], "No absences in this period.", "absentHours", function (r) {
          return num(r.lateHours) + " hrs late";
        }) +
        rankList("Most present hours", d.topPresent || [], "No present records in this period.", "presentHours", function (r) {
          return plural(r.presentCount, "scan");
        }) +
        "</div>",
    });
  }

  function bindPeriodButtons() {
    root.querySelectorAll("[data-period]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        const next = btn.getAttribute("data-period");
        if (next === selectedPeriod) return;
        reload(next, '[data-period="' + next + '"]');
      });
    });
  }

  /* ---------- Faculty ---------- */

  /** The class happening now, or the next one within a week. */
  function nextClass(rows, now) {
    const minutesNow = now.getHours() * 60 + now.getMinutes();
    function toMinutes(time) {
      const parts = String(time).split(":");
      return Number(parts[0]) * 60 + Number(parts[1]);
    }
    for (let offset = 0; offset <= 7; offset++) {
      const day = WEEKDAYS[(now.getDay() + offset) % 7];
      const candidates = rows
        .filter(function (r) {
          if (r.day !== day) return false;
          if (offset === 0) return toMinutes(r.endTime) > minutesNow;
          return true;
        })
        .sort(function (a, b) {
          return toMinutes(a.startTime) - toMinutes(b.startTime);
        });
      if (!candidates.length) continue;
      const row = candidates[0];
      const wait = toMinutes(row.startTime) - minutesNow;
      let label = "Next class · " + day;
      if (offset === 0 && wait <= 0) label = "Happening now";
      else if (offset === 0 && wait < 60) label = "Next class · in " + wait + " min";
      else if (offset === 0) label = "Next class · today";
      else if (offset === 1) label = "Next class · tomorrow";
      return { row: row, label: label };
    }
    return null;
  }

  function renderFaculty(d, user) {
    const now = new Date();
    const today = WEEKDAYS[now.getDay()];
    const classes = d.schedule.items || d.schedule.preview || [];
    const todays = classes.filter(function (r) {
      return r.day === today;
    });
    const next = nextClass(classes, now);
    const recent = d.attendance.recent || [];

    setHeader(
      todayLabel(),
      greeting(user.firstName),
      "Your classes today and how your attendance is tracking."
    );

    const hero = next
      ? '<section class="db-banner is-hero"><div><span class="db-banner__label">' +
        escapeHtml(next.label) +
        "</span><h2>" +
        escapeHtml(joinParts([next.row.subjectCode, next.row.subjectName])) +
        "</h2><p>" +
        escapeHtml(joinParts([next.row.blockName, next.row.day + " " + timeRange(next.row), next.row.roomLabel])) +
        "</p></div>" +
        link(d.schedule.href, "View full schedule", "db-btn db-btn--light") +
        "</section>"
      : "";

    root.innerHTML =
      hero +
      '<div class="db-cols">' +
      card({
        title: "Today's classes",
        sub: plural(d.schedule.total, "class meeting") + " a week this term",
        body: todays.length
          ? '<ul class="db-list db-classes">' +
            todays
              .map(function (r) {
                return (
                  "<li><time>" + escapeHtml(timeRange(r)) + "</time><span>" + subjectCell(r) +
                  "<small>" + escapeHtml(joinParts([r.blockName, r.roomLabel])) + "</small></span></li>"
                );
              })
              .join("") +
            "</ul>"
          : empty(classes.length ? "No classes on " + today + "." : "No teaching assignments yet this term."),
        foot: link(d.schedule.href, "Open teaching schedule"),
      }) +
      card({
        title: "My attendance",
        sub: plural(d.attendance.total, "scan") + " on record",
        body:
          (d.attendance.byStatus.total > 0 ? stackedBar(statusItems(d.attendance.byStatus)) : "") +
          (recent.length
            ? "<div><h3>Recent scans</h3><ul class=\"db-list\">" +
              recent
                .map(function (r) {
                  const tone = { Present: "db-text-ok", Late: "db-text-warn", Absent: "db-text-danger" }[r.status] || "";
                  return (
                    "<li><span><strong>" + escapeHtml(r.subjectCode || r.subjectName) + "</strong><small>" +
                    escapeHtml(scanTime(r.timestamp)) +
                    '</small></span><span class="' + tone + '">' + escapeHtml(r.status) + "</span></li>"
                  );
                })
                .join("") +
              "</ul></div>"
            : empty("No attendance scans yet. They appear here after a checker scans your class.")),
        foot: link(d.attendance.href, "Open attendance view"),
      }) +
      "</div>";
  }

  /* ---------- Student ---------- */

  function renderStudent(d, user) {
    const blocked = !d.blocking.cleared;
    const rows = d.schedule.preview || [];
    const total = Number(d.schedule.total) || 0;

    setHeader(
      todayLabel(),
      greeting(user.firstName),
      "Your enrollment clearance and finalized classes."
    );

    root.innerHTML =
      '<section class="db-banner ' + (blocked ? "is-danger" : "is-ok") +
      '"><div><span class="db-banner__label">Blocking status</span><h2>' +
      (blocked ? "Blocked from enrollment" : "Cleared for enrollment") +
      "</h2><p>" +
      (blocked
        ? d.blocking.reason
          ? "<strong>Reason:</strong> " + escapeHtml(d.blocking.reason)
          : "You have an active hold."
        : "You have no active holds.") +
      "</p></div>" +
      "</section>" +
      card({
        title: "Finalized schedule",
        sub:
          total > rows.length
            ? "Showing " + rows.length + " of " + plural(total, "class", "classes")
            : plural(total, "class", "classes"),
        action: link(d.schedule.href, "Open my schedule", "db-btn"),
        body: rows.length
          ? table(
              [
                { label: "Day", render: function (r) { return "<strong>" + escapeHtml(r.day) + "</strong>"; } },
                { label: "Time", className: "is-nowrap", render: function (r) { return escapeHtml(timeRange(r)); } },
                { label: "Subject", render: subjectCell },
                { label: "Instructor", render: function (r) { return escapeHtml(r.instructor || r.facultyName || "TBF"); } },
                { label: "Block", render: function (r) { return escapeHtml(r.blockName || "–"); } },
                { label: "Room", render: function (r) { return escapeHtml(r.roomLabel); } },
              ],
              rows
            ) + '<p class="db-sub">TBF means the instructor has not been assigned yet.</p>'
          : empty("No classes yet. They appear here once your Program Head distributes your schedule."),
      });
  }

  /* ---------- Dean ---------- */

  function conflictsCard(conflicts) {
    if (!(conflicts.total > 0)) {
      return (
        '<section class="db-banner is-ok"><div><span class="db-banner__label">Schedule conflicts</span>' +
        "<h2>Nothing to resolve</h2><p>No schedules are flagged as a conflict.</p></div></section>"
      );
    }
    const items = conflicts.items || [];
    const one = Number(conflicts.total) === 1;
    return card({
      title: "Needs review",
      sub:
        plural(conflicts.total, "schedule") + (one ? " is" : " are") +
        " in conflict and must be resolved before confirmation." +
        (conflicts.total > items.length ? " Showing the first " + items.length + "." : ""),
      action: link(conflicts.href, "Resolve in schedules", "db-btn"),
      body: table(
        [
          { label: "Subject", render: subjectCell },
          { label: "Faculty", render: function (r) { return escapeHtml(r.facultyName || "TBF"); } },
          { label: "Block", render: function (r) { return escapeHtml(r.blockName || "No block"); } },
          { label: "When", className: "is-nowrap", render: function (r) { return escapeHtml(r.day + " " + timeRange(r)); } },
          { label: "Room", render: function (r) { return escapeHtml(r.roomLabel); } },
        ],
        items
      ),
    });
  }

  function hiringTotals(hiring) {
    return (hiring && hiring.analytics && hiring.analytics.totals) || {};
  }

  function hiringBars(totals) {
    const rows = [
      ["Unassigned (TBF) load", totals.remainingTbfLoad, "navy"],
      ["Capacity of current faculty", totals.existingCapacity, "teal"],
      ["Load still uncovered", totals.remainingAfterExisting, "amber"],
    ];
    const max = Math.max.apply(
      null,
      rows.map(function (r) {
        return Number(r[1]) || 0;
      })
    );
    return (
      '<div class="db-bars">' +
      rows
        .map(function (r) {
          const width = max > 0 ? ((Number(r[1]) || 0) / max) * 100 : 0;
          return (
            '<div><div class="db-bars__row"><span>' + r[0] + "</span><strong>" + num(r[1]) +
            '</strong></div><div class="db-track"><span class="tone-' + r[2] + '" style="--w:' +
            width.toFixed(1) + '%"></span></div></div>'
          );
        })
        .join("") +
      "</div>"
    );
  }

  function renderDean(d, user) {
    const totals = hiringTotals(d.hiring);
    const chart = d.attendanceChart;
    const conflicts = Number(d.conflicts.total) || 0;
    const breakdown = d.scheduleBreakdown || {};

    setHeader(
      (d.term && d.term.label) || "Current term",
      greeting(user.firstName),
      "What needs your attention before schedules are confirmed."
    );

    root.innerHTML =
      '<section class="db-tiles" aria-label="Key figures">' +
      tile(
        "Schedules in conflict",
        num(conflicts),
        conflicts > 0 ? "Blocks confirmation" : plural(breakdown.confirmed || 0, "confirmed meeting"),
        conflicts > 0 ? "is-danger" : ""
      ) +
      tile("Unassigned (TBF) load", num(totals.remainingTbfLoad), "Teaching load with no faculty") +
      tile(
        "Faculty to hire",
        num(totals.totalHires),
        num(totals.fullTimeHires) + " full-time · " + num(totals.partTimeHires) + " part-time"
      ) +
      tile(
        "Present on time",
        percent(presentCount(chart), chart.total),
        chart.total > 0 ? (d.period && d.period.label) || "" : "No scans in this period"
      ) +
      "</section>" +
      conflictsCard(d.conflicts) +
      card({
        title: "Hiring outlook",
        sub: "Unassigned teaching load against the capacity of current faculty.",
        action: link("faculty-schedule-dean.html", "Open faculty load", "db-btn db-btn--outline"),
        body:
          '<div class="db-cols">' +
          hiringBars(totals) +
          '<div class="db-stats">' +
          statBox("Full-time to hire", totals.fullTimeHires) +
          statBox("Part-time to hire", totals.partTimeHires) +
          statBox("Faculty with no load", totals.noLoadFacultyCount) +
          statBox("Part-time to cut", totals.partTimeCuts || 0) +
          statBox("Full-time to cut", totals.fullTimeCuts || 0) +
          "</div></div>" +
          cutNotes((d.hiring && d.hiring.departments) || [], true),
      }) +
      attendanceCard(d, "");
    bindPeriodButtons();
  }

  /* ---------- HR ---------- */

  function departmentFilter(hiring) {
    const options = (hiring && hiring.departmentOptions) || [];
    if (!options.length) return "";
    return (
      '<label class="db-field">Department<select id="hr-department-filter">' +
      '<option value="">All departments</option>' +
      options
        .map(function (dept) {
          return (
            '<option value="' + escapeHtml(dept.uid) + '"' +
            (String(dept.uid) === String(hrSelectedDepartmentId) ? " selected" : "") +
            ">" +
            escapeHtml(dept.name) +
            "</option>"
          );
        })
        .join("") +
      "</select></label>"
    );
  }

  // Too many faculty for the classes: who to cut first (part-time, then full-time).
  // withOpenings (Dean): also say how many blocks or subject classes would use
  // the spare load instead of cutting anyone.
  function cutNotes(departments, withOpenings) {
    const items = [];
    departments.forEach(function (r) {
      const name = "<strong>" + escapeHtml(r.departmentName) + ":</strong> ";
      if (r.cutRecommendation) {
        items.push('<li class="is-warn"><span>' + name + escapeHtml(r.cutRecommendation) + "</span></li>");
      }
      if (withOpenings && r.openRecommendation) {
        items.push(
          '<li class="is-info"><span>' + escapeHtml(r.openRecommendation) + "</span>" +
          link("student-schedule-dean.html", "Class blocks") + "</li>"
        );
      }
    });
    return items.length ? '<ul class="db-notes db-notes--hr">' + items.join("") + "</ul>" : "";
  }

  function cutColumn(label, key) {
    return {
      label: label,
      className: "is-num",
      render: function (r) {
        const n = Number(r[key]) || 0;
        return n > 0 ? '<span class="db-text-warn">' + num(n) + "</span>" : "0";
      },
    };
  }

  function renderHr(d) {
    const hiring = d.hiring || {};
    const totals = hiringTotals(hiring);
    const departments = hiring.departments || [];

    setHeader(
      (d.term && d.term.label) || "Current term",
      "Staffing and attendance",
      "Where to hire, and which faculty records need a closer look."
    );

    root.innerHTML =
      card({
        title: "Faculty to hire",
        sub: "Based on the unassigned load left after current faculty capacity is used.",
        action: departmentFilter(hiring),
        body:
          '<div class="db-stats">' +
          statBox("Total to hire", totals.totalHires) +
          statBox("Full-time", totals.fullTimeHires) +
          statBox("Part-time", totals.partTimeHires) +
          statBox("Faculty with no load", totals.noLoadFacultyCount) +
          "</div>" +
          cutNotes(departments) +
          (departments.length
            ? table(
                [
                  { label: "Department", render: function (r) { return "<strong>" + escapeHtml(r.departmentName) + "</strong>"; } },
                  numberColumn("TBF load", "remainingTbfLoad"),
                  numberColumn("Capacity", "availableFromExistingFaculty"),
                  {
                    label: "Uncovered",
                    className: "is-num",
                    render: function (r) {
                      const gap = Number(r.remainingAfterExisting) || 0;
                      return gap > 0 ? '<span class="db-text-warn">' + num(gap) + "</span>" : "0";
                    },
                  },
                  numberColumn("Hire full-time", "fullTimeHiresRecommended"),
                  numberColumn("Hire part-time", "partTimeHiresRecommended"),
                  cutColumn("Cut part-time", "partTimeCutRecommended"),
                  cutColumn("Cut full-time", "fullTimeCutRecommended"),
                ],
                departments
              )
            : empty("No departments to show.")),
      }) +
      card({
        title: "Faculty schedule",
        sub: "Who already has classes this term, by department, with each person's timetable and subjects.",
        action: link("faculty-schedule-hr.html", "Open faculty schedule", "db-btn"),
        body: '<p id="hr-fs-summary" class="db-muted">Counting scheduled faculty…</p>',
      }) + attendanceCard(d, link("attendance-hr.html", "Open attendance review", "db-btn"));

    loadHrFacultyScheduleSummary();

    bindPeriodButtons();
    const select = document.getElementById("hr-department-filter");
    if (select) {
      select.addEventListener("change", function () {
        hrSelectedDepartmentId = select.value;
        reload(selectedPeriod, "#hr-department-filter");
      });
    }
  }

  async function loadHrFacultyScheduleSummary() {
    const el = document.getElementById("hr-fs-summary");
    if (!el) return;
    try {
      const res = await Api.api("/schedules/faculty-view.php");
      const people = {};
      let classes = 0;
      (res.data.schedules || []).forEach(function (r) {
        if (!r.facultyId) return;
        people[r.facultyId] = true;
        classes += 1;
      });
      const n = Object.keys(people).length;
      el.textContent = n
        ? plural(n, "faculty member") + " with a schedule · " + plural(classes, "class", "classes") + " a week."
        : "No faculty have classes assigned yet this term.";
    } catch (err) {
      el.textContent = "Couldn't load faculty schedules.";
    }
  }

  /* ---------- Program Head ---------- */

  function renderProgramHead(d) {
    const pipeline = d.pipeline || {};
    const blocks = d.classBlocks || {};
    const schedules = d.schedules || {};
    const distribution = d.distribution || {};
    const suggestions = d.suggestions || [];
    const years = d.yearLevels || [];
    const unscheduled = blocks.withoutSchedulePreview || [];

    setHeader(
      joinParts([d.department && d.department.name, d.term && d.term.label]),
      "Enrollment progress",
      num(pipeline.enrolled) + " of " + plural(pipeline.students, "student") + " enrolled. Here is who is still waiting, and on what."
    );

    root.innerHTML =
      card({
        title: "Student pipeline",
        sub: Number(pipeline.rejected) > 0 ? plural(pipeline.rejected, "student") + " rejected at evaluation" : "",
        action: link(pipeline.hrefEvaluation || "evaluation.html", "Open evaluation", "db-btn"),
        body: stackedBar([
          { label: "To evaluate", value: pipeline.readyToEvaluate || 0, tone: "amber", note: "Waiting on you" },
          { label: "Ready to enroll", value: pipeline.readyToEnroll || 0, tone: "teal-mid", note: "Need a class block" },
          { label: "Enrolled", value: pipeline.enrolled || 0, tone: "teal", note: "Done" },
        ]),
      }) +
      card({
        title: "Suggested next steps",
        body: suggestions.length
          ? '<ul class="db-notes">' +
            suggestions
              .map(function (s) {
                const tone = s.tone === "ok" ? "is-ok" : s.tone === "info" ? "is-info" : "is-warn";
                return (
                  '<li class="' + tone + '"><span>' + escapeHtml(s.text) + "</span>" +
                  (s.href ? link(s.href, "Open") : "") +
                  "</li>"
                );
              })
              .join("") +
            "</ul>"
          : empty("No suggestions right now."),
      }) +
      card({
        title: "By year level",
        action: link("enrollment.html", "Review by year level"),
        body: years.length
          ? table(
              [
                { label: "Year", className: "is-nowrap", render: function (r) { return "<strong>" + escapeHtml(r.yearLevel) + "</strong>"; } },
                numberColumn("Students", "students"),
                numberColumn("Not evaluated", "notEvaluated"),
                numberColumn("Not enrolled", "notEnrolled"),
                numberColumn("Ready", "readyToEnroll"),
                numberColumn("Enrolled", "enrolled"),
                numberColumn("Blocks", "blocks"),
                numberColumn("Open seats", "seatsRemaining"),
                {
                  label: "New blocks",
                  className: "is-num",
                  render: function (r) {
                    const need = Number(r.suggestedNewBlocks) || 0;
                    return need > 0 ? '<span class="db-text-warn">' + num(need) + "</span>" : "0";
                  },
                },
              ],
              years
            )
          : empty("No year-level data for this department yet."),
      }) +
      '<div class="db-cols db-cols--3">' +
      card({
        title: "Class blocks",
        sub:
          plural(blocks.count || 0, "block") + ", " + plural(blocks.seatsRemaining || 0, "open seat") +
          ", soft cap " + num(blocks.capacitySoft || 40) + " each",
        body: lines(
          [
            ["With schedule", num(blocks.withSchedule)],
            ["Empty", num(blocks.empty)],
            ["Over capacity", num(blocks.overCapacity), Number(blocks.overCapacity) > 0 ? "db-text-warn" : ""],
            ["Without schedule", num(blocks.withoutSchedule), Number(blocks.withoutSchedule) > 0 ? "db-text-warn" : ""],
          ].concat(
            unscheduled.map(function (b) {
              return ["No timetable: " + b.name, b.yearLevel];
            })
          )
        ),
        foot: link(blocks.href || "enrollment.html", "Open enrollment"),
      }) +
      card({
        title: "Schedule distribution",
        sub: plural(pipeline.irregularReady || 0, "irregular student") + " waiting",
        body: lines([
          ["Assigned rows", num(distribution.assigned)],
          ["Distributed rows", num(distribution.distributed)],
          ["Confirmed meetings", num(schedules.confirmed)],
          ["Draft meetings", num(schedules.draft)],
          ["In conflict", num(schedules.conflict), Number(schedules.conflict) > 0 ? "db-text-danger" : ""],
          ["TBF meetings", num(schedules.tbf)],
        ]),
        foot: link(distribution.href || "enrollment.html", "Manage enrollment"),
      }) +
      "</div>";
  }

  /* ---------- loading ---------- */

  const RENDERERS = {
    Faculty: renderFaculty,
    Student: renderStudent,
    Dean: renderDean,
    HR: renderHr,
    ProgramHead: renderProgramHead,
  };

  function renderDashboard(user, dashboard) {
    currentRole = user.role;
    const render = RENDERERS[user.role];
    if (render) {
      render(dashboard, user);
      return;
    }
    setHeader(user.role, greeting(user.firstName), "Your ScheduleGuard workspace.");
    root.innerHTML =
      '<section class="db-card">' +
      empty(dashboard.message || "No dashboard widgets are configured for this role.") +
      "</section>";
  }

  function showError(message) {
    alertEl.textContent = message;
    alertEl.classList.toggle("show", !!message);
  }

  async function loadDashboard(period) {
    const thisRequest = ++requestId;
    const params = new URLSearchParams();
    const stored = Api.getStoredUser();
    const role = currentRole || (stored && stored.role);
    if (role === "Dean" || role === "HR" || !role) {
      params.set("period", period);
    }
    if (role === "HR" && hrSelectedDepartmentId) {
      params.set("departmentId", hrSelectedDepartmentId);
    }
    const qs = params.toString() ? "?" + params.toString() : "";
    const result = await Api.api("/dashboard/summary.php" + qs);
    // A newer period or department was picked while this one was loading.
    if (thisRequest !== requestId) return;

    if (!result || !result.data || !result.data.user) {
      throw new Error(
        (result && result.error) ||
          "Dashboard response was incomplete. Try signing in again, or run php database/install.php."
      );
    }
    const user = result.data.user;
    const dashboard = result.data.dashboard || {};
    Api.setSession(Object.assign({}, stored || {}, user), Api.getToken());

    selectedPeriod = (dashboard.period && dashboard.period.period) || period;
    if (user.role === "HR" && dashboard.hiring) {
      hrSelectedDepartmentId = dashboard.hiring.selectedDepartmentId || "";
    }
    renderDashboard(user, dashboard);
  }

  function handleError(err) {
    if (err.status === 401 || err.status === 403) {
      Api.clearSession();
      window.location.href = "index.html";
      return;
    }
    showError(err.message || "Unable to load dashboard.");
  }

  /** Reload after a filter change, then put keyboard focus back on the control used. */
  async function reload(period, focusSelector) {
    root.setAttribute("aria-busy", "true");
    showError("");
    try {
      await loadDashboard(period);
      const control = root.querySelector(focusSelector);
      if (control) control.focus({ preventScroll: true });
    } catch (err) {
      handleError(err);
    } finally {
      root.removeAttribute("aria-busy");
    }
  }

  async function boot() {
    if (!Api.getToken()) {
      window.location.href = "index.html";
      return;
    }
    // Students have one page that holds their dashboard and schedule.
    const signedIn = Api.getStoredUser();
    if (signedIn && signedIn.role === "Student") {
      window.location.replace("student-schedule.html");
      return;
    }
    try {
      await loadDashboard(selectedPeriod);
    } catch (err) {
      handleError(err);
    }
  }

  boot();
})();
