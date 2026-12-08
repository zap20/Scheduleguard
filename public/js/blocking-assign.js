// Class blocks side of blocking.html: pick a block card to see its subjects. With a
// student chosen (?studentId=…&action=block|subject, or the search box) the student can
// be added to the block, or (irregular students) given single subjects from it.
(async function () {
  "use strict";

  const params = new URLSearchParams(window.location.search);
  const studentId = params.get("studentId");
  const subjectMode = params.get("action") === "subject";

  const Att = window.ScheduleGuardAttendance;
  const Api = window.ScheduleGuardApi;
  const user = await Att.requireRole(
    studentId ? ["ProgramHead", "Faculty"] : ["ProgramHead", "Dean", "HR", "Faculty"]
  );
  if (!user) return;
  // Without a student, only the Program Head gets this view; others keep the holds list.
  if (!studentId && user.role !== "ProgramHead") return;

  // With a student, blocking.js stands down, so the header is filled in here.
  if (studentId) {
    document.getElementById("user-label").textContent = user.firstName + " " + user.lastName;
    Att.bindLogout(document.getElementById("logout-btn"));
  }

  // The Program Head's Blocking page is about scheduling into class blocks only.
  document.getElementById("holds-panel").hidden = true;
  document.getElementById("assign-view").hidden = false;

  const alertEl = document.getElementById("assign-alert");
  const successEl = document.getElementById("assign-success");
  const cardsEl = document.getElementById("assign-cards");
  const yearsEl = document.getElementById("assign-years");
  const selectedEl = document.getElementById("assign-selected");

  let student = null;
  let blocks = [];
  let yearFilter = "";
  let selectedId = "";
  let meetings = [];
  let taken = {};

  function escapeHtml(value) {
    return String(value == null ? "" : value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function message(el, text) {
    alertEl.classList.remove("show");
    successEl.classList.remove("show");
    if (!el) return;
    el.textContent = text;
    el.classList.add("show");
    el.scrollIntoView({ block: "nearest" });
  }

  function errorText(err, fallback) {
    const reason = err.payload && err.payload.blockReason ? " " + err.payload.blockReason : "";
    return (err.message || fallback) + reason;
  }

  async function loadStudent() {
    if (!studentId) return;
    const res = await Api.api("/students/enrollment-search.php?studentId=" + encodeURIComponent(studentId));
    student = res.data && res.data.students && res.data.students[0];
    if (!student) throw new Error("Student not found in your department.");

    // Subjects already on an irregular student's schedule this term.
    taken = {};
    if (!student.subjectReason) {
      const ctx = await Api.api("/students/custom-schedule.php?studentId=" + encodeURIComponent(studentId));
      ((ctx.data && ctx.data.currentSchedule) || []).forEach(function (row) {
        taken[String(row.subjectCode || "").toUpperCase()] = true;
      });
    }
  }

  function renderStudent() {
    if (!student) {
      document.getElementById("assign-title").textContent = "Class blocks";
      document.getElementById("assign-student").textContent = "No student selected";
      document.getElementById("assign-status").textContent =
        "Browse the blocks below, or search a student to add them.";
      document.getElementById("assign-back").hidden = true;
      return;
    }
    document.getElementById("assign-title").textContent = subjectMode ? "Add subject" : "Add block";
    document.getElementById("assign-student").textContent =
      student.fullName + " · " + (student.schoolId || "—") + " · " + student.yearLevel + " · " + student.studentType;
    document.getElementById("assign-status").innerHTML =
      '<span class="status-badge ' + (student.approved ? "status-present" : "status-late") + '">' +
      (student.approved ? "Approved" : "Not evaluated") + "</span>" +
      (student.cleared ? "" : ' <span class="status-badge status-wrong">On hold</span>') +
      (student.blockName ? " " + escapeHtml(student.blockName) : "") +
      (student.meetingCount ? " · " + student.meetingCount + " meeting(s)" : "");
  }

  function yearList() {
    const seen = {};
    blocks.forEach(function (b) {
      seen[b.yearLevel || "Other"] = true;
    });
    return Object.keys(seen).sort();
  }

  function renderCards() {
    // A whole block must match the student's year; single subjects may come from any year.
    const years = !student || subjectMode ? yearList() : [student.yearLevel];
    if (years.indexOf(yearFilter) === -1) {
      yearFilter = student && years.indexOf(student.yearLevel) !== -1 ? student.yearLevel : years[0] || "";
    }
    yearsEl.innerHTML =
      years.length > 1
        ? years
            .map(function (y) {
              return '<button type="button" class="module-tab' + (y === yearFilter ? " is-active" : "") +
                '" data-year-tab="' + escapeHtml(y) + '">' + escapeHtml(y) + "</button>";
            })
            .join("")
        : "";
    const list = blocks
      .filter(function (b) {
        return (b.yearLevel || "Other") === yearFilter;
      })
      .sort(function (a, b) {
        return String(a.name).localeCompare(String(b.name), undefined, { numeric: true });
      });
    cardsEl.innerHTML = list
      .map(function (b) {
        const on = b.uid === selectedId;
        return (
          '<button type="button" class="schedule-pick-card' + (on ? " is-selected" : "") +
          '" aria-pressed="' + on + '" data-block="' + escapeHtml(b.uid) + '">' +
          '<span class="schedule-pick-card__eyebrow">' + escapeHtml(b.yearLevel) + " · " + escapeHtml(b.status) + "</span>" +
          '<span class="schedule-pick-card__title">' + escapeHtml(b.name) + "</span>" +
          '<span class="schedule-pick-card__stat">' + escapeHtml(b.memberCount) + " student(s) · " +
          escapeHtml(b.studentType) + "</span>" +
          '<span class="schedule-pick-card__cta">' + (on ? "Selected" : "View subjects →") + "</span></button>"
        );
      })
      .join("");
    document.getElementById("assign-empty").hidden = list.length > 0;
  }

  function subjectsOfSelected() {
    const byCode = {};
    meetings.forEach(function (m) {
      const code = String(m.subjectCode || "");
      if (!byCode[code]) byCode[code] = { code: code, name: m.subjectName || "", rows: [] };
      byCode[code].rows.push(m);
    });
    return Object.keys(byCode)
      .sort(function (a, b) {
        return a.localeCompare(b, undefined, { numeric: true });
      })
      .map(function (code) {
        return byCode[code];
      });
  }

  function renderSelected() {
    const block = blocks.find(function (b) {
      return b.uid === selectedId;
    });
    selectedEl.hidden = !block;
    if (!block) return;
    const subjects = subjectsOfSelected();
    let blockReason = student ? student.blockReason : "no student";
    const subjectReason = student ? student.subjectReason : "no student";
    if (student && !blockReason && block.yearLevel && block.yearLevel !== student.yearLevel) {
      blockReason = "This block is for " + block.yearLevel + " students";
    }
    document.getElementById("assign-block-name").textContent = block.name;
    document.getElementById("assign-block-sub").textContent =
      subjects.length + " subject(s) · " + meetings.length + " meeting(s)";
    const addBlock = document.getElementById("assign-add-block");
    addBlock.disabled = !!blockReason;
    addBlock.hidden = !student;
    const notes = [];
    if (!student) notes.push("Search a student above to add this block or one of its subjects.");
    if (student && blockReason) notes.push("Whole block: " + blockReason + ".");
    if (student && subjectReason) notes.push("Single subjects: " + subjectReason + ".");
    document.getElementById("assign-note").textContent = notes.join(" ");
    document.getElementById("assign-subjects").innerHTML = subjects
      .map(function (s) {
        const times = s.rows
          .map(function (r) {
            return escapeHtml(String(r.day || "").slice(0, 3) + " " + String(r.startTime || "").slice(0, 5) +
              "–" + String(r.endTime || "").slice(0, 5)) + " · " + escapeHtml(r.roomLabel || "No room");
          })
          .join("<br>");
        const teachers = s.rows
          .map(function (r) {
            return r.facultyName || r.instructor || "TBF";
          })
          .filter(function (name, i, all) {
            return all.indexOf(name) === i;
          })
          .join(", ");
        const has = taken[s.code.toUpperCase()];
        return (
          "<tr><td><strong>" + escapeHtml(s.code) + "</strong></td><td>" + escapeHtml(s.name) + "</td><td>" +
          times + "</td><td>" + escapeHtml(teachers) + "</td><td>" +
          '<button type="button" class="btn btn-secondary btn-small" style="width:auto" data-subject="' +
          escapeHtml(s.code) + '"' + (subjectReason || has ? " disabled" : "") + ">" +
          (has ? "Added" : "Add subject") + "</button></td></tr>"
        );
      })
      .join("");
    document.getElementById("assign-no-subjects").hidden = subjects.length > 0;
    renderGrid();
  }

  // The selected block's meetings on the shared Mon–Sat timetable.
  function renderGrid() {
    const gridEl = document.getElementById("assign-grid");
    if (!meetings.length || typeof window.renderScheduleGrid !== "function") {
      gridEl.innerHTML = meetings.length ? "" : '<p class="empty-state">No meetings scheduled for this block yet.</p>';
      return;
    }
    gridEl.innerHTML = window.renderScheduleGrid(
      meetings.map(function (m) {
        const parts = [m.subjectCode, m.facultyName || m.instructor || "TBF"];
        const room = String(m.roomLabel || m.roomName || "").trim();
        if (room) parts.push(room);
        return { day: m.day, startTime: m.startTime, endTime: m.endTime, label: parts.join(" · ") };
      })
    );
  }

  // ---- Enrolled students of the selected block, with Remove ----
  const rosterEl = document.getElementById("assign-roster");
  const rosterBody = document.getElementById("assign-roster-body");
  const rosterAlert = document.getElementById("assign-roster-alert");
  const rosterSuccess = document.getElementById("assign-roster-success");
  const removeModal = document.getElementById("roster-remove-modal");
  const removeConfirm = document.getElementById("roster-remove-confirm");
  let pendingRemove = null;

  function rosterMessage(el, text) {
    rosterAlert.classList.remove("show");
    rosterSuccess.classList.remove("show");
    if (!el) return;
    el.textContent = text;
    el.classList.add("show");
  }

  function renderRoster(rows, blockName) {
    rosterEl.hidden = false;
    document.getElementById("assign-roster-title").textContent = "Enrolled students · " + blockName;
    const irregular = rows.filter(function (r) {
      return /^irregular$/i.test(String(r.studentType || ""));
    }).length;
    document.getElementById("assign-roster-sub").textContent =
      rows.length + " student(s)" + (irregular ? " · " + irregular + " irregular" : "");
    rows = rows.slice().sort(function (a, b) {
      return String(a.studentName || "").localeCompare(String(b.studentName || ""));
    });
    rosterBody.innerHTML = rows
      .map(function (r) {
        return (
          '<tr><td class="cell-strong">' + escapeHtml(r.studentName) + "</td><td>" +
          escapeHtml(r.schoolId || "—") + "</td><td>" + escapeHtml(r.yearLevel || "—") + "</td><td>" +
          escapeHtml(/^irregular$/i.test(String(r.studentType || "")) ? "Irregular" : "Regular") + "</td><td>" +
          escapeHtml(r.assignedByName || "—") + '</td><td class="row-actions">' +
          '<button type="button" class="btn btn-secondary btn-small" style="width:auto" data-remove-student="' +
          escapeHtml(r.studentId) + '" data-student-name="' + escapeHtml(r.studentName) + '">Remove</button></td></tr>'
        );
      })
      .join("");
    document.getElementById("assign-roster-wrap").hidden = rows.length === 0;
    document.getElementById("assign-roster-empty").hidden = rows.length > 0;
  }

  async function loadRoster(id) {
    const block = blocks.find(function (b) {
      return b.uid === id;
    });
    const name = block ? block.name : "Block";
    rosterEl.hidden = false;
    rosterBody.innerHTML = "";
    document.getElementById("assign-roster-sub").textContent = "Loading students…";
    try {
      const res = await Api.api("/class-blocks/members.php?classBlockId=" + encodeURIComponent(id));
      if (selectedId !== id) return;
      renderRoster((res.data && (res.data.roster || res.data.members)) || [], name);
    } catch (err) {
      document.getElementById("assign-roster-sub").textContent = "";
      rosterMessage(rosterAlert, errorText(err, "Unable to load the block's students."));
    }
  }

  function closeRemove() {
    pendingRemove = null;
    removeModal.hidden = true;
    removeConfirm.disabled = false;
    removeConfirm.textContent = "Remove";
  }

  rosterBody.addEventListener("click", function (e) {
    const btn = e.target.closest("[data-remove-student]");
    if (!btn) return;
    const block = blocks.find(function (b) {
      return b.uid === selectedId;
    });
    pendingRemove = {
      studentId: btn.getAttribute("data-remove-student"),
      studentName: btn.getAttribute("data-student-name") || "this student",
      blockId: selectedId,
      blockName: block ? block.name : "this block",
    };
    document.getElementById("roster-remove-summary").textContent =
      "Remove " + pendingRemove.studentName + " from " + pendingRemove.blockName + "?";
    removeModal.hidden = false;
    document.getElementById("roster-remove-cancel").focus();
  });

  document.getElementById("roster-remove-cancel").addEventListener("click", closeRemove);
  removeModal.addEventListener("click", function (e) {
    if (e.target === removeModal) closeRemove();
  });
  document.addEventListener("keydown", function (e) {
    if (e.key === "Escape" && !removeModal.hidden) closeRemove();
  });

  removeConfirm.addEventListener("click", async function () {
    if (!pendingRemove) return;
    const job = pendingRemove;
    removeConfirm.disabled = true;
    removeConfirm.textContent = "Removing…";
    try {
      await Api.api("/class-blocks/remove-student.php", {
        method: "POST",
        body: JSON.stringify({ classBlockId: job.blockId, studentId: job.studentId }),
      });
      closeRemove();
      const res = await Api.api("/class-blocks/list.php");
      blocks = (res.data && res.data.blocks) || [];
      renderCards();
      await loadRoster(job.blockId);
      rosterMessage(rosterSuccess, job.studentName + " was removed from " + job.blockName + ".");
    } catch (err) {
      closeRemove();
      rosterMessage(rosterAlert, errorText(err, "Unable to remove the student."));
    }
  });

  async function selectBlock(id) {
    selectedId = id;
    meetings = [];
    renderCards();
    message(null);
    rosterMessage(null);
    loadRoster(id);
    try {
      const res = await Api.api("/class-blocks/schedules.php?classBlockId=" + encodeURIComponent(id));
      if (selectedId !== id) return;
      meetings = (res.data && res.data.schedules) || [];
      renderSelected();
      // With a student chosen, the timetable is what matters; otherwise the class list.
      (student ? selectedEl : rosterEl).scrollIntoView({ block: "start", behavior: "smooth" });
    } catch (err) {
      message(alertEl, errorText(err, "Unable to load the block's subjects."));
    }
  }

  async function refresh(done) {
    await loadStudent();
    const res = await Api.api("/class-blocks/list.php");
    blocks = (res.data && res.data.blocks) || [];
    renderStudent();
    renderCards();
    renderSelected();
    if (done) message(successEl, done);
  }

  yearsEl.addEventListener("click", function (e) {
    const tab = e.target.closest("[data-year-tab]");
    if (!tab) return;
    yearFilter = tab.getAttribute("data-year-tab");
    selectedId = "";
    rosterEl.hidden = true;
    renderCards();
    renderSelected();
  });

  cardsEl.addEventListener("click", function (e) {
    const card = e.target.closest("[data-block]");
    if (card) selectBlock(card.getAttribute("data-block"));
  });

  document.getElementById("assign-add-block").addEventListener("click", async function () {
    const button = this;
    const name = document.getElementById("assign-block-name").textContent;
    if (!window.confirm("Add " + student.fullName + " to " + name + "?")) return;
    button.disabled = true;
    try {
      await Api.api("/class-blocks/assign-student.php", {
        method: "POST",
        body: JSON.stringify({ classBlockId: selectedId, studentId: studentId }),
      });
      await refresh(student.fullName + " was added to " + name + ".");
    } catch (err) {
      button.disabled = false;
      message(alertEl, errorText(err, "Add to block failed."));
    }
  });

  document.getElementById("assign-subjects").addEventListener("click", async function (e) {
    const button = e.target.closest("[data-subject]");
    if (!button) return;
    const code = button.getAttribute("data-subject");
    const ids = meetings
      .filter(function (m) {
        return String(m.subjectCode || "") === code;
      })
      .map(function (m) {
        return m.uid;
      });
    button.disabled = true;
    try {
      await Api.api("/students/custom-schedule.php", {
        method: "POST",
        body: JSON.stringify({ studentId: studentId, action: "add", scheduleIds: ids }),
      });
      await refresh(code + " was added to " + student.fullName + "'s schedule.");
    } catch (err) {
      button.disabled = false;
      message(alertEl, errorText(err, "Add subject failed."));
    }
  });

  // Student search: choosing a result reopens this page for that student.
  const findInput = document.getElementById("assign-find");
  const findResults = document.getElementById("assign-find-results");
  let findTimer = null;
  let findRequest = 0;

  const FIND_SHOWN = 8;

  // Highlight the typed text inside a name.
  function markMatch(text, q) {
    const i = String(text).toLowerCase().indexOf(q.toLowerCase());
    if (i === -1) return escapeHtml(text);
    return escapeHtml(text.slice(0, i)) + "<mark>" + escapeHtml(text.slice(i, i + q.length)) + "</mark>" +
      escapeHtml(text.slice(i + q.length));
  }

  // Names that start with the query (first or last name) or match the ID come first.
  function findRank(st, q) {
    const ql = q.toLowerCase();
    const id = String(st.schoolId || "").toLowerCase();
    if (id === ql) return 0;
    const words = String(st.fullName || "").toLowerCase().split(/\s+/);
    if (words.some(function (w) { return w.indexOf(ql) === 0; }) || id.indexOf(ql) === 0) return 1;
    return 2;
  }

  function findStatusHtml(st) {
    if (!st.cleared) return '<span class="assign-result__chip is-hold">On hold</span>';
    if (!st.approved) return '<span class="assign-result__chip is-pending">Not evaluated</span>';
    if (st.blockName) return '<span class="assign-result__chip is-block">' + escapeHtml(st.blockName) + "</span>";
    return '<span class="assign-result__chip">No block yet</span>';
  }

  function renderFindResults(q, rows, more) {
    if (!rows.length) {
      findResults.innerHTML = '<p class="assign-find-note">No student matches “' + escapeHtml(q) + "”.</p>";
      return;
    }
    const sorted = rows
      .map(function (st, i) { return { st: st, rank: findRank(st, q), i: i }; })
      .sort(function (a, b) { return a.rank - b.rank || a.i - b.i; })
      .map(function (x) { return x.st; });
    const shown = sorted.slice(0, FIND_SHOWN);
    const total = rows.length + (more ? "+" : "");
    findResults.innerHTML =
      '<ul class="assign-result-list" role="list">' +
      shown
        .map(function (st) {
          const irregular = String(st.studentType).toLowerCase() === "irregular";
          return (
            '<li><a class="assign-result" href="blocking.html?studentId=' + encodeURIComponent(st.uid) +
            "&action=" + (irregular ? "subject" : "block") + '">' +
            '<span class="assign-result__main"><span class="assign-result__name">' + markMatch(st.fullName, q) +
            '</span><span class="assign-result__meta">' + markMatch(st.schoolId || "—", q) + " · " +
            escapeHtml(st.yearLevel || "—") + " · " + (irregular ? "Irregular" : "Regular") + "</span></span>" +
            findStatusHtml(st) +
            (st.cleared && !st.approved
              ? ""
              : '<span class="assign-result__go">' + (irregular ? "Add subject" : "Add block") +
                ' <span aria-hidden="true">&rarr;</span></span>') +
            "</a>" +
            // Cleared but not evaluated: offer the evaluation first.
            (st.cleared && !st.approved
              ? '<a class="btn btn-small assign-result__eval" href="evaluation.html?studentId=' +
                encodeURIComponent(st.uid) + '" aria-label="Evaluate ' + escapeHtml(st.fullName) + '">Evaluate</a>'
              : "") +
            "</li>"
          );
        })
        .join("") +
      "</ul>" +
      (sorted.length > shown.length || more
        ? '<p class="assign-find-note">Showing ' + shown.length + " of " + total +
          " matches. Keep typing a fuller name or the student number to narrow it.</p>"
        : "");
  }

  // Enter opens the top match; Escape clears the search.
  findInput.addEventListener("keydown", function (e) {
    if (e.key === "Enter") {
      const first = findResults.querySelector(".assign-result");
      if (first) {
        e.preventDefault();
        window.location.href = first.getAttribute("href");
      }
    } else if (e.key === "Escape") {
      findInput.value = "";
      findResults.innerHTML = "";
    }
  });

  findInput.addEventListener("input", function () {
    clearTimeout(findTimer);
    findTimer = setTimeout(async function () {
      const q = findInput.value.trim();
      const mine = ++findRequest;
      if (q.length < 2) {
        findResults.innerHTML = "";
        return;
      }
      try {
        const res = await Api.api("/students/enrollment-search.php?q=" + encodeURIComponent(q));
        if (mine !== findRequest) return;
        renderFindResults(q, (res.data && res.data.students) || [], !!(res.data && res.data.more));
      } catch (err) {
        message(alertEl, errorText(err, "Search failed."));
      }
    }, 250);
  });

  try {
    await refresh();
  } catch (err) {
    message(alertEl, errorText(err, "Unable to load the student."));
  }
})();
