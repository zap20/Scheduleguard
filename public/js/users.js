(function () {
  "use strict";

  const Att = window.ScheduleGuardAttendance;
  const Api = window.ScheduleGuardApi;

  let roles = [];
  let filterRoles = [];
  let managesAll = false;
  let usersById = {};
  let editingUid = null;
  let currentUser = null;

  const alertEl = document.getElementById("users-alert");
  const successEl = document.getElementById("users-success");
  const searchEl = document.getElementById("dept-user-q");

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

  function initials(name) {
    const parts = String(name || "").trim().split(/\s+/);
    return ((parts[0] || "").charAt(0) + (parts.length > 1 ? parts[parts.length - 1].charAt(0) : "")).toUpperCase();
  }

  // Active / Inactive as a switch. You can't switch off your own account.
  function statusToggle(u) {
    const on = u.status === "Active";
    const self = currentUser && u.uid === currentUser.uid;
    return (
      '<label class="du-status"' + (self ? ' title="You cannot deactivate your own account."' : "") + ">" +
      '<input type="checkbox" role="switch" class="fac-switch" data-status-uid="' + escapeHtml(u.uid) + '"' +
      (on ? " checked" : "") + (self ? " disabled" : "") +
      ' aria-label="' + escapeHtml(u.fullName) + ' active" />' +
      '<span class="dpt-badge' + (on ? "" : " dpt-badge--off") + '">' + (on ? "Active" : "Inactive") + "</span>" +
      "</label>"
    );
  }

  function roleDetails(row) {
    if (row.role === "Faculty") {
      const emp = row.employmentType === "PartTime" ? "Part-time" : "Regular";
      const min = row.minLoad != null ? row.minLoad : emp === "Part-time" ? 3 : 8;
      return emp + " · min " + min;
    }
    if (row.role === "Student") {
      return (
        (row.yearLevel || "—") +
        " · " +
        (row.studentType || "Regular")
      );
    }
    return "—";
  }

  function syncRoleFields() {
    const role = document.getElementById("form-role").value;
    document.getElementById("faculty-fields").hidden = role !== "Faculty";
    document.getElementById("student-fields").hidden = role !== "Student";
    document.getElementById("form-employmentType").required = role === "Faculty";
    document.getElementById("form-yearLevel").required = role === "Student";
    document.getElementById("form-studentType").required = role === "Student";
  }

  function fillRoleSelects() {
    const formRole = document.getElementById("form-role");
    formRole.innerHTML = "";
    roles.forEach(function (role) {
      const opt = document.createElement("option");
      opt.value = role;
      opt.textContent = role;
      formRole.appendChild(opt);
    });
  }

  function ensureFormRoleOption(role) {
    const formRole = document.getElementById("form-role");
    if (!role) return;
    for (let i = 0; i < formRole.options.length; i += 1) {
      if (formRole.options[i].value === role) return;
    }
    const opt = document.createElement("option");
    opt.value = role;
    opt.textContent = role;
    formRole.appendChild(opt);
  }

  function lockDepartmentField() {
    const select = document.getElementById("form-departmentId");
    if (!select) return;
    if (managesAll) {
      select.disabled = false;
      return;
    }
    if (currentUser && currentUser.departmentId) {
      select.value = currentUser.departmentId;
    }
    select.disabled = true;
  }

  const ROLE_ORDER = ["Dean", "ProgramHead", "Faculty", "HR", "Checker"];
  const ROLE_LABEL = { ProgramHead: "Program Head" };
  let departments = [];

  function actionsHtml(row) {
    return (
      (row.role === "Faculty" && row.schoolId
        ? '<button type="button" class="btn btn-secondary btn-small" data-qr="' + escapeHtml(row.uid) + '">QR</button>'
        : "") +
      '<button type="button" class="btn btn-secondary btn-small" data-edit="' + escapeHtml(row.uid) + '">Edit</button>'
    );
  }

  function bindActions(container) {
    container.querySelectorAll("[data-edit]").forEach(function (btn) {
      btn.addEventListener("click", function () { openEdit(btn.getAttribute("data-edit")); });
    });
    container.querySelectorAll("[data-status-uid]").forEach(function (box) {
      box.addEventListener("change", function () { setUserStatus(box); });
    });
    container.querySelectorAll("[data-qr]").forEach(function (btn) {
      btn.addEventListener("click", function () { openFacultyQr(btn.getAttribute("data-qr")); });
    });
  }

  // Everyone but students: one card per department; the selected card's people
  // are listed under the cards.
  let deptGroups = {};
  let deptOrder = [];
  let selectedDept = null;
  let searchQ = "";
  let empFilter = "";

  // Full-time / part-time filter: only faculty of that employment type.
  function matchesEmployment(u) {
    if (!empFilter) return true;
    if (u.role !== "Faculty") return false;
    return (u.employmentType === "PartTime" ? "PartTime" : "Regular") === empFilter;
  }

  function filterLabel() {
    const bits = [];
    if (empFilter) bits.push(empFilter === "PartTime" ? "part-time faculty" : "full-time faculty");
    if (searchQ) bits.push("matching “" + searchEl.value.trim() + "”");
    return bits.join(" ");
  }

  function matches(u) {
    if (!matchesEmployment(u)) return false;
    if (!searchQ) return true;
    return [u.fullName, u.email, u.schoolId].some(function (v) {
      return String(v || "").toLowerCase().indexOf(searchQ) !== -1;
    });
  }

  function userRowHtml(u) {
    return (
      '<li class="du-row' + (u.status === "Active" ? "" : " is-off") + '">' +
      '<span class="user-avatar" aria-hidden="true">' + escapeHtml(initials(u.fullName)) + "</span>" +
      '<div class="du-row__who"><span class="du-row__name">' + escapeHtml(u.fullName) + "</span>" +
      '<span class="du-row__mail">' + escapeHtml(u.email) + "</span></div>" +
      '<span class="du-row__id">' + escapeHtml(u.schoolId || "—") + "</span>" +
      '<span class="role-pill role-pill--' + escapeHtml(String(u.role || "").toLowerCase()) + '">' +
      escapeHtml(ROLE_LABEL[u.role] || u.role) + "</span>" +
      statusToggle(u) +
      '<span class="du-row__actions">' + actionsHtml(u) + "</span>" +
      "</li>"
    );
  }

  function renderDeptUsers() {
    const wrap = document.getElementById("dept-users");
    const hits = {};
    deptOrder.forEach(function (d) { hits[d.uid] = deptGroups[d.uid].filter(matches); });
    const filtering = !!(searchQ || empFilter);
    const visible = deptOrder.filter(function (d) { return !filtering || hits[d.uid].length; });
    if (selectedDept === null || !visible.some(function (d) { return d.uid === selectedDept; })) {
      selectedDept = visible.length ? visible[0].uid : null;
    }
    wrap.innerHTML = visible.map(function (d) {
      const list = hits[d.uid];
      const counts = {};
      list.forEach(function (u) { counts[u.role] = (counts[u.role] || 0) + 1; });
      const on = d.uid === selectedDept;
      return (
        '<button type="button" class="du-card' + (on ? " is-active" : "") +
        '" data-dept-card="' + escapeHtml(d.uid) + '" aria-pressed="' + on + '">' +
        '<span class="du-card__top"><span class="du-card__name">' + escapeHtml(d.name) + "</span>" +
        '<span class="du-card__count">' + list.length + "</span></span>" +
        '<span class="du-card__roles">' +
        ROLE_ORDER.filter(function (r) { return counts[r]; }).map(function (r) {
          return '<span class="du-chip">' + counts[r] + " " + escapeHtml(ROLE_LABEL[r] || r) + "</span>";
        }).join("") +
        "</span>" +
        (d.inactive ? '<span class="du-tag">Inactive department</span>' : "") +
        "</button>"
      );
    }).join("");
    wrap.querySelectorAll("[data-dept-card]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        selectedDept = btn.getAttribute("data-dept-card");
        renderDeptUsers();
      });
    });

    const none = document.getElementById("dept-user-none");
    const panel = document.getElementById("dept-user-list");
    const dept = visible.find(function (d) { return d.uid === selectedDept; });
    none.hidden = true;
    panel.hidden = !dept && !filtering;
    if (!dept) {
      document.getElementById("dept-user-title").textContent = filtering ? "No matches" : "";
      document.getElementById("dept-user-rows").innerHTML = "";
      if (filtering) {
        none.textContent = "No " + (empFilter ? filterLabel() : "staff or faculty " + filterLabel()) + ".";
        none.hidden = false;
      }
      return;
    }
    const list = hits[dept.uid].slice().sort(function (a, b) {
      const r = ROLE_ORDER.indexOf(a.role) - ROLE_ORDER.indexOf(b.role);
      return r !== 0 ? r : String(a.fullName).localeCompare(String(b.fullName));
    });
    document.getElementById("dept-user-title").textContent =
      dept.name + " · " + list.length + (list.length === 1 ? " person" : " people") +
      (filtering ? " · " + filterLabel() : "");
    const rows = document.getElementById("dept-user-rows");
    rows.innerHTML = list.map(userRowHtml).join("");
    bindActions(rows);
  }

  async function loadDeptUsers() {
    const result = await Api.api("/users/list.php?excludeStudents=1&page=1&pageSize=500");
    const users = result.data.users || [];
    if (result.data.roles) {
      roles = result.data.roles;
      filterRoles = result.data.filterRoles || result.data.roles;
      managesAll = !!result.data.managesAll;
      fillRoleSelects();
    }
    document.getElementById("staff-count").textContent = String(users.length);
    document.getElementById("dept-users-empty").hidden = users.length > 0;

    deptGroups = {};
    users.forEach(function (u) {
      usersById[u.uid] = u;
      const key = u.departmentId || "";
      (deptGroups[key] = deptGroups[key] || []).push(u);
    });
    deptOrder = departments
      .filter(function (d) { return deptGroups[d.uid]; })
      .map(function (d) { return { uid: d.uid, name: d.name, inactive: d.status === "Inactive" }; });
    Object.keys(deptGroups).forEach(function (key) {
      if (key && !deptOrder.some(function (d) { return d.uid === key; })) {
        deptOrder.push({ uid: key, name: deptGroups[key][0].departmentName || "Department", inactive: false });
      }
    });
    if (deptGroups[""]) deptOrder.push({ uid: "", name: "No department", inactive: false });
    renderDeptUsers();
  }

  function openFacultyQr(uid) {
    const row = usersById[uid];
    if (!row || !row.schoolId) return;
    const payload = String(row.schoolId).trim();
    document.getElementById("faculty-qr-title").textContent =
      "Faculty QR · " + (row.fullName || row.schoolId);
    document.getElementById("faculty-qr-payload").textContent = payload;
    const host = document.getElementById("faculty-qr-code");
    host.innerHTML = "";
    if (typeof QRCode === "undefined") {
      host.textContent = "QR library failed to load. Payload: " + payload;
    } else {
      new QRCode(host, {
        text: payload,
        width: 220,
        height: 220,
        correctLevel: QRCode.CorrectLevel.M,
      });
    }
    document.getElementById("faculty-qr-modal").hidden = false;
  }

  function closeFacultyQr() {
    document.getElementById("faculty-qr-modal").hidden = true;
    document.getElementById("faculty-qr-code").innerHTML = "";
  }

  async function loadUsers() {
    hideMessages();
    await loadDeptUsers();
  }

  async function loadDepartments() {
    const result = await Api.api("/departments/index.php");
    departments = result.data.departments || [];
    const select = document.getElementById("form-departmentId");
    (result.data.departments || []).forEach(function (dept) {
      const opt = document.createElement("option");
      opt.value = dept.uid;
      opt.textContent = dept.name;
      select.appendChild(opt);
    });
  }

  function openModal(isCreate) {
    document.getElementById("user-modal").hidden = false;
    document.getElementById("user-modal-title").textContent = isCreate
      ? "Create user"
      : "Edit user";
    document.getElementById("user-modal-sub").textContent = isCreate
      ? "Password is required for new accounts."
      : "Leave password blank to keep the current password. Role changes apply on the user’s next request.";
    document.getElementById("password-hint").textContent = isCreate
      ? "(required)"
      : "(optional)";
    document.getElementById("form-password").required = isCreate;
  }

  function closeModal() {
    document.getElementById("user-modal").hidden = true;
    editingUid = null;
  }

  function openCreate() {
    editingUid = null;
    document.getElementById("user-form").reset();
    document.getElementById("form-uid").value = "";
    document.getElementById("form-status").value = "Active";
    document.getElementById("form-employmentType").value = "Regular";
    document.getElementById("form-yearLevel").value = "1st Year";
    document.getElementById("form-studentType").value = "Regular";
    if (roles.length) {
      document.getElementById("form-role").value = roles[0];
    }
    document.getElementById("form-role").disabled = false;
    lockDepartmentField();
    syncRoleFields();
    openModal(true);
  }

  function openEdit(uid) {
    const row = usersById[uid];
    if (!row) return;
    editingUid = uid;
    ensureFormRoleOption(row.role);
    document.getElementById("form-uid").value = row.uid;
    document.getElementById("form-firstName").value = row.firstName;
    document.getElementById("form-lastName").value = row.lastName;
    document.getElementById("form-schoolId").value = row.schoolId || "";
    document.getElementById("form-email").value = row.email;
    document.getElementById("form-role").value = row.role;
    document.getElementById("form-role").disabled =
      !managesAll && currentUser && row.uid === currentUser.uid;
    document.getElementById("form-departmentId").value = row.departmentId || "";
    lockDepartmentField();
    document.getElementById("form-phoneNumber").value = row.phoneNumber || "";
    document.getElementById("form-status").value = row.status;
    document.getElementById("form-employmentType").value =
      row.employmentType || "Regular";
    document.getElementById("form-yearLevel").value = row.yearLevel || "1st Year";
    document.getElementById("form-studentType").value = row.studentType || "Regular";
    document.getElementById("form-password").value = "";
    syncRoleFields();
    openModal(false);
  }

  async function setUserStatus(box) {
    const uid = box.getAttribute("data-status-uid");
    const row = usersById[uid];
    if (!row) return;
    const status = box.checked ? "Active" : "Inactive";
    if (
      status === "Inactive" &&
      !window.confirm(
        "Deactivate " + row.fullName + "? Historical records stay intact; they will not be able to sign in."
      )
    ) {
      box.checked = true;
      return;
    }
    hideMessages();
    box.disabled = true;
    try {
      await Api.api("/users/update.php", {
        method: "POST",
        body: JSON.stringify({ uid: uid, status: status }),
      });
      showSuccess(row.fullName + (status === "Active" ? " is active again." : " is now inactive."));
      await loadUsers();
    } catch (err) {
      box.checked = !box.checked;
      box.disabled = false;
      showError(err.message || "Unable to change the status.");
    }
  }

  searchEl.addEventListener("input", function () {
    searchQ = searchEl.value.trim().toLowerCase();
    renderDeptUsers();
  });

  document.getElementById("dept-user-emp").addEventListener("change", function (e) {
    empFilter = e.target.value;
    renderDeptUsers();
  });

  document.getElementById("create-btn").addEventListener("click", openCreate);
  document.getElementById("user-cancel").addEventListener("click", closeModal);
  document.getElementById("faculty-qr-close").addEventListener("click", closeFacultyQr);
  document.getElementById("faculty-qr-modal").addEventListener("click", function (e) {
    if (e.target === document.getElementById("faculty-qr-modal")) closeFacultyQr();
  });
  document.getElementById("faculty-qr-print").addEventListener("click", function () {
    const title = document.getElementById("faculty-qr-title").textContent;
    const payload = document.getElementById("faculty-qr-payload").textContent;
    const qrHtml = document.getElementById("faculty-qr-code").innerHTML;
    const w = window.open("", "_blank", "noopener,noreferrer,width=480,height=640");
    if (!w) return;
    w.document.write(
      "<!DOCTYPE html><html><head><title>" +
        escapeHtml(title) +
        "</title><style>body{font-family:system-ui,sans-serif;text-align:center;padding:24px}" +
        "code{word-break:break-all}</style></head><body>" +
        "<h1>" +
        escapeHtml(title) +
        "</h1><div>" +
        qrHtml +
        "</div><p><code>" +
        escapeHtml(payload) +
        "</code></p>" +
        "<script>window.onload=function(){window.print();}<\\/script>" +
        "</body></html>"
    );
    w.document.close();
  });

  document.getElementById("user-form").addEventListener("submit", async function (event) {
    event.preventDefault();
    hideMessages();
    const submitBtn = document.getElementById("user-submit");
    submitBtn.disabled = true;

    const payload = {
      firstName: document.getElementById("form-firstName").value.trim(),
      lastName: document.getElementById("form-lastName").value.trim(),
      schoolId: document.getElementById("form-schoolId").value.trim(),
      email: document.getElementById("form-email").value.trim(),
      role: document.getElementById("form-role").value,
      departmentId: document.getElementById("form-departmentId").value,
      phoneNumber: document.getElementById("form-phoneNumber").value.trim(),
      status: document.getElementById("form-status").value,
      password: document.getElementById("form-password").value,
    };
    if (payload.role === "Faculty") {
      payload.employmentType = document.getElementById("form-employmentType").value;
    }
    if (payload.role === "Student") {
      payload.yearLevel = document.getElementById("form-yearLevel").value;
      payload.studentType = document.getElementById("form-studentType").value;
    }

    try {
      if (editingUid) {
        payload.uid = editingUid;
        if (!payload.password) {
          delete payload.password;
        }
        const result = await Api.api("/users/update.php", {
          method: "POST",
          body: JSON.stringify(payload),
        });
        let msg = "User updated.";
        if (result.data.roleChanged) {
          msg +=
            " Role changed from " +
            result.data.previousRole +
            " to " +
            result.data.user.role +
            ".";
        }
        showSuccess(msg);
      } else {
        await Api.api("/users/create.php", {
          method: "POST",
          body: JSON.stringify(payload),
        });
        showSuccess("User created.");
      }
      closeModal();
      await loadUsers();
    } catch (err) {
      showError(err.message || "Save failed.");
    } finally {
      submitBtn.disabled = false;
    }
  });

  document.getElementById("form-role").addEventListener("change", syncRoleFields);

  (async function boot() {
    currentUser = await Att.requireRole(["Dean", "HR"]);
    if (!currentUser) return;

    document.getElementById("user-label").textContent =
      currentUser.firstName + " " + currentUser.lastName + " (" + currentUser.role + ")";
    const sub = document.querySelector(".panel-sub");
    if (sub && currentUser.role === "HR") {
      sub.textContent =
        "HR can create and manage all campus accounts, including Dean, HR, and Checker.";
    } else if (sub) {
      sub.textContent =
        "Manage Faculty, Program Head, and Student accounts in your department. Only HR can create Dean, HR, or Checker users.";
    }
    Att.bindLogout(document.getElementById("logout-btn"));

    try {
      await loadDepartments();
      await loadUsers();
    } catch (err) {
      showError(err.message || "Unable to initialize user management.");
    }
  })();
})();
