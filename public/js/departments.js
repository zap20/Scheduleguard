(async function () {
  "use strict";

  const Att = window.ScheduleGuardAttendance;
  const Api = window.ScheduleGuardApi;
  const user = await Att.requireRole(["HR"]);
  if (!user) return;

  document.getElementById("user-label").textContent = user.firstName + " " + user.lastName;
  Att.bindLogout(document.getElementById("logout-btn"));

  const cardsEl = document.getElementById("dept-cards");
  const emptyEl = document.getElementById("dept-empty");
  const alertEl = document.getElementById("dept-alert");
  const okEl = document.getElementById("dept-success");
  const addForm = document.getElementById("add-form");
  const newName = document.getElementById("new-name");

  let departments = [];
  let editing = ""; // uid of the card being renamed

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function showError(message) {
    okEl.classList.remove("show");
    alertEl.textContent = message;
    alertEl.classList.add("show");
  }

  function showOk(message) {
    alertEl.classList.remove("show");
    okEl.textContent = message;
    okEl.classList.add("show");
  }

  function count(n, one, many) {
    return '<li><strong>' + n + "</strong> " + (n === 1 ? one : many) + "</li>";
  }

  function cardHtml(d) {
    const active = d.status === "Active";
    const head = editing === d.uid
      ? '<form class="dpt-rename" data-rename="' + escapeHtml(d.uid) + '">' +
        '<label class="sr-only" for="rename-' + escapeHtml(d.uid) + '">Department name</label>' +
        '<input id="rename-' + escapeHtml(d.uid) + '" type="text" maxlength="150" value="' + escapeHtml(d.name) + '" />' +
        '<button class="btn" type="submit">Save</button>' +
        '<button class="btn btn-secondary" type="button" data-cancel>Cancel</button>' +
        "</form>"
      : '<h3 class="dpt-card__name">' + escapeHtml(d.name) + "</h3>" +
        '<button class="btn btn-secondary dpt-card__edit" type="button" data-edit="' + escapeHtml(d.uid) + '">Rename</button>';
    return (
      '<article class="dpt-card' + (active ? "" : " is-inactive") + '">' +
      '<div class="dpt-card__head">' + head + "</div>" +
      '<ul class="dpt-card__counts">' +
      count(d.facultyCount, "faculty", "faculty") +
      count(d.staffCount, "staff", "staff") +
      count(d.studentCount, "student", "students") +
      count(d.subjectCount, "subject", "subjects") +
      "</ul>" +
      '<label class="dpt-card__status">' +
      '<input type="checkbox" role="switch" class="fac-switch" data-status="' + escapeHtml(d.uid) + '"' +
      (active ? " checked" : "") + ' aria-label="' + escapeHtml(d.name) + ' active" />' +
      '<span class="dpt-badge' + (active ? "" : " dpt-badge--off") + '">' + (active ? "Active" : "Inactive") + "</span>" +
      "</label>" +
      "</article>"
    );
  }

  function render() {
    document.getElementById("dept-count").textContent = String(departments.length);
    document.getElementById("active-count").textContent = String(
      departments.filter(function (d) { return d.status === "Active"; }).length
    );
    emptyEl.hidden = departments.length > 0;
    cardsEl.innerHTML = departments.map(cardHtml).join("");

    cardsEl.querySelectorAll("[data-edit]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        editing = btn.getAttribute("data-edit");
        render();
        const input = cardsEl.querySelector(".dpt-rename input");
        if (input) { input.focus(); input.select(); }
      });
    });
    cardsEl.querySelectorAll("[data-cancel]").forEach(function (btn) {
      btn.addEventListener("click", function () { editing = ""; render(); });
    });
    cardsEl.querySelectorAll("[data-rename]").forEach(function (form) {
      form.addEventListener("submit", function (e) {
        e.preventDefault();
        save(form.getAttribute("data-rename"), { name: form.querySelector("input").value });
      });
    });
    cardsEl.querySelectorAll("[data-status]").forEach(function (box) {
      box.addEventListener("change", function () {
        save(box.getAttribute("data-status"), { status: box.checked ? "Active" : "Inactive" }, box);
      });
    });
  }

  async function load() {
    try {
      const res = await Api.api("/departments/manage.php");
      departments = res.data.departments || [];
      render();
    } catch (err) {
      showError(err.message || "Unable to load departments.");
    }
  }

  async function save(uid, changes, box) {
    try {
      const res = await Api.api("/departments/manage.php", {
        method: "PATCH",
        body: JSON.stringify(Object.assign({ uid: uid }, changes)),
      });
      const d = res.data.department;
      departments = departments.map(function (x) { return x.uid === uid ? d : x; });
      editing = "";
      render();
      showOk(changes.status
        ? d.name + " is now " + d.status.toLowerCase() + "."
        : "Renamed to " + d.name + ".");
    } catch (err) {
      if (box) box.checked = !box.checked;
      showError(err.message || "Unable to save the department.");
    }
  }

  addForm.addEventListener("submit", async function (e) {
    e.preventDefault();
    const btn = addForm.querySelector('button[type="submit"]');
    btn.disabled = true;
    try {
      const res = await Api.api("/departments/manage.php", {
        method: "POST",
        body: JSON.stringify({ name: newName.value }),
      });
      newName.value = "";
      await load();
      showOk("Added " + res.data.department.name + ".");
    } catch (err) {
      showError(err.message || "Unable to add the department.");
    } finally {
      btn.disabled = false;
    }
  });

  load();
})();
