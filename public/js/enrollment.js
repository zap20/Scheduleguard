(async function () {
  "use strict";

  const Att = window.ScheduleGuardAttendance;
  const Api = window.ScheduleGuardApi;

  function compareCardLabels(a, b) {
    return window.ScheduleGrid.compareCardLabels(a, b);
  }

  function blockLetterSuffix(label) {
    const m = String(label || "")
      .toUpperCase()
      .match(/(\d+)([A-Z])$/);
    return m ? m[2] : "";
  }

  function blockSequence(row) {
    const seq = Number(row.sequenceNumber);
    if (Number.isFinite(seq) && seq > 0) {
      return seq;
    }
    const fromLabel = String(row.blockLabel || row.name || "").match(/(\d+)[A-Z]?$/i);
    if (fromLabel) {
      return parseInt(fromLabel[1], 10);
    }
    const n = parseInt(row.blockNumber, 10);
    return Number.isFinite(n) ? n : 0;
  }

  function compareBlockCards(a, b) {
    const sa = blockSequence(a);
    const sb = blockSequence(b);
    if (sa !== sb) {
      return sa - sb;
    }
    const letter = blockLetterSuffix(a.blockLabel || a.name).localeCompare(
      blockLetterSuffix(b.blockLabel || b.name),
      undefined,
      { sensitivity: "base" }
    );
    if (letter !== 0) {
      return letter;
    }
    return compareCardLabels(a.name, b.name);
  }
  const user = await Att.requireRole(["ProgramHead", "Faculty"]);
  if (!user) return;

  if (user.role === "Faculty") {
    try {
      const me = await Api.api("/auth/me.php");
      const ev = (me.data.user && me.data.user.evaluator) || {};
      if (!ev.evaluatorCanAssignBlock) {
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

  const alertEl = document.getElementById("enrollment-alert");
  const successEl = document.getElementById("enrollment-success");
  const blockSelect = document.getElementById("classBlockId");
  const studentIdInput = document.getElementById("studentId");
  const studentSearch = document.getElementById("student-search");
  const studentSearchResults = document.getElementById("student-search-results");
  const blocksCardsEl = document.getElementById("blocks-cards");
  const blocksEmpty = document.getElementById("blocks-empty");
  const blocksCardsView = document.getElementById("blocks-cards-view");
  const blocksDetailView = document.getElementById("blocks-detail-view");
  const blocksListPanel = document.getElementById("blocks-list-panel");
  const enrollPanel = document.getElementById("enroll-panel");
  const blockDetailTitle = document.getElementById("block-detail-title");
  const blockDetailSub = document.getElementById("block-detail-sub");
  const blockScheduleGrid = document.getElementById("block-schedule-grid");
  const blockScheduleBody = document.getElementById("block-schedule-body");
  const blockScheduleEmpty = document.getElementById("block-schedule-empty");

  let blocksCache = [];
  let currentBlockId = "";
  let availableStudentsCache = [];
  let studentSearchActiveIndex = -1;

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

  function instructorLabel(row) {
    const name = (row.instructor || row.facultyName || "").trim();
    return name !== "" ? name : "TBF";
  }

  function statusBadge(status) {
    const s = String(status || "").toLowerCase();
    let cls = "status-late";
    if (s === "approved" || s === "confirmed" || s === "distributed") cls = "status-present";
    if (s === "rejected" || s === "conflict") cls = "status-wrong";
    return (
      '<span class="status-badge ' +
      cls +
      '">' +
      escapeHtml(status || "—") +
      "</span>"
    );
  }

  function normalizeStudentType(value) {
    return /^irregular$/i.test(String(value || "").trim()) ? "Irregular" : "Regular";
  }

  function studentsMatchingBlock(list, block) {
    const year = String((block && block.yearLevel) || "")
      .trim()
      .toLowerCase();
    return (list || []).filter(function (s) {
      if (year && String(s.yearLevel || "").trim().toLowerCase() !== year) {
        return false;
      }
      return true;
    });
  }

  function studentSearchHaystack(student) {
    return [
      student.fullName,
      student.firstName,
      student.lastName,
      student.schoolId,
      student.email,
      student.yearLevel,
      student.studentType,
    ]
      .join(" ")
      .toLowerCase();
  }

  function studentOptionLabel(student) {
    return (
      (student.fullName || "").trim() +
      " · " +
      (student.yearLevel || "?") +
      " " +
      (student.studentType || "Regular")
    );
  }

  function resetStudentSearch(placeholder) {
    availableStudentsCache = [];
    studentIdInput.value = "";
    studentSearch.value = "";
    studentSearch.placeholder = placeholder || "Search approved students…";
    studentSearchActiveIndex = -1;
    studentSearchResults.innerHTML = "";
    studentSearchResults.hidden = true;
  }

  function findStudentById(uid) {
    return availableStudentsCache.find(function (s) {
      return String(s.uid) === String(uid);
    });
  }

  function selectAvailableStudent(student) {
    if (!student) return;
    studentIdInput.value = student.uid;
    studentSearch.value = studentOptionLabel(student);
    studentSearchActiveIndex = -1;
    studentSearchResults.hidden = true;
  }

  function filteredAvailableStudents() {
    const q = studentSearch.value.trim().toLowerCase();
    const selected = findStudentById(studentIdInput.value);
    let list = availableStudentsCache;
    if (!(selected && studentSearch.value.trim() === studentOptionLabel(selected)) && q) {
      list = availableStudentsCache.filter(function (s) {
        return studentSearchHaystack(s).indexOf(q) !== -1;
      });
    }
    const groups = { Regular: [], Irregular: [] };
    list.forEach(function (s) {
      groups[normalizeStudentType(s.studentType)].push(s);
    });
    return groups.Regular.slice(0, 25).concat(groups.Irregular.slice(0, 25));
  }

  function renderStudentSearchResults() {
    const matches = filteredAvailableStudents();
    studentSearchActiveIndex = -1;
    if (!availableStudentsCache.length) {
      studentSearchResults.innerHTML =
        '<li class="student-search-empty">' +
        escapeHtml(studentSearch.placeholder || "No matching students.") +
        "</li>";
      studentSearchResults.hidden = false;
      return;
    }
    if (!matches.length) {
      studentSearchResults.innerHTML =
        '<li class="student-search-empty">No matching students in this year.</li>';
      studentSearchResults.hidden = false;
      return;
    }
    const groups = { Regular: [], Irregular: [] };
    matches.forEach(function (s) {
      groups[normalizeStudentType(s.studentType)].push(s);
    });
    studentSearchResults.innerHTML = ["Regular", "Irregular"]
      .filter(function (type) {
        return groups[type].length > 0;
      })
      .map(function (type) {
        const items = groups[type]
          .map(function (s) {
            return (
              '<li><button type="button" role="option" data-student-id="' +
              escapeHtml(s.uid) +
              '">' +
              escapeHtml(s.fullName || "") +
              '<span class="cell-muted">' +
              escapeHtml(
                (s.yearLevel || "") +
                  " · " +
                  type +
                  " · " +
                  (s.schoolId || s.email || "")
              ) +
              "</span></button></li>"
            );
          })
          .join("");
        return (
          '<li class="student-search-empty">' +
          escapeHtml(type) +
          " · " +
          groups[type].length +
          "</li>" +
          items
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

  function blockCardHtml(row) {
    const meetings = Number(row.scheduleCount) || 0;
    const students = Number(row.memberCount) || 0;
    const type = (row.studentType || "regular").toString();
    const capClass = window.ScheduleGrid.blockCapacityCardClass(
      students,
      row.capacityStatus
    );
    const capSuffix = window.ScheduleGrid.blockCapacityStatSuffix(
      students,
      row.capacitySoft,
      row.capacityMax
    );
    const status =
      meetings +
      " meeting" +
      (meetings === 1 ? "" : "s") +
      " · " +
      students +
      " student" +
      (students === 1 ? "" : "s") +
      capSuffix +
      " · " +
      type;
    return (
      '<button type="button" class="schedule-pick-card' +
      (capClass ? " " + capClass : "") +
      '" data-block-id="' +
      escapeHtml(row.uid) +
      '" data-block-name="' +
      escapeHtml(row.name) +
      '">' +
      '<span class="schedule-pick-card__eyebrow">' +
      escapeHtml(row.yearLevel || "Class block") +
      " · " +
      escapeHtml(row.status || "Open") +
      "</span>" +
      '<span class="schedule-pick-card__title">' +
      escapeHtml(row.name + (row.yearLevel ? " (" + row.yearLevel + ")" : "")) +
      "</span>" +
      '<span class="schedule-pick-card__stat">' +
      escapeHtml(status) +
      "</span>" +
      '<span class="schedule-pick-card__cta">Open block →</span>' +
      "</button>"
    );
  }

  function showBlocksCards() {
    currentBlockId = "";
    blockSelect.value = "";
    resetStudentSearch();
    blocksCardsView.hidden = false;
    blocksDetailView.hidden = true;
    blocksListPanel.hidden = true;
    enrollPanel.hidden = true;
    blockScheduleGrid.innerHTML = "";
    blockScheduleBody.innerHTML = "";
  }

  function renderBlocks(list) {
    blocksCache = list || [];
    document.getElementById("blocks-count").textContent = String(blocksCache.length);

    if (!currentBlockId) {
      showBlocksCards();
    }

    if (!blocksCache.length) {
      blocksCardsEl.className = "schedule-card-grid";
      blocksCardsEl.innerHTML = "";
      blocksEmpty.hidden = false;
      return;
    }
    blocksEmpty.hidden = true;

    const groups = {};
    blocksCache.forEach(function (row) {
      const key = row.yearLevel || "Other";
      if (!groups[key]) groups[key] = [];
      groups[key].push(row);
    });
    const order = Object.keys(groups).sort(compareCardLabels);

    blocksCardsEl.className = "";
    blocksCardsEl.innerHTML = order
      .map(function (key) {
        const cards = groups[key]
          .slice()
          .sort(compareBlockCards)
          .map(blockCardHtml)
          .join("");
        return (
          '<section class="room-grid-section room-grid-section--split">' +
          '<h3 class="room-grid-section__label room-grid-section__label--split">' +
          "<span>" +
          escapeHtml(key) +
          "</span>" +
          '<span class="room-grid-section__count">' +
          groups[key].length +
          " block" +
          (groups[key].length === 1 ? "" : "s") +
          "</span>" +
          "</h3>" +
          '<div class="schedule-card-grid">' +
          cards +
          "</div></section>"
        );
      })
      .join("");

    blocksCardsEl.querySelectorAll(".schedule-pick-card").forEach(function (btn) {
      btn.addEventListener("click", function () {
        openBlock(btn.getAttribute("data-block-id"));
      });
    });
  }

  function enrolledStatusLabel(status) {
    const s = String(status || "").toLowerCase();
    if (s === "assigned" || s === "distributed" || s === "enrolled" || s === "") {
      return "Enrolled";
    }
    return status || "Enrolled";
  }

  function renderMembers(members) {
    document.getElementById("member-count").textContent = String(members.length);
    const body = document.getElementById("members-body");
    const empty = document.getElementById("members-empty");
    const tableWrap = body ? body.closest(".table-wrap") : null;
    if (!members.length) {
      body.innerHTML = "";
      empty.hidden = false;
      if (tableWrap) tableWrap.hidden = true;
      return;
    }
    empty.hidden = true;
    if (tableWrap) tableWrap.hidden = false;
    const groups = { Regular: [], Irregular: [] };
    members.forEach(function (row) {
      groups[normalizeStudentType(row.studentType)].push(row);
    });
    body.innerHTML = ["Regular", "Irregular"]
      .filter(function (type) {
        return groups[type].length > 0;
      })
      .map(function (type) {
        const heading =
          '<tr class="members-group-row"><td colspan="5">' +
          escapeHtml(type) +
          " · " +
          groups[type].length +
          "</td></tr>";
        const rows = groups[type]
          .map(function (row) {
            return (
              "<tr>" +
              '<td class="cell-strong">' +
              escapeHtml(row.studentName) +
              "</td>" +
              "<td>" +
              escapeHtml(row.studentEmail) +
              '<div class="cell-muted">' +
              escapeHtml(row.schoolId || "") +
              "</div></td>" +
              "<td>" +
              statusBadge(enrolledStatusLabel(row.status)) +
              "</td>" +
              "<td>" +
              escapeHtml(row.assignedByName || "—") +
              "</td>" +
              '<td class="row-actions">' +
              '<button type="button" class="btn btn-secondary remove-student-btn" data-student-id="' +
              escapeHtml(row.studentId) +
              '" data-student-name="' +
              escapeHtml(row.studentName) +
              '">Remove</button></td>' +
              "</tr>"
            );
          })
          .join("");
        return heading + rows;
      })
      .join("");

    body.querySelectorAll(".remove-student-btn").forEach(function (btn) {
      btn.addEventListener("click", function () {
        openRemoveStudentModal(
          btn.getAttribute("data-student-id"),
          btn.getAttribute("data-student-name")
        );
      });
    });
  }

  const removeStudentModal = document.getElementById("remove-student-modal");
  const removeStudentSummary = document.getElementById("remove-student-summary");
  const removeStudentCancel = document.getElementById("remove-student-cancel");
  const removeStudentConfirm = document.getElementById("remove-student-confirm");
  let pendingRemoveStudent = null;

  function closeRemoveStudentModal() {
    pendingRemoveStudent = null;
    if (removeStudentModal) removeStudentModal.hidden = true;
    if (removeStudentConfirm) {
      removeStudentConfirm.disabled = false;
      removeStudentConfirm.textContent = "Remove";
    }
  }

  function openRemoveStudentModal(studentId, studentName) {
    if (!currentBlockId || !studentId || !removeStudentModal) return;
    const meta = blocksCache.find(function (b) {
      return String(b.uid) === String(currentBlockId);
    });
    const blockName = (meta && meta.name) || "this block";
    pendingRemoveStudent = { studentId: studentId, studentName: studentName || "this student" };
    if (removeStudentSummary) {
      removeStudentSummary.textContent =
        "Remove " + pendingRemoveStudent.studentName + " from " + blockName + "?";
    }
    removeStudentModal.hidden = false;
  }

  async function confirmRemoveStudentFromBlock() {
    if (!pendingRemoveStudent || !currentBlockId) return;
    const studentId = pendingRemoveStudent.studentId;
    const studentName = pendingRemoveStudent.studentName;
    hideMessages();
    if (removeStudentConfirm) {
      removeStudentConfirm.disabled = true;
      removeStudentConfirm.textContent = "Removing…";
    }
    try {
      await Api.api("/class-blocks/remove-student.php", {
        method: "POST",
        body: JSON.stringify({
          classBlockId: currentBlockId,
          studentId: studentId,
        }),
      });
      closeRemoveStudentModal();
      showSuccess((studentName || "Student") + " was removed from the block.");
      await reload();
    } catch (err) {
      closeRemoveStudentModal();
      showError(err.message || "Unable to remove student.");
    }
  }

  if (removeStudentCancel) {
    removeStudentCancel.addEventListener("click", closeRemoveStudentModal);
  }
  if (removeStudentConfirm) {
    removeStudentConfirm.addEventListener("click", confirmRemoveStudentFromBlock);
  }
  if (removeStudentModal) {
    removeStudentModal.addEventListener("click", function (ev) {
      if (ev.target === removeStudentModal) closeRemoveStudentModal();
    });
  }

  async function loadBlocks() {
    const res = await Api.api("/class-blocks/list.php");
    const term = res.data && res.data.term;
    document.getElementById("term-label").textContent =
      (term && (term.label || term.semester)) || "Current Term";
    renderBlocks((res.data && res.data.blocks) || []);
  }

  async function openBlock(classBlockId) {
    if (!classBlockId) return;
    hideMessages();
    currentBlockId = classBlockId;
    blockSelect.value = classBlockId;

    const meta = blocksCache.find(function (b) {
      return String(b.uid) === String(classBlockId);
    });

    blocksCardsView.hidden = true;
    blocksDetailView.hidden = false;
    blocksListPanel.hidden = false;
    enrollPanel.hidden = false;

    blockDetailTitle.textContent = (meta && meta.name) || "Class block";
    blockDetailSub.textContent = meta
      ? (meta.yearLevel || "") +
        " · " +
        (meta.studentType || "regular") +
        " · add Approved students only"
      : "Add Approved students only (see Evaluation)";

    blockScheduleGrid.innerHTML = "";
    blockScheduleBody.innerHTML = "";
    blockScheduleEmpty.hidden = true;

    try {
      const [schedRes, memberRes] = await Promise.all([
        Api.api(
          "/class-blocks/schedules.php?classBlockId=" +
            encodeURIComponent(classBlockId)
        ),
        Api.api(
          "/class-blocks/members.php?classBlockId=" +
            encodeURIComponent(classBlockId)
        ),
      ]);

      const rows = (schedRes.data && schedRes.data.schedules) || [];
      if (!rows.length) {
        blockScheduleEmpty.hidden = false;
      } else {
        blockScheduleGrid.innerHTML = window.renderScheduleGrid(
          rows.map(function (row) {
            const parts = [row.subjectCode, instructorLabel(row)];
            const room = (row.roomLabel || row.roomName || "").trim();
            if (room) parts.push(room);
            return {
              day: row.day,
              startTime: row.startTime,
              endTime: row.endTime,
              label: parts.join(" · "),
            };
          })
        );
        blockScheduleBody.innerHTML = rows
          .map(function (row) {
            return (
              "<tr>" +
              "<td class=\"cell-strong\">" +
              escapeHtml(row.subjectCode) +
              '<div class="cell-muted">' +
              escapeHtml(row.subjectName) +
              "</div></td>" +
              "<td>" +
              escapeHtml(instructorLabel(row)) +
              "</td>" +
              "<td>" +
              escapeHtml(row.day) +
              "</td>" +
              "<td>" +
              escapeHtml(row.startTime) +
              "–" +
              escapeHtml(row.endTime) +
              "</td>" +
              "<td>" +
              escapeHtml(row.roomLabel) +
              "</td>" +
              "<td>" +
              statusBadge(row.status) +
              "</td>" +
              "</tr>"
            );
          })
          .join("");
      }

      renderMembers(memberRes.data.roster || memberRes.data.members || []);
      const blockMeta = (memberRes.data && memberRes.data.block) || meta || {};
      const yearLabel = String(blockMeta.yearLevel || "").trim() || "this year";
      availableStudentsCache = studentsMatchingBlock(
        memberRes.data.availableStudents || [],
        blockMeta
      );
      studentIdInput.value = "";
      studentSearch.value = "";
      studentSearch.placeholder = availableStudentsCache.length
        ? "Search approved " + yearLabel + " Regular and Irregular students…"
        : "No approved " + yearLabel + " students without a schedule";
      studentSearchResults.innerHTML = "";
      studentSearchResults.hidden = true;
    } catch (err) {
      showBlocksCards();
      showError(err.message || "Unable to open class block.");
    }
  }

  async function reload() {
    hideMessages();
    const keepId = currentBlockId;
    try {
      await loadBlocks();
    } catch (err) {
      renderBlocks([]);
      showError(err.message || "Unable to load class blocks.");
      throw err;
    }
    if (keepId) {
      await openBlock(keepId);
    }
  }

  document.getElementById("blocks-back-to-cards").addEventListener("click", function () {
    showBlocksCards();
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
    if (
      studentSearch.contains(event.target) ||
      studentSearchResults.contains(event.target)
    ) {
      return;
    }
    studentSearchResults.hidden = true;
    studentSearchActiveIndex = -1;
  });

  document.getElementById("enroll-form").addEventListener("submit", async function (event) {
    event.preventDefault();
    hideMessages();
    if (!blockSelect.value) {
      showError("Open a class block card first.");
      return;
    }
    if (!studentIdInput.value) {
      showError("Search and select an approved student first.");
      studentSearch.focus();
      renderStudentSearchResults();
      return;
    }
    try {
      const res = await Api.api("/class-blocks/assign-student.php", {
        method: "POST",
        body: JSON.stringify({
          classBlockId: blockSelect.value,
          studentId: studentIdInput.value,
        }),
      });
      const n = (res.data && res.data.enrollmentCount) || 0;
      showSuccess(
        n
          ? "Student added to the block with " +
            n +
            " meeting" +
            (n === 1 ? "" : "s") +
            "."
          : "Student added to the block."
      );
      await reload();
    } catch (err) {
      const reason =
        err.payload && err.payload.blockReason
          ? " " + err.payload.blockReason
          : "";
      showError((err.message || "Add to block failed.") + reason);
    }
  });

  // ---------- Find a student ----------
  const findInput = document.getElementById("find-q");
  const findBody = document.getElementById("find-body");
  const findWrap = document.getElementById("find-table-wrap");
  const findHint = document.getElementById("find-hint");
  const findAlert = document.getElementById("find-alert");
  const findSuccess = document.getElementById("find-success");
  let findRows = [];
  let findTimer = null;
  let findRequest = 0;

  function findMessage(el, message) {
    findAlert.classList.remove("show");
    findSuccess.classList.remove("show");
    if (!el) return;
    el.textContent = message;
    el.classList.add("show");
  }

  function findStatusHtml(st) {
    const bits = [];
    if (!st.cleared) bits.push('<span class="status-badge status-wrong">On hold</span>');
    bits.push(
      '<span class="status-badge ' + (st.approved ? "status-present" : "status-late") + '">' +
        (st.approved ? "Approved" : "Not evaluated") + "</span>"
    );
    if (st.blockName) bits.push(escapeHtml(st.blockName));
    else if (st.meetingCount) bits.push(st.meetingCount + " meeting" + (st.meetingCount === 1 ? "" : "s"));
    return bits.join(" ");
  }

  function actionHtml(st, kind, label, reason) {
    return (
      '<button type="button" class="btn btn-secondary btn-small" style="width:auto" data-find-' + kind + '="' +
      escapeHtml(st.uid) + '"' + (reason ? ' title="' + escapeHtml(reason) + '"' : "") + ">" +
      label + "</button>"
    );
  }

  function renderFindRows(rows, more) {
    findRows = rows;
    findWrap.hidden = rows.length === 0;
    findHint.hidden = rows.length > 0 && !more;
    findHint.textContent = !rows.length
      ? "No student matches that name or number."
      : more
        ? "Showing the first " + rows.length + " matches. Type more to narrow the list."
        : "";
    findBody.innerHTML = rows
      .map(function (st) {
        // Say why an action is unavailable, once per distinct reason.
        const reasons = [st.blockReason, st.subjectReason].filter(function (r, i, all) {
          return r && all.indexOf(r) === i;
        });
        return (
          "<tr><td><strong>" + escapeHtml(st.fullName) + "</strong></td>" +
          "<td>" + escapeHtml(st.schoolId || "—") + "</td>" +
          "<td>" + escapeHtml(st.yearLevel || "—") + " · " + escapeHtml(st.studentType || "—") + "</td>" +
          "<td>" + findStatusHtml(st) + "</td>" +
          "<td>" + actionHtml(st, "block", "Add block", st.blockReason) + " " +
          actionHtml(st, "subject", "Add subject", st.subjectReason) +
          (reasons.length ? '<div class="field-hint">' + escapeHtml(reasons.join(". ")) + "</div>" : "") +
          "</td></tr>"
        );
      })
      .join("");
  }

  async function runFind() {
    const q = findInput.value.trim();
    const mine = ++findRequest;
    if (q.length < 2) {
      findRows = [];
      findBody.innerHTML = "";
      findWrap.hidden = true;
      findHint.hidden = false;
      findHint.textContent = "Type at least 2 characters.";
      return;
    }
    try {
      const res = await Api.api("/students/enrollment-search.php?q=" + encodeURIComponent(q));
      if (mine !== findRequest) return; // a newer keystroke already asked
      renderFindRows((res.data && res.data.students) || [], !!(res.data && res.data.more));
    } catch (err) {
      if (mine !== findRequest) return;
      findMessage(findAlert, err.message || "Search failed.");
    }
  }

  findInput.addEventListener("input", function () {
    findMessage(null);
    clearTimeout(findTimer);
    findTimer = setTimeout(runFind, 250);
  });

  findBody.addEventListener("click", function (event) {
    const blockBtn = event.target.closest("[data-find-block]");
    const subjectBtn = event.target.closest("[data-find-subject]");
    const btn = blockBtn || subjectBtn;
    if (!btn) return;
    const uid = btn.getAttribute(blockBtn ? "data-find-block" : "data-find-subject");
    window.location.href =
      "blocking.html?studentId=" + encodeURIComponent(uid) + "&action=" + (blockBtn ? "block" : "subject");
  });

  try {
    await reload();
  } catch (err) {
    showError(err.message || "Unable to load enrollment workspace.");
  }
})();
