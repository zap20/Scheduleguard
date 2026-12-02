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
  const form = document.getElementById("settings-form");
  const daysHost = document.getElementById("allowed-days");
  const termForm = document.getElementById("term-form");
  const termYear = document.getElementById("termYear");
  const termSubmit = document.getElementById("term-submit");
  const termSwitch = document.getElementById("term-switch");
  const termHint = document.getElementById("term-hint");
  const saveStatus = document.getElementById("save-status");

  const WEEKDAYS = [
    "Monday",
    "Tuesday",
    "Wednesday",
    "Thursday",
    "Friday",
    "Saturday",
    "Sunday",
  ];
  const SEMESTER_NAMES = { "1": "1st Semester", "2": "2nd Semester", Summer: "Summer" };
  const TERM_HINT = "Pick a different year or semester to change the active term.";
  const CHECK_ICON = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12.5 4.5 4.5L19 7.5" /></svg>';

  let activeTerm = null;

  function showError(message) {
    alertEl.textContent = message;
    alertEl.classList.add("show");
  }

  function hideMessages() {
    alertEl.classList.remove("show");
  }

  function setStatus(text, state) {
    saveStatus.textContent = text;
    saveStatus.dataset.state = state || "";
  }

  // ---------- Active term ----------

  function termText(year, semester) {
    return "AY" + year + "-" + (Number(year) + 1) + " · " + (SEMESTER_NAMES[semester] || semester);
  }

  function selectedSemester() {
    const checked = termForm.querySelector('input[name="termSemester"]:checked');
    return checked ? checked.value : "";
  }

  function setHint(text) {
    termHint.textContent = text;
  }

  // Show the confirm box only when the picked term differs from the active one.
  function updateSwitch() {
    const year = Number(termYear.value);
    const semester = selectedSemester();
    const differs =
      !!activeTerm &&
      (Number(activeTerm.academicYear) !== year || activeTerm.semester !== semester);
    termSwitch.hidden = !differs;
    termHint.hidden = differs;
    if (differs) {
      document.getElementById("term-switch-title").textContent =
        "Make " + termText(year, semester) + " the active term?";
    }
  }

  // Offer the active year, a couple of years back and a few ahead.
  function renderTerm(term) {
    activeTerm = term;
    const active = Number(term.academicYear);
    const thisYear = new Date().getFullYear();
    const from = Math.max(2000, Math.min(active, thisYear) - 2);
    const to = Math.min(2100, Math.max(active, thisYear) + 3);
    let options = "";
    for (let y = from; y <= to; y += 1) {
      options += '<option value="' + y + '">AY' + y + "-" + (y + 1) + "</option>";
    }
    termYear.innerHTML = options;
    termYear.value = String(active);
    const radio = termForm.querySelector('input[name="termSemester"][value="' + term.semester + '"]');
    if (radio) radio.checked = true;
    document.getElementById("active-term-year").textContent = "AY" + active + "-" + (active + 1);
    document.getElementById("active-term-sem").textContent = SEMESTER_NAMES[term.semester] || term.semester;
    updateSwitch();
  }

  termYear.addEventListener("change", function () {
    setHint(TERM_HINT);
    updateSwitch();
  });
  termForm.addEventListener("change", function (e) {
    if (e.target && e.target.name === "termSemester") {
      setHint(TERM_HINT);
      updateSwitch();
    }
  });

  document.getElementById("term-keep").addEventListener("click", function () {
    if (activeTerm) renderTerm(activeTerm);
  });

  termForm.addEventListener("submit", async function (e) {
    e.preventDefault();
    const year = Number(termYear.value);
    const semester = selectedSemester();
    if (!activeTerm || !semester) return;
    if (Number(activeTerm.academicYear) === year && activeTerm.semester === semester) {
      setHint(termText(year, semester) + " is already the active term.");
      return;
    }
    termSubmit.disabled = true;
    try {
      hideMessages();
      const res = await Api.api("/settings/active-term.php", {
        method: "POST",
        body: JSON.stringify({ academicYear: year, semester: semester }),
      });
      renderTerm(res.data.activeTerm);
      setHint("Active term is now " + termText(year, semester) + ".");
    } catch (err) {
      showError(err.message || "Unable to change the active term.");
    } finally {
      termSubmit.disabled = false;
    }
  });

  // ---------- Faculty load ----------

  const LOAD_GROUPS = [
    { min: "regularMinLoad", max: "regularMaxLoad", band: "regular-band", summary: "regular-summary", err: "regular-err" },
    { min: "partTimeMinLoad", max: "partTimeMaxLoad", band: "parttime-band", summary: "parttime-summary", err: "parttime-err" },
  ];

  function pct(value) {
    return Math.max(0, Math.min(100, (value / 24) * 100));
  }

  // Draws the allowed range on its 0–24 bar. Returns false when max < min.
  function updateLoadGroup(group) {
    const min = Number(document.getElementById(group.min).value);
    const max = Number(document.getElementById(group.max).value);
    const valid = isFinite(min) && isFinite(max) && max + 1e-9 >= min;
    const fill = document.getElementById(group.band);
    fill.style.left = pct(isFinite(min) ? min : 0) + "%";
    fill.style.width = (valid ? pct(max) - pct(min) : 0) + "%";
    document.getElementById(group.summary).textContent = valid
      ? "Allowed load: " + min + " to " + max
      : "Check the limits";
    document.getElementById(group.err).hidden = valid;
    return valid;
  }

  function updateLoadViz() {
    return LOAD_GROUPS.map(updateLoadGroup).every(Boolean);
  }

  // ---------- Schedule days ----------

  function renderDays(selected) {
    const on = {};
    (selected || []).forEach(function (day) {
      on[day] = true;
    });
    daysHost.innerHTML = WEEKDAYS.map(function (day) {
      return (
        '<label class="set-day">' +
        '<input type="checkbox" name="allowedDays" value="' +
        day +
        '" aria-label="' +
        day +
        '"' +
        (on[day] ? " checked" : "") +
        " />" +
        '<span class="set-day__body">' +
        CHECK_ICON +
        "<span>" +
        day.slice(0, 3) +
        "</span></span>" +
        "</label>"
      );
    }).join("");
    updateDaysSummary();
  }

  function selectedDays() {
    return Array.prototype.slice
      .call(daysHost.querySelectorAll('input[name="allowedDays"]:checked'))
      .map(function (el) {
        return el.value;
      });
  }

  function updateDaysSummary() {
    const days = selectedDays();
    const idx = days.map(function (d) {
      return WEEKDAYS.indexOf(d);
    });
    const summary = document.getElementById("days-summary");
    const note = document.getElementById("days-note");
    if (!idx.length) {
      summary.textContent = "No days selected";
      note.textContent = "";
    } else {
      const first = idx[0];
      const last = idx[idx.length - 1];
      if (idx.length === 7) summary.textContent = "Every day";
      else if (idx.length > 2 && last - first === idx.length - 1)
        summary.textContent = WEEKDAYS[first].slice(0, 3) + " to " + WEEKDAYS[last].slice(0, 3);
      else
        summary.textContent = idx
          .map(function (i) {
            return WEEKDAYS[i].slice(0, 3);
          })
          .join(", ");
      const out = WEEKDAYS.filter(function (d) {
        return days.indexOf(d) === -1;
      });
      note.textContent = out.length
        ? out.join(", ") + (out.length > 1 ? " are" : " is") + " kept out of generated schedules."
        : "Generated schedules may use any day.";
    }
    document.getElementById("days-err").hidden = idx.length > 0;
  }

  // ---------- Load + save ----------

  function fillForm(settings) {
    document.getElementById("regularMinLoad").value = settings.regularMinLoad;
    document.getElementById("regularMaxLoad").value = settings.regularMaxLoad;
    document.getElementById("partTimeMinLoad").value = settings.partTimeMinLoad;
    document.getElementById("partTimeMaxLoad").value = settings.partTimeMaxLoad;
    renderDays(settings.allowedDays || WEEKDAYS);
    updateLoadViz();
  }

  async function loadSettings() {
    hideMessages();
    const res = await Api.api("/settings/get.php");
    if (!res || !res.data || !res.data.settings) {
      throw new Error((res && res.error) || "Settings response was incomplete.");
    }
    fillForm(res.data.settings);
    if (res.data.activeTerm) renderTerm(res.data.activeTerm);
    setStatus("No unsaved changes", "");
  }

  form.addEventListener("input", function () {
    updateLoadViz();
    setStatus("You have unsaved changes", "dirty");
  });
  form.addEventListener("change", function (e) {
    if (e.target && e.target.name === "allowedDays") updateDaysSummary();
    setStatus("You have unsaved changes", "dirty");
  });

  form.addEventListener("submit", async function (e) {
    e.preventDefault();
    const days = selectedDays();
    const loadOk = updateLoadViz();
    updateDaysSummary();
    if (!loadOk || !days.length) {
      setStatus("Fix the highlighted limits before saving", "error");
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
      setStatus("Settings saved. New schedule commands use these days and load limits.", "ok");
    } catch (err) {
      showError(err.message || "Unable to save settings.");
      setStatus("Settings were not saved", "error");
    }
  });

  try {
    await loadSettings();
  } catch (err) {
    renderDays(WEEKDAYS);
    showError(err.message || "Failed to load settings.");
  }
})();
