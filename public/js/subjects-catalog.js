(async function () {
  "use strict";

  const Att = window.ScheduleGuardAttendance;
  const Api = window.ScheduleGuardApi;
  // Embedded as a section of Class blocks > By subject, or standalone on subjects.html.
  const embedded = !!document.getElementById("blocksub-panel");
  const user = await Att.requireRole(["Dean", "ProgramHead"]);
  if (!user) return;
  if (!embedded && user.role === "Dean") {
    window.location.replace("student-schedule-dean.html#subject");
    return;
  }

  // The host page already uses some of these ids, so the embedded copy is prefixed.
  function byId(id) {
    if (embedded) {
      if (id === "filter-yearLevel") id = "blocksub-yearLevel";
      else if (id === "term-label") id = "blocksub-term";
      else if (id.indexOf("subject-detail-") === 0) id = "blocksub-" + id.slice("subject-".length);
    }
    return document.getElementById(id);
  }

  const isDepartmentScoped = user.role === "ProgramHead";
  let blocksCache = [];
  let termLabel = "Current term";

  if (!embedded) {
    byId("user-label").textContent =
      user.firstName + " " + user.lastName + " (" + user.role + ")";
    Att.bindLogout(byId("logout-btn"));
  }

  if (isDepartmentScoped) {
    byId("department-filter-wrap").hidden = true;
  }

  const alertEl = byId("subjects-alert");
  const groupsEl = byId("block-groups");
  const emptyEl = byId("subjects-empty");
  const offeringCountEl = byId("offering-count");
  const termLabelEl = byId("term-label");
  const modal = byId("subject-detail-modal");
  const detailTitle = byId("subject-detail-title");
  const detailSub = byId("subject-detail-sub");
  const detailDl = byId("subject-detail-dl");
  const detailMeetingsWrap = byId("subject-detail-meetings-wrap");
  const detailMeetingsBody = byId("subject-detail-meetings");
  const detailStudentsEl = byId("subject-detail-students");
  const detailStudentsEmpty = byId("subject-detail-students-empty");

  let rosterRows = [];
  let rosterBlockName = "";
  let rosterBlockId = "";

  const YEAR_LEVEL_ORDER = ["1st Year", "2nd Year", "3rd Year", "4th Year"];

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function compareCardLabels(a, b) {
    return String(a || "").localeCompare(String(b || ""), undefined, {
      numeric: true,
      sensitivity: "base",
    });
  }

  function compareYearLevels(a, b) {
    const ia = YEAR_LEVEL_ORDER.indexOf(a);
    const ib = YEAR_LEVEL_ORDER.indexOf(b);
    if (ia !== -1 && ib !== -1) {
      return ia - ib;
    }
    return compareCardLabels(a, b);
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

  function normalizeStudentType(value) {
    return /^irregular$/i.test(String(value || "").trim()) ? "Irregular" : "Regular";
  }

  function enrolledStatusLabel(status) {
    const s = String(status || "").toLowerCase();
    if (s === "assigned" || s === "distributed" || s === "enrolled" || s === "") {
      return "Enrolled";
    }
    return status || "Enrolled";
  }

  function csvEscape(value) {
    const text = String(value == null ? "" : value);
    if (/[",\n]/.test(text)) {
      return '"' + text.replace(/"/g, '""') + '"';
    }
    return text;
  }

  function renderRoster(rows) {
    rosterRows = rows || [];
    if (!rosterRows.length) {
      detailStudentsEl.innerHTML = "";
      detailStudentsEmpty.hidden = false;
      return;
    }
    detailStudentsEmpty.hidden = true;
    const groups = { Regular: [], Irregular: [] };
    rosterRows.forEach(function (row) {
      groups[normalizeStudentType(row.studentType)].push(row);
    });
    const body = ["Regular", "Irregular"]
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
              escapeHtml(row.schoolId || "") +
              "</td>" +
              "<td>" +
              escapeHtml(row.studentEmail || "") +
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
    detailStudentsEl.innerHTML =
      '<div class="table-wrap"><table class="data-table members-table"><thead><tr>' +
      "<th>Student</th><th>School ID</th><th>Email</th><th>Assigned by</th><th>Actions</th>" +
      "</tr></thead><tbody>" +
      body +
      "</tbody></table></div>";
    detailStudentsEl.querySelectorAll(".remove-student-btn").forEach(function (btn) {
      btn.addEventListener("click", function () {
        openRemoveStudentModal(
          btn.getAttribute("data-student-id"),
          btn.getAttribute("data-student-name")
        );
      });
    });
  }

  const removeStudentModal = byId("remove-student-modal");
  const removeStudentSummary = byId("remove-student-summary");
  const removeStudentCancel = byId("remove-student-cancel");
  const removeStudentConfirm = byId("remove-student-confirm");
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
    if (!rosterBlockId || !studentId || !removeStudentModal) return;
    pendingRemoveStudent = { studentId: studentId, studentName: studentName || "this student" };
    if (removeStudentSummary) {
      removeStudentSummary.textContent =
        "Remove " +
        pendingRemoveStudent.studentName +
        " from " +
        (rosterBlockName || "this block") +
        "?";
    }
    removeStudentModal.hidden = false;
  }

  async function confirmRemoveStudentFromRoster() {
    if (!pendingRemoveStudent || !rosterBlockId) return;
    const studentId = pendingRemoveStudent.studentId;
    const studentName = pendingRemoveStudent.studentName;
    if (removeStudentConfirm) {
      removeStudentConfirm.disabled = true;
      removeStudentConfirm.textContent = "Removing…";
    }
    try {
      await Api.api("/class-blocks/remove-student.php", {
        method: "POST",
        body: JSON.stringify({
          classBlockId: rosterBlockId,
          studentId: studentId,
        }),
      });
      closeRemoveStudentModal();
      await loadRoster(rosterBlockId, rosterBlockName);
      await loadBlockSubjects();
    } catch (err) {
      closeRemoveStudentModal();
      showError(err.message || "Unable to remove student.");
    }
  }

  if (removeStudentCancel) {
    removeStudentCancel.addEventListener("click", closeRemoveStudentModal);
  }
  if (removeStudentConfirm) {
    removeStudentConfirm.addEventListener("click", confirmRemoveStudentFromRoster);
  }
  if (removeStudentModal) {
    removeStudentModal.addEventListener("click", function (ev) {
      if (ev.target === removeStudentModal) closeRemoveStudentModal();
    });
  }

  async function loadRoster(blockId, blockName) {
    rosterBlockId = blockId || "";
    rosterBlockName = blockName || "";
    detailStudentsEl.innerHTML = '<p class="panel-sub">Loading students…</p>';
    detailStudentsEmpty.hidden = true;
    try {
      const res = await Api.api(
        "/class-blocks/members.php?classBlockId=" + encodeURIComponent(blockId)
      );
      renderRoster(res.data.roster || res.data.members || []);
    } catch (err) {
      detailStudentsEl.innerHTML = "";
      detailStudentsEmpty.hidden = false;
      detailStudentsEmpty.textContent = err.message || "Unable to load students.";
    }
  }

  function downloadRosterCsv() {
    if (!rosterRows.length) return;
    const header = ["Student", "School ID", "Email", "Year level", "Type", "Assigned by", "Status"];
    const lines = [header.join(",")].concat(
      rosterRows.map(function (row) {
        return [
          csvEscape(row.studentName),
          csvEscape(row.schoolId),
          csvEscape(row.studentEmail),
          csvEscape(row.yearLevel),
          csvEscape(normalizeStudentType(row.studentType)),
          csvEscape(row.assignedByName || ""),
          csvEscape(enrolledStatusLabel(row.status)),
        ].join(",");
      })
    );
    const blob = new Blob([lines.join("\r\n")], { type: "text/csv;charset=utf-8" });
    const url = URL.createObjectURL(blob);
    const a = document.createElement("a");
    const stamp = new Date().toISOString().slice(0, 10);
    a.href = url;
    a.download = (rosterBlockName || "class-block") + "-students-" + stamp + ".csv";
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
  }

  function showError(message) {
    alertEl.textContent = message;
    alertEl.classList.add("show");
  }

  function hideError() {
    alertEl.classList.remove("show");
  }

  function blockPopulation(block) {
    return Number(block.populationCount ?? block.memberCount) || 0;
  }

  function populationRatio(block) {
    const population = blockPopulation(block);
    const cap = Number(block.capacitySoft) || 40;
    return population + "/" + cap;
  }

  function openDetail(blockId, subjectId) {
    const block = blocksCache.find(function (b) {
      return String(b.uid) === String(blockId);
    });
    if (!block) return;
    const subject = (block.subjects || []).find(function (s) {
      return String(s.subjectId) === String(subjectId);
    });
    if (!subject) return;

    detailTitle.textContent = subject.subjectCode;
    detailSub.textContent =
      (subject.subjectTitle || "No title") +
      " · " +
      block.name +
      " · " +
      (block.yearLevel || "");

    const items = [
      ["Class block", block.name],
      ["Population", populationRatio(block) + " students"],
      ["Instructor", subject.instructor || "TBF"],
      ["Type", subject.subjectType === "MINOR" ? "Minor" : "Major"],
      ["Units", String(subject.units)],
      ["Lecture hours", String(subject.lectureHours)],
      ["Lab hours", String(subject.labHours)],
      ["Session summary", subject.sessionSummary || "—"],
      ["Meetings", String(subject.meetingCount || 0)],
      ["Year level", block.yearLevel || "—"],
      ["Student type", block.studentType || "Regular"],
    ];
    detailDl.innerHTML = items
      .map(function (pair) {
        return (
          "<div><dt>" +
          escapeHtml(pair[0]) +
          "</dt><dd>" +
          escapeHtml(pair[1]) +
          "</dd></div>"
        );
      })
      .join("");

    const meetings = subject.meetings || [];
    if (meetings.length) {
      detailMeetingsWrap.hidden = false;
      detailMeetingsBody.innerHTML = meetings
        .map(function (row) {
          const status = String(row.status || "").toLowerCase();
          return (
            "<tr>" +
            "<td>" +
            escapeHtml(row.day) +
            "</td>" +
            "<td>" +
            escapeHtml(row.startTime) +
            "–" +
            escapeHtml(row.endTime) +
            "</td>" +
            "<td>" +
            escapeHtml(row.roomLabel || "—") +
            "</td>" +
            "<td>" +
            escapeHtml(row.instructor || "TBF") +
            "</td>" +
            "<td>" +
            escapeHtml(status === "conflict" ? "—" : row.status || "—") +
            "</td>" +
            "</tr>"
          );
        })
        .join("");
    } else {
      detailMeetingsWrap.hidden = true;
      detailMeetingsBody.innerHTML = "";
    }

    modal.hidden = false;
    loadRoster(block.uid, block.name);
  }

  function openBlockStudents(blockId) {
    const block = blocksCache.find(function (b) {
      return String(b.uid) === String(blockId);
    });
    if (!block) return;
    detailTitle.textContent = block.name;
    detailSub.textContent =
      (block.yearLevel || "") + " · student list · " + populationRatio(block);
    detailDl.innerHTML = [
      ["Class block", block.name],
      ["Year level", block.yearLevel || "—"],
      ["Population", populationRatio(block) + " students"],
    ]
      .map(function (pair) {
        return (
          "<div><dt>" +
          escapeHtml(pair[0]) +
          "</dt><dd>" +
          escapeHtml(pair[1]) +
          "</dd></div>"
        );
      })
      .join("");
    detailMeetingsWrap.hidden = true;
    detailMeetingsBody.innerHTML = "";
    modal.hidden = false;
    loadRoster(block.uid, block.name);
  }

  function closeDetail() {
    modal.hidden = true;
  }

  // Year shown in the tabs; "" picks the first year that has blocks.
  let openYear = "";
  // Block whose subject table is showing; "" = all blocks shown as cards.
  let openBlockId = "";

  function isTbfSubject(subject) {
    const name = String(subject.instructor || "").trim();
    return !name || /^tbf$/i.test(name);
  }

  function capacityLevel(block) {
    const status = String(block.capacityStatus || "").toLowerCase();
    const population = blockPopulation(block);
    const cap = Number(block.capacitySoft) || 40;
    if (status === "max" || status === "over" || population > cap) return "over";
    if (population / cap >= 0.9) return "near";
    return "ok";
  }

  function subjectRowHtml(subject, block) {
    const title = (subject.subjectTitle || "").trim() || "No title";
    const minor = subject.subjectType === "MINOR";
    const tbf = isTbfSubject(subject);
    return (
      '<tr class="bs-row" data-block-id="' + escapeHtml(block.uid) +
      '" data-subject-id="' + escapeHtml(subject.subjectId) + '">' +
      '<td class="bs-code">' + escapeHtml(subject.subjectCode) + "</td>" +
      "<td>" + escapeHtml(title) + "</td>" +
      '<td><span class="bs-pill' + (minor ? "" : " bs-pill--major") + '">' + (minor ? "Minor" : "Major") + "</span></td>" +
      "<td>" + (tbf ? '<span class="bs-pill bs-pill--tbf">TBF</span>' : escapeHtml(subject.instructor)) + "</td>" +
      '<td class="bs-muted">' + escapeHtml(subject.sessionSummary || "—") + "</td>" +
      '<td class="bs-num">' + escapeHtml(String(subject.units ?? "—")) + "</td>" +
      '<td class="bs-action"><button type="button" class="bs-link bs-detail-btn">Details &rarr;</button></td>' +
      "</tr>"
    );
  }

  function blockMeterHtml(block) {
    const population = blockPopulation(block);
    const cap = Number(block.capacitySoft) || 40;
    const pct = Math.min(100, Math.round((population / cap) * 100));
    return (
      '<div class="bs-meter bs-meter--' + capacityLevel(block) + '">' +
      '<div class="bs-meter-top"><span>Population</span><strong>' + population + "/" + cap + "</strong></div>" +
      '<div class="bs-meter-track"><div class="bs-meter-fill" style="width:' + pct + '%"></div></div></div>'
    );
  }

  function blockSummary(block) {
    const subjects = block.subjects || [];
    const units = subjects.reduce(function (sum, s) {
      return sum + (Number(s.units) || 0);
    }, 0);
    return (
      subjects.length + " subject" + (subjects.length === 1 ? "" : "s") +
      " · " + units + " unit" + (units === 1 ? "" : "s")
    );
  }

  function blockCardHtml(block) {
    const tbf = (block.subjects || []).filter(isTbfSubject).length;
    const open = block.uid === openBlockId;
    return (
      '<button type="button" class="bs-card' + (open ? " is-active" : "") + '" data-open-block="' +
      escapeHtml(block.uid) + '" aria-expanded="' + open + '">' +
      '<span class="bs-card-top"><span class="bs-card-name">' + escapeHtml(block.name) + "</span>" +
      '<span class="bs-card-go" aria-hidden="true">&rarr;</span></span>' +
      '<span class="bs-muted">' + blockSummary(block) + "</span>" +
      blockMeterHtml(block) +
      (tbf
        ? '<span class="bs-pill bs-pill--tbf">' + tbf + " instructor" + (tbf === 1 ? "" : "s") + " TBF</span>"
        : '<span class="bs-pill bs-pill--major">All instructors assigned</span>') +
      "</button>"
    );
  }

  function blockSectionHtml(block, closable) {
    const subjects = (block.subjects || []).slice().sort(function (a, b) {
      return compareCardLabels(a.subjectCode, b.subjectCode);
    });
    return (
      '<section class="bs-block">' +
      '<div class="bs-block-head">' +
      "<div><h3>" + escapeHtml(block.name) + "</h3>" +
      '<div class="bs-muted">' + blockSummary(block) + "</div></div>" +
      '<div class="bs-block-side">' +
      blockMeterHtml(block) +
      '<button type="button" class="btn btn-secondary view-block-students" data-block-id="' +
      escapeHtml(block.uid) + '" style="width:auto;min-width:0">Students</button>' +
      (closable
        ? '<button type="button" class="bs-close" data-close-block="1" aria-label="Close ' +
          escapeHtml(block.name) + '">&times;</button>'
        : "") +
      "</div></div>" +
      '<div class="table-wrap bs-table-wrap"><table class="bs-table"><thead><tr>' +
      "<th>Code</th><th>Title</th><th>Type</th><th>Instructor</th><th>Hours</th>" +
      '<th class="bs-num">Units</th><th><span class="sr-only">Actions</span></th>' +
      "</tr></thead><tbody>" +
      subjects.map(function (s) {
        return subjectRowHtml(s, block);
      }).join("") +
      "</tbody></table></div></section>"
    );
  }

  function yearSectionHtml(yearKey, blocksInYear, searching) {
    let body;
    if (searching) {
      body = blocksInYear.map(function (block) {
        return blockSectionHtml(block, false);
      }).join("");
    } else {
      body =
        '<div class="bs-card-grid">' +
        blocksInYear.map(function (block) {
          return (
            blockCardHtml(block) +
            (block.uid === openBlockId
              ? '<div class="bs-card-open">' + blockSectionHtml(block, true) + "</div>"
              : "")
          );
        }).join("") +
        "</div>";
    }
    return (
      '<div class="bs-year">' +
      (searching ? '<h3 class="bs-year-label">' + escapeHtml(yearKey) + "</h3>" : "") +
      body +
      "</div>"
    );
  }

  // The open table spans the full width: move it below the last card of its card's row.
  function placeOpenBlock() {
    const panel = groupsEl.querySelector(".bs-card-open");
    const card = groupsEl.querySelector(".bs-card.is-active");
    if (!panel || !card) return;
    let last = card;
    let next = card.nextElementSibling;
    while (next) {
      if (next === panel) {
        next = next.nextElementSibling;
        continue;
      }
      if (next.offsetTop !== card.offsetTop) break;
      last = next;
      next = next.nextElementSibling;
    }
    last.after(panel);
  }

  let placeTimer = 0;
  window.addEventListener("resize", function () {
    clearTimeout(placeTimer);
    placeTimer = setTimeout(function () {
      const panel = groupsEl.querySelector(".bs-card-open");
      const card = groupsEl.querySelector(".bs-card.is-active");
      if (panel && card) {
        card.after(panel);
        placeOpenBlock();
      }
    }, 120);
  });

  function setCount(id, value) {
    const el = byId(id);
    if (el) el.textContent = String(value);
  }

  function renderBlocks(blocks) {
    blocksCache = blocks || [];
    let offeringTotal = 0;
    let tbfTotal = 0;
    let blockTotal = 0;
    blocksCache.forEach(function (block) {
      const subjects = block.subjects || [];
      if (subjects.length) blockTotal += 1;
      offeringTotal += subjects.length;
      subjects.forEach(function (s) {
        if (isTbfSubject(s)) tbfTotal += 1;
      });
    });
    offeringCountEl.textContent = String(offeringTotal);
    setCount("block-count", blockTotal);
    setCount("tbf-count", tbfTotal);
    groupsEl.innerHTML = "";

    if (!blocksCache.length || offeringTotal === 0) {
      emptyEl.hidden = false;
      return;
    }
    emptyEl.hidden = true;

    const groups = {};
    blocksCache.forEach(function (block) {
      if (!(block.subjects || []).length) return;
      const key = block.yearLevel || "Other";
      if (!groups[key]) groups[key] = [];
      groups[key].push(block);
    });

    const yearKeys = Object.keys(groups).sort(compareYearLevels);
    yearKeys.forEach(function (key) {
      groups[key] = groups[key].slice().sort(compareBlockCards);
    });

    // A search shows every matching year at once; otherwise one year at a time.
    const searching = !!byId("filter-q").value.trim();
    if (!openYear || !groups[openYear]) openYear = yearKeys[0];

    const tabs =
      '<div class="bs-year-tabs" role="group" aria-label="Year level">' +
      yearKeys.map(function (key) {
        const on = !searching && key === openYear;
        return (
          '<button type="button" class="bs-year-tab' + (on ? " is-active" : "") +
          '" data-block-year="' + escapeHtml(key) + '" aria-pressed="' + on + '">' +
          escapeHtml(key) + " <span>· " + groups[key].length + " block" +
          (groups[key].length === 1 ? "" : "s") + "</span></button>"
        );
      }).join("") +
      "</div>";

    groupsEl.innerHTML =
      tabs +
      (searching
        ? yearKeys.map(function (key) {
            return yearSectionHtml(key, groups[key], true);
          }).join("")
        : yearSectionHtml(openYear, groups[openYear], false));

    placeOpenBlock();

    groupsEl.querySelectorAll("[data-open-block]").forEach(function (card) {
      card.addEventListener("click", function () {
        const id = card.getAttribute("data-open-block");
        openBlockId = openBlockId === id ? "" : id;
        renderBlocks(blocksCache);
        const open = groupsEl.querySelector(".bs-card-open");
        if (open) open.scrollIntoView({ block: "nearest", behavior: "smooth" });
      });
    });
    const closeBtn = groupsEl.querySelector("[data-close-block]");
    if (closeBtn) {
      closeBtn.addEventListener("click", function () {
        openBlockId = "";
        renderBlocks(blocksCache);
      });
    }

    groupsEl.querySelectorAll("[data-block-year]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        openYear = btn.getAttribute("data-block-year");
        openBlockId = "";
        const q = byId("filter-q");
        if (q.value.trim()) {
          q.value = "";
          loadBlockSubjects();
        } else {
          renderBlocks(blocksCache);
        }
      });
    });

    groupsEl.querySelectorAll(".bs-row").forEach(function (row) {
      row.addEventListener("click", function () {
        openDetail(row.getAttribute("data-block-id"), row.getAttribute("data-subject-id"));
      });
    });
    groupsEl.querySelectorAll(".view-block-students").forEach(function (btn) {
      btn.addEventListener("click", function () {
        openBlockStudents(btn.getAttribute("data-block-id"));
      });
    });
  }

  function queryString() {
    const params = new URLSearchParams();
    const dept = byId("filter-departmentId").value;
    const yearEl = byId("filter-yearLevel");
    const year = yearEl ? yearEl.value : "";
    const q = byId("filter-q").value.trim();
    if (!isDepartmentScoped && dept) params.set("departmentId", dept);
    if (year) params.set("yearLevel", year);
    if (q) params.set("q", q);
    const s = params.toString();
    return s ? "?" + s : "";
  }

  async function loadDepartments() {
    if (isDepartmentScoped) return;
    try {
      const res = await Api.api("/departments/index.php");
      const select = byId("filter-departmentId");
      (res.data.departments || []).forEach(function (d) {
        const opt = document.createElement("option");
        opt.value = d.uid;
        opt.textContent = d.name;
        select.appendChild(opt);
      });
    } catch (err) {
      /* optional for Dean */
    }
  }

  // Dashboard "Open" on "… class block with no timetable yet" links here with
  // ?noTimetable=<year level>: list those blocks and say what it means.
  const noTimetableYear = new URLSearchParams(window.location.search).get("noTimetable");
  if (noTimetableYear && !embedded) openYear = noTimetableYear;

  function renderNoTimetable() {
    const panel = byId("no-timetable");
    if (!panel || !noTimetableYear || embedded) return;
    const missing = blocksCache.filter(function (block) {
      return (block.yearLevel || "") === noTimetableYear &&
        Number(block.scheduleCount || 0) === 0 &&
        String(block.name || "").indexOf("Custom — ") !== 0;
    });
    byId("nt-title").textContent = missing.length
      ? noTimetableYear + ": " + missing.length + " class block" + (missing.length === 1 ? "" : "s") + " with no timetable"
      : "Every " + noTimetableYear + " class block has a timetable";
    byId("nt-sub").textContent = missing.length
      ? termLabel + " · these blocks have no scheduled classes yet."
      : termLabel + " · nothing to do here. The dashboard warning will clear when you reload it.";
    byId("nt-list").innerHTML = missing.map(function (block) {
      const students = Number(block.populationCount || 0);
      return (
        '<li class="nt-item">' +
        '<span class="nt-name">' + escapeHtml(block.name || "Block") + "</span>" +
        '<span class="nt-meta">' + escapeHtml((block.studentType || "Regular") + " · " + students + " student" + (students === 1 ? "" : "s")) + "</span>" +
        '<span class="nt-badge">No timetable</span>' +
        "</li>"
      );
    }).join("");
    byId("nt-list").hidden = !missing.length;
    panel.querySelector(".nt-explain").hidden = !missing.length;
    panel.hidden = false;
  }

  async function loadBlockSubjects() {
    hideError();
    try {
      const res = await Api.api("/class-blocks/subjects.php" + queryString());
      const term = res.data && res.data.term;
      termLabel = (term && (term.label || term.semester)) || "Current term";
      termLabelEl.textContent = termLabel;
      renderBlocks((res.data && res.data.blocks) || []);
      renderNoTimetable();
    } catch (err) {
      showError(err.message || "Unable to load block subjects.");
      renderBlocks([]);
    }
  }

  byId("filter-form").addEventListener("submit", function (e) {
    e.preventDefault();
    loadBlockSubjects();
  });

  byId("subject-detail-download").addEventListener("click", downloadRosterCsv);
  byId("subject-detail-close").addEventListener("click", closeDetail);
  modal.addEventListener("click", function (e) {
    if (e.target === modal) closeDetail();
  });

  if (embedded) {
    // Blocks may have been created or removed on the other tabs since the last load.
    const tab = document.querySelector('.module-tab[data-pane="subject"]');
    if (tab) tab.addEventListener("click", loadBlockSubjects);
  }

  await loadDepartments();
  await loadBlockSubjects();
})();
