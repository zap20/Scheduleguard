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
  const countEl = document.getElementById("result-count");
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

  function queryString() {
    const params = new URLSearchParams();
    const type = document.getElementById("filter-roomType").value;
    const q = document.getElementById("filter-q").value.trim();
    if (type) params.set("roomType", type);
    if (q) params.set("q", q);
    const s = params.toString();
    return s ? "?" + s : "";
  }

  function renderRooms(rows) {
    rooms = rows;
    countEl.textContent = String(rows.length);
    bodyEl.innerHTML = "";
    if (rows.length === 0) {
      emptyEl.hidden = false;
      return;
    }
    emptyEl.hidden = true;
    const order = [];
    const byBuilding = {};
    rows.forEach(function (row) {
      const key = String(row.building || "");
      if (!byBuilding[key]) {
        byBuilding[key] = [];
        order.push(key);
      }
      byBuilding[key].push(row);
    });
    bodyEl.innerHTML = order
      .map(function (building) {
        const list = byBuilding[building];
        return (
          '<section class="room-group' +
          (list.length > 8 ? " room-group--wide" : "") +
          '" aria-label="' +
          escapeHtml(building) +
          ' rooms"><div class="room-group__head"><h3>' +
          escapeHtml(building || "No building") +
          '</h3><span class="room-group__count">' +
          list.length +
          (list.length === 1 ? " room" : " rooms") +
          '</span></div><div class="room-tiles">' +
          list
            .map(function (row) {
              return (
                '<div class="room-tile"><div class="room-tile__top"><div class="room-tile__name">' +
                escapeHtml(row.name) +
                '</div><span class="room-tile__type' +
                (row.roomType === "LAB" ? " room-tile__type--lab" : "") +
                '">' +
                escapeHtml(row.roomType) +
                '</span></div><div class="room-tile__cap">Capacity ' +
                escapeHtml(row.capacity) +
                '</div><div class="room-tile__foot"><span class="room-tile__overlap">' +
                (row.allowOverlap ? "Overlap on" : "") +
                '</span><button type="button" class="btn btn-secondary btn-small btn-edit" data-uid="' +
                escapeHtml(row.uid) +
                '">Edit</button></div></div>'
              );
            })
            .join("") +
          "</div></section>"
        );
      })
      .join("");
  }

  async function loadRooms() {
    hideMessages();
    const res = await Api.api("/rooms/index.php" + queryString());
    if (!res || !res.data) {
      throw new Error((res && res.error) || "Rooms response was incomplete.");
    }
    renderRooms(res.data.rooms || []);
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

  document.getElementById("filter-form").addEventListener("submit", function (e) {
    e.preventDefault();
    loadRooms().catch(function (err) {
      showError(err.message || "Failed to load rooms.");
    });
  });

  bodyEl.addEventListener("click", function (e) {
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
