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
      const room = (row.roomName || row.roomLabel || "").trim();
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

  async function load() {
    try {
      const result = await Api.api("/student/schedule.php");
      const rows = result.data.schedules || [];
      const term = result.data.term;
      const termChip = document.getElementById("term-chip");
      if (termChip && term) {
        termChip.textContent = term.label || "Sem " + term.semester;
      }
      lastRows = rows;
      lastBlockLabel = blockText(result.data);
      lastStatus = statusText(result.data);
      lastYearLevel = String(result.data.yearLevel || "");
      const blockChip = document.getElementById("block-chip");
      blockChip.textContent = "Block: " + lastBlockLabel;
      blockChip.hidden = false;
      const statusChip = document.getElementById("status-chip");
      statusChip.textContent = "Status: " + lastStatus;
      statusChip.classList.toggle("status-chip--irregular", lastStatus === "Irregular");
      statusChip.hidden = false;
      lastTermLabel = term ? term.label || "Sem " + term.semester : "";
      downloadBtn.disabled = !rows.length;
      document.getElementById("result-count").textContent = String(rows.length);
      const body = document.getElementById("schedule-body");

      if (!rows.length) {
        gridEl.innerHTML = "";
        body.innerHTML = "";
        emptyEl.hidden = false;
        return;
      }

      emptyEl.hidden = true;
      gridEl.innerHTML = window.renderScheduleGrid(toGridBlocks(rows));

      body.innerHTML = rows
        .map(function (row) {
          return (
            "<tr>" +
            "<td class=\"cell-strong\">" +
            escapeHtml(row.subjectCode) +
            '<div class="cell-muted">' +
            escapeHtml(row.subjectName) +
            "</div></td>" +
            "<td>" +
            escapeHtml(instructorLabel(row)) +
            "</td>" +
            "<td>" +
            escapeHtml(blockLabel(row)) +
            "</td>" +
            "<td>" +
            escapeHtml(row.day) +
            " " +
            escapeHtml(row.startTime) +
            "–" +
            escapeHtml(row.endTime) +
            "</td>" +
            "<td>" +
            escapeHtml(row.roomLabel) +
            "</td>" +
            "</tr>"
          );
        })
        .join("");
    } catch (err) {
      alertEl.textContent = err.message || "Unable to load schedule.";
      alertEl.classList.add("show");
    }
  }

  load();
})();
