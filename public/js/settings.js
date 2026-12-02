(async function () {
  "use strict";

  const Att = window.ScheduleGuardAttendance;
  const Api = window.ScheduleGuardApi;
  const user = await Att.requireRole(["Dean"]);
  if (!user) return;

  document.getElementById("user-label").textContent =
    user.firstName + " " + user.lastName + " (" + user.role + ")";
  Att.bindLogout(document.getElementById("logout-btn"));

  const alertEl = document.getElementById("settings-alert");
  const successEl = document.getElementById("settings-success");
  const form = document.getElementById("settings-form");
  const daysHost = document.getElementById("allowed-days");

  const WEEKDAYS = [
    "Monday",
    "Tuesday",
    "Wednesday",
    "Thursday",
    "Friday",
    "Saturday",
    "Sunday",
  ];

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

  function renderDays(selected) {
    const on = {};
    (selected || []).forEach(function (day) {
      on[day] = true;
    });
    daysHost.innerHTML = WEEKDAYS.map(function (day) {
      return (
        '<label class="flag-toggle">' +
        '<input type="checkbox" name="allowedDays" value="' +
        day +
        '"' +
        (on[day] ? " checked" : "") +
        " />" +
        "<span><strong>" +
        day +
        "</strong></span>" +
        "</label>"
      );
    }).join("");
  }

  function selectedDays() {
    return Array.prototype.slice
      .call(daysHost.querySelectorAll('input[name="allowedDays"]:checked'))
      .map(function (el) {
        return el.value;
      });
  }

  function fillForm(settings) {
    document.getElementById("regularMinLoad").value = settings.regularMinLoad;
    document.getElementById("regularMaxLoad").value = settings.regularMaxLoad;
    document.getElementById("partTimeMinLoad").value = settings.partTimeMinLoad;
    document.getElementById("partTimeMaxLoad").value = settings.partTimeMaxLoad;
    renderDays(settings.allowedDays || WEEKDAYS);
  }

  async function loadSettings() {
    hideMessages();
    const res = await Api.api("/settings/get.php");
    if (!res || !res.data || !res.data.settings) {
      throw new Error((res && res.error) || "Settings response was incomplete.");
    }
    fillForm(res.data.settings);
  }

  form.addEventListener("submit", async function (e) {
    e.preventDefault();
    const days = selectedDays();
    if (!days.length) {
      showError("Select at least one schedule day.");
      return;
    }
    const payload = {
      regularMinLoad: Number(document.getElementById("regularMinLoad").value),
      regularMaxLoad: Number(document.getElementById("regularMaxLoad").value),
      partTimeMinLoad: Number(document.getElementById("partTimeMinLoad").value),
      partTimeMaxLoad: Number(document.getElementById("partTimeMaxLoad").value),
      allowedDays: days,
    };
    try {
      hideMessages();
      const res = await Api.api("/settings/update.php", {
        method: "POST",
        body: JSON.stringify(payload),
      });
      fillForm((res && res.data && res.data.settings) || payload);
      showSuccess("Settings saved. New schedule commands use these days and load limits.");
    } catch (err) {
      showError(err.message || "Unable to save settings.");
    }
  });

  try {
    await loadSettings();
  } catch (err) {
    renderDays(WEEKDAYS);
    showError(err.message || "Failed to load settings.");
  }
})();
