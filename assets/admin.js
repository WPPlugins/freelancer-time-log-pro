(function ($) {
  "use strict";

  // Clean stray "1" text node if something outputs it before content
  try {
    var wb = document.getElementById("wpbody-content");
    if (wb && wb.firstChild && wb.firstChild.nodeType === 3) {
      if (String(wb.firstChild.textContent).trim() === "1") {
        wb.removeChild(wb.firstChild);
      }
    }
  } catch (e) {}

  var running = false;
  var status = 'idle';
  var startedAtGmt = 0;
  var accumulatedSeconds = 0;
  var tickTimer = null;

  // Cross-page persistence
  var LS_STATE = "frtlp_tlog_state_v1";
  var LS_POS = "frtlp_tlog_float_pos_v1";
  var LS_HIDE = "frtlp_tlog_float_hide_v1";

  function fmt(sec) {
    sec = Math.max(0, Math.floor(sec));
    var h = String(Math.floor(sec / 3600)).padStart(2, "0");
    var m = String(Math.floor((sec % 3600) / 60)).padStart(2, "0");
    var s = String(sec % 60).padStart(2, "0");
    return h + ":" + m + ":" + s;
  }

  function $timer() { return $("#awd-ttt-timer"); }
  function $float() { return $("#awd-ttt-float"); }
  function $floatTime() { return $("#awd-ttt-float-time"); }

  function stopTicking() {
    if (tickTimer) window.clearInterval(tickTimer);
    tickTimer = null;
  }

  function startTicking() {
    stopTicking();
    tickTimer = window.setInterval(function () {
      var now = Math.floor(Date.now() / 1000);
      var diff = accumulatedSeconds + (now - startedAtGmt);
      var val = fmt(diff);

      $timer().text(val);
      if ($floatTime().length) $floatTime().text(val);
    }, 250);
  }

  function setBtnState() {
    if (!window.FRTLP_TLOG || !FRTLP_TLOG.i18n) return;

    if (status === 'paused') {
      $("#awd-ttt-btn")
        .removeClass("awd-ttt-start awd-ttt-stop")
        .addClass("awd-ttt-start")
        .text(FRTLP_TLOG.i18n.resume || "Resume");
      return;
    }

    if (running) {
      $("#awd-ttt-btn")
        .removeClass("awd-ttt-start")
        .addClass("awd-ttt-stop")
        .text(FRTLP_TLOG.i18n.stop);
    } else {
      $("#awd-ttt-btn")
        .removeClass("awd-ttt-stop")
        .addClass("awd-ttt-start")
        .text(FRTLP_TLOG.i18n.start);
    }
  }

  function ajax(action, data) {
    data = data || {};
    return $.ajax({
      url: FRTLP_TLOG.ajaxurl,
      type: "POST",
      dataType: "json",
      data: $.extend({ action: action, nonce: FRTLP_TLOG.nonce }, data),
    });
  }

  function openModal() {
    $("#awd-ttt-duration").text($timer().text());
    $("#awd-ttt-modal-backdrop").removeClass("awd-ttt-hidden");
    $("#awd-ttt-modal").removeClass("awd-ttt-hidden");
    $("#awd-ttt-desc").trigger("focus");

    applyModalPos();
    makeModalDraggable();
    // If no saved position yet, center it once
    if (!getModalInner().hasClass("awd-ttt-modal-manual")) {
      centerModal();
    }
  }

  function closeModal() {
    $("#awd-ttt-modal-backdrop").addClass("awd-ttt-hidden");
    $("#awd-ttt-modal").addClass("awd-ttt-hidden");

  }

  function showChoiceMode() {
    $("#awd-ttt-choice").removeClass("awd-ttt-hidden");
    $("#awd-ttt-form").hide();
    $("#awd-ttt-save").hide();
    $("#awd-ttt-cancel").text("Close");
  }

  function showFormMode() {
    $("#awd-ttt-choice").addClass("awd-ttt-hidden");
    $("#awd-ttt-form").show();
    $("#awd-ttt-save").show();
    $("#awd-ttt-cancel").text("Cancel");
    // Prefill fields if we have them
    try {
      if (window._frtlp_tlog_prefill) {
        if (_frtlp_tlog_prefill.project_key) $("#awd-ttt-project").val(_frtlp_tlog_prefill.project_key);
        if (_frtlp_tlog_prefill.ticket) $("#awd-ttt-ticket").val(_frtlp_tlog_prefill.ticket);
        if (_frtlp_tlog_prefill.description) $("#awd-ttt-desc").val(_frtlp_tlog_prefill.description);
      }
    } catch(e) {}
    $("#awd-ttt-desc").trigger("focus");
  }

  function updateDisplayedTime() {
    var val = fmt(accumulatedSeconds || 0);
    $timer().text(val);
    if ($floatTime().length) $floatTime().text(val);
  }

  /* ========= Draggable stop modal ========= */
  var LS_MODAL_POS = "frtlp_tlog_modal_pos_v1";

  function getModalInner() {
    return $(".awd-ttt-modal-inner").first();
  }

  function centerModal() {
    var $inner = getModalInner();
    if (!$inner.length) return;

    // Switch from transform-centering to left/top positioning when we manually position
    $inner.addClass("awd-ttt-modal-manual");

    var w = $inner.outerWidth();
    var h = $inner.outerHeight();
    var vw = $(window).width();
    var vh = $(window).height();

    var left = Math.max(20, Math.floor((vw - w) / 2));
    var top  = Math.max(20, Math.floor((vh - h) / 2));

    $inner.css({ left: left + "px", top: top + "px" });
    try { localStorage.setItem(LS_MODAL_POS, JSON.stringify({ left: left, top: top })); } catch (e) {}
  }

  function applyModalPos() {
    var $inner = getModalInner();
    if (!$inner.length) return;

    try {
      var raw = localStorage.getItem(LS_MODAL_POS);
      if (!raw) return;
      var pos = JSON.parse(raw);
      if (!pos || typeof pos.left !== "number" || typeof pos.top !== "number") return;

      $inner.addClass("awd-ttt-modal-manual");
      $inner.css({ left: pos.left + "px", top: pos.top + "px" });
    } catch (e) {}
  }

  function makeModalDraggable() {
    var $inner = getModalInner();
    var $handle = $(".awd-ttt-modal-header").first();
    if (!$inner.length || !$handle.length) return;
    if ($inner.data("awd-draggable")) return;
    $inner.data("awd-draggable", true);

    var dragging = false;
    var startX = 0, startY = 0, origX = 0, origY = 0;

    function onMove(ev) {
      if (!dragging) return;
      var x = ev.clientX - startX + origX;
      var y = ev.clientY - startY + origY;

      // keep within viewport margins
      var vw = $(window).width();
      var vh = $(window).height();
      var w = $inner.outerWidth();
      var h = $inner.outerHeight();

      x = Math.min(vw - 20 - w, Math.max(20, x));
      y = Math.min(vh - 20 - h, Math.max(20, y));

      $inner.addClass("awd-ttt-modal-manual");
      $inner.css({ left: x + "px", top: y + "px" });
    }

    function onUp() {
      if (!dragging) return;
      dragging = false;

      document.removeEventListener("mousemove", onMove);
      document.removeEventListener("mouseup", onUp);

      var left = parseInt($inner.css("left"), 10);
      var top  = parseInt($inner.css("top"), 10);
      if (!isNaN(left) && !isNaN(top)) {
        try { localStorage.setItem(LS_MODAL_POS, JSON.stringify({ left: left, top: top })); } catch (e) {}
      }
    }

    $handle.on("mousedown", function (ev) {
      // Don't start drag when clicking the close "x"
      if ($(ev.target).closest("#awd-ttt-modal-close").length) return;

      ev.preventDefault();
      dragging = true;

      // Ensure manual positioning mode (no transform centering)
      $inner.addClass("awd-ttt-modal-manual");

      var rect = $inner[0].getBoundingClientRect();
      origX = rect.left;
      origY = rect.top;
      startX = ev.clientX;
      startY = ev.clientY;

      document.addEventListener("mousemove", onMove);
      document.addEventListener("mouseup", onUp);
    });
  }



  /* ========= Floating timer ========= */

  function setLocalState() {
    try {
      localStorage.setItem(LS_STATE, JSON.stringify({ running: running, status: status, startedAtGmt: startedAtGmt, accumulatedSeconds: accumulatedSeconds }));
    } catch (e) {}
  }

  function applyLocalState(raw) {
    if (!raw) return;
    try {
      var st = typeof raw === "string" ? JSON.parse(raw) : raw;
      if (!st) return;

      running = !!st.running;
      status = st.status || (running ? 'running' : (parseInt(st.accumulatedSeconds || '0',10) > 0 ? 'paused' : 'idle'));
      startedAtGmt = parseInt(st.startedAtGmt || "0", 10);
      accumulatedSeconds = parseInt(st.accumulatedSeconds || "0", 10);

      setBtnState();
      if (running && startedAtGmt > 0) {
        showFloat();
        startTicking();
      } else {
        hideFloat(true);
        stopTicking();
        var val = fmt(accumulatedSeconds || 0);
        $timer().text(val);
        if ($floatTime().length) $floatTime().text(val);
      }
    } catch (e) {}
  }

  function isFloatHiddenByUser() {
    try { return localStorage.getItem(LS_HIDE) === "1"; } catch (e) { return false; }
  }

  function showFloat() {
    if (!$float().length) return;
    if (isFloatHiddenByUser()) return; // user clicked "hide"
    $float().removeClass("awd-ttt-hidden");
  }

  function hideFloat(force) {
    if (!$float().length) return;
    $float().addClass("awd-ttt-hidden");
    if (force) {
      try { localStorage.removeItem(LS_HIDE); } catch (e) {}
    }
  }

  function rememberFloatHidden() {
    try { localStorage.setItem(LS_HIDE, "1"); } catch (e) {}
    hideFloat(false);
  }

  function applyFloatPos() {
    if (!$float().length) return;
    try {
      var raw = localStorage.getItem(LS_POS);
      if (!raw) return;
      var pos = JSON.parse(raw);
      if (!pos || typeof pos.x !== "number" || typeof pos.y !== "number") return;

      $float().css({ left: pos.x + "px", top: pos.y + "px", right: "auto", bottom: "auto" });
    } catch (e) {}
  }

  function saveFloatPos(x, y) {
    try { localStorage.setItem(LS_POS, JSON.stringify({ x: x, y: y })); } catch (e) {}
  }

  function makeFloatDraggable() {
    var $el = $float();
    var $handle = $("#awd-ttt-float-handle");
    if (!$el.length || !$handle.length) return;

    var dragging = false;
    var startX = 0, startY = 0, origX = 0, origY = 0;

    function onMove(ev) {
      if (!dragging) return;
      var x = ev.clientX - startX + origX;
      var y = ev.clientY - startY + origY;

      $el.css({ left: x + "px", top: y + "px", right: "auto", bottom: "auto" });
    }

    function onUp() {
      if (!dragging) return;
      dragging = false;

      document.removeEventListener("mousemove", onMove);
      document.removeEventListener("mouseup", onUp);

      var rect = $el[0].getBoundingClientRect();
      saveFloatPos(rect.left, rect.top);
    }

    $handle.on("mousedown", function (ev) {
      ev.preventDefault();
      dragging = true;

      var rect = $el[0].getBoundingClientRect();
      origX = rect.left;
      origY = rect.top;
      startX = ev.clientX;
      startY = ev.clientY;

      document.addEventListener("mousemove", onMove);
      document.addEventListener("mouseup", onUp);
    });
  }

  /* ========= State refresh ========= */

  function refreshState() {
    return ajax("frtlp_tlog_get_state").done(function (res) {
      if (!res || !res.success) return;

      status = res.data.status || (res.data.running ? 'running' : (parseInt(res.data.accumulated_seconds || "0",10) > 0 ? 'paused' : 'idle'));
      running = !!res.data.running;
      startedAtGmt = parseInt(res.data.started_at_gmt || "0", 10);
      accumulatedSeconds = parseInt(res.data.accumulated_seconds || res.data.elapsed_seconds || "0", 10);

      if (res.data && res.data.prefill) window._frtlp_tlog_prefill = res.data.prefill;

      setBtnState();
      setLocalState();

      if (running && startedAtGmt > 0) {
        showFloat();
        startTicking();
      } else {
        stopTicking();
        updateDisplayedTime();
        hideFloat(true);
      }
    });
  }

  // Sync across admin tabs/windows
  window.addEventListener("storage", function (e) {
    if (e.key !== LS_STATE) return;
    applyLocalState(e.newValue);
  });

  /* ========= UI bindings ========= */

  // Start / Stop / Resume from admin bar
  $(document).on("click", "#awd-ttt-btn", function (e) {
    e.preventDefault();

    if (status === 'paused') {
      ajax("frtlp_tlog_resume")
        .done(function (res) {
          if (res && res.success) {
            status = 'running';
            running = true;
            startedAtGmt = parseInt(res.data.started_at_gmt || "0", 10);
            // accumulated stays as-is
            setBtnState();
            setLocalState();
            showFloat();
            startTicking();
          } else {
            alert((res && res.data && res.data.message) || "Resume failed");
          }
        })
        .fail(function () {
          alert("Resume failed. Check Network tab for admin-ajax.php response.");
        });
      return;
    }

    if (!running) {
      ajax("frtlp_tlog_start")
        .done(function (res) {
          if (res && res.success) {
            status = 'running';
            running = true;
            accumulatedSeconds = 0;
            startedAtGmt = parseInt(res.data.started_at_gmt || "0", 10);

            try { localStorage.removeItem(LS_HIDE); } catch (x) {}

            setBtnState();
            setLocalState();
            applyFloatPos();
            showFloat();
            startTicking();
          } else {
            alert((res && res.data && res.data.message) || "Start failed");
          }
        })
        .fail(function () {
          alert("Start failed. Check Network tab for admin-ajax.php response.");
        });

      return;
    }

    // running -> pause immediately, then show choice
    ajax("frtlp_tlog_pause")
      .done(function (res) {
        if (res && res.success) {
          status = 'paused';
          running = false;
          startedAtGmt = 0;
          accumulatedSeconds = parseInt(res.data.elapsed_seconds || res.data.accumulated_seconds || "0", 10);
          stopTicking();
          updateDisplayedTime();
          setBtnState();
          setLocalState();

          openModal();
          showChoiceMode();
        } else {
          alert((res && res.data && res.data.message) || "Pause failed");
        }
      })
      .fail(function () {
        alert("Pause failed. Check Network tab for admin-ajax.php response.");
      });
  });

  // Stop button on floating widget pauses immediately and shows choice
  $(document).on("click", "#awd-ttt-float-stop", function (e) {
    e.preventDefault();
    if (!running) return;

    ajax("frtlp_tlog_pause")
      .done(function (res) {
        if (res && res.success) {
          status = 'paused';
          running = false;
          startedAtGmt = 0;
          accumulatedSeconds = parseInt(res.data.elapsed_seconds || res.data.accumulated_seconds || "0", 10);
          stopTicking();
          updateDisplayedTime();
          setBtnState();
          setLocalState();

          openModal();
          showChoiceMode();
        } else {
          alert((res && res.data && res.data.message) || "Pause failed");
        }
      })
      .fail(function () {
        alert("Pause failed. Check Network tab for admin-ajax.php response.");
      });
  });

  // Hide floating widget (does NOT stop timer)
  $(document).on("click", "#awd-ttt-float-hide", function (e) {
    e.preventDefault();
    rememberFloatHidden();
  });

  // Close modal (X closes, cancel toggles)
  $(document).on("click", "#awd-ttt-modal-close", function () { closeModal(); });

  // Click outside the modal closes it
  $(document).on("click", "#awd-ttt-modal-backdrop", function () { closeModal(); });
  $(document).on("click", "#awd-ttt-modal", function (e) {
    if (e.target && e.target.id === "awd-ttt-modal") closeModal();
  });

  $(document).on("click", "#awd-ttt-cancel", function () {
    // If form is visible -> go back to choice, otherwise close
    if ($("#awd-ttt-form").is(":visible") && !$("#awd-ttt-choice").is(":visible")) {
      showChoiceMode();
      return;
    }
    closeModal();
  });

  // Choice buttons
  $(document).on("click", "#awd-ttt-choice-finalize", function () {
    showFormMode();
  });
  $(document).on("click", "#awd-ttt-choice-resume", function () {
    closeModal();
    ajax("frtlp_tlog_resume")
      .done(function (res) {
        if (res && res.success) {
          status = 'running';
          running = true;
          startedAtGmt = parseInt(res.data.started_at_gmt || "0", 10);
          setBtnState();
          setLocalState();
          showFloat();
          startTicking();
        } else {
          alert((res && res.data && res.data.message) || "Resume failed");
        }
      })
      .fail(function () {
        alert("Resume failed. Check Network tab for admin-ajax.php response.");
      });
  });


  // Save (Finalize)
$(document).on("click", "#awd-ttt-save", function () {
  var $save = $("#awd-ttt-save");
  $save.prop("disabled", true).text(FRTLP_TLOG.i18n.saving);

  var payload = {
    project_key: $("#awd-ttt-project").val(),
    ticket: $("#awd-ttt-ticket").val(),
    description: $("#awd-ttt-desc").val(),
    duration_seconds: accumulatedSeconds || 0
  };

  ajax("frtlp_tlog_finalize", payload)
    .done(function (res) {
      if (res && res.success) {
        status = 'idle';
        running = false;
        startedAtGmt = 0;
        accumulatedSeconds = 0;
        stopTicking();
        setBtnState();
        setLocalState();
        closeModal();
        window.location.reload();
        return;
      }
      alert((res && res.data && res.data.message) || "Save failed");
    })
    .fail(function (xhr) {
      var msg = "Save failed. Check Network tab for admin-ajax.php response.";
      try {
        if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
          msg = xhr.responseJSON.data.message;
        }
      } catch(e){}
      alert(msg);
    })
    .always(function () {
      $save.prop("disabled", false).text(FRTLP_TLOG.i18n.save);
    });
});

// Delete all entries for a project (from totals)
  $(document).on("click", ".awd-ttt-del-project", function () {
    var project = $(this).data("project");
    if (!project) return;

    var msg = (FRTLP_TLOG && FRTLP_TLOG.i18n && FRTLP_TLOG.i18n.confirm_delete_project)
      ? FRTLP_TLOG.i18n.confirm_delete_project
      : "Delete all entries for this project?";

    if (!confirm(msg)) return;

    ajax("frtlp_tlog_delete_project", { project_label: project })
      .done(function (res) {
        if (res && res.success) {
          window.location.reload();
          return;
        }
        alert((res && res.data && res.data.message) || "Delete failed");
      })
      .fail(function () {
        alert("Delete failed. Check console/network.");
      });
  });

  // Reopen entry (continue working on same ticket)
  $(document).on("click", ".awd-ttt-reopen", function () {
    var id = $(this).data("id");
    if (!id) return;

    ajax("frtlp_tlog_reopen", { id: id })
      .done(function (res) {
        if (res && res.success) {
          status = 'running';
          running = true;
          accumulatedSeconds = 0;
          startedAtGmt = parseInt(res.data.started_at_gmt || "0", 10);
          window._frtlp_tlog_prefill = (res.data && res.data.prefill) ? res.data.prefill : null;

          try { localStorage.removeItem(LS_HIDE); } catch (x) {}

          setBtnState();
          setLocalState();
          showFloat();
          startTicking();
        } else {
          alert((res && res.data && res.data.message) || "Reopen failed");
        }
      })
      .fail(function () {
        alert("Reopen failed. Check Network tab for admin-ajax.php response.");
      });
  });

// Delete single entry


  function initProjectsPage() {
    var table = document.getElementById('awd-ttt-projects-table');
    var addBtn = document.getElementById('awd-ttt-add-project');
    if (!table || !addBtn || !window.FRTLP_TLOG) return;

    var users = Array.isArray(FRTLP_TLOG.projectUsers) ? FRTLP_TLOG.projectUsers : [];
    var optName = FRTLP_TLOG.projectsOption || 'frtlp_tlog_projects';

    function buildSelect(name) {
      var sel = document.createElement('select');
      sel.name = name;
      sel.innerHTML = '<option value="0">— Select client —</option>';
      users.forEach(function (u) {
        var o = document.createElement('option');
        o.value = String(u.id);
        o.textContent = u.name;
        sel.appendChild(o);
      });
      return sel;
    }

    function reindex() {
      var rows = table.querySelectorAll('tbody tr');
      rows.forEach(function (tr, i) {
        var select = tr.querySelector('select');
        var input = tr.querySelector('input[type="text"]');
        if (select) select.name = optName + '[' + i + '][client_user_id]';
        if (input) input.name = optName + '[' + i + '][project]';
      });
    }

    table.addEventListener('click', function (e) {
      if (e.target && e.target.classList.contains('awd-ttt-remove-row')) {
        e.preventDefault();
        var row = e.target.closest('tr');
        if (row) row.remove();
        reindex();
      }
    });

    addBtn.addEventListener('click', function () {
      var tbody = table.querySelector('tbody');
      if (!tbody) return;
      var idx = tbody.querySelectorAll('tr').length;
      var tr = document.createElement('tr');
      var td1 = document.createElement('td');
      td1.appendChild(buildSelect(optName + '[' + idx + '][client_user_id]'));
      var td2 = document.createElement('td');
      var input = document.createElement('input');
      input.type = 'text';
      input.className = 'regular-text';
      input.placeholder = 'e.g. Website Build';
      input.name = optName + '[' + idx + '][project]';
      td2.appendChild(input);
      var td3 = document.createElement('td');
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'button awd-ttt-remove-row';
      btn.textContent = 'Remove';
      td3.appendChild(btn);
      tr.appendChild(td1);
      tr.appendChild(td2);
      tr.appendChild(td3);
      tbody.appendChild(tr);
    });
  }

  $(document).on("click", ".awd-ttt-del", function () {
    if (!confirm(FRTLP_TLOG.i18n.confirm_delete)) return;

    var id = $(this).data("id");
    ajax("frtlp_tlog_delete_entry", { id: id }).done(function (res) {
      if (res && res.success) window.location.reload();
    });
  });

  // Delete all
  $(document).on("click", "#awd-ttt-delete-all", function () {
    if (!confirm(FRTLP_TLOG.i18n.confirm_delete_all)) return;

    var user_id =
      (window.FRTLP_TLOG && window.FRTLP_TLOG.entriesUserId) || $(this).data("user");

    ajax("frtlp_tlog_delete_all", { user_id: user_id }).done(function (res) {
      if (res && res.success) window.location.reload();
    });
  });

  // ESC closes modal
  $(document).on("keydown", function (e) {
    if (e.key === "Escape" && !$("#awd-ttt-modal").hasClass("awd-ttt-hidden")) {
      closeModal();
    }
  });

  $(function () {
    console.log("[AWD TTT] admin.js loaded (floating enabled)");

    applyFloatPos();
    makeFloatDraggable();

    // Apply saved state immediately (so it appears even before ajax)
    try { applyLocalState(localStorage.getItem(LS_STATE)); } catch (e) {}

    // Then reconcile with server (source of truth)
    refreshState();
  });

  // Admin bar stray "1" cleanup (defensive)
  $(function () {
    var $li = $("#wp-admin-bar-awd-ttt");
    if (!$li.length) return;
    $li.contents().filter(function () {
      return this.nodeType === 3 && (this.nodeValue || "").trim() === "1";
    }).remove();
  });

})(jQuery);