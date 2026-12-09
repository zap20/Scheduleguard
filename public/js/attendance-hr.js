(async function () {
  "use strict";

  const Att = window.ScheduleGuardAttendance;
  const Api = window.ScheduleGuardApi;
  const user = await Att.requireRole(["HR"]);
  if (!user) return;

  document.getElementById("user-label").textContent =
    user.firstName + " " + user.lastName;
  Att.bindLogout(document.getElementById("logout-btn"));

  const esc = Att.escapeHtml;
  const form = document.getElementById("filter-form");
  const alertEl = document.getElementById("attendance-alert");
  const noticeEl = document.getElementById("hr-notice");
  const cardsEl = document.getElementById("dept-cards");
  const titleEl = document.getElementById("records-title");

  const MIN_REASON = 5;
  const EXCUSABLE = ["Absent", "Late", "EarlyOut", "NotVisited"];
  const STATUS_TEXT = {
    Absent: "Absent",
    Late: "Late",
    EarlyOut: "Early out",
    NotVisited: "Not visited",
    Excused: "Excused",
    Present: "Present",
  };

  let departments = [];
  let records = [];
  let pending = [];
  let leaves = [];
  let activeDept = ""; // "" = All departments

  function showError(message) {
    noticeEl.classList.remove("show");
    alertEl.textContent = message;
    alertEl.classList.add("show");
  }

  function showNotice(message) {
    alertEl.classList.remove("show");
    noticeEl.textContent = message;
    noticeEl.classList.add("show");
    clearTimeout(showNotice.timer);
    showNotice.timer = setTimeout(function () {
      noticeEl.classList.remove("show");
    }, 5000);
  }

  function dateOf(value) {
    return String(value || "").slice(0, 10);
  }

  function prettyDate(ymd) {
    const d = new Date(ymd + "T00:00:00");
    if (Number.isNaN(d.getTime())) return ymd;
    return d.toLocaleDateString(undefined, { month: "short", day: "numeric", year: "numeric" });
  }

  // ----- Tabs -----
  const tabs = document.querySelectorAll("[data-tab]");
  const panes = document.querySelectorAll("[data-pane]");
  function showTab(name) {
    tabs.forEach(function (t) {
      t.classList.toggle("is-active", t.getAttribute("data-tab") === name);
    });
    panes.forEach(function (p) {
      p.hidden = p.getAttribute("data-pane") !== name;
    });
  }
  tabs.forEach(function (t) {
    t.addEventListener("click", function () {
      showTab(t.getAttribute("data-tab"));
    });
  });

  // ----- Records -----
  function statsFor(list) {
    const faculty = {};
    const s = { total: list.length, Present: 0, Late: 0, Absent: 0, faculty: 0 };
    list.forEach(function (r) {
      const status = r.onLeave ? "OnLeave" : r.status;
      if (s[status] !== undefined) s[status] += 1;
      faculty[r.faculty.uid] = true;
    });
    s.faculty = Object.keys(faculty).length;
    return s;
  }

  function recordsOf(deptId) {
    return deptId
      ? records.filter(function (r) { return r.department.uid === deptId; })
      : records;
  }

  function cardHtml(id, name, stats) {
    const on = id === activeDept;
    const rate = stats.total
      ? Math.round(((stats.Present + stats.Late) / stats.total) * 100) + "% attended"
      : "No records yet";
    return (
      '<button type="button" class="hrd-card' + (on ? " is-active" : "") +
      '" data-dept="' + esc(id) + '" aria-pressed="' + on + '">' +
      '<span class="hrd-card__name">' + esc(name) + "</span>" +
      '<span class="hrd-card__total"><strong>' + stats.total + "</strong> record" + (stats.total === 1 ? "" : "s") + "</span>" +
      '<span class="hrd-card__rate">' + rate + "</span>" +
      '<span class="hrd-card__stats">' +
      '<span class="hrd-pill hrd-pill--present">' + stats.Present + " present</span>" +
      '<span class="hrd-pill hrd-pill--late">' + stats.Late + " late</span>" +
      '<span class="hrd-pill hrd-pill--absent">' + stats.Absent + " absent</span>" +
      "</span>" +
      '<span class="hrd-card__faculty">' + stats.faculty + " faculty with records</span>" +
      "</button>"
    );
  }

  function recordActions(row) {
    const buttons = [];
    if (row.timeIn !== null && EXCUSABLE.indexOf(row.status) !== -1 && !row.onLeave) {
      buttons.push(
        '<button type="button" class="btn btn-secondary" data-edit="excuse" data-uid="' + esc(row.uid) + '">Excuse</button>'
      );
    }
    if (row.edit && row.edit.originalStatus && row.edit.originalStatus !== row.status) {
      buttons.push(
        '<button type="button" class="btn btn-secondary" data-edit="restore" data-uid="' + esc(row.uid) + '">Undo</button>'
      );
    }
    return buttons.join(" ");
  }

  function renderRecords() {
    cardsEl.innerHTML =
      cardHtml("", "All departments", statsFor(records)) +
      departments.map(function (d) {
        return cardHtml(d.uid, d.name, statsFor(recordsOf(d.uid)));
      }).join("");
    cardsEl.querySelectorAll("[data-dept]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        activeDept = btn.getAttribute("data-dept");
        renderRecords();
      });
    });
    const dept = departments.find(function (d) { return d.uid === activeDept; });
    titleEl.textContent = dept ? dept.name + " records" : "All departments";
    Att.renderRows(recordsOf(activeDept), { showFaculty: true, actions: recordActions });
    document.querySelectorAll("#attendance-body [data-edit]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        openEdit(btn.getAttribute("data-uid"), btn.getAttribute("data-edit"));
      });
    });
  }

  function queryString() {
    const params = new URLSearchParams();
    if (form.dateFrom.value) params.set("dateFrom", form.dateFrom.value);
    if (form.dateTo.value) params.set("dateTo", form.dateTo.value);
    const qs = params.toString();
    return qs ? "?" + qs : "";
  }

  async function loadRecords() {
    try {
      const result = await Api.api("/attendance/review.php" + queryString());
      records = result.data.records || [];
    } catch (err) {
      records = [];
      showError(err.message || "Unable to load attendance review.");
    }
    renderRecords();
  }

  form.addEventListener("submit", function (event) {
    event.preventDefault();
    loadRecords();
  });

  // ----- Excuse / undo -----
  const editModal = document.getElementById("edit-modal");
  const editForm = document.getElementById("edit-form");
  const editReason = document.getElementById("edit-reason");
  const editSave = document.getElementById("edit-save");
  const editHistory = document.getElementById("edit-history");
  let editing = null;

  function recordSummary(row) {
    return (
      row.faculty.fullName +
      " · " +
      (row.schedule.subjectCode || row.schedule.subjectName) +
      " · " +
      row.room.label +
      " · " +
      prettyDate(dateOf(row.timeIn || row.timestamp)) +
      " " +
      row.schedule.startTime +
      "–" +
      row.schedule.endTime
    );
  }

  async function openEdit(uid, action) {
    const row = records.find(function (r) { return r.uid === uid; });
    if (!row) return;
    editing = { uid: uid, action: action };
    const was = STATUS_TEXT[row.status] || row.status;
    document.getElementById("edit-title").textContent =
      action === "excuse" ? "Excuse attendance" : "Undo HR change";
    document.getElementById("edit-summary").textContent =
      recordSummary(row) +
      (action === "excuse"
        ? " — now " + was + ". It will become Excused and will not be counted."
        : " — now " + was + ". It will go back to " +
          (STATUS_TEXT[row.edit.originalStatus] || row.edit.originalStatus) + ".");
    editSave.textContent = action === "excuse" ? "Excuse" : "Undo change";
    editReason.value = "";
    editHistory.hidden = true;
    editHistory.innerHTML = "";
    editModal.hidden = false;
    editReason.focus();
    try {
      const res = await Api.api("/attendance/edit.php?uid=" + encodeURIComponent(uid));
      const history = res.data.history || [];
      if (history.length && editing && editing.uid === uid) {
        editHistory.innerHTML =
          "<li><strong>Earlier HR changes</strong></li>" +
          history.map(function (h) {
            return (
              "<li>" + esc(prettyDate(dateOf(h.at))) + " · " + esc(h.by || "HR") + ": " +
              esc(STATUS_TEXT[h.oldStatus] || h.oldStatus) + " → " + esc(STATUS_TEXT[h.newStatus] || h.newStatus) +
              (h.reason ? " (" + esc(h.reason) + ")" : "") + "</li>"
            );
          }).join("");
        editHistory.hidden = false;
      }
    } catch (err) {
      /* history is extra */
    }
  }

  function closeEdit() {
    editModal.hidden = true;
    editing = null;
  }
  document.getElementById("edit-cancel").addEventListener("click", closeEdit);

  editForm.addEventListener("submit", async function (event) {
    event.preventDefault();
    if (!editing) return;
    const reason = editReason.value.trim();
    if (reason.length < MIN_REASON) {
      showError("Write a reason of at least " + MIN_REASON + " characters.");
      return;
    }
    editSave.disabled = true;
    try {
      const res = await Api.api("/attendance/edit.php", {
        method: "POST",
        body: JSON.stringify({ uid: editing.uid, action: editing.action, reason: reason }),
      });
      closeEdit();
      showNotice(
        "Changed from " + (STATUS_TEXT[res.data.oldStatus] || res.data.oldStatus) +
        " to " + (STATUS_TEXT[res.data.newStatus] || res.data.newStatus) + "."
      );
      await Promise.all([loadRecords(), loadPending()]);
    } catch (err) {
      showError(err.message || "Unable to save the change.");
    } finally {
      editSave.disabled = false;
    }
  });

  // ----- Not visited review -----
  const reviewList = document.getElementById("review-list");
  const reviewEmpty = document.getElementById("review-empty");
  const reviewCount = document.getElementById("review-count");
  const reviewModal = document.getElementById("review-modal");
  const reviewNote = document.getElementById("review-note");
  const reviewSave = document.getElementById("review-save");
  let reviewing = null;

  function batchesOf(list) {
    const groups = [];
    const byKey = {};
    list.forEach(function (row) {
      const key = row.markMode === "Bulk" && row.markBatchId ? "b:" + row.markBatchId : "r:" + row.uid;
      if (!byKey[key]) {
        byKey[key] = { key: key, bulk: key.indexOf("b:") === 0, rows: [] };
        groups.push(byKey[key]);
      }
      byKey[key].rows.push(row);
    });
    return groups;
  }

  function renderPending() {
    reviewCount.textContent = String(pending.length);
    reviewCount.hidden = pending.length === 0;
    if (!pending.length) {
      reviewList.innerHTML = "";
      reviewEmpty.hidden = false;
      return;
    }
    reviewEmpty.hidden = true;
    reviewList.innerHTML = batchesOf(pending).map(function (group, i) {
      const first = group.rows[0];
      const reasons = Array.from(new Set(group.rows.map(function (r) { return r.remarks || ""; })));
      const title = group.bulk
        ? "Bulk · " + group.rows.length + " class" + (group.rows.length === 1 ? "" : "es") + " marked together"
        : "Single · marked from the weekly schedule";
      return (
        '<div class="hr-batch">' +
        '<div class="hr-batch__head"><div>' +
        '<div class="hr-batch__title">' + esc(title) + "</div>" +
        '<div class="hr-batch__reason">Checker ' + esc(first.checker.fullName) + " · " +
        esc(prettyDate(dateOf(first.timestamp))) +
        " · Reason: <strong>" + esc(reasons.filter(Boolean).join(" / ") || "—") + "</strong></div>" +
        "</div>" +
        '<div class="hr-batch__actions">' +
        '<button type="button" class="btn btn-approve" data-review="Approve" data-group="' + i + '">' +
        (group.rows.length > 1 ? "Approve all" : "Approve") + "</button>" +
        '<button type="button" class="btn btn-decline" data-review="Decline" data-group="' + i + '">' +
        (group.rows.length > 1 ? "Decline all" : "Decline") + "</button>" +
        "</div></div>" +
        '<div class="table-wrap"><table class="data-table"><thead><tr>' +
        "<th>Faculty</th><th>Subject</th><th>Room</th><th>Class time</th><th></th>" +
        "</tr></thead><tbody>" +
        group.rows.map(function (row) {
          return (
            "<tr>" +
            '<td><div class="cell-strong">' + esc(row.faculty.fullName) + '</div><div class="cell-muted">' +
            esc(row.department.name) + "</div></td>" +
            "<td>" + esc((row.schedule.subjectCode ? row.schedule.subjectCode + " — " : "") + row.schedule.subjectName) + "</td>" +
            "<td>" + esc(row.room.label) + "</td>" +
            "<td>" + esc(row.schedule.expectedLabel) + "</td>" +
            '<td class="att-actions">' +
            (group.rows.length > 1
              ? '<button type="button" class="btn btn-secondary" data-review="Approve" data-uid="' + esc(row.uid) + '">Approve</button> ' +
                '<button type="button" class="btn btn-secondary" data-review="Decline" data-uid="' + esc(row.uid) + '">Decline</button>'
              : "") +
            "</td></tr>"
          );
        }).join("") +
        "</tbody></table></div></div>"
      );
    }).join("");

    const groups = batchesOf(pending);
    reviewList.querySelectorAll("[data-review]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        const decision = btn.getAttribute("data-review");
        const uid = btn.getAttribute("data-uid");
        const rows = uid
          ? pending.filter(function (r) { return r.uid === uid; })
          : groups[Number(btn.getAttribute("data-group"))].rows;
        openReview(decision, rows);
      });
    });
  }

  function openReview(decision, rows) {
    reviewing = { decision: decision, rows: rows };
    const n = rows.length;
    document.getElementById("review-title").textContent =
      (decision === "Approve" ? "Approve" : "Decline") + " Not visited" + (n > 1 ? " (" + n + ")" : "");
    document.getElementById("review-summary").textContent =
      (n === 1 ? recordSummary(rows[0]) + ". " : n + " classes. ") +
      (decision === "Approve"
        ? "They stay Not visited and are not counted against the faculty."
        : "They become Absent and count against the faculty.");
    reviewSave.textContent = decision === "Approve" ? "Approve" : "Decline";
    reviewSave.className = "btn " + (decision === "Approve" ? "btn-approve" : "btn-decline");
    reviewNote.value = "";
    reviewModal.hidden = false;
    reviewNote.focus();
  }

  function closeReview() {
    reviewModal.hidden = true;
    reviewing = null;
  }
  document.getElementById("review-cancel").addEventListener("click", closeReview);

  document.getElementById("review-form").addEventListener("submit", async function (event) {
    event.preventDefault();
    if (!reviewing) return;
    reviewSave.disabled = true;
    try {
      const res = await Api.api("/attendance/hr-review.php", {
        method: "POST",
        body: JSON.stringify({
          uids: reviewing.rows.map(function (r) { return r.uid; }),
          decision: reviewing.decision,
          note: reviewNote.value.trim(),
        }),
      });
      const verb = reviewing.decision === "Approve" ? "Approved" : "Declined (now Absent)";
      closeReview();
      showNotice(verb + ": " + res.data.changed + " mark" + (res.data.changed === 1 ? "" : "s") + ".");
      await Promise.all([loadPending(), loadRecords()]);
    } catch (err) {
      showError(err.message || "Unable to save the review.");
    } finally {
      reviewSave.disabled = false;
    }
  });

  async function loadPending() {
    try {
      const res = await Api.api("/attendance/hr-review.php");
      pending = res.data.records || [];
    } catch (err) {
      pending = [];
      showError(err.message || "Unable to load Not visited marks.");
    }
    renderPending();
  }

  // ----- Leave -----
  const leaveForm = document.getElementById("leave-form");
  const leaveFaculty = document.getElementById("leave-faculty");
  const leaveFrom = document.getElementById("leave-from");
  const leaveTo = document.getElementById("leave-to");
  const leaveBody = document.getElementById("leave-body");
  const leaveEmpty = document.getElementById("leave-empty");

  leaveFrom.addEventListener("change", function () {
    if (!leaveTo.value || leaveTo.value < leaveFrom.value) leaveTo.value = leaveFrom.value;
  });

  function renderLeaves() {
    if (!leaves.length) {
      leaveBody.innerHTML = "";
      leaveEmpty.hidden = false;
      return;
    }
    leaveEmpty.hidden = true;
    leaveBody.innerHTML = leaves.map(function (l) {
      const dates = l.dateFrom === l.dateTo
        ? prettyDate(l.dateFrom)
        : prettyDate(l.dateFrom) + " – " + prettyDate(l.dateTo);
      return (
        "<tr>" +
        '<td><div class="cell-strong">' + esc(l.facultyName) + '</div><div class="cell-muted">' + esc(l.departmentName) + "</div></td>" +
        "<td>" + Att.statusBadge("OnLeave") + " " + esc(l.leaveLabel) + "</td>" +
        "<td>" + esc(dates) + "</td>" +
        "<td>" + esc(l.note || "—") + "</td>" +
        '<td><div>' + esc(l.createdBy) + '</div><div class="cell-muted">' + esc(prettyDate(dateOf(l.createdAt))) + "</div></td>" +
        '<td class="att-actions"><button type="button" class="btn btn-secondary" data-leave-delete="' + esc(l.uid) + '">Remove</button></td>' +
        "</tr>"
      );
    }).join("");
    leaveBody.querySelectorAll("[data-leave-delete]").forEach(function (btn) {
      btn.addEventListener("click", async function () {
        const leave = leaves.find(function (l) { return l.uid === btn.getAttribute("data-leave-delete"); });
        if (!leave) return;
        if (!window.confirm("Remove " + leave.leaveLabel + " for " + leave.facultyName + "? Absences on those days will count again.")) return;
        btn.disabled = true;
        try {
          await Api.api("/leave/index.php?uid=" + encodeURIComponent(leave.uid), { method: "DELETE" });
          showNotice("Leave removed.");
          await Promise.all([loadLeaves(), loadRecords()]);
        } catch (err) {
          btn.disabled = false;
          showError(err.message || "Unable to remove leave.");
        }
      });
    });
  }

  async function loadLeaves() {
    try {
      const res = await Api.api("/leave/index.php");
      leaves = res.data.leaves || [];
    } catch (err) {
      leaves = [];
      showError(err.message || "Unable to load leave.");
    }
    renderLeaves();
  }

  leaveForm.addEventListener("submit", async function (event) {
    event.preventDefault();
    const submit = leaveForm.querySelector('button[type="submit"]');
    submit.disabled = true;
    try {
      const res = await Api.api("/leave/index.php", {
        method: "POST",
        body: JSON.stringify({
          facultyId: leaveFaculty.value,
          leaveType: document.getElementById("leave-type").value,
          dateFrom: leaveFrom.value,
          dateTo: leaveTo.value,
          note: document.getElementById("leave-note").value.trim(),
        }),
      });
      const l = res.data.leave || {};
      showNotice("Added " + (l.leaveLabel || "leave") + " for " + (l.facultyName || "the faculty member") + ".");
      leaveForm.reset();
      await Promise.all([loadLeaves(), loadRecords()]);
    } catch (err) {
      showError(err.message || "Unable to add leave.");
    } finally {
      submit.disabled = false;
    }
  });

  async function loadFaculty() {
    try {
      const res = await Api.api("/faculty/index.php");
      const list = res.data.faculty || [];
      leaveFaculty.innerHTML =
        '<option value="">Choose faculty…</option>' +
        list.map(function (f) {
          return '<option value="' + esc(f.uid) + '">' + esc(f.lastName + ", " + f.firstName) + "</option>";
        }).join("");
    } catch (err) {
      showError(err.message || "Unable to load faculty.");
    }
  }

  document.addEventListener("keydown", function (event) {
    if (event.key !== "Escape") return;
    if (!editModal.hidden) closeEdit();
    if (!reviewModal.hidden) closeReview();
  });

  try {
    const res = await Api.api("/departments/index.php?active=1");
    departments = res.data.departments || [];
  } catch (err) {
    showError(err.message || "Unable to load departments.");
  }
  loadRecords();
  loadPending();
  loadLeaves();
  loadFaculty();
})();
