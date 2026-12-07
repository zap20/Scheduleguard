(async function () {
  "use strict";

  const Att = window.ScheduleGuardAttendance;
  const Api = window.ScheduleGuardApi;
  const user = await Att.requireRole(["HR"]);
  if (!user) return;

  document.getElementById("user-label").textContent =
    user.firstName + " " + user.lastName;
  Att.bindLogout(document.getElementById("logout-btn"));

  const form = document.getElementById("filter-form");
  const alertEl = document.getElementById("attendance-alert");
  const cardsEl = document.getElementById("dept-cards");
  const titleEl = document.getElementById("records-title");

  let departments = [];
  let records = [];
  let activeDept = ""; // "" = All departments

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function statsFor(list) {
    const faculty = {};
    const s = { total: list.length, Present: 0, Late: 0, Absent: 0, faculty: 0 };
    list.forEach(function (r) {
      if (s[r.status] !== undefined) s[r.status] += 1;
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
      '" data-dept="' + escapeHtml(id) + '" aria-pressed="' + on + '">' +
      '<span class="hrd-card__name">' + escapeHtml(name) + "</span>" +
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

  function render() {
    cardsEl.innerHTML =
      cardHtml("", "All departments", statsFor(records)) +
      departments.map(function (d) {
        return cardHtml(d.uid, d.name, statsFor(recordsOf(d.uid)));
      }).join("");
    cardsEl.querySelectorAll("[data-dept]").forEach(function (btn) {
      btn.addEventListener("click", function () {
        activeDept = btn.getAttribute("data-dept");
        render();
      });
    });
    const dept = departments.find(function (d) { return d.uid === activeDept; });
    titleEl.textContent = dept ? dept.name + " records" : "All departments";
    Att.renderRows(recordsOf(activeDept), { showFaculty: true });
  }

  function queryString() {
    const params = new URLSearchParams();
    if (form.dateFrom.value) params.set("dateFrom", form.dateFrom.value);
    if (form.dateTo.value) params.set("dateTo", form.dateTo.value);
    const qs = params.toString();
    return qs ? "?" + qs : "";
  }

  async function load() {
    alertEl.classList.remove("show");
    try {
      const result = await Api.api("/attendance/review.php" + queryString());
      records = result.data.records || [];
    } catch (err) {
      records = [];
      alertEl.textContent = err.message || "Unable to load attendance review.";
      alertEl.classList.add("show");
    }
    render();
  }

  form.addEventListener("submit", function (event) {
    event.preventDefault();
    load();
  });

  try {
    const res = await Api.api("/departments/index.php?active=1");
    departments = res.data.departments || [];
  } catch (err) {
    alertEl.textContent = err.message || "Unable to load departments.";
    alertEl.classList.add("show");
  }
  load();
})();
