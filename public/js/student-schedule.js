(async function () {
  "use strict";

  const Att = window.ScheduleGuardAttendance;
  const Api = window.ScheduleGuardApi;
  const user = await Att.requireRole(["Student"]);
  if (!user) return;

  document.getElementById("user-label").textContent =
    user.firstName + " " + user.lastName;
  Att.bindLogout(document.getElementById("logout-btn"));

  const alertEl = document.getElementById("schedule-alert");
  const gridEl = document.getElementById("schedule-grid");
  const emptyEl = document.getElementById("schedule-empty");

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function instructorLabel(row) {
    const name = (row.instructor || row.facultyName || "").trim();
    return name !== "" ? name : "TBF";
  }

  function blockLabel(row) {
    return (row.blockName || "").trim() || "—";
  }

  function toGridBlocks(rows) {
    return rows.map(function (row) {
      const parts = [row.subjectCode, instructorLabel(row)];
      if (row.blockName) parts.push(row.blockName);
      const room = (row.roomLabel || row.roomName || "").trim();
      if (room) parts.push(room);
      return {
        day: row.day,
        startTime: row.startTime,
        endTime: row.endTime,
        label: parts.join(" · "),
      };
    });
  }

  const downloadBtn = document.getElementById("schedule-download");
  let lastRows = [];
  let lastTermLabel = "";
  let lastBlockLabel = "";
  let lastStatus = "";
  let lastYearLevel = "";

  // The block exactly as assigned, e.g. "BSIT 1 Block 9".
  function blockText(data) {
    const blocks = data.classBlocks || [];
    return blocks.length ? blocks.join(", ") : "No block yet";
  }

  // Regular or Irregular, as set on the student's evaluation.
  function statusText(data) {
    const t = String(data.studentType || "").trim();
    return t ? t.charAt(0).toUpperCase() + t.slice(1).toLowerCase() : "Not set";
  }

  function toMinutes(t) {
    const m = String(t || "").match(/^(\d{1,2}):(\d{2})/);
    return m ? Number(m[1]) * 60 + Number(m[2]) : NaN;
  }

  function clockLabel(mins) {
    const h = Math.floor(mins / 60);
    const m = mins % 60;
    const h12 = ((h + 11) % 12) + 1;
    return h12 + ":" + String(m).padStart(2, "0") + (h < 12 ? " AM" : " PM");
  }

  // Draw text clipped to a width, adding "…" when it does not fit.
  function fitText(ctx, text, maxWidth) {
    text = String(text || "");
    if (ctx.measureText(text).width <= maxWidth) return text;
    while (text.length > 1 && ctx.measureText(text + "…").width > maxWidth) text = text.slice(0, -1);
    return text + "…";
  }

  const SWATCHES = [
    ["#d9f3ee", "#0f766e"], ["#e0e7ff", "#4338ca"], ["#fde7d3", "#c2410c"],
    ["#fce7f3", "#be185d"], ["#e0f2fe", "#0369a1"], ["#ecfccb", "#4d7c0f"],
    ["#fef3c7", "#b45309"], ["#ede9fe", "#6d28d9"], ["#fee2e2", "#b91c1c"],
  ];

  // Renders the week grid to a PNG, always on a light background so it prints well.
  function drawSchedulePng(rows) {
    const allDays = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"];
    const used = {};
    rows.forEach(function (r) { used[String(r.day || "")] = true; });
    const days = allDays.filter(function (d, i) { return i < 5 || used[d]; });

    let start = Infinity;
    let end = -Infinity;
    rows.forEach(function (r) {
      start = Math.min(start, toMinutes(r.startTime));
      end = Math.max(end, toMinutes(r.endTime));
    });
    start = Math.floor(start / 60) * 60;
    end = Math.ceil(end / 60) * 60;

    const scale = 2;
    const W = 1600;
    const pad = 40;
    const headH = 140;
    const dayH = 44;
    const timeW = 90;
    const hourH = 72;
    const gridTop = pad + headH + dayH;
    const gridH = ((end - start) / 60) * hourH;
    const H = gridTop + gridH + pad + 24;
    const colW = (W - pad * 2 - timeW) / days.length;

    const canvas = document.createElement("canvas");
    canvas.width = W * scale;
    canvas.height = H * scale;
    const ctx = canvas.getContext("2d");
    ctx.scale(scale, scale);
    const font = function (weight, size) {
      return weight + " " + size + "px system-ui, 'Segoe UI', Roboto, Arial, sans-serif";
    };

    ctx.fillStyle = "#ffffff";
    ctx.fillRect(0, 0, W, H);

    ctx.fillStyle = "#0f172a";
    ctx.font = font(700, 30);
    ctx.textBaseline = "alphabetic";
    ctx.fillText("Weekly timetable — " + user.firstName + " " + user.lastName, pad, pad + 34);
    ctx.fillStyle = "#475569";
    ctx.font = font(400, 18);
    const sub = [user.schoolId, lastYearLevel, lastTermLabel, rows.length + " meeting" + (rows.length === 1 ? "" : "s")]
      .filter(Boolean)
      .join("  ·  ");
    ctx.fillText(sub, pad, pad + 66);

    // Block and status, each as a labelled pill.
    let px = pad;
    [
      ["Block", lastBlockLabel, "#e0f2fe", "#075985"],
      ["Status", lastStatus, lastStatus === "Irregular" ? "#fef3c7" : "#dcfce7", lastStatus === "Irregular" ? "#92400e" : "#166534"],
    ].forEach(function (pill) {
      ctx.font = font(500, 15);
      ctx.fillStyle = "#64748b";
      ctx.fillText(pill[0] + ":", px, pad + 104);
      px += ctx.measureText(pill[0] + ":").width + 8;
      ctx.font = font(700, 15);
      const tw = ctx.measureText(pill[1]).width;
      ctx.fillStyle = pill[2];
      ctx.beginPath();
      if (ctx.roundRect) ctx.roundRect(px, pad + 86, tw + 24, 28, 14);
      else ctx.rect(px, pad + 86, tw + 24, 28);
      ctx.fill();
      ctx.fillStyle = pill[3];
      ctx.fillText(pill[1], px + 12, pad + 105);
      px += tw + 24 + 28;
    });

    // Day headers
    ctx.font = font(600, 17);
    ctx.textAlign = "center";
    ctx.textBaseline = "middle";
    days.forEach(function (d, i) {
      const x = pad + timeW + i * colW;
      ctx.fillStyle = "#f1f5f9";
      ctx.fillRect(x, pad + headH, colW, dayH);
      ctx.fillStyle = "#0f172a";
      ctx.fillText(d, x + colW / 2, pad + headH + dayH / 2);
    });

    // Hour lines and labels
    ctx.textAlign = "right";
    ctx.font = font(400, 14);
    // Every half hour: solid line and dark label on the hour, dashed line and lighter label on :30.
    for (let m = start; m <= end; m += 30) {
      const y = gridTop + ((m - start) / 60) * hourH;
      const onHour = m % 60 === 0;
      ctx.strokeStyle = onHour ? "#e2e8f0" : "#f1f5f9";
      ctx.lineWidth = 1;
      ctx.setLineDash(onHour ? [] : [4, 4]);
      ctx.beginPath();
      ctx.moveTo(pad + timeW, y + 0.5);
      ctx.lineTo(W - pad, y + 0.5);
      ctx.stroke();
      ctx.setLineDash([]);
      ctx.fillStyle = onHour ? "#475569" : "#94a3b8";
      ctx.font = font(onHour ? 600 : 400, onHour ? 14 : 13);
      ctx.fillText(clockLabel(m), pad + timeW - 12, y);
    }
    days.forEach(function (_, i) {
      const x = pad + timeW + i * colW;
      ctx.strokeStyle = "#e2e8f0";
      ctx.beginPath();
      ctx.moveTo(x + 0.5, pad + headH);
      ctx.lineTo(x + 0.5, gridTop + gridH);
      ctx.stroke();
    });
    ctx.strokeStyle = "#cbd5e1";
    ctx.strokeRect(pad + timeW + 0.5, pad + headH + 0.5, colW * days.length, dayH + gridH);

    // Meetings
    const colorFor = {};
    let nextColor = 0;
    ctx.textAlign = "left";
    ctx.textBaseline = "top";
    rows.forEach(function (r) {
      const di = days.indexOf(String(r.day || ""));
      const s = toMinutes(r.startTime);
      const e = toMinutes(r.endTime);
      if (di < 0 || isNaN(s) || isNaN(e)) return;
      const code = String(r.subjectCode || "");
      if (!colorFor[code]) colorFor[code] = SWATCHES[nextColor++ % SWATCHES.length];
      const [bg, ink] = colorFor[code];
      const x = pad + timeW + di * colW + 4;
      const y = gridTop + ((s - start) / 60) * hourH + 2;
      const w = colW - 8;
      const h = ((e - s) / 60) * hourH - 4;

      ctx.fillStyle = bg;
      ctx.beginPath();
      if (ctx.roundRect) ctx.roundRect(x, y, w, h, 8);
      else ctx.rect(x, y, w, h);
      ctx.fill();
      ctx.fillStyle = ink;
      ctx.fillRect(x, y + 4, 4, h - 8);

      ctx.save();
      ctx.beginPath();
      ctx.rect(x, y, w, h);
      ctx.clip();
      const lines = [
        [font(700, 16), "#0f172a", code],
        [font(500, 13), ink, clockLabel(s) + " – " + clockLabel(e)],
        [font(400, 13), "#334155", instructorLabel(r)],
        [font(400, 13), "#334155", [r.roomLabel || r.roomName, r.blockName].filter(Boolean).join(" · ")],
      ];
      let ty = y + 8;
      lines.forEach(function (line) {
        if (!line[2] || ty + 16 > y + h) return;
        ctx.font = line[0];
        ctx.fillStyle = line[1];
        ctx.fillText(fitText(ctx, line[2], w - 22), x + 14, ty);
        ty += line[0].indexOf("700") === 0 ? 22 : 18;
      });
      ctx.restore();
    });

    ctx.fillStyle = "#94a3b8";
    ctx.font = font(400, 13);
    ctx.textBaseline = "alphabetic";
    ctx.fillText("ScheduleGuard · downloaded " + new Date().toLocaleString(), pad, H - pad / 2);

    return canvas;
  }

  downloadBtn.addEventListener("click", function () {
    if (!lastRows.length) return;
    const canvas = drawSchedulePng(lastRows);
    canvas.toBlob(function (blob) {
      if (!blob) return;
      const url = URL.createObjectURL(blob);
      const a = document.createElement("a");
      const who = (user.lastName + "-" + user.firstName).replace(/[^A-Za-z0-9-]+/g, "");
      const term = lastTermLabel.replace(/[^A-Za-z0-9]+/g, "-").replace(/^-|-$/g, "");
      a.href = url;
      a.download = "schedule-" + who + (term ? "-" + term : "") + ".png";
      document.body.appendChild(a);
      a.click();
      a.remove();
      setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
    }, "image/png");
  });

  function dayShort(day) {
    return String(day || "").slice(0, 3);
  }

  function to12(t) {
    const m = toMinutes(t);
    return clockLabel(m);
  }

  // One card per subject; a subject that meets twice a week lists both times.
  function subjectCardsHtml(rows) {
    const bySubject = {};
    const order = [];
    rows.forEach(function (row) {
      const key = row.subjectCode || row.subjectName;
      if (!bySubject[key]) {
        bySubject[key] = { row: row, meetings: [] };
        order.push(key);
      }
      bySubject[key].meetings.push(row);
    });
    order.sort();
    return order.map(function (key) {
      const s = bySubject[key];
      const r = s.row;
      const tbf = instructorLabel(r) === "TBF";
      const meetings = s.meetings.map(function (m) {
        const room = (m.roomLabel || "").trim();
        return (
          '<li><span class="stu-card__day">' + escapeHtml(dayShort(m.day)) + "</span>" +
          '<span class="stu-card__time">' + escapeHtml(to12(m.startTime) + " – " + to12(m.endTime)) + "</span>" +
          (room ? '<span class="stu-card__room">' + escapeHtml(room) + "</span>" : "") +
          "</li>"
        );
      }).join("");
      return (
        '<article class="stu-card">' +
        '<div class="stu-card__head">' +
        '<span class="stu-card__code">' + escapeHtml(r.subjectCode || "") + "</span>" +
        '<span class="stu-card__block">' + escapeHtml(blockLabel(r)) + "</span>" +
        "</div>" +
        '<h3 class="stu-card__title">' + escapeHtml(r.subjectName || "") + "</h3>" +
        '<p class="stu-card__who' + (tbf ? " is-tbf" : "") + '">' +
        '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c1-4 4-6 8-6s7 2 8 6"/></svg>' +
        escapeHtml(tbf ? "Instructor TBF" : instructorLabel(r)) +
        "</p>" +
        '<ul class="stu-card__times">' + meetings + "</ul>" +
        "</article>"
      );
    }).join("");
  }

  function greeting(name) {
    const h = new Date().getHours();
    const part = h < 12 ? "Good morning" : h < 18 ? "Good afternoon" : "Good evening";
    return part + ", " + name;
  }

  async function loadBlocking() {
    try {
      const res = await Api.api("/dashboard/summary.php");
      const b = res.data && res.data.dashboard && res.data.dashboard.blocking;
      if (!b) return;
      const blocked = !b.cleared;
      const banner = document.getElementById("blocking-banner");
      banner.classList.toggle("is-ok", !blocked);
      banner.classList.toggle("is-danger", blocked);
      document.getElementById("blocking-title").textContent =
        blocked ? "Blocked from enrollment" : "Cleared for enrollment";
      document.getElementById("blocking-text").textContent = blocked
        ? b.reason ? "Reason: " + b.reason : "You have an active hold."
        : "You have no active holds.";
      banner.hidden = false;
    } catch (err) {
      /* the rest of the page still works */
    }
  }

  async function load() {
    try {
      const result = await Api.api("/student/schedule.php");
      const rows = result.data.schedules || [];
      const term = result.data.term;
      lastRows = rows;
      lastBlockLabel = blockText(result.data);
      lastStatus = statusText(result.data);
      lastYearLevel = String(result.data.yearLevel || "");
      lastTermLabel = term ? term.label || "Sem " + term.semester : "";
      document.getElementById("term-chip").textContent =
        lastTermLabel.replace(/\s+Sem\s+/, " · Sem ") || "—";
      document.getElementById("block-chip").textContent = lastBlockLabel;
      const statusChip = document.getElementById("status-chip");
      statusChip.textContent = lastStatus;
      statusChip.classList.toggle("stu-status--irregular", lastStatus === "Irregular");
      downloadBtn.disabled = !rows.length;
      document.getElementById("result-count").textContent = String(rows.length);

      const codes = {};
      rows.forEach(function (r) { codes[r.subjectCode || r.subjectName] = true; });
      document.getElementById("subject-count").textContent = String(Object.keys(codes).length);

      const cardsEl = document.getElementById("subject-cards");
      const subjectEmpty = document.getElementById("subject-empty");
      if (!rows.length) {
        gridEl.innerHTML = "";
        cardsEl.innerHTML = "";
        emptyEl.hidden = false;
        subjectEmpty.hidden = false;
        return;
      }

      emptyEl.hidden = true;
      subjectEmpty.hidden = true;
      gridEl.innerHTML = window.renderScheduleGrid(toGridBlocks(rows));
      cardsEl.innerHTML = subjectCardsHtml(rows);
    } catch (err) {
      alertEl.textContent = err.message || "Unable to load schedule.";
      alertEl.classList.add("show");
    }
  }

  // The sidebar's Dashboard and Student schedule links point at sections of this
  // page: scroll to them, and keep the link for the section in view highlighted.
  function bindSectionNav() {
    const links = Array.prototype.slice.call(
      document.querySelectorAll('.drawer-nav a[href^="student-schedule.html#"]')
    );
    if (!links.length) return;
    const targets = links.map(function (a) {
      return document.getElementById(a.getAttribute("href").split("#")[1]);
    });

    function setActive(index) {
      links.forEach(function (a, i) {
        a.classList.toggle("is-active", i === index);
        if (i === index) a.setAttribute("aria-current", "location");
        else a.removeAttribute("aria-current");
      });
    }

    links.forEach(function (a, i) {
      a.addEventListener("click", function (e) {
        const target = targets[i];
        if (!target) return;
        e.preventDefault();
        if (i === 0) window.scrollTo({ top: 0, behavior: "smooth" });
        else target.scrollIntoView({ behavior: "smooth", block: "start" });
        history.replaceState(null, "", "#" + target.id);
        setActive(i);
      });
    });

    function spy() {
      const line = window.innerHeight * 0.35;
      let current = 0;
      targets.forEach(function (t, i) {
        if (t && t.getBoundingClientRect().top <= line) current = i;
      });
      setActive(current);
    }
    window.addEventListener("scroll", spy, { passive: true });
    spy();
  }

  const title = document.querySelector("[data-shell-title]");
  if (title) title.textContent = greeting(user.firstName);

  await Promise.all([load(), loadBlocking()]);
  bindSectionNav();
  if (window.location.hash) {
    const target = document.getElementById(window.location.hash.slice(1));
    if (target && target.id !== "overview") target.scrollIntoView({ block: "start" });
  }
})();
