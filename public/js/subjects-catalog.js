(async function () {
  "use strict";

  const Att = window.ScheduleGuardAttendance;
  const Api = window.ScheduleGuardApi;
  const user = await Att.requireRole(["Dean", "ProgramHead"]);
  if (!user) return;

  const isDepartmentScoped = user.role === "ProgramHead";
  let blocksCache = [];
  let termLabel = "Current term";

  document.getElementById("user-label").textContent =
    user.firstName + " " + user.lastName + " (" + user.role + ")";
  Att.bindLogout(document.getElementById("logout-btn"));

  if (isDepartmentScoped) {
    document.getElementById("department-filter-wrap").hidden = true;
  }

  const alertEl = document.getElementById("subjects-alert");
  const groupsEl = document.getElementById("block-groups");
  const emptyEl = document.getElementById("subjects-empty");
  const offeringCountEl = document.getElementById("offering-count");
  const termLabelEl = document.getElementById("term-label");
  const modal = document.getElementById("subject-detail-modal");
  const detailTitle = document.getElementById("subject-detail-title");
  const detailSub = document.getElementById("subject-detail-sub");
  const detailDl = document.getElementById("subject-detail-dl");
  const detailMeetingsWrap = document.getElementById("subject-detail-meetings-wrap");
  const detailMeetingsBody = document.getElementById("subject-detail-meetings");
  const detailStudentsEl = document.getElementById("subject-detail-students");
  const detailStudentsEmpty = document.getElementById("subject-detail-students-empty");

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

  function subjectCardHtml(subject, block) {
    const population = blockPopulation(block);
    const capClass = window.ScheduleGrid.blockCapacityCardClass(
      population,
      block.capacityStatus
    );
    const title = (subject.subjectTitle || "").trim() || "No title";
    const type = subject.subjectType === "MINOR" ? "Minor" : "Major";

    return (
      '<button type="button" class="schedule-pick-card' +
      (capClass ? " " + capClass : "") +
      '" data-block-id="' +
      escapeHtml(block.uid) +
      '" data-subject-id="' +
      escapeHtml(subject.subjectId) +
      '">' +
      '<span class="schedule-pick-card__eyebrow">' +
      escapeHtml(block.name) +
      "</span>" +
      '<span class="schedule-pick-card__title">' +
      escapeHtml(subject.subjectCode) +
      "</span>" +
      '<span class="schedule-pick-card__stat">' +
      escapeHtml(title) +
      "<br>Type: " +
      escapeHtml(type) +
      "<br>Instructor: " +
      escapeHtml(subject.instructor || "TBF") +
      "<br>Hours: " +
      escapeHtml(subject.sessionSummary || "—") +
      " · Units: " +
      escapeHtml(String(subject.units)) +
      "<br>Population: " +
      escapeHtml(populationRatio(block)) +
      "</span>" +
      '<span class="schedule-pick-card__cta">View details →</span>' +
      "</button>"
    );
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

  function renderBlocks(blocks) {
    blocksCache = blocks || [];
    const offeringTotal = blocksCache.reduce(function (sum, block) {
      return sum + (block.subjects || []).length;
    }, 0);
    offeringCountEl.textContent = String(offeringTotal);
    groupsEl.innerHTML = "";

    if (!blocksCache.length || offeringTotal === 0) {
      emptyEl.hidden = false;
      return;
    }
    emptyEl.hidden = true;

    const groups = {};
    blocksCache.forEach(function (block) {
      if (!(block.subjects || []).length) {
        return;
      }
      const key = block.yearLevel || "Other";
      if (!groups[key]) groups[key] = [];
      groups[key].push(block);
    });

    groupsEl.innerHTML = Object.keys(groups)
      .sort(compareYearLevels)
      .map(function (yearKey) {
        const blocksInYear = groups[yearKey].slice().sort(compareBlockCards);
        const blockSections = blocksInYear
          .map(function (block) {
            const cards = (block.subjects || [])
              .slice()
              .sort(function (a, b) {
                return compareCardLabels(a.subjectCode, b.subjectCode);
              })
              .map(function (subject) {
                return subjectCardHtml(subject, block);
              })
              .join("");
            return (
              '<div class="panel-head" style="margin:0.65rem 0 0.35rem;padding:0;align-items:center">' +
              '<h4 class="room-grid-section__label" style="margin:0">' +
              escapeHtml(block.name) +
              " · " +
              escapeHtml(populationRatio(block)) +
              " · " +
              (block.subjects || []).length +
              " subject" +
              ((block.subjects || []).length === 1 ? "" : "s") +
              "</h4>" +
              '<button type="button" class="btn btn-secondary view-block-students" data-block-id="' +
              escapeHtml(block.uid) +
              '" style="width:auto;min-width:0">Students</button>' +
              "</div>" +
              '<div class="schedule-card-grid">' +
              cards +
              "</div>"
            );
          })
          .join("");

        return (
          '<section class="room-grid-section">' +
          '<h3 class="room-grid-section__label">' +
          escapeHtml(yearKey) +
          " · " +
          blocksInYear.length +
          " block" +
          (blocksInYear.length === 1 ? "" : "s") +
          "</h3>" +
          blockSections +
          "</section>"
        );
      })
      .join("");

    groupsEl.querySelectorAll(".schedule-pick-card").forEach(function (btn) {
      btn.addEventListener("click", function () {
        openDetail(btn.getAttribute("data-block-id"), btn.getAttribute("data-subject-id"));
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
    const dept = document.getElementById("filter-departmentId").value;
    const year = document.getElementById("filter-yearLevel").value;
    const q = document.getElementById("filter-q").value.trim();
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
      const select = document.getElementById("filter-departmentId");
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

  async function loadBlockSubjects() {
    hideError();
    try {
      const res = await Api.api("/class-blocks/subjects.php" + queryString());
      const term = res.data && res.data.term;
      termLabel = (term && (term.label || term.semester)) || "Current term";
      termLabelEl.textContent = termLabel;
      renderBlocks((res.data && res.data.blocks) || []);
    } catch (err) {
      showError(err.message || "Unable to load block subjects.");
      renderBlocks([]);
    }
  }

  document.getElementById("filter-form").addEventListener("submit", function (e) {
    e.preventDefault();
    loadBlockSubjects();
  });

  document.getElementById("subject-detail-download").addEventListener("click", downloadRosterCsv);
  document.getElementById("subject-detail-close").addEventListener("click", closeDetail);
  modal.addEventListener("click", function (e) {
    if (e.target === modal) closeDetail();
  });

  await loadDepartments();
  await loadBlockSubjects();
})();
