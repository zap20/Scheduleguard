/**
 * Shared NL schedule-command panel (parse → generate → save plans as class blocks).
 *
 * Usage:
 *   ScheduleCommandPanel.bind({
 *     api: window.ScheduleGuardApi,
 *     ids: { form, text, parseCard, ... },  // optional; defaults to command-*
 *     onError: fn,
 *     onSuccess: fn,
 *     onSaved: async fn,   // after successful save
 *   });
 */
(function (window) {
  "use strict";

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function assignmentsToGridBlocks(assignments) {
    return (assignments || []).map(function (a) {
      const parts = [String(a.subjectCode || a.subjectName || "Subject").trim()];
      const inst = String(a.facultyName || "").trim();
      if (inst && inst.toUpperCase() !== "TBF") parts.push(inst);
      const room = String(a.roomLabel || a.roomName || "").trim();
      if (room) parts.push(room);
      return {
        day: a.day,
        startTime: a.startTime,
        endTime: a.endTime,
        label: parts.join(" · "),
      };
    });
  }

  function gridOptionsForParsed(parsed) {
    const opts = Object.assign(
      {},
      (window.ScheduleGrid && window.ScheduleGrid.DEFAULT_GRID_OPTIONS) || {
        startTime: "07:00",
        endTime: "21:00",
      },
      { compact: true, showMeta: false }
    );
    if (parsed && parsed.excludeSaturday) {
      opts.days = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sun"];
    }
    if (parsed && parsed.startTime) {
      opts.startTime = parsed.startTime;
    }
    return opts;
  }

  function renderPlanBlockGrid(assignments, parsed) {
    if (!window.renderScheduleGrid) {
      return '<p class="empty-state">Schedule grid unavailable.</p>';
    }
    const blocks = assignmentsToGridBlocks(assignments);
    if (!blocks.length) {
      return '<p class="empty-state">No meetings in this block.</p>';
    }
    return window.renderScheduleGrid(blocks, gridOptionsForParsed(parsed));
  }

  function renderGeneratedPlansHtml(plans, parsed, meta) {
    meta = meta || {};
    const subjectMode = !!(parsed && parsed.commandKind === "subject");
    const nextNames = meta.nextBlockNames || [];

    if (!plans || !plans.length) {
      return (
        '<p class="empty-state">No conflict-free plans were generated. Adjust days or check that the subject has lecture/lab hours.</p>'
      );
    }

    const cards = plans
      .map(function (plan, idx) {
        const blockHtml = (plan.blocks || [])
          .map(function (block) {
            return (
              '<div class="command-plan-block">' +
              '<div class="plan-title">' +
              escapeHtml(block.previewBlockName || (subjectMode ? "Offering" : "Block")) +
              (block.score != null ? " · score " + escapeHtml(block.score) : "") +
              "</div>" +
              renderPlanBlockGrid(block.assignments || [], parsed) +
              "</div>"
            );
          })
          .join("");

        const saveLabel = subjectMode
          ? "Save offering (" +
            escapeHtml((plan.previewBlockNames || []).join(", ")) +
            ")"
          : "Save " +
            escapeHtml(String((plan.blocks || []).length)) +
            " block(s) (" +
            escapeHtml((plan.previewBlockNames || []).join(", ")) +
            ")";

        return (
          '<article class="plan-panel command-plan-card">' +
          '<div class="plan-title">Plan #' +
          escapeHtml(plan.rank) +
          " · score " +
          escapeHtml(plan.score) +
          (subjectMode
            ? " · subject offering"
            : " · " + escapeHtml(plan.blockCount) + " block(s)") +
          (plan.daysLabel
            ? " · " + escapeHtml(plan.daysLabel)
            : plan.dayCount != null
              ? " · " + escapeHtml(plan.dayCount) + " day(s)"
              : "") +
          "</div>" +
          '<p class="panel-sub">This plan creates <strong>' +
          escapeHtml((plan.previewBlockNames || []).join(", ") || "the next block") +
          "</strong>.</p>" +
          blockHtml +
          '<button type="button" class="btn btn-small" data-save-plan="' +
          idx +
          '">' +
          saveLabel +
          "</button>" +
          "</article>"
        );
      })
      .join("");

    return (
      '<h3 class="form-title">Ranked plans</h3>' +
      '<p class="panel-sub">Saving a plan creates: <strong>' +
      escapeHtml(nextNames.join(", ") || (subjectMode ? "subject offering" : "next block(s)")) +
      "</strong>.</p>" +
      '<div class="command-plans-grid">' +
      cards +
      "</div>"
    );
  }

  function bind(options) {
    const Api = options.api;
    const onError = options.onError || function () {};
    const onSuccess = options.onSuccess || function () {};
    const onSaved = options.onSaved || function () {};
    const ids = options.ids || {};

    function byId(key, fallback) {
      return document.getElementById(ids[key] || fallback);
    }

    const form = byId("form", "command-form");
    const textEl = byId("text", "command-text");
    const parseCard = byId("parseCard", "command-parse-card");
    const optionsEl = byId("options", "command-options");
    const semesterWrap = byId("semesterWrap", "command-semester-wrap");
    const semesterEl = byId("semester", "command-semester");
    const summaryEl = byId("confirmSummary", "command-confirm-summary");
    const detailsEl = byId("parseDetails", "command-parse-details");
    const cancelBtn = byId("cancel", "command-cancel-parse");
    const generateBtn = byId("generate", "command-confirm-generate");
    if (!form || !parseCard || !optionsEl || !textEl) return null;

    let pendingCommandText = "";
    let pendingParsed = null;
    let pendingPlans = [];
    let pendingSemester = "";

    function isSubjectCommand(parsed) {
      return !!(parsed && parsed.commandKind === "subject");
    }

    function resetCommandUi() {
      pendingCommandText = "";
      pendingParsed = null;
      pendingPlans = [];
      pendingSemester = "";
      parseCard.hidden = true;
      optionsEl.hidden = true;
      optionsEl.innerHTML = "";
      if (semesterWrap) semesterWrap.hidden = true;
    }

    function renderParseDetails(parsed) {
      if (summaryEl) {
        summaryEl.textContent = parsed.confirmSummary || "";
      }
      const needsSemester = !!(
        parsed.needsSemesterConfirm ||
        (parsed.missing || []).indexOf("semester") !== -1
      );
      if (semesterWrap) {
        semesterWrap.hidden = !needsSemester;
        if (needsSemester && semesterEl) {
          semesterEl.value = parsed.semester || "1st Semester";
        }
      }
      if (!detailsEl) return;
      const daysLabel =
        parsed.days && parsed.days.length
          ? parsed.days.join(", ")
          : parsed.dayCount != null
            ? parsed.dayCount + " day(s) (Mon…)"
            : "Full week";
      let html =
        "<div><dt>Year level</dt><dd>" +
        escapeHtml(parsed.yearLevel || "—") +
        "</dd></div>";
      if (isSubjectCommand(parsed)) {
        html +=
          "<div><dt>Subject</dt><dd>" +
          escapeHtml(parsed.subjectCode || "—") +
          (parsed.subjectTitle
            ? " · " + escapeHtml(parsed.subjectTitle)
            : "") +
          "</dd></div>" +
          "<div><dt>Hours</dt><dd>" +
          escapeHtml(parsed.sessionSummary || "—") +
          " (lec " +
          escapeHtml(parsed.lectureHours != null ? parsed.lectureHours : 0) +
          " / lab " +
          escapeHtml(parsed.labHours != null ? parsed.labHours : 0) +
          ")</dd></div>" +
          "<div><dt>Student type</dt><dd>irregular</dd></div>";
      } else {
        html +=
          "<div><dt>Student type</dt><dd>" +
          escapeHtml(parsed.studentType || "—") +
          "</dd></div>";
      }
      html +=
        "<div><dt>Curriculum year</dt><dd>" +
        escapeHtml(parsed.curriculumYear != null ? parsed.curriculumYear : "—") +
        (parsed.needsCurriculumYearConfirm ? " (default)" : "") +
        "</dd></div>" +
        "<div><dt>Semester</dt><dd>" +
        escapeHtml(parsed.semester || "(will use current / selection)") +
        "</dd></div>";
      const majors = (parsed.curriculumMajors && parsed.curriculumMajors.length)
        ? parsed.curriculumMajors
        : parsed.curriculumMajor
          ? [parsed.curriculumMajor]
          : [];
      if (!isSubjectCommand(parsed) && majors.length) {
        html +=
          "<div><dt>Program</dt><dd>" +
          escapeHtml(majors.join(" + ")) +
          "</dd></div>";
      }
      if (!isSubjectCommand(parsed)) {
        const split = parsed.splitByMajor && parsed.curriculumGroupMeta && parsed.curriculumGroupMeta.length > 1;
        const perTrack = parsed.blockCount != null ? parsed.blockCount : 1;
        const total = parsed.totalBlockCount != null
          ? parsed.totalBlockCount
          : (split ? perTrack * parsed.curriculumGroupMeta.length : perTrack);
        const blockLabel = split
          ? parsed.curriculumGroupMeta
              .map(function (g) {
                return String(perTrack) + " " + (g.majorName || g.prefix || "track");
              })
              .join(" + ") +
            " (" + total + " total)"
          : String(total);
        html +=
          "<div><dt>Blocks</dt><dd>" +
          escapeHtml(blockLabel) +
          "</dd></div>";
      }
        html +=
          "<div><dt>Days</dt><dd>" +
          escapeHtml(daysLabel) +
          "</dd></div>" +
          (parsed.startTimeLabel
            ? "<div><dt>Starts</dt><dd>" +
              escapeHtml(parsed.startTimeLabel) +
              "</dd></div>"
            : "") +
          (parsed.excludeSaturday
            ? "<div><dt>SDA</dt><dd>No Saturday</dd></div>"
            : "");
      detailsEl.innerHTML = html;
    }

    function renderGeneratedOptions(payload) {
      pendingPlans = payload.plans || [];
      optionsEl.hidden = false;
      optionsEl.innerHTML = renderGeneratedPlansHtml(
        pendingPlans,
        pendingParsed,
        { nextBlockNames: payload.nextBlockNames || [] }
      );
    }

    form.addEventListener("submit", async function (event) {
      event.preventDefault();
      optionsEl.hidden = true;
      optionsEl.innerHTML = "";
      pendingCommandText = textEl.value.trim();
      try {
        const res = await Api.api("/schedules/parse-command.php", {
          method: "POST",
          body: JSON.stringify({ command: pendingCommandText }),
        });
        pendingParsed = res.data.parsed;
        renderParseDetails(pendingParsed);
        parseCard.hidden = false;
        const missing = pendingParsed.missing || [];
        const onlySemester =
          missing.length === 1 && missing[0] === "semester";
        if (!(pendingParsed.ready || onlySemester) && missing.length) {
          onError(
            pendingParsed.confirmSummary ||
              "Could not fully parse the command. Missing: " +
                missing.join(", ") +
                ". Adjust the wording and parse again."
          );
        }
      } catch (err) {
        resetCommandUi();
        onError(err.message || "Parse failed.");
      }
    });

    if (cancelBtn) {
      cancelBtn.addEventListener("click", function () {
        resetCommandUi();
      });
    }

    const generateBtnDefaultHtml = generateBtn ? generateBtn.innerHTML : "";
    if (generateBtn) {
      generateBtn.addEventListener("click", async function () {
        if (!pendingCommandText) {
          onError("Parse a command first, then confirm & generate.");
          return;
        }
        pendingSemester =
          semesterWrap && !semesterWrap.hidden && semesterEl
            ? semesterEl.value
            : pendingParsed && pendingParsed.semester
              ? pendingParsed.semester
              : "";
        generateBtn.disabled = true;
        generateBtn.innerHTML = "Generating…";
        optionsEl.innerHTML =
          '<p class="panel-sub">Searching free room slots — this can take up to a minute with many existing blocks…</p>';
        optionsEl.hidden = false;
        try {
          const payload = { command: pendingCommandText };
          if (pendingSemester) payload.semester = pendingSemester;
          const res = await Api.api("/schedules/generate-from-command.php", {
            method: "POST",
            body: JSON.stringify(payload),
          });
          const data = res && res.data;
          if (!data || !data.parsed) {
            onError(
              (res && res.error) ||
                "Generate returned an unexpected response. Try again."
            );
            return;
          }
          pendingParsed = data.parsed;
          renderParseDetails(pendingParsed);
          renderGeneratedOptions(data);
          onSuccess(
            "Generated " +
              ((data.plans && data.plans.length) || 0) +
              " plan(s). Choose one to save as " +
              ((data.nextBlockNames || []).join(", ") ||
                (isSubjectCommand(pendingParsed)
                  ? "the subject offering"
                  : "the next block(s)")) +
              "."
          );
          if (optionsEl && typeof optionsEl.scrollIntoView === "function") {
            optionsEl.scrollIntoView({ behavior: "smooth", block: "nearest" });
          }
        } catch (err) {
          optionsEl.hidden = true;
          optionsEl.innerHTML = "";
          onError(err.message || "Generate failed.");
        } finally {
          generateBtn.disabled = false;
          generateBtn.innerHTML = generateBtnDefaultHtml;
        }
      });
    }

    optionsEl.addEventListener("click", async function (event) {
      const btn = event.target.closest("[data-save-plan]");
      if (!btn) return;
      const idx = Number(btn.getAttribute("data-save-plan"));
      const plan = pendingPlans[idx];
      if (!plan) return;
      const blockList = Array.isArray(plan.blocks) ? plan.blocks : [];
      const expected = blockList.length || Number(plan.blockCount) || 0;
      if (blockList.length < 1) {
        onError("This plan has no blocks to save. Generate again.");
        return;
      }
      try {
        const payload = {
          command: pendingCommandText,
          plan: {
            rank: plan.rank,
            score: plan.score,
            blockCount: expected,
            previewBlockNames: plan.previewBlockNames || [],
            blocks: blockList,
          },
        };
        if (pendingSemester) payload.semester = pendingSemester;
        const res = await Api.api("/schedules/save-option.php", {
          method: "POST",
          body: JSON.stringify(payload),
        });
        const names = res.data.blockNames || [];
        const subjectMode = isSubjectCommand(pendingParsed);
        onSuccess(
          "Saved " +
            (subjectMode ? "subject offering: " : names.length + " class block(s): ") +
            names.join(", ") +
            " — " +
            res.data.confirmedCount +
            " confirmed, " +
            res.data.conflictCount +
            " conflict."
        );
        resetCommandUi();
        textEl.value = "";
        await onSaved(res.data);
      } catch (err) {
        onError(err.message || "Save failed.");
      }
    });

    return { reset: resetCommandUi };
  }

  window.ScheduleCommandPanel = {
    bind: bind,
    renderGeneratedPlansHtml: renderGeneratedPlansHtml,
  };
})(window);
