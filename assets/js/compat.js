/**
 * VibeWP compat JS — отчёт о совместимости (онбординг), vanilla, без зависимостей.
 *
 * Первичный отчёт рендерит сервер (views/compat-page.php); этот скрипт перерисовывает
 * регион #vibewp-compat-report после кнопки «Перепроверить» (AJAX vibecodewp_env_refresh).
 * ajaxUrl/nonce/i18n берём из объекта VIBECODEWP_COMPAT (а не из придуманных переменных),
 * иначе check_ajax_referer вернёт 400. Разметка зеркалит PHP-вьюху, метки — словарь i18n.
 */
(function () {
	'use strict';

	if (typeof window.VIBECODEWP_COMPAT === 'undefined') return;

	const CFG = window.VIBECODEWP_COMPAT;

	// Перевод ключа с подстановкой %s/%d (фоллбек — сам ключ), как в admin.js.
	const I18N = CFG.i18n || {};
	function t(key) {
		const args = Array.prototype.slice.call(arguments, 1);
		let s = (I18N[key] != null) ? String(I18N[key]) : String(key);
		if (args.length) {
			let i = 0;
			s = s.replace(/%[sd]/g, function () { return i < args.length ? String(args[i++]) : ''; });
		}
		return s;
	}

	// Метки технических режимов; литералы вроде WP_Filesystem/php -l не переводятся.
	const MODE_LABELS = {
		on: '', direct: 'compat.modeDirect', wp_filesystem: 'WP_Filesystem',
		read_only: 'compat.modeReadOnly', cli: 'php -l', tokens: 'token_get_all',
		subprocess: 'subprocess', off: 'compat.modeOff',
	};
	const STATE_LABELS = { ok: 'compat.stateOk', warn: 'compat.stateWarn', bad: 'compat.stateBad' };
	const TIER_LABELS = { full: 'compat.tierFull', limited: 'compat.tierLimited', read_only: 'compat.tierReadOnly' };
	const TIER_HINTS = {
		full: 'compat.tierHintFull',
		limited: 'compat.tierHintLimited',
		read_only: 'compat.tierHintReadOnly',
	};
	// Режимы, означающие полную доступность (остальные доступные = деградация/fallback).
	const FULL_MODES = ['on', 'direct', 'cli', 'subprocess'];

	function esc(v) {
		return String(v == null ? '' : v)
			.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	}

	function tierLabel(tier) {
		return t(TIER_LABELS[tier] || TIER_LABELS.limited);
	}

	function toolState(info) {
		if (!info || !info.available) return 'bad';
		return FULL_MODES.indexOf(String(info.mode || 'on')) >= 0 ? 'ok' : 'warn';
	}

	function fmtChecked(ts) {
		ts = parseInt(ts, 10);
		if (!ts) return t('compat.neverChecked');
		const d = new Date(ts * 1000);
		if (isNaN(d.getTime())) return t('compat.neverChecked');
		return t('compat.lastCheck', d.toLocaleString());
	}

	// Отчёт «Окружение» из probe не знает про живую подписку; при блокировке Pro
	// правим строку wp_exec, чтобы она не противоречила карте инструментов и баннеру.
	function patchLockedRows(p) {
		if (!p.pro_tools_locked || !Array.isArray(p.report)) return;
		p.report.forEach(function (r) {
			if (r && typeof r.label === 'string' && r.label.indexOf('wp_exec') >= 0) {
				r.value = t('compat.execLockedValue');
				r.state = 'warn';
			}
		});
	}

	// WAF/ModSecurity хостинга режет POST admin-ajax: до PHP запрос не доходит,
	// вместо JSON приходит HTML со статусом 403/406 (зеркалирует admin.js).
	function isWafResponse(status, text) {
		if (403 === status || 406 === status) return true;
		const head = String(text || '').slice(0, 600).toLowerCase();
		return head.indexOf('modsecurity') >= 0 || head.indexOf('mod_security') >= 0;
	}

	function renderReport(p) {
		p = p || {};
		patchLockedRows(p);
		const tier = String(p.tier || 'limited');
		let h = '';

		h += '<div class="vw-compat-tier vw-compat-tier--' + esc(tier) + '">'
			+ '<span class="vw-compat-tier-label">' + esc(t('compat.tierLevel', tierLabel(tier))) + '</span>'
			+ '<span class="vw-compat-tier-hint">' + esc(t(TIER_HINTS[tier] || TIER_HINTS.limited)) + '</span>'
			+ '</div>';

		// Жёлтая деградация: exec отключён хостингом — graceful degradation на Virtual Preview.
		if ('full' !== String(p.sandbox_mode || '')) {
			h += '<div class="vw-compat-notice" role="status"><strong>' + esc(t('sandbox.unavailableTitle')) + '</strong> '
				+ esc(t('sandbox.unavailableHint')) + '</div>';
		}

		if (p.pro_tools_locked) {
			h += '<div class="vw-compat-notice"><strong>' + esc(t('compat.proNoticeStrong')) + '</strong> '
				+ esc(t('compat.proNoticeRest')) + ' '
				+ '<a href="' + esc(CFG.settingsUrl) + '&tab=subscription">' + esc(t('compat.manageSubscription')) + '</a></div>';
		}

		h += '<p class="vw-compat-checked">' + esc(fmtChecked(p.checked_at)) + '</p>';

		// Состояние системы: 4 ключевые проверки Capability Probe с подсказками.
		// Эти же строки входят в p.report — из таблицы «Окружение сервера» ниже
		// их исключаем по меткам, чтобы не дублировать (синхронно с PHP-вьюхой).
		const health = Array.isArray(p.health) ? p.health : [];
		const healthLabels = {};
		health.forEach(function (r) { if (r && r.label) healthLabels[r.label] = true; });

		h += '<div class="vw-faq-section"><h3 class="vw-faq-title">' + esc(t('compat.sectionHealth')) + '</h3>';
		if (!health.length) {
			h += '<p class="vw-compat-empty">' + esc(t('compat.noData')) + '</p>';
		} else {
			h += '<table class="vw-compat-table"><tbody>';
			health.forEach(function (r) {
				const st = String((r && r.state) || 'ok');
				h += '<tr class="vw-compat-row vw-compat-row--' + esc(st) + '">'
					+ '<td class="vw-compat-dot"><i></i></td>'
					+ '<th>' + esc(r && r.label) + '</th>'
					+ '<td>' + esc(r && r.value)
					+ (r && r.hint ? '<span class="vw-compat-hint">' + esc(r.hint) + '</span>' : '')
					+ '</td></tr>';
			});
			h += '</tbody></table>';
		}
		h += '</div>';

		// Окружение сервера (без 4 health-строк — они показаны выше).
		h += '<div class="vw-faq-section"><h3 class="vw-faq-title">' + esc(t('compat.sectionEnv')) + '</h3>';
		const rows = (Array.isArray(p.report) ? p.report : []).filter(function (r) {
			return !(r && r.label && healthLabels[r.label]);
		});
		if (!rows.length) {
			h += '<p class="vw-compat-empty">' + esc(t('compat.noData')) + '</p>';
		} else {
			h += '<table class="vw-compat-table"><tbody>';
			rows.forEach(function (r) {
				const st = String((r && r.state) || 'ok');
				h += '<tr class="vw-compat-row vw-compat-row--' + esc(st) + '">'
					+ '<td class="vw-compat-dot"><i></i></td>'
					+ '<th>' + esc(r && r.label) + '</th>'
					+ '<td>' + esc(r && r.value) + '</td></tr>';
			});
			h += '</tbody></table>';
		}
		h += '</div>';

		// Доступность инструментов.
		h += '<div class="vw-faq-section"><h3 class="vw-faq-title">' + esc(t('compat.sectionTools')) + '</h3>';
		const tools = (p.tools && typeof p.tools === 'object') ? p.tools : {};
		const names = Object.keys(tools);
		if (!names.length) {
			h += '<p class="vw-compat-empty">' + esc(t('compat.noData')) + '</p>';
		} else {
			h += '<ul class="vw-compat-tools">';
			names.forEach(function (name) {
				const info = tools[name] || {};
				const st = toolState(info);
				const mode = String(info.mode || 'on');
				const modeLabel = Object.prototype.hasOwnProperty.call(MODE_LABELS, mode) ? (MODE_LABELS[mode] ? esc(t(MODE_LABELS[mode])) : MODE_LABELS[mode]) : esc(mode);
				h += '<li class="vw-compat-tool vw-compat-tool--' + esc(st) + '">'
					+ '<div class="vw-compat-tool-head">'
					+ '<span class="vw-compat-tool-name">' + esc(name) + '</span>'
					+ '<span class="vw-compat-tool-badge">' + esc(t(STATE_LABELS[st])) + '</span>'
					+ (modeLabel ? '<span class="vw-compat-tool-mode">' + modeLabel + '</span>' : '')
					+ '</div>'
					+ (info.reason ? '<div class="vw-compat-tool-reason">' + esc(info.reason) + '</div>' : '')
					+ (info.fallback ? '<div class="vw-compat-tool-fallback">↳ ' + esc(info.fallback) + '</div>' : '')
					+ '</li>';
			});
			h += '</ul>';
		}
		h += '</div>';

		// Рекомендации.
		h += '<div class="vw-faq-section"><h3 class="vw-faq-title">' + esc(t('compat.sectionRecs')) + '</h3>';
		const recs = Array.isArray(p.recommendations) ? p.recommendations : [];
		if (!recs.length) {
			h += '<p class="vw-compat-empty">' + esc(t('compat.noLimits')) + '</p>';
		} else {
			h += '<ul class="vw-compat-recs">';
			recs.forEach(function (r) { h += '<li>' + esc(r) + '</li>'; });
			h += '</ul>';
		}
		h += '</div>';

		return h;
	}

	const reportEl = document.getElementById('vibewp-compat-report');
	const btn = document.getElementById('vibewp-compat-refresh');
	const statusEl = document.getElementById('vibewp-compat-status');

	function setStatus(msg, isError) {
		if (!statusEl) return;
		statusEl.textContent = msg || '';
		statusEl.style.color = isError ? '#d63638' : '';
	}

	function doRefresh() {
		if (!btn) return;
		btn.disabled = true;
		setStatus(t('compat.checking'));
		const body = new URLSearchParams();
		body.append('action', 'vibecodewp_env_refresh');
		body.append('nonce', CFG.nonce);
		fetch(CFG.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(async function (r) {
				const text = await r.text();
				let j = null;
				try { j = JSON.parse(text); } catch (e) { j = null; }
				if (!j || typeof j !== 'object') {
					if ('0' === (text || '').trim()) {
						throw new Error(t('compat.pluginNotLoaded'));
					}
					if (isWafResponse(r.status, text)) {
						throw new Error(t('svc.wafBlocked'));
					}
					throw new Error(t('compat.parseError', r.status));
				}
				return j;
			})
			.then(function (j) {
				if (!j || !j.success || !j.data) {
					throw new Error((j && j.data && j.data.message) ? j.data.message : t('compat.refreshFailed'));
				}
				if (reportEl) reportEl.innerHTML = renderReport(j.data);
				setStatus(t('compat.done'));
				setTimeout(function () { setStatus(''); }, 3000);
			})
			.catch(function (err) {
				setStatus(err && err.message ? err.message : t('compat.error'), true);
			})
			.then(function () { btn.disabled = false; });
	}

	if (btn) btn.addEventListener('click', doRefresh);
})();
