/**
 * TimeGuard - Freelancer Time Log Pro
 * Admin behaviour: timer, modals, projects editor.
 */
(function ($) {
	"use strict";

	var TG = window.FRTLP_TLOG || {};
	var i18n = TG.i18n || {};

	var running = false;
	var status = "idle";
	var startedAtGmt = 0;
	var accumulatedSeconds = 0;
	var serverSkew = 0;
	var tickTimer = null;
	var prefill = null;
	var editId = 0;
	var manualDefaultDate = "";

	var LS_STATE = "frtlp_tlog_state_v2";
	var LS_POS = "frtlp_tlog_float_pos_v1";
	var LS_HIDE = "frtlp_tlog_float_hide_v1";
	var LS_MODAL_POS = "frtlp_tlog_modal_pos_v1";
	var LS_LAST_PROJECT = "frtlp_tlog_last_project_v1";

	/* ---------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------- */

	function t(key, fallback) {
		return i18n[key] || fallback || "";
	}

	function fmt(sec) {
		sec = Math.max(0, Math.floor(sec));
		var h = String(Math.floor(sec / 3600)).padStart(2, "0");
		var m = String(Math.floor((sec % 3600) / 60)).padStart(2, "0");
		var s = String(sec % 60).padStart(2, "0");
		return h + ":" + m + ":" + s;
	}

	function nowGmt() {
		return Math.floor(Date.now() / 1000) + serverSkew;
	}

	function $timer() { return $("#awd-ttt-timer"); }
	function $float() { return $("#awd-ttt-float"); }
	function $floatTime() { return $("#awd-ttt-float-time"); }

	function ajax(action, data) {
		return $.ajax({
			url: TG.ajaxurl,
			type: "POST",
			dataType: "json",
			data: $.extend({ action: action, nonce: TG.nonce }, data || {})
		});
	}

	function errorFrom(res, xhr, fallback) {
		if (res && res.data && res.data.message) {
			return res.data.message;
		}
		if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
			return xhr.responseJSON.data.message;
		}
		return fallback || t("generic_error", "Something went wrong.");
	}

	function notify(message) {
		window.alert(message);
	}

	function rememberProject(key) {
		if (!key) { return; }
		try { localStorage.setItem(LS_LAST_PROJECT, key); } catch (e) {}
	}

	function lastProject() {
		try { return localStorage.getItem(LS_LAST_PROJECT) || ""; } catch (e) { return ""; }
	}

	function preselectProject($sel) {
		if (!$sel.length || $sel.val()) {
			// Keep an existing (prefilled) selection.
		}
		var key = lastProject();
		if (!key) { return; }
		if ($sel.find('option[value="' + key.replace(/"/g, '\\"') + '"]').length) {
			$sel.val(key);
		}
	}


	/* ---------------------------------------------------------
	 * Timer display
	 * ------------------------------------------------------- */

	function stopTicking() {
		if (tickTimer) {
			window.clearInterval(tickTimer);
		}
		tickTimer = null;
	}

	function startTicking() {
		stopTicking();
		tickTimer = window.setInterval(function () {
			var diff = accumulatedSeconds + (nowGmt() - startedAtGmt);
			var val = fmt(diff);
			$timer().text(val);
			if ($floatTime().length) {
				$floatTime().text(val);
			}
		}, 250);
	}

	function updateDisplayedTime() {
		var val = fmt(accumulatedSeconds || 0);
		$timer().text(val);
		if ($floatTime().length) {
			$floatTime().text(val);
		}
	}

	function setBtnState() {
		var $btn = $("#awd-ttt-btn");
		if (!$btn.length) {
			return;
		}

		if (status === "paused") {
			$btn.removeClass("awd-ttt-stop").addClass("awd-ttt-start").text(t("resume", "Resume"));
			return;
		}

		if (running) {
			$btn.removeClass("awd-ttt-start").addClass("awd-ttt-stop").text(t("stop", "Stop"));
		} else {
			$btn.removeClass("awd-ttt-stop").addClass("awd-ttt-start").text(t("start", "Start"));
		}
	}

	function setLocalState() {
		try {
			localStorage.setItem(LS_STATE, JSON.stringify({
				running: running,
				status: status,
				startedAtGmt: startedAtGmt,
				accumulatedSeconds: accumulatedSeconds
			}));
		} catch (e) {}
	}

	function applyLocalState(raw) {
		if (!raw) {
			return;
		}

		try {
			var st = typeof raw === "string" ? JSON.parse(raw) : raw;
			if (!st) {
				return;
			}

			running = !!st.running;
			status = st.status || (running ? "running" : "idle");
			startedAtGmt = parseInt(st.startedAtGmt || "0", 10);
			accumulatedSeconds = parseInt(st.accumulatedSeconds || "0", 10);

			setBtnState();

			if (running && startedAtGmt > 0) {
				showFloat();
				startTicking();
			} else {
				stopTicking();
				updateDisplayedTime();
				hideFloat(false);
			}
		} catch (e) {}
	}

	function applyState(d) {
		status = d.status || "idle";
		running = status === "running";
		startedAtGmt = parseInt(d.started_at_gmt || "0", 10);
		accumulatedSeconds = parseInt(d.accumulated_seconds || 0, 10);

		if (d.server_gmt) {
			serverSkew = parseInt(d.server_gmt, 10) - Math.floor(Date.now() / 1000);
		}

		if (d.prefill) {
			prefill = d.prefill;
		}

		setBtnState();
		setLocalState();

		if (running && startedAtGmt > 0) {
			showFloat();
			startTicking();
		} else {
			stopTicking();
			updateDisplayedTime();
			if (status === "idle") {
				hideFloat(true);
			}
		}
	}

	function refreshState() {
		return ajax("frtlp_tlog_get_state").done(function (res) {
			if (res && res.success) {
				applyState(res.data);
			}
		});
	}

	/* ---------------------------------------------------------
	 * Floating widget
	 * ------------------------------------------------------- */

	function isFloatHiddenByUser() {
		try {
			return localStorage.getItem(LS_HIDE) === "1";
		} catch (e) {
			return false;
		}
	}

	function showFloat() {
		if (!$float().length || isFloatHiddenByUser()) {
			return;
		}
		$float().removeClass("awd-ttt-hidden");
	}

	function hideFloat(clearPreference) {
		if (!$float().length) {
			return;
		}
		$float().addClass("awd-ttt-hidden");
		if (clearPreference) {
			try { localStorage.removeItem(LS_HIDE); } catch (e) {}
		}
	}

	function applyFloatPos() {
		if (!$float().length) {
			return;
		}
		try {
			var pos = JSON.parse(localStorage.getItem(LS_POS) || "null");
			if (!pos || typeof pos.x !== "number" || typeof pos.y !== "number") {
				return;
			}
			var x = Math.min(Math.max(0, pos.x), Math.max(0, $(window).width() - 60));
			var y = Math.min(Math.max(0, pos.y), Math.max(0, $(window).height() - 60));
			$float().css({ left: x + "px", top: y + "px", right: "auto", bottom: "auto" });
		} catch (e) {}
	}

	function makeDraggable($el, $handle, storageKey) {
		if (!$el.length || !$handle.length || $el.data("tg-draggable")) {
			return;
		}
		$el.data("tg-draggable", true);

		var dragging = false;
		var startX = 0, startY = 0, origX = 0, origY = 0;

		function onMove(ev) {
			if (!dragging) {
				return;
			}

			var w = $el.outerWidth();
			var h = $el.outerHeight();
			var x = Math.min($(window).width() - 20 - w, Math.max(10, ev.clientX - startX + origX));
			var y = Math.min($(window).height() - 20 - h, Math.max(10, ev.clientY - startY + origY));

			$el.addClass("awd-ttt-modal-manual");
			$el.css({ left: x + "px", top: y + "px", right: "auto", bottom: "auto" });
		}

		function onUp() {
			if (!dragging) {
				return;
			}
			dragging = false;
			document.removeEventListener("mousemove", onMove);
			document.removeEventListener("mouseup", onUp);

			var rect = $el[0].getBoundingClientRect();
			try {
				localStorage.setItem(storageKey, JSON.stringify({ x: rect.left, y: rect.top, left: rect.left, top: rect.top }));
			} catch (e) {}
		}

		$handle.on("mousedown", function (ev) {
			if ($(ev.target).closest(".awd-ttt-x").length) {
				return;
			}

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

	/* ---------------------------------------------------------
	 * Stop / save modal
	 * ------------------------------------------------------- */

	function applyModalPos() {
		var $inner = $("#awd-ttt-modal .awd-ttt-modal-inner").first();
		if (!$inner.length) {
			return;
		}

		try {
			var pos = JSON.parse(localStorage.getItem(LS_MODAL_POS) || "null");
			if (!pos || typeof pos.left !== "number") {
				return;
			}

			var maxLeft = Math.max(10, $(window).width() - $inner.outerWidth() - 20);
			var maxTop = Math.max(10, $(window).height() - $inner.outerHeight() - 20);

			$inner.addClass("awd-ttt-modal-manual").css({
				left: Math.min(pos.left, maxLeft) + "px",
				top: Math.min(pos.top, maxTop) + "px"
			});
		} catch (e) {}
	}

	function openModal() {
		$("#awd-ttt-duration").text($timer().text());
		$("#awd-ttt-modal-backdrop").removeClass("awd-ttt-hidden");
		$("#awd-ttt-modal").removeClass("awd-ttt-hidden");

		applyModalPos();
		makeDraggable($("#awd-ttt-modal .awd-ttt-modal-inner").first(), $("#awd-ttt-modal .awd-ttt-modal-header").first(), LS_MODAL_POS);
	}

	function closeModal() {
		$("#awd-ttt-modal-backdrop").addClass("awd-ttt-hidden");
		$("#awd-ttt-modal").addClass("awd-ttt-hidden");
	}

	function showChoiceMode() {
		$("#awd-ttt-choice").removeClass("awd-ttt-hidden");
		$("#awd-ttt-form").hide();
		$("#awd-ttt-save").hide();
		$("#awd-ttt-cancel").text(t("close", "Close"));
	}

	function showFormMode() {
		$("#awd-ttt-choice").addClass("awd-ttt-hidden");
		$("#awd-ttt-form").show();
		$("#awd-ttt-save").show();
		$("#awd-ttt-cancel").text(t("cancel", "Cancel"));

		var $proj = $("#awd-ttt-project");
		var applied = false;

		if (prefill) {
			if (prefill.project_key && $proj.find('option[value="' + prefill.project_key.replace(/"/g, '\\"') + '"]').length) {
				$proj.val(prefill.project_key);
				applied = true;
			}
			if (prefill.ticket) { $("#awd-ttt-ticket").val(prefill.ticket); }
			if (prefill.tag) { $("#awd-ttt-tag").val(prefill.tag); }
			if (prefill.description) { $("#awd-ttt-desc").val(prefill.description); }
		}

		// No project came from the timer: default to the last one you used.
		if (!applied) {
			preselectProject($proj);
		}

		$("#awd-ttt-desc").trigger("focus");
	}

	function pauseThenChoose() {
		ajax("frtlp_tlog_pause")
			.done(function (res) {
				if (res && res.success) {
					applyState($.extend({ status: "paused" }, res.data));
					openModal();
					showChoiceMode();
				} else {
					notify(errorFrom(res, null));
				}
			})
			.fail(function (xhr) {
				notify(errorFrom(null, xhr));
			});
	}

	function doResume() {
		ajax("frtlp_tlog_resume")
			.done(function (res) {
				if (res && res.success) {
					applyState($.extend({ status: "running" }, res.data));
				} else {
					notify(errorFrom(res, null));
				}
			})
			.fail(function (xhr) {
				notify(errorFrom(null, xhr));
			});
	}

	/* ---------------------------------------------------------
	 * Manual entry modal
	 * ------------------------------------------------------- */

	// Reset the shared modal back to a blank "new entry" form.
	function resetManualFields() {
		$("#tg-manual-date").val(manualDefaultDate || "");
		$("#tg-manual-hours").val("1");
		$("#tg-manual-minutes").val("0");
		$("#tg-manual-ticket").val("");
		$("#tg-manual-tag").val("");
		$("#tg-manual-desc").val("");
		$("#tg-manual-billable").prop("checked", true);
	}

	function showManual() {
		$("#tg-manual-backdrop").removeClass("awd-ttt-hidden");
		$("#tg-manual-modal").removeClass("awd-ttt-hidden");
		makeDraggable($("#tg-manual-modal .awd-ttt-modal-inner").first(), $("#tg-manual-modal .awd-ttt-modal-header").first(), "frtlp_tlog_manual_pos_v1");
	}

	function openManual() {
		editId = 0;
		$("#tg-manual-title").text(t("new_title", "New time entry"));
		$("#tg-manual-save").text(t("save_entry", "Save entry"));
		resetManualFields();
		showManual();
		preselectProject($("#tg-manual-project"));
		$("#tg-manual-project").trigger("focus");
	}

	// Open the same modal to edit an existing entry, prefilled from its row.
	function openEdit(data) {
		editId = parseInt(data.id, 10) || 0;
		if (!editId) { return; }

		$("#tg-manual-title").text(t("edit_title", "Edit time entry"));
		$("#tg-manual-save").text(t("save_changes", "Save changes"));

		var $proj = $("#tg-manual-project");
		var key = data.projectKey || "";
		if (key && $proj.find('option[value="' + String(key).replace(/"/g, '\\"') + '"]').length) {
			$proj.val(key);
		}

		$("#tg-manual-date").val(data.date || manualDefaultDate || "");
		$("#tg-manual-hours").val(String(parseInt(data.hours, 10) || 0));
		$("#tg-manual-minutes").val(String(parseInt(data.minutes, 10) || 0));
		$("#tg-manual-ticket").val(data.ticket || "");
		$("#tg-manual-tag").val(data.tag || "");
		$("#tg-manual-desc").val(data.desc || "");
		$("#tg-manual-billable").prop("checked", String(data.billable) === "1");

		showManual();
		$("#tg-manual-project").trigger("focus");
	}

	function closeManual() {
		$("#tg-manual-backdrop").addClass("awd-ttt-hidden");
		$("#tg-manual-modal").addClass("awd-ttt-hidden");
		editId = 0;
		$("#tg-manual-title").text(t("new_title", "New time entry"));
		$("#tg-manual-save").text(t("save_entry", "Save entry"));
	}

	/* ---------------------------------------------------------
	 * Projects editor
	 * ------------------------------------------------------- */

	function initProjectsPage() {
		var table = document.getElementById("awd-ttt-projects-table");
		var addBtn = document.getElementById("awd-ttt-add-project");

		if (!table || !addBtn) {
			return;
		}

		var users = Array.isArray(TG.projectUsers) ? TG.projectUsers : [];
		var optName = TG.projectsOption || "frtlp_tlog_projects";
		var defaultRate = parseFloat(TG.defaultRate || 0) || 0;

		function reindex() {
			var rows = table.querySelectorAll("tbody tr");
			Array.prototype.forEach.call(rows, function (tr, i) {
				var select = tr.querySelector("select");
				var project = tr.querySelector('input.tg-input-project');
				var rate = tr.querySelector('input.tg-input-rate');

				if (select) { select.name = optName + "[" + i + "][client_user_id]"; }
				if (project) { project.name = optName + "[" + i + "][project]"; }
				if (rate) { rate.name = optName + "[" + i + "][rate]"; }
			});

			var empty = document.getElementById("tg-projects-empty");
			if (empty) {
				empty.classList.toggle("awd-ttt-hidden", rows.length > 0);
			}
		}

		function buildSelect(name) {
			var sel = document.createElement("select");
			sel.name = name;
			sel.className = "tg-input";

			var none = document.createElement("option");
			none.value = "0";
			none.textContent = t("select_client", "- Select client -");
			sel.appendChild(none);

			users.forEach(function (u) {
				var o = document.createElement("option");
				o.value = String(u.id);
				o.textContent = u.name;
				sel.appendChild(o);
			});

			return sel;
		}

		table.addEventListener("click", function (e) {
			var target = e.target.closest ? e.target.closest(".awd-ttt-remove-row") : null;
			if (!target) {
				return;
			}

			e.preventDefault();
			var row = target.closest("tr");
			if (row) {
				row.parentNode.removeChild(row);
			}
			reindex();
		});

		addBtn.addEventListener("click", function (e) {
			e.preventDefault();

			if (!users.length) {
				notify(t("no_users", "The client list could not be loaded. Please reload this page."));
				return;
			}

			var tbody = table.querySelector("tbody");
			if (!tbody) {
				return;
			}

			var idx = tbody.querySelectorAll("tr").length;
			var tr = document.createElement("tr");

			// Project name.
			var td1 = document.createElement("td");
			var wrap = document.createElement("span");
			wrap.className = "tg-proj";
			var dot = document.createElement("span");
			dot.className = "tg-proj-dot tg-tone-blue";
			var input = document.createElement("input");
			input.type = "text";
			input.className = "tg-input tg-input-project";
			input.placeholder = t("project_placeholder", "e.g. Website Build");
			input.name = optName + "[" + idx + "][project]";
			wrap.appendChild(dot);
			wrap.appendChild(input);
			td1.appendChild(wrap);

			// Client.
			var td2 = document.createElement("td");
			td2.appendChild(buildSelect(optName + "[" + idx + "][client_user_id]"));

			// Total time.
			var td3 = document.createElement("td");
			td3.className = "tg-num tg-mono";
			td3.textContent = "0h 00m";

			// Billable bar.
			var td4 = document.createElement("td");
			td4.innerHTML = '<div class="tg-bar-label">0h 00m (0%)</div><div class="tg-bar"><span class="tg-bar-fill tg-tone-blue" style="width:0%"></span></div>';

			// Rate.
			var td5 = document.createElement("td");
			td5.className = "tg-num";
			var rateWrap = document.createElement("span");
			rateWrap.className = "tg-rate";
			var cur = document.createElement("span");
			cur.className = "tg-rate-cur";
			cur.textContent = TG.currency || "";
			var rate = document.createElement("input");
			rate.type = "number";
			rate.step = "0.01";
			rate.min = "0";
			rate.className = "tg-input tg-input-rate";
			rate.name = optName + "[" + idx + "][rate]";
			rate.value = defaultRate.toFixed(2);
			rateWrap.appendChild(cur);
			rateWrap.appendChild(rate);
			td5.appendChild(rateWrap);

			// Earnings.
			var td6 = document.createElement("td");
			td6.className = "tg-num tg-strong";
			td6.textContent = (TG.currency || "") + "0.00";

			// Actions.
			var td7 = document.createElement("td");
			td7.className = "tg-actions-col";
			var menu = document.createElement("div");
			menu.className = "tg-rowmenu";
			var menuBtn = document.createElement("button");
			menuBtn.type = "button";
			menuBtn.className = "tg-rowmenu-btn";
			menuBtn.innerHTML = '<span class="dashicons dashicons-ellipsis"></span>';
			var list = document.createElement("div");
			list.className = "tg-rowmenu-list";
			var removeBtn = document.createElement("button");
			removeBtn.type = "button";
			removeBtn.className = "awd-ttt-remove-row";
			removeBtn.textContent = t("remove", "Remove project");
			list.appendChild(removeBtn);
			menu.appendChild(menuBtn);
			menu.appendChild(list);
			td7.appendChild(menu);

			tr.appendChild(td1);
			tr.appendChild(td2);
			tr.appendChild(td3);
			tr.appendChild(td4);
			tr.appendChild(td5);
			tr.appendChild(td6);
			tr.appendChild(td7);
			tbody.appendChild(tr);

			reindex();
			input.focus();
		});

		reindex();
	}

	/* ---------------------------------------------------------
	 * Event bindings
	 * ------------------------------------------------------- */

	// Admin bar Start / Stop / Resume.
	$(document).on("click keydown", "#awd-ttt-btn", function (e) {
		if (e.type === "keydown" && e.key !== "Enter" && e.key !== " ") {
			return;
		}

		e.preventDefault();

		if (status === "paused") {
			doResume();
			return;
		}

		if (!running) {
			ajax("frtlp_tlog_start")
				.done(function (res) {
					if (res && res.success) {
						try { localStorage.removeItem(LS_HIDE); } catch (x) {}
						prefill = null;
						applyState($.extend({ status: "running", accumulated_seconds: 0 }, res.data));
						applyFloatPos();
						showFloat();
					} else {
						notify(errorFrom(res, null));
					}
				})
				.fail(function (xhr) {
					notify(errorFrom(null, xhr));
				});
			return;
		}

		pauseThenChoose();
	});

	$(document).on("click", "#awd-ttt-float-stop", function (e) {
		e.preventDefault();
		if (running) {
			pauseThenChoose();
		}
	});

	$(document).on("click", "#awd-ttt-float-hide", function (e) {
		e.preventDefault();
		try { localStorage.setItem(LS_HIDE, "1"); } catch (x) {}
		hideFloat(false);
	});

	$(document).on("click", "#awd-ttt-modal-close", closeModal);
	$(document).on("click", "#awd-ttt-modal-backdrop", closeModal);

	$(document).on("click", "#awd-ttt-cancel", function () {
		if ($("#awd-ttt-form").is(":visible") && $("#awd-ttt-choice").hasClass("awd-ttt-hidden")) {
			showChoiceMode();
			return;
		}
		closeModal();
	});

	$(document).on("click", "#awd-ttt-choice-finalize", showFormMode);

	$(document).on("click", "#awd-ttt-choice-resume", function () {
		closeModal();
		doResume();
	});

	$(document).on("click", "#awd-ttt-choice-discard", function () {
		if (!window.confirm(t("confirm_discard", "Discard the tracked time?"))) {
			return;
		}

		ajax("frtlp_tlog_discard").done(function (res) {
			if (res && res.success) {
				closeModal();
				applyState({ status: "idle", accumulated_seconds: 0, started_at_gmt: 0 });
			}
		});
	});

	// Finalize / save.
	$(document).on("click", "#awd-ttt-save", function () {
		var $save = $(this);
		var projectKey = $("#awd-ttt-project").val();

		if (!projectKey) {
			notify(t("generic_error", "Please choose a project."));
			return;
		}

		$save.prop("disabled", true).text(t("saving", "Saving..."));

		ajax("frtlp_tlog_finalize", {
			project_key: projectKey,
			ticket: $("#awd-ttt-ticket").val(),
			tag: $("#awd-ttt-tag").val(),
			description: $("#awd-ttt-desc").val(),
			billable: $("#awd-ttt-billable").is(":checked") ? 1 : 0
		})
			.done(function (res) {
				if (res && res.success) {
					rememberProject(projectKey);
					prefill = null;
					applyState({ status: "idle", accumulated_seconds: 0, started_at_gmt: 0 });
					closeModal();
					window.location.reload();
					return;
				}
				notify(errorFrom(res, null));
			})
			.fail(function (xhr) {
				notify(errorFrom(null, xhr));
			})
			.always(function () {
				$save.prop("disabled", false).text(t("save", "Save"));
			});
	});

	// Manual entry.
	$(document).on("click", "#tg-new-entry", function (e) {
		e.preventDefault();
		openManual();
	});

	$(document).on("click", "#tg-manual-close, #tg-manual-cancel, #tg-manual-backdrop", function (e) {
		e.preventDefault();
		closeManual();
	});

	$(document).on("click", "#tg-manual-save", function () {
		var $save = $(this);
		var projectKey = $("#tg-manual-project").val();
		var hours = parseInt($("#tg-manual-hours").val() || "0", 10);
		var minutes = parseInt($("#tg-manual-minutes").val() || "0", 10);

		if (!projectKey) {
			notify(t("generic_error", "Please choose a project."));
			return;
		}

		if ((hours * 60 + minutes) < 1) {
			notify(t("invalid_duration", "Please enter a duration greater than zero."));
			return;
		}

		var isEdit = editId > 0;
		var action = isEdit ? "frtlp_tlog_update_entry" : "frtlp_tlog_manual_entry";
		var payload = {
			project_key: projectKey,
			date: $("#tg-manual-date").val(),
			hours: hours,
			minutes: minutes,
			ticket: $("#tg-manual-ticket").val(),
			tag: $("#tg-manual-tag").val(),
			description: $("#tg-manual-desc").val(),
			billable: $("#tg-manual-billable").is(":checked") ? 1 : 0
		};
		if (isEdit) {
			payload.id = editId;
		}

		var savingLabel = isEdit ? t("save_changes", "Save changes") : t("save_entry", "Save entry");

		$save.prop("disabled", true).text(t("saving", "Saving..."));

		ajax(action, payload)
			.done(function (res) {
				if (res && res.success) {
					rememberProject(projectKey);
					window.location.reload();
					return;
				}
				notify(errorFrom(res, null));
			})
			.fail(function (xhr) {
				notify(errorFrom(null, xhr));
			})
			.always(function () {
				$save.prop("disabled", false).text(savingLabel);
			});
	});

	// Edit an existing entry: open the shared modal, prefilled from the row.
	$(document).on("click", ".awd-ttt-edit", function (e) {
		e.preventDefault();

		var $btn = $(this);
		closeRowMenus();
		openEdit({
			id: $btn.data("id"),
			projectKey: $btn.attr("data-project-key"),
			date: $btn.attr("data-date"),
			hours: $btn.attr("data-hours"),
			minutes: $btn.attr("data-minutes"),
			ticket: $btn.attr("data-ticket"),
			tag: $btn.attr("data-tag"),
			desc: $btn.attr("data-desc"),
			billable: $btn.attr("data-billable")
		});
	});

	// Row menus.
	function closeRowMenus() {
		$(".tg-rowmenu").removeClass("is-open").find(".tg-rowmenu-btn").attr("aria-expanded", "false");
		$(".tg-rowmenu-list").removeAttr("style");
	}

	$(document).on("click", ".tg-rowmenu-btn", function (e) {
		e.preventDefault();
		e.stopPropagation();

		var $menu = $(this).closest(".tg-rowmenu");
		var isOpen = $menu.hasClass("is-open");

		closeRowMenus();

		if (isOpen) {
			return;
		}

		$menu.addClass("is-open");
		$(this).attr("aria-expanded", "true");

		// The menu is fixed-positioned so the card's overflow can never clip it.
		var $list = $menu.find(".tg-rowmenu-list");
		var rect = this.getBoundingClientRect();
		var lw = $list.outerWidth();
		var lh = $list.outerHeight();
		var margin = 8;

		var left = rect.right - lw;
		if (left < margin) { left = margin; }

		var top = rect.bottom + 4;
		// Flip above the button when there is not enough room below.
		if (top + lh > window.innerHeight - margin) {
			top = rect.top - lh - 4;
			if (top < margin) {
				top = Math.max(margin, window.innerHeight - lh - margin);
			}
		}

		$list.css({ left: Math.round(left) + "px", top: Math.round(top) + "px" });
	});

	$(document).on("click", closeRowMenus);
	$(window).on("scroll resize", closeRowMenus);

	// Billable toggle.
	$(document).on("click", ".tg-toggle-billable", function (e) {
		e.preventDefault();

		var $btn = $(this);
		var id = $btn.data("id");
		if (!id || $btn.hasClass("is-busy")) {
			return;
		}

		$btn.addClass("is-busy");

		ajax("frtlp_tlog_toggle_billable", { id: id })
			.done(function (res) {
				if (res && res.success) {
					window.location.reload();
					return;
				}
				notify(errorFrom(res, null));
			})
			.fail(function (xhr) {
				notify(errorFrom(null, xhr));
			})
			.always(function () {
				$btn.removeClass("is-busy");
			});
	});

	// Reopen an entry.
	$(document).on("click", ".awd-ttt-reopen", function (e) {
		e.preventDefault();

		var id = $(this).data("id");
		if (!id) {
			return;
		}

		ajax("frtlp_tlog_reopen", { id: id })
			.done(function (res) {
				if (res && res.success) {
					try { localStorage.removeItem(LS_HIDE); } catch (x) {}
					applyState($.extend({ status: "running", accumulated_seconds: 0 }, res.data));
					showFloat();
				} else {
					notify(errorFrom(res, null));
				}
			})
			.fail(function (xhr) {
				notify(errorFrom(null, xhr));
			});
	});

	// Delete a single entry.
	$(document).on("click", ".awd-ttt-del", function (e) {
		e.preventDefault();

		if (!window.confirm(t("confirm_delete", "Delete this entry?"))) {
			return;
		}

		ajax("frtlp_tlog_delete_entry", { id: $(this).data("id") })
			.done(function (res) {
				if (res && res.success) {
					window.location.reload();
					return;
				}
				notify(errorFrom(res, null));
			})
			.fail(function (xhr) {
				notify(errorFrom(null, xhr));
			});
	});

	// Delete every entry.
	$(document).on("click", "#awd-ttt-delete-all", function (e) {
		e.preventDefault();

		if (!window.confirm(t("confirm_delete_all", "Delete all entries?"))) {
			return;
		}

		ajax("frtlp_tlog_delete_all", { user_id: TG.entriesUserId || $(this).data("user") })
			.done(function (res) {
				if (res && res.success) {
					window.location.reload();
					return;
				}
				notify(errorFrom(res, null));
			})
			.fail(function (xhr) {
				notify(errorFrom(null, xhr));
			});
	});

	// Delete all logged time for a project.
	$(document).on("click", ".awd-ttt-del-project", function (e) {
		e.preventDefault();

		var project = $(this).data("project");
		if (!project || !window.confirm(t("confirm_delete_project", "Delete all logged time for this project?"))) {
			return;
		}

		ajax("frtlp_tlog_delete_project", { project_label: project })
			.done(function (res) {
				if (res && res.success) {
					window.location.reload();
					return;
				}
				notify(errorFrom(res, null));
			})
			.fail(function (xhr) {
				notify(errorFrom(null, xhr));
			});
	});

	// ESC closes whichever modal is open.
	$(document).on("keydown", function (e) {
		if (e.key !== "Escape") {
			return;
		}
		if (!$("#awd-ttt-modal").hasClass("awd-ttt-hidden")) {
			closeModal();
		}
		if (!$("#tg-manual-modal").hasClass("awd-ttt-hidden")) {
			closeManual();
		}
	});

	// Keep tabs in sync.
	window.addEventListener("storage", function (e) {
		if (e.key === LS_STATE) {
			applyLocalState(e.newValue);
		}
	});

	/* ---------------------------------------------------------
	 * Boot
	 * ------------------------------------------------------- */

	/* ---------------------------------------------------------
	 * Planning (calendar)
	 *
	 * The month grid is drawn here from JSON the page prints, so moving
	 * between months, saving and deleting never reload the page.
	 * Dates are plain "Y-m-d" strings in the site's timezone; all date
	 * maths runs in UTC so daylight-saving changes can never shift a day.
	 * ------------------------------------------------------- */

	var PLAN_LANES = 3;
	var LS_PLAN_HIDDEN = "frtlp_tlog_plan_hidden_v1";

	var plan = null;

	function pd(str) {
		var p = String(str).split("-");
		return Date.UTC(+p[0], +p[1] - 1, +p[2]);
	}

	function ymd(ms) {
		var d = new Date(ms);
		return d.getUTCFullYear() + "-" + String(d.getUTCMonth() + 1).padStart(2, "0") + "-" + String(d.getUTCDate()).padStart(2, "0");
	}

	function addDays(str, n) {
		return ymd(pd(str) + n * 86400000);
	}

	function daysBetween(a, b) {
		return Math.round((pd(b) - pd(a)) / 86400000);
	}

	function windowFor(month) {
		var first = month + "-01";
		var dow = new Date(pd(first)).getUTCDay();
		var back = (dow - plan.startOfWeek + 7) % 7;
		var from = addDays(first, -back);
		return { from: from, to: addDays(from, 41) };
	}

	function shiftMonth(month, n) {
		var p = month.split("-");
		var d = new Date(Date.UTC(+p[0], +p[1] - 1 + n, 1));
		return d.getUTCFullYear() + "-" + String(d.getUTCMonth() + 1).padStart(2, "0");
	}

	function fmtDate(str, opts) {
		try {
			return new Intl.DateTimeFormat(plan.locale, $.extend({ timeZone: "UTC" }, opts)).format(new Date(pd(str)));
		} catch (e) {
			return new Intl.DateTimeFormat("en", $.extend({ timeZone: "UTC" }, opts)).format(new Date(pd(str)));
		}
	}

	function pt(key, fallback) {
		return (plan && plan.i18n && plan.i18n[key]) || fallback || "";
	}

	function kindOf(key) {
		for (var i = 0; i < plan.kinds.length; i++) {
			if (plan.kinds[i].key === key) {
				return plan.kinds[i];
			}
		}
		return plan.kinds[0];
	}

	function hasKind(key) {
		return plan.kinds.some(function (k) { return k.key === key; });
	}

	// Default type for a new item: the preferred one if it still exists,
	// otherwise the first type in the list.
	function defaultKind(preferred) {
		return preferred && hasKind(preferred) ? preferred : plan.kinds[0].key;
	}

	// Readable text on a solid bar of any colour the user picked.
	function inkFor(hex) {
		var m = /^#?([0-9a-f]{6})$/i.exec(hex || "");
		if (!m) { return "#fff"; }
		var n = parseInt(m[1], 16);
		var lin = [n >> 16 & 255, n >> 8 & 255, n & 255].map(function (c) {
			c /= 255;
			return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4);
		});
		var L = 0.2126 * lin[0] + 0.7152 * lin[1] + 0.0722 * lin[2];
		return L > 0.4 ? "#0f172a" : "#fff";
	}

	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text !== undefined && text !== null) { n.textContent = text; }
		return n;
	}

	function visibleItems() {
		return plan.items.filter(function (it) {
			return !plan.hidden[it.kind];
		});
	}

	function timeLabel(it) {
		if (!it.startTime) {
			return "";
		}
		return it.endTime ? it.startTime + "–" + it.endTime : it.startTime;
	}

	function sortItems(list) {
		return list.slice().sort(function (a, b) {
			if (a.start !== b.start) { return a.start < b.start ? -1 : 1; }
			var la = daysBetween(a.start, a.end), lb = daysBetween(b.start, b.end);
			if (la !== lb) { return lb - la; }
			if ((a.startTime || "") !== (b.startTime || "")) {
				// Timed items (appointments, deadlines) before all-day notes,
				// so a busy day hides a note behind "+N more", not a meeting.
				if (!a.startTime) { return 1; }
				if (!b.startTime) { return -1; }
				return a.startTime < b.startTime ? -1 : 1;
			}
			return a.id - b.id;
		});
	}

	/* ---------- Rendering ---------- */

	function renderPlan() {
		var monthStart = plan.month + "-01";
		document.getElementById("tg-plan-month").textContent = fmtDate(monthStart, { month: "long", year: "numeric" });

		renderLegend();
		renderHead();
		renderGrid();
		renderSide();
	}

	function renderLegend() {
		var box = document.getElementById("tg-plan-legend");
		box.textContent = "";
		plan.kinds.forEach(function (k) {
			var b = el("button", "tg-plan-chip" + (plan.hidden[k.key] ? " is-off" : ""));
			b.type = "button";
			b.style.setProperty("--kc", k.color);
			b.setAttribute("aria-pressed", plan.hidden[k.key] ? "false" : "true");
			b.setAttribute("data-kind", k.key);
			b.appendChild(el("i"));
			b.appendChild(document.createTextNode(k.label));
			box.appendChild(b);
		});
	}

	function renderHead() {
		var head = document.getElementById("tg-plan-head");
		head.textContent = "";
		for (var i = 0; i < 7; i++) {
			var d = addDays(plan.from, i);
			var c = el("div", "tg-plan-wd", fmtDate(d, { weekday: "short" }));
			var dow = new Date(pd(d)).getUTCDay();
			if (dow === 0 || dow === 6) { c.className += " is-weekend"; }
			head.appendChild(c);
		}
	}

	function renderGrid() {
		var grid = document.getElementById("tg-plan-grid");
		grid.textContent = "";

		var items = sortItems(visibleItems());

		for (var w = 0; w < 6; w++) {
			var ws = addDays(plan.from, w * 7);
			var we = addDays(ws, 6);
			var week = el("div", "tg-plan-week");
			week.style.setProperty("--lanes", String(PLAN_LANES));

			// Day cells (background layer).
			for (var d = 0; d < 7; d++) {
				var date = addDays(ws, d);
				var cell = el("div", "tg-plan-day");
				var dow = new Date(pd(date)).getUTCDay();
				cell.setAttribute("data-date", date);
				cell.style.gridColumn = String(d + 1);
				if (date.slice(0, 7) !== plan.month) { cell.className += " is-out"; }
				if (dow === 0 || dow === 6) { cell.className += " is-weekend"; }
				if (date === plan.today) { cell.className += " is-today"; }
				if (date < plan.today) { cell.className += " is-past"; }
				if (date === plan.selected) { cell.className += " is-selected"; }

				var num = el("button", "tg-plan-num", String(+date.slice(8)));
				num.type = "button";
				num.setAttribute("data-date", date);
				num.setAttribute("aria-label", fmtDate(date, { weekday: "long", day: "numeric", month: "long" }));
				cell.appendChild(num);
				week.appendChild(cell);
			}

			// Lanes: multi-day items first so periods stay on top, as bars.
			var lanesEnd = [];
			var hiddenPerDay = [0, 0, 0, 0, 0, 0, 0];

			items.forEach(function (it) {
				if (it.end < ws || it.start > we) {
					return;
				}
				var s = Math.max(0, daysBetween(ws, it.start));
				var e = Math.min(6, daysBetween(ws, it.end));

				var lane = 0;
				while (lane < lanesEnd.length && lanesEnd[lane] >= s) {
					lane++;
				}
				lanesEnd[lane] = e;

				if (lane >= PLAN_LANES) {
					for (var x = s; x <= e; x++) { hiddenPerDay[x]++; }
					return;
				}

				var k = kindOf(it.kind);
				var multi = it.start !== it.end;
				var ev = el("button", "tg-plan-ev" + (multi ? " is-multi" : " is-single"));
				ev.type = "button";
				ev.setAttribute("data-id", String(it.id));
				ev.style.setProperty("--kc", k.color);
				ev.style.setProperty("--kt", inkFor(k.color));
				ev.style.gridColumn = (s + 1) + " / " + (e + 2);
				ev.style.gridRow = String(lane + 2);
				if (it.start >= ws) { ev.className += " is-start"; }
				if (it.end <= we) { ev.className += " is-end"; }
				if (it.end < plan.today) { ev.className += " is-past"; }

				var tip = it.title + " · " + k.label;
				if (timeLabel(it)) { tip += " · " + timeLabel(it); }
				ev.title = tip;

				if (!multi) { ev.appendChild(el("i", "tg-plan-ev-dot")); }
				if (timeLabel(it) && (!multi || it.start >= ws)) {
					ev.appendChild(el("span", "tg-plan-ev-time", it.startTime));
				}
				ev.appendChild(el("span", "tg-plan-ev-title", it.title));
				week.appendChild(ev);
			});

			for (var h = 0; h < 7; h++) {
				if (!hiddenPerDay[h]) { continue; }
				var more = el("button", "tg-plan-more", pt("more", "+%d more").replace("%d", hiddenPerDay[h]));
				more.type = "button";
				more.setAttribute("data-date", addDays(ws, h));
				more.style.gridColumn = String(h + 1);
				more.style.gridRow = String(PLAN_LANES + 2);
				week.appendChild(more);
			}

			grid.appendChild(week);
		}
	}

	function relativeDay(date) {
		if (date === plan.today) { return pt("today", "Today"); }
		if (date === addDays(plan.today, 1)) { return pt("tomorrow", "Tomorrow"); }
		return fmtDate(date, { weekday: "short", day: "numeric", month: "short" });
	}

	function agendaRow(it, onDate) {
		var k = kindOf(it.kind);
		var row = el("button", "tg-plan-row");
		row.type = "button";
		row.setAttribute("data-id", String(it.id));
		row.style.setProperty("--kc", k.color);

		var meta = el("span", "tg-plan-row-meta");
		var len = daysBetween(it.start, it.end) + 1;
		if (timeLabel(it) && (!onDate || onDate === it.start)) {
			meta.appendChild(el("span", "tg-plan-badge", timeLabel(it)));
		} else if (len > 1) {
			meta.appendChild(el("span", "tg-plan-badge", pt("days", "%d days").replace("%d", len)));
		} else {
			meta.appendChild(el("span", "tg-plan-badge is-soft", pt("all_day", "All day")));
		}
		meta.appendChild(el("span", "tg-plan-row-kind", k.label));

		var body = el("span", "tg-plan-row-body");
		body.appendChild(el("span", "tg-plan-row-title", it.title));
		if (len > 1) {
			body.appendChild(el("span", "tg-plan-row-sub",
				fmtDate(it.start, { day: "numeric", month: "short" }) + " – " + fmtDate(it.end, { day: "numeric", month: "short" })));
		}
		if (it.notes) {
			body.appendChild(el("span", "tg-plan-row-notes", it.notes));
		}

		row.appendChild(meta);
		row.appendChild(body);
		return row;
	}

	function sideTitle(title, sub) {
		document.getElementById("tg-plan-side-title").textContent = title;
		document.getElementById("tg-plan-side-sub").textContent = sub || "";
	}

	function renderSide() {
		var side = document.getElementById("tg-plan-side-body");
		side.textContent = "";

		if (plan.selected) {
			var date = plan.selected;
			var rel = relativeDay(date);
			var generic = fmtDate(date, { weekday: "short", day: "numeric", month: "short" });
			sideTitle(fmtDate(date, { weekday: "long", day: "numeric", month: "long" }), rel === generic ? fmtDate(date, { year: "numeric" }) : rel);

			var acts = el("div", "tg-plan-side-actions");
			var add = el("button", "tg-btn tg-btn-primary tg-btn-sm", pt("add_here", "Add to this day"));
			add.type = "button";
			add.id = "tg-plan-add-day";
			add.setAttribute("data-date", date);
			var back = el("button", "tg-btn tg-btn-secondary tg-btn-sm", pt("back", "Back to upcoming"));
			back.type = "button";
			back.id = "tg-plan-back";
			acts.appendChild(add);
			acts.appendChild(back);
			side.appendChild(acts);

			var dayItems = sortItems(plan.items.filter(function (it) {
				return it.start <= date && it.end >= date;
			}));
			if (!dayItems.length) {
				side.appendChild(el("p", "tg-plan-empty", pt("day_empty", "Nothing planned on this day.")));
				return;
			}
			var list = el("div", "tg-plan-list");
			dayItems.forEach(function (it) { list.appendChild(agendaRow(it, date)); });
			side.appendChild(list);
			return;
		}

		sideTitle(pt("upcoming", "Upcoming"), pt("upcoming_sub", "The next 30 days"));

		var up = sortItems(plan.upcoming.filter(function (it) { return !plan.hidden[it.kind]; }));
		if (!up.length) {
			side.appendChild(el("p", "tg-plan-empty", pt("nothing", "Nothing planned.")));
			return;
		}

		// Group by the day the item is "next" relevant: ongoing periods sit
		// under today.
		var groups = {};
		var order = [];
		up.forEach(function (it) {
			var key = it.start < plan.today ? plan.today : it.start;
			if (!groups[key]) { groups[key] = []; order.push(key); }
			groups[key].push(it);
		});
		order.sort();

		order.forEach(function (key) {
			var g = el("div", "tg-plan-group");
			g.appendChild(el("div", "tg-plan-group-label" + (key === plan.today ? " is-today" : ""), relativeDay(key)));
			var list = el("div", "tg-plan-list");
			groups[key].forEach(function (it) { list.appendChild(agendaRow(it, key)); });
			g.appendChild(list);
			side.appendChild(g);
		});
	}

	/* ---------- Floating agenda panel ----------
	 * A window of its own on wide screens: drag it by the bar, collapse it
	 * to the bar, or hide it (the "Agenda" button brings it back). Where it
	 * sits and how it looks is remembered per browser. On narrow screens
	 * it is simply a block under the calendar.
	 */

	var LS_PLAN_AGENDA = "frtlp_tlog_plan_float_v1";
	var agendaState = { x: null, y: null, min: false, hidden: false };

	function agendaFloats() {
		return !window.matchMedia || window.matchMedia("(min-width: 783px)").matches;
	}

	function saveAgenda() {
		try { localStorage.setItem(LS_PLAN_AGENDA, JSON.stringify(agendaState)); } catch (e) {}
	}

	function clampAgenda() {
		var box = document.getElementById("tg-plan-side");
		if (!box || !agendaFloats() || agendaState.x === null) {
			if (box) { box.style.left = ""; box.style.top = ""; }
			return;
		}
		var w = box.offsetWidth, h = box.offsetHeight;
		var maxX = Math.max(8, window.innerWidth - w - 8);
		var maxY = Math.max(40, window.innerHeight - Math.min(h, 120) - 8);
		agendaState.x = Math.min(maxX, Math.max(8, agendaState.x));
		agendaState.y = Math.min(maxY, Math.max(40, agendaState.y));
		box.style.left = agendaState.x + "px";
		box.style.top = agendaState.y + "px";
		box.style.right = "auto";
		box.style.bottom = "auto";
	}

	function applyAgenda() {
		var box = document.getElementById("tg-plan-side");
		box.classList.toggle("is-min", !!agendaState.min);
		box.classList.toggle("is-hidden", !!agendaState.hidden);
		var minBtn = document.getElementById("tg-plan-side-min");
		minBtn.setAttribute("aria-expanded", agendaState.min ? "false" : "true");
		var tog = document.getElementById("tg-plan-toggle");
		tog.setAttribute("aria-pressed", agendaState.hidden ? "false" : "true");
		tog.classList.toggle("is-on", !agendaState.hidden);
		clampAgenda();
	}

	function showAgenda() {
		agendaState.hidden = false;
		agendaState.min = false;
		applyAgenda();
		saveAgenda();
	}

	function initAgenda() {
		try {
			var saved = JSON.parse(localStorage.getItem(LS_PLAN_AGENDA) || "null");
			if (saved && typeof saved === "object") { $.extend(agendaState, saved); }
		} catch (e) {}

		var box = document.getElementById("tg-plan-side");
		var bar = document.getElementById("tg-plan-side-bar");
		var agendaDrag = null;

		bar.addEventListener("pointerdown", function (e) {
			if (!agendaFloats() || e.button !== 0 || e.target.closest(".tg-plan-side-btn")) { return; }
			var r = box.getBoundingClientRect();
			agendaDrag = { dx: e.clientX - r.left, dy: e.clientY - r.top };
			box.classList.add("is-dragging");
			bar.setPointerCapture(e.pointerId);
			e.preventDefault();
		});
		bar.addEventListener("pointermove", function (e) {
			if (!agendaDrag) { return; }
			agendaState.x = e.clientX - agendaDrag.dx;
			agendaState.y = e.clientY - agendaDrag.dy;
			clampAgenda();
		});
		function endDrag() {
			if (!agendaDrag) { return; }
			agendaDrag = null;
			box.classList.remove("is-dragging");
			saveAgenda();
		}
		bar.addEventListener("pointerup", endDrag);
		bar.addEventListener("pointercancel", endDrag);

		// Double-click the bar to put it back in its corner.
		bar.addEventListener("dblclick", function (e) {
			if (e.target.closest(".tg-plan-side-btn")) { return; }
			agendaState.x = null;
			agendaState.y = null;
			box.style.left = box.style.top = box.style.right = box.style.bottom = "";
			saveAgenda();
		});

		document.getElementById("tg-plan-side-min").addEventListener("click", function () {
			agendaState.min = !agendaState.min;
			applyAgenda();
			saveAgenda();
		});
		document.getElementById("tg-plan-side-close").addEventListener("click", function () {
			agendaState.hidden = true;
			applyAgenda();
			saveAgenda();
			document.getElementById("tg-plan-toggle").focus();
		});
		document.getElementById("tg-plan-toggle").addEventListener("click", function () {
			agendaState.hidden = !agendaState.hidden;
			if (!agendaState.hidden) { agendaState.min = false; }
			applyAgenda();
			saveAgenda();
		});

		window.addEventListener("resize", clampAgenda);
		applyAgenda();
	}

	/* ---------- Data ---------- */

	function loadPlan(month) {
		var win = windowFor(month);
		var $grid = $("#tg-plan-grid").addClass("is-loading");

		return ajax("frtlp_tlog_plan_list", { from: win.from, to: win.to })
			.done(function (res) {
				if (!res || !res.success) {
					notify(errorFrom(res));
					return;
				}
				plan.month = month;
				plan.from = win.from;
				plan.to = win.to;
				plan.items = res.data.items || [];
				plan.upcoming = res.data.upcoming || [];
				if (plan.selected && (plan.selected < plan.from || plan.selected > plan.to)) {
					plan.selected = "";
				}
				renderPlan();
				try {
					window.history.replaceState(null, "", plan.baseUrl + "&month=" + month);
				} catch (e) {}
			})
			.fail(function (xhr) {
				notify(errorFrom(null, xhr));
			})
			.always(function () {
				$grid.removeClass("is-loading");
			});
	}

	function findItem(id) {
		id = parseInt(id, 10);
		var all = plan.items.concat(plan.upcoming);
		for (var i = 0; i < all.length; i++) {
			if (all[i].id === id) { return all[i]; }
		}
		return null;
	}

	/* ---------- Modal ---------- */

	function planError(msg) {
		var $e = $("#tg-plan-error");
		if (msg) {
			$e.text(msg).removeClass("awd-ttt-hidden");
		} else {
			$e.text("").addClass("awd-ttt-hidden");
		}
	}

	function setAllDay(on) {
		$("#tg-plan-allday").prop("checked", on);
		$("#tg-plan-times").toggleClass("awd-ttt-hidden", on);
	}

	function openPlanModal(it, start, end, kind) {
		var editing = !!(it && it.id);
		var $inner = $("#tg-plan-modal .awd-ttt-modal-inner");

		// Always open centred; the header can still be dragged.
		$inner.removeClass("awd-ttt-modal-manual").css({ left: "", top: "", right: "", bottom: "" });

		$("#tg-plan-title").text(editing ? pt("edit_item", "Edit planning item") : pt("new_item", "New planning item"));
		$("#tg-plan-id").val(editing ? it.id : 0);
		$("#tg-plan-name").val(editing ? it.title : "");
		$("#tg-plan-notes").val(editing ? it.notes : "");
		$("#tg-plan-start").val(editing ? it.start : start);
		$("#tg-plan-end").val(editing ? it.end : (end || start));
		$("#tg-plan-t1").val(editing ? it.startTime : "");
		$("#tg-plan-t2").val(editing ? it.endTime : "");
		setAllDay(!(editing && it.startTime));
		$('input[name="tg-plan-kind"][value="' + (editing && hasKind(it.kind) ? it.kind : defaultKind(kind)) + '"]').prop("checked", true);
		$("#tg-plan-delete").toggleClass("awd-ttt-hidden", !editing);
		planError("");

		$("#tg-plan-backdrop, #tg-plan-modal").removeClass("awd-ttt-hidden");
		makeDraggable($inner.first(), $("#tg-plan-modal .awd-ttt-modal-header").first(), "frtlp_tlog_plan_pos_v1");
		setTimeout(function () { $("#tg-plan-name").trigger("focus"); }, 30);
	}

	function closePlanModal() {
		$("#tg-plan-backdrop, #tg-plan-modal").addClass("awd-ttt-hidden");
	}

	function savePlan() {
		var title = $.trim($("#tg-plan-name").val());
		var start = $("#tg-plan-start").val();
		var end = $("#tg-plan-end").val() || start;
		var allDay = $("#tg-plan-allday").is(":checked");

		if (!title) {
			planError(pt("need_title", "Please enter a title."));
			$("#tg-plan-name").trigger("focus");
			return;
		}
		if (!start || end < start) {
			planError(pt("bad_range", "The end date is before the start date."));
			return;
		}

		var $btn = $("#tg-plan-save").prop("disabled", true);
		planError("");

		ajax("frtlp_tlog_plan_save", {
			id: $("#tg-plan-id").val(),
			title: title,
			notes: $("#tg-plan-notes").val(),
			kind: $('input[name="tg-plan-kind"]:checked').val() || defaultKind(),
			start: start,
			end: end,
			start_time: allDay ? "" : $("#tg-plan-t1").val(),
			end_time: allDay ? "" : $("#tg-plan-t2").val()
		})
			.done(function (res) {
				if (!res || !res.success) {
					planError(errorFrom(res));
					return;
				}
				closePlanModal();
				// Jump to the month of the item when it was planned elsewhere.
				var month = start.slice(0, 7);
				if (start > plan.to || end < plan.from) {
					loadPlan(month);
				} else {
					loadPlan(plan.month);
				}
			})
			.fail(function (xhr) {
				planError(errorFrom(null, xhr));
			})
			.always(function () {
				$btn.prop("disabled", false);
			});
	}

	function deletePlan() {
		var id = $("#tg-plan-id").val();
		if (!id || id === "0" || !window.confirm(pt("confirm_del", "Delete this planning item?"))) {
			return;
		}
		ajax("frtlp_tlog_plan_delete", { id: id })
			.done(function (res) {
				if (!res || !res.success) {
					planError(errorFrom(res));
					return;
				}
				closePlanModal();
				loadPlan(plan.month);
			})
			.fail(function (xhr) {
				planError(errorFrom(null, xhr));
			});
	}

	/* ---------- Drag to select a period ---------- */

	var drag = null;

	function markRange(a, b) {
		var lo = a < b ? a : b;
		var hi = a < b ? b : a;
		$("#tg-plan-grid .tg-plan-day").each(function () {
			var d = this.getAttribute("data-date");
			this.classList.toggle("is-range", d >= lo && d <= hi);
		});
	}

	function clearRange() {
		$("#tg-plan-grid .tg-plan-day.is-range").removeClass("is-range");
	}

	function dayAt(x, y) {
		var n = document.elementFromPoint(x, y);
		var cell = n && n.closest ? n.closest(".tg-plan-day") : null;
		return cell ? cell.getAttribute("data-date") : "";
	}

	/* ---------- Init ---------- */

	function initPlanning() {
		var dataEl = document.getElementById("tg-plan-data");
		if (!dataEl) {
			return;
		}

		try {
			plan = JSON.parse(dataEl.textContent);
		} catch (e) {
			return;
		}

		plan.selected = "";
		plan.hidden = {};
		try {
			plan.hidden = JSON.parse(localStorage.getItem(LS_PLAN_HIDDEN) || "{}") || {};
		} catch (e2) {}

		renderPlan();
		initAgenda();

		$("#tg-plan-prev").on("click", function () { loadPlan(shiftMonth(plan.month, -1)); });
		$("#tg-plan-next").on("click", function () { loadPlan(shiftMonth(plan.month, 1)); });
		$("#tg-plan-today").on("click", function () {
			plan.selected = plan.today;
			if (agendaState.hidden || agendaState.min) { showAgenda(); }
			var m = plan.today.slice(0, 7);
			if (m === plan.month) { renderPlan(); } else { loadPlan(m); }
		});
		$("#tg-plan-new").on("click", function () {
			var d = plan.selected || (plan.today.slice(0, 7) === plan.month ? plan.today : plan.month + "-01");
			openPlanModal(null, d, d);
		});

		// Legend chips filter types on and off; remembered per browser.
		$("#tg-plan-legend").on("click", ".tg-plan-chip", function () {
			var k = this.getAttribute("data-kind");
			if (plan.hidden[k]) { delete plan.hidden[k]; } else { plan.hidden[k] = 1; }
			try { localStorage.setItem(LS_PLAN_HIDDEN, JSON.stringify(plan.hidden)); } catch (e) {}
			renderPlan();
		});

		var $grid = $("#tg-plan-grid");

		// Existing item: edit.
		$grid.on("click", ".tg-plan-ev", function (e) {
			e.stopPropagation();
			var it = findItem(this.getAttribute("data-id"));
			if (it) { openPlanModal(it); }
		});

		// Day number or "+N more": show that day in the side panel.
		$grid.on("click", ".tg-plan-num, .tg-plan-more", function (e) {
			e.stopPropagation();
			plan.selected = this.getAttribute("data-date");
			renderPlan();
			if (agendaState.hidden || agendaState.min) { showAgenda(); }
		});

		// Empty part of a day: press, optionally drag across days, release.
		$grid.on("pointerdown", ".tg-plan-day", function (e) {
			if (e.button !== 0 || $(e.target).closest(".tg-plan-num, .tg-plan-ev, .tg-plan-more").length) {
				return;
			}
			var date = this.getAttribute("data-date");
			drag = { start: date, end: date, touch: e.pointerType === "touch" };
			markRange(date, date);
			if (!drag.touch) { e.preventDefault(); }
		});

		$(document).on("pointermove.tgplan", function (e) {
			if (!drag || drag.touch) { return; }
			var d = dayAt(e.clientX, e.clientY);
			if (d && d !== drag.end) {
				drag.end = d;
				markRange(drag.start, d);
			}
		});

		$(document).on("pointerup.tgplan pointercancel.tgplan", function (e) {
			if (!drag) { return; }
			var a = drag.start < drag.end ? drag.start : drag.end;
			var b = drag.start < drag.end ? drag.end : drag.start;
			var cancelled = e.type === "pointercancel";
			drag = null;
			clearRange();
			if (cancelled) { return; }
			openPlanModal(null, a, b, a !== b ? "off" : "");
		});

		// Side panel.
		$("#tg-plan-side").on("click", ".tg-plan-row", function () {
			var it = findItem(this.getAttribute("data-id"));
			if (it) { openPlanModal(it); }
		}).on("click", "#tg-plan-add-day", function () {
			var d = this.getAttribute("data-date");
			openPlanModal(null, d, d);
		}).on("click", "#tg-plan-back", function () {
			plan.selected = "";
			renderPlan();
		});

		// Modal.
		$("#tg-plan-allday").on("change", function () {
			setAllDay(this.checked);
			if (!this.checked) { $("#tg-plan-t1").trigger("focus"); }
		});
		$("#tg-plan-start").on("change", function () {
			var s = this.value;
			var $end = $("#tg-plan-end");
			if (s && (!$end.val() || $end.val() < s)) { $end.val(s); }
		});
		$("#tg-plan-form").on("submit", function (e) {
			e.preventDefault();
			savePlan();
		});
		$("#tg-plan-save").on("click", savePlan);
		$("#tg-plan-delete").on("click", deletePlan);
		$("#tg-plan-close, #tg-plan-cancel, #tg-plan-backdrop").on("click", closePlanModal);
		$(document).on("keydown.tgplan", function (e) {
			if (e.key === "Escape" && !$("#tg-plan-modal").hasClass("awd-ttt-hidden")) {
				closePlanModal();
			}
		});
	}

	/* ---------------------------------------------------------
	 * Settings > Calendar: types editor
	 * ------------------------------------------------------- */

	function initKindsEditor() {
		var $list = $("#tg-kinds");
		if (!$list.length) {
			return;
		}

		var name = $list.data("name");
		var presets = String($list.data("presets") || "").split(",");
		var dirty = false;
		var lastRow = null;

		function rows() {
			return $list.children(".tg-kind-row");
		}

		// Field names follow the row order, so the saved order is what you see.
		function renumber() {
			rows().each(function (i) {
				$(this).find("[data-field], input[name]").each(function () {
					var field = this.getAttribute("data-field") || (this.name.match(/\[(key|label|color)\]$/) || [])[1];
					if (field) {
						this.setAttribute("data-field", field);
						this.name = name + "[" + i + "][" + field + "]";
					}
				});
			});
			$("#tg-kind-add").prop("disabled", rows().length >= 12);
		}

		function markDirty() {
			dirty = true;
			$("#tg-kinds-hint").text(t("kind_unsaved", "Unsaved changes"));
		}

		function syncPreview($row) {
			var color = $row.find('input[type="color"]').val();
			var label = $.trim($row.find(".tg-kind-label").val());
			$row.find(".tg-kind-swatch, .tg-kind-preview").each(function () {
				this.style.setProperty("--kc", color);
			});
			$row.find(".tg-kind-preview > span").text(label || "…");
		}

		function nextColor() {
			var used = rows().map(function () {
				return String($(this).find('input[type="color"]').val()).toLowerCase();
			}).get();
			for (var i = 0; i < presets.length; i++) {
				if (used.indexOf(presets[i].toLowerCase()) === -1) {
					return presets[i];
				}
			}
			return presets[0] || "#2563eb";
		}

		$list.on("input change", "input", function () {
			var $row = $(this).closest(".tg-kind-row");
			lastRow = $row;
			syncPreview($row);
			markDirty();
		});

		$list.on("focusin", ".tg-kind-row", function () {
			lastRow = $(this);
			rows().removeClass("is-current");
			lastRow.addClass("is-current");
		});

		$("#tg-kind-add").on("click", function () {
			if (rows().length >= 12) {
				notify(t("kind_max", "You can have up to 12 types."));
				return;
			}
			var tpl = document.getElementById("tg-kind-template");
			var $row = $(tpl.content.firstElementChild.cloneNode(true));
			$row.find('input[type="color"]').val(nextColor());
			$list.append($row);
			renumber();
			syncPreview($row);
			markDirty();
			$row.find(".tg-kind-label").trigger("focus");
		});

		// Quick colours apply to the row you last worked in.
		$(".tg-kind-presets").on("click", ".tg-kind-preset", function () {
			var $row = lastRow && lastRow.closest("body").length ? lastRow : rows().last();
			$row.find('input[type="color"]').val(this.getAttribute("data-color"));
			syncPreview($row);
			markDirty();
		});

		$list.on("click", ".tg-kind-remove", function () {
			var $row = $(this).closest(".tg-kind-row");
			if (rows().length <= 1) {
				notify(t("kind_last", "Keep at least one type."));
				return;
			}
			var used = parseInt($row.attr("data-usage"), 10) || 0;
			if (used > 0) {
				var $first = rows().not($row).first();
				var msg = t("kind_remove_used", '%1$d planning item(s) use "%2$s". When you save, they move to "%3$s". Remove this type?')
					.replace("%1$d", used)
					.replace("%2$s", $.trim($row.find(".tg-kind-label").val()))
					.replace("%3$s", $.trim($first.find(".tg-kind-label").val()));
				if (!window.confirm(msg)) {
					return;
				}
			}
			$row.remove();
			lastRow = null;
			renumber();
			markDirty();
		});

		$("#tg-kinds-form").on("submit", function () {
			dirty = false;
		});

		$(window).on("beforeunload", function () {
			if (dirty) {
				return t("kind_unsaved", "Unsaved changes");
			}
		});

		renumber();
	}

	$(function () {
		TG = window.FRTLP_TLOG || TG;
		i18n = TG.i18n || {};

		manualDefaultDate = $("#tg-manual-date").val() || "";

		applyFloatPos();
		makeDraggable($float(), $("#awd-ttt-float-handle"), LS_POS);

		try { applyLocalState(localStorage.getItem(LS_STATE)); } catch (e) {}

		refreshState();
		initProjectsPage();
		initStatCards();
		initPlanning();
		initKindsEditor();
	});

	/**
	 * Count the numeric stat cards up from zero, like the other Guard
	 * plugins. The server already printed the final value, so without JS
	 * (or with reduced motion) nothing changes.
	 */
	function initStatCards() {
		var grid = document.getElementById("tg-cards");
		if (!grid || !window.requestAnimationFrame) {
			return;
		}
		if (window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches) {
			return;
		}

		[].forEach.call(grid.querySelectorAll("[data-count]"), function (el, i) {
			var to = parseInt(el.getAttribute("data-count"), 10) || 0;
			if (to <= 0) {
				return;
			}
			el.textContent = "0";
			setTimeout(function () {
				var dur = 900;
				var start = performance.now();
				function step(now) {
					var p = Math.min(1, (now - start) / dur);
					var e = 1 - Math.pow(1 - p, 3);
					el.textContent = String(Math.round(to * e));
					if (p < 1) {
						requestAnimationFrame(step);
					}
				}
				requestAnimationFrame(step);
			}, 270 + i * 90);
		});
	}
})(jQuery);
