/**
 * Reusable weekly schedule grid.
 *
 * Usage:
 *   const html = ScheduleGrid.renderScheduleGrid(classBlocks, {
 *     startHour: 7,          // inclusive, default 7 (7:00 AM)
 *     endHour: 21,           // exclusive end as hour+fraction, default 21 (9:00 PM)
 *     // or: startTime: "07:00", endTime: "21:00"
 *   });
 *   container.innerHTML = html;
 *
 * Each class block:
 *   {
 *     day: "Mon" | "Monday" | "Tue" | ...,  // case-insensitive aliases accepted
 *     startTime: "08:00" | "8:00 AM" | "08:00:00",
 *     endTime: "09:30",
 *     label: "CS101 · Lab 101 · Fiona Faculty"  // free-form display text
 *   }
 */
(function (window) {
  "use strict";

  const DAY_ORDER = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];
  const GRID_DAY_START_MINUTES = 7 * 60;
  const GRID_DAY_END_MINUTES = 21 * 60;
  const DEFAULT_GRID_OPTIONS = {
    startTime: "07:00",
    endTime: "21:00",
  };
  const DAY_ALIASES = {
    mon: "Mon",
    monday: "Mon",
    tue: "Tue",
    tues: "Tue",
    tuesday: "Tue",
    wed: "Wed",
    wednesday: "Wed",
    thu: "Thu",
    thur: "Thu",
    thurs: "Thu",
    thursday: "Thu",
    fri: "Fri",
    friday: "Fri",
    sat: "Sat",
    saturday: "Sat",
    sun: "Sun",
    sunday: "Sun",
  };

  function pad2(n) {
    return String(n).padStart(2, "0");
  }

  function timePeriod(totalMinutes) {
    const h24 = Math.floor(totalMinutes / 60) % 24;
    return h24 >= 12 ? "PM" : "AM";
  }

  function minutesToClock(totalMinutes) {
    const h24 = Math.floor(totalMinutes / 60) % 24;
    const m = totalMinutes % 60;
    const h12 = h24 % 12 === 0 ? 12 : h24 % 12;
    return pad2(h12) + ":" + pad2(m);
  }

  function minutesToLabel(totalMinutes) {
    return minutesToClock(totalMinutes) + " " + timePeriod(totalMinutes);
  }

  function formatSlotRange(startMin, endMin) {
    const startPeriod = timePeriod(startMin);
    const endPeriod = timePeriod(endMin);
    if (startPeriod === endPeriod) {
      return minutesToClock(startMin) + "-" + minutesToClock(endMin) + " " + startPeriod;
    }
    return minutesToLabel(startMin) + "–" + minutesToLabel(endMin);
  }

  /**
   * Parse "HH:MM", "HH:MM:SS", or "H:MM AM/PM" into minutes from midnight.
   */
  function parseTimeToMinutes(value) {
    if (typeof value === "number" && Number.isFinite(value)) {
      return Math.round(value);
    }

    const raw = String(value || "").trim();
    if (!raw) return null;

    const ampm = raw.match(/^(\d{1,2}):(\d{2})(?::(\d{2}))?\s*([AaPp][Mm])$/);
    if (ampm) {
      let h = parseInt(ampm[1], 10);
      const m = parseInt(ampm[2], 10);
      const ap = ampm[4].toLowerCase();
      if (ap === "am" && h === 12) h = 0;
      else if (ap === "pm" && h !== 12) h += 12;
      return h * 60 + m;
    }

    const mil = raw.match(/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/);
    if (mil) {
      const h = parseInt(mil[1], 10);
      const m = parseInt(mil[2], 10);
      if (h > 23 || m > 59) return null;
      return h * 60 + m;
    }

    return null;
  }

  function hourOptionToMinutes(hourValue, fallback) {
    if (hourValue === undefined || hourValue === null || hourValue === "") {
      return fallback;
    }
    if (typeof hourValue === "string" && hourValue.indexOf(":") !== -1) {
      const parsed = parseTimeToMinutes(hourValue);
      return parsed === null ? fallback : parsed;
    }
    const n = Number(hourValue);
    if (!Number.isFinite(n)) return fallback;
    // Allow 20.5 => 20:30
    return Math.round(n * 60);
  }

  function normalizeDay(day) {
    if (day === undefined || day === null) return null;
    const key = String(day).trim().toLowerCase();
    return DAY_ALIASES[key] || null;
  }

  /** Round start down / end up to 30-minute boundaries. */
  function roundOutwardToSlot(startMin, endMin) {
    const start = Math.floor(startMin / 30) * 30;
    let end = Math.ceil(endMin / 30) * 30;
    if (end <= start) end = start + 30;
    return { start, end };
  }

  function buildSlots(rangeStart, rangeEnd) {
    const slots = [];
    for (let t = rangeStart; t < rangeEnd; t += 30) {
      slots.push({ start: t, end: t + 30, label: formatSlotRange(t, t + 30) });
    }
    return slots;
  }

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  /**
   * Normalize and clamp blocks into the visible grid window.
   */
  function prepareBlocks(classBlocks, rangeStart, rangeEnd) {
    const prepared = [];

    (classBlocks || []).forEach(function (raw, index) {
      const day = normalizeDay(raw.day);
      const startMin = parseTimeToMinutes(raw.startTime);
      const endMin = parseTimeToMinutes(raw.endTime);
      if (!day || startMin === null || endMin === null || endMin <= startMin) {
        return;
      }

      const rounded = roundOutwardToSlot(startMin, endMin);
      let start = Math.max(rounded.start, rangeStart);
      let end = Math.min(rounded.end, rangeEnd);
      if (end <= start) {
        return; // entirely outside operating hours
      }

      prepared.push({
        id: raw.id || "block-" + index,
        day: day,
        start: start,
        end: end,
        label: raw.label == null ? "" : String(raw.label),
        scheduleId:
          raw.scheduleId != null
            ? String(raw.scheduleId)
            : raw.uid != null
              ? String(raw.uid)
              : "",
        meta: raw,
      });
    });

    prepared.sort(function (a, b) {
      if (a.day !== b.day) {
        return DAY_ORDER.indexOf(a.day) - DAY_ORDER.indexOf(b.day);
      }
      if (a.start !== b.start) return a.start - b.start;
      return a.end - b.end;
    });

    return prepared;
  }

  /**
   * Place blocks into per-day slot maps with rowspan + overlap stacking.
   *
   * dayMaps[day][slotIndex] =
   *   { kind: "empty" }
   *   { kind: "start", labels: [...], rowspan, overlap: boolean }
   *   { kind: "covered" }
   */
  function placeBlocks(blocks, slots) {
    const slotIndexByStart = {};
    slots.forEach(function (slot, idx) {
      slotIndexByStart[slot.start] = idx;
    });

    const dayMaps = {};
    DAY_ORDER.forEach(function (day) {
      dayMaps[day] = slots.map(function () {
        return { kind: "empty" };
      });
    });

    blocks.forEach(function (block) {
      const item = {
        label: block.label,
        scheduleId: block.scheduleId == null ? "" : String(block.scheduleId),
      };
      const startIdx = slotIndexByStart[block.start];
      if (startIdx === undefined) return;
      const rowspan = Math.max(1, (block.end - block.start) / 30);
      const endIdx = startIdx + rowspan;

      const map = dayMaps[block.day];
      let conflict = false;
      let hostIdx = startIdx;

      for (let i = startIdx; i < endIdx; i++) {
        const cell = map[i];
        if (cell.kind === "start") {
          conflict = true;
          hostIdx = i;
          break;
        }
        if (cell.kind === "covered") {
          conflict = true;
          // Walk back to the owning start cell.
          let j = i;
          while (j > 0 && map[j].kind === "covered") j--;
          if (map[j].kind === "start") hostIdx = j;
          break;
        }
      }

      if (!conflict) {
        map[startIdx] = {
          kind: "start",
          labels: [item.label],
          items: [item],
          rowspan: rowspan,
          overlap: false,
        };
        for (let i = startIdx + 1; i < endIdx; i++) {
          map[i] = { kind: "covered" };
        }
        return;
      }

      // Overlap: stack onto the existing start cell and extend rowspan if needed.
      const host = map[hostIdx];
      if (host.kind !== "start") {
        // Fallback: force a start at this slot.
        map[startIdx] = {
          kind: "start",
          labels: [item.label],
          items: [item],
          rowspan: rowspan,
          overlap: true,
        };
        for (let i = startIdx + 1; i < endIdx; i++) {
          if (map[i].kind === "empty") map[i] = { kind: "covered" };
        }
        return;
      }

      host.labels.push(item.label);
      host.items = host.items || [];
      host.items.push(item);
      host.overlap = true;
      const hostEnd = hostIdx + host.rowspan;
      const neededEnd = Math.max(hostEnd, endIdx);
      if (neededEnd > hostEnd) {
        for (let i = hostEnd; i < neededEnd; i++) {
          if (map[i].kind === "start") {
            // Absorb another block's labels if we extend over it.
            host.labels = host.labels.concat(map[i].labels || []);
            host.items = (host.items || []).concat(map[i].items || []);
            host.overlap = true;
          }
          map[i] = { kind: "covered" };
        }
        host.rowspan = neededEnd - hostIdx;
      }
    });

    return dayMaps;
  }

  function computeFitRange(classBlocks, padMinutes) {
    let minStart = null;
    let maxEnd = null;
    (classBlocks || []).forEach(function (raw) {
      const startMin = parseTimeToMinutes(raw.startTime);
      const endMin = parseTimeToMinutes(raw.endTime);
      if (startMin === null || endMin === null || endMin <= startMin) return;
      if (minStart === null || startMin < minStart) minStart = startMin;
      if (maxEnd === null || endMin > maxEnd) maxEnd = endMin;
    });
    if (minStart === null || maxEnd === null) {
      return { start: GRID_DAY_START_MINUTES, end: GRID_DAY_END_MINUTES };
    }
    const pad = padMinutes == null ? 30 : padMinutes;
    const start = Math.max(0, Math.floor((minStart - pad) / 30) * 30);
    let end = Math.min(24 * 60, Math.ceil((maxEnd + pad) / 30) * 30);
    if (end <= start + 30) end = start + 60;
    return { start: start, end: end };
  }

  function resolveDayColumns(classBlocks, options) {
    if (Array.isArray(options.days) && options.days.length) {
      return options.days
        .map(normalizeDay)
        .filter(Boolean)
        .filter(function (day, idx, arr) {
          return arr.indexOf(day) === idx;
        });
    }
    if (options.activeDaysOnly) {
      const used = {};
      (classBlocks || []).forEach(function (raw) {
        const day = normalizeDay(raw.day);
        if (day) used[day] = true;
      });
      const active = DAY_ORDER.filter(function (day) {
        return used[day];
      });
      return active.length ? active : DAY_ORDER.slice(0, 5);
    }
    return DAY_ORDER.slice();
  }

  /**
   * @param {Array<{day:string,startTime:string,endTime:string,label:string}>} classBlocks
   * @param {{startHour?:number|string,endHour?:number|string,startTime?:string,endTime?:string,showMeta?:boolean,compact?:boolean,fitToBlocks?:boolean,activeDaysOnly?:boolean,days?:string[]}} [options]
   * @returns {string} HTML markup for the weekly timetable
   */
  function renderScheduleGrid(classBlocks, options) {
    options = options || {};

    const hasExplicitRange =
      options.startTime !== undefined ||
      options.endTime !== undefined ||
      options.startHour !== undefined ||
      options.endHour !== undefined;

    let rangeStart;
    let rangeEnd;
    if (hasExplicitRange) {
      rangeStart = hourOptionToMinutes(
        options.startTime !== undefined ? options.startTime : options.startHour,
        GRID_DAY_START_MINUTES
      );
      rangeEnd = hourOptionToMinutes(
        options.endTime !== undefined ? options.endTime : options.endHour,
        GRID_DAY_END_MINUTES
      );
    } else if (options.fitToBlocks === true) {
      const fitted = computeFitRange(classBlocks, options.fitPaddingMinutes);
      rangeStart = fitted.start;
      rangeEnd = fitted.end;
    } else {
      rangeStart = GRID_DAY_START_MINUTES;
      rangeEnd = GRID_DAY_END_MINUTES;
    }

    if (rangeEnd <= rangeStart + 30) {
      throw new Error("Schedule grid end time must be at least 30 minutes after start.");
    }

    const dayColumns = resolveDayColumns(classBlocks, options);
    const slots = buildSlots(rangeStart, rangeEnd);
    const blocks = prepareBlocks(classBlocks, rangeStart, rangeEnd);
    const dayMaps = placeBlocks(blocks, slots);

    const wrapClass =
      "schedule-grid-wrap" +
      (options.compact ? " is-compact" : "") +
      (options.clickable ? " is-clickable" : "");
    const tableClass =
      "schedule-grid" + (options.compact ? " is-compact" : "");

    let html = "";
    if (options.showMeta !== false) {
      html +=
        '<p class="schedule-grid-meta">Weekly grid · ' +
        escapeHtml(minutesToLabel(rangeStart)) +
        " – " +
        escapeHtml(minutesToLabel(rangeEnd)) +
        " · " +
        blocks.length +
        " meeting(s)</p>";
    }
    if (options.clickable && options.clickHint !== false) {
      html +=
        '<p class="schedule-grid-hint">Click a class or <strong>&times;</strong> to remove that whole offering: all its meetings return to TBF.</p>';
    }

    html += '<div class="' + wrapClass + '"><table class="' + tableClass + '">';
    html += "<thead><tr><th class=\"sg-time\">Time</th>";
    dayColumns.forEach(function (day) {
      html += "<th>" + day + "</th>";
    });
    html += "</tr></thead><tbody>";

    slots.forEach(function (slot, slotIdx) {
      html += "<tr>";
      html += '<th class="sg-time" scope="row">' + escapeHtml(slot.label) + "</th>";

      dayColumns.forEach(function (day) {
        const cell = dayMaps[day][slotIdx];
        if (cell.kind === "covered") {
          return; // spanned by a rowspan above — do not emit a cell
        }
        if (cell.kind === "start") {
          const cls = "sg-block" + (cell.overlap ? " is-overlap" : "");
          html +=
            '<td class="' +
            cls +
            '" rowspan="' +
            cell.rowspan +
            '">';
          if (cell.overlap) {
            html += '<span class="sg-overlap-flag">Overlap</span>';
          }
          const items =
            cell.items && cell.items.length
              ? cell.items
              : (cell.labels || []).map(function (label) {
                  return { label: label, scheduleId: "" };
                });
          items.forEach(function (item) {
            const sid = item.scheduleId ? String(item.scheduleId) : "";
            if (options.clickable && sid) {
              html +=
                '<div class="sg-block-item">' +
                '<button type="button" class="sg-block-label is-action" data-schedule-id="' +
                escapeHtml(sid) +
                '" title="Remove this load">' +
                escapeHtml(item.label) +
                "</button>" +
                '<button type="button" class="sg-block-remove is-action" data-schedule-id="' +
                escapeHtml(sid) +
                '" title="Remove this load" aria-label="Remove load">&times;</button>' +
                "</div>";
            } else {
              html +=
                '<span class="sg-block-label">' +
                escapeHtml(item.label) +
                "</span>";
            }
          });
          html += "</td>";
          return;
        }
        html += '<td class="sg-empty"></td>';
      });

      html += "</tr>";
    });

    html += "</tbody></table></div>";
    return html;
  }

  /**
   * Convenience: render into a DOM element.
   */
  function mountScheduleGrid(container, classBlocks, options) {
    const el =
      typeof container === "string"
        ? document.querySelector(container)
        : container;
    if (!el) {
      throw new Error("Schedule grid container not found.");
    }
    el.innerHTML = renderScheduleGrid(classBlocks, options);
    return el;
  }

  /**
   * Bind clicks on removable block labels. Handler receives { scheduleId, label }.
   */
  function bindScheduleGridClicks(container, handler) {
    const el =
      typeof container === "string"
        ? document.querySelector(container)
        : container;
    if (!el || typeof handler !== "function") return;
    el.addEventListener("click", function (ev) {
      const btn = ev.target && ev.target.closest
        ? ev.target.closest(".sg-block-label.is-action, .sg-block-remove.is-action")
        : null;
      if (!btn || !el.contains(btn)) return;
      const scheduleId = btn.getAttribute("data-schedule-id") || "";
      if (!scheduleId) return;
      ev.preventDefault();
      handler({
        scheduleId: scheduleId,
        label: (btn.classList.contains("sg-block-remove")
          ? btn.parentElement &&
            btn.parentElement.querySelector(".sg-block-label")
            ? btn.parentElement.querySelector(".sg-block-label").textContent || ""
            : ""
          : btn.textContent || ""
        ).trim(),
      });
    });
  }

  function scheduleOccupiesRoom(row) {
    if (!row || typeof row !== "object") return false;
    return String(row.roomId || "").trim() !== "";
  }

  function meetingsTimeOverlap(a, b) {
    if (!a || !b) return false;
    const dayA = normalizeDay(a.day);
    const dayB = normalizeDay(b.day);
    if (!dayA || !dayB || dayA !== dayB) return false;
    const aStart = parseTimeToMinutes(a.startTime);
    const aEnd = parseTimeToMinutes(a.endTime);
    const bStart = parseTimeToMinutes(b.startTime);
    const bEnd = parseTimeToMinutes(b.endTime);
    if (aStart == null || aEnd == null || bStart == null || bEnd == null) {
      return false;
    }
    return aStart < bEnd && bStart < aEnd;
  }

  function partitionMeetingsIntoPages(rows) {
    const pages = [];
    const sorted = (rows || []).slice().sort(function (a, b) {
      const da = DAY_ORDER.indexOf(normalizeDay(a.day) || "");
      const db = DAY_ORDER.indexOf(normalizeDay(b.day) || "");
      if (da !== db) return da - db;
      return (parseTimeToMinutes(a.startTime) || 0) - (parseTimeToMinutes(b.startTime) || 0);
    });
    sorted.forEach(function (row) {
      for (let i = 0; i < pages.length; i += 1) {
        const clash = pages[i].some(function (existing) {
          return meetingsTimeOverlap(existing, row);
        });
        if (!clash) {
          pages[i].push(row);
          return;
        }
      }
      pages.push([row]);
    });
    return pages.length ? pages : [[]];
  }

  function roomAllowsOverlap(room) {
    if (!room || typeof room !== "object") return false;
    if (
      room.allowOverlap === true ||
      room.allowOverlap === 1 ||
      room.allowOverlap === "1"
    ) {
      return true;
    }
    if (
      room.allowOverlap === false ||
      room.allowOverlap === 0 ||
      room.allowOverlap === "0"
    ) {
      return false;
    }
    const parts = [room.building, room.name, room.label];
    return parts.some(function (part) {
      const compact = String(part || "")
        .replace(/\s+/g, "")
        .toUpperCase();
      return /^(GYM|FIELD|SEAIT)\d*$/.test(compact);
    }) || String(room.building || "").trim().toLowerCase() === "campus";
  }

  function overlapPageBaseName(room) {
    const name = String((room && (room.name || room.label)) || "Room").trim();
    const compact = name.replace(/\s+/g, "");
    const match = compact.match(/^(GYM|FIELD|SEAIT)\d*$/i);
    if (match) return match[1].toUpperCase();
    const building = String((room && room.building) || "").trim();
    const buildingMatch = building.replace(/\s+/g, "").match(/^(GYM|FIELD|SEAIT)\d*$/i);
    if (buildingMatch) return buildingMatch[1].toUpperCase();
    return name.replace(/\s+\d+$/, "") || "Room";
  }

  function overlapPageLabel(room, pageIndex) {
    return overlapPageBaseName(room) + " " + (pageIndex + 1);
  }

  function inferRoomFromMeetings(rows) {
    const row = (rows || []).find(function (item) {
      return item && (item.roomName || item.roomLabel || item.roomBuilding || item.roomId);
    });
    if (!row) return null;
    return {
      uid: String(row.roomId || ""),
      name: String(row.roomName || ""),
      building: String(row.roomBuilding || ""),
      label: String(row.roomLabel || ""),
    };
  }

  function formatScheduleRoom(row) {
    if (!row || typeof row !== "object") return "";
    if (!scheduleOccupiesRoom(row)) {
      return "";
    }
    const building = String(row.roomBuilding || "").trim();
    const name = String(row.roomName || "").trim();
    const label = String(row.roomLabel || "").trim();
    if (/^no room$/i.test(label) || label === "/") {
      return "";
    }
    if (/^(CL|MST|JST)$/i.test(building) && name) {
      return building.toUpperCase() + " " + name;
    }
    if (/^(GYM|FIELD|SEAIT)\d*$/i.test(name)) {
      return name.toUpperCase();
    }
    if (/^(GYM|FIELD|SEAIT)\d*$/i.test(building) && (!name || name.toUpperCase() === building.toUpperCase())) {
      return building.toUpperCase();
    }
    if (label && label !== "/") {
      return label.replace(/^Campus\s*\/\s*/i, "");
    }
    return name || building || "";
  }

  /**
   * Excel-style cell: subject on the first line, room on the second
   * (the right-hand column in the BSIT workbook).
   */
  function meetingGridLabel(row, options) {
    options = options || {};
    const subject =
      String(
        options.excelStyle
          ? row.subjectName || row.subjectCode || "Subject"
          : row.subjectCode || row.subjectName || "Subject"
      ).trim();
    let top = subject;
    if (options.includeInstructor) {
      const inst = String(row.instructor || row.facultyName || "").trim() || "TBF";
      top += " · " + inst;
    }
    if (options.includeBlock && row.blockName) {
      top += " · " + String(row.blockName).trim();
    }
    const room = formatScheduleRoom(row);
    return room ? top + "\n" + room : top;
  }

  /** A–Z with 1, 2, … 10 (not 1, 10, 2). */
  function compareCardLabels(a, b) {
    return String(a || "").localeCompare(String(b || ""), undefined, {
      numeric: true,
      sensitivity: "base",
    });
  }

  /** Class block enrollment: soft 40, max 50. */
  function blockCapacityCardClass(memberCount, capacityStatus) {
    const status = String(capacityStatus || "").toLowerCase();
    if (status === "max") return "schedule-pick-card--at-max";
    if (status === "over") return "schedule-pick-card--over-cap";
    const n = Number(memberCount) || 0;
    if (n >= 50) return "schedule-pick-card--at-max";
    if (n > 40) return "schedule-pick-card--over-cap";
    return "";
  }

  function blockCapacityStatSuffix(memberCount, softCap, maxCap) {
    const n = Number(memberCount) || 0;
    const soft = Number(softCap) || 40;
    const max = Number(maxCap) || 50;
    if (n >= max) return " · FULL " + n + "/" + max;
    if (n > soft) return " · over cap " + n + "/" + soft;
    return "";
  }

  window.ScheduleGrid = {
    renderScheduleGrid: renderScheduleGrid,
    mountScheduleGrid: mountScheduleGrid,
    bindScheduleGridClicks: bindScheduleGridClicks,
    formatScheduleRoom: formatScheduleRoom,
    scheduleOccupiesRoom: scheduleOccupiesRoom,
    meetingsTimeOverlap: meetingsTimeOverlap,
    partitionMeetingsIntoPages: partitionMeetingsIntoPages,
    roomAllowsOverlap: roomAllowsOverlap,
    overlapPageLabel: overlapPageLabel,
    inferRoomFromMeetings: inferRoomFromMeetings,
    meetingGridLabel: meetingGridLabel,
    compareCardLabels: compareCardLabels,
    blockCapacityCardClass: blockCapacityCardClass,
    blockCapacityStatSuffix: blockCapacityStatSuffix,
    DAY_ORDER: DAY_ORDER.slice(),
    DEFAULT_GRID_OPTIONS: DEFAULT_GRID_OPTIONS,
  };

  // Also expose the bare function name for callers that prefer it.
  window.renderScheduleGrid = renderScheduleGrid;
})(window);
