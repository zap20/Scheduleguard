(function (window) {
  "use strict";

  const STATUS_CLASS = {
    Present: "status-present",
    Late: "status-late",
    WrongRoom: "status-wrong",
    NoSchedule: "status-none",
    Absent: "status-absent",
    EarlyOut: "status-earlyout",
    MissingOut: "status-missing",
    NotVisited: "status-notvisited",
    Excused: "status-excused",
    OnLeave: "status-onleave",
  };

  const STATUS_LABEL = {
    Present: "Present",
    Late: "Late",
    Absent: "Absent",
    WrongRoom: "Wrong room (warning)",
    NoSchedule: "No schedule (warning)",
    EarlyOut: "Early out",
    MissingOut: "Missing time out",
    NotVisited: "Not visited",
    Excused: "Excused",
    OnLeave: "On leave",
  };

  // Same colors as the badges; shown above every attendance table.
  const LEGEND = [
    ["Present", "On time (time in), or time out within 15 min of class end"],
    ["Late", "Timed in after the 20-min grace"],
    ["Absent", "Did not come to class"],
    ["EarlyOut", "Timed out more than 15 min before class end"],
    ["MissingOut", "Timed in, but no time out after class (warning)"],
    ["NotVisited", "Checker did not visit this class (HR reviews it)"],
    ["Excused", "HR excused it for a valid reason (not counted)"],
    ["OnLeave", "Faculty member was on leave (not counted)"],
  ];

  function legendHtml() {
    return (
      '<div class="att-legend" role="note" aria-label="Status colors">' +
      LEGEND.map(function (item) {
        return (
          '<span class="att-legend__item" title="' +
          escapeHtml(item[1]) +
          '">' +
          statusBadge(item[0]) +
          '<span class="att-legend__text">' +
          escapeHtml(item[1]) +
          "</span></span>"
        );
      }).join("") +
      "</div>"
    );
  }

  function ensureLegend(tbody) {
    const table = tbody.closest("table");
    if (!table) return;
    const host = table.parentElement && table.parentElement.classList.contains("table-wrap")
      ? table.parentElement
      : table;
    if (host.previousElementSibling && host.previousElementSibling.classList.contains("att-legend")) {
      return;
    }
    host.insertAdjacentHTML("beforebegin", legendHtml());
  }

  function clockOf(value) {
    if (!value) return "";
    const d = new Date(String(value).replace(" ", "T"));
    if (Number.isNaN(d.getTime())) return String(value);
    return d.toLocaleTimeString(undefined, { hour: "numeric", minute: "2-digit" });
  }

  /** Time in / time out cell for a paired row. */
  function formatScans(row) {
    const inAt = row.timeIn !== undefined ? row.timeIn : row.timestamp;
    const outAt = row.timeOut || null;
    const day = formatTimestamp(inAt || outAt).replace(/,?\s*\d{1,2}:\d{2}.*$/, "");
    const lines = [];
    lines.push('<div class="cell-muted">' + escapeHtml(day) + "</div>");
    // Absent / Not visited are marks, not arrivals: no time in to show.
    const was = row.edit && row.edit.originalStatus;
    const noShow =
      row.status === "Absent" ||
      row.status === "NotVisited" ||
      (row.status === "Excused" && (was === "Absent" || was === "NotVisited"));
    lines.push(
      '<div><span class="scan-tag">In</span> ' +
        (inAt && !noShow ? escapeHtml(clockOf(inAt)) : "—") +
        "</div>"
    );
    lines.push(
      '<div><span class="scan-tag">Out</span> ' + (outAt ? escapeHtml(clockOf(outAt)) : "—") + "</div>"
    );
    return lines.join("");
  }

  /** Arrival badge, plus early-out / missing-time-out badges. */
  function statusCell(row) {
    let html = "";
    if (row.timeIn !== null) {
      html = row.onLeave
        ? statusBadge("OnLeave") + ' <span class="cell-muted">' + escapeHtml(row.onLeaveLabel || "") + "</span>"
        : statusBadge(row.status);
    }
    if (row.outStatus === "EarlyOut") html += " " + statusBadge("EarlyOut");
    if (row.missingTimeOut) html += " " + statusBadge("MissingOut");
    if (row.timeIn === null) html += ' <span class="cell-muted">time out only</span>';
    if (row.remarks) {
      html +=
        '<div class="cell-muted att-remarks">Reason: ' + escapeHtml(row.remarks) + "</div>";
    }
    if (row.markMode) {
      html +=
        ' <span class="scan-tag" title="' +
        (row.markMode === "Bulk"
          ? "Marked together with other missed classes"
          : "Marked on its own from the weekly schedule") +
        '">' +
        escapeHtml(row.markMode) +
        "</span>";
    }
    if (row.review) {
      const r = row.review;
      const label =
        r.status === "Pending"
          ? "Waiting for HR review"
          : r.status === "Approved"
            ? "Approved by " + (r.by || "HR")
            : "Declined by " + (r.by || "HR") + " · was Not visited";
      html +=
        '<div class="att-review att-review--' +
        escapeHtml(r.status.toLowerCase()) +
        '">' +
        escapeHtml(label) +
        (r.note ? ": " + escapeHtml(r.note) : "") +
        "</div>";
    }
    if (row.edit && row.status === "Excused") {
      html +=
        '<div class="cell-muted att-remarks">Excused by ' +
        escapeHtml(row.edit.by || "HR") +
        (row.edit.originalStatus ? " · was " + escapeHtml(STATUS_LABEL[row.edit.originalStatus] || row.edit.originalStatus) : "") +
        (row.edit.reason ? ": " + escapeHtml(row.edit.reason) : "") +
        "</div>";
    }
    if (row.autoAbsent) {
      html +=
        ' <span class="scan-tag" title="Marked absent by the system: no scan for this class, but the faculty member was scanned in a later class that day.">Auto</span>';
    }
    return html;
  }

  /**
   * Refresh the signed-in user from the server (role/status are never trusted
   * from localStorage alone), then enforce client-side role gating.
   * Returns a Promise resolving to the user object, or null after redirect.
   */
  async function requireRole(allowedRoles) {
    const Api = window.ScheduleGuardApi;
    if (!Api.getToken()) {
      window.location.href = "index.html";
      return null;
    }

    try {
      const result = await Api.api("/auth/me.php", { method: "GET" });
      if (!result || !result.data || !result.data.user) {
        throw new Error((result && result.error) || "Session response was incomplete.");
      }
      const user = result.data.user;
      Api.setSession(user, Api.getToken());

      if (!allowedRoles.includes(user.role)) {
        window.location.href = "app.html";
        return null;
      }
      if (user.status && user.status !== "Active") {
        Api.clearSession();
        window.location.href = "index.html";
        return null;
      }
      return user;
    } catch (err) {
      Api.clearSession();
      window.location.href = "index.html";
      return null;
    }
  }

  function formatTimestamp(value) {
    if (!value) return "—";
    const d = new Date(value.replace(" ", "T"));
    if (Number.isNaN(d.getTime())) return value;
    return d.toLocaleString(undefined, {
      year: "numeric",
      month: "short",
      day: "numeric",
      hour: "2-digit",
      minute: "2-digit",
    });
  }

  function statusBadge(status) {
    const cls = STATUS_CLASS[status] || "status-none";
    const label = STATUS_LABEL[status] || status;
    return '<span class="status-badge ' + cls + '">' + escapeHtml(label) + "</span>";
  }

  function formatCounted(counted) {
    if (!counted) return "—";
    const late = Number(counted.lateMinutes) || 0;
    const absent = Number(counted.absentMinutes) || 0;
    const early = Number(counted.earlyOutMinutes) || 0;
    if (late <= 0 && absent <= 0 && early <= 0) return "0";
    const parts = [];
    if (absent > 0) parts.push(absent + "m abs");
    if (late > 0) parts.push(late + "m late");
    if (early > 0) parts.push(early + "m early out");
    return parts.join(" · ");
  }

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function renderRows(records, options) {
    const showFaculty = options && options.showFaculty;
    const actions = options && options.actions;
    const tbody = document.getElementById("attendance-body");
    const empty = document.getElementById("attendance-empty");
    const countEl = document.getElementById("result-count");

    if (!tbody) return;
    ensureLegend(tbody);

    if (countEl) {
      countEl.textContent = String(records.length);
    }

    if (!records.length) {
      tbody.innerHTML = "";
      if (empty) empty.hidden = false;
      return;
    }

    if (empty) empty.hidden = true;

    tbody.innerHTML = records
      .map(function (row) {
        const facultyCell = showFaculty
          ? "<td><div class=\"cell-strong\">" +
            escapeHtml(row.faculty.fullName) +
            "</div><div class=\"cell-muted\">" +
            escapeHtml(row.faculty.email) +
            "</div></td>"
          : "";

        return (
          "<tr>" +
          facultyCell +
          "<td><div class=\"cell-strong\">" +
          escapeHtml(row.schedule.subjectName) +
          "</div><div class=\"cell-muted\">" +
          escapeHtml(row.department.name) +
          "</div></td>" +
          "<td>" +
          escapeHtml(row.room.label) +
          "</td>" +
          "<td>" +
          escapeHtml(row.schedule.expectedLabel) +
          "</td>" +
          "<td>" +
          formatScans(row) +
          "</td>" +
          "<td>" +
          statusCell(row) +
          (row.isOffline ? '<span class="offline-tag">offline</span>' : "") +
          "</td>" +
          "<td>" +
          formatCounted(row.counted) +
          "</td>" +
          "<td>" +
          escapeHtml(row.checker.fullName) +
          (row.outChecker && row.outChecker.uid !== row.checker.uid
            ? '<div class="cell-muted">Out: ' + escapeHtml(row.outChecker.fullName) + "</div>"
            : "") +
          "</td>" +
          (actions ? '<td class="att-actions">' + actions(row) + "</td>" : "") +
          "</tr>"
        );
      })
      .join("");
  }

  async function loadDepartments(selectEl) {
    if (!selectEl) return;
    const result = await window.ScheduleGuardApi.api("/departments/index.php");
    const departments = result.data.departments || [];
    departments.forEach(function (dept) {
      const opt = document.createElement("option");
      opt.value = dept.uid;
      opt.textContent = dept.name;
      selectEl.appendChild(opt);
    });
  }

  function bindLogout(button) {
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

  window.ScheduleGuardAttendance = {
    requireRole,
    renderRows,
    loadDepartments,
    bindLogout,
    formatTimestamp,
    statusBadge,
    statusCell,
    formatScans,
    formatCounted,
    escapeHtml,
    legendHtml,
  };
})(window);
