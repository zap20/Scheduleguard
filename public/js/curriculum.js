(async function () {
  "use strict";

  const Att = window.ScheduleGuardAttendance;
  const Api = window.ScheduleGuardApi;
  const user = await Att.requireRole(["Dean", "ProgramHead"]);
  if (!user) return;

  const isProgramHead = user.role === "ProgramHead";
  const isDepartmentScoped = isProgramHead;
  let departments = [];
  let subjects = [];
  let curricSubjects = [];
  let selectedCurriculumYear = 0;
  let selectedCurriculumId = "";
  let selectedCurriculum = null;
  let defaultAddYear = 0;
  let curricStatusTab = "active";
  let lastCurriculumList = [];

  const alertEl = document.getElementById("curriculum-alert");
  const successEl = document.getElementById("curriculum-success");
  const modalAlertEl = document.getElementById("subject-modal-alert");
  const groupsEl = document.getElementById("curriculum-groups");
  const emptyEl = document.getElementById("curriculum-empty");
  const countEl = document.getElementById("result-count");
  const modal = document.getElementById("subject-modal");
  const form = document.getElementById("subject-form");
  const typeSelect = document.getElementById("subject-subjectType");
  const servingWrap = document.getElementById("subject-serving-wrap");
  const servingNameInput = document.getElementById("subject-servingDepartmentName");
  const servingSuggestions = document.getElementById("serving-department-suggestions");
  const ownerSelect = document.getElementById("subject-departmentId");
  const labHoursInput = document.getElementById("subject-labHours");
  const lectureHoursInput = document.getElementById("subject-lectureHours");
  const gymOnlyInput = document.getElementById("subject-gymOnly");
  const requiresRoomInput = document.getElementById("subject-requiresRoom");
  const sessionHint = document.getElementById("subject-session-hint");
  const filterServing = document.getElementById("filter-servingDepartmentId");

  document.getElementById("user-label").textContent =
    user.firstName + " " + user.lastName + " (" + user.role + ")";
  Att.bindLogout(document.getElementById("logout-btn"));

  function applyOwnedDepartmentToSelects() {
    const deptId = user.departmentId || "";
    const deptName =
      (departments.find(function (d) {
        return d.uid === deptId;
      }) || {}).name || "your department";
    const chip = document.getElementById("department-scope-chip");
    if (chip) {
      chip.hidden = !isDepartmentScoped;
      chip.textContent = isDepartmentScoped
        ? "Managing " + deptName + " subjects — same catalog tools as the Dean"
        : "";
    }
    if (!isDepartmentScoped || !deptId) return;
    [ownerSelect, document.getElementById("curric-import-departmentId"), document.getElementById("curric-create-departmentId"), document.getElementById("filter-departmentId")].forEach(function (sel) {
      if (!sel) return;
      if (![].some.call(sel.options, function (opt) { return opt.value === deptId; })) {
        const opt = document.createElement("option");
        opt.value = deptId;
        opt.textContent = deptName;
        sel.appendChild(opt);
      }
      sel.value = deptId;
    });
  }

  if (isDepartmentScoped) {
    document.getElementById("department-filter-wrap").hidden = true;
    document.getElementById("subject-department-wrap").hidden = true;
    ownerSelect.required = false;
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
    hideModalError();
  }

  function showModalError(message) {
    modalAlertEl.textContent = message;
    modalAlertEl.classList.add("show");
  }

  function hideModalError() {
    modalAlertEl.classList.remove("show");
    modalAlertEl.textContent = "";
  }

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function owningDepartmentId() {
    if (isDepartmentScoped) {
      return user.departmentId || "";
    }
    return ownerSelect.value || "";
  }

  /** Refresh datalist + Serves filter from departments list. */
  function refreshServingSuggestions() {
    if (servingSuggestions) {
      servingSuggestions.innerHTML = "";
      departments.forEach(function (d) {
        const opt = document.createElement("option");
        opt.value = d.name;
        servingSuggestions.appendChild(opt);
      });
    }
    if (filterServing) {
      const keep = filterServing.value;
      filterServing.innerHTML =
        '<option value="">All</option><option value="none">None (majors)</option>';
      departments.forEach(function (d) {
        const o = document.createElement("option");
        o.value = d.uid;
        o.textContent = d.name;
        filterServing.appendChild(o);
      });
      if (keep) filterServing.value = keep;
    }
  }

  function syncTypeFields() {
    const name = (servingNameInput.value || "").trim();
    const isMinor = typeSelect.value === "MINOR" || name !== "";
    if (name !== "") {
      typeSelect.value = "MINOR";
    }
    if (servingWrap) {
      servingWrap.hidden = !isMinor;
    }
  }

  function syncSessionHint() {
    const lec = Number(lectureHoursInput.value) || 0;
    const lab = Number(labHoursInput.value) || 0;
    const parts = [];
    if (lec > 0) parts.push("Lecture " + lec + "h");
    if (lab > 0) {
      if (lab > 3) {
        const half = Math.round((lab / 2) * 100) / 100;
        parts.push(
          "Lab " + lab + "h → split into 2 lab-room days (" + half + "h each) if slots allow"
        );
      } else {
        parts.push("Lab " + lab + "h in a lab room");
      }
    }
    if (gymOnlyInput && gymOnlyInput.checked) {
      parts.push("GYM only");
    } else if (requiresRoomInput && !requiresRoomInput.checked) {
      parts.push("No room (OJT)");
    } else if (lec > 0) {
      parts.push("Lecture in MST");
    }
    sessionHint.textContent =
      parts.length > 0
        ? parts.join(" · ")
        : "Lecture hours are placed in MST rooms. Lab hours are placed in lab rooms. Lab totals longer than 3h are split into two day-sessions when a schedule is created.";
  }

  typeSelect.addEventListener("change", function () {
    if (typeSelect.value === "MAJOR") {
      servingNameInput.value = "";
    }
    syncTypeFields();
  });
  servingNameInput.addEventListener("input", syncTypeFields);
  lectureHoursInput.addEventListener("input", syncSessionHint);
  labHoursInput.addEventListener("input", syncSessionHint);

  function syncVenueFlags() {
    if (!gymOnlyInput || !requiresRoomInput) return;
    if (gymOnlyInput.checked) {
      requiresRoomInput.checked = true;
    }
    if (!requiresRoomInput.checked) {
      gymOnlyInput.checked = false;
    }
    syncSessionHint();
  }

  if (gymOnlyInput) {
    gymOnlyInput.addEventListener("change", syncVenueFlags);
  }
  if (requiresRoomInput) {
    requiresRoomInput.addEventListener("change", syncVenueFlags);
  }

  function queryString() {
    const params = new URLSearchParams();
    const dept = document.getElementById("filter-departmentId").value;
    const type = document.getElementById("filter-subjectType").value;
    const serves = filterServing ? filterServing.value : "";
    const year = document.getElementById("filter-yearLevel").value;
    const sem = document.getElementById("filter-semester").value;
    const status = document.getElementById("filter-status").value;
    const q = document.getElementById("filter-q").value.trim();
    if (dept) params.set("departmentId", dept);
    else if (isProgramHead && user.departmentId) params.set("departmentId", user.departmentId);
    if (type) params.set("subjectType", type);
    if (serves) params.set("servingDepartmentId", serves);
    if (year) params.set("yearLevel", year);
    if (sem) params.set("semester", sem);
    if (status) params.set("status", status);
    if (q) params.set("q", q);
    const s = params.toString();
    return s ? "?" + s : "";
  }

  function groupKey(row) {
    return row.yearLevel + " · " + row.semester;
  }

  function groupSortKey(key) {
    const yearOrder = {
      "1st Year": 1,
      "2nd Year": 2,
      "3rd Year": 3,
      "4th Year": 4,
    };
    const semOrder = {
      "1st Semester": 1,
      "2nd Semester": 2,
      Summer: 3,
    };
    const parts = String(key).split(" · ");
    const y = yearOrder[parts[0]] || 99;
    const s = semOrder[parts[1]] || 99;
    return y * 10 + s;
  }

  function renderSubjects(rows) {
    subjects = rows;
    countEl.textContent = String(rows.length);
    groupsEl.innerHTML = "";

    if (rows.length === 0) {
      emptyEl.hidden = false;
      return;
    }
    emptyEl.hidden = true;

    const groups = {};
    rows.forEach(function (row) {
      const key = groupKey(row);
      if (!groups[key]) groups[key] = [];
      groups[key].push(row);
    });

    Object.keys(groups)
      .sort(function (a, b) {
        return groupSortKey(a) - groupSortKey(b);
      })
      .forEach(function (key) {
      const section = document.createElement("div");
      section.className = "curriculum-group";
      section.innerHTML =
        "<h3 class=\"form-title\" style=\"margin-top:1.25rem\">" +
        escapeHtml(key) +
        ' <span class="count-chip" style="display:inline-flex;margin-left:0.5rem">' +
        groups[key].length +
        "</span></h3>";

      const wrap = document.createElement("div");
      wrap.className = "table-wrap";
      const table = document.createElement("table");
      table.className = "data-table";
      table.innerHTML =
        "<thead><tr>" +
        "<th>Code</th><th>Title</th><th>Type</th><th>Hours</th><th>Units</th>" +
        "<th>Year</th><th>Owner</th><th>Serves</th><th>Status</th><th>Actions</th>" +
        "</tr></thead>";
      const tbody = document.createElement("tbody");

      groups[key].forEach(function (row) {
        const tr = document.createElement("tr");
        const archived = String(row.status).toLowerCase() === "archived";
        const typeLabel = row.subjectType === "MINOR" ? "Minor" : "Major";

        tr.innerHTML =
          "<td><strong>" +
          escapeHtml(row.code) +
          "</strong></td>" +
          "<td>" +
          escapeHtml(row.title) +
          "</td>" +
          "<td>" +
          escapeHtml(typeLabel) +
          "</td>" +
          "<td>" +
          escapeHtml(row.sessionSummary || "—") +
          "</td>" +
          "<td>" +
          escapeHtml(row.units) +
          "</td>" +
          "<td>" +
          escapeHtml(row.curriculumYear) +
          "</td>" +
          "<td>" +
          escapeHtml(row.departmentName) +
          "</td>" +
          "<td>" +
          escapeHtml(row.servingDepartmentName || "—") +
          "</td>" +
          "<td><span class=\"status-badge " +
          (archived ? "status-wrong" : "status-present") +
          '">' +
          escapeHtml(row.status) +
          "</span></td>" +
          "<td class=\"row-actions\">" +
          '<button type="button" class="btn btn-secondary btn-edit" data-uid="' +
          escapeHtml(row.uid) +
          '" style="width:auto;min-width:70px">Edit</button> ' +
          (archived
            ? ""
            : '<button type="button" class="btn btn-secondary btn-archive" data-uid="' +
              escapeHtml(row.uid) +
              '" style="width:auto;min-width:80px">Archive</button>') +
          "</td>";
        tbody.appendChild(tr);
      });

      table.appendChild(tbody);
      wrap.appendChild(table);
      section.appendChild(wrap);
      groupsEl.appendChild(section);
    });
  }

  function fillDepartmentSelects(list) {
    const filter = document.getElementById("filter-departmentId");
    departments = list || [];

    if (!isDepartmentScoped) {
      filter.innerHTML = '<option value="">All departments</option>';
      ownerSelect.innerHTML = '<option value="">Select department…</option>';
      const importDept = document.getElementById("curric-import-departmentId");
      const createDept = document.getElementById("curric-create-departmentId");
      if (importDept) {
        importDept.innerHTML = '<option value="">Select department…</option>';
      }
      if (createDept) {
        createDept.innerHTML = '<option value="">Select department…</option>';
      }
      departments.forEach(function (d) {
        const o1 = document.createElement("option");
        o1.value = d.uid;
        o1.textContent = d.name;
        filter.appendChild(o1);
        const o2 = document.createElement("option");
        o2.value = d.uid;
        o2.textContent = d.name;
        ownerSelect.appendChild(o2);
        if (importDept) {
          const o3 = document.createElement("option");
          o3.value = d.uid;
          o3.textContent = d.name;
          importDept.appendChild(o3);
        }
        if (createDept) {
          const o4 = document.createElement("option");
          o4.value = d.uid;
          o4.textContent = d.name;
          createDept.appendChild(o4);
        }
      });
      if (importDept && user.departmentId) {
        importDept.value = user.departmentId;
      }
      if (createDept && user.departmentId) {
        createDept.value = user.departmentId;
      }
    }
    applyOwnedDepartmentToSelects();
    refreshServingSuggestions();
  }

  async function loadDepartments() {
    const res = await Api.api("/departments/index.php");
    fillDepartmentSelects(res.data.departments || []);
  }

  async function loadSubjects() {
    hideMessages();
    const res = await Api.api("/subjects/list.php" + queryString());
    if (!res || !res.data) {
      throw new Error(
        (res && res.error) ||
          "Subjects response was incomplete. Run php database/install.php if the database is out of date."
      );
    }
    renderSubjects(res.data.subjects || []);
  }

  function openModal(row) {
    hideModalError();
    document.getElementById("subject-modal-title").textContent = row
      ? "Edit subject"
      : "Add subject";
    document.getElementById("subject-uid").value = row ? row.uid : "";
    document.getElementById("subject-code").value = row ? row.code : "";
    document.getElementById("subject-title").value = row ? row.title : "";
    document.getElementById("subject-yearLevel").value = row ? row.yearLevel : "1st Year";
    document.getElementById("subject-semester").value = row ? row.semester : "1st Semester";
    document.getElementById("subject-curriculumYear").value = row
      ? row.curriculumYear
      : defaultAddYear || new Date().getFullYear();
    document.getElementById("subject-curriculumId").value = row
      ? row.curriculumId || selectedCurriculumId || ""
      : selectedCurriculumId || "";
    document.getElementById("subject-units").value = row ? row.units : 3;
    typeSelect.value = row && row.subjectType === "MINOR" ? "MINOR" : "MAJOR";
    lectureHoursInput.value = row ? row.lectureHours ?? 0 : 0;
    labHoursInput.value = row ? row.labHours ?? 0 : 0;
    if (gymOnlyInput) gymOnlyInput.checked = !!(row && row.gymOnly);
    if (requiresRoomInput) {
      requiresRoomInput.checked = row ? row.requiresRoom !== false : true;
    }
    if (!isDepartmentScoped) {
      ownerSelect.value = row ? row.departmentId : "";
    }
    servingNameInput.value = row && row.servingDepartmentName ? row.servingDepartmentName : "";
    syncTypeFields();
    syncSessionHint();
    modal.hidden = false;
  }

  function closeModal() {
    modal.hidden = true;
    hideModalError();
    form.reset();
    document.getElementById("subject-uid").value = "";
    typeSelect.value = "MAJOR";
    if (gymOnlyInput) gymOnlyInput.checked = false;
    if (requiresRoomInput) requiresRoomInput.checked = true;
    syncTypeFields();
    syncSessionHint();
  }

  document.getElementById("create-btn").addEventListener("click", function () {
    openModal(null);
  });
  document.getElementById("subject-cancel").addEventListener("click", closeModal);
  modal.addEventListener("click", function (e) {
    if (e.target === modal) closeModal();
  });

  document.getElementById("filter-form").addEventListener("submit", function (e) {
    e.preventDefault();
    loadSubjects().catch(function (err) {
      showError(err.message || "Failed to load subjects.");
    });
  });

  if (filterServing) {
    filterServing.addEventListener("change", function () {
      loadSubjects().catch(function (err) {
        showError(err.message || "Failed to load subjects.");
      });
    });
  }

  // Serves is edited only via the Edit modal text field.

  async function handleSubjectTableClick(e) {
    const editBtn = e.target.closest(".btn-edit");
    const archiveBtn = e.target.closest(".btn-archive");
    if (editBtn) {
      const uid = editBtn.getAttribute("data-uid");
      const row =
        subjects.find(function (s) {
          return s.uid === uid;
        }) ||
        curricSubjects.find(function (s) {
          return s.uid === uid;
        });
      if (row) openModal(row);
      return;
    }
    if (archiveBtn) {
      const uid = archiveBtn.getAttribute("data-uid");
      if (!window.confirm("Archive this subject? Past schedules will keep their reference.")) {
        return;
      }
      try {
        hideMessages();
        hideCurricMessages();
        await Api.api("/subjects/archive.php", {
          method: "POST",
          body: JSON.stringify({ subjectId: uid }),
        });
        showSuccess("Subject archived.");
        await loadSubjects();
        await loadCurricula(selectedCurriculumYear || undefined);
      } catch (err) {
        showError(err.message || "Archive failed.");
      }
    }
  }

  groupsEl.addEventListener("click", handleSubjectTableClick);

  form.addEventListener("submit", async function (e) {
    e.preventDefault();
    hideModalError();
    const uid = document.getElementById("subject-uid").value;
    const servingName = (servingNameInput.value || "").trim();
    // Serves name decides type: filled → Minor, blank → Major.
    const subjectType = servingName !== "" ? "MINOR" : "MAJOR";
    typeSelect.value = subjectType;

    const payload = {
      code: document.getElementById("subject-code").value.trim(),
      title: document.getElementById("subject-title").value.trim(),
      yearLevel: document.getElementById("subject-yearLevel").value,
      semester: document.getElementById("subject-semester").value,
      curriculumYear: Number(document.getElementById("subject-curriculumYear").value),
      curriculumId: (document.getElementById("subject-curriculumId").value || "").trim(),
      units: Number(document.getElementById("subject-units").value),
      subjectType: subjectType,
      lectureHours: Number(lectureHoursInput.value) || 0,
      labHours: Number(labHoursInput.value) || 0,
      gymOnly: !!(gymOnlyInput && gymOnlyInput.checked),
      requiresRoom: !requiresRoomInput || requiresRoomInput.checked,
      servingDepartmentName: servingName,
      servingDepartmentId: "",
    };
    if (!isDepartmentScoped) {
      payload.departmentId = ownerSelect.value;
    } else if (user.departmentId) {
      payload.departmentId = user.departmentId;
    }

    try {
      hideMessages();
      let saved = null;
      if (uid) {
        payload.subjectId = uid;
        const res = await Api.api("/subjects/update.php", {
          method: "POST",
          body: JSON.stringify(payload),
        });
        saved = res && res.data && res.data.subject;
        if (
          filterServing &&
          filterServing.value &&
          filterServing.value !== "none" &&
          saved &&
          saved.servingDepartmentId &&
          filterServing.value !== saved.servingDepartmentId
        ) {
          filterServing.value = "";
        }
        showSuccess(
          "Subject updated." +
            (saved && saved.servingDepartmentName
              ? " Serves: " + saved.servingDepartmentName
              : " Serves: —")
        );
      } else {
        const res = await Api.api("/subjects/create.php", {
          method: "POST",
          body: JSON.stringify(payload),
        });
        saved = res && res.data && res.data.subject;
        showSuccess(
          "Subject created." +
            (saved && saved.servingDepartmentName
              ? " Serves: " + saved.servingDepartmentName
              : "")
        );
      }

      await loadDepartments();
      closeModal();
      await loadSubjects();
      await loadCurricula(selectedCurriculumYear || undefined);
    } catch (err) {
      showModalError(err.message || "Save failed.");
    }
  });

  const curricAlert = document.getElementById("curric-alert");
  const curricSuccess = document.getElementById("curric-success");
  const curricYearsEl = document.getElementById("curric-years");
  const curricYearsEmpty = document.getElementById("curric-years-empty");
  const curricSelectedLabel = document.getElementById("curric-selected-label");
  const curricCompareEl = document.getElementById("curric-compare");
  const curricGroupsEl = document.getElementById("curric-groups");
  const curricEmptyEl = document.getElementById("curric-empty");
  const curricCountEl = document.getElementById("curric-count");

  if (isDepartmentScoped) {
    document.getElementById("curric-import-department-wrap").hidden = true;
    document.getElementById("curric-create-department-wrap").hidden = true;
  }

  function hideCurricMessages() {
    curricAlert.classList.remove("show");
    curricSuccess.classList.remove("show");
  }

  function showCurricError(message) {
    curricSuccess.classList.remove("show");
    curricAlert.textContent = message;
    curricAlert.classList.add("show");
  }

  function showCurricSuccess(message) {
    curricAlert.classList.remove("show");
    curricSuccess.textContent = message;
    curricSuccess.classList.add("show");
  }

  function setPane(pane) {
    document.querySelectorAll(".module-tab[data-pane]").forEach(function (tab) {
      tab.classList.toggle("is-active", tab.getAttribute("data-pane") === pane);
    });
    document.querySelectorAll(".module-pane").forEach(function (el) {
      el.hidden = el.getAttribute("data-pane") !== pane;
    });
    if (pane === "curriculum") {
      loadCurricula(selectedCurriculumId || selectedCurriculumYear || undefined).catch(function (err) {
        showCurricError(err.message || "Failed to load curricula.");
      });
    }
  }

  function curriculumCardLabel(row) {
    const major = row.majorName ? String(row.majorName) : "General";
    return major + " · " + String(row.curriculumYear);
  }

  function syncCurricStatusTabs(activeCount, inactiveCount) {
    document.querySelectorAll(".curric-status-tabs .module-tab").forEach(function (tab) {
      const isOn = tab.getAttribute("data-curric-status") === curricStatusTab;
      tab.classList.toggle("is-active", isOn);
      tab.setAttribute("aria-selected", isOn ? "true" : "false");
    });
    const activeCountEl = document.getElementById("curric-tab-active-count");
    const inactiveCountEl = document.getElementById("curric-tab-inactive-count");
    if (activeCountEl) activeCountEl.textContent = String(activeCount);
    if (inactiveCountEl) inactiveCountEl.textContent = String(inactiveCount);
  }

  function renderCurriculumGroup(rows, selectedId, emptyText) {
    if (!rows.length) {
      const empty = document.createElement("p");
      empty.className = "empty-state";
      empty.textContent = emptyText;
      return empty;
    }

    const grid = document.createElement("div");
    grid.className = "curriculum-year-grid";
    rows.forEach(function (row) {
      const card = document.createElement("article");
      const isSelected = row.uid ? String(row.uid) === String(selectedId) : false;
      const isActiveTrack = !!row.isActive;
      card.className =
        "curriculum-year-card" +
        (isSelected ? " is-selected" : "") +
        (isActiveTrack ? " is-active-track" : " is-inactive-track");
      if (row.uid) card.setAttribute("data-curriculum-id", String(row.uid));
      card.setAttribute("data-year", String(row.curriculumYear));
      const updated = row.lastCreatedAt
        ? " · updated " + String(row.lastCreatedAt).slice(0, 10)
        : "";
      card.innerHTML =
        '<div class="curriculum-card-head">' +
        "<strong>" +
        escapeHtml(curriculumCardLabel(row)) +
        "</strong>" +
        '<span class="curriculum-active-badge">' +
        (isActiveTrack ? "Active" : "Inactive") +
        "</span>" +
        "</div>" +
        "<span>" +
        escapeHtml(row.subjectCount) +
        " subjects · " +
        escapeHtml(row.majorCount) +
        " major / " +
        escapeHtml(row.minorCount) +
        " minor" +
        escapeHtml(updated) +
        "</span>" +
        '<div class="curriculum-card-actions">' +
        (row.uid
          ? '<label class="curric-status-toggle">' +
            "<span>Inactive</span>" +
            '<input type="checkbox" class="curric-status-toggle-input" data-curriculum-id="' +
            escapeHtml(row.uid) +
            '"' +
            (isActiveTrack ? " checked" : "") +
            ' />' +
            '<span class="curric-status-switch" aria-hidden="true"></span>' +
            "<span>Active</span>" +
            "</label>" +
            '<button type="button" class="btn btn-secondary btn-download-curric" data-curriculum-id="' +
            escapeHtml(row.uid) +
            '" data-year="' +
            escapeHtml(row.curriculumYear) +
            '">Download CSV</button>'
          : "") +
        "</div>";
      grid.appendChild(card);
    });
    return grid;
  }

  function renderCurriculumCards(list, selectedId) {
    lastCurriculumList = list || [];
    curricYearsEl.innerHTML = "";

    const active = lastCurriculumList.filter(function (row) {
      return !!row.isActive;
    });
    const inactive = lastCurriculumList.filter(function (row) {
      return !row.isActive;
    });
    syncCurricStatusTabs(active.length, inactive.length);

    if (!lastCurriculumList.length) {
      curricYearsEmpty.hidden = false;
      if (curricSelectedLabel) {
        curricSelectedLabel.textContent =
          "Click a card to view its subjects. Use the Active / Inactive tabs, then Status on a card.";
      }
      return;
    }
    curricYearsEmpty.hidden = true;

    const showingActive = curricStatusTab !== "inactive";
    const rows = showingActive ? active : inactive;
    curricYearsEl.appendChild(
      renderCurriculumGroup(
        rows,
        selectedId,
        showingActive
          ? "No active curricula. Open the Inactive tab or add a curriculum and set it Active."
          : "No inactive curricula. New tracks you add without “set as active” appear here."
      )
    );

    const selected =
      lastCurriculumList.find(function (row) {
        return row.uid && String(row.uid) === String(selectedId);
      }) || null;
    if (curricSelectedLabel) {
      if (selected) {
        curricSelectedLabel.textContent =
          "Viewing " +
          curriculumCardLabel(selected) +
          " — " +
          (selected.isActive ? "Active" : "Inactive") +
          ". Change Status on the card to switch it.";
      } else {
        curricSelectedLabel.textContent =
          "Click a card to view its subjects. Use the Active / Inactive tabs, then Status on a card.";
      }
    }
  }

  function renderYearCards(list, activeYear) {
    renderCurriculumCards(list, selectedCurriculumId);
  }

  function renderCompare(compare) {
    if (!compare) {
      curricCompareEl.hidden = true;
      curricCompareEl.innerHTML = "";
      return;
    }
    const added = compare.added || [];
    const removed = compare.removed || [];
    const changed = compare.changed || [];
    const fromLabel = compare.fromLabel || String(compare.fromYear || "");
    const toLabel = compare.toLabel || String(compare.toYear || compare.fromYear || "");
    if (!added.length && !removed.length && !changed.length) {
      curricCompareEl.hidden = false;
      curricCompareEl.innerHTML =
        "<h3 class=\"form-title\">Changes vs " +
        escapeHtml(fromLabel) +
        "</h3><p class=\"panel-sub\" style=\"margin:0\">No subject-code changes versus the previous curriculum.</p>";
      return;
    }
    function listItems(rows, pick) {
      return rows
        .slice(0, 12)
        .map(function (row) {
          return "<li>" + escapeHtml(pick(row)) + "</li>";
        })
        .join("");
    }
    curricCompareEl.hidden = false;
    curricCompareEl.innerHTML =
      "<h3 class=\"form-title\">Changes vs " +
      escapeHtml(fromLabel) +
      "</h3>" +
      '<div class="change-pills">' +
      '<span class="count-chip">+' +
      added.length +
      " added</span>" +
      '<span class="count-chip">−' +
      removed.length +
      " removed</span>" +
      '<span class="count-chip">' +
      changed.length +
      " changed</span>" +
      "</div>" +
      (added.length
        ? "<p class=\"panel-sub\" style=\"margin:0.35rem 0 0\"><strong>Added</strong></p><ul>" +
          listItems(added, function (r) {
            return r.code + (r.title ? " — " + r.title : "");
          }) +
          "</ul>"
        : "") +
      (removed.length
        ? "<p class=\"panel-sub\" style=\"margin:0.35rem 0 0\"><strong>Removed</strong></p><ul>" +
          listItems(removed, function (r) {
            return r.code + (r.title ? " — " + r.title : "");
          }) +
          "</ul>"
        : "") +
      (changed.length
        ? "<p class=\"panel-sub\" style=\"margin:0.35rem 0 0\"><strong>Changed</strong></p><ul>" +
          listItems(changed, function (r) {
            return r.code + " · " + (r.changes || []).join("; ");
          }) +
          "</ul>"
        : "");
  }

  function renderCurriculumSubjects(rows) {
    curricSubjects = rows;
    curricCountEl.textContent = String(rows.length);
    curricGroupsEl.innerHTML = "";
    if (rows.length === 0) {
      curricEmptyEl.hidden = false;
      return;
    }
    curricEmptyEl.hidden = true;

    const groups = {};
    rows.forEach(function (row) {
      const key = groupKey(row);
      if (!groups[key]) groups[key] = [];
      groups[key].push(row);
    });

    Object.keys(groups)
      .sort(function (a, b) {
        return groupSortKey(a) - groupSortKey(b);
      })
      .forEach(function (key) {
        const section = document.createElement("div");
        section.className = "curriculum-group";
        section.innerHTML =
          "<h3 class=\"form-title\" style=\"margin-top:1.25rem\">" +
          escapeHtml(key) +
          ' <span class="count-chip" style="display:inline-flex;margin-left:0.5rem">' +
          groups[key].length +
          "</span></h3>";

        const wrap = document.createElement("div");
        wrap.className = "table-wrap";
        const table = document.createElement("table");
        table.className = "data-table";
        table.innerHTML =
          "<thead><tr>" +
          "<th>Code</th><th>Title</th><th>Type</th><th>Hours</th><th>Units</th>" +
          "<th>Year</th><th>Owner</th><th>Serves</th><th>Status</th><th>Actions</th>" +
          "</tr></thead>";
        const tbody = document.createElement("tbody");

        groups[key].forEach(function (row) {
          const tr = document.createElement("tr");
          const archived = String(row.status).toLowerCase() === "archived";
          const typeLabel = row.subjectType === "MINOR" ? "Minor" : "Major";
          tr.innerHTML =
            "<td><strong>" +
            escapeHtml(row.code) +
            "</strong></td>" +
            "<td>" +
            escapeHtml(row.title || "—") +
            "</td>" +
            "<td>" +
            escapeHtml(typeLabel) +
            "</td>" +
            "<td>" +
            escapeHtml(row.sessionSummary || "—") +
            "</td>" +
            "<td>" +
            escapeHtml(row.units) +
            "</td>" +
            "<td>" +
            escapeHtml(row.curriculumYear) +
            "</td>" +
            "<td>" +
            escapeHtml(row.departmentName) +
            "</td>" +
            "<td>" +
            escapeHtml(row.servingDepartmentName || "—") +
            "</td>" +
            "<td><span class=\"status-badge " +
            (archived ? "status-wrong" : "status-present") +
            '">' +
            escapeHtml(row.status) +
            "</span></td>" +
            "<td class=\"row-actions\">" +
            '<button type="button" class="btn btn-secondary btn-edit" data-uid="' +
            escapeHtml(row.uid) +
            '" style="width:auto;min-width:70px">Edit</button> ' +
            (archived
              ? ""
              : '<button type="button" class="btn btn-secondary btn-archive" data-uid="' +
                escapeHtml(row.uid) +
                '" style="width:auto;min-width:80px">Archive</button>') +
            "</td>";
          tbody.appendChild(tr);
        });

        table.appendChild(tbody);
        wrap.appendChild(table);
        section.appendChild(wrap);
        curricGroupsEl.appendChild(section);
      });
  }

  async function loadCurricula(curriculumIdOrYear) {
    hideCurricMessages();
    const params = new URLSearchParams();
    const dept = document.getElementById("filter-departmentId").value || user.departmentId || "";
    if (dept && (!isDepartmentScoped || isProgramHead)) params.set("departmentId", dept);
    if (curriculumIdOrYear) {
      if (String(curriculumIdOrYear).length > 8 && String(curriculumIdOrYear).indexOf(" ") === -1) {
        params.set("curriculumId", String(curriculumIdOrYear));
      } else {
        params.set("curriculumYear", String(curriculumIdOrYear));
      }
    } else if (selectedCurriculumId) {
      params.set("curriculumId", selectedCurriculumId);
    }
    const qs = params.toString() ? "?" + params.toString() : "";
    const res = await Api.api("/subjects/curricula.php" + qs);
    const data = (res && res.data) || {};
    const list = data.curricula || [];
    selectedCurriculumId = data.curriculumId ? String(data.curriculumId) : "";
    selectedCurriculum = data.selectedCurriculum || null;
    selectedCurriculumYear =
      Number((selectedCurriculum && selectedCurriculum.curriculumYear) || data.curriculumYear) || 0;
    defaultAddYear = selectedCurriculumYear || 0;
    renderCurriculumCards(list, selectedCurriculumId);
    renderCompare(data.compare || null);
    renderCurriculumSubjects(data.subjects || []);
    if (selectedCurriculum) {
      document.getElementById("curric-import-year").placeholder =
        "Default " + selectedCurriculumYear + " from CSV";
    }
  }

  async function activateCurriculum(curriculumId, active) {
    hideCurricMessages();
    const payload = {
      curriculumId: curriculumId,
      active: active !== false,
    };
    const dept = document.getElementById("filter-departmentId").value || user.departmentId || "";
    if (dept && (!isDepartmentScoped || isProgramHead)) {
      payload.departmentId = dept;
    }
    await Api.api("/subjects/curriculum-activate.php", {
      method: "POST",
      body: JSON.stringify(payload),
    });
    curricStatusTab = active === false ? "inactive" : "active";
    await loadCurricula(curriculumId);
    showCurricSuccess(
      active === false ? "Curriculum set to Inactive." : "Curriculum set to Active."
    );
  }

  document.querySelectorAll(".module-tab[data-pane]").forEach(function (tab) {
    tab.addEventListener("click", function () {
      setPane(tab.getAttribute("data-pane"));
    });
  });

  document.querySelectorAll(".curric-status-tabs .module-tab").forEach(function (tab) {
    tab.addEventListener("click", function () {
      const next = tab.getAttribute("data-curric-status") || "active";
      if (curricStatusTab === next) return;
      curricStatusTab = next;
      renderCurriculumCards(lastCurriculumList, selectedCurriculumId);
    });
  });

  curricYearsEl.addEventListener("click", function (e) {
    const downloadBtn = e.target.closest(".btn-download-curric");
    if (downloadBtn) {
      e.stopPropagation();
      const curriculumId = downloadBtn.getAttribute("data-curriculum-id");
      const year = Number(downloadBtn.getAttribute("data-year"));
      if (curriculumId) selectedCurriculumId = curriculumId;
      if (year) selectedCurriculumYear = year;
      downloadCurriculumCsv();
      return;
    }

    if (e.target.closest(".curric-status-toggle")) return;

    const card = e.target.closest(".curriculum-year-card");
    if (!card) return;
    const curriculumId = card.getAttribute("data-curriculum-id");
    const year = Number(card.getAttribute("data-year"));
    loadCurricula(curriculumId || year || undefined).catch(function (err) {
      showCurricError(err.message || "Failed to load curriculum.");
    });
  });

  curricYearsEl.addEventListener("change", function (e) {
    const toggle = e.target.closest(".curric-status-toggle-input");
    if (!toggle) return;
    e.stopPropagation();
    const curriculumId = toggle.getAttribute("data-curriculum-id");
    if (!curriculumId) return;
    const makeActive = !!toggle.checked;
    activateCurriculum(curriculumId, makeActive).catch(function (err) {
      toggle.checked = !makeActive;
      showCurricError(err.message || "Failed to update curriculum status.");
    });
  });

  curricGroupsEl.addEventListener("click", handleSubjectTableClick);

  document.getElementById("curric-add-btn").addEventListener("click", function () {
    defaultAddYear = selectedCurriculumYear || defaultAddYear;
    openModal(null);
  });

  function filenameFromDisposition(header, fallback) {
    const raw = String(header || "");
    const utf = raw.match(/filename\*=UTF-8''([^;]+)/i);
    if (utf && utf[1]) {
      try {
        return decodeURIComponent(utf[1]);
      } catch (ignore) {}
    }
    const quoted = raw.match(/filename="([^"]+)"/i);
    if (quoted && quoted[1]) return quoted[1];
    const plain = raw.match(/filename=([^;]+)/i);
    if (plain && plain[1]) return plain[1].trim();
    return fallback;
  }

  async function downloadCurriculumCsv() {
    hideCurricMessages();
    if (!selectedCurriculumId && !selectedCurriculumYear) {
      showCurricError("Select a curriculum card first, then download.");
      return;
    }
    const params = new URLSearchParams();
    if (selectedCurriculumId) {
      params.set("curriculumId", selectedCurriculumId);
    } else {
      params.set("curriculumYear", String(selectedCurriculumYear));
    }
    const dept =
      document.getElementById("curric-import-departmentId").value ||
      document.getElementById("filter-departmentId").value ||
      user.departmentId ||
      "";
    if (dept) {
      params.set("departmentId", dept);
    }

    const headers = { Accept: "text/csv" };
    const token = Api.getToken && Api.getToken();
    if (token) {
      headers.Authorization = "Bearer " + token;
    }

    const fallbackName =
      "curriculum-" +
      (selectedCurriculum && selectedCurriculum.majorName
        ? String(selectedCurriculum.majorName).replace(/[^A-Za-z0-9_-]+/g, "-") + "-"
        : "") +
      (selectedCurriculumYear || "export") +
      ".csv";
    const btn = document.getElementById("curric-download-btn");
    const buttons = [btn, document.getElementById("curric-download-link")].filter(Boolean);
    buttons.forEach(function (el) {
      el.disabled = true;
    });
    try {
      const response = await fetch(Api.apiBase() + "/subjects/export.php?" + params.toString(), {
        credentials: "include",
        headers: headers,
      });
      const type = response.headers.get("Content-Type") || "";
      if (!response.ok || type.indexOf("json") !== -1) {
        let message = "Download failed.";
        try {
          const payload = await response.json();
          message = (payload && payload.error) || message;
        } catch (ignore) {}
        throw new Error(message);
      }
      const blob = await response.blob();
      if (!blob || blob.size < 20) {
        throw new Error("Download was empty. Select a curriculum that has subjects.");
      }
      const url = URL.createObjectURL(blob);
      const a = document.createElement("a");
      a.href = url;
      a.download = filenameFromDisposition(response.headers.get("Content-Disposition"), fallbackName);
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(url);
      const label = selectedCurriculum
        ? curriculumCardLabel(selectedCurriculum)
        : String(selectedCurriculumYear);
      showCurricSuccess(
        "Downloaded " +
          label +
          " as CSV (same columns as the import template: code, title, year, hours, units)."
      );
    } catch (err) {
      showCurricError(err.message || "Download failed.");
    } finally {
      buttons.forEach(function (el) {
        el.disabled = false;
      });
    }
  }

  document.getElementById("curric-download-btn").addEventListener("click", function () {
    downloadCurriculumCsv();
  });
  document.getElementById("curric-download-link").addEventListener("click", function () {
    downloadCurriculumCsv();
  });

  document.getElementById("curric-import-form").addEventListener("submit", async function (e) {
    e.preventDefault();
    hideCurricMessages();
    const fileInput = document.getElementById("curric-import-file");
    const report = document.getElementById("curric-import-report");
    const btn = document.getElementById("curric-import-submit");
    if (!fileInput.files || !fileInput.files[0]) {
      showCurricError("Choose the curriculum CSV file.");
      return;
    }
    const formData = new FormData();
    formData.append("file", fileInput.files[0]);
    const importDept =
      document.getElementById("curric-import-departmentId").value || user.departmentId || "";
    if (importDept) {
      formData.append("departmentId", importDept);
    }
    const yearOverride = document.getElementById("curric-import-year").value.trim();
    if (yearOverride) {
      formData.append("curriculumYear", yearOverride);
    }
    if (selectedCurriculumId) {
      formData.append("curriculumId", selectedCurriculumId);
    }
    btn.disabled = true;
    report.hidden = true;
    try {
      const result = await Api.api("/subjects/import.php", {
        method: "POST",
        body: formData,
      });
      const failed = result.data.failed || [];
      report.hidden = false;
      report.innerHTML =
        "<strong>Import complete</strong>: " +
        (result.data.createdCount || 0) +
        " created, " +
        (result.data.updatedCount || 0) +
        " updated, " +
        (result.data.skippedCount || 0) +
        " unchanged, " +
        (result.data.failedCount || 0) +
        " failed." +
        (failed.length
          ? "<ul>" +
            failed
              .slice(0, 12)
              .map(function (row) {
                return (
                  "<li>Row " +
                  escapeHtml(row.row || "?") +
                  (row.code ? " (" + escapeHtml(row.code) + ")" : "") +
                  ": " +
                  escapeHtml(row.error || "failed") +
                  "</li>"
                );
              })
              .join("") +
            "</ul>"
          : "");
      showCurricSuccess(
        "Imported " +
          (result.data.createdCount || 0) +
          " new and updated " +
          (result.data.updatedCount || 0) +
          " existing subject(s)."
      );
      fileInput.value = "";
      await loadSubjects();
      await loadCurricula(
        (result.data.curriculumId && String(result.data.curriculumId)) ||
          selectedCurriculumId ||
          Number(result.data.curriculumYear) ||
          undefined
      );
    } catch (err) {
      showCurricError(err.message || "Import failed.");
    } finally {
      btn.disabled = false;
    }
  });

  document.getElementById("curric-create-form").addEventListener("submit", async function (e) {
    e.preventDefault();
    hideCurricMessages();
    const btn = document.getElementById("curric-create-submit");
    const payload = {
      majorName: document.getElementById("curric-create-majorName").value.trim(),
      curriculumYear: Number(document.getElementById("curric-create-year").value),
      setActive: document.getElementById("curric-create-setActive").checked,
    };
    const dept =
      document.getElementById("curric-create-departmentId").value ||
      document.getElementById("filter-departmentId").value ||
      user.departmentId ||
      "";
    if (dept) payload.departmentId = dept;

    btn.disabled = true;
    try {
      const result = await Api.api("/subjects/curriculum-create.php", {
        method: "POST",
        body: JSON.stringify(payload),
      });
      const created = result && result.data && result.data.curriculum;
      showCurricSuccess(
        "Curriculum added" + (created && created.isActive ? " and set as active." : ".")
      );
      document.getElementById("curric-create-majorName").value = "";
      await loadCurricula(created && created.uid ? created.uid : undefined);
    } catch (err) {
      showCurricError(err.message || "Failed to add curriculum.");
    } finally {
      btn.disabled = false;
    }
  });

  try {
    await loadDepartments();
    syncTypeFields();
    syncSessionHint();
    await loadSubjects();
  } catch (err) {
    showError(err.message || "Failed to load subjects.");
  }
})();
