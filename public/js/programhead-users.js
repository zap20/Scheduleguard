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

  function renderFaculty(rows) {
    document.getElementById("faculty-count").textContent = String(rows.length);
    if (!rows.length) {
      facultyBody.innerHTML = "";
      facultyEmpty.hidden = false;
      return;
    }
    facultyEmpty.hidden = true;
    facultyBody.innerHTML = rows
      .map(function (row) {
        function check(field, checked) {
          return (
            '<label class="check-row" style="margin:0">' +
            '<input type="checkbox" data-faculty-id="' +
            escapeHtml(row.uid) +
            '" data-flag="' +
            field +
            '"' +
            (checked ? " checked" : "") +
            (row.status !== "Active" ? " disabled" : "") +
            " /> Enable</label>"
          );
        }
        return (
          "<tr>" +
          '<td class="cell-strong">' +
          escapeHtml(row.fullName) +
          '<div class="cell-muted">' +
          escapeHtml(row.email) +
          "</div></td>" +
          "<td>" +
          escapeHtml(row.status) +
          "</td>" +
          "<td>" +
          check("evaluatorCanAddStudent", row.evaluatorCanAddStudent) +
          "</td>" +
          "<td>" +
          check("evaluatorCanEvaluate", row.evaluatorCanEvaluate) +
          "</td>" +
          "<td>" +
          check("evaluatorCanAssignBlock", row.evaluatorCanAssignBlock) +
          "</td>" +
          "<td>" +
          check("evaluatorCanAssignIrregular", row.evaluatorCanAssignIrregular) +
          "</td>" +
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

  async function loadFaculty() {
    const res = await Api.api("/faculty/evaluators.php");
    facultyCache = res.data.faculty || [];
    renderFaculty(facultyCache);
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
