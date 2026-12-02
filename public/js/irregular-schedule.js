(async function () {
  "use strict";

  const Att = window.ScheduleGuardAttendance;
  const Api = window.ScheduleGuardApi;

  const user = await Att.requireRole(["ProgramHead", "Faculty"]);
  if (!user) return;

  if (user.role === "Faculty") {
    try {
      const me = await Api.api("/auth/me.php");
      const ev = (me.data.user && me.data.user.evaluator) || {};
      if (!ev.evaluatorCanAssignIrregular) {
        window.location.href = "app.html";
        return;
      }
    } catch (err) {
      window.location.href = "app.html";
      return;
    }
  }

  document.getElementById("user-label").textContent =
    user.firstName + " " + user.lastName;
  Att.bindLogout(document.getElementById("logout-btn"));

  const alertEl = document.getElementById("irr-alert");
  const successEl = document.getElementById("irr-success");
  const termChip = document.getElementById("term-chip");
  const studentIdInput = document.getElementById("studentId");
  const studentSearch = document.getElementById("student-search");
  const studentSearchResults = document.getElementById("student-search-results");
  const currentPanel = document.getElementById("current-schedule-panel");
  const currentGrid = document.getElementById("current-schedule-grid");
  const currentBody = document.getElementById("current-schedule-body");
  const currentEmpty = document.getElementById("current-schedule-empty");
  const builderPanel = document.getElementById("builder-panel");
  const regularBlocksList = document.getElementById("regular-blocks-list");
  const regularBlocksEmpty = document.getElementById("regular-blocks-empty");
  const manualList = document.getElementById("manual-list");
  const manualEmpty = document.getElementById("manual-empty");
  const parseOptions = document.getElementById("parse-options");

  let tab = "block";
  let selectedStudentId = "";
  let availableStudentsCache = [];
  let studentSearchActiveIndex = -1;
  let offeringsCache = [];
  let regularBlocksCache = [];
  let currentScheduleRows = [];
  let parseLookup = null;

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function showError(message) {
    successEl.classList.remove("show");
    alertEl.textContent = message;
    alertEl.classList.add("show");
  }

  function showSuccess(message) {
    alertEl.classList.remove("show");
    successEl.textContent = message;
    successEl.classList.add("show");
  }

  function hideMessages() {
    alertEl.classList.remove("show");
    successEl.classList.remove("show");
  }

  function studentSearchHaystack(student) {
    return [
      student.fullName,
      student.firstName,
      student.lastName,
      student.schoolId,
      student.email,
      student.yearLevel,
    ]
      .join(" ")
      .toLowerCase();
  }

  function studentHasSchedule(student) {
    return !!(student && (student.hasSchedule || Number(student.meetingCount) > 0));
  }

  function studentOptionLabel(student) {
    const base =
      (student.fullName || "").trim() +
      " · " +
      (student.schoolId || student.email || "");
    return studentHasSchedule(student) ? base + " · Has schedule" : base;
  }

  function findStudentById(uid) {
    return availableStudentsCache.find(function (s) {
      return String(s.uid) === String(uid);
    });
  }

  function selectAvailableStudent(student, loadContext) {
    if (!student) return;
    studentIdInput.value = student.uid;
    studentSearch.value = studentOptionLabel(student);
    studentSearchActiveIndex = -1;
    studentSearchResults.hidden = true;
    if (loadContext !== false) {
      loadStudentContext(student.uid).catch(function (err) {
        showError(err.message || "Unable to load student.");
      });
    }
  }

  function filteredAvailableStudents() {
    const q = studentSearch.value.trim().toLowerCase();
    const selected = findStudentById(studentIdInput.value);
    if (selected && studentSearch.value.trim() === studentOptionLabel(selected)) {
      return availableStudentsCache.slice(0, 40);
    }
    if (!q) {
      return availableStudentsCache.slice(0, 40);
    }
    return availableStudentsCache
      .filter(function (s) {
        return studentSearchHaystack(s).indexOf(q) !== -1;
      })
      .slice(0, 40);
  }

  function renderStudentSearchResults() {
    const matches = filteredAvailableStudents();
    studentSearchActiveIndex = -1;
    if (!availableStudentsCache.length) {
      studentSearchResults.innerHTML =
        '<li class="student-search-empty">No approved irregular students yet.</li>';
      studentSearchResults.hidden = false;
      return;
    }
    if (!matches.length) {
      studentSearchResults.innerHTML =
        '<li class="student-search-empty">No matching irregular students.</li>';
      studentSearchResults.hidden = false;
      return;
    }
    studentSearchResults.innerHTML = matches
      .map(function (s) {
        const scheduled = studentHasSchedule(s);
        return (
          '<li><button type="button" role="option" data-student-id="' +
          escapeHtml(s.uid) +
          '"' +
          (scheduled ? ' class="has-schedule"' : "") +
          ">" +
          escapeHtml(s.fullName || "") +
          '<span class="cell-muted">' +
          escapeHtml(
            (s.yearLevel || "") +
              " · Irregular · " +
              (s.schoolId || s.email || "")
          ) +
          "</span>" +
          (scheduled
            ? '<span class="student-search-badge">Has schedule</span>'
            : "") +
          "</button></li>"
        );
      })
      .join("");
    studentSearchResults.hidden = false;
  }

  function highlightStudentSearchOption(index) {
    const buttons = studentSearchResults.querySelectorAll("button[data-student-id]");
    if (!buttons.length) {
      studentSearchActiveIndex = -1;
      return;
    }
    studentSearchActiveIndex = (index + buttons.length) % buttons.length;
    buttons.forEach(function (btn, i) {
      btn.classList.toggle("is-active", i === studentSearchActiveIndex);
    });
    buttons[studentSearchActiveIndex].scrollIntoView({ block: "nearest" });
  }

  function scheduleRowsToGrid(rows) {
    return (rows || []).map(function (row) {
      const parts = [row.subjectCode, row.instructor || row.facultyName];
      const room = (row.roomLabel || row.roomName || "").trim();
      if (room) parts.push(room);
      return {
        day: row.day,
        startTime: row.startTime,
        endTime: row.endTime,
        label: parts.filter(Boolean).join(" · "),
      };
    });
  }

  function renderCurrentSchedule(rows) {
    currentScheduleRows = rows || [];
    if (!currentScheduleRows.length) {
      currentGrid.innerHTML = "";
      currentBody.innerHTML = "";
      currentEmpty.hidden = false;
      return;
    }
    currentEmpty.hidden = true;
    currentGrid.innerHTML = window.renderScheduleGrid(scheduleRowsToGrid(currentScheduleRows));
    currentBody.innerHTML = currentScheduleRows
      .map(function (row) {
        return (
          "<tr>" +
          '<td class="cell-strong">' +
          escapeHtml(row.subjectCode) +
          "</td>" +
          "<td>" +
          escapeHtml(row.day) +
          " " +
          escapeHtml(row.startTime) +
          "–" +
          escapeHtml(row.endTime) +
          "</td>" +
          "<td>" +
          escapeHtml(row.roomLabel || "") +
          "</td>" +
          "<td>" +
          escapeHtml(row.blockName || "") +
          "</td>" +
          '<td><button type="button" class="btn btn-secondary btn-small remove-meeting" data-schedule-id="' +
          escapeHtml(row.scheduleId) +
          '" style="width:auto;min-width:0;padding:0.35rem 0.65rem">Remove</button></td>' +
          "</tr>"
        );
      })
      .join("");

    currentBody.querySelectorAll(".remove-meeting").forEach(function (btn) {
      btn.addEventListener("click", function () {
        removeMeetings([btn.getAttribute("data-schedule-id")]);
      });
    });
  }

  function renderRegularBlocks(blocks) {
    regularBlocksCache = blocks || [];
    if (!regularBlocksCache.length) {
      regularBlocksList.innerHTML = "";
      regularBlocksEmpty.hidden = false;
      return;
    }
    regularBlocksEmpty.hidden = true;
    regularBlocksList.innerHTML = regularBlocksCache
      .map(function (block) {
        return (
          '<div class="inset-form" style="display:flex;flex-wrap:wrap;gap:0.75rem;align-items:center;justify-content:space-between">' +
          "<div><strong>" +
          escapeHtml(block.name) +
          "</strong><div class=\"cell-muted\">" +
          escapeHtml(block.yearLevel || "") +
          " · " +
          escapeHtml(String(block.scheduleCount)) +
          " meeting(s) · " +
          escapeHtml((block.subjectCodes || []).join(", ")) +
          "</div></div>" +
          '<div style="display:flex;gap:0.5rem;flex-wrap:wrap">' +
          '<button type="button" class="btn btn-secondary use-block-btn" data-block-id="' +
          escapeHtml(block.uid) +
          '" data-replace="0" style="width:auto">Add to schedule</button>' +
          '<button type="button" class="btn use-block-btn" data-block-id="' +
          escapeHtml(block.uid) +
          '" data-replace="1" style="width:auto">Replace all</button>' +
          "</div></div>"
        );
      })
      .join("");

    regularBlocksList.querySelectorAll(".use-block-btn").forEach(function (btn) {
      btn.addEventListener("click", function () {
        applyRegularBlock(
          btn.getAttribute("data-block-id"),
          btn.getAttribute("data-replace") === "1"
        );
      });
    });
  }

  function renderManualList(offerings) {
    offeringsCache = offerings || [];
    if (!offeringsCache.length) {
      manualList.innerHTML = "";
      manualEmpty.hidden = false;
      return;
    }
    manualEmpty.hidden = true;
    manualList.innerHTML = offeringsCache
      .map(function (off) {
        const kind = off.blockKind === "regular" ? "regular" : "irregular";
        const meetings = (off.schedules || [])
          .map(function (row) {
            const enrolled = currentScheduleRows.some(function (cur) {
              return String(cur.scheduleId) === String(row.uid);
            });
            return (
              '<label class="check-row manual-row">' +
              '<input type="checkbox" data-schedule-id="' +
              escapeHtml(row.uid) +
              '"' +
              (enrolled ? " disabled" : "") +
              " />" +
              "<span>" +
              escapeHtml(row.subjectCode) +
              " · " +
              escapeHtml(row.day) +
              " " +
              escapeHtml(row.startTime) +
              "–" +
              escapeHtml(row.endTime) +
              " · " +
              escapeHtml(off.name) +
              " (" +
              kind +
              ")" +
              (enrolled ? " · already enrolled" : "") +
              "</span></label>"
            );
          })
          .join("");
        return (
          '<div class="inset-form" style="margin-bottom: 0.75rem">' +
          "<strong>" +
          escapeHtml(off.name) +
          "</strong> · " +
          escapeHtml(kind) +
          meetings +
          "</div>"
        );
      })
      .join("");
  }

  function renderParseOptions(data) {
    parseLookup = data;
    const options = (data && data.options) || [];
    if (!options.length) {
      parseOptions.innerHTML =
        '<p class="empty-state">No schedule found for <strong>' +
        escapeHtml((data && data.subjectCodeDisplay) || "") +
        "</strong>.</p>";
      return;
    }

    parseOptions.innerHTML = options
      .map(function (opt, idx) {
        const badge = opt.conflictFree
          ? '<span class="count-chip" style="margin-left:0.5rem">Conflict-free</span>'
          : '<span class="count-chip" style="margin-left:0.5rem;background:#fee2e2">Has conflicts</span>';
        const draftNote = opt.hasDraft
          ? ' · <span class="cell-muted">includes draft (auto-confirmed on add)</span>'
          : "";
        const meetings = (opt.schedules || [])
          .map(function (row) {
            return (
              escapeHtml(row.subjectCode) +
              " · " +
              escapeHtml(row.day) +
              " " +
              escapeHtml(row.startTime) +
              "–" +
              escapeHtml(row.endTime)
            );
          })
          .join("<br />");
        return (
          '<div class="inset-form" style="margin-bottom:0.75rem">' +
          "<div><strong>" +
          escapeHtml(opt.blockName) +
          "</strong> · " +
          escapeHtml(opt.blockKind || "") +
          badge +
          draftNote +
          "</div>" +
          '<div class="cell-muted" style="margin:0.35rem 0">' +
          meetings +
          "</div>" +
          (opt.conflictFree
            ? '<button type="button" class="btn btn-secondary add-parse-option" data-option-index="' +
              idx +
              '" style="width:auto">Add this set</button>'
            : "") +
          "</div>"
        );
      })
      .join("");

    parseOptions.querySelectorAll(".add-parse-option").forEach(function (btn) {
      btn.addEventListener("click", function () {
        addParseOption(parseInt(btn.getAttribute("data-option-index"), 10));
      });
    });
  }

  function setTab(next) {
    tab = next;
    document.querySelectorAll("[data-irr-tab]").forEach(function (btn) {
      btn.classList.toggle("is-active", btn.getAttribute("data-irr-tab") === tab);
    });
    document.getElementById("pane-block").hidden = tab !== "block";
    document.getElementById("pane-parse").hidden = tab !== "parse";
    document.getElementById("pane-manual").hidden = tab !== "manual";
  }

  async function loadStudents() {
    const res = await Api.api("/students/custom-schedule.php?students=1");
    if (res.data.term && termChip) {
      termChip.textContent =
        "SY " + res.data.term.academicYear + " · " + (res.data.term.semester || "");
    }
    availableStudentsCache = res.data.students || [];
    studentSearch.placeholder = availableStudentsCache.length
      ? "Search approved irregular students…"
      : "No approved irregular students yet";
    const keep = findStudentById(studentIdInput.value);
    if (keep) {
      studentSearch.value = studentOptionLabel(keep);
    } else {
      studentIdInput.value = "";
      studentSearch.value = "";
    }
    studentSearchResults.hidden = true;
  }

  async function loadStudentContext(studentId) {
    selectedStudentId = studentId;
    hideMessages();
    parseLookup = null;
    parseOptions.innerHTML = "";

    if (!studentId) {
      document.getElementById("student-summary").hidden = true;
      currentPanel.hidden = true;
      builderPanel.hidden = true;
      return;
    }

    const res = await Api.api(
      "/students/custom-schedule.php?studentId=" + encodeURIComponent(studentId)
    );
    const st = res.data.student;

    document.getElementById("student-summary").hidden = false;
    const meetings = (res.data.currentSchedule || []).length;
    document.getElementById("student-summary-text").textContent =
      st.fullName +
      " · " +
      (st.schoolId || "—") +
      " · " +
      (st.yearLevel || "—") +
      " · Irregular · Approved" +
      (meetings
        ? " · Has schedule (" +
          meetings +
          " meeting" +
          (meetings === 1 ? "" : "s") +
          ")"
        : " · No schedule yet");

    currentPanel.hidden = false;
    builderPanel.hidden = false;
    renderCurrentSchedule(res.data.currentSchedule || []);
    renderRegularBlocks(res.data.regularBlocks || []);
    renderManualList(res.data.offerings || []);
  }

  async function reloadSelectedStudent() {
    const id = selectedStudentId || studentIdInput.value;
    await loadStudents();
    if (id) {
      await loadStudentContext(id);
    }
  }

  async function removeMeetings(scheduleIds) {
    if (!selectedStudentId || !scheduleIds.length) return;
    hideMessages();
    try {
      const res = await Api.api("/students/custom-schedule.php", {
        method: "POST",
        body: JSON.stringify({
          studentId: selectedStudentId,
          action: "remove",
          scheduleIds: scheduleIds,
        }),
      });
      showSuccess("Removed " + (res.data.removedCount || 0) + " meeting(s).");
      await reloadSelectedStudent();
    } catch (err) {
      showError(err.message || "Remove failed.");
    }
  }

  async function applyRegularBlock(classBlockId, replaceExisting) {
    if (!selectedStudentId) return;
    hideMessages();
    try {
      const res = await Api.api("/students/custom-schedule.php", {
        method: "POST",
        body: JSON.stringify({
          studentId: selectedStudentId,
          action: "block",
          classBlockId: classBlockId,
          replaceExisting: replaceExisting,
        }),
      });
      showSuccess(
        (replaceExisting ? "Replaced schedule with " : "Added ") +
          (res.data.distributedCount || res.data.scheduleCount || 0) +
          " meeting(s) from block."
      );
      await reloadSelectedStudent();
    } catch (err) {
      showError(err.message || "Block apply failed.");
    }
  }

  async function addScheduleIds(scheduleIds) {
    if (!selectedStudentId || !scheduleIds.length) return;
    hideMessages();
    try {
      const res = await Api.api("/students/custom-schedule.php", {
        method: "POST",
        body: JSON.stringify({
          studentId: selectedStudentId,
          action: "add",
          scheduleIds: scheduleIds,
        }),
      });
      showSuccess(
        "Added " + (res.data.distributedCount || 0) + " meeting(s) to the schedule."
      );
      await reloadSelectedStudent();
    } catch (err) {
      showError(err.message || "Add failed.");
    }
  }

  async function lookupSubject() {
    if (!selectedStudentId) {
      showError("Search and select an irregular student first.");
      studentSearch.focus();
      renderStudentSearchResults();
      return;
    }
    const code = document.getElementById("parse-code").value.trim();
    if (!code) {
      showError("Enter a subject code like IT 322.");
      return;
    }
    hideMessages();
    try {
      const res = await Api.api(
        "/students/custom-schedule.php?lookupSubject=1&studentId=" +
          encodeURIComponent(selectedStudentId) +
          "&code=" +
          encodeURIComponent(code)
      );
      renderParseOptions(res.data);
      if (!(res.data.options || []).some(function (o) {
        return o.conflictFree;
      })) {
        showError(
          "No conflict-free offering for " +
            (res.data.subjectCodeDisplay || code) +
            ". Try another block or remove a conflicting meeting."
        );
      }
    } catch (err) {
      showError(err.message || "Lookup failed.");
    }
  }

  async function addParseOption(index) {
    if (!parseLookup || !parseLookup.options || !parseLookup.options[index]) return;
    const opt = parseLookup.options[index];
    await addScheduleIds(opt.scheduleIds || []);
  }

  document.getElementById("student-pick-form").addEventListener("submit", function (event) {
    event.preventDefault();
  });

  document.querySelectorAll("[data-irr-tab]").forEach(function (btn) {
    btn.addEventListener("click", function () {
      setTab(btn.getAttribute("data-irr-tab"));
    });
  });

  studentSearch.addEventListener("focus", function () {
    renderStudentSearchResults();
  });

  studentSearch.addEventListener("input", function () {
    const selected = findStudentById(studentIdInput.value);
    if (!selected || studentSearch.value.trim() !== studentOptionLabel(selected)) {
      studentIdInput.value = "";
    }
    renderStudentSearchResults();
  });

  studentSearch.addEventListener("keydown", function (event) {
    if (event.key === "Escape") {
      studentSearchResults.hidden = true;
      studentSearchActiveIndex = -1;
      return;
    }
    if (event.key === "ArrowDown") {
      event.preventDefault();
      if (studentSearchResults.hidden) {
        renderStudentSearchResults();
      }
      highlightStudentSearchOption(studentSearchActiveIndex + 1);
      return;
    }
    if (event.key === "ArrowUp") {
      event.preventDefault();
      if (studentSearchResults.hidden) {
        renderStudentSearchResults();
      }
      highlightStudentSearchOption(studentSearchActiveIndex - 1);
      return;
    }
    if (event.key === "Enter" && !studentSearchResults.hidden) {
      const active = studentSearchResults.querySelector("button.is-active");
      if (active) {
        event.preventDefault();
        selectAvailableStudent(findStudentById(active.getAttribute("data-student-id")));
      }
    }
  });

  studentSearchResults.addEventListener("mousedown", function (event) {
    const btn = event.target.closest("button[data-student-id]");
    if (!btn) return;
    event.preventDefault();
    selectAvailableStudent(findStudentById(btn.getAttribute("data-student-id")));
  });

  document.addEventListener("mousedown", function (event) {
    if (studentSearch.contains(event.target) || studentSearchResults.contains(event.target)) {
      return;
    }
    studentSearchResults.hidden = true;
    studentSearchActiveIndex = -1;
  });

  document.getElementById("reload-student").addEventListener("click", function () {
    loadStudents()
      .then(function () {
        if (studentIdInput.value) return loadStudentContext(studentIdInput.value);
      })
      .catch(function (err) {
        showError(err.message || "Refresh failed.");
      });
  });

  document.getElementById("lookup-btn").addEventListener("click", lookupSubject);
  document.getElementById("parse-code").addEventListener("keydown", function (e) {
    if (e.key === "Enter") {
      e.preventDefault();
      lookupSubject();
    }
  });

  document.getElementById("manual-add-btn").addEventListener("click", function () {
    const ids = [];
    manualList.querySelectorAll("input[data-schedule-id]:checked").forEach(function (el) {
      ids.push(el.getAttribute("data-schedule-id"));
    });
    if (!ids.length) {
      showError("Select at least one meeting to add.");
      return;
    }
    addScheduleIds(ids);
  });

  try {
    await loadStudents();
  } catch (err) {
    showError(err.message || "Unable to load students.");
  }
})();
