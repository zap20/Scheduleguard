(async function () {
  "use strict";

  const Att = window.ScheduleGuardAttendance;
  const Api = window.ScheduleGuardApi;
  const user = await Att.requireRole(["Dean"]);
  if (!user) return;

  let rooms = [];

  const alertEl = document.getElementById("rooms-alert");
  const successEl = document.getElementById("rooms-success");
  const bodyEl = document.getElementById("rooms-body");
  const emptyEl = document.getElementById("rooms-empty");
  const modal = document.getElementById("room-modal");
  const form = document.getElementById("room-form");

  document.getElementById("user-label").textContent =
    user.firstName + " " + user.lastName + " (" + user.role + ")";
  Att.bindLogout(document.getElementById("logout-btn"));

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

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  // Bookable week used for the usage bars: 07:00-21:00, Monday to Saturday.
  const WEEK_HOURS = 84;
  const DAY_HOURS = 14;
  const DAYS = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];

  let filter = "all";
  let selectedId = "";
  let confirmDeleteId = "";

  function isCampus(row) {
    return String(row.building || "").trim().toLowerCase() === "campus" ||
      venueSuggestsOverlap(row.building, row.name);
  }

  function kindOf(row) {
    if (isCampus(row)) return { cls: "campus", label: "Campus" };
    if (row.roomType === "LAB") return { cls: "lab", label: "Lab" };
    return { cls: "lecture", label: "Lecture" };
  }

  function usageOf(row) {
    return row.usage || { meetings: 0, hours: 0, days: {} };
  }

  function percent(hours, total) {
    return Math.round((Number(hours) / total) * 100);
  }

  function roomLabel(row) {
    const b = String(row.building || "").trim();
    const nm = String(row.name || "").trim();
    return !b || b === nm ? nm : b + " " + nm;
  }

  // Names that look like a duplicate ("304.") or a placeholder ("TBA").
  function nameWarning(row) {
    const nm = String(row.name || "").trim();
    if (/^tba$/i.test(nm)) return "This looks like a placeholder, not a real room.";
    if (/[.,]$/.test(nm)) {
      return "This name ends with punctuation. It may be a duplicate of another room.";
    }
    return "";
  }

  const FILTERS = [
    ["all", "All", function () { return true; }],
    ["lab", "Lab", function (r) { return kindOf(r).cls === "lab"; }],
    ["lecture", "Lecture", function (r) { return kindOf(r).cls === "lecture"; }],
    ["campus", "Gym and campus", isCampus],
    ["free", "Not used", function (r) { return !Number(usageOf(r).hours); }],
  ];

  function visibleRooms() {
    const test = FILTERS.find(function (f) { return f[0] === filter; })[2];
    const q = document.getElementById("filter-q").value.trim().toLowerCase();
    return rooms.filter(function (r) {
      return test(r) && (!q || (r.building + " " + r.name).toLowerCase().indexOf(q) !== -1);
    });
  }

  function tileHtml(label, value, sub) {
    return '<div class="rm-tile"><span class="rm-tile__label">' + escapeHtml(label) +
      '</span><strong>' + escapeHtml(value) + '</strong><span class="rm-tile__sub">' +
      escapeHtml(sub) + "</span></div>";
  }

  function renderTiles() {
    const count = function (key) {
      return rooms.filter(FILTERS.find(function (f) { return f[0] === key; })[2]).length;
    };
    const free = count("free");
    const total = rooms.reduce(function (sum, r) { return sum + Number(usageOf(r).hours || 0); }, 0);
    const busiest = rooms.slice().sort(function (a, b) {
      return usageOf(b).hours - usageOf(a).hours;
    })[0];
    const hasBusy = busiest && usageOf(busiest).hours > 0;
    document.getElementById("rm-tiles").innerHTML =
      tileHtml("Rooms", rooms.length, count("lab") + " lab · " + count("lecture") + " lecture · " + count("campus") + " campus") +
      tileHtml("In use this term", rooms.length - free, free + " have no classes") +
      tileHtml("Hours booked a week", Math.round(total * 10) / 10, "across all rooms") +
      tileHtml("Busiest room", hasBusy ? percent(usageOf(busiest).hours, WEEK_HOURS) + "%" : "—", hasBusy ? roomLabel(busiest) : "no bookings yet");
    document.getElementById("rm-chips").innerHTML = FILTERS.map(function (f) {
      return '<button type="button" class="rm-chip" data-filter="' + f[0] + '" aria-pressed="' +
        (filter === f[0]) + '">' + escapeHtml(f[1]) + " " + count(f[0]) + "</button>";
    }).join("");
  }

  function cardHtml(row) {
    const kind = kindOf(row);
    const u = usageOf(row);
    const p = percent(u.hours, WEEK_HOURS);
    return '<button type="button" class="rm-card" data-uid="' + escapeHtml(row.uid) + '" aria-pressed="' +
      (row.uid === selectedId) + '">' +
      '<span class="rm-card__top"><span class="rm-card__name">' + escapeHtml(row.name) + "</span>" +
      '<span class="rm-tag rm-tag--' + kind.cls + '">' + kind.label + "</span></span>" +
      '<span class="rm-bar"><span class="' + (p >= 75 ? "is-high" : "") + '" style="width:' + Math.min(p, 100) + '%"></span></span>' +
      '<span class="rm-card__meta"><span>' + (u.hours ? escapeHtml(u.hours) + " h · " + p + "%" : "Free all week") +
      "</span><span>" + escapeHtml(row.capacity) + " seats</span></span>" +
      (nameWarning(row) ? '<span class="rm-warn">Check name</span>' : "") +
      "</button>";
  }

  function renderDetail() {
    const el = document.getElementById("rm-detail");
    const row = rooms.find(function (r) { return r.uid === selectedId; });
    el.hidden = !row;
    if (!row) return;
    const u = usageOf(row);
    const warn = nameWarning(row);
    let note = u.hours ? "Use Edit to change the type, name or seats." : "No classes here this term.";
    let noteCls = "";
    if (isCampus(row)) {
      note = "Subjects restricted to Gym only or Campus grounds are held in venues like this" +
        (row.allowOverlap ? ". Overlap is on, so several classes can share a time." : ".");
      noteCls = " is-campus";
    } else if (row.allowOverlap) {
      note = "Overlap is on, so several classes can share a time.";
    }
    if (warn) {
      note = warn;
      noteCls = " is-warn";
    }
    el.innerHTML =
      '<div class="rm-detail__head"><div><h3>' + escapeHtml(roomLabel(row)) + "</h3><p>" +
      kindOf(row).label + " · " + escapeHtml(row.capacity) + " seats</p></div>" +
      '<button type="button" class="btn btn-secondary btn-small btn-edit" data-uid="' + escapeHtml(row.uid) + '">Edit</button></div>' +
      '<div class="rm-stats"><span><strong>' + escapeHtml(u.meetings) + "</strong><small>meetings</small></span>" +
      "<span><strong>" + escapeHtml(u.hours) + "</strong><small>hours a week</small></span>" +
      "<span><strong>" + percent(u.hours, WEEK_HOURS) + "%</strong><small>of " + WEEK_HOURS + " h booked</small></span></div>" +
      '<div class="rm-days"><h4>Hours by day</h4>' +
      DAYS.concat(u.days && u.days.Sun ? ["Sun"] : []).map(function (d) {
        const h = Number((u.days || {})[d] || 0);
        return '<div class="rm-day"><span>' + d + '</span><span class="rm-bar"><span style="width:' +
          Math.min(percent(h, DAY_HOURS), 100) + '%"></span></span><span>' + h + " h</span></div>";
      }).join("") +
      "</div>" +
      '<p class="rm-note' + noteCls + '">' + escapeHtml(note) + "</p>" +
      deleteHtml(row);
  }

  function deleteHtml(row) {
    const total = Number(row.totalMeetings || 0);
    if (total > 0) {
      return '<div class="rm-delete"><button type="button" class="btn btn-danger" disabled>Delete room</button>' +
        "<small>Still has " + total + " scheduled meeting" + (total === 1 ? "" : "s") +
        " across all terms. Remove or move them first.</small></div>";
    }
    if (confirmDeleteId === row.uid) {
      return '<div class="rm-delete"><strong>Delete ' + escapeHtml(roomLabel(row)) + '? This cannot be undone.</strong>' +
        '<div class="rm-delete__actions"><button type="button" class="btn btn-secondary" data-delete-cancel="1">Cancel</button>' +
        '<button type="button" class="btn btn-danger" data-delete-yes="' + escapeHtml(row.uid) + '">Yes, delete</button></div></div>';
    }
    return '<div class="rm-delete"><button type="button" class="btn btn-danger" data-delete="' + escapeHtml(row.uid) + '">Delete room</button>' +
      "<small>No scheduled meetings use this room.</small></div>";
  }

  async function removeRoom(uid) {
    try {
      hideMessages();
      await Api.api("/rooms/delete.php", { method: "POST", body: JSON.stringify({ roomId: uid }) });
      confirmDeleteId = "";
      selectedId = "";
      await loadRooms();
      showSuccess("Room deleted.");
    } catch (err) {
      confirmDeleteId = "";
      renderDetail();
      showError(err.message || "Delete failed.");
    }
  }

  function renderRooms() {
    const rows = visibleRooms();
    renderTiles();
    emptyEl.hidden = rows.length > 0;
    const byBuilding = {};
    rows.forEach(function (row) {
      const key = String(row.building || "").trim() || "No building";
      (byBuilding[key] = byBuilding[key] || []).push(row);
    });
    bodyEl.innerHTML = Object.keys(byBuilding).map(function (building) {
      const list = byBuilding[building];
      const used = list.filter(function (r) { return usageOf(r).hours > 0; }).length;
      return '<section class="rm-group"><div class="rm-group__head"><h3>' + escapeHtml(building) +
        "</h3><span>" + list.length + (list.length === 1 ? " room" : " rooms") + " · " + used +
        ' in use</span></div><div class="rm-cards">' + list.map(cardHtml).join("") + "</div></section>";
    }).join("");
    if (!rooms.some(function (r) { return r.uid === selectedId; })) {
      const first = rows.find(function (r) { return usageOf(r).hours > 0; }) || rows[0];
      selectedId = first ? first.uid : "";
      const card = selectedId && bodyEl.querySelector('.rm-card[data-uid="' + selectedId + '"]');
      if (card) card.setAttribute("aria-pressed", "true");
    }
    renderDetail();
  }

  async function loadRooms() {
    hideMessages();
    const res = await Api.api("/rooms/index.php?usage=1");
    if (!res || !res.data) {
      throw new Error((res && res.error) || "Rooms response was incomplete.");
    }
    rooms = res.data.rooms || [];
    if (res.data.term && res.data.term.label) {
      document.getElementById("rm-term").textContent = res.data.term.label;
    }
    renderRooms();
  }

  function venueSuggestsOverlap(building, name) {
    const b = String(building || "").trim();
    const n = String(name || "").trim();
    if (b.toLowerCase() === "campus") return true;
    return [b, n].some(function (part) {
      return /^(GYM|FIELD|SEAIT)\d*$/i.test(part.replace(/\s+/g, ""));
    });
  }

  function syncOverlapSuggestion() {
    const overlap = document.getElementById("room-allowOverlap");
    if (!overlap || overlap.dataset.userSet === "1") return;
    overlap.checked = venueSuggestsOverlap(
      document.getElementById("room-building").value,
      document.getElementById("room-name").value
    );
  }

  function openModal(row) {
    document.getElementById("room-modal-title").textContent = row ? "Edit room" : "Add room";
    document.getElementById("room-uid").value = row ? row.uid : "";
    document.getElementById("room-roomType").value = row ? row.roomType : "LECTURE";
    document.getElementById("room-building").value = row ? row.building : "";
    document.getElementById("room-name").value = row ? row.name : "";
    document.getElementById("room-capacity").value = row ? row.capacity : 40;
    const overlap = document.getElementById("room-allowOverlap");
    overlap.checked = row
      ? !!row.allowOverlap
      : venueSuggestsOverlap(row && row.building, row && row.name);
    overlap.dataset.userSet = row ? "1" : "";
    modal.hidden = false;
  }

  function closeModal() {
    modal.hidden = true;
    form.reset();
    document.getElementById("room-uid").value = "";
  }

  document.getElementById("room-allowOverlap").addEventListener("change", function () {
    this.dataset.userSet = "1";
  });
  document.getElementById("room-building").addEventListener("input", syncOverlapSuggestion);
  document.getElementById("room-name").addEventListener("input", syncOverlapSuggestion);

  document.getElementById("create-btn").addEventListener("click", function () {
    openModal(null);
  });
  document.getElementById("room-cancel").addEventListener("click", closeModal);
  modal.addEventListener("click", function (e) {
    if (e.target === modal) closeModal();
  });

  document.getElementById("filter-q").addEventListener("input", renderRooms);
  document.getElementById("rm-chips").addEventListener("click", function (e) {
    const chip = e.target.closest("[data-filter]");
    if (!chip) return;
    filter = chip.getAttribute("data-filter");
    renderRooms();
  });

  bodyEl.addEventListener("click", function (e) {
    const card = e.target.closest(".rm-card");
    if (!card) return;
    selectedId = card.getAttribute("data-uid");
    bodyEl.querySelectorAll(".rm-card").forEach(function (el) {
      el.setAttribute("aria-pressed", String(el === card));
    });
    renderDetail();
    // On narrow screens the detail panel sits below the list.
    if (window.matchMedia("(max-width: 1100px)").matches) {
      document.getElementById("rm-detail").scrollIntoView({ block: "nearest", behavior: "smooth" });
    }
  });

  document.getElementById("rm-detail").addEventListener("click", function (e) {
    const ask = e.target.closest("[data-delete]");
    if (ask) {
      confirmDeleteId = ask.getAttribute("data-delete");
      renderDetail();
      return;
    }
    if (e.target.closest("[data-delete-cancel]")) {
      confirmDeleteId = "";
      renderDetail();
      return;
    }
    const yes = e.target.closest("[data-delete-yes]");
    if (yes) {
      yes.disabled = true;
      removeRoom(yes.getAttribute("data-delete-yes"));
      return;
    }
    const btn = e.target.closest(".btn-edit");
    if (!btn) return;
    const row = rooms.find(function (r) {
      return r.uid === btn.getAttribute("data-uid");
    });
    if (row) openModal(row);
  });

  form.addEventListener("submit", async function (e) {
    e.preventDefault();
    const uid = document.getElementById("room-uid").value;
    const payload = {
      roomType: document.getElementById("room-roomType").value,
      building: document.getElementById("room-building").value.trim(),
      name: document.getElementById("room-name").value.trim(),
      capacity: Number(document.getElementById("room-capacity").value),
      allowOverlap: document.getElementById("room-allowOverlap").checked,
    };
    try {
      hideMessages();
      if (uid) {
        payload.roomId = uid;
        await Api.api("/rooms/update.php", {
          method: "POST",
          body: JSON.stringify(payload),
        });
        showSuccess("Room updated.");
      } else {
        await Api.api("/rooms/create.php", {
          method: "POST",
          body: JSON.stringify(payload),
        });
        showSuccess("Room created.");
      }
      closeModal();
      await loadRooms();
    } catch (err) {
      showError(err.message || "Save failed.");
    }
  });

  try {
    await loadRooms();
  } catch (err) {
    showError(err.message || "Failed to load rooms.");
  }
})();
