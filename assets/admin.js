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

	$(function () {
		TG = window.FRTLP_TLOG || TG;
		i18n = TG.i18n || {};

		manualDefaultDate = $("#tg-manual-date").val() || "";

		applyFloatPos();
		makeDraggable($float(), $("#awd-ttt-float-handle"), LS_POS);

		try { applyLocalState(localStorage.getItem(LS_STATE)); } catch (e) {}

		refreshState();
		initProjectsPage();
	});
})(jQuery);
