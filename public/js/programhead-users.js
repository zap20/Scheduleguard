(async function () {
  "use strict";

  const Att = window.ScheduleGuardAttendance;
  const Api = window.ScheduleGuardApi;

  const user = await Att.requireRole(["ProgramHead", "Faculty"]);
  if (!user) return;

  document.getElementById("user-label").textContent =
    user.firstName + " " + user.lastName;
  Att.bindLogout(document.getElementById("logout-btn"));

  const facultyPanel = document.getElementById("faculty-panel");
  const addStudentForm = document.getElementById("add-student-form");
  const addStudentSection = addStudentForm ? addStudentForm.closest(".panel") : null;
  const studentAlert = document.getElementById("student-alert");
  const studentSuccess = document.getElementById("student-success");
  const facultyAlert = document.getElementById("faculty-alert");
  const facultySuccess = document.getElementById("faculty-success");
  const facultyBody = document.getElementById("faculty-body");
  const facultyEmpty = document.getElementById("faculty-empty");

  let canAddStudent = user.role === "ProgramHead";
  let canManageFaculty = user.role === "ProgramHead";
  try {
    const me = await Api.api("/auth/me.php");
    const ev = (me.data.user && me.data.user.evaluator) || {};
    if (user.role === "Faculty") {
      canAddStudent = !!ev.evaluatorCanAddStudent;
      canManageFaculty = false;
    }
  } catch (err) {
    /* use role defaults */
  }

  if (!canAddStudent && !canManageFaculty) {
    window.location.href = "app.html";
    return;
  }

  if (addStudentSection) addStudentSection.hidden = !canAddStudent;
  if (facultyPanel) facultyPanel.hidden = !canManageFaculty;

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function showStudentError(message) {
    studentSuccess.classList.remove("show");
    studentAlert.textContent = message;
    studentAlert.classList.add("show");
  }

  function showStudentSuccess(message) {
    studentAlert.classList.remove("show");
    studentSuccess.textContent = message;
    studentSuccess.classList.add("show");
  }

  function showFacultyError(message) {
    facultySuccess.classList.remove("show");
    facultyAlert.textContent = message;
    facultyAlert.classList.add("show");
  }

  function showFacultySuccess(message) {
    facultyAlert.classList.remove("show");
    facultySuccess.textContent = message;
    facultySuccess.classList.add("show");
  }

  function rowName(uid, rows) {
    const hit = rows.find(function (r) {
      return String(r.uid) === String(uid);
    });
    return hit ? hit.fullName : "";
  }

  let facultyCache = [];
  let facultyQuery = "";
  let facultyFilter = "all";

  const FLAGS = [
    ["evaluatorCanAddStudent", "Add student"],
    ["evaluatorCanEvaluate", "Evaluate"],
    ["evaluatorCanAssignBlock", "Assign block"],
    ["evaluatorCanAssignIrregular", "Irregular schedule"],
  ];

  const searchInput = document.getElementById("faculty-q");
  const searchClear = document.getElementById("faculty-q-clear");
  const resultEl = document.getElementById("faculty-result");
  const noMatchEl = document.getElementById("faculty-nomatch");

  function hasAccess(row) {
    return FLAGS.some(function (f) { return !!row[f[0]]; });
  }

  function initials(name) {
    const parts = String(name || "").trim().split(/\s+/);
    return ((parts[0] || "").charAt(0) + (parts.length > 1 ? parts[parts.length - 1].charAt(0) : "")).toUpperCase();
  }

  function matchesQuery(row, q) {
    if (!q) return true;
    const name = String(row.fullName || "").toLowerCase();
    const email = String(row.email || "").toLowerCase();
    return q.split(/\s+/).every(function (word) {
      return name.indexOf(word) !== -1 || email.indexOf(word) !== -1;
    });
  }

  function updateCounts() {
    document.getElementById("faculty-count").textContent = String(facultyCache.length);
    document.getElementById("faculty-access-count").textContent = String(facultyCache.filter(hasAccess).length);
  }

  function renderFaculty() {
    updateCounts();
    const q = facultyQuery.trim().toLowerCase();
    searchClear.hidden = facultyQuery === "";
    document.querySelectorAll("[data-fac-filter]").forEach(function (btn) {
      btn.setAttribute("aria-pressed", btn.getAttribute("data-fac-filter") === facultyFilter ? "true" : "false");
    });

    if (!facultyCache.length) {
      facultyBody.innerHTML = "";
      facultyEmpty.hidden = false;
      noMatchEl.hidden = true;
      resultEl.textContent = "";
      return;
    }
    facultyEmpty.hidden = true;

    const rows = facultyCache.filter(function (row) {
      if (!matchesQuery(row, q)) return false;
      if (facultyFilter === "access") return hasAccess(row);
      if (facultyFilter === "none") return !hasAccess(row);
      return true;
    });

    resultEl.textContent =
      "Showing " + rows.length + " of " + facultyCache.length + " faculty" +
      (q ? " for “" + facultyQuery.trim() + "”" : "");
    noMatchEl.hidden = rows.length > 0;
    document.getElementById("faculty-nomatch-title").textContent = q
      ? "No faculty match “" + facultyQuery.trim() + "”"
      : facultyFilter === "access"
        ? "No faculty have access yet"
        : "Every faculty member has some access";

    facultyBody.innerHTML = rows
      .map(function (row) {
        const active = row.status === "Active";
        const switches = FLAGS.map(function (f) {
          return (
            '<td class="fac-col-switch">' +
            '<input type="checkbox" role="switch" class="fac-switch" data-faculty-id="' + escapeHtml(row.uid) +
            '" data-flag="' + f[0] + '" aria-label="' + escapeHtml(f[1] + " for " + row.fullName) + '"' +
            (row[f[0]] ? " checked" : "") + (active ? "" : " disabled") + " />" +
            "</td>"
          );
        }).join("");
        return (
          "<tr>" +
          '<td><div class="fac-person">' +
          '<span class="fac-avatar" aria-hidden="true">' + escapeHtml(initials(row.fullName)) + "</span>" +
          '<div><div class="cell-strong">' + escapeHtml(row.fullName) + "</div>" +
          '<div class="cell-muted">' + escapeHtml(row.email) + "</div></div>" +
          "</div></td>" +
          '<td><span class="fac-status' + (active ? "" : " fac-status--off") + '">' + escapeHtml(row.status) + "</span></td>" +
          switches +
          "</tr>"
        );
      })
      .join("");

    facultyBody.querySelectorAll("input[type=checkbox][data-faculty-id]").forEach(function (box) {
      box.addEventListener("change", async function () {
        const facultyId = box.getAttribute("data-faculty-id");
        const tr = box.closest("tr");
        const payload = { facultyId: facultyId };
        tr.querySelectorAll("input[type=checkbox][data-flag]").forEach(function (el) {
          payload[el.getAttribute("data-flag")] = el.checked;
        });
        try {
          await Api.api("/faculty/evaluators.php", {
            method: "PATCH",
            body: JSON.stringify(payload),
          });
          const row = facultyCache.find(function (r) { return String(r.uid) === String(facultyId); });
          if (row) {
            FLAGS.forEach(function (f) { row[f[0]] = !!payload[f[0]]; });
          }
          updateCounts();
          showFacultySuccess(
            "Updated evaluator permissions for " +
              (rowName(facultyId, facultyCache) || "faculty") +
              "."
          );
        } catch (err) {
          box.checked = !box.checked;
          showFacultyError(err.message || "Unable to update permissions.");
        }
      });
    });
  }

  searchInput.addEventListener("input", function () {
    facultyQuery = searchInput.value;
    renderFaculty();
  });
  searchInput.addEventListener("keydown", function (e) {
    if (e.key === "Escape" && searchInput.value) {
      e.preventDefault();
      searchInput.value = "";
      facultyQuery = "";
      renderFaculty();
    }
  });
  function clearSearch() {
    searchInput.value = "";
    facultyQuery = "";
    facultyFilter = "all";
    renderFaculty();
    searchInput.focus();
  }
  searchClear.addEventListener("click", clearSearch);
  document.getElementById("faculty-nomatch-clear").addEventListener("click", clearSearch);
  document.querySelectorAll("[data-fac-filter]").forEach(function (btn) {
    btn.addEventListener("click", function () {
      facultyFilter = btn.getAttribute("data-fac-filter");
      renderFaculty();
    });
  });

  async function loadFaculty() {
    const res = await Api.api("/faculty/evaluators.php");
    facultyCache = res.data.faculty || [];
    renderFaculty();
  }

  if (addStudentForm) {
    addStudentForm.addEventListener("submit", async function (e) {
      e.preventDefault();
      studentAlert.classList.remove("show");
      studentSuccess.classList.remove("show");
      const btn = e.target.querySelector('button[type="submit"]');
      btn.disabled = true;
      try {
        const res = await Api.api("/students/create.php", {
          method: "POST",
          body: JSON.stringify({
            firstName: document.getElementById("stu-firstName").value.trim(),
            lastName: document.getElementById("stu-lastName").value.trim(),
            schoolId: document.getElementById("stu-schoolId").value.trim(),
            email: document.getElementById("stu-email").value.trim(),
            yearLevel: document.getElementById("stu-yearLevel").value,
            studentType: document.getElementById("stu-studentType").value,
            admissionType: document.getElementById("stu-admissionType").value,
            password: document.getElementById("stu-password").value,
          }),
        });
        const st = res.data.student;
        showStudentSuccess(
          'Created "' +
            (st.fullName || "student") +
            '" (' +
            (st.admissionType || "New") +
            "). Approve under Evaluation before assigning a block."
        );
        e.target.reset();
      } catch (err) {
        showStudentError(err.message || "Create student failed.");
      } finally {
        btn.disabled = false;
      }
    });
  }

  try {
    if (canManageFaculty) {
      await loadFaculty();
    }
  } catch (err) {
    if (facultyPanel) facultyPanel.hidden = true;
    showFacultyError(err.message || "Unable to load faculty list.");
  }
})();
