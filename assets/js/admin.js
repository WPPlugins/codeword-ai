/**
 * VibeWP admin JS — vanilla, без зависимостей.
 * Все подписи — через t() (словарь приходит в VIBEWP.i18n). Видимость ленты
 * зависит от уровня детализации VIBEWP.infoLevel (user/pro/dev).
 */
(function () {
	'use strict';

	if (typeof window.VIBECODEWP === 'undefined') return;

	const API = window.VIBECODEWP; // { ajaxUrl, nonce, model, configured, i18n, lang, dir, infoLevel, theme }

	// --- i18n ---
	const I18N = API.i18n || {};
	// Уровень детализации ленты: user | pro | dev.
	const LEVEL = (['user', 'pro', 'dev'].indexOf(API.infoLevel) >= 0) ? API.infoLevel : 'pro';

	// Перевод ключа с подстановкой %s/%d (фоллбек — сам ключ).
	function t(key) {
		const args = Array.prototype.slice.call(arguments, 1);
		let s = (I18N[key] != null) ? String(I18N[key]) : String(key);
		if (args.length) {
			let i = 0;
			s = s.replace(/%[sd]/g, function () { return i < args.length ? String(args[i++]) : ''; });
		}
		return s;
	}

	// --- Состояние ---
	const state = {
		active: [],
		archived: [],
		currentChatId: 0,
		currentFavorite: false,  // избран ли открытый чат (звёздка в шапке)
		currentArchived: false,  // открыт архивный чат (влияет на кнопки шапки)
		filter: 'all',           // фильтр списка чатов: all | favorites
		sending: false,
		cursor: 0, // id последнего полученного сообщения (для tick-цикла)
		stopping: false,       // запрошен безопасный стоп
		stopFinalizing: false, // идёт завершение стопа (защита от повторного вызова)
		queue: [],             // очередь сообщений [{id,text}]
		runId: '',             // UUID одного пользовательского промпта (для счётчика запросов в сутки)
		runBaseBackupId: 0,    // граница бэкапов текущего запуска (для точечного отката)
		maxBackupId: 0,        // максимальный id бэкапа чата (для скрытия «Вернуть без изменений)
		plan: null,            // текущий план чата (п.23)
		planMode: false,       // переключатель «План» в композере
		planAuto: false,       // переключатель «Автовыполнение» (непрерывный прогон этапов)
		live: { msgs: [], el: null }, // Pro: живой сегмент шагов этапа — сворачивается на границе
		sandboxEnabled: false, // флаг песочницы/предпросмотра текущего чата (per-chat)
		previewPageId: 0,      // Lite: id скрытой тест-страницы чата (0 = ещё не создана)
	};

	// --- Типы задач (агенты) ---
	const taskTypes = API.taskTypes || {};
	let currentTaskType = 'auto';

	// Аватар пользователя: favicon сайта или дефолтный.
	const defaultUserAvatar = (API.pluginUrl || API.ajaxUrl.replace(/wp-admin\/admin-ajax\.php$/, '') + 'wp-content/plugins/vibecodewp/') + 'assets/images/avatar-user.png';
	const userAvatarUrl = API.siteIcon || defaultUserAvatar;

	function getAgentImgUrl(type) {
		const base = API.pluginUrl || API.ajaxUrl.replace(/wp-admin\/admin-ajax\.php$/, '') + 'wp-content/plugins/vibecodewp/';
		return base + 'assets/images/' + (taskTypes[type]?.icon || 'Auto.png');
	}

	// Создать элемент аватара для сообщения.
	function makeAvatar(url, extraClass) {
		const img = document.createElement('img');
		img.className = 'vw-msg-avatar' + (extraClass ? ' ' + extraClass : '');
		img.src = url;
		img.alt = '';
		img.width = 28;
		img.height = 28;
		return img;
	}

	function updateAgentUI(type) {
		currentTaskType = type;
		const info = taskTypes[type] || taskTypes['auto'];
		const imgUrl = getAgentImgUrl(type);

		// AT-7:Recommendation показывается только при Auto — при явном выборе гасим виджет.
		const recWidget = $('#vibewp-agent-recommend');
		if (recWidget) { recWidget.hidden = true; recWidget.innerHTML = ''; }

		// Composer button
		const btn = $('#vibewp-agent-select-btn');
		if (btn) {
			const img = btn.querySelector('.vw-agent-icon-img');
			const nameEl = btn.querySelector('.vw-agent-name-text');
			if (img) { img.src = imgUrl; img.alt = info.name; }
			if (nameEl) nameEl.textContent = 'Agent ' + info.name;
			btn.className = 'vw-composer-agent-btn vw-agent-active--' + type;
		}

		// Dropdown: подсветить активный. Выборка именно по [data-type]: класс
		// .vw-agent-option разделяют и опции режима работы (fast/auto/deep),
		// иначе их подсветка стиралась при каждой смене агента.
		$$('.vw-agent-option[data-type]').forEach((opt) => {
			opt.classList.toggle('active', opt.dataset.type === type);
		});

		// Right panel card
		const cardImg = $('.vw-context-agent-img');
		const cardName = $('#vw-context-agent-name');
		const cardDesc = $('#vw-context-agent-desc');
		if (cardImg) cardImg.src = imgUrl;
		if (cardName) cardName.textContent = info.name + ' Agent';
		if (cardDesc) cardDesc.textContent = t(info.desc);
	}

	// --- Утилиты ---
	const $ = (sel, root) => (root || document).querySelector(sel);
	const $$ = (sel, root) => Array.from((root || document).querySelectorAll(sel));
	// Безопасная подписка: если элемента нет — тихо пропускаем (не рвём init).
	const $on = (sel, evt, handler) => { const el = $(sel); if (el) el.addEventListener(evt, handler); return el; };

	// Фокус в поле ввода — при открытии плагина/чата можно сразу писать.
	function focusInput() { const i = $('#vibewp-input'); if (i) i.focus(); }

	// Водяной знак номера чата в левом верхнем углу ленты.
	function setChatWatermark(id) {
		const wm = $('#vibewp-chat-watermark');
		if (!wm) return;
		if (!id) { wm.textContent = ''; wm.title = ''; return; }
		wm.textContent = '#' + id;
		wm.title = t('ui.chatNumber', id);
	}

	function escapeHtml(s) {
		return String(s == null ? '' : s)
			.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	}

	// Человеческие подписи инструментов (в стиле Cursor): «Читает файл …» вместо fs_read.
	function humanTool(tool, args) {
		args = args || {};
		const short = (p) => {
			p = String(p || '');
			const parts = p.split('/');
			return parts.length > 2 ? parts.slice(-2).join('/') : p;
		};
		const line1 = (s) => {
			s = String(s || '').split('\n').map((l) => l.trim()).filter(Boolean)[0] || '';
			return s.length > 48 ? s.slice(0, 48) + '…' : s;
		};
		// Путь страницы короче и понятнее полного URL: localhost в подписи только шумит.
		const pageOf = (u) => {
			u = String(u || '');
			if (!u) return '';
			try {
				const parsed = new URL(u, location.href);
				const p = (parsed.pathname || '/') + parsed.search;
				return ('/' === p ? t('tool.homePage') : p) + (parsed.hash || '');
			} catch (e) {
				return u.length > 40 ? u.slice(0, 40) + '…' : u;
			}
		};
		const postRef = (id) => (id ? '#' + String(id) : '');
		switch (tool) {
			case 'fs_read':    return { label: t('tool.fs_read'), target: short(args.path) };
			case 'fs_list':    return { label: t('tool.fs_list'), target: short(args.dir) };
			case 'fs_grep':    return { label: t('tool.fs_grep'), target: (args.regex || args.query || args.pattern) ? '"' + (args.regex || args.query || args.pattern) + '"' : '' };
			case 'site_map':   return { label: t('tool.site_map'), target: (args.scope && 'theme' !== args.scope) ? String(args.scope) : '' };
			case 'theme_dna':  return { label: t('tool.theme_dna'), target: '' };
			case 'fs_write':   return { label: t('tool.fs_write'), target: short(args.path) };
			case 'fs_patch':   return { label: t('tool.fs_patch'), target: short(args.path) };
			case 'fs_delete':  return { label: t('tool.fs_delete'), target: short(args.path) };
			case 'php_lint':   return { label: t('tool.php_lint'), target: short(args.path) };
			case 'wp_context': return { label: t('tool.wp_context'), target: '' };
			case 'wp_exec':    return { label: t('tool.wp_exec'), target: line1(args.code) };
			case 'health_check': return { label: t('tool.health_check'), target: args.path || '/' };
			// «look» — это глаза агента: показываем, на что именно он смотрит.
			case 'look': {
				const sel = String(args.selector || '');
				return { label: t('tool.look'), target: sel ? (sel.length > 44 ? sel.slice(0, 44) + '…' : sel) : pageOf(args.url) };
			}
			case 'post_edit':  return { label: t('tool.post_edit'), target: postRef(args.post_id) };
			case 'page_snapshot': {
				const sel = String(args.selector || '');
				return { label: t('tool.page_snapshot'), target: (args.path ? pageOf(args.path) + ' ' : '') + (sel ? '→ ' + sel : '') };
			}
			// wp_action — мультиплексор: «wp_action» пользователю ни о чём не говорит,
			// поэтому подпись выбирается по конкретной операции.
			case 'wp_action': {
				const op = String(args.op || '');
				const key = 'tool.wp_action_' + op;
				const label = (I18N[key] != null) ? t(key) : t('tool.wp_action');
				let target = postRef(args.post_id);
				if (!target && args.name) target = String(args.name);
				if (!target && args.key) target = String(args.key);
				if (!target && args.slug) target = String(args.slug);
				return { label: label, target: target };
			}
			case 'page_check': {
				const isPost = 'POST' === String(args.method || '').toUpperCase();
				const p = String(args.path || '');
				// «/» — это главная/домашняя страница: формулируем понятнее, чем «открывает страницу /».
				if (!isPost && (p === '' || p === '/')) return { label: t('tool.page_check_home'), target: '' };
				return { label: isPost ? t('tool.page_check_post') : t('tool.page_check_get'), target: p || '/' };
			}
			// Что именно ищется на странице важнее самого факта вызова: селектор или
			// фраза читаются с одного взгляда, целиком их не показываем.
			case 'locate_render': {
				const q = String(args.selector || args.text || '');
				return { label: t('tool.locate_render'), target: q.length > 40 ? q.slice(0, 40) + '…' : q };
			}
			default:           return { label: tool, target: short(args.path || args.dir || '') };
		}
	}

	// Смысл статуса шага важнее, чем «ok / не ok». Отказ системы, лимит и ожидание
	// скриншота — не ошибка агента, и красный крестик на жёлтом фоне об этом врал:
	// пользователь читал «сломалось» там, где плагин просто не пустил (чат 1767).
	//  ok      — ✓ зелёный: действие удалось;
	//  neutral — • серый: информационно (ничего не найдено, ничего не изменилось);
	//  pending — ◌ серый с пульсацией: ждём снимок из браузера;
	//  blocked — ! янтарный: система ограничила (scope, права, лимит, редакция);
	//  warn    — ! янтарный: визуальное ревью требует правок или неоднозначно;
	//  fail    — ✕ красный: настоящая ошибка (запись не прошла, ассерт не сошёлся).
	const TOOL_BLOCKED_CODES = [
		'plan_scope_required', 'plan_scope_error', 'search_scope_required', 'plan_approval_required',
		'visual_baseline_required', 'look_limit', 'capture_failed', 'capture_selector_not_found',
		'capture_target_invalid', 'look_review_failed', 'look_review_invalid', 'look_stale_capture',
		'forbidden', 'kernel_protected', 'plugin_write_forbidden', 'edition_unavailable',
		'post_edit_unavailable', 'sandbox_inactive', 'sandbox_no_db_isolation', 'backup_failed',
		'content_validation_unavailable', 'daily_requests_exceeded', 'credits_exhausted',
		'rate_limited', 'duplicate_call', 'duplicate_no_matches', 'context_budget_exceeded',
	];
	const TOOL_NEUTRAL_CODES = ['no_matches', 'no_change', 'skipped'];
	const STATUS_GLYPH = { ok: '✓', neutral: '•', pending: '◌', blocked: '!', warn: '!', fail: '✕' };

	function toolStatus(tool, result) {
		result = result || {};
		const code = String(result.code || '');
		if ('capture_pending' === code) return 'pending';
		if (result.skipped || TOOL_BLOCKED_CODES.indexOf(code) >= 0) return 'blocked';
		if (result.ok === false) return 'fail';
		if (TOOL_NEUTRAL_CODES.indexOf(code) >= 0) return 'neutral';
		const verdict = ('look' === tool && result.verdict) ? String(result.verdict) : '';
		if (verdict && 'pass' !== verdict) return 'warn';
		return 'ok';
	}

	// Человекочитаемая причина рядом с подписью: «вне области этапа» вместо кода.
	function toolStatusNote(tool, result, status) {
		const code = String((result && result.code) || '');
		if (!code) return '';
		const key = 'tool.code_' + code;
		if (I18N[key] != null) return t(key);
		if ('fail' === status || 'blocked' === status) return code.replace(/_/g, ' ');
		return '';
	}

	// Видимость сообщения на текущем уровне детализации.
	//  - user: только пользовательские сообщения, финальные ответы агента, ошибки
	//          и отказ чёрной зоны. Промежуточные шаги (tool, assistant с tool_calls),
	//          gate-пинки, лимит и антицикл — скрыты.
	//  - pro:  всё, но карточки инструментов компактные (без аргументов) и без diff.
	//          Служебные пинки модели (gate_nudge/stage_nudge/...) скрыты — это
	//          требования к модели, а не сообщения пользователю (регресс: карточка
	//          «КОНТРОЛЬ» в ленте выглядела как ошибка плагина).
	//  - dev:  полный рендер, включая пинки.
	function visibleForLevel(m) {
		if (m.meta && m.meta.completion_candidate) return false;
		if (LEVEL === 'dev') return true;
		const meta = m.meta || {};
		if (meta.gate_nudge || meta.loop_nudge || meta.action_nudge || meta.explore_nudge || meta.drift_nudge || meta.stage_nudge || meta.reasoning_nudge) return false;
		// «Лимит шагов» и остановка антициклом — НЕ промежуточный шаг: это единственное
		// сообщение, которым прогон объявляет, что он встал и ждёт «continue». Раньше они
		// скрывались на всех уровнях кроме dev, и пользователь видел «тихий» конец цикла
		// без всякого объяснения (ручной тест 8095: «не сказал ничего»).
		// Промежуточные шаги (tool-результаты и assistant с tool_calls) на pro
		// показываются компактными карточками — иначе группа «Выполнено N шагов»
		// рендерится пустой: renderMessage возвращает null, а счётчик шагов остаётся.
		// Скрываем их только на user-уровне (лента = лишь реплики пользователю).
		if (LEVEL === 'user') {
			if (m.role === 'tool') return false;
			if (m.role === 'assistant' && meta.tool_calls && meta.tool_calls.length) return false;
		}
		return true;
	}

	// Сообщение — системная подсказка агенту (не видна пользователю).
	function isNudge(m) {
		const meta = m.meta || {};
		return !!(meta.gate_nudge || meta.loop_nudge || meta.action_nudge || meta.explore_nudge || meta.drift_nudge || meta.stage_nudge || meta.reasoning_nudge);
	}

	// WAF/ModSecurity хостинга режет POST admin-ajax целиком: до PHP запрос не доходит,
	// вместо JSON приходит HTML со статусом 403/406. Это НЕ то же самое, что JSON-403
	// от guard() (нет прав/nonce) — тот доходит валидным JSON и перехвату не подлежит.
	// Касается любых операций записи (fs_write, snippet_create, отправка сообщений).
	function isWafResponse(status, text) {
		if (403 === status || 406 === status) return true;
		const head = String(text || '').slice(0, 600).toLowerCase();
		return head.indexOf('modsecurity') >= 0 || head.indexOf('mod_security') >= 0;
	}

	function api(action, data) {
		const body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', API.nonce);
		for (const k in (data || {})) {
			body.append(k, data[k] == null ? '' : data[k]);
		}
		return fetch(API.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body,
		}).then(async (r) => {
			const text = await r.text();
			let j = null;
			try { j = JSON.parse(text); } catch (e) { j = null; }
			if (!j || typeof j !== 'object') {
				// Ядро отдаёт «0», когда экшен не зарегистрирован: плагин не загружен
				// (выключен или упал с фаталом). Раньше за этим стояло безликое «AJAX error»,
				// и пользователь не видел, что случилось на самом деле (инцидент #416).
				if ('0' === text.trim()) {
					throw new Error(t('svc.deadAjax'));
				}
				if (isWafResponse(r.status, text)) {
					throw new Error(t('svc.wafBlocked'));
				}
				throw new Error(t('svc.parseError', 'HTTP ' + r.status + ' · ' + text.slice(0, 120)));
			}
			if (!j.success) {
				const msg = (j.data && (j.data.message || j.data.error)) || 'AJAX error';
				// machine-код ошибки шлюза (site_limit_reached, credits_exhausted…) нужен
				// вызывающему коду: по нему выбирается подсказка и CTA, а не просто текст.
				const err = new Error(msg);
				err.code = (j.data && j.data.code) || '';
				err.data = j.data || null;
				throw err;
			}
			return j.data;
		});
	}

	// То же, но отдаёт ответ целиком ({success, data}) и не бросает на success:false:
	// экшены подписки возвращают в data и machine-код, и свежий статус — их надо
	// обработать, а не терять в throw.
	function apiRaw(action, data) {
		const body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', API.nonce);
		for (const k in (data || {})) {
			body.append(k, data[k] == null ? '' : data[k]);
		}
		return fetch(API.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body,
		}).then(async (r) => {
			const text = await r.text();
			let j = null;
			try { j = JSON.parse(text); } catch (e) { j = null; }
			if (!j || typeof j !== 'object') {
				if ('0' === text.trim()) throw new Error(t('svc.deadAjax'));
				if (isWafResponse(r.status, text)) throw new Error(t('svc.wafBlocked'));
				throw new Error(t('svc.parseError', 'HTTP ' + r.status));
			}
			return j;
		});
	}

	// SVG-иконки нового дизайна (stroke = currentColor).
	function iconSvg(name, size) {
		const s = size || 14;
		const open = '<svg width="' + s + '" height="' + s + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">';
		const shapes = {
			star: '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>',
			starFilled: '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2" fill="currentColor"/>',
			archive: '<rect x="2" y="4" width="20" height="5" rx="1"/><path d="M4 9v9a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9"/><line x1="10" y1="13" x2="14" y2="13"/>',
			restore: '<polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/>',
			trash: '<polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/>',
			file: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/>',
		};
		return open + (shapes[name] || '') + '</svg>';
	}

	// Кнопка с SVG-иконкой для действий в списке чатов.
	function itemBtn(cls, title, svg, handler) {
		const btn = document.createElement('button');
		btn.className = 'vibewp-item-btn ' + cls;
		btn.title = title;
		btn.innerHTML = svg;
		btn.addEventListener('click', (e) => { e.stopPropagation(); handler(); });
		return btn;
	}

	// --- Рендеринг сайдбара ---
	function renderChats() {
		const activeList = $('#vibewp-active-list');
		const archList = $('#vibewp-archived-list');
		if (!activeList) return; // Страница без чатов (FAQ и т.п.)
		activeList.innerHTML = '';
		if (archList) archList.innerHTML = '';

		let active = state.active;
		let archived = state.archived;
		if (state.filter === 'favorites') {
			active = active.filter((c) => parseInt(c.is_favorite, 10) === 1);
			// п.7: в избранном показываем и архивные избранные тоже
			archived = state.archived.filter((c) => parseInt(c.is_favorite, 10) === 1);
		}

		if (!active.length) {
			if (state.filter === 'favorites') {
				if (!archived.length) {
					const li = document.createElement('li');
					li.className = 'vibewp-empty-list';
					li.textContent = t('ui.noFavChats');
					activeList.appendChild(li);
				}
			} else {
				activeList.innerHTML = '<li class="vibewp-empty-list">' + escapeHtml(t('ui.noActiveChats')) + '</li>';
			}
		}
		active.forEach((c) => activeList.appendChild(chatItem(c, 'active')));
		if (archList) archived.forEach((c) => archList.appendChild(chatItem(c, 'archived')));

		const counter = $('#vibewp-archive-count');
		if (counter) counter.textContent = state.archived.length;
	}

	function chatItem(chat, status) {
		const li = document.createElement('li');
		li.dataset.id = chat.id;
		if (String(chat.id) === String(state.currentChatId)) li.classList.add('active');
		if (parseInt(chat.is_favorite, 10) === 1) li.classList.add('is-fav');

		// Иконка первого агента чата (из meta.task_type).
		let chatTaskType = 'auto';
		try {
			const meta = chat.meta ? JSON.parse(chat.meta) : {};
			if (meta.task_type && taskTypes[meta.task_type]) chatTaskType = meta.task_type;
		} catch (e) { /* meta невалидный — оставляем auto */ }
		const agentIcon = document.createElement('img');
		agentIcon.className = 'vw-chat-agent-icon';
		agentIcon.src = getAgentImgUrl(chatTaskType);
		agentIcon.alt = '';
		agentIcon.width = 20;
		agentIcon.height = 20;
		li.appendChild(agentIcon);

		const title = document.createElement('span');
		title.className = 'vibewp-item-title';
		title.textContent = chat.title || t('ui.newChat');
		li.appendChild(title);

		// Спиннер у активного чата, который сейчас работает (идёт tick-цикл).
		if (String(chat.id) === String(state.currentChatId) && state.sending) {
			const spin = document.createElement('span');
			spin.className = 'vw-chat-running';
			spin.title = t('ui.working');
			spin.innerHTML = '<svg class="vw-spinner" width="13" height="13" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" fill="none" stroke-dasharray="31.4" stroke-dashoffset="10"/></svg>';
			li.appendChild(spin);
		}

		const actions = document.createElement('span');
		actions.className = 'vibewp-item-actions';
		const favOn = parseInt(chat.is_favorite, 10) === 1;
		actions.appendChild(itemBtn('vibewp-item-btn--fav', favOn ? t('ui.unfavBtn') : t('ui.favBtn'), iconSvg(favOn ? 'starFilled' : 'star'),
			() => toggleFavorite(chat.id, favOn)));
		if (status === 'active') {
			actions.appendChild(itemBtn('vibewp-item-btn--archive', t('ui.archiveBtn'), iconSvg('archive'), () => archiveChat(chat.id)));
		} else {
			actions.appendChild(itemBtn('vibewp-item-btn--restore', t('ui.restoreBtn'), iconSvg('restore'), () => restoreChat(chat.id)));
		}
		actions.appendChild(itemBtn('vibewp-item-btn--delete', t('ui.deleteBtn'), iconSvg('trash'), () => deleteChat(chat.id)));
		li.appendChild(actions);

		li.addEventListener('click', () => openChat(chat.id));
		return li;
	}

	// --- Действия над чатами (архив / восстановление / удаление / избранное) ---
	function archiveChat(id) {
		api('vibecodewp_chat_archive', { chat_id: id }).then(() => {
			if (String(id) === String(state.currentChatId)) clearCurrentChat();
			refreshChats();
		}).catch(showError);
	}

	function restoreChat(id) {
		api('vibecodewp_chat_restore', { chat_id: id }).then(refreshChats).catch(showError);
	}

	function deleteChat(id) {
		if (!id) return;
		if (!confirm(t('ui.confirmDelete'))) return;
		api('vibecodewp_chat_delete', { chat_id: id }).then(() => {
			if (String(id) === String(state.currentChatId)) clearCurrentChat();
			refreshChats();
		}).catch(showError);
		return false;
	}

	// Сброс правой области: нет открытого чата.
	function clearCurrentChat() {
		state.currentChatId = 0;
		state.currentFavorite = false;
		state.currentArchived = false;
		renderMessages([]);
		toggleChatButtons(false);
		setChatArchivedUI(false);
		setChatWatermark(0);
		const title = $('#vibewp-chat-title');
		if (title) title.textContent = t('ui.selectChat');
		const favBtn = $('#vibewp-btn-favorite');
		if (favBtn) { favBtn.disabled = true; setFavoriteButton(false); }
		refreshContextFiles([]);
		state.previewPageId = 0;
		state.sandboxEnabled = false;
		updateSandboxCard();
		renderPlan(null);
	}

	// Обновить task_type в meta чата в state (optimistic, без перезагрузки списка).
	function updateChatTaskType(chatId, type) {
		const update = (c) => {
			if (String(c.id) === String(chatId)) {
				try {
					const meta = c.meta ? JSON.parse(c.meta) : {};
					meta.task_type = type;
					c.meta = JSON.stringify(meta);
				} catch (e) {
					c.meta = JSON.stringify({ task_type: type });
				}
			}
		};
		state.active.forEach(update);
		state.archived.forEach(update);
	}

	// Переключить избранное; optimistic UI — не ждём полную перезагрузку.
	function toggleFavorite(id, currentVal) {
		const next = !currentVal;
		api('vibecodewp_chat_favorite', { chat_id: id, favorite: next ? 1 : 0 }).then(() => {
			const mark = (c) => { if (String(c.id) === String(id)) c.is_favorite = next ? 1 : 0; };
			state.active.forEach(mark);
			state.archived.forEach(mark);
			if (String(id) === String(state.currentChatId)) {
				state.currentFavorite = next;
				setFavoriteButton(next);
			}
			renderChats();
		}).catch(showError);
	}

	// Состояние звёздки в шапке чата.
	function setFavoriteButton(on) {
		const btn = $('#vibewp-btn-favorite');
		if (!btn) return;
		btn.classList.toggle('vw-fav-on', !!on);
		btn.innerHTML = iconSvg(on ? 'starFilled' : 'star', 16);
		btn.title = on ? t('ui.unfavBtn') : t('ui.favBtn');
	}

	// Переименование текущего активного чата: заголовок превращается в поле ввода.
	// Enter — сохранить, Esc — отменить, уход фокуса — сохранить.
	function beginRename() {
		if (!state.currentChatId || state.currentArchived) return;
		const title = $('#vibewp-chat-title');
		if (!title) return;
		const cur = title.textContent || '';
		const inp = document.createElement('input');
		inp.type = 'text';
		inp.className = 'vw-chat-title-input';
		inp.value = cur;
		inp.maxLength = 120;
		title.replaceWith(inp);
		inp.focus();
		inp.select();
		let done = false;
		const finish = (save) => {
			if (done) return;
			done = true;
			const val = inp.value.trim();
			const el = document.createElement('div');
			el.className = 'vw-chat-title';
			el.id = 'vibewp-chat-title';
			el.textContent = (save && val) ? val : cur;
			inp.replaceWith(el);
			if (save && val && val !== cur) {
				api('vibecodewp_chat_rename', { chat_id: state.currentChatId, title: val }).then(() => {
					const c = state.active.find((x) => String(x.id) === String(state.currentChatId));
					if (c) c.title = val;
					renderChats();
				}).catch(showError);
			}
		};
		inp.addEventListener('keydown', (e) => {
			if (e.key === 'Enter') { e.preventDefault(); finish(true); }
			else if (e.key === 'Escape') { e.preventDefault(); finish(false); }
		});
		inp.addEventListener('blur', () => finish(true));
	}

	// --- Связанные файлы (правая панель) ---
	// Расширение файла → модификатор цветного тега.
	function fileExt(path) {
		const m = String(path || '').toLowerCase().match(/\.([a-z0-9]+)$/);
		const ext = m ? m[1] : '';
		if (ext === 'php' || ext === 'css' || ext === 'js' || ext === 'html') return ext;
		return 'other';
	}

	// П.4: счётчик изменённых файлов на кнопке шапки — видно, что можно откатить,
	// не открывая модалку. Обновляется из refreshContextFiles (тот же список).
	function updateFilesBadge(count) {
		const btn = $('#vibewp-btn-files');
		if (!btn) return;
		const badge = $('#vibewp-files-count');
		if (badge) {
			badge.textContent = String(count || 0);
			badge.hidden = !(count > 0);
		}
		btn.classList.toggle('vw-btn-files--active', count > 0);
	}

	// Карточка «Песочница»/«Предпросмотр» (правая панель): серый idle-вид, пока
	// нечего показать. В Lite это отсутствие preview-страницы чата; цветной вид
	// (--active) возвращается, когда страница создана. Карточка остаётся кликабельной
	// в любом состоянии — модалка объяснит, что происходит. В Pro idle-вид не
	// применяется (правила серого в CSS скоупятся на .vibewp-edition-lite).
	function updateSandboxCard() {
		const card = $('#vibewp-btn-sandbox');
		if (card) card.classList.toggle('vw-sandbox-card--active', (state.previewPageId || 0) > 0);
	}

	// Список берём из бэкапов чата: последняя запись по пути = актуальный статус
	// (применено / откачено). Без аргумента — перезагрузка с сервера.
	function refreshContextFiles(list) {
		const box = $('#vibewp-context-files');
		const empty = $('#vibewp-context-empty');
		const section = box?.closest('.vw-context-section');
		// Разделитель над секцией: прячем/показываем вместе с ней, чтобы не висела лишняя линия.
		const divider = section?.previousElementSibling;
		if (!box) return;
		const paint = (files) => {
			box.innerHTML = '';
			// Дедупликация по file_path: later record wins (ORDER BY id в бэкенде).
			const byPath = {};
			(files || []).forEach((f) => { byPath[f.file_path] = f; });
			const paths = Object.keys(byPath);
			updateFilesBadge(paths.length);
			if (!paths.length) {
				// Скрыть секцию, если нет файлов
				if (section) section.style.display = 'none';
				if (divider && divider.classList.contains('vw-context-divider')) divider.style.display = 'none';
				return;
			}
			// Показать секцию
			if (section) section.style.display = '';
			if (divider && divider.classList.contains('vw-context-divider')) divider.style.display = '';
			if (empty) empty.style.display = 'none';
			const MAX_VISIBLE = 3;
			paths.forEach((p, idx) => {
				const f = byPath[p];
				const applied = parseInt(f.applied, 10) === 1;
				const li = document.createElement('li');
				li.className = 'vw-context-file';
				if (idx >= MAX_VISIBLE) li.classList.add('vw-file-extra');
				li.title = p;
				const name = document.createElement('span');
				name.className = 'vw-context-name';
				name.textContent = p.split('/').pop();
				li.appendChild(name);
				const tag = document.createElement('span');
				tag.className = 'vw-file-tag vw-file-tag--' + fileExt(p);
				tag.textContent = fileExt(p);
				li.appendChild(tag);
				const dot = document.createElement('span');
				dot.className = 'vw-context-dot ' + (applied ? 'on' : 'off');
				dot.title = applied ? t('ui.applied') : t('ui.rolledBack');
				li.appendChild(dot);
				li.addEventListener('click', openFilesModal);
				box.appendChild(li);
			});
			// Аккордеон: если файлов больше MAX_VISIBLE — кнопка «ещё N»
			if (paths.length > MAX_VISIBLE) {
				const toggleBtn = document.createElement('button');
				toggleBtn.type = 'button';
				toggleBtn.className = 'vw-files-toggle';
				const hidden = paths.length - MAX_VISIBLE;
				toggleBtn.innerHTML = '<span>' + escapeHtml(t('ui.filesShowMore', hidden)) + '</span> <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="6 9 12 15 18 9"/></svg>';
				toggleBtn.addEventListener('click', (e) => {
					e.stopPropagation();
					const panel = box.closest('.vw-context-panel');
					const isOpen = toggleBtn.classList.toggle('open');
					if (panel) panel.classList.toggle('vw-files-expanded', isOpen);
					toggleBtn.querySelector('span').textContent = isOpen ? t('ui.filesHide') : t('ui.filesShowMore', hidden);
				});
				box.appendChild(toggleBtn);
			}
		};
		if (Array.isArray(list)) { paint(list); return; }
		if (!state.currentChatId) { paint([]); return; }
		api('vibecodewp_files_list', { chat_id: state.currentChatId }).then((d) => paint(d.files || [])).catch(showError);
	}

	// --- Сообщения ---
	function renderMessages(messages) {
		const box = $('#vibewp-messages');
		box.innerHTML = '';
		state.live = { msgs: [], el: null }; // полная перерисовка — живой сегмент неактуален
		if (!messages || !messages.length) {
			box.innerHTML = '<div class="vw-empty-state"><div class="vw-empty-icon"><svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg></div><p class="vw-empty-title">' + escapeHtml(t('ui.empty')) + '</p><p class="vw-empty-hint"><em>' + escapeHtml(t('ui.emptyExample')) + '</em></p></div>';
			return;
		}
		// Pro-режим: группируем шаги (assistant + tool) под дропдаун.
		if (LEVEL === 'pro') {
			renderMessagesGrouped(box, messages);
		} else {
			messages.forEach((m) => {
				const el = renderMessage(m);
				if (el) box.appendChild(el);
			});
		}
		box.scrollTop = box.scrollHeight;
	}

	// Pro-режим: рендер с группировкой шагов.
	// Шаг = assistant-сообщение (с tool_calls) + следующие за ним tool-результаты.
	// 2+ подряд идущих шагов сворачиваются под «Выполнено N шагов ›».
	function renderMessagesGrouped(box, messages) {
		let i = 0;
		while (i < messages.length) {
			const m = messages[i];
			if (!visibleForLevel(m)) { i++; continue; }
			const meta = m.meta || {};
			const hasToolCalls = m.role === 'assistant' && meta.tool_calls && meta.tool_calls.length;
			// Шаг: assistant с tool_calls + последующие tool-сообщения.
			if (hasToolCalls && i + 1 < messages.length && messages[i + 1].role === 'tool') {
				const steps = [];
				while (i < messages.length) {
					const am = messages[i];
					if (!visibleForLevel(am)) { i++; continue; }
					const amMeta = am.meta || {};
					const amHasTools = am.role === 'assistant' && amMeta.tool_calls && amMeta.tool_calls.length;
					if (amHasTools) {
						const step = [am];
						i++;
						while (i < messages.length && messages[i].role === 'tool' && visibleForLevel(messages[i])) {
							step.push(messages[i]);
							i++;
						}
						steps.push(step);
					} else {
						break;
					}
				}
				if (steps.length >= 2) {
					box.appendChild(renderToolGroup(steps));
				} else {
					steps.forEach((step) => step.forEach((msg) => {
						const el = renderMessage(msg);
						if (el) box.appendChild(el);
					}));
				}
				continue;
			}
			const el = renderMessage(m);
			if (el) box.appendChild(el);
			i++;
		}
	}

	// Свернуть группы шагов под дропдаун.
	function renderToolGroup(steps) {
		const totalSteps = steps.length;
		const wrap = document.createElement('div');
		wrap.className = 'vibewp-tool-group';
		const det = document.createElement('details');
		det.className = 'vibewp-tool-group-details';
		const sum = document.createElement('summary');
		sum.className = 'vibewp-tool-group-summary';
		sum.textContent = t('ui.doneSteps', totalSteps);
		det.appendChild(sum);
		const inner = document.createElement('div');
		inner.className = 'vibewp-tool-group-body';
		steps.forEach((step) => {
			step.forEach((m) => {
				const el = renderMessage(m);
				if (el) {
					const body = el.querySelector('.vibewp-msg-body');
					if (body) inner.appendChild(body);
				}
			});
		});
		det.appendChild(inner);
		wrap.appendChild(det);
		return wrap;
	}

	function renderMessage(m) {
		// Фильтр по уровню детализации: скрытые сообщения не рендерим.
		if (!visibleForLevel(m)) return null;

		const wrap = document.createElement('div');
		// Ключ строки по id сообщения: нужен, чтобы точечно заменить уже
		// отрисованный шаг (например завершённый захват «look»).
		const meta = m.meta || {};
		if (m.id) wrap.dataset.mid = String(m.id);

		// Gate-пинок и другие системные подсказки — служебное уведомление, не «Вы».
		if (m.role === 'user' && isNudge(m)) {
			wrap.className = 'vibewp-msg vibewp-msg-gate';
			const grole = document.createElement('div');
			grole.className = 'vibewp-msg-role';
			grole.textContent = t('ui.roleControl');
			wrap.appendChild(grole);
			const gb = document.createElement('div');
			gb.className = 'vibewp-msg-body';
			gb.innerHTML = formatText(m.content);
			wrap.appendChild(gb);
			return wrap;
		}

		let cls = 'vibewp-msg-assistant';
		if (m.role === 'user') cls = 'vibewp-msg-user';
		else if (m.role === 'tool') cls = 'vibewp-msg-tool';
		if (meta.error) cls = 'vibewp-msg-error';
		if (meta.zone === 'black') cls = 'vibewp-msg-black';
		wrap.className = 'vibewp-msg ' + cls;

		const role = document.createElement('div');
		role.className = 'vibewp-msg-role';
		if (m.role === 'user') {
			role.textContent = t('ui.roleYou');
		} else if (m.role === 'tool') {
			role.textContent = t('ui.roleAction');
		} else {
			// Имя агента (Auto Agent/WP Agent/Dev Agent...) — одинаковое на всех языках.
			const agentInfo = taskTypes[currentTaskType] || taskTypes['auto'];
			role.textContent = agentInfo.name + ' Agent';
		}

		// Аватар внутри роли (рядом с именем).
		if (m.role === 'user' || m.role === 'assistant') {
			const avatarUrl = m.role === 'user' ? userAvatarUrl : getAgentImgUrl(currentTaskType);
			role.prepend(makeAvatar(avatarUrl, m.role === 'user' ? 'vw-msg-avatar--user' : 'vw-msg-avatar--agent'));
		}

		wrap.appendChild(role);

		const body = document.createElement('div');
		body.className = 'vibewp-msg-body';

		// Бейджи серой зоны на user-сообщении.
		if (m.role === 'user' && (meta.zone === 'gray' || meta.gray_confirmed)) {
			const badge = document.createElement('div');
			badge.className = 'vibewp-gray-badge' + (meta.gray_confirmed ? ' confirmed' : '');
			badge.textContent = '⚠️ ' + (meta.gray_confirmed ? t('ui.grayBadgeConfirmed') : t('ui.grayBadgePending'));
			body.appendChild(badge);
			if (meta.risk_note) {
				const rn = document.createElement('div');
				rn.className = 'vibewp-gray-note';
				rn.textContent = meta.risk_note;
				body.appendChild(rn);
			}
		}

		// Скрепка с полным именем файла: пользователь должен видеть, что именно
		// ушло в модель. Meta.attachments пишет бэкенд (vibewp_send) — и для
		// картинок, и для текстовых файлов.
		if (m.role === 'user' && Array.isArray(meta.attachments) && meta.attachments.length) {
			const atts = document.createElement('div');
			atts.className = 'vibewp-msg-attachments';
			meta.attachments.forEach((a) => {
				const chip = document.createElement('span');
				chip.className = 'vibewp-msg-attachment vibewp-msg-attachment--' + ((a && a.type) || 'file');
				chip.title = t('ui.attachFile');
				const icon = document.createElement('span');
				icon.className = 'vibewp-msg-attachment-icon';
				icon.setAttribute('aria-hidden', 'true');
				icon.innerHTML = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>';
				const nm = document.createElement('span');
				// Полное имя без усечения: длинные имена переносятся, а не съедаются.
				nm.className = 'vibewp-msg-attachment-name';
				nm.textContent = attachmentDisplayName(a);
				chip.appendChild(icon);
				chip.appendChild(nm);
				atts.appendChild(chip);
			});
			body.appendChild(atts);
		}

		if (m.role === 'tool') {
			// tool-сообщение: на dev — сворачиваемая плашка с аргументами, на pro — компактная строка.
			let data = null;
			try { data = JSON.parse(m.content); } catch (e) { data = null; }
			const tool = data && data.tool ? data.tool : 'tool';
			const result = (data && data.result) || {};
			const noMatches = result.code === 'no_matches' || result.code === 'duplicate_no_matches';
			// Статус — по смыслу, а не по флагу ok: отказ системы и ожидание снимка
			// не выглядят ошибкой, иначе «look» мигает крестиком и галочкой (чат 1767).
			const status = toolStatus(tool, result);
			const ok = 'ok' === status || 'neutral' === status || 'pending' === status;
			const lookVerdict = tool === 'look' && result.verdict ? String(result.verdict) : '';
			const args = (data && data.args) || {};
			const hum = humanTool(tool, args);
			// Индикатор верификации: зелёный чип на успешных проверках (визуализация finish-gate).
			const isVerify = (tool === 'health_check' || tool === 'page_check');
			const verifyChip = (isVerify && 'ok' === status) ? '<span class="vibewp-verify-chip">✓ ' + escapeHtml(t('ui.verifyOk')) + '</span>' : '';
			const verdictKey = lookVerdict ? 'ui.look' + lookVerdict.charAt(0).toUpperCase() + lookVerdict.slice(1).replace(/_([a-z])/g, (m, c) => c.toUpperCase()) : '';
			const verdictChip = verdictKey ? '<span class="vibewp-verify-chip' + (lookVerdict === 'pass' ? '' : ' vibewp-verify-chip--warn') + '">' + escapeHtml(t(verdictKey)) + '</span>' : '';
			// Причина коротко и по-человечески: «вне области этапа», «ждёт скриншот».
			const note = verdictChip ? '' : toolStatusNote(tool, result, status);
			const summaryHtml = '<span class="vibewp-tool-status ' + status + '" aria-hidden="true">' + (STATUS_GLYPH[status] || '•') + '</span>' +
				'<span class="vibewp-tool-name">' + escapeHtml(hum.label) + '</span>' +
				(hum.target ? '<span class="vibewp-tool-path">' + escapeHtml(hum.target) + '</span>' : '') +
				(note ? '<span class="vibewp-tool-note">' + escapeHtml(note) + '</span>' : '') +
				(noMatches ? '<span class="vibewp-tool-note">' + escapeHtml(t('tool.noMatches')) + '</span>' : '') +
				verifyChip + verdictChip;

			const stateClass = 'fail' === status ? ' vibewp-tool-error' : (('blocked' === status || 'warn' === status) ? ' vibewp-tool-warn' : '');
			if (LEVEL === 'dev') {
				const det = document.createElement('details');
				det.className = 'vibewp-tool' + stateClass;
				if ('fail' === status) det.open = true;
				const sum = document.createElement('summary');
				sum.innerHTML = summaryHtml + '<span class="vibewp-tool-caret"></span>';
				det.appendChild(sum);
				const bodyWrap = document.createElement('div');
				bodyWrap.className = 'vibewp-tool-body';
				bodyWrap.innerHTML = '<pre>' + escapeHtml(JSON.stringify({ args: args, result: data && data.result }, null, 2)) + '</pre>';
				det.appendChild(bodyWrap);
				body.appendChild(det);
			} else {
				// pro: человекочитаемая строка шага без раскрывающегося тела с args/result.
				const line = document.createElement('div');
				line.className = 'vibewp-tool vibewp-tool-compact' + stateClass;
				line.innerHTML = summaryHtml;
				body.appendChild(line);
			}
		} else if (m.meta && m.meta.tool_calls && m.meta.tool_calls.length) {
			// assistant с tool_calls — показать текст + человеческие названия будущих шагов
			body.innerHTML = renderAssistantContent(m.content) +
				'<div class="vibewp-next-steps">' +
				m.meta.tool_calls.map((c) => {
					const h = humanTool(c.name, c.args);
					return '<span class="vibewp-next-step">' + escapeHtml(h.label) +
						(h.target ? ' <b>' + escapeHtml(h.target) + '</b>' : '') + '</span>';
				}).join('') +
				'</div>';
		} else {
			// Append, а не innerHTML: выше в body уже добавлены чипы скрепок
			// и бейджи серой зоны — присваивание innerHTML стирало их (баг: прикреплённый
			// файл не отображался в чате даже скрепкой).
			body.insertAdjacentHTML('beforeend', renderAssistantContent(m.content));
		}

		// «Вернуться сюда» (как в Курсоре): только на пользовательских промтах, у которых
		// сохранена точка возврата (meta.base_backup_id). Во время работы кнопка выключена.
		if (m.role === 'user' && !isNudge(m) && m.id && m.meta && m.meta.base_backup_id != null && state.maxBackupId > (m.meta.base_backup_id || 0)) {
			const rev = document.createElement('button');
			rev.type = 'button';
			rev.className = 'vw-revert-btn';
			rev.disabled = state.sending;
			rev.title = t('ui.revertHere');
			rev.innerHTML = '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/></svg>' +
				'<span>' + escapeHtml(t('ui.revertHere')) + '</span>';
			rev.addEventListener('click', () => revertToMessage(m.id));
			body.appendChild(rev);
		}

		wrap.appendChild(body);
		return wrap;
	}

	// Форматирование ответа: fenced-код ```...``` → сворачиваемый блок, остальной
	// текст — через блоковый markdown-рендерер (заголовки, таблицы, списки, цитаты,
	// inline-стили). HTML из LLM безопасен: escapeHtml отрабатывает ДО вставки тегов.
	function formatText(s) {
		if (!s) return '';
		const codeRe = /```([a-zA-Z0-9_+-]*)\n?([\s\S]*?)```/g;
		let out = '';
		let last = 0;
		let m;
		while ((m = codeRe.exec(s)) !== null) {
			out += renderMarkdown(s.slice(last, m.index));
			const lang = m[1] || 'code';
			const lines = m[2].split('\n').filter((l) => l.trim() !== '').length;
			out += '<details class="vibewp-code"><summary>' +
				'<span class="vibewp-code-lang">' + escapeHtml(lang) + '</span>' +
				'<span class="vibewp-code-meta">' + escapeHtml(t('ui.codeLines', lines)) + '</span>' +
				'</summary><pre><code>' + escapeHtml(m[2]) + '</code></pre>' +
				'<button type="button" class="vibewp-code-copy" data-code="' + escapeHtml(m[2].replace(/"/g, '&quot;')) + '">' +
				'<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>' +
				' ' + escapeHtml(t('ui.copyCode')) + '</button></details>';
			last = codeRe.lastIndex;
		}
		out += renderMarkdown(s.slice(last));
		return out;
	}
	function escapeInline(s) {
		return escapeHtml(s).replace(/\n/g, '<br>');
	}

	// --- Блочный markdown-рендерер (vanilla, без зависимостей) ---
	// Вход — сырой текст (НЕ экранированный). Экранирование делает mdInline на
	// уровне leaf-блоков, поэтому <, >, & превращаются сущностями и теги из LLM не создаются.
	function renderMarkdown(src) {
		if (!src) return '';
		const lines = src.replace(/\r\n/g, '\n').split('\n');
		const blank = (s) => !s || /^\s*$/.test(s);
		let html = '';
		let i = 0;
		while (i < lines.length) {
			const line = lines[i];
			if (blank(line)) { i++; continue; }
			// Горизонтальная линия --- *** ___
			if (/^\s*([-*_])\s*(\1\s*){2,}$/.test(line)) { html += '<hr class="vw-md-hr">'; i++; continue; }
			// Заголовок #..######
			const hm = line.match(/^(#{1,6})\s+(.+?)\s*#*$/);
			if (hm) { const lvl = hm[1].length; html += '<h' + lvl + ' class="vw-md-h">' + mdInline(escapeHtml(hm[2])) + '</h' + lvl + '>'; i++; continue; }
			// Цитата > ...
			if (/^\s*>\s?/.test(line)) {
				const q = [];
				while (i < lines.length && /^\s*>\s?/.test(lines[i])) { q.push(lines[i].replace(/^\s*>\s?/, '')); i++; }
				html += '<blockquote class="vw-md-quote">' + mdInline(escapeHtml(q.join('\n'))).replace(/\n/g, '<br>') + '</blockquote>';
				continue;
			}
			// Таблица: строка с | + следующая-разделитель
			if (line.includes('|') && i + 1 < lines.length && isTableSep(lines[i + 1])) {
				const t = parseTable(lines, i); html += t.html; i = t.next; continue;
			}
			// Маркированный список
			if (/^\s*[-*+]\s+/.test(line)) {
				const items = [];
				while (i < lines.length && /^\s*[-*+]\s+/.test(lines[i])) {
					items.push(lines[i].replace(/^\s*[-*+]\s+/, '')); i++;
					while (i < lines.length && /^\s{2,}\S/.test(lines[i]) && !/^\s*[-*+]\s+/.test(lines[i]) && !/^\s*\d+[.)]\s+/.test(lines[i])) {
						items[items.length - 1] += '\n' + lines[i].trim(); i++;
					}
				}
				html += '<ul class="vw-md-ul">' + items.map((it) => '<li>' + mdInline(escapeHtml(it)).replace(/\n/g, '<br>') + '</li>').join('') + '</ul>';
				continue;
			}
			// Нумерованный список
			if (/^\s*\d+[.)]\s+/.test(line)) {
				const items = [];
				while (i < lines.length && /^\s*\d+[.)]\s+/.test(lines[i])) {
					items.push(lines[i].replace(/^\s*\d+[.)]\s+/, '')); i++;
					while (i < lines.length && /^\s{2,}\S/.test(lines[i]) && !/^\s*\d+[.)]\s+/.test(lines[i]) && !/^\s*[-*+]\s+/.test(lines[i])) {
						items[items.length - 1] += '\n' + lines[i].trim(); i++;
					}
				}
				html += '<ol class="vw-md-ol">' + items.map((it) => '<li>' + mdInline(escapeHtml(it)).replace(/\n/g, '<br>') + '</li>').join('') + '</ol>';
				continue;
			}
			// Абзац: строки до пустой или начала другого блока
			const para = [];
			while (i < lines.length && !blank(lines[i])
				&& !/^#{1,6}\s+/.test(lines[i])
				&& !/^\s*[-*+]\s+/.test(lines[i])
				&& !/^\s*\d+[.)]\s+/.test(lines[i])
				&& !/^\s*>\s?/.test(lines[i])
				&& !(lines[i].includes('|') && i + 1 < lines.length && isTableSep(lines[i + 1]))) {
				para.push(lines[i]); i++;
			}
			// Абзац только из ссылок-результатов (одна или несколько строк) — стек
			// кнопок «Открыть»; RESULT LINK-контракт разрешает пару таких строк
			// (результат + редактор), а не только одну.
			const paraRaw = para.join('\n');
			const solos = linkOnlyParagraph(paraRaw);
			html += solos
				? '<div class="vw-result-btns">' + solos.map(resultButtonHtml).join('') + '</div>'
				: '<p class="vw-md-p">' + mdInline(escapeHtml(paraRaw)).replace(/\n/g, '<br>') + '</p>';
		}
		return html;
	}

	// Инлайн-стили поверх уже HTML-экранированного текста.
	function mdInline(s) {
		const codes = [];
		const anchors = [];
		// Готовые <a> откладываем в плейсхолдеры, чтобы следующие шаги (автолинк,
		// жирный/курсив) не трогали собранные ссылки и не портили href.
		const stash = (html) => { anchors.push(html); return '\u0000A' + (anchors.length - 1) + '\u0000'; };
		const open = '<a class="vw-md-a" target="_blank" rel="noopener noreferrer nofollow" href="';
		// 1) inline-code `...` — выносим, чтобы внутри не сработали остальные стили.
		s = s.replace(/`([^`\n]+)`/g, (mm, c) => { codes.push(c); return '\u0000C' + (codes.length - 1) + '\u0000'; });
		// 2) ссылки [текст](url) — только безопасные схемы.
		s = s.replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, (mm, txt, url) => {
			const safe = /^(https?:|mailto:|#|\/)/i.test(url);
			return safe ? stash(open + url + '">' + txt + '</a>') : txt;
		});
		// 2b) голые URL http(s)://… — делаем кликабельными (агент даёт их как ссылку
		// на результат). Код и markdown-ссылки уже в плейсхолдерах, поэтому двойной
		// обёртки не возникает; \u0000 в классе исключён, чтобы не «проглотить» плейсхолдер.
		s = s.replace(/(^|[^\w\/])(https?:\/\/[^\s<>"'\u0000]+[^\s<>"'.,;:!?()\u0000])/g,
			(mm, pre, url) => pre + stash(open + url + '">' + url + '</a>'));
		// 3) зачёркивание ~~x~~
		s = s.replace(/~~(?=\S)([\s\S]*?\S)~~/g, '<del>$1</del>');
		// 4) жирный **x** / __x__
		s = s.replace(/\*\*(?=\S)([\s\S]*?\S)\*\*/g, '<strong>$1</strong>');
		s = s.replace(/(^|[\s(])__(?=\S)([^_]*?\S)__(?=$|[\s).,!?])/g, '$1<strong>$2</strong>');
		// 5) курсив *x* / _x_
		s = s.replace(/(^|[^\w*])\*(?=\S)([^*\n]*?\S)\*(?![\w*])/g, '$1<em>$2</em>');
		s = s.replace(/(^|[^\w_])_(?=\S)([^_\n]*?\S)_(?![\w_])/g, '$1<em>$2</em>');
		// 6) возврат кода и ссылок
		s = s.replace(/\u0000C(\d+)\u0000/g, (mm, n) => '<code class="vw-md-code">' + codes[+n] + '</code>');
		s = s.replace(/\u0000A(\d+)\u0000/g, (mm, n) => anchors[+n]);
		return s;
	}

	// Ссылка-результат на отдельной строке (markdown [label](url) или голый URL) —
	// то, что агент обязан дать в финале («где посмотреть / где выполнить»).
	// Возвращает {label,url} или null, если абзац — не одиночная ссылка.
	function soloLinkInfo(raw) {
		const s = String(raw == null ? '' : raw).trim();
		if (!s || s.indexOf('\n') >= 0) return null;
		const safe = (u) => /^(https?:|mailto:|\/)/i.test(u);
		let m = s.match(/^\[([^\]]+)\]\(([^)\s]+)\)[.,;:!?]?$/);
		if (m && safe(m[2])) return { label: m[1].trim(), url: m[2] };
		m = s.match(/^(https?:\/\/[^\s]+?)[.,;:!?]?$/);
		if (m) return { label: t('ui.openResult'), url: m[1] };
		return null;
	}

	// Абзац, у которого КАЖДАЯ непустая строка — отдельная ссылка (markdown или
	// голый URL): возвращает массив {label,url} для стека кнопок или null.
	function linkOnlyParagraph(raw) {
		const lines = String(raw == null ? '' : raw).split('\n').map((l) => l.trim()).filter((l) => l !== '');
		if (!lines.length) return null;
		const out = [];
		for (let i = 0; i < lines.length; i++) {
			const s = soloLinkInfo(lines[i]);
			if (!s) return null;
			out.push(s);
		}
		return out;
	}

	// Кнопка «Открыть» со внешней стрелкой: кликабельная ссылка на результат.
	function resultButtonHtml(solo) {
		const ico = '<svg class="vw-result-ico" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
			'<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>';
		return '<a class="vw-result-btn" href="' + escapeHtml(solo.url) + '" target="_blank" rel="noopener noreferrer nofollow" title="' + escapeHtml(t('ui.openResult')) + '">' +
			ico + '<span class="vw-result-label">' + escapeHtml(solo.label) + '</span></a>';
	}

	function isTableSep(line) {
		return /^\s*\|?\s*:?-{1,}:?\s*(\|\s*:?-{1,}:?\s*)*\|?\s*$/.test(line) && line.includes('-') && line.includes('|');
	}

	function splitRow(line) {
		let s = line.trim();
		if (s.startsWith('|')) s = s.slice(1);
		if (s.endsWith('|')) s = s.slice(0, -1);
		return s.split('|').map((c) => c.trim());
	}

	function parseTable(lines, start) {
		const header = splitRow(lines[start]);
		const aligns = splitRow(lines[start + 1]).map((c) => {
			const l = c.indexOf(':') === 0, r = c.lastIndexOf(':') === c.length - 1;
			return l && r ? 'center' : (r ? 'right' : (l ? 'left' : ''));
		});
		let i = start + 2;
		const rows = [];
		while (i < lines.length && lines[i].includes('|') && !/^\s*$/.test(lines[i])) { rows.push(splitRow(lines[i])); i++; }
		const ncol = header.length;
		const alignAttr = (c) => (aligns[c] ? ' style="text-align:' + aligns[c] + '"' : '');
		let html = '<div class="vw-md-tablewrap"><table class="vw-md-table"><thead><tr>';
		for (let c = 0; c < ncol; c++) html += '<th' + alignAttr(c) + '>' + mdInline(escapeHtml(header[c] || '')) + '</th>';
		html += '</tr></thead><tbody>';
		rows.forEach((r) => {
			html += '<tr>';
			for (let c = 0; c < ncol; c++) html += '<td' + alignAttr(c) + '>' + mdInline(escapeHtml(r[c] || '')) + '</td>';
			html += '</tr>';
		});
		html += '</tbody></table></div>';
		return { html: html, next: i };
	}

	// --- Reasoning-блок (п.24): [State][Known][Goal][Next][Done] сворачиваем в дропдаун «Размышление» ---
	const THOUGHT_TAGS = ['State', 'Known', 'Goal', 'Next', 'Done'];
	// Тег в начале строки, в формате [Tag] или Tag: (тот же контракт, что в VibeWP_Protocol).
	const THOUGHT_RE = /^\s*(?:\[\s*(State|Known|Goal|Next|Done)\s*\]|(State|Known|Goal|Next|Done)\s*:)\s*(.*)$/;
	// Эхо служебных блоков harness'а: модель иногда дословно повторяет инъекцию
	// «# ACTIVE PLAN TASK ...» в начале ответа. Это внутренние леса (задача и так
	// видна в панели плана) — из отображаемого текста вырезаем (баг 0.10.57).
	const HARNESS_ECHO_RE = /^\s*(?:#\s*ACTIVE (?:PLAN TASK|THEME MAP|THEME DNA)\b|ACTIVE (?:PLAN TASK|THEME MAP|THEME DNA)\b|Execute ONLY task\s*\d+:|Allowed area:|Done when:|The scope label "|Do not start any other plan task\b|When this task is complete\b|\{"(?:ok|theme)"\s*:)/;
		// Чистое эхо внутреннего промпта (чат #12): есть внутренние заголовки, но нет
		// тегов контракта — такой «ответ» не показываем человеку вовсе.
		const INTERNAL_ECHO_RE = /ACTIVE (?:PLAN TASK|THEME MAP)|#\s*THEME DNA|#\s*VISUAL CALIBRATION/;
	// Служебный «якорь хода» в начале ответа модели («small_anchor_1@@», «@@») —
	// артефакт шаблона, а не текст для человека (инцидент чата #1264). После «@@»
	// ждём пробел или «[», чтобы обычные строки вида «user@@host» не пострадали.
	const ANCHOR_PREFIX_RE = /^\s*(?:[A-Za-z][A-Za-z0-9_]*\d*)?@@(?=\s|\[)/;
	// Тот же артефакт другого вида: огрызок JSON-строки перед первым тегом
	// («="[State] …», «": [State] …», чат 1806). Кавычки, «=» и «:» — не текст
	// для человека; режем только этот набор и только перед «[».
	const JSON_JUNK_PREFIX_RE = /^\s*[="'`:]{1,4}\s*(?=\[)/;
	// Протокольный маркер запроса уточнения (VibeWP_Protocol) — не текст для пользователя:
	// убираем из тела и показываем локализованный бейдж.
	const CLARIFY_RE = /^\s*\[\s*Clarification required\s*\]\s*$/i;

	// Разобрать content assistant: поля размышления + «остаток» (сам ответ/текст).
	function parseThought(content) {
		const clean = String(content == null ? '' : content).replace(JSON_JUNK_PREFIX_RE, '')
			.replace(ANCHOR_PREFIX_RE, '').replace(JSON_JUNK_PREFIX_RE, '');
		const lines = clean.split('\n');
		const fields = {};
		const rest = [];
		let clarify = false;
		for (let i = 0; i < lines.length; i++) {
			if (CLARIFY_RE.test(lines[i])) { clarify = true; continue; }
			if (HARNESS_ECHO_RE.test(lines[i])) continue;
			const mm = lines[i].match(THOUGHT_RE);
			if (mm) {
				const tag = mm[1] || mm[2];
				if (fields[tag] === undefined) fields[tag] = (mm[3] || '').trim();
			} else {
				rest.push(lines[i]);
			}
		}
		const found = THOUGHT_TAGS.filter((tg) => fields[tg] !== undefined && fields[tg] !== '');
		let restText = rest.join('\n').replace(/^\s*\n/, '').trim();
		if (found.length === 0 && INTERNAL_ECHO_RE.test(clean)) restText = '';
		return { fields: fields, restText: restText, found: found, clarify: clarify };
	}

	// Дропдаун «Размышление» с локализованными подписями полей.
	function renderThought(fields) {
		const labels = {
			State: t('ui.thoughtState'),
			Known: t('ui.thoughtKnown'),
			Goal: t('ui.thoughtGoal'),
			Next: t('ui.thoughtNext'),
			Done: t('ui.thoughtDone'),
		};
		let rows = '';
		for (let i = 0; i < THOUGHT_TAGS.length; i++) {
			const tg = THOUGHT_TAGS[i];
			const v = fields[tg];
			if (v === undefined || v === '') continue;
			rows += '<div class="vibewp-thought-row">' +
				'<span class="vibewp-thought-label">' + escapeHtml(labels[tg]) + '</span>' +
				'<span class="vibewp-thought-val">' + escapeInline(v) + '</span></div>';
		}
		return '<details class="vibewp-thought"><summary>' +
			'<span class="vibewp-thought-title">' + escapeHtml(t('ui.thought')) + '</span>' +
			'<span class="vibewp-tool-caret"></span></summary>' +
			'<div class="vibewp-thought-body">' + rows + '</div></details>';
	}

	// Рендер текста assistant: размышление — в дропдаун, остальное — как раньше.
	// Если тегов нет (контракт выключен или модель не соблюдает) — поведение прежнее.
	// Маркер [Clarification required] — локализованный бейдж «Нужно уточнение».
	function renderAssistantContent(content) {
		const p = parseThought(content);
		if (!p.found.length && !p.clarify) return formatText(content);
		let html = p.clarify
			? '<div class="vw-clarify-badge"><span aria-hidden="true">💬</span>' + escapeHtml(t('ui.clarificationBadge')) + '</div>'
			: '';
		if (p.found.length) html += renderThought(p.fields);
		if (p.restText) html += '<div>' + formatText(p.restText) + '</div>';
		return html;
	}

	// --- Загрузка чатов ---
	function refreshChats() {
		return api('vibecodewp_chats_list').then((d) => {
			state.active = d.active || [];
			state.archived = d.archived || [];
			renderChats();
		}).catch(showError);
	}

	function renderPlan(plan) {
		state.plan = plan && Array.isArray(plan.tasks) ? plan : null;
		const panel = $('#vibewp-plan-panel');
		const divider = $('#vibewp-plan-divider');
		const list = $('#vibewp-plan-list');
		if (!panel || !list) return;
		const tasks = state.plan ? state.plan.tasks : [];
		if (!tasks.length) setPlanEditorOpen(false);
		panel.hidden = !tasks.length;
		if (divider) divider.hidden = !tasks.length;
		// Во время ручной правки не перерисовываем список — форма живёт своей жизнью.
		const editor = $('#vibewp-plan-editor');
		if (editor && !editor.hidden) return;
		const awaiting = !!(state.plan && state.plan.status === 'awaiting_approval');
		const progress = $('#vibewp-plan-progress');
		if (progress) {
			const done = tasks.filter((x) => x.status === 'done').length;
			progress.textContent = tasks.length ? done + '/' + tasks.length : '';
		}
		const hint = $('#vibewp-plan-hint');
		if (hint) hint.hidden = !awaiting;
		const actions = $('#vibewp-plan-actions');
		if (actions) actions.hidden = !awaiting || !tasks.length;
		// Флаг «Автовыполнение» доступен там же, где готовится/правится план (на утверждении).
		const autoWrap = $('#vibewp-plan-auto-wrap');
		if (autoWrap) autoWrap.hidden = !awaiting || !tasks.length;
		const autoToggle = $('#vibewp-plan-auto-toggle');
		if (autoToggle) autoToggle.checked = state.planAuto;
		list.innerHTML = '';
		tasks.forEach((task) => {
			const li = document.createElement('li');
			const status = String(task.status || 'pending');
			li.className = 'vibewp-plan-task vibewp-plan-task--' + status;
			li.title = task.done_when ? String(task.done_when) : '';
			li.title = (task.done_when ? String(task.done_when) : '')
				+ (task.scope && task.scope.length ? '\n' + task.scope.join(', ') : '');
			// Машинные токены области (`theme:active:parts/header.html`, `option:...`) — их
			// читает модель, пользователю они не говорят ничего, кроме «что-то запрещено».
			// На уровнях user/pro остаётся название этапа; токены — в подсказке при наведении
			// и в редакторе плана, а списком только на dev.
			li.textContent = String(task.title || '') + (LEVEL === 'dev' && task.scope && task.scope.length ? ' · ' + task.scope.join(', ') : '');
			list.appendChild(li);
		});
	}

	// --- Ручная правка плана (п.23) ---
	function setPlanEditorOpen(open) {
		const editor = $('#vibewp-plan-editor');
		const list = $('#vibewp-plan-list');
		const actions = $('#vibewp-plan-actions');
		if (editor) editor.hidden = !open;
		if (list) list.hidden = !!open;
		if (actions && open) actions.hidden = true;
	}

	function openPlanEditor() {
		const plan = state.plan;
		const box = $('#vibewp-plan-editor-tasks');
		if (!plan || !plan.tasks || !plan.tasks.length || !box) return;
		box.innerHTML = '';
		(plan.tasks || []).forEach((task) => {
			box.appendChild(task.status === 'done' ? planDoneRow(task) : planEditRow(task));
		});
		setPlanEditorOpen(true);
	}

	function closePlanEditor() {
		setPlanEditorOpen(false);
		const p = state.plan;
		state.plan = null;
		renderPlan(p);
	}

	// Выполненный этап уже отразился на сайте — его только показываем.
	function planDoneRow(task) {
		const wrap = document.createElement('div');
		wrap.className = 'vw-plan-edit-task vw-plan-edit-task--done';
		const head = document.createElement('div');
		head.className = 'vw-plan-edit-head';
		head.textContent = String(task.title || '');
		wrap.appendChild(head);
		return wrap;
	}

	function planEditRow(task) {
		task = task || {};
		const wrap = document.createElement('div');
		wrap.className = 'vw-plan-edit-task';
		const head = document.createElement('div');
		head.className = 'vw-plan-edit-head';
		head.textContent = t('ui.planFieldTitle');
		const x = document.createElement('button');
		x.type = 'button';
		x.className = 'vw-plan-edit-x';
		x.title = t('ui.planRemove');
		x.textContent = '×';
		x.addEventListener('click', () => wrap.remove());
		head.appendChild(x);
		wrap.appendChild(head);
		wrap.appendChild(planField('vibewp-plan-f-title', task.title, t('ui.planFieldTitle')));
		wrap.appendChild(planField('vibewp-plan-f-scope', (task.scope || []).join(', '), t('ui.planFieldScope')));
		wrap.appendChild(planField('vibewp-plan-f-done', task.done_when, t('ui.planFieldDone')));
		return wrap;
	}

	function planField(cls, value, placeholder) {
		const el = document.createElement('input');
		el.type = 'text';
		el.className = cls;
		el.value = value == null ? '' : String(value);
		el.placeholder = placeholder;
		return el;
	}

	// Отправить будущие этапы на сервер: выполненные он сохраняет сам.
	function savePlanEdits() {
		if (!state.currentChatId) return;
		const rows = $$('#vibewp-plan-editor-tasks .vw-plan-edit-task:not(.vw-plan-edit-task--done)');
		if (!rows.length) {
			// Editor открыт, но строк нет — гонка с tick/renderPlan; не отправляем пустой массив.
			showError(new Error(t('svc.planInvalid')));
			return;
		}
		const tasks = rows.map((row) => ({
			title: ($('.vibewp-plan-f-title', row) || {}).value ? $('.vibewp-plan-f-title', row).value.trim() : '',
			scope: ($('.vibewp-plan-f-scope', row) || {}).value ? $('.vibewp-plan-f-scope', row).value.split(',').map((s) => s.trim()).filter(Boolean) : [],
			done_when: ($('.vibewp-plan-f-done', row) || {}).value ? $('.vibewp-plan-f-done', row).value.trim() : '',
		})).filter((task) => task.title && task.scope.length && task.done_when);
		if (!tasks.length) {
			showError(new Error(t('svc.planInvalid')));
			return;
		}
		api('vibecodewp_plan_update', { chat_id: state.currentChatId, tasks: JSON.stringify(tasks) }).then((d) => {
			closePlanEditor();
			renderPlan(d.plan);
		}).catch((e) => {
			appendMessage({ role: 'assistant', content: '⚠️ ' + e.message, meta: { error: true } });
		});
	}

	// Утвердить план: сервер активирует первый этап, клиент продолжает tick-цикл.
	function approvePlan() {
		if (!state.currentChatId) return;
		api('vibecodewp_plan_approve', { chat_id: state.currentChatId }).then((d) => {
			closePlanEditor();
			if (d.message_id && d.message_id > state.cursor) state.cursor = d.message_id;
			if (d.plan) renderPlan(d.plan);
			if (!d.already) appendMessage({ role: 'assistant', content: t('svc.planApproved'), meta: { plan: true } });
			beginTicking();
		}).catch(showError);
	}

	function openChat(id) {
		// Работающий прогон привязан к «текущему чату», а не к чату запуска:
		// переключение на ходу переписывало сообщения старого прогона в другой
		// чат и выглядело как тихая остановка (ручной приём 8095, чаты #2/#3).
		if (Number(id) !== Number(state.currentChatId) && !guardRunningRun()) return;
		state.currentChatId = id;
		hideStopBanner();
		loadQueue();
		refreshChats();
		refreshContextFiles();
		// loadChatCredits убран: стоимость показывается через баланс подписки.
		api('vibecodewp_chat_messages', { chat_id: id }).then((d) => {
			state.maxBackupId = d.max_backup_id || 0;
			$('#vibewp-chat-title').textContent = d.chat.title || t('ui.newChat');
			// Сначала обновить UI агента, потом рендерить сообщения (они используют currentTaskType).
			const meta = d.chat.meta ? JSON.parse(d.chat.meta) : {};
			const taskType = meta.task_type || 'auto';
			if (typeof updateAgentUI === 'function') updateAgentUI(taskType);
			renderMessages(d.messages);
			renderPlan(d.plan);
			toggleChatButtons(true);
			state.currentFavorite = parseInt(d.chat.is_favorite, 10) === 1;
			setFavoriteButton(state.currentFavorite);
			// Номер чата (водяной знак) и кнопки шапки: для архивного — «вернуть», иначе «архив».
			setChatWatermark(id);
			setChatArchivedUI(state.archived.some((c) => String(c.id) === String(id)));
			// Загрузить состояние контекста
			const ctxToggle = $('#vibewp-context-toggle');
			if (ctxToggle) ctxToggle.checked = meta.context_enabled !== false;
			// Песочница (общая, флаг per-chat): по умолчанию чат работает в бою.
			const sbxToggle = $('#vibewp-sandbox-toggle');
			state.sandboxEnabled = !!meta.sandbox_enabled;
			if (sbxToggle) sbxToggle.checked = state.sandboxEnabled;
			// Lite «Предпросмотр»: id тест-страницы лежит в meta чата — по нему рисуем
			// карточку (серая, пока страницы нет; цветная, когда создана).
			state.previewPageId = parseInt(meta.preview_page_id, 10) || 0;
			updateSandboxCard();
			// Режим «План» (п.23): ключ отсутствует — значит выбор ещё не делали.
			const planToggle = $('#vibewp-plan-toggle');
			state.planMode = !!meta.plan_mode;
			if (planToggle) planToggle.checked = state.planMode;
			// Автовыполнение: выбор пользователя хранится в meta.plan_auto.
			state.planAuto = !!meta.plan_auto;
			const planAutoToggle = $('#vibewp-plan-auto-toggle');
			if (planAutoToggle) planAutoToggle.checked = state.planAuto;
			focusInput();
		}).catch(showError);
	}

	function toggleChatButtons(on) {
		['#vibewp-btn-favorite', '#vibewp-btn-files', '#vibewp-btn-archive', '#vibewp-btn-restore', '#vibewp-btn-rename', '#vibewp-btn-delete'].forEach((s) => {
			const el = $(s);
			if (el) el.disabled = !on;
		});
	}

	// Переключение кнопок шапки под архивный/активный чат: архивному — «вернуть из
	// архива» (без архивации и без переименования), активному — «архивировать».
	function setChatArchivedUI(archived) {
		state.currentArchived = !!archived;
		const arch = $('#vibewp-btn-archive');
		const rest = $('#vibewp-btn-restore');
		const ren  = $('#vibewp-btn-rename');
		if (arch) arch.style.display = archived ? 'none' : '';
		if (rest) rest.style.display = archived ? '' : 'none';
		// Переименовать можно только текущий активный чат.
		if (ren) ren.disabled = archived || !state.currentChatId;
	}

	// Тема для оверлея, висящего на <body>. Переменные тем объявлены на .vibewp-wrap
	// (а «auto» — внутри @media prefers-color-scheme), до модалки они не доходят,
	// поэтому «auto» разбираем здесь же: иначе тёмная система получила бы светлое окно.
	function overlayTheme() {
		var wrap = document.querySelector('.vibewp-wrap');
		var theme = wrap ? (wrap.getAttribute('data-vibewp-theme') || 'light') : 'light';
		if ('auto' === theme) {
			var dark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
			theme = dark ? 'dark' : 'light';
		}
		return theme;
	}

	// --- Модалка с тарифами ---
	// Большая модалка с 4 тарифами (Free, Standard, Pro, Enterprise).
	// Заменяет старую компактную модалку во всех точках апселла.
	// --- Модалка песочницы (sandboxTZ.md) ---
	// Full-режим: SQLite-клон сайта + предпросмотр через одноразовый токен в iframe.
	// Доставка статического HTML — локальный admin-ajax (без выполнения PHP из снапшота).
	function openSandboxModal() {
		var overlay = document.createElement('div');
		overlay.className = 'vw-modal-overlay';
		overlay.setAttribute('data-vibewp-theme', overlayTheme());
		var boxSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>';
		var sbxTitleKey = 'modal.previewTitle';
		overlay.innerHTML =
			'<div class="vw-modal vw-sandbox-modal">' +
				'<div class="vw-modal-header">' +
					'<div class="vw-modal-icon">' + boxSvg + '</div>' +
					'<h3 class="vw-modal-title">' + gwEsc(t(sbxTitleKey)) + '</h3>' +
					'<button type="button" class="vw-modal-close" aria-label="' + gwEsc(t('modal.close')) + '">' +
						'<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>' +
					'</button>' +
				'</div>' +
				'<div class="vw-sandbox-body">' +
					'<pre class="vw-sandbox-status" id="vw-sandbox-status"></pre>' +
					'<div class="vw-sandbox-frame-wrap" id="vw-sandbox-frame-wrap" hidden>' +
						// allow-same-origin нужен, чтобы шрифты/CSS темы грузились с боевого
						// wp-content (иначе opaque-origin режет их по CORS). Скрипты в снимке
						// не нужны — блок-тема рендерится в статический HTML, а без allow-scripts
						// снимок физически не может вырваться из песочницы (warning Chromium гаснет).
						'<iframe id="vw-sandbox-frame" class="vw-sandbox-frame" title="preview" sandbox="allow-same-origin allow-forms allow-popups"></iframe>' +
					'</div>' +
					'<div class="vw-sandbox-note" id="vw-sandbox-note" hidden></div>' +
				'</div>' +
				'<div class="vw-sandbox-actions" id="vw-sandbox-actions"></div>' +
			'</div>';
		document.body.appendChild(overlay);

		var statusEl = overlay.querySelector('#vw-sandbox-status');
		var actionsEl = overlay.querySelector('#vw-sandbox-actions');
		var frameWrap = overlay.querySelector('#vw-sandbox-frame-wrap');
		var frameEl = overlay.querySelector('#vw-sandbox-frame');
		var noteEl = overlay.querySelector('#vw-sandbox-note');
		var st = null;

		function closeSandboxModal() {
			overlay.remove();
			document.removeEventListener('keydown', escHandler);
		}
		function escHandler(e) { if (e.key === 'Escape') closeSandboxModal(); }
		overlay.addEventListener('click', function(e) { if (e.target === overlay) closeSandboxModal(); });
		overlay.querySelector('.vw-modal-close').addEventListener('click', closeSandboxModal);
		document.addEventListener('keydown', escHandler);

		function note(msg) { noteEl.hidden = !msg; noteEl.textContent = msg || ''; }
		function busy(on) { actionsEl.querySelectorAll('button').forEach(function(b) { b.disabled = on; }); }
		function mkBtn(label, cls, fn, disabled) {
			var b = document.createElement('button');
			b.type = 'button';
			b.className = 'vw-btn ' + (cls || '');
			b.textContent = label;
			if (disabled) b.disabled = true;
			b.addEventListener('click', fn);
			return b;
		}
		function setActions(list) { actionsEl.innerHTML = ''; list.forEach(function(x) { actionsEl.appendChild(x); }); }

		function render() {
			var mode = (st && st.can && st.can.mode) || 'off';
			var active = !!(st && st.is_active);
			// Lite «Предпросмотр»: заголовок и наполнение модалки — про скрытую
			// тест-страницу, а не про SQLite-клон (его в Lite физически нет).
			if ('preview' === mode) {
				var titleEl = overlay.querySelector('.vw-modal-title');
				if (titleEl) titleEl.textContent = t('modal.previewTitle');
				var pv = st.preview || {};
				statusEl.textContent = t('modal.previewHint');
				var pacts = [];
				if (pv.page_id && pv.url) {
					var openBtn = mkBtn(t('modal.previewOpen'), 'vw-btn--primary', function() { window.open(pv.url, '_blank'); });
					pacts.push(openBtn);
					pacts.push(mkBtn(t('modal.previewDiscard'), 'vw-btn--danger', doPreviewDiscard, !state.sandboxEnabled));
				} else {
					pacts.push(mkBtn(t('modal.previewNoPage'), '', function() {}, true));
				}
				setActions(pacts);
				return;
			}
			// Человеческая метка режима: virtual — жёлтая деградация (exec отключён
			// хостингом), а не поломка; деталей добавляет строка reason из проба ниже.
			var modeLabel = 'virtual' === mode ? t('modal.sandboxModeVirtual') : mode;
			var lines = [ t('modal.sandboxMode') + ': ' + modeLabel ];
			if (st && st.can && st.can.reason) lines.push(st.can.reason);
			if (active && st.active) {
				var tb = st.active.tables || {};
				var rows = Object.keys(tb).map(function(k) { return k + ':' + tb[k]; }).join(', ');
				lines.push(t('modal.sandboxActive') + (rows ? ' (' + rows + ')' : ''));
			}
			if (active && st.diff && st.diff.length) lines.push(t('modal.sandboxDiff') + ': ' + st.diff.length);
			statusEl.textContent = lines.join('\n');

			var acts = [];
			// Создание/предпросмотр/перенос — только в full: provision требует SQLite-клон
			// и exec. В virtual кнопок нет — режим и причина описаны в статусе выше.
			if ('full' === mode) {
				if (!active) {
					acts.push(mkBtn(t('modal.sandboxProvision'), 'vw-btn--primary', doProvision));
				} else {
					acts.push(mkBtn(t('modal.sandboxPreview'), 'vw-btn--primary', doPreview));
					var n = (st.diff || []).length;
					acts.push(mkBtn(t('modal.sandboxPromote') + (n ? ' (' + n + ')' : ''), '', doPromote, !n));
					acts.push(mkBtn(t('modal.sandboxDiscard'), 'vw-btn--danger', doDiscard));
				}
			}
			setActions(acts);
		}

		function load() {
			statusEl.textContent = t('modal.sandboxLoading');
			// chat_id обязателен: в Lite preview_info (тест-страница) определяется per-chat.
			api('vibecodewp_sandbox_status', { chat_id: state.currentChatId || 0 }).then(function(d) { st = d; render(); })
				.catch(function(e) { statusEl.textContent = e.message || String(e); });
		}
		// Lite: удалить скрытую тест-страницу чата (в корзину). Флаг предпросмотра
		// снимается отдельным выключением тумблера — здесь только очистка страницы.
		function doPreviewDiscard() {
			if (!window.confirm(t('modal.previewDiscardConfirm'))) return;
			busy(true);
			api('vibecodewp_preview_discard', { chat_id: state.currentChatId || 0 }).then(function(d) {
				busy(false);
				note((d && d.trashed) ? t('modal.previewDiscarded') : t('modal.previewNoPage'));
				// Страница удалена — карточка предпросмотра снова серая.
				if (d && d.trashed) { state.previewPageId = 0; updateSandboxCard(); }
				return load();
			}).catch(function(e) { busy(false); note(e.message || String(e)); });
		}
		function doProvision() {
			busy(true); note(t('modal.sandboxProvisioning'));
			api('vibecodewp_sandbox_provision', {}).then(function(d) {
				note((d && d.nginx_notice) ? d.nginx_notice : '');
				return load();
			}).catch(function(e) { busy(false); note(e.message || String(e)); });
		}
		function doPreview() {
			busy(true); note(t('modal.sandboxRendering'));
			api('vibecodewp_sandbox_preview', { path: '/' }).then(function(d) {
				busy(false);
				if (d && d.url) { frameWrap.hidden = false; frameEl.src = d.url; note(t('modal.sandboxPreviewReady')); }
				else { note(t('modal.sandboxPreviewFailed')); }
			}).catch(function(e) { busy(false); note(e.message || String(e)); });
		}
		function doPromote() {
			busy(true); note(t('modal.sandboxPromoting'));
			api('vibecodewp_sandbox_promote', { chat_id: state.currentChatId || 0 }).then(function(d) {
				var n = (d && d.promoted && d.promoted.length) || 0;
				note(t('modal.sandboxPromoted', n));
				if (typeof refreshContextFiles === 'function') refreshContextFiles();
				return load();
			}).catch(function(e) { busy(false); note(e.message || String(e)); });
		}
		function doDiscard() {
			if (!window.confirm(t('modal.sandboxDiscardConfirm'))) return;
			busy(true);
			api('vibecodewp_sandbox_discard', {}).then(function() {
				frameWrap.hidden = true; frameEl.src = 'about:blank'; note(t('modal.sandboxDiscarded'));
				return load();
			}).catch(function(e) { busy(false); note(e.message || String(e)); });
		}

		load();
	}

	function showPricingModal() {
		var currentPlan = String((gw && gw.plan) || 'free').toLowerCase();
		var overlay = document.createElement('div');
		overlay.className = 'vw-modal-overlay';
		// Наследуем тему от основного контейнера.
		overlay.setAttribute('data-vibewp-theme', overlayTheme());

		// Подсветка текущего тарифа.
		function cardClass(slug) {
			var base = 'vw-pricing-card vw-pricing-card--' + slug;
			if (slug === 'business') base += ' vw-pricing-card--popular';
			return base;
		}
		function ctaBtn(slug, label) {
			if (slug === currentPlan) {
				return '<button class="vw-pricing-cta vw-pricing-cta--current" disabled>' + gwEsc(t('modal.pricingCurrentPlan')) + '</button>';
			}
			// Free не покупается — он выдаётся при регистрации, поэтому кнопки оплаты тут нет.
			if ('free' === slug) {
				return '<div class="vw-pricing-cta vw-pricing-cta--current">' + gwEsc(t('modal.pricingFreeNote')) + '</div>';
			}
			return '<button class="vw-pricing-cta vw-pricing-cta--primary" data-plan="' + slug + '">' + gwEsc(label) + '</button>';
		}
		function checkYes() {
			return '<span class="vw-pricing-feature-icon vw-pricing-feature-icon--yes"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"></polyline></svg></span>';
		}
		function crossNo() {
			return '<span class="vw-pricing-feature-icon vw-pricing-feature-icon--no"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg></span>';
		}
		function featureRow(label, value, icon) {
			var valHtml = icon ? icon : gwEsc(String(value));
			return '<li class="vw-pricing-feature">' +
				'<span class="vw-pricing-feature-label">' + (icon ? '' : checkYes()) + gwEsc(label) + '</span>' +
				'<span class="vw-pricing-feature-value">' + valHtml + '</span>' +
				'</li>';
		}
		function featureRowLabelOnly(label, valueHtml) {
			return '<li class="vw-pricing-feature">' +
				'<span class="vw-pricing-feature-label">' + gwEsc(label) + '</span>' +
				'<span class="vw-pricing-feature-value">' + valueHtml + '</span>' +
				'</li>';
		}

		var selectLabel = t('modal.pricingSelectPlan');
		// Подпись у цены: тарифы продаются помесячно (annual в реестре цен ещё нет),
		// поэтому «/ мес» — иначе карточка обещала бы месячную цену за год.
		var monthLabel = t('modal.pricingMonth');
		var unlimited = t('modal.featureUnlimited');

	// Матрица возможностей на карточках. В Lite карточки показывают только
	// квоты (кредиты/сайты/шаги/дневные запросы): режимы, уровни детализации
	// и функции в Lite одинаковы на всех тарифах, поэтому матрица лишь
	// намекала бы на замки, которых нет (руководство 5). Полная матрица
	// остаётся в Pro-артефакте — регион маркера FreeLock.
	var freeMatrix = '';
	var stdMatrix = '';
	var bizMatrix = '';
	var entMatrix = '';

		// Карточки тарифов.
		var cardsHtml = '';
		// FREE
		cardsHtml += '<div class="' + cardClass('free') + '">' +
			'<div class="vw-pricing-plan-name">Free</div>' +
			'<div class="vw-pricing-price"><span class="vw-pricing-price-amount">$0</span><span class="vw-pricing-price-period">/ ' + gwEsc(monthLabel) + '</span></div>' +
			'<div class="vw-pricing-desc">' + gwEsc(t('modal.pricingFreeDesc')) + '</div>' +
			ctaBtn('free', selectLabel) +
			'<ul class="vw-pricing-features">' +
				featureRow(t('modal.featureCredits'), '100') +
				featureRow(t('modal.featureSites'), '1') +
				featureRow(t('modal.featureSteps'), '15') +
				featureRow(t('modal.featureDailyRequests'), '20') +
				freeMatrix +
			'</ul></div>';
		// STANDARD
		cardsHtml += '<div class="' + cardClass('standard') + '">' +
			'<div class="vw-pricing-plan-name">Standard</div>' +
			'<div class="vw-pricing-price"><span class="vw-pricing-price-amount">$14.99</span><span class="vw-pricing-price-period">/ ' + gwEsc(monthLabel) + '</span></div>' +
			'<div class="vw-pricing-desc">' + gwEsc(t('modal.pricingStandardDesc')) + '</div>' +
			ctaBtn('standard', selectLabel) +
			'<ul class="vw-pricing-features">' +
				featureRow(t('modal.featureCredits'), '500') +
				featureRow(t('modal.featureSites'), '1') +
				featureRow(t('modal.featureSteps'), '25') +
				featureRow(t('modal.featureDailyRequests'), unlimited) +
				stdMatrix +
			'</ul></div>';
		// BUSINESS
		cardsHtml += '<div class="' + cardClass('business') + '">' +
			'<div class="vw-pricing-popular-badge">' +
				'<svg viewBox="0 0 24 24" fill="currentColor"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon></svg>' +
				gwEsc(t('modal.pricingPopular')) +
			'</div>' +
			'<div class="vw-pricing-plan-name">Business</div>' +
			'<div class="vw-pricing-price"><span class="vw-pricing-price-amount">$39.99</span><span class="vw-pricing-price-period">/ ' + gwEsc(monthLabel) + '</span></div>' +
			'<div class="vw-pricing-value-badge">' + gwEsc(t('modal.pricingBadgeX4')) + '</div>' +
			'<div class="vw-pricing-desc">' + gwEsc(t('modal.pricingBusinessDesc')) + '</div>' +
			ctaBtn('business', selectLabel) +
			'<ul class="vw-pricing-features">' +
				featureRow(t('modal.featureCredits'), '2000') +
				featureRow(t('modal.featureSites'), '3') +
				featureRow(t('modal.featureSteps'), '35') +
				featureRow(t('modal.featureDailyRequests'), unlimited) +
				bizMatrix +
			'</ul></div>';
		// ENTERPRISE
		cardsHtml += '<div class="' + cardClass('enterprise') + '">' +
			'<div class="vw-pricing-plan-name">Enterprise</div>' +
			'<div class="vw-pricing-price"><span class="vw-pricing-price-amount">$89.99</span><span class="vw-pricing-price-period">/ ' + gwEsc(monthLabel) + '</span></div>' +
			'<div class="vw-pricing-value-badge vw-pricing-value-badge--gold">' + gwEsc(t('modal.pricingBadgeX12')) + '</div>' +
			'<div class="vw-pricing-desc">' + gwEsc(t('modal.pricingEnterpriseDesc')) + '</div>' +
			ctaBtn('enterprise', selectLabel) +
			'<ul class="vw-pricing-features">' +
				featureRow(t('modal.featureCredits'), '6000') +
				featureRow(t('modal.featureSites'), '10') +
				featureRow(t('modal.featureSteps'), '50') +
				featureRow(t('modal.featureDailyRequests'), unlimited) +
				entMatrix +
			'</ul></div>';

		// Footer.
		function footerItem(iconSvg, title, desc) {
			return '<div class="vw-pricing-footer-item">' +
				'<div class="vw-pricing-footer-icon">' + iconSvg + '</div>' +
				'<div class="vw-pricing-footer-content"><h4>' + gwEsc(title) + '</h4><p>' + gwEsc(desc) + '</p></div>' +
				'</div>';
		}
		var boltSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"></polygon></svg>';
		var shieldSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg>';
		var chatSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>';
		var refreshSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="23 4 23 10 17 10"></polyline><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"></path></svg>';
		var footerHtml = '<div class="vw-pricing-footer">' +
			footerItem(boltSvg, t('modal.footerQuickStart'), t('modal.footerQuickStartDesc')) +
			footerItem(shieldSvg, t('modal.footerSecure'), t('modal.footerSecureDesc')) +
			footerItem(chatSvg, t('modal.footerSupport'), t('modal.footerSupportDesc')) +
			footerItem(refreshSvg, t('modal.footerFlexible'), t('modal.footerFlexibleDesc')) +
			'</div>';

		overlay.innerHTML = '<div class="vw-modal vw-pricing-modal">' +
			'<div class="vw-pricing-header">' +
				'<div class="vw-pricing-header-icon">' + boltSvg + '</div>' +
				'<div class="vw-pricing-header-content">' +
					'<h2>' + gwEsc(t('modal.pricingTitle')) + '</h2>' +
					'<p>' + gwEsc(t('modal.pricingSubtitle')) + '</p>' +
				'</div>' +
				'<button type="button" class="vw-pricing-close" aria-label="Close">' +
					'<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">' +
						'<line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line>' +
					'</svg>' +
				'</button>' +
			'</div>' +
			'<div class="vw-pricing-body"><div class="vw-pricing-cards">' + cardsHtml + '</div></div>' +
			footerHtml +
			'</div>';
		document.body.appendChild(overlay);

		// Закрытие.
		function closePricingModal() {
			overlay.remove();
			document.removeEventListener('keydown', escHandler);
		}
		function escHandler(e) { if (e.key === 'Escape') closePricingModal(); }
		overlay.addEventListener('click', function(e) { if (e.target === overlay) closePricingModal(); });
		overlay.querySelector('.vw-pricing-close').addEventListener('click', closePricingModal);

		// Кнопки выбора тарифа: после тарифа человек выбирает ещё и способ оплаты.
		overlay.querySelectorAll('.vw-pricing-cta[data-plan]').forEach(function(btn) {
			btn.addEventListener('click', function() {
				var plan = btn.dataset.plan;
				if (!plan || 'free' === plan || plan === currentPlan) return;
				closePricingModal();
				showCheckoutModal(plan);
			});
		});
		document.addEventListener('keydown', escHandler);
	}

	// --- Модалка способа оплаты ---
	// Тариф выбран, остаётся выбрать платёжный сервис: Stripe — карты всего мира,
	// ЮKassa/Робокасса — СНГ. Вторую карточку показываем сразу (с пометкой «скоро»),
	// чтобы выбор был виден заранее, а не появлялся вместе с подключением.
	function showCheckoutModal(plan) {
		var overlay = document.createElement('div');
		overlay.className = 'vw-modal-overlay';
		overlay.setAttribute('data-vibewp-theme', overlayTheme());
		var planName = plan.charAt(0).toUpperCase() + plan.slice(1);
		var busy = false;

		function methodCard(provider, title, desc, disabled) {
			return '<button type="button" class="vw-checkout-method' + (disabled ? ' vw-checkout-method--off' : '') + '"' +
				'data-provider="' + provider + '"' + (disabled ? ' disabled' : '') + '>' +
				'<span class="vw-checkout-method-name">' + gwEsc(title) + '</span>' +
				'<span class="vw-checkout-method-desc">' + gwEsc(desc) + '</span>' +
				(disabled ? '<span class="vw-checkout-method-badge">' + gwEsc(t('modal.paySoon')) + '</span>' : '') +
				'</button>';
		}

		overlay.innerHTML = '<div class="vw-modal vw-checkout-modal">' +
			'<div class="vw-modal-header">' +
				'<div class="vw-modal-icon">💳</div>' +
				'<h3 class="vw-modal-title">' + gwEsc(t('modal.payTitle', planName)) + '</h3>' +
				'<button type="button" class="vw-modal-close" aria-label="' + gwEsc(t('modal.close')) + '">' +
					'<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">' +
						'<line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line>' +
					'</svg>' +
				'</button>' +
			'</div>' +
			'<div class="vw-modal-body">' +
				'<p>' + gwEsc(t('modal.paySubtitle')) + '</p>' +
				'<div class="vw-checkout-methods">' +
					methodCard('stripe', t('modal.payStripeTitle'), t('modal.payStripeDesc'), false) +
					methodCard('cis', t('modal.payCisTitle'), t('modal.payCisDesc'), true) +
				'</div>' +
				'<div class="vw-checkout-error" hidden></div>' +
			'</div>' +
			'<div class="vw-modal-footer">' +
				'<button type="button" class="vw-modal-btn vw-modal-btn--secondary">' + gwEsc(t('modal.payBack')) + '</button>' +
			'</div>' +
			'</div>';
		document.body.appendChild(overlay);

		function closeCheckoutModal() {
			overlay.remove();
			document.removeEventListener('keydown', escHandler);
		}
		function escHandler(e) { if ('Escape' === e.key) closeCheckoutModal(); }
		overlay.addEventListener('click', function(e) { if (e.target === overlay) closeCheckoutModal(); });
		overlay.querySelector('.vw-modal-close').addEventListener('click', closeCheckoutModal);
		overlay.querySelector('.vw-modal-btn--secondary').addEventListener('click', function() {
			closeCheckoutModal();
			showPricingModal();
		});

		function showPayError(message) {
			var box = overlay.querySelector('.vw-checkout-error');
			if (!box) return;
			box.textContent = message;
			box.hidden = false;
		}

		overlay.querySelector('.vw-checkout-method[data-provider="stripe"]').addEventListener('click', function() {
			if (busy) return; // двойной клик = вторая сессия в Stripe
			busy = true;
			showPayError('');
			this.querySelector('.vw-checkout-method-name').textContent = t('modal.payLoading');
			// Вкладку открываем СРАЗУ (внутри обработчика клика): позже браузер
			// считает её всплывающей и заблокирует.
			var tab = null;
			try { tab = window.open('', '_blank'); } catch (e) { tab = null; }
			api('vibecodewp_billing_checkout', { plan: plan, interval: 'monthly' }).then(function(d) {
				if (!d || !d.url) throw new Error(t('svc.gw.badResponse'));
				if (tab && tab.location) { tab.location.href = d.url; closeCheckoutModal(); gwWatchActivation(); return; }
				// Браузер заблокировал вкладку — идём в этой же: потерять черновик
				// хуже, чем не дать заплатить.
				window.location.href = d.url;
			}).catch(function(err) {
				busy = false;
				if (tab) { try { tab.close(); } catch (e) {} }
				// Вернуть карточке её заголовок: иначе после ошибки там навечно
				// остаётся «Открываем…», и непонятно, что можно нажать заново.
				this.querySelector('.vw-checkout-method-name').textContent = t('modal.payStripeTitle');
				showPayError(err && err.message ? err.message : t('svc.gw.badResponse'));
			}.bind(this));
		});
		document.addEventListener('keydown', escHandler);
	}

	// Глобальный доступ — inline-скрипты в settings-page.php тоже вызывают showUpgradeModal().
	window.showPricingModal = showPricingModal;

	// Единый построитель инфо-окна (используется только для Enterprise-бейджа).
	function showPlanModal(opts) {
		opts = opts || {};
		var showFeatures = opts.features !== false;
		// Списка фич по умолчанию нет: все точки вызова передают свои строки
		// или features:false (Enterprise-бейдж) — легаси-набор с BYOK удалён.
		var features = Array.isArray(opts.features) ? opts.features : [];
		var price = opts.price || t('modal.priceStandard');
		var later = opts.laterLabel || t('modal.later');
		var overlay = document.createElement('div');
		overlay.className = 'vw-modal-overlay';
		// Тема оверлею ставится явно, как в showPricingModal: окно висит на <body>,
		// где переменных .vibewp-wrap нет, а override `.vw-modal-overlay[data-vibewp-theme="dark"] .vw-modal`
		// без этого атрибута не срабатывает — Enterprise-окно выходило прозрачным.
		overlay.setAttribute('data-vibewp-theme', overlayTheme());
		overlay.innerHTML = '' +
			'<div class="vw-modal vw-modal--narrow">' +
				'<div class="vw-modal-header">' +
					'<div class="vw-modal-icon">' + (opts.icon || '🔒') + '</div>' +
					'<h3 class="vw-modal-title">' + gwEsc(opts.title || '') + '</h3>' +
					'<button type="button" class="vw-modal-close" aria-label="' + gwEsc(t('modal.close')) + '">' +
						'<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">' +
							'<line x1="18" y1="6" x2="6" y2="18"></line>' +
							'<line x1="6" y1="6" x2="18" y2="18"></line>' +
						'</svg>' +
					'</button>' +
				'</div>' +
				'<div class="vw-modal-body">' +
					'<p>' + gwEsc(opts.desc || '') + '</p>' +
					(showFeatures
						? '<div class="vw-modal-features">' +
							'<div class="vw-modal-price">' + gwEsc(price) + '</div>' +
							'<ul>' + features.map(function(f) { return '<li>' + gwEsc(f) + '</li>'; }).join('') + '</ul>' +
						'</div>'
						: '') +
				'</div>' +
				'<div class="vw-modal-footer">' +
					'<button type="button" class="vw-modal-btn vw-modal-btn--secondary">' + gwEsc(later) + '</button>' +
				'</div>' +
			'</div>';
		document.body.appendChild(overlay);

		function escHandler(e) { if (e.key === 'Escape') closePlanModal(); }
		function closePlanModal() {
			overlay.remove();
			document.removeEventListener('keydown', escHandler);
		}
		overlay.addEventListener('click', function(e) { if (e.target === overlay) closePlanModal(); });
		overlay.querySelectorAll('.vw-modal-close, .vw-modal-btn--secondary').forEach(function(btn) {
			btn.addEventListener('click', closePlanModal);
		});
		document.addEventListener('keydown', escHandler);
	}

	// Клик по плашке тарифа у лого. Enterprise — инфо-окно, все остальные —
	// большая модалка с тарифами (апселл на следующий уровень).
	function showPlanBadgeModal(e) {
		var badge = (e && e.currentTarget) || $('#vibewp-plan-badge');
		var label = ((badge && badge.textContent) || '').trim() || (gw && gw.planLabel) || 'Free';
		var m = badge ? /\bvibewp-badge-plan--([a-z-]+)/.exec(badge.className) : null;
		var slug = m ? m[1] : String((gw && gw.plan) || 'free').toLowerCase();
		if (slug === 'enterprise') {
			showPlanModal({
				icon: '✅',
				title: t('modal.yourPlanTitle', label),
				desc: t('modal.planActiveDesc'),
				features: false,
				cta: false,
				laterLabel: t('modal.close'),
			});
			return;
		}
		showPricingModal();
	}

	// Общее окно «фича доступна в платных тарифах» → большая модалка.
	function showUpgradeModal() {
		showPricingModal();
	}
	window.showUpgradeModal = showUpgradeModal;

	// Заблокированный режим работы (Fast/Auto/Deep) → большая модалка.
	function showModeLockedModal(modeLabel) {
		showPricingModal();
	}

	// Лимит активных чатов на Free → большая модалка.
	function showChatLimitModal(limit) {
		showPricingModal();
	}

	// --- Создание чата ---
	// Лимит активных чатов — только Pro: сборка Lite вырезает тарифную ветку ниже
	// целиком, потому что число локальных чатов — встроенная функция плагина, а не
	// учёт внешнего сервиса (письмо wp.org, guideline 5). Сервер Lite тоже отдаёт 0
	// (VibeWP_Gateway::chat_limit), так что ни одна из веток не может разойтись.
	function chatLimit() {
		if (!gw) return 0;
		let l = 0;
		return l > 0 ? l : 0;
	}

	// Проверить лимит до запроса: true — создавать можно, иначе уже показана модалка.
	function checkChatLimit() {
		const limit = chatLimit();
		if (limit > 0 && (state.active || []).length >= limit) {
			showChatLimitModal(limit);
			return false;
		}
		return true;
	}

	// Единая точка создания чата: тарифный гейт проверяем и локально, и по ответу
	// сервера (код chat_limit_reached) — иначе лимит обходится второй вкладкой.
	// Ошибка с флагом chatLimit означает «модалка уже показана», showError не нужен.
	function createChat() {
		if (!checkChatLimit()) {
			const blocked = new Error(t('svc.chatLimitReached', chatLimit()));
			blocked.chatLimit = true;
			return Promise.reject(blocked);
		}
		// Заголовок оставляем пустым: подпись «Новый чат» подставляется при выводе
		// (ui.newChat), поэтому не зависит от языка в момент создания.
		return api('vibecodewp_chat_create', { title: '' }).catch((e) => {
			if (e && e.code === 'chat_limit_reached') {
				refreshChats();
				showChatLimitModal((e.data && e.data.limit) || chatLimit());
				const blocked = new Error(e.message);
				blocked.chatLimit = true;
				throw blocked;
			}
			throw e;
		});
	}

	function newChat() {
		// Тот же запрет, что и при смене чата: создание нового во время прогона
		// переключает фокус и «гасит» работающий агент без слов.
		if (!guardRunningRun()) return;
		// Лимит чатов для Free-плана.
		createChat().then((d) => {
			return refreshChats().then(() => openChat(d.id));
		}).catch((e) => { if (!e.chatLimit) showError(e); });
	}

	// --- Отправка сообщения ---
	// Если агент занят (state.sending) — сообщение уходит в очередь и будет
	// отправлено автоматически после штатного завершения текущего запуска.
	function send() {
		const input = $('#vibewp-input');
		const text = input.value.trim();
		const attachments = pendingAttachments.slice(); // Копия текущих вложений.
		if (!text && attachments.length === 0) return;
		input.value = '';
		pendingAttachments.length = 0; // Очищаем список после отправки.
		renderAttachmentPreview();
		if (state.sending) {
			enqueue(text, attachments);
			return;
		}
		sendText(text, attachments);
	}

	// Отправить текст как новый запуск (или в очередь, если агент занят).
	function sendText(text, attachments = []) {
		text = String(text || '').trim();
		if (!text && attachments.length === 0) return;
		if (state.sending) { enqueue(text, attachments); return; }
		if (!state.currentChatId) {
			// Создаём чат на лету (сентинел заголовка — см. newChat).
			createChat().then((d) => {
				state.currentChatId = d.id;
				return refreshChats().then(() => startRun(text, attachments));
			}).catch((e) => {
				if (!e.chatLimit) { showError(e); return; }
				// Чат создать нельзя (модалка тарифов показана) — возвращаем текст
				// пользователю, чтобы он не потерял сформулированную задачу.
				const input = $('#vibewp-input');
				if (input && !input.value && text) input.value = text;
			});
			return;
		}
		startRun(text, attachments);
	}

	// Старт одного запуска: сохраняем сообщение и запускаем tick-цикл.
	function startRun(text, attachments = []) {
		state.sending = true;
		state.stopping = false;
		// Новый пользовательский промпт = новый run_id. Шлюз по нему считает
		// «запросы в сутки»: без run_id запрос вообще не попадает в счётчик.
		state.runId = generateRunId();
		hideStopBanner();
		setSendingUI(true);
		// Бабли отправленного сообщения рисуется сразу, до ответа сервера: скрепку
		// с полным именем файла показываем тут же, а не после перезагрузки чата.
		// data_url (base64 картинки) в DOM не тащим — для подписи нужно только имя.
		appendMessage({
			role: 'user',
			content: text,
			meta: attachments.length
				? { attachments: attachments.map((a) => ({ type: a.type, name: a.name, original_name: a.original_name })) }
				: {},
		});
		const processing = showProcessing();

		// Шаг 1: быстро сохраняем сообщение.
		const payload = { chat_id: state.currentChatId, message: text, run_id: state.runId };
		if (attachments.length > 0) {
			payload.attachments = JSON.stringify(attachments);
			console.log('[VibeCodeWP] Sending attachments:', payload.attachments); // Отладка
		}
		console.log('[VibeCodeWP] Payload:', payload); // Отладка
		api('vibecodewp_send', payload).then((d) => {
			state.cursor = d.message_id || 0;
			// Граница «текущего запуска» для точечного отката безопасным стопом.
			state.runBaseBackupId = (typeof d.base_backup_id !== 'undefined') ? d.base_backup_id : 0;

			// LLM-автозаголовок: если бэкенд переименовал чат — обновляем шапку и сайдбар.
			if (d.title) {
				const head = $('#vibewp-chat-title');
				if (head) head.textContent = d.title;
				refreshChats();
			}

			// Чёрная зона — отказ без старта цикла (start() уже вернул реплику агента).
			if (d.zone === 'black') {
				(d.new_messages || []).filter((x) => x.role === 'assistant').forEach(appendMessage);
				processing.remove();
				endRun();
				refreshChats();
				return;
			}

			// Серая зона — модалка подтверждения, цикл стартует только после «Да».
			if (d.needs_confirmation) {
				processing.remove();
				endRun();
				openGrayModal(d.risk_note || t('ui.grayDefault'));
				return;
			}

			if (d.plan) renderPlan(d.plan);

			// План собрать не удалось — запуск не стартует (п.23).
			if (d.plan_failed) {
				processing.remove();
				endRun();
				appendMessage({ role: 'assistant', content: '⚠️ ' + t('ui.planFailed'), meta: { error: true } });
				return;
			}

			// Фаза планирования: показываем сводку и ждём утверждения пользователем.
			if (d.awaiting_plan_approval) {
				(d.new_messages || []).filter((x) => x.role === 'assistant').forEach(appendMessage);
				processing.remove();
				endRun();
				return;
			}

			// Шаг 2+: выкачиваем процесс по чуть-чуть.
			// Возобновление плана («продолжай» внутри этапа или вместо кнопки
			// «Утвердить») — реплику агента из start() показываем сразу, до цикла.
			(d.new_messages || []).filter((x) => x.role === 'assistant').forEach(appendMessage);
			tickLoop(processing);
		}).catch((e) => {
			processing.remove();
			endRun();
			showError(e);
			appendMessage({ role: 'assistant', content: '⚠️ ' + e.message, meta: { error: true } });
			// Ошибка могла быть тарифной: блокировку шлюза сервер уже запомнил,
			// забираем её в баннер без перезагрузки страницы.
			refreshGwStatus();
		});
	}

	// Запустить tick-цикл (после отправки и после подтверждения серой зоны).
	function beginTicking() {
		if (state.sending) return;
		state.sending = true;
		state.stopping = false;
		// run_id принадлежит промпту, а не циклу: возобновление того же промпта
		// (утверждение плана, подтверждение серой зоны) идёт под тем же id, иначе
		// шлюз засчитал бы один промпт как два дневных запроса.
		if (!state.runId) state.runId = generateRunId();
		setSendingUI(true);
		tickLoop(showProcessing());
	}

	// Генерация UUID v4 для run_id.
	function generateRunId() {
		return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
			const r = Math.random() * 16 | 0;
			const v = c === 'x' ? r : (r & 0x3 | 0x8);
			return v.toString(16);
		});
	}

	function tickLoop(processing) {
		if (!state.sending) { processing.remove(); return; }
		// Безопасный стоп: остановка запрошена — новый шаг НЕ начинаем, завершаем
		// запуск (текущий атомарный шаг «ход LLM + его инструменты» уже доделан).
		if (state.stopping) { finalizeStop(processing); return; }
		api('vibecodewp_tick', { chat_id: state.currentChatId, cursor: state.cursor, run_id: state.runId }).then((d) => {
			applyTickResult(d, processing);
		}).catch((e) => {
			processing.remove();
			endRun();
			showError(e);
			appendMessage({ role: 'assistant', content: '⚠️ ' + e.message, meta: { error: true } });
			// Ошибка могла быть тарифной: блокировку шлюза сервер уже запомнил,
			// забираем её в баннер без перезагрузки страницы.
			refreshGwStatus();
		});
	}

	// Точечно заменить уже отрисованную строку сообщения по его id.
	// Используется завершением «look»: pending-карточка шага перезаписывается на
	// сервере тем же id, поэтому обычным путём (new_messages) она не приходит.
	function replaceMessageRow(m) {
		if (!m || !m.id) return;
		// Живой сегмент этапа хранит свои сообщения: без обновления копии при
		// сворачивании («Выполнено N шагов») из state.live вышел бы старый pending.
		if (state.live && Array.isArray(state.live.msgs)) {
			const at = state.live.msgs.findIndex((x) => String(x.id) === String(m.id));
			if (at >= 0) state.live.msgs[at] = m;
		}
		const old = document.querySelector('#vibewp-messages [data-mid="' + m.id + '"]');
		if (!old) return;
		const fresh = renderMessage(m);
		if (fresh) old.replaceWith(fresh);
		else old.remove();
		scrollBottom();
	}

	// Обработка результата шага — общая для vibecodewp_tick и vibecodewp_capture:
	// захват скриншота возвращается в тот же цикл, не дублируя логику финала.
	function applyTickResult(d, processing) {
		// Повторный POST захвата без ожидающего скриншота (гонка/дубль) — просто крутим дальше.
		if (d.stale_capture) { setTimeout(() => tickLoop(processing), 300); return; }
		if (d.awaiting_confirmation) {
			processing.remove();
			endRun();
			return;
		}
		(d.new_messages || []).forEach(appendMessage);
		if (typeof d.cursor === 'number' && d.cursor > state.cursor) state.cursor = d.cursor;
		// Пауза по бюджету шагов: текущий run_id исчерпан, и возобновление этого же
		// промпта под ним (утверждение плана, подтверждение серой зоны) упёрлось бы
		// в отказ шлюза сразу. Ротируем id — следующий прогон стартует со свежим
		// бюджетом, а дневной счётчик не страдает: промпт уже засчитан один раз.
		if (d.steps_limit_reached) state.runId = generateRunId();
		// Стоп запрошен во время шага — завершаем после его окончания (безопасно).
		if (state.stopping) { finalizeStop(processing); return; }
		if (d.plan) renderPlan(d.plan);
		// «Глаза»: агент вызвал look — снимаем скриншот в скрытом iframe и возвращаем
		// его серверу (fast: картинка в контекст; deep: ревью слотом Flash).
		if (d.awaiting_capture) {
			const cap = d.capture || {};
			const ptext = processing.querySelector('.vibewp-processing-text');
			if (ptext) ptext.textContent = t('ui.lookCapturing');
			$('#vibewp-messages').appendChild(processing);
			scrollBottom();
			captureScreenshot(cap.url || '/', cap.width || 1440, cap.selector || '').then((shot) => {
				if (ptext) ptext.textContent = t('ui.lookCaptured');
				// Честная мета кадра: сервер обязан знать, что именно попало в снимок
				// и нашлась ли цель. Без этого агент гадает и жжёт бюджет (чат 1540).
				const payload = { chat_id: state.currentChatId, run_id: state.runId, capture_meta: JSON.stringify(shot.meta || {}) };
				if (shot.dataUrl) payload.capture = shot.dataUrl;
				else payload.capture_error = String((shot.meta && shot.meta.error) || 'capture');
				return api('vibecodewp_capture', payload);
			}).catch((err) => {
				// Честная ошибка захвата: агент получит capture_failed и продолжит сам.
				return api('vibecodewp_capture', { chat_id: state.currentChatId, run_id: state.runId, capture_error: String((err && err.message) || err || 'capture') });
			}).then((d2) => {
				if (!state.sending) { processing.remove(); return; }
				// Захваченный шаг был перезаписан на сервере под тем же id и поэтому
				// не приходит в new_messages: меняем его карточку точечно, иначе
				// строка «ожидает скриншот» висела бы до перезагрузки чата.
				if (d2 && d2.resolved_message) replaceMessageRow(d2.resolved_message);
				if (state.stopping) { finalizeStop(processing); return; }
				applyTickResult(d2, processing);
			}).catch((e) => {
				processing.remove();
				endRun();
				showError(e);
				appendMessage({ role: 'assistant', content: '⚠️ ' + e.message, meta: { error: true } });
				refreshGwStatus();
			});
			return;
		}
		if (d.done) {
			processing.remove();
			endRun();
			if (typeof d.max_backup_id !== 'undefined') state.maxBackupId = d.max_backup_id;
			// План закрыт ⇒ сервер снял режим «План»/«Автовыполнение». Гасим тумблеры
			// живьём (без переоткрытия чата), чтобы пользователь видел: follow-up'и пойдут
			// напрямую. Тост — только на реальном переходе «вкл → выкл», не на каждом done.
			const wasPlanMode = state.planMode;
			if (typeof d.plan_mode !== 'undefined') {
				state.planMode = !!d.plan_mode;
				const pt = $('#vibewp-plan-toggle');
				if (pt) pt.checked = state.planMode;
			}
			if (typeof d.plan_auto !== 'undefined') {
				state.planAuto = !!d.plan_auto;
				const at = $('#vibewp-plan-auto-toggle');
				if (at) at.checked = state.planAuto;
			}
			if (wasPlanMode && !state.planMode) vwToast(t('ui.planModeAutoOff'), 'ok');
			// renderRunSummary/loadChatCredits убраны: стоимость показывается только через баланс подписки (renderGwBalance).
			refreshChats();
			refreshContextFiles();
			refreshGwStatus();        // остаток подписки: транспорт записал его из ответа шлюза
			if (d.error) showError(d.error);
			// п.73: дневной лимит — жёсткий блок, но без баннера; сразу открываем модалку тарифов.
			if (d.error_code === 'daily_requests_exceeded') showUpgradeModal();
			// Штатное завершение — отправить следующее сообщение из очереди.
			maybeSendNext();
		} else {
			const ptext = processing.querySelector('.vibewp-processing-text');
			if (ptext) ptext.textContent = t('ui.stepWorking', (d.steps || '?'));
			$('#vibewp-messages').appendChild(processing);
			scrollBottom();
			setTimeout(() => tickLoop(processing), 300);
		}
	}

	// Бюджет снимка «look»: data URL должен остаться в пределах, которые шлюз и
	// провайдер принимают без 502 (инцидент чатов #1251/#1264 — 748 КБ base64
	// ронял запрос). Плюс потолок высоты: страница в 4500 px даёт картинку,
	// которую уже не прочитать, но которая дорого стоит в каждом запросе.
	const LOOK_IMAGE_MAX_BYTES = 128 * 1024;
	const LOOK_CAPTURE_MAX_HEIGHT = 2400;
	// Потолок одного региона (цель по селектору/якорю): выше — нечитаемо и дорого.
	const LOOK_REGION_MAX_HEIGHT = 1800;
	// Предел прогрева скроллом. Раньше прогрев останавливался на 2400 px, поэтому
	// ленивые блоки ниже никогда не грузились и цель снималась пустым местом.
	const LOOK_WARMUP_MAX_HEIGHT = 12000;

	const lookPause = (ms) => new Promise((res) => setTimeout(res, ms));

	// «Глаза»: скриншот страницы скрытым same-origin iframe.
	// Загрузка → шрифты → пауза 800 мс → прогрев скроллом (ленивые блоки) →
	// html2canvas → canvas → JPEG в пределах бюджета (см. LOOK_IMAGE_MAX_BYTES).
	// 30 с таймаута — честная ошибка захвата, цикл агента не встаёт.
	//
	// selector (или #якорь в URL) снимает НЕ верх страницы, а конкретную область:
	// без этого агент физически не видит ничего ниже первых 2400 px и тратит весь
	// бюджет снимков впустую (чат 1540: шесть кадров, таблица так и не попала в кадр).
	// Резолвим { dataUrl, meta } — meta всегда honest: что искали, нашли ли,
	// какой регион попал в кадр и обрезан ли он.
	function captureScreenshot(url, width, selector) {
		const iframe = document.createElement('iframe');
		iframe.setAttribute('aria-hidden', 'true');
		iframe.src = url;
		// Не display:none и не visibility:hidden — иначе внутри iframe нет layout'а,
		// а drawImage(svg) на canvas вернёт пустоту. Прячем за левый край экрана.
		Object.assign(iframe.style, {
			position: 'fixed',
			left: '-10000px',
			top: '0',
			width: width + 'px',
			height: '800px',
			border: '0',
			pointerEvents: 'none',
		});
		document.body.appendChild(iframe);

		return new Promise((resolve) => {
			let settled = false;
			const meta = {
				mode: 'page', selector: String(selector || ''), fragment: '', wanted: '',
				found: false, region: null, page_height: 0, viewport_width: width,
				truncated: false, error: '', phase: 'load',
			};
			const finish = (dataUrl, errMsg) => {
				if (settled) return;
				settled = true;
				clearTimeout(timer);
				if (iframe.parentNode) iframe.parentNode.removeChild(iframe);
				meta.error = errMsg ? String(errMsg) : '';
				resolve({ dataUrl: dataUrl || null, meta: meta });
			};
			// Фаза в тексте таймаута обязательна: без неё «timeout» не отличить от
			// долгого прогрева, долгой вёрстки или зависшей растеризации.
			const timer = setTimeout(() => finish(null, t('ui.lookCaptureFailed', 'timeout 45s @' + meta.phase)), 45000);

			const onload = () => {
				let doc = null;
				try {
					doc = iframe.contentDocument || iframe.contentWindow.document;
				} catch (e) {
					finish(null, t('ui.lookCaptureFailed', 'cross-origin'));
					return;
				}
				const win = iframe.contentWindow;
				// #якорь — та же цель, что и селектор: раньше он молча игнорировался.
				let frag = '';
				try { frag = String(new URL(url, doc.baseURI).hash || '').replace(/^#/, ''); } catch (e) { frag = ''; }
				try { frag = frag ? decodeURIComponent(frag) : ''; } catch (e) { /* некорректный escape — берём как есть */ }
				meta.fragment = frag;
				meta.wanted = meta.selector || (frag ? '#' + frag : '');
				meta.phase = 'fonts';
				const fontsReady = (doc.fonts && doc.fonts.ready) ? doc.fonts.ready : Promise.resolve();
				fontsReady.then(() => lookPause(800)).then(() => {
					const pageH = doc.body.scrollHeight || 800;
					meta.page_height = pageH;
					let target = null;
					if (meta.wanted) {
						const safe = frag && !meta.selector && window.CSS && CSS.escape ? '#' + CSS.escape(frag) : meta.wanted;
						try { target = doc.querySelector(safe); } catch (e) { target = null; meta.selector_error = String((e && e.message) || e); }
					}
					// Рост iframe и прогрев — до цели, а не до первых 2400 px.
					let warmLimit = LOOK_CAPTURE_MAX_HEIGHT;
					if (target) {
						const bottom = Math.ceil(target.getBoundingClientRect().bottom + (win.scrollY || 0)) + 400;
						warmLimit = Math.max(LOOK_CAPTURE_MAX_HEIGHT, bottom);
					}
					warmLimit = Math.min(pageH, warmLimit, LOOK_WARMUP_MAX_HEIGHT);
					meta.phase = 'warmup';
					iframe.style.height = warmLimit + 'px';
					// Прогрев ограничен по числу итераций, а не только по высоте: полный
					// прогон шагом 600 px до 12000 px съедал весь таймаут на глубоких целях,
					// и захват падал с «timeout 30s» (чат 1767: четыре capture_failed на
					// таблице и подвале — при тех же селекторах, что до этого снимались).
					const maxSteps = 12;
					const stepPx = Math.max(600, Math.ceil(warmLimit / maxSteps));
					let y = 0;
					let steps = 0;
					const step = () => {
						y += stepPx;
						steps++;
						if (y < warmLimit && steps < maxSteps) {
							win.scrollTo(0, y);
							setTimeout(step, 40);
						} else {
							// Warm-up height is not the viewing viewport (vh and height media queries).
							iframe.style.height = '800px';
							win.scrollTo(0, 0);
							setTimeout(render, 150);
						}
					};
					const render = () => {
						meta.phase = 'render';
						if (meta.wanted && !target) {
							finish(null, t('ui.lookSelectorNotFound', meta.wanted));
							return;
						}
						const bar = doc.getElementById('wpadminbar');
						if (bar) bar.remove();
						meta.page_height = Math.max(doc.body.scrollHeight, doc.documentElement.scrollHeight);
						meta.computed = captureComputedContext(doc, target || doc.body);
						let box = null;
						if (target) {
							try { target.scrollIntoView({ block: 'start' }); } catch (e) { target.scrollIntoView(); }
							const r = target.getBoundingClientRect();
							const top = Math.max(0, Math.round(r.top + (win.scrollY || 0)));
							const h = Math.max(1, Math.round(r.height || 1));
							meta.mode = 'region';
							meta.found = true;
							meta.truncated = h > LOOK_REGION_MAX_HEIGHT;
							meta.region = { top: top, left: Math.max(0, Math.round(r.left + (win.scrollX || 0))), height: h, captured_height: Math.min(h, LOOK_REGION_MAX_HEIGHT) };
							box = { el: target, width: Math.max(1, Math.round(r.width || width)), height: meta.region.captured_height };
						}
						const fullH = box ? box.height : Math.min(meta.page_height, LOOK_CAPTURE_MAX_HEIGHT);
						meta.truncated = meta.truncated || (!box && meta.page_height > LOOK_CAPTURE_MAX_HEIGHT);
						// Вьюпорт остаётся настоящим: если подменить windowWidth шириной
						// элемента, медиазапросы отрисуют мобильную вёрстку вместо реальной.
						rasterize(doc, box ? box.width : width, fullH, box ? box.el : null, { w: width, h: 800 }).then((dataUrl) => {
							if (!dataUrl) { finish(null, t('ui.lookCaptureFailed', 'canvas')); return; }
							finish(dataUrl, null);
						}).catch((e) => {
							finish(null, t('ui.lookCaptureFailed', (e && e.message) || 'render'));
						});
					};
					step();
				}).catch(() => finish(null, t('ui.lookCaptureFailed', 'fonts')));
			};
			iframe.addEventListener('load', onload);
			// Сетевая ошибка навигации (нет ответа) — честный отказ.
			iframe.addEventListener('error', () => finish(null, t('ui.lookCaptureFailed', 'load')));
		});
	}

	// Ленивая подгрузка html2canvas-pro (вендор, MIT) только при первом вызове look —
	// ~200 КБ не должны грузиться на каждой странице админки. Именно -pro ветка:
	// оригинальный html2canvas 1.4.1 падает на современных CSS-цветах color(),
	// которые штатно встречаются в темах WP (напр. Twenty Twenty-Five).
	let h2cPromise = null;
	function ensureHtml2Canvas() {
		if (window.html2canvas) return Promise.resolve(window.html2canvas);
		if (!h2cPromise) {
			h2cPromise = new Promise((resolve, reject) => {
				const s = document.createElement('script');
				s.src = API.pluginUrl + 'assets/js/vendor/html2canvas-pro.min.js';
				s.onload = () => (window.html2canvas ? resolve(window.html2canvas) : reject(new Error('html2canvas missing')));
				s.onerror = () => { h2cPromise = null; reject(new Error('html2canvas load failed')); };
				document.head.appendChild(s);
			});
		}
		return h2cPromise;
	}

	// Растеризация страницы в data URL через html2canvas. Прежний конвейер
	// «SVG foreignObject → canvas» в браузере не жилец: любое SVG-изображение
	// по спецификации тейнит canvas (Tainted canvases may not be exported),
	// а drawImage живого svg в Chrome бросал TypeError. html2canvas рисует DOM
	// на canvas напрямую — тейнта нет. Документ внутри захватного iframe
	// одноразовый, поэтому чистим его на месте: админбар, скрипты и кросс-
	// доменные картинки долой (чужие ресурсы html2canvas не тянет и молча
	// пропускает, а панель WP — не часть дизайна).
	// Return bounded facts that distinguish CSS behavior from missing capture context.
	function captureComputedContext(doc, target) {
		const rows = [];
		for (let el = target; el && rows.length < 5; el = el.parentElement) {
			const style = doc.defaultView.getComputedStyle(el);
			rows.push({
				element: (el.tagName.toLowerCase() + (el.id ? '#' + el.id : '')).slice(0, 120),
				background: style.backgroundColor, background_image: style.backgroundImage.slice(0, 200),
				color: style.color, display: style.display, position: style.position,
				overflow_x: style.overflowX, opacity: style.opacity,
			});
		}
		return rows;
	}

	function rasterize(doc, width, height, target, viewport) {
		const win_w = Math.max(320, Math.round((viewport && viewport.w) || width));
		const win_h = Math.max(320, Math.round((viewport && viewport.h) || height));
		return ensureHtml2Canvas().then((h2c) => {
			const bar = doc.getElementById('wpadminbar');
			if (bar) bar.remove();
			doc.querySelectorAll('iframe, frame, object, embed, script, noscript').forEach((el) => el.remove());
			doc.querySelectorAll('img').forEach((img) => {
				const src = img.getAttribute('src') || '';
				if (!src || src.indexOf('data:') === 0) return;
				try {
					const u = new URL(src, doc.baseURI);
					if (u.origin !== doc.location.origin) img.removeAttribute('src');
				} catch (e) { img.removeAttribute('src'); }
			});
			const win = doc.defaultView;
			const rect = target ? target.getBoundingClientRect() : null;
			// Paint ancestors and sibling layers in page context, then crop to the target.
			// Rendering a transparent child alone fabricates a white background (chat 1807).
			return h2c(doc.documentElement, {
				x: rect ? Math.max(0, Math.round(rect.left + (win.scrollX || 0))) : 0,
				y: rect ? Math.max(0, Math.round(rect.top + (win.scrollY || 0))) : 0,
				backgroundColor: '#ffffff',
				scale: 1,
				logging: false,
				imageTimeout: 8000,
				width: width,
				height: height,
				windowWidth: win_w,
				windowHeight: win_h,
				scrollX: win.scrollX || 0,
				scrollY: win.scrollY || 0,
				useCORS: false,
				allowTaint: false,
			}).then((canvas) => encodeLookJpeg(canvas));
		});
	}

	// Длина data URL — практически длина base64 (префикс «data:image/jpeg;base64,»).
	function lookDataUrlLength(dataUrl) {
		return String(dataUrl || '').length;
	}

	// Сжимает снимок до бюджета: сначала качество JPEG, затем масштаб. Возвращает
	// data URL, который влезает в LOOK_IMAGE_MAX_BYTES.
	function encodeLookJpeg(canvas) {
		let work = canvas;
		let quality = 0.72;
		let url = work.toDataURL('image/jpeg', quality);
		for (let i = 0; i < 8 && lookDataUrlLength(url) > LOOK_IMAGE_MAX_BYTES; i++) {
			if (quality > 0.46) {
				quality = Math.max(0.45, quality - 0.1);
			} else {
				const w = Math.max(640, Math.round(work.width * 0.78));
				const h = Math.max(480, Math.round(work.height * 0.78));
				const next = document.createElement('canvas');
				next.width = w;
				next.height = h;
				const ctx = next.getContext('2d');
				ctx.fillStyle = '#ffffff';
				ctx.fillRect(0, 0, w, h);
				ctx.drawImage(work, 0, 0, w, h);
				work = next;
				quality = 0.62;
			}
			url = work.toDataURL('image/jpeg', quality);
		}
		return url;
	}

	function scrollBottom() {
		const box = $('#vibewp-messages');
		box.scrollTop = box.scrollHeight;
	}

	function appendMessage(m) {
		const box = $('#vibewp-messages');
		const empty = box.querySelector('.vw-empty-state');
		if (empty) empty.remove();
		// Pro-режим: шаги текущего этапа идут РАЗВЁРНУТО и сворачиваются в одну группу
		// «Выполнено N шагов» только на границе — сводка/переход плана (meta.plan),
		// финальная реплика, лимит, обрыв или конец запуска. Пинок-подсказки и tool-ответы
		// остаются частью живого сегмента этапа.
		if (LEVEL === 'pro') {
			const meta = m.meta || {};
			const isStepPart = (m.role === 'assistant' && meta.tool_calls && meta.tool_calls.length)
				|| m.role === 'tool'
				|| isNudge(m);
			if (isStepPart) {
				liveAdd(m);
				scrollBottom();
				return;
			}
			// Граница этапа/запуска: сначала сворачиваем накопленный сегмент, затем сообщение.
			liveFold();
		}
		const el = renderMessage(m);
		if (el) box.appendChild(el);
		scrollBottom();
	}

	// Pro: добавить шаг в живой сегмент текущего этапа (рендерится развёрнуто).
	function liveAdd(m) {
		state.live.msgs.push(m);
		const box = $('#vibewp-messages');
		if (!state.live.el || !state.live.el.isConnected) {
			const div = document.createElement('div');
			div.className = 'vibewp-live-segment';
			box.appendChild(div);
			state.live.el = div;
		}
		const el = renderMessage(m);
		if (el) state.live.el.appendChild(el);
	}

	// Pro: свернуть живой сегмент в одну группу «Выполнено N шагов» (на границе этапа/запуска).
	function liveFold() {
		const msgs = state.live.msgs;
		const el = state.live.el;
		state.live = { msgs: [], el: null };
		if (el) el.remove();
		if (!msgs.length) return;
		const box = $('#vibewp-messages');
		const steps = groupIntoSteps(msgs);
		if (steps.length >= 2) {
			box.appendChild(renderToolGroup(steps));
		} else {
			msgs.forEach((mm) => {
				const e = renderMessage(mm);
				if (e) box.appendChild(e);
			});
		}
	}

	// Разбить плоский список сообщений на шаги: assistant с tool_calls + его tool-ответы
	// и пинок-подсказки. Одиночное сообщение без tool_calls — свой «шаг».
	function groupIntoSteps(msgs) {
		const steps = [];
		let cur = null;
		msgs.forEach((m) => {
			const meta = m.meta || {};
			if (m.role === 'assistant' && meta.tool_calls && meta.tool_calls.length) {
				cur = [m];
				steps.push(cur);
			} else if (cur) {
				cur.push(m);
			} else {
				cur = [m];
				steps.push(cur);
			}
		});
		return steps;
	}

	function reloadMessages() {
		return api('vibecodewp_chat_messages', { chat_id: state.currentChatId }).then((d) => {
			state.maxBackupId = d.max_backup_id || 0;
			$('#vibewp-chat-title').textContent = d.chat.title || t('ui.newChat');
			renderMessages(d.messages);
			renderPlan(d.plan);
		});
	}

	// Служебная строка в ленте чата: короткое предупреждение вне потока сообщений
	// (неудавшийся выбор модели и т.п.). Стиль и место — как у сводки запуска.
	function appendNotice(text) {
		const box = $('#vibewp-messages');
		if (!box) return null;
		const el = document.createElement('div');
		el.className = 'vibewp-run-summary';
		el.textContent = text;
		box.appendChild(el);
		scrollBottom();
		return el;
	}

	// renderRunSummary / loadChatCredits: убраны — стоимость показывается через баланс подписки (renderGwBalance).
	// Оставлены как no-op для обратной совместимости (могут вызываться из старого кода).
	function renderRunSummary(cost) { /* removed */ }
	function loadChatCredits() {
		// п.4: скрываем блок «Кредиты чата» целиком, если данных нет (прочерк)
		var panel = document.getElementById('vibewp-credits-panel');
		var divider = document.getElementById('vibewp-credits-divider');
		if (panel) panel.style.display = 'none';
		if (divider) divider.style.display = 'none';
	}

	/* ---------- ПОДПИСКА (VibeWP_Gateway, README2.md §3) ---------- */

	// Состояние подписки: старое значение приехало в API.gateway из localize_script,
	// дальше обновляется с ответов gateway-экшенов и по завершении прогона — транспорт
	// сам пишет balance из ответа шлюза в опцию, повторно опрашивать gateway не нужно.
	let gw = (API.gateway && typeof API.gateway === 'object') ? API.gateway : null;
	// Баннер скрывается пользователем до следующей смены статуса (перезагрузка страницы — заново).
	let gwBannerHidden = false;

	function gwEsc(s) { return escapeHtml(s == null ? '' : String(s)); }

	// epoch → «2026-10-07 21:15». Даты шлюза — unix-секунды (renewsAt/expiresAt).
	function gwDate(ts) {
		if (!ts) return '';
		const d = new Date(Number(ts) * 1000);
		if (isNaN(d.getTime())) return '';
		const p = (n) => (n < 10 ? '0' + n : String(n));
		return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + ' ' + p(d.getHours()) + ':' + p(d.getMinutes());
	}

	function gwRow(label, value, cls) {
		return '<div class="vw-gw-row">' +
			'<span class="vw-gw-row-label">' + gwEsc(label) + '</span>' +
			'<span class="vw-gw-row-value' + (cls ? ' ' + cls : '') + '">' + value + '</span>' +
			'</div>';
	}

	// Сайт ещё не привязан: показываем причину и даём возможность повторить авто-привязку
	// или ввести ключ подписки вручную (если пользователь купил подписку на другом сайте).
	function gwCardIdle(s) {
		const err = s.gwError
			? '<div class="vw-gw-error" role="alert">' + gwEsc(s.gwError) +
				(s.gwErrorCode ? ' <code class="vw-gw-code">' + gwEsc(s.gwErrorCode) + '</code>' : '') + '</div>'
			: '';
		// Почему привязки нет: причину запомнил сервер при последней попытке. Без неё
		// карточка отвечала голым «не привязано» вместо «почему и что делать».
		const note = s.bindNoteMessage ? '<div class="vw-gw-warn">' + gwEsc(s.bindNoteMessage) + '</div>' : '';
		const warn = s.warning ? '<div class="vw-gw-warn">' + gwEsc(s.warning) + '</div>' : '';
		const rows = [
			gwRow(t('settings.gwSiteUrl'), '<code>' + gwEsc(s.installUrl || '—') + '</code>'),
			// Тариф здесь не показываем: без кредов он кэш из прошлого среза (или от
			// чужого сайта с тем же доменом на шлюзе), и «standard» при «не привязано»
			// выглядит как обещание, которого плагин не может выполнить.
		];
		// «Повторить» не где, когда привязываться некуда (адрес шлюза пуст) или когда
		// домен этой установки шлюз не примет. Иначе кнопка только соврёт об ошибке сети.
		const retry = ('no_proxy' === s.bindNote || 'bad_site_url' === s.bindNote)
			? ''
			: '<button type="button" class="vw-btn vw-btn--ghost" id="vw-gw-rebind">' +
				gwEsc(t('settings.gwRetry')) + '</button>';
		// Поле для ввода ключа подписки: если пользователь купил подписку на другом сайте
		// и хочет привязать этот сайт к ней, он может ввести ключ вручную.
		const keyInput = ('no_proxy' !== s.bindNote && 'bad_site_url' !== s.bindNote)
			? gwKeyInputHtml(false)
			: '';
		return '<div class="vw-gw-card">' +
			'<h3 class="vw-gw-title">' + gwEsc(t('settings.gwNotActiveTitle')) + '</h3>' +
			'<p class="vw-gw-lead">' + gwEsc(t('settings.gwIdleLead')) + '</p>' + err + note + warn +
			'<div class="vw-gw-rows">' + rows.join('') + '</div>' +
			keyInput +
			'<div class="vw-gw-actions">' + retry + '</div>' +
			'<p class="vw-gw-footnote">' + gwEsc(t('settings.gwIdleFoot')) + '</p>' +
			'</div>';
	}

	// Поле ввода ключа подписки: если пользователь купил подписку на другом сайте
	// и хочет привязать этот сайт к ней, он может ввести ключ вручную.
	function gwKeyInputHtml(withHint) {
		return '<div class="vw-gw-key-input-section">' +
			'<label class="vw-gw-key-label">' + gwEsc(t('settings.gwEnterKey')) + '</label>' +
			'<div class="vw-gw-key-row">' +
			'<input type="text" class="vw-field-input vw-gw-key-field" id="vw-gw-api-key-input" placeholder="' + gwEsc(t('settings.gwKeyPlaceholder')) + '" autocomplete="off">' +
			'<button type="button" class="vw-btn vw-btn--primary" id="vw-gw-activate-key">' + gwEsc(t('settings.gwKeyActivate')) + '</button>' +
			'</div>' +
			(withHint ? '<p class="vw-gw-key-hint">' + gwEsc(t('settings.gwKeyUpgradeHint')) + '</p>' : '') +
			'</div>';
	}

	// Активированный сайт: тариф, остаток кредитов, привязка домена, действия.
	function gwCardActive(s) {
		const f = s.features || {};
		const rows = [];
		// Без действующей подписки (отменена/снята/срок истёк) — красный бейдж
		// статуса вместо имени тарифа.
		const planCell = (s.subscriptionActive === false)
			? '<span class="vw-gw-badge vw-gw-badge--canceled">' + gwEsc(s.subStatus || 'canceled') + '</span>'
			: (s.plan ? gwEsc(s.plan) + (s.subStatus ? ' <span class="vw-gw-badge vw-gw-badge--' + gwEsc(s.subStatus) + '">' + gwEsc(s.subStatus) + '</span>' : '') : gwEsc(t('settings.gwPlanNone')));
		rows.push(gwRow(t('settings.gwPlan'), planCell));
		// Остаток кредитов показываем только при действующей подписке: при истёкшем
		// сроке шлюз эти кредиты не отдаст, и карточка обещала бы то, что не будет
		// выдано (то же самое в панели баланса — она прячется по subscriptionActive).
		if (s.subscriptionActive !== false && s.creditsRemaining !== null && typeof s.creditsRemaining !== 'undefined') {
			const total = (s.creditsTotal ? ' / ' + gwEsc(s.creditsTotal) : '');
			const cls = (s.creditsRemaining <= 0) ? ' vw-gw-num--out' : ((f.monthlyCredits && s.creditsRemaining <= Math.floor(f.monthlyCredits * 0.1)) ? ' vw-gw-num--low' : '');
			rows.push(gwRow(t('settings.gwCredits'), '<span class="vw-gw-num' + cls + '">' + gwEsc(s.creditsRemaining) + total + '</span>'));
		}
		if (s.renewsAt) rows.push(gwRow(t('settings.gwRenews'), gwEsc(gwDate(s.renewsAt))));
		if (s.expiresAt) rows.push(gwRow(t('settings.gwExpires'), gwEsc(gwDate(s.expiresAt))));
		if (f.sites) rows.push(gwRow(t('settings.gwSites'), gwEsc(f.sites)));
		if (f.stepsPerRun) rows.push(gwRow(t('settings.gwStepsPerRun'), gwEsc(f.stepsPerRun)));
		if (s.modes && s.modes.length) rows.push(gwRow(t('settings.gwModes'), gwEsc(s.modes.join(', '))));
		rows.push(gwRow(t('settings.gwApiKeyStored'), gwEsc(s.apiKeyMask || '—')));
		rows.push(gwRow(t('settings.gwBoundUrl'), '<code>' + gwEsc(s.siteUrl || '—') + '</code>'));
		if (s.label) rows.push(gwRow(t('settings.gwLabel'), gwEsc(s.label)));

		// Привязанный домен сверяется с home_url() на каждом запросе: расхождение = 403.
		const mismatch = (s.siteUrl && s.installUrl && s.siteUrl !== s.installUrl)
			? '<div class="vw-gw-warn">' + gwEsc(t('settings.gwDomainMismatch')) + ' <code>' + gwEsc(s.siteUrl) + '</code> → <code>' + gwEsc(s.installUrl) + '</code></div>'
			: '';
		const warn = s.warning ? '<div class="vw-gw-warn">' + gwEsc(s.warning) + '</div>' : '';
		const err = s.gwError
			? '<div class="vw-gw-error" role="alert">' + gwEsc(s.gwError) +
				(s.gwErrorCode ? ' <code class="vw-gw-code">' + gwEsc(s.gwErrorCode) + '</code>' : '') + '</div>'
			: '';
		// Заголовок по ТОЧНОЙ причине недействительности: истёкший срок, отмена и
		// долг — разные ситуации, и подписка одного клиента не должна выглядеть
		// как отменённая пользователем.
		const inactiveTitle = (s.planSlug === 'expired')
			? t('settings.gwExpiredTitle')
			: t('settings.gwCanceledTitle');
		const headTitle = (s.active && s.subscriptionActive !== false)
			? t('settings.gwActiveTitle')
			: (s.subscriptionActive === false ? inactiveTitle : t('settings.gwNotActiveTitle'));
		const head = '<h3 class="vw-gw-title">' + gwEsc(headTitle) + '</h3>';
		// Без secret_token активация прошла, но транспорт не поедет: говорим прямо.
		const noToken = (s.active && !s.tokenSet) ? '<div class="vw-gw-error">' + gwEsc(t('settings.gwTokenMissing')) + '</div>' : '';
		// Подписка управляется только из кабинета шлюза: в UI — информация и
		// обновление статуса с балансом. Кнопок отвязки здесь нет намеренно:
		// ключи наружу не выдаются, а отвязать подписку оператор может
		// в админке шлюза (тогда плагин сам станет неактивным по /api/config).
		// НО: при unauthorized/canceled нужна кнопка перепривязки — сайт уже
		// зарегистрирован на шлюзе, просто секреты не совпадают. Перепривязка
		// вызывает /api/reissue-secret и получает новые креды без ToS.
		const needsRebind = (s.subscriptionActive === false) ||
			(s.block && ['unauthorized', 'no_credentials', 'invalid_api_key', 'auth_blocked'].indexOf(s.block.code) >= 0);
		const rebindBtn = needsRebind
			? '<button type="button" class="vw-btn vw-btn--ghost" id="vw-gw-rebind">' + gwEsc(t('settings.gwRetry')) + '</button>'
			: '';
		// Кнопка показа ключа подписки: для платных тарифов, чтобы пользователь мог
		// скопировать ключ и привязать другие сайты. Для Free — не показываем (ключ sk_free_...).
		const showKeyBtn = (s.planSlug && s.planSlug !== 'free' && s.subscriptionActive !== false)
			? '<button type="button" class="vw-btn vw-btn--ghost" id="vw-gw-show-key">' + gwEsc(t('settings.gwShowKey')) + '</button>'
			: '';
		// Кабинет подписки: отмена, смена карты, счета. Показывается там же, где и кнопка
		// ключа — на действующем платном тарифе. Подписка, выданная вручную без клиента
		// платёжного провайдера, не откроется: шлюз ответит no_customer, и это честно
		// покажется тостом (обработчик ниже перечитывает статус, чтобы карточка не врала).
		const manageBtn = (s.planSlug && s.planSlug !== 'free' && s.subscriptionActive !== false)
			? '<button type="button" class="vw-btn vw-btn--ghost" id="vw-gw-manage-sub">' + gwEsc(t('settings.gwManageSub')) + '</button>'
			: '';
		// Поле ввода ключа: путь переноса подписки на этот сайт и аварийного
		// восстановления. Нужен, когда сайт на Free, без действующей подписки или
		// шлюз отклонил секреты — в этих состояниях кнопкой перепривязки
		// не обойтись (домен может быть занят другой установкой, а подписка — удалена).
		const needsKey = (s.planSlug === 'free') || (s.subscriptionActive === false) ||
			(s.block && ['unauthorized', 'no_subscription', 'no_credentials', 'invalid_api_key', 'auth_blocked'].indexOf(s.block.code) >= 0);
		const keyInput = needsKey ? gwKeyInputHtml(true) : '';
		// Секция слотов: контейнер для списка активных сайтов. Заполняется асинхронно
		// после рендера карточки (функция loadActivationsSlots).
		const slotsSection = '<div class="vw-gw-slots" id="vw-gw-slots-root">' +
			'<div class="vw-gw-slots-loading">' + gwEsc(t('settings.gwRefreshing')) + '</div>' +
			'</div>';
		return '<div class="vw-gw-card">' + head +
			'<div class="vw-gw-rows">' + rows.join('') + '</div>' + mismatch + warn + noToken + err +
			keyInput +
			slotsSection +
			'<div class="vw-gw-actions">' +
				'<button type="button" class="vw-btn vw-btn--ghost" id="vw-gw-refresh">' + gwEsc(t('settings.gwRefresh')) + '</button>' +
				rebindBtn + manageBtn + showKeyBtn +
				'</div>' +
			'<p class="vw-gw-footnote">' + gwEsc(t('settings.gwCreditsNote')) + '</p>' +
			'</div>';
	}

	function renderGwCard() {
		const root = $('#vw-gw-root');
		if (!root) return;
		if (!gw) {
			root.innerHTML = '<div class="vw-gw-card"><p class="vw-gw-error">' + gwEsc(t('settings.gwNoData')) + '</p></div>';
			return;
		}
		root.innerHTML = gw.active ? gwCardActive(gw) : gwCardIdle(gw);

		$on('#vw-gw-refresh', 'click', () => {
			const btn = $('#vw-gw-refresh');
			if (btn) { btn.disabled = true; btn.textContent = t('settings.gwRefreshing'); }
			// На успехе карточка перерисовывается целиком и кнопка возвращается сама;
			// на сетевой ошибке перерисовки нет — возвращаем вручную, иначе кнопка
			// навсегда остаётся «Обновление…» и disabled.
			Promise.resolve(applyGwStatusRaw('vibecodewp_gateway_status', { refresh: 1 })).catch(() => {
				const b = $('#vw-gw-refresh');
				if (!b) return;
				b.disabled = false;
				b.textContent = t('settings.gwRefresh');
			});
		});

		// Повторная авто-привязка тем же эндпоинтом, что проходит принятие
		// соглашения: vibecodewp_auto_register. Ключа в запросе нет — шлюз
		// регистрирует домен сам. applyGwStatusRaw разбирает и успех (status), и
		// провал (gateway + message), поэтому причина попадает прямо в карточку.
		$on('#vw-gw-rebind', 'click', () => {
			const btn = $('#vw-gw-rebind');
			if (btn) { btn.disabled = true; btn.textContent = t('settings.gwRetrying'); }
			Promise.resolve(applyGwStatusRaw('vibecodewp_auto_register', {})).catch(() => {
				const b = $('#vw-gw-rebind');
				if (!b) return;
				b.disabled = false;
				b.textContent = t('settings.gwRetry');
			});
		});

		// Активация с явным ключом подписки (ввод вручную).
		$on('#vw-gw-activate-key', 'click', () => {
			const input = $('#vw-gw-api-key-input');
			const btn = $('#vw-gw-activate-key');
			if (!input || !btn) return;
			const key = input.value.trim();
			if (!key) {
				input.focus();
				return;
			}
			btn.disabled = true;
			btn.textContent = t('settings.gwKeyActivating');
			apiRaw('vibecodewp_activate_with_key', { api_key: key }).then((res) => {
				if (res.success && res.data && res.data.status) {
					applyGw(res.data.status, null);
				} else {
					btn.disabled = false;
					btn.textContent = t('settings.gwKeyActivate');
					const errData = res.data || {};
					alert(errData.message || 'Activation failed');
				}
			}).catch(() => {
				btn.disabled = false;
				btn.textContent = t('settings.gwKeyActivate');
				alert('Network error');
			});
		});

		// Показать ключ подписки (license key) в модальном окне.
		$on('#vw-gw-show-key', 'click', () => {
			showSubscriptionKey();
		});

		// Открыть кабинет подписки: там клиент сам отменяет подписку, меняет карту
		// и смотрит счета. Ссылку выдаёт шлюз — ключей платёжного провайдера плагин
		// не знает. Ответ читается через apiRaw, а не api: в data приезжает не только
		// ссылка, но и machine-код с актуальным статусом, который терять нельзя.
		$on('#vw-gw-manage-sub', 'click', () => {
			const btn = $('#vw-gw-manage-sub');
			if (!btn || btn.disabled) return;
			const label = btn.textContent;
			btn.disabled = true;
			btn.textContent = t('settings.gwManageSubLoading');
			apiRaw('vibecodewp_billing_portal', {}).then((res) => {
				const d = (res && res.data) || {};
				if (res && res.success && d.url) {
					// https-префикс ссылки проверен на стороне плагина; повторный клик
					// создал бы ещё одну сессию кабинета, поэтому окно открываем один раз.
					window.open(d.url, '_blank', 'noopener');
					return;
				}
				// Причина «нет клиента у этой подписки» означает, что карточка показывает
				// платный статус без платёжной привязки: перечитываем его с шлюза.
				refreshGwStatus(true);
				vwToast(d.message || t('svc.gw.badResponse'), 'warn');
			}).catch(() => {
				vwToast(t('svc.gw.badResponse'), 'warn');
			}).then(() => {
				if (btn.isConnected) { btn.disabled = false; btn.textContent = label; }
			});
		});

		// Загружаем список слотов, если сайт активен.
		if (gw && gw.active) {
			loadActivationsSlots();
		}
	}

	// Загрузить и отрисовать список активных слотов подписки.
	// Не ломает UI при ошибке: слоты — дополнительная информация, карточка должна работать.
	function loadActivationsSlots() {
		const root = $('#vw-gw-slots-root');
		if (!root) return;
		try {
			apiRaw('vibecodewp_activations_list', {}).then((res) => {
				if (!res.success || !res.data) {
					// Ошибка — не показываем, просто скрываем секцию.
					root.innerHTML = '';
					return;
				}
				const d = res.data;
				const acts = d.activations || [];
				const total = d.slotsTotal || 0;
				const used = d.slotsUsed || 0;
				const free = d.slotsFree || 0;
				// Заголовок секции со счётчиком слотов.
				const header = '<div class="vw-gw-slots-header">' +
					'<span class="vw-gw-slots-title">' + gwEsc(t('settings.gwSlotsTitle')) + '</span>' +
					'<span class="vw-gw-slots-count">' + gwEsc(t('settings.gwSlotsCount')) + ': ' + used + ' / ' + total +
					(free > 0 ? ' (' + free + ' free)' : '') + '</span></div>';
				if (acts.length === 0) {
					root.innerHTML = header + '<p class="vw-gw-slots-empty">' + gwEsc(t('settings.gwSlotsEmpty')) + '</p>';
					return;
				}
				// Список сайтов с кнопками «Отвязать».
				const currentSiteId = gw && gw.siteId ? gw.siteId : '';
				const items = acts.map((a) => {
					const isCurrent = a.site_id === currentSiteId;
					const label = isCurrent
						? '<code>' + gwEsc(a.site_url || a.site_id) + '</code> <span class="vw-gw-slots-current">(' + gwEsc(t('settings.gwSlotsCurrent')) + ')</span>'
						: '<code>' + gwEsc(a.site_url || a.site_id) + '</code>';
					// Текущий сайт нельзя отвязать отсюда — только через «Отвязать» в карточке.
					const btn = isCurrent
						? ''
						: '<button type="button" class="vw-btn vw-btn--ghost vw-btn--sm vw-gw-slot-deactivate" data-site-id="' + gwEsc(a.site_id) + '">' +
							gwEsc(t('settings.gwSlotsDeactivate')) + '</button>';
					return '<div class="vw-gw-slot-item">' +
						'<div class="vw-gw-slot-info">' + label + '</div>' +
						'<div class="vw-gw-slot-action">' + btn + '</div>' +
						'</div>';
				});
				root.innerHTML = header + '<div class="vw-gw-slots-list">' + items.join('') + '</div>';
				// Обработчики кнопок «Отвязать».
				Array.prototype.slice.call(root.querySelectorAll('.vw-gw-slot-deactivate')).forEach((btn) => {
					btn.addEventListener('click', () => {
						const siteId = btn.getAttribute('data-site-id');
						const siteUrl = btn.closest('.vw-gw-slot-item').querySelector('code').textContent;
						if (!confirm(t('settings.gwSlotsConfirm', siteUrl))) return;
						btn.disabled = true;
						btn.textContent = t('settings.gwSlotsDeactivating');
						apiRaw('vibecodewp_deactivate_activation', { site_id: siteId }).then((res) => {
							if (res.success) {
								loadActivationsSlots();
							} else {
								btn.disabled = false;
								btn.textContent = t('settings.gwSlotsDeactivate');
								alert(res.data && res.data.message ? res.data.message : 'Error');
							}
						}).catch(() => {
							btn.disabled = false;
							btn.textContent = t('settings.gwSlotsDeactivate');
						});
					});
				});
			}).catch(() => {
				// Сетевая ошибка — скрываем секцию, не ломаем UI.
				root.innerHTML = '';
			});
		} catch (e) {
			// JS-ошибка — скрываем секцию, не ломаем UI.
			root.innerHTML = '';
		}
	}

	// Показать ключ подписки (license key) в модальном окне.
	function showSubscriptionKey() {
		const btn = $('#vw-gw-show-key');
		if (!btn) return;
		btn.disabled = true;
		btn.textContent = t('settings.gwShowKeyLoading');
		apiRaw('vibecodewp_subscription_key', {}).then((res) => {
			btn.disabled = false;
			btn.textContent = t('settings.gwShowKey');
			const d = (res && res.data) || {};
			if (!res.success) {
				alert(d.message || 'Error');
				return;
			}
			const key = d.apiKey || '';
			const already = !!d.alreadyShown;
			if (!key && !already) {
				alert(d.message || 'Error');
				return;
			}
			// В поле едит то, что реально возвращено: plaintext при первом показе,
			// маска — если ключ уже показывали (повторно шлюз его не выдаёт).
			const value = key || d.mask || '';
			const hint = already ? t('settings.gwKeyAlreadyShown') : t('settings.gwKeyHint');
			// Модальное окно с ключом.
			const overlay = document.createElement('div');
			overlay.className = 'vw-modal-overlay';
			overlay.innerHTML = '<div class="vw-modal vw-modal--narrow">' +
				'<div class="vw-modal-header">' +
				'<h3>' + gwEsc(t('settings.gwKeyTitle')) + '</h3>' +
				'<button type="button" class="vw-modal-close" aria-label="Close">&times;</button>' +
				'</div>' +
				'<div class="vw-modal-body">' +
				'<input type="text" class="vw-field-input vw-gw-key-input" value="' + gwEsc(value) + '" readonly>' +
				'<div class="vw-gw-key-actions">' +
				(key ? '<button type="button" class="vw-btn vw-btn--primary" id="vw-gw-key-copy">' + gwEsc(t('settings.gwKeyCopy')) + '</button>' : '') +
				'</div>' +
				'<p class="vw-gw-key-hint">' + gwEsc(hint) + '</p>' +
				'</div>' +
				'</div>';
			document.body.appendChild(overlay);
			// Закрытие модалки.
			const close = () => { if (overlay.parentNode) overlay.parentNode.removeChild(overlay); };
			overlay.querySelector('.vw-modal-close').addEventListener('click', close);
			overlay.addEventListener('click', (e) => { if (e.target === overlay) close(); });
			// Копирование ключа. Кнопки нет, когда шлюз вернул маску вместо ключа.
			const copyBtn = overlay.querySelector('#vw-gw-key-copy');
			const keyInput = overlay.querySelector('.vw-gw-key-input');
			if (copyBtn) copyBtn.addEventListener('click', () => {
				keyInput.select();
				keyInput.setSelectionRange(0, keyInput.value.length);
				try {
					document.execCommand('copy');
					copyBtn.textContent = t('settings.gwKeyCopied');
					setTimeout(() => { copyBtn.textContent = t('settings.gwKeyCopy'); }, 2000);
				} catch (e) {
					// Фоллбек для современных браузеров.
					if (navigator.clipboard) {
						navigator.clipboard.writeText(key).then(() => {
							copyBtn.textContent = t('settings.gwKeyCopied');
							setTimeout(() => { copyBtn.textContent = t('settings.gwKeyCopy'); }, 2000);
						});
					}
				}
			});
		}).catch(() => {
			btn.disabled = false;
			btn.textContent = t('settings.gwShowKey');
			alert('Network error');
		});
	}

	// Общий обработчик ответов gateway-экшенов: успех → status, ошибка → message+code.
	// Промис возвращаем обязательно: вызывающий код вешает на него снятие
	// спиннера (кнопка обновления баланса), а без return там падал TypeError.
	function applyGwStatusRaw(action, data) {
		return apiRaw(action, data).then((res) => {
			applyGw(res.data ? (res.data.status || res.data.gateway || null) : null, res.success ? null : res.data);
		});
	}

	// Баланс подписки в правой панели экрана чата (subscription.creditsRemaining).
	// T-9: показываем всегда, даже без подписки (Free тариф)
	function renderGwBalance() {
		const panel = $('#vibewp-balance-panel');
		if (!panel || !gw) return;
		
		// Подписка отменена/снята — баланс не показываем: кредитов нет, чат заблокирован.
		if (gw.subscriptionActive === false) {
			panel.hidden = true;
			return;
		}
		
		// T-9: панель всегда видна, даже без подписки
		panel.hidden = false;
		
		// T-9: если нет данных подписки — показываем Free (20 кредитов)
		const creditsRemaining = (gw.creditsRemaining !== null && typeof gw.creditsRemaining !== 'undefined') ? gw.creditsRemaining : 20;
		const creditsTotal = (gw.creditsTotal && gw.creditsTotal > 0) ? gw.creditsTotal : 20;
		const planName = gw.plan || 'free';
		
		// Прогресс-бар и процент
		const percent = creditsTotal > 0 ? Math.min(100, Math.max(0, (creditsRemaining / creditsTotal) * 100)) : 0;
		const progressBar = panel.querySelector('.vw-balance-progress-bar');
		const percentEl = panel.querySelector('.vw-balance-percent');
		if (progressBar) progressBar.style.width = percent + '%';
		if (percentEl) percentEl.textContent = Math.round(percent) + '%';
		
		// Текст использования
		const valueEl = $('#vibewp-balance-value');
		if (valueEl) {
			valueEl.textContent = t('ui.balanceUsage', creditsRemaining, creditsTotal);
		}
		
		// Счётчик дневных запросов (пользовательских промптов) для всех планов.
		// Сам счёт ведёт шлюз (он приезжает в gw.dailyRequests после каждого ответа),
		// лимит тоже шлюзовый: gw.dailyLimit учитывает индивидуальную надбавку
		// подписки из кабинета; 0 = безлимит. У BYOK-транспорта счётки нет вовсе.
		const dailyEl = $('#vibewp-balance-daily');
		if (dailyEl) {
			const dailyUsed = gw.dailyRequests || 0;
			const dailyLimit = (typeof gw.dailyLimit === 'number')
				? gw.dailyLimit
				: ((gw.features && typeof gw.features.dailyRequests === 'number')
					? gw.features.dailyRequests
					: ((planName === 'free' || planName === '') ? 10 : 0));
			const dailyUsedEl = $('#vibewp-daily-used');
			if (dailyUsedEl) dailyUsedEl.textContent = dailyUsed;
			// Показываем лимит только когда он есть (для paid — безлимит).
			const dailyLimitEl = $('#vibewp-daily-limit');
			if (dailyLimitEl) dailyLimitEl.textContent = dailyLimit > 0 ? ' / ' + dailyLimit : '';
			dailyEl.classList.toggle('vw-balance-daily--over', dailyLimit > 0 && dailyUsed >= dailyLimit);
			if (dailyLimit > 0 && dailyUsed >= dailyLimit) {
				dailyEl.title = t('svc.gw.daily_requests_exceeded');
			} else {
				dailyEl.removeAttribute('title');
			}
		}
	}

	// Кнопка upgrade в панели баланса.
	$on('#vibewp-balance-upgrade', 'click', () => {
		showUpgradeModal();
	});

	// П.3: кружок здоровья агента у «WP Agent»: зелёный — всё в порядке; красный —
	// транспорт не настроен, шлюз вернул ошибку/блокировку или исчерпан дневной лимит.
	function updateAgentHealth() {
		const dot = $('.vw-agent-status-dot');
		if (!dot) return;
		const dailyOver = gw && typeof gw.dailyLimit === 'number' && gw.dailyLimit > 0
			&& (gw.dailyRequests || 0) >= gw.dailyLimit;
		// BYOK + credits_exhausted: свой ключ, кредиты шлюза не влияют — не ошибка.
		var blockBad = !!gw.block;
		if (blockBad && API.transport === 'direct' && gw.block.code === 'credits_exhausted') {
			blockBad = false;
		}
		const bad = !API.configured || (gw && (!!gw.gwError || blockBad)) || dailyOver;
		dot.classList.toggle('vw-agent-status-dot--err', !!bad);
		dot.title = bad ? t('ui.agentStatusErr') : t('ui.agentStatusOk');
	}

	// Тарифная блокировка: причины из каталога §3.3 показываем баннером с CTA,
	// а не сырым сообщением в ленте (лента тоже получает текст — он переведён).
	function renderGwBanner() {
		const banner = $('#vibewp-gw-banner');
		if (!banner) return;
		const block = gw && gw.block;
		if (gwBannerHidden || !block || !block.message) {
			banner.style.display = 'none';
			return;
		}
		// BYOK работает своим ключом — кредитные блоки шлюза не показываем баннером.
		if (API.transport === 'direct' && block.code === 'credits_exhausted') {
			banner.style.display = 'none';
			return;
		}
		const text = $('.vw-gw-banner-text', banner);
		if (text) text.textContent = block.message;
		banner.style.display = 'flex';
	}

	// Плашка об ограничениях хостинга. Закрытие помним в localStorage этого браузера
	// (к сайту оно не относится) и помним именно набор ограничений: если окружение
	// ухудшится новым признаком, плашка вернётся, а не останется подавленной навсегда.
	const ENV_WARN_KEY = 'vw_env_warn_dismissed';

	function envWarnAlreadyHidden(limits) {
		let dismissed = [];
		try {
			dismissed = (window.localStorage.getItem(ENV_WARN_KEY) || '').split(',').filter(Boolean);
		} catch (e) {
			return false; // localStorage недоступен (приватный режим) — показываем как есть
		}
		return limits.every((l) => dismissed.indexOf(l) !== -1);
	}

	function renderEnvWarn() {
		const bar = $('#vibewp-env-warn');
		if (!bar) return;
		const limits = (bar.dataset.limits || '').split(',').filter(Boolean);
		bar.style.display = (!limits.length || envWarnAlreadyHidden(limits)) ? 'none' : 'flex';
	}

	// Два раздельных баннера: обновление (жёлтый) и кастомное сообщение оператора (зелёный).
	function renderGwAlert() {
		if (!gw) return;
		// Баннер обновления
		let updBox = document.getElementById('vibewp-gw-update');
		const isUpdate = !!gw.updatePlugin;
		const updateUrl = isUpdate ? String(gw.updateUrl || '') : '';
		const latestVer = String(gw.latestVersion || '');
		if (isUpdate) {
			if (!updBox) {
				updBox = document.createElement('div');
				updBox.id = 'vibewp-gw-update';
				updBox.className = 'vw-gw-alert vw-gw-alert--update';
				updBox.setAttribute('role', 'status');
				const alertBox = document.getElementById('vibewp-gw-alert');
				if (alertBox) alertBox.parentNode.insertBefore(updBox, alertBox);
				else {
					const header = document.querySelector('.vw-chat-head');
					if (header) header.parentNode.insertBefore(updBox, header);
				}
			}
			const txt = updBox.querySelector('.vw-gw-alert-text');
			if (txt) txt.textContent = latestVer ? t('ui.gwUpdateAvailable').replace('%s', latestVer) : t('ui.gwUpdateAvailableNoVer');
			let cta = updBox.querySelector('a');
			if (updateUrl && !cta) {
				cta = document.createElement('a');
				cta.className = 'vw-gw-alert-cta vw-btn vw-btn--sm vw-btn--ghost';
				cta.target = '_blank'; cta.rel = 'noopener';
				cta.textContent = t('ui.gwUpdatePlugin');
				updBox.appendChild(cta);
			}
			if (cta) { cta.href = updateUrl || '#'; cta.style.display = updateUrl ? '' : 'none'; }
			updBox.style.display = '';
		} else if (updBox) {
			updBox.style.display = 'none';
		}
		// Кастомное сообщение оператора
		const alertBox = document.getElementById('vibewp-gw-alert');
		if (alertBox) {
			const alertText = String(gw.alert || '');
			const textEl = alertBox.querySelector('.vw-gw-alert-text');
			if (textEl) textEl.textContent = alertText;
			// Ключ «прочитанности» считаем из самого текста: бокс теперь всегда
			// отрисован сервером, и его хэш не отражает текст, пришедший позже
			// (опрос шлюза в открытой странице). Прежний ключ был md5 от
			// серверного текста — при новом сообщении он совпадал бы со старым.
			const hash = gwAlertHash(alertText);
			const dismissed = localStorage.getItem('vw_gw_alert_dismissed') || '';
			// Показываем только если текст новый (hash != dismissed)
			alertBox.style.display = (alertText && hash !== dismissed) ? '' : 'none';
			// Обработчик закрытия (навешиваем один раз)
			const closeBtn = document.getElementById('vibewp-gw-alert-close');
			if (closeBtn && !closeBtn._bound) {
				closeBtn._bound = true;
				closeBtn.addEventListener('click', () => {
					const box = document.getElementById('vibewp-gw-alert');
					if (box) {
						const text = box.querySelector('.vw-gw-alert-text');
						localStorage.setItem('vw_gw_alert_dismissed', gwAlertHash(text ? text.textContent : ''));
						box.style.display = 'none';
					}
				});
			}
		}
	}

	// Ключ для «сообщение оператора уже закрыто пользователем».
	// Не крипто-хэш: нужно лишь отличать одно сообщение от другого, поэтому
	// достаточно стабильной строковой суммы по длине текста.
	function gwAlertHash(text) {
		const s = String(text || '');
		let h = 5381;
		for (let i = 0; i < s.length; i++) {
			h = ((h << 5) + h + s.charCodeAt(i)) | 0;
		}
		return 'a' + (h >>> 0).toString(16) + ':' + s.length;
	}

	// --- Селектор режима (fast/auto/deep): текстовая кнопка + дропдаун ---
	function modeOptions() { return $$('.vw-mode-option'); }

	// Пометить опцию недоступной тарифу: класс-замок + data-locked для клика.
	// У сегмента-кнопки иконки замка нет — приглушается стилем.
	function setModeLocked(opt, locked) {
		opt.classList.toggle('vw-agent-option--locked', locked);
		if (locked) { opt.dataset.locked = '1'; } else { delete opt.dataset.locked; }
		const lock = opt.querySelector('.vw-agent-lock-icon');
		if (lock) lock.hidden = !locked;
		opt.title = locked ? t('ui.featureLocked') : (opt.dataset.desc || '');
	}

	// Подсветить выбранный режим и обновить подпись на кнопке.
	function setModeActive(mode) {
		if (!mode) return;
		let label = null;
		modeOptions().forEach((opt) => {
			const on = opt.dataset.mode === mode;
			opt.classList.toggle('active', on);
			if (on) label = opt.dataset.label || mode;
		});
		const labelEl = $('#vibewp-mode-label');
		if (labelEl && label) labelEl.textContent = label;
	}

	// Сохранить режим на сервере (wp_options) и синхронизировать UI; при отказе — откат.
	function persistMode(mode) {
		const formData = new FormData();
		formData.append('action', 'vibecodewp_set_mode');
		formData.append('nonce', API.nonce);
		formData.append('mode', mode);
		return fetch(API.ajaxUrl, { method: 'POST', body: formData })
			.then((r) => r.json())
			.then((res) => {
				if (res && res.success) {
					API.mode = res.data.mode;
					setModeActive(res.data.mode);
					console.log('[VibeCodeWP] Mode switched to:', res.data.mode);
					return;
				}
				setModeActive(API.mode); // откат
				appendNotice('⚠️ ' + t('ui.modelSwitchFailed'));
			})
			.catch(() => {
				setModeActive(API.mode); // откат
				appendNotice('⚠️ ' + t('ui.modelSwitchFailed'));
			});
	}

	// Free/без подписки: raw-поле plan пустое или 'free' — зеркало is_free_plan() в PHP.
	function isFreePlan() {
		const plan = gw ? String(gw.plan || '').toLowerCase() : '';
		return '' === plan || 'free' === plan;
	}

	// Эффективно разрешённые режимы: шлюз может прислать свой список (gw.modes),
	// а Deep на Free закрыт всегда (п.8) — даже если шлюз ещё не вырезал его.
	// Косметический тарифный замок Deep — только Pro: в Lite build.sh вырезает этот
	// регион (маркер FreeLock), и Deep остаётся доступен (потолок — кредиты/шаги шлюза, не план).
	function effectiveModes() {
		let base = ['fast', 'auto', 'deep'];
		return base;
	}

	// Режимы, которых нет в тарифе, не отправляем: шлюз ответит 403 mode_not_allowed.
	function restrictGwModes() {
		const opts = modeOptions();
		if (!opts.length) return; // BYOK: переключателя режимов нет
		const modes = effectiveModes();
		opts.forEach((opt) => setModeLocked(opt, modes.indexOf(opt.dataset.mode) < 0));
		if (modes.indexOf(API.mode) < 0) {
			const next = modes[0] || 'auto';
			API.mode = next;
			setModeActive(next);
			persistMode(next);
			appendNotice('⚠️ ' + t('ui.gwModeSwitched', next));
		} else {
			setModeActive(API.mode);
		}
	}

	// Типы агентов: сервер отдаёт эффективно разрешённый список (gw.agents), пустой —
	// разрешены все. Замок проставлял только PHP при рендере страницы, а JS его никогда
	// не пересчитывал: после оплаты кнопки держались заблокированными до жёсткой
	// перезагрузки, да и она помогала лишь тогда, когда кэш статуса уже обновился
	// (ручной приём 8095: Debug закрыт при plan=standard).
	function restrictGwAgents() {
		const opts = $$('.vw-agent-option[data-type]');
		if (!opts.length) return;
		const allowed = (gw && Array.isArray(gw.agents)) ? gw.agents.map(String) : [];
		opts.forEach((opt) => setModeLocked(opt, allowed.length > 0 && allowed.indexOf(String(opt.dataset.type)) < 0));
	}

	function applyGw(status, errorData) {
		// gwError/gwErrorCode — только клиентский текст карточки, на сервере их нет:
		// прорезаем их при каждом срезе, чтобы не тащить прошлую ошибку в новую.
		const next = Object.assign({}, status || gw || {});
		if (errorData) {
			next.gwError = errorData.message || t('svc.gw.httpUnknown');
			next.gwErrorCode = errorData.code || '';
		} else {
			next.gwError = '';
			next.gwErrorCode = '';
		}
		gw = next;
		renderPlanBadge();
		renderGwCard();
		renderGwBalance();
		renderGwBanner();
		renderGwAlert();
		updateAgentHealth();
		restrictGwModes();
		restrictGwAgents();
		checkCreditsExhausted();
	}

	// Плашка тарифа у логотипа рендерится сервером из кэша, а refreshGwStatus(true)
	// на загрузке страницы тянет свежий статус со шлюза. Без этой функции бейдж
	// обновился бы только на следующую перезагрузку — а отменённую подписку надо
	// показать сразу (текст «Canceled» + красный класс --canceled).
	function renderPlanBadge() {
		const badge = $('#vibewp-plan-badge');
		if (!badge || !gw) return;
		badge.textContent = gw.planLabel || 'Free';
		const slug = gw.planSlug || String(gw.plan || 'free').toLowerCase();
		// Снимаем прежний суффикс тарифа и ставим актуальный, базовые классы не трогаем.
		Array.prototype.slice.call(badge.classList).forEach((c) => {
			if (c.indexOf('vibewp-badge-plan--') === 0) badge.classList.remove(c);
		});
		badge.classList.add('vibewp-badge-plan--' + slug);
	}

	// Перечитать состояние из опции (без опроса шлюза): его обновил ответ чата.
	// При force=true — запрос к шлюзу для обновления подписки (при загрузке страницы).
	function refreshGwStatus(force) {
		apiRaw('vibecodewp_gateway_status', { refresh: force ? 1 : 0 }).then((res) => {
			if (res.success && res.data && res.data.status) applyGw(res.data.status);
		});
	}

	// Допрашиваем статус после открытия вкладки оплаты. Stripe подтверждает
	// платёж асинхронно (вебхук на шлюз), поэтому перезагрузка админки сразу
	// после оплаты ещё возвращает старый тариф: замочки с агентов приходилось
	// снимать двумя перезагрузками (ручной приём 8095). Как только вкладка
	// оплаты открыта — 5 минут опрашиваем шлюз; на смене плана применяем
	// разблокировку на месте (applyGw пересчитает data-locked) без перезагрузки.
	var gwWatch = { timer: 0, until: 0, baseline: null, bound: false };

	function gwWatchStop() {
		if (gwWatch.timer) clearInterval(gwWatch.timer);
		gwWatch.timer = 0;
		gwWatch.baseline = null;
	}

	function gwWatchCheck() {
		if (!gwWatch.timer) return;
		if (Date.now() > gwWatch.until) { gwWatchStop(); return; }
		apiRaw('vibecodewp_gateway_status', { refresh: 1 }).then((res) => {
			const st = (res && res.success && res.data) ? (res.data.status || null) : null;
			if (!st) return;
			applyGw(st);
			const b = gwWatch.baseline;
			if (b && st.subscriptionActive && String(st.plan || '') !== b.plan) {
				gwWatchStop();
				vwToast(t('svc.gw.planActivated', st.planLabel || String(st.plan || '')), 'ok');
				refreshChats(); // платный план снимает и лимит чатов в списке
			}
		});
	}

	function gwWatchActivation() {
		gwWatchStop();
		gwWatch.baseline = { plan: String((gw && gw.plan) || '') };
		gwWatch.until = Date.now() + 5 * 60 * 1000;
		gwWatch.timer = setInterval(gwWatchCheck, 6000);
		if (!gwWatch.bound) {
			gwWatch.bound = true;
			// Возврат во вкладку с оплаты — проверяем сразу, не дожидаясь тика.
			document.addEventListener('visibilitychange', function () { if (!document.hidden) gwWatchCheck(); });
		}
	}

	// Возврат из платёжной: success_url/cancel_url ведут на этот же экран с маркером
	// в URL (?vibewp=billing_success|billing_cancelled). Сам по себе маркер ничего не
	// делал, а за ним ничего не следило: Stripe подтверждает платёж вебхулом, и если
	// он запаздывал, перезагрузка страницы показывала прежний тариф, а опрос был
	// уже потерян (таймер жил в закрытой вкладке). Здесь — тот же опрос, что при
	// открытии вкладки оплаты, и чистка URL, чтобы маркер не срабатывал повторно.
	function gwBillingReturnHint() {
		if (!window.URLSearchParams) return;
		let marker = '';
		try {
			marker = new URLSearchParams(window.location.search).get('vibewp') || '';
		} catch (e) { return; }
		if (marker !== 'billing_success' && marker !== 'billing_cancelled') return;
		try {
			const url = new URL(window.location.href);
			url.searchParams.delete('vibewp');
			window.history.replaceState({}, '', url.toString());
		} catch (e) { /* replaceState недоступен — маркер просто останется в URL */ }
		if (marker === 'billing_cancelled') {
			vwToast(t('svc.gw.billingCancelled'), 'warn');
			return;
		}
		// План применит applyGw из gwWatchCheck: он снимет замочки и покажет
		// svc.gw.planActivated, когда шлюз отдаст другой тариф.
		vwToast(t('svc.gw.billingWaiting'), 'ok');
		gwWatchActivation();
	}

	// Модалка upgrade при исчерпании кредитов: показывается один раз за сессию.
	let creditsModalShown = false;
	function checkCreditsExhausted() {
		if (creditsModalShown || !gw || !gw.active) return;
		// BYOK (прямой транспорт) работает своим ключом провайдера — кредиты шлюза
		// на него не влияют. Модалку тарифов показываем только для встроенных моделей.
		if (API.transport === 'direct') return;
		const exhausted = (gw.creditsRemaining !== null && typeof gw.creditsRemaining !== 'undefined' && gw.creditsRemaining <= 0)
			|| (gw.block && gw.block.code === 'credits_exhausted');
		if (!exhausted) return;
		creditsModalShown = true;
		showCreditsExhaustedModal();
	}

	function showCreditsExhaustedModal() {
		showPricingModal();
	}

	function showProcessing() {
		const el = document.createElement('div');
		el.className = 'vibewp-msg vibewp-msg-assistant vibewp-processing-msg';
		const agentImg = getAgentImgUrl(currentTaskType);
		const agentName = (taskTypes[currentTaskType] || taskTypes['auto']).name + ' Agent';
		el.innerHTML = '<div class="vibewp-msg-role"><img class="vw-msg-avatar vw-msg-avatar--agent" src="' + agentImg + '" alt="" width="28" height="28">' +
			escapeHtml(agentName) + '</div>' +
			'<div class="vibewp-processing"><span class="dot"></span><span class="dot"></span><span class="dot"></span> ' +
			'<span class="vibewp-processing-text">' + escapeHtml(t('ui.thinking')) + '</span></div>';
		$('#vibewp-messages').appendChild(el);
		scrollBottom();
		return el;
	}

	function showError(e) {
		console.error('[VibeCodeWP]', e);
		// Можно сделать toast — пока alert.
		if (window.console) console.warn('VibeCodeWP error:', e.message || e);
	}

	// Лёгкий тост-уведомление (без зависимостей): короткое сообщение внизу экрана.
	// Используется тумблером «Песочница» и другими переключателями режима чата.
	function vwToast(msg, kind) {
		if (!msg) return;
		var host = document.getElementById('vw-toast-host');
		if (!host) {
			host = document.createElement('div');
			host.id = 'vw-toast-host';
			host.className = 'vw-toast-host';
			document.body.appendChild(host);
		}
		var el = document.createElement('div');
		el.className = 'vw-toast' + (kind ? ' vw-toast--' + kind : '');
		el.textContent = msg;
		host.appendChild(el);
		setTimeout(function() { el.classList.add('vw-toast--hide'); }, 3200);
		setTimeout(function() { el.remove(); }, 3700);
	}

	// --- Модалка файлов ---
	function openFilesModal() {
		if (!state.currentChatId) return;
		api('vibecodewp_files_list', { chat_id: state.currentChatId }).then((d) => {
			const tbody = $('#vibewp-files-table tbody');
			tbody.innerHTML = '';
			const files = d.files || [];
			const rollAll = $('#vibewp-rollback-all');
			const hasApplied = files.some((f) => parseInt(f.applied, 10) === 1);
			// Кнопка-переключатель: есть применённые → «Откатить всё»; иначе есть
			// откаченные, которые можно вернуть → «Вернуть всё» (парная операция).
			const hasReapplyable = files.some((f) => parseInt(f.applied, 10) === 0 && parseInt(f.can_reapply, 10) === 1);
			if (rollAll) {
				const mode = (!hasApplied && hasReapplyable) ? 'reapply' : 'rollback';
				rollAll.dataset.mode = mode;
				rollAll.disabled = !(hasApplied || hasReapplyable);
				rollAll.innerHTML = '<span aria-hidden="true">' + (mode === 'reapply' ? '↪' : '↩') + '</span> ' +
					escapeHtml(mode === 'reapply' ? t('ui.reapplyAll') : t('ui.rollbackAll'));
				const hint = rollAll.parentNode ? rollAll.parentNode.querySelector('.vw-toolbar-hint') : null;
				if (hint) hint.textContent = mode === 'reapply' ? t('ui.reapplyAllHint') : t('ui.rollbackAllHint');
			}
			if (!files.length) {
				tbody.innerHTML = '<tr><td colspan="4">' + escapeHtml(t('ui.noChanges')) + '</td></tr>';
			}
			files.forEach((f) => {
				const tr = document.createElement('tr');
				const applied = parseInt(f.applied, 10) === 1;
				const canReapply = parseInt(f.can_reapply, 10) === 1;
				// Кнопка-переключатель: применено → «Откатить»; откачено и есть
				// изменённое содержимое → «Применить снова»; иначе → «Откатено» (disabled).
				let actionBtn;
				if (applied) {
					actionBtn = '<button class="button button-small vibewp-btn-rollback" data-id="' + f.id + '">' + escapeHtml(t('ui.rollbackBtn')) + '</button>';
				} else if (canReapply) {
					actionBtn = '<button class="button button-small vibewp-btn-reapply" data-id="' + f.id + '">' + escapeHtml(t('ui.reapplyBtn')) + '</button>';
				} else {
					actionBtn = '<button class="button button-small" data-id="' + f.id + '" disabled>' + escapeHtml(t('ui.rolledBack')) + '</button>';
				}
				// Кнопка «Изменения» (diff) — только на dev-уровне.
				const diffBtnHtml = (LEVEL === 'dev')
					? '<button class="button button-small vibewp-btn-diff" data-id="' + f.id + '">' + escapeHtml(t('ui.diffBtn')) + '</button> '
					: '';
				tr.innerHTML =
					'<td class="vibewp-file-path">' + escapeHtml(f.file_path) + '</td>' +
					'<td><span class="vibewp-action-' + escapeHtml(f.action) + '">' + escapeHtml(f.action) + '</span></td>' +
					'<td>' + escapeHtml(f.created_at) + '</td>' +
					'<td class="vibewp-file-actions">' + diffBtnHtml + actionBtn + '</td>';

				const rb = tr.querySelector('.vibewp-btn-rollback');
				if (rb) rb.addEventListener('click', () => {
					if (!confirm(t('ui.confirmRollback'))) return;
					api('vibecodewp_rollback', { backup_id: f.id }).then(() => openFilesModal()).catch(showError);
				});
				const ra = tr.querySelector('.vibewp-btn-reapply');
				if (ra) ra.addEventListener('click', () => {
					if (!confirm(t('ui.confirmReapply'))) return;
					api('vibecodewp_reapply', { backup_id: f.id }).then(() => openFilesModal()).catch(showError);
				});
				tbody.appendChild(tr);

				// Строка с построчным diff — только на dev-уровне.
				if (LEVEL === 'dev') {
					const diffRow = document.createElement('tr');
					diffRow.className = 'vibewp-diff-row';
					diffRow.style.display = 'none';
					diffRow.innerHTML = '<td colspan="4"><div class="vibewp-diff-box">' + escapeHtml(t('ui.loading')) + '</div></td>';
					const diffBtn = tr.querySelector('.vibewp-btn-diff');
					if (diffBtn) diffBtn.addEventListener('click', () => toggleDiff(f.id, diffRow));
					tbody.appendChild(diffRow);
				}
			});
			refreshContextFiles();
			// Создать overlay для затемнения фона.
			const modal = $('#vibewp-files-modal');
			if (!modal.previousElementSibling || !modal.previousElementSibling.classList.contains('vw-modal-overlay')) {
				const overlay = document.createElement('div');
				overlay.className = 'vw-modal-overlay';
				overlay.addEventListener('click', (e) => {
					if (e.target === overlay) closeFilesModal();
				});
				modal.parentNode.insertBefore(overlay, modal);
			}
			modal.style.display = 'flex';
		}).catch(showError);
	}

	// Показать/скрыть построчный diff для бэкапа (кэшируем в строке).
	function toggleDiff(backupId, diffRow) {
		const box = diffRow.querySelector('.vibewp-diff-box');
		if (diffRow.style.display === 'none') {
			diffRow.style.display = '';
			if (box.dataset.loaded) return;
			api('vibecodewp_file_diff', { backup_id: backupId }).then((d) => {
				box.innerHTML = renderLineDiff(d.original || '', d.current || '');
				box.dataset.loaded = '1';
			}).catch((e) => { box.textContent = t('ui.errorPrefix') + ' ' + e.message; });
		} else {
			diffRow.style.display = 'none';
		}
	}

	// Построчный unified-diff через LCS (достаточно для типичных файлов).
	function renderLineDiff(original, current) {
		const a = original.split('\n');
		const b = current.split('\n');
		const n = a.length, m = b.length;
		// LCS-таблица (ограничим размер, чтобы не подвесить браузер на больших файлах).
		if (n * m > 4000000) {
			return '<pre class="vibewp-diff-fallback">' + escapeHtml(t('ui.diffTooBig', n, m)) + '</pre>';
		}
		const dp = [];
		for (let i = n; i >= 0; i--) {
			dp[i] = new Array(m + 1).fill(0);
		}
		for (let i = n - 1; i >= 0; i--) {
			for (let j = m - 1; j >= 0; j--) {
				dp[i][j] = a[i] === b[j] ? dp[i + 1][j + 1] + 1 : Math.max(dp[i + 1][j], dp[i][j + 1]);
			}
		}
		let i = 0, j = 0;
		const rows = [];
		while (i < n && j < m) {
			if (a[i] === b[j]) { rows.push(['ctx', a[i]]); i++; j++; }
			else if (dp[i + 1][j] >= dp[i][j + 1]) { rows.push(['del', a[i]]); i++; }
			else { rows.push(['add', b[j]]); j++; }
		}
		while (i < n) { rows.push(['del', a[i]]); i++; }
		while (j < m) { rows.push(['add', b[j]]); j++; }

		// Сворачиваем длинные неизменённые участки.
		const out = [];
		for (let k = 0; k < rows.length; k++) {
			const [type, line] = rows[k];
			if (type === 'ctx') {
				// показать не более 3 контекстных строк подряд вокруг изменений
				const prevChanged = k > 0 && rows[k - 1][0] !== 'ctx';
				const nextChanged = k < rows.length - 1 && rows[k + 1][0] !== 'ctx';
				let runStart = k;
				while (runStart > 0 && rows[runStart - 1][0] === 'ctx') runStart--;
				const runIdx = k - runStart;
				let runEnd = k;
				while (runEnd < rows.length - 1 && rows[runEnd + 1][0] === 'ctx') runEnd++;
				const runLen = runEnd - runStart + 1;
				const nearChange = runIdx < 3 || (runEnd - k) < 3 || prevChanged || nextChanged;
				if (runLen > 6 && !nearChange) {
					if (out.length && out[out.length - 1][0] === 'skip') continue;
					out.push(['skip', '…']);
					continue;
				}
				if (runLen > 6 && runIdx >= 3 && (runEnd - k) >= 3) {
					if (!(out.length && out[out.length - 1][0] === 'skip')) out.push(['skip', '…']);
					continue;
				}
			}
			out.push([type, line]);
		}

		const html = out.map(([type, line]) => {
			const sign = type === 'add' ? '+' : (type === 'del' ? '−' : (type === 'skip' ? '' : ' '));
			const cls = 'vibewp-diff-' + type;
			return '<div class="' + cls + '"><span class="vibewp-diff-sign">' + sign + '</span>' + escapeHtml(line) + '</div>';
		}).join('');
		return '<div class="vibewp-diff">' + html + '</div>';
	}

	function closeFilesModal() {
		const modal = $('#vibewp-files-modal');
		modal.style.display = 'none';
		// Удалить overlay, если он был создан.
		if (modal.previousElementSibling && modal.previousElementSibling.classList.contains('vw-modal-overlay')) {
			modal.previousElementSibling.remove();
		}
	}

	function rollbackAll() {
		if (!state.currentChatId) return;
		if (!confirm(t('ui.confirmRollbackAll'))) return;
		api('vibecodewp_rollback_all', { chat_id: state.currentChatId }).then((d) => {
			alert(t('ui.rolledBackCount', (d.count || 0)));
			openFilesModal();
		}).catch(showError);
	}

	// «Вернуть всё»: повторно применить все откаченные изменения чата (парно к rollbackAll).
	function reapplyAll() {
		if (!state.currentChatId) return;
		if (!confirm(t('ui.confirmReapplyAll'))) return;
		api('vibecodewp_reapply_all', { chat_id: state.currentChatId }).then((d) => {
			alert(t('ui.reappliedCount', (d.count || 0)));
			openFilesModal();
		}).catch(showError);
	}

	// --- Очередь сообщений (localStorage, авто-отправка после завершения) ---
	function queueKey() { return 'vibecodewp_queue_' + state.currentChatId; }

	function loadQueue() {
		state.queue = [];
		try {
			const raw = window.localStorage.getItem(queueKey());
			const arr = raw ? JSON.parse(raw) : [];
			if (Array.isArray(arr)) {
				state.queue = arr
					.filter((x) => typeof x === 'string' && x.trim() !== '')
					.map((x) => ({ id: 'q' + Math.random().toString(36).slice(2, 9), text: x }));
			}
		} catch (e) { state.queue = []; }
		renderQueue();
	}

	function saveQueue() {
		try {
			window.localStorage.setItem(queueKey(), JSON.stringify(state.queue.map((q) => q.text)));
		} catch (e) { /* localStorage недоступен — очередь живёт только в памяти */ }
	}

	function enqueue(text, attachments = []) {
		text = String(text || '').trim();
		// Файл без текста — тоже валидное сообщение. Вложения держим в памяти:
		// data_url (base64) в localStorage не кладём — после перезагрузки останется текст.
		if (!text && attachments.length === 0) return;
		state.queue.push({ id: 'q' + Math.random().toString(36).slice(2, 9), text: text, attachments: attachments });
		saveQueue();
		renderQueue();
	}

	function removeFromQueue(id) {
		state.queue = state.queue.filter((q) => q.id !== id);
		saveQueue();
		renderQueue();
	}

	function renderQueue() {
		const box = $('#vibewp-queue');
		if (!box) return;
		box.innerHTML = '';
		if (!state.queue.length) { box.hidden = true; return; }
		box.hidden = false;
		const label = document.createElement('span');
		label.className = 'vibewp-queue-label';
		label.textContent = t('ui.queueHint');
		box.appendChild(label);
		state.queue.forEach((q) => {
			const chip = document.createElement('span');
			chip.className = 'vibewp-queue-chip';
			// Файл без текста: показываем скрепку с именем, чтобы чип не был пустым.
			const label = q.text || ('📎 ' + attachmentDisplayName((q.attachments || [])[0]));
			chip.title = label;
			const txt = document.createElement('span');
			txt.className = 'vibewp-queue-chip-text';
			txt.textContent = label;
			chip.appendChild(txt);
			const x = document.createElement('button');
			x.type = 'button';
			x.className = 'vibewp-queue-chip-x';
			x.title = t('ui.queueRemove');
			x.textContent = '×';
			x.addEventListener('click', () => removeFromQueue(q.id));
			chip.appendChild(x);
			box.appendChild(chip);
		});
	}

	// После штатного завершения запуска — отправить следующее сообщение из очереди.
	// (При остановке пользователем очередь НЕ авто-отправляется.)
	function maybeSendNext() {
		if (state.sending || !state.queue.length) return;
		const next = state.queue.shift();
		saveQueue();
		renderQueue();
		sendText(next.text, next.attachments || []);
	}

	// --- Управление запуском: UI кнопок, безопасный стоп, баннер ---
	// Единая кнопка остановки: во время работы это «Остановить» (мягко). После
	// нажатия агент добирает текущий шаг, кнопка превращается в яркий «Стоп»,
	// который немедленно обрывает запуск (через предупреждение).
	function updateStopButton() {
		const b = $('#vibewp-btn-stop');
		if (!b) return;
		if (state.stopping) {
			b.classList.add('vw-btn--stop--hard');
			b.textContent = t('ui.stop');
		} else {
			b.classList.remove('vw-btn--stop--hard');
			b.textContent = t('ui.stopSoft');
		}
	}

	function setSendingUI(on) {
		const stopBtn = $('#vibewp-btn-stop');
		const sendBtn = $('#vibewp-send');
		const hint = $('#vibewp-composer-hint');
		if (stopBtn) {
			stopBtn.style.display = on ? '' : 'none';
			stopBtn.disabled = false;
		}
		// Переключить подпись/вид кнопки по состоянию мягкого стопа.
		updateStopButton();
		// Во время работы надпись «Отправить» плавно сворачивается — остаётся только
		// стрелка (отправка в очередь): видно, что агент занят.
		if (sendBtn) sendBtn.classList.toggle('vw-btn--send-busy', !!on);
		// Во время работы «Отправить» не стартует новый запуск, а ставит в очередь.
		if (hint) hint.textContent = on ? t('ui.sendQueued') : t('ui.composerHint');
		// Кнопки «вернуться сюда» блокируются на время работы агента.
		$$('.vw-revert-btn').forEach((b) => { b.disabled = !!on; });
		// Перерисовать список: спиннер у активного работающего чата.
		renderChats();
	}

	function endRun() {
		if (LEVEL === 'pro') liveFold(); // конец запуска (успех/обрыв) — сворачиваем живой сегмент
		state.sending = false;
		state.stopping = false;
		setSendingUI(false);
	}

	// Клик по единой кнопке: сначала мягкий стоп («Остановить»), затем — пока агент
	// добирает шаг — та же кнопка становится ярким «Стоп» и обрывает запуск сразу.
	function onStopClick() {
		if (!state.sending) return;
		if (state.stopping) { hardStop(); } else { requestStop(); }
	}

	// Мягкая остановка: не прерываем текущий fetch (это и есть безопасно) — лишь
	// перестаём планировать следующий шаг, показываем «останавливаю…» и превращаем
	// кнопку в яркий «Стоп» для немедленного обрыва.
	function requestStop() {
		if (!state.sending || state.stopping) return;
		state.stopping = true;
		updateStopButton();
		const ptext = document.querySelector('.vibewp-processing-text');
		if (ptext) ptext.textContent = t('ui.stopping');
	}

	// Завершить остановленный запуск: маркер «Остановлено» + health_check на сервере.
	// Если сайт сломан (php_fatal / не-2xx-3xx) — показываем баннер с откатом ЭТОГО запуска.
	function finalizeStop(processing) {
		if (processing) processing.remove();
		if (state.stopFinalizing) return;
		state.stopFinalizing = true;
		api('vibecodewp_stop', { chat_id: state.currentChatId }).then((d) => {
			appendMessage({ role: 'assistant', content: '⏹ ' + t('ui.stopped'), meta: { stopped: true } });
			const health = (d && d.health) ? d.health : { ok: true };
			if (!health.ok || health.php_fatal) showStopBanner(); else hideStopBanner();
			refreshContextFiles();
		}).catch((e) => {
			showError(e);
			appendMessage({ role: 'assistant', content: '⏹ ' + t('ui.stopped'), meta: { stopped: true } });
		}).then(() => {
			state.stopFinalizing = false;
			endRun();
			refreshChats();
		});
	}

	function showStopBanner() { const b = $('#vibewp-stop-banner'); if (b) b.hidden = false; }
	function hideStopBanner() { const b = $('#vibewp-stop-banner'); if (b) b.hidden = true; }

	// Откат изменений ЭТОГО запуска (бэкапы с id > runBaseBackupId) из баннера.
	function rollbackRun() {
		if (!state.currentChatId) return;
		api('vibecodewp_rollback_run', { chat_id: state.currentChatId, since: state.runBaseBackupId }).then((d) => {
			hideStopBanner();
			alert(t('ui.rolledBackCount', (d.count || 0)));
			refreshChats();
		}).catch(showError);
	}

	// Немедленный стоп: прерываем клиентский цикл без плавного завершения шага.
	// Серверный health_check всё равно дёргаем — если сайт сломан, показываем баннер отката.
	function hardStop() {
		if (!state.sending || state.stopFinalizing) return;
		if (!confirm(t('ui.confirmHardStop'))) return;
		stopRunNow();
	}

	// Немедленный стоп без собственного диалога: вызывает hardStop (после своего
	// подтверждения) и гейт смены чата (у него свой текст). Серверный health_check
	// всё равно дёргаем — если сайт сломан, показываем баннер отката.
	function stopRunNow() {
		if (!state.sending || state.stopFinalizing) return;
		state.sending = false;   // следующий tickLoop сразу завершится
		state.stopping = false;
		const proc = document.querySelector('.vibewp-processing-msg');
		if (proc) proc.remove();
		api('vibecodewp_stop', { chat_id: state.currentChatId }).then((d) => {
			appendMessage({ role: 'assistant', content: '⏹ ' + t('ui.stoppedNow'), meta: { stopped: true } });
			const health = (d && d.health) ? d.health : { ok: true };
			if (!health.ok || health.php_fatal) showStopBanner(); else hideStopBanner();
			refreshContextFiles();
		}).catch((e) => {
			showError(e);
			appendMessage({ role: 'assistant', content: '⏹ ' + t('ui.stoppedNow'), meta: { stopped: true } });
		}).then(() => {
			endRun();
			refreshChats();
		});
	}

	// Гейт смены/создания чата, пока агент работает: предупредить так же, как при
	// уходе со страницы (beforeunload), — «или остаёмся, или соглашаемся на жёсткий
	// стоп». Молча переключать нельзя: непредсказуемый обрыв шага и потерянная
	// часть прогона в чужом чате. Согласие = stopRunNow() до смены currentChatId.
	function guardRunningRun() {
		if (!state.sending) return true;
		if (!confirm(t('ui.confirmSwitchChat'))) return false;
		stopRunNow();
		return true;
	}

	// Возврат к промту («как в Курсоре»): откатить файлы и удалить сообщения,
	// начиная с этого промта. Небратимо — поэтому через предупреждение.
	function revertToMessage(messageId) {
		if (!state.currentChatId || !messageId || state.sending) return;
		if (!confirm(t('ui.confirmRevertHere'))) return;
		api('vibecodewp_revert_to', { chat_id: state.currentChatId, message_id: messageId }).then(() => {
			reloadMessages().then(() => {
				refreshContextFiles();
				refreshChats();
				// loadChatCredits убран: стоимость показывается через баланс подписки.
			}).catch(showError);
		}).catch((e) => {
			showError(e);
			appendMessage({ role: 'assistant', content: '⚠️ ' + e.message, meta: { error: true } });
			// Ошибка могла быть тарифной: блокировку шлюза сервер уже запомнил,
			// забираем её в баннер без перезагрузки страницы.
			refreshGwStatus();
		});
	}

	// --- Модалка серой зоны ---
	function openGrayModal(riskNote) {
		$('#vibewp-gray-risk').textContent = riskNote || '';
		$('#vibewp-gray-modal').style.display = 'flex';
	}
	function closeGrayModal() {
		$('#vibewp-gray-modal').style.display = 'none';
	}
	function grayDecision(accept) {
		const chatId = state.currentChatId;
		api('vibecodewp_confirm_gray', { chat_id: chatId, accept: accept ? 1 : 0 }).then((d) => {
			closeGrayModal();
			if (accept) {
				// Перерисовать ленту (у сообщения снимется «ждёт подтверждения») и запустить цикл.
				reloadMessages().then(() => beginTicking()).catch(() => beginTicking());
			} else {
				reloadMessages().catch(showError);
				refreshChats();
			}
		}).catch(showError);
	}

	// --- AT-7: авто-рекомендация типа агента ---
	// Дешёвый keyword-классификатор на бэке; показываем виджет только при выбранном
	// Auto, с debounce по вводу. Никакого навязывания: [Использовать] [Оставить Auto].
	function initAgentRecommend() {
		const input = $('#vibewp-input');
		const widget = $('#vibewp-agent-recommend');
		if (!input || !widget) return;

		let timer = null;
		let dismissedFor = null; // текст, для которого нажали «Оставить Auto»

		function hideRec() {
			widget.hidden = true;
			widget.innerHTML = '';
		}

		function renderRec(rec) {
			if (!rec || !rec.type || rec.type === currentTaskType) { hideRec(); return; }
			widget.innerHTML = '';
			const inner = document.createElement('div');
			inner.className = 'vw-agent-recommend__inner';

			const img = document.createElement('img');
			img.src = getAgentImgUrl(rec.type);
			img.alt = '';
			img.width = 20;
			img.height = 20;

			const label = document.createElement('span');
			label.className = 'vw-agent-recommend__text';
			label.textContent = t('ui.recommendAgent', rec.name);

			const useBtn = document.createElement('button');
			useBtn.type = 'button';
			useBtn.className = 'vw-agent-recommend__use';
			useBtn.textContent = t('ui.recommendUse');

			const keepBtn = document.createElement('button');
			keepBtn.type = 'button';
			keepBtn.className = 'vw-agent-recommend__keep';
			keepBtn.textContent = t('ui.recommendKeep');

			useBtn.addEventListener('click', () => {
				const type = rec.type;
				if (state.currentChatId) {
					api('vibecodewp_set_task_type', { chat_id: state.currentChatId, task_type: type })
						.then(() => { updateAgentUI(type); updateChatTaskType(state.currentChatId, type); renderChats(); })
						.catch(() => updateAgentUI(type));
				} else {
					updateAgentUI(type);
				}
				hideRec();
			});
			keepBtn.addEventListener('click', () => { dismissedFor = input.value; hideRec(); });

			inner.appendChild(img);
			inner.appendChild(label);
			inner.appendChild(useBtn);
			inner.appendChild(keepBtn);
			widget.appendChild(inner);
			widget.hidden = false;
		}

		input.addEventListener('input', () => {
			const text = input.value.trim();
			// Рекомендация только для Auto и осмысленного текста.
			if (currentTaskType !== 'auto' || text.length < 8 || text === dismissedFor) {
				if (!widget.hidden) hideRec();
				return;
			}
			clearTimeout(timer);
			timer = setTimeout(() => {
				api('vibecodewp_recommend_agent', { text: text, task_type: 'auto' })
					.then((d) => renderRec(d && d.recommend ? d.recommend : null))
					.catch(() => {});
			}, 450);
		});
	}

	// --- Загрузка файлов в чат (v0.10.8) ---
	const pendingAttachments = []; // Массив загруженных файлов: {type, name, url, data_url, content, mime, size}

	function initAttachmentUpload() {
		const attachBtn = $('#vibewp-btn-attach');
		const fileInput = $('#vibewp-file-input');
		const composer = $('#vibewp-composer');

		if (!attachBtn || !fileInput) return;

		// Клик по кнопке → открытие диалога выбора файла или модалка тарифов.
		// Скрепка Free не disabled (иначе клик не доходит): она помечена data-locked.
		attachBtn.addEventListener('click', () => {
			if (attachBtn.dataset.locked === '1') {
				showUpgradeModal();
				return;
			}
			fileInput.click();
		});

		// Выбор файла через диалог.
		fileInput.addEventListener('change', (e) => {
			if (e.target.files.length > 0) {
				handleFileUpload(e.target.files[0]);
				e.target.value = ''; // Сброс для повторной загрузки того же файла.
			}
		});

		// Drag & drop в композер.
		if (composer) {
			composer.addEventListener('dragover', (e) => {
				e.preventDefault();
				composer.classList.add('vw-composer--dragover');
			});
			composer.addEventListener('dragleave', () => {
				composer.classList.remove('vw-composer--dragover');
			});
			composer.addEventListener('drop', (e) => {
				e.preventDefault();
				composer.classList.remove('vw-composer--dragover');
				if (e.dataTransfer.files.length > 0) {
					handleFileUpload(e.dataTransfer.files[0]);
				}
			});
		}
	}

	function handleFileUpload(file) {
		// Drag&drop — тот же путь в чат, что и скрепка: на Free он заблокирован.
		const attachBtn = $('#vibewp-btn-attach');
		if (attachBtn && attachBtn.dataset.locked === '1') {
			showUpgradeModal();
			return;
		}
		// Проверка размера (5 МБ).
		const maxSize = 5 * 1024 * 1024;
		if (file.size > maxSize) {
			showError(t('svc.fileTooLarge'));
			return;
		}

		// Проверка типа.
		const ext = file.name.split('.').pop().toLowerCase();
		const allowedImage = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
		const allowedText = ['txt', 'csv', 'json', 'xml', 'md'];
		const isImage = allowedImage.includes(ext) || file.type.startsWith('image/');
		const isText = allowedText.includes(ext) || file.type.startsWith('text/');

		if (!isImage && !isText) {
			showError(t('svc.unsupportedFileType'));
			return;
		}

		// Функция загрузки после получения chatId.
		const doUpload = (chatId) => {
			const formData = new FormData();
			formData.append('action', 'vibecodewp_upload_attachment');
			formData.append('file', file);
			formData.append('chat_id', chatId);
			formData.append('nonce', API.nonce);

			fetch(API.ajaxUrl, {
				method: 'POST',
				body: formData,
			})
				.then((r) => r.json())
				.then((d) => {
					console.log('[VibeCodeWP] Upload response:', d);
					if (!d.success) {
						showError(d.data?.message || t('svc.uploadFailed'));
						return;
					}
					pendingAttachments.push(d.data);
					console.log('[VibeCodeWP] Pending attachments:', pendingAttachments);
					renderAttachmentPreview();
				})
				.catch((err) => {
					console.error('[VibeCodeWP] Upload error:', err);
					showError(t('svc.uploadFailed'));
				});
		};

		// Если нет чата — создаём автоматически.
		if (state.currentChatId) {
			doUpload(state.currentChatId);
		} else {
			createChat()
				.then((d) => {
					state.currentChatId = d.id;
					return refreshChats().then(() => doUpload(d.id));
				})
				.catch((e) => { if (!e.chatLimit) showError(e); });
		}
	}

	/**
	 * Полное имя прикреплённого файла для показа человеку. `name` — очищенное
	 * уникальное имя на диске (в нём могут быть добавлены суффиксы -1, -2),
	 * `original_name` — то, как файл назвал пользователь.
	 */
	function attachmentDisplayName(att) {
		if (!att) return '';
		return att.original_name || att.name || '';
	}

	function renderAttachmentPreview() {
		let preview = $('#vibewp-attachments-preview');
		if (!preview) {
			preview = document.createElement('div');
			preview.id = 'vibewp-attachments-preview';
			preview.className = 'vw-attachments-preview';
			const composer = $('#vibewp-composer');
			if (composer) composer.insertBefore(preview, composer.firstChild);
		}

		if (pendingAttachments.length === 0) {
			preview.innerHTML = '';
			preview.style.display = 'none';
			return;
		}

		preview.style.display = 'flex';
		preview.innerHTML = pendingAttachments
			.map((att, idx) => {
				if (att.type === 'image') {
					const nm = escapeHtml(attachmentDisplayName(att));
					return `<div class="vw-attachment-item vw-attachment-image">
						<img src="${att.data_url}" alt="${nm}" title="${nm}">
						<button type="button" class="vw-attachment-remove" data-idx="${idx}">&times;</button>
					</div>`;
				} else {
					return `<div class="vw-attachment-item vw-attachment-file">
						<span class="vw-attachment-icon">📄</span>
						<span class="vw-attachment-name">${escapeHtml(attachmentDisplayName(att))}</span>
						<button type="button" class="vw-attachment-remove" data-idx="${idx}">&times;</button>
					</div>`;
				}
			})
			.join('');

		// Обработчики удаления.
		preview.querySelectorAll('.vw-attachment-remove').forEach((btn) => {
			btn.addEventListener('click', (e) => {
				const idx = parseInt(e.target.dataset.idx, 10);
				pendingAttachments.splice(idx, 1);
				renderAttachmentPreview();
			});
		});
	}

	// --- Init ---
	document.addEventListener('DOMContentLoaded', () => {
		// Делегированный обработчик кнопки «Копировать» для блоков кода.
		document.addEventListener('click', (e) => {
			const btn = e.target.closest('.vibewp-code-copy');
			if (!btn) return;
			const code = btn.getAttribute('data-code') || '';
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(code).then(() => {
					const orig = btn.innerHTML;
					const copiedText = t('ui.copied');
					btn.textContent = '✓ ' + copiedText;
					setTimeout(() => { btn.innerHTML = orig; }, 1500);
				});
			}
		});

		// При загрузке страницы — обновляем подписку с шлюза (не из кэша).
		refreshGwStatus(true);
		// Если сюда вернулись из платёжной — допрашиваем шлюз, не полагаясь на то,
		// что вебхул уже успел пройти.
		gwBillingReturnHint();
		// Селектор режима (fast/auto/deep) — сегмент-переключатель из трёх кнопок;
		// активный сегмент подсвечивается, залоченный тарифом открывает модалку тарифов.
		const modeSeg = $('#vibewp-mode-wrap');
		if (modeSeg && $$('.vw-mode-option', modeSeg).length) {
			setModeActive(API.mode);
			$$('.vw-mode-option', modeSeg).forEach((opt) => {
				opt.addEventListener('click', () => {
					// Режим заблокирован тарифом — то же окно с тарифами, что у агентов.
					if (opt.dataset.locked === '1') {
						showModeLockedModal(opt.dataset.label || opt.dataset.mode);
						return;
					}
					if (opt.dataset.mode === API.mode) return;
					persistMode(opt.dataset.mode);
				});
			});
		}

		// Залоченные тарифом тогглы «Контекст» и «План»: клик по плашке — модалка тарифов.
		// Инпуты при этом остаются disabled, поэтому состояние переключателя не меняется.
		['.vw-composer-context-toggle', '.vw-composer-plan-toggle'].forEach((sel) => {
			const wrap = $(sel);
			if (!wrap) return;
			wrap.addEventListener('click', (e) => {
				if (wrap.dataset.locked !== '1') return;
				e.preventDefault();
				e.stopPropagation();
				showUpgradeModal();
			});
		});

		// Context toggle (вкл/выкл контекст-снимок)
		const ctxToggle = $('#vibewp-context-toggle');
		if (ctxToggle) {
			ctxToggle.addEventListener('change', () => {
				if (!state.currentChatId) {
					ctxToggle.checked = !ctxToggle.checked; // revert
					return;
				}
				const enabled = ctxToggle.checked;
				api('vibecodewp_set_context_enabled', {
					chat_id: state.currentChatId,
					enabled: enabled ? 1 : 0
				}).then(() => {
					console.log('[VibeCodeWP] Context', enabled ? 'enabled' : 'disabled');
				}).catch((err) => {
					console.error('[VibeCodeWP] Context toggle error:', err);
					ctxToggle.checked = !enabled; // revert
				});
			});
		}

		// План-режим (п.23): планировать каждую задачу до правок.
		const planToggle = $('#vibewp-plan-toggle');
		if (planToggle) {
			planToggle.addEventListener('change', () => {
				if (!state.currentChatId) {
					planToggle.checked = !planToggle.checked; // revert
					return;
				}
				const enabled = planToggle.checked;
				api('vibecodewp_set_plan_mode', {
					chat_id: state.currentChatId,
					enabled: enabled ? 1 : 0
				}).then(() => {
					state.planMode = enabled;
				}).catch((err) => {
					console.error('[VibeCodeWP] Plan mode toggle error:', err);
					planToggle.checked = !enabled; // revert
				});
			});
		}

		// Автовыполнение (п.23): прогонять этапы плана непрерывно, без пауз между ними.
		const planAutoToggle = $('#vibewp-plan-auto-toggle');
		if (planAutoToggle) {
			planAutoToggle.addEventListener('change', () => {
				if (!state.currentChatId) {
					planAutoToggle.checked = !planAutoToggle.checked; // revert
					return;
				}
				const enabled = planAutoToggle.checked;
				api('vibecodewp_set_plan_auto', {
					chat_id: state.currentChatId,
					enabled: enabled ? 1 : 0
				}).then(() => {
					state.planAuto = enabled;
				}).catch((err) => {
					console.error('[VibeCodeWP] Plan auto toggle error:', err);
					planAutoToggle.checked = !enabled; // revert
				});
			});
		}

		// Песочница (общая, флаг per-chat): вкл — все правки чата идут в изоляцию.
		// При первом включении, если песочница ещё не создана, открываем модалку
		// создания и НЕ включаем флаг: включить можно, когда она станет активной.
		const sandboxToggle = $('#vibewp-sandbox-toggle');
		if (sandboxToggle) {
			sandboxToggle.addEventListener('change', () => {
				if (!state.currentChatId) {
					sandboxToggle.checked = !sandboxToggle.checked; // revert
					return;
				}
				const enabled = sandboxToggle.checked;
				if (!enabled) {
					// Выключение — всегда разрешено: чат возвращается в боевой режим.
					api('vibecodewp_set_sandbox_enabled', { chat_id: state.currentChatId, enabled: 0 })
						.then(() => { state.sandboxEnabled = false; vwToast(t('ui.sandboxToggleOff')); })
						.catch((err) => { console.error('[VibeCodeWP] Sandbox toggle error:', err); sandboxToggle.checked = true; });
					return;
				}
				// Включение: проверяем, активна ли общая песочница.
				api('vibecodewp_sandbox_status', { chat_id: state.currentChatId }).then((d) => {
					const canMode = (d && d.can && d.can.mode) || 'off';
					if ('preview' === canMode) {
						// Lite «Предпросмотр»: настоящей изоляции нет, флаг лишь сообщает
						// агенту, что правки надо делать на скрытой тест-странице, а
						// перенос на боевую — только после явного одобрения пользователя.
						// Сервер в ответ на set_sandbox_enabled сам создаёт тест-страницу.
						return api('vibecodewp_set_sandbox_enabled', { chat_id: state.currentChatId, enabled: 1 })
							.then((r) => {
								state.sandboxEnabled = true;
								const pvOk = !!(r && r.preview_mode && r.preview && r.preview.ok);
								// Сервер вернул id созданной тест-страницы — карточка становится цветной.
								state.previewPageId = (r && r.preview && r.preview.page_id) || state.previewPageId || 0;
								updateSandboxCard();
								vwToast(pvOk ? t('ui.previewToggleOn') : t('ui.sandboxToggleGone'), pvOk ? 'ok' : 'warn');
							})
							.catch((err) => { console.error('[VibeCodeWP] Preview toggle error:', err); sandboxToggle.checked = false; });
					}
					if (!d || !d.is_active || 'full' !== canMode) {
						// Песочницы нет — откатываем тумблер. Создать можно только в full:
						// virtual (хостинг ограничивает exec/SQLite) объясняем причиной
						// из Capability Probe вместо открытия бессмысленного окна создания.
						sandboxToggle.checked = false;
						if ('full' !== canMode) {
							vwToast((d && d.can && d.can.reason) || t('ui.sandboxToggleGone'), 'warn');
							return;
						}
						vwToast(t('ui.sandboxToggleCreate'), 'warn');
						openSandboxModal();
						return;
					}
					return api('vibecodewp_set_sandbox_enabled', { chat_id: state.currentChatId, enabled: 1 })
						.then((r) => {
							state.sandboxEnabled = true;
							vwToast((r && r.sandbox_isolated) ? t('ui.sandboxToggleOn') : t('ui.sandboxToggleGone'), (r && r.sandbox_isolated) ? 'ok' : 'warn');
						});
				}).catch((err) => {
					console.error('[VibeCodeWP] Sandbox toggle error:', err);
					sandboxToggle.checked = false; // revert
				});
			});
		}

		// Кнопки панели плана (п.23)
		$on('#vibewp-btn-plan-approve', 'click', approvePlan);
		$on('#vibewp-btn-plan-edit', 'click', openPlanEditor);
		$on('#vibewp-btn-plan-cancel', 'click', closePlanEditor);
		$on('#vibewp-btn-plan-save', 'click', savePlanEdits);
		$on('#vibewp-plan-clear', 'click', () => {
			if (!state.currentChatId) return;
			if (!confirm(t('ui.confirmPlanCancel'))) return;
			api('vibecodewp_plan_cancel', { chat_id: state.currentChatId }).then(() => renderPlan(null)).catch(showError);
		});
		$on('#vibewp-btn-plan-add', 'click', () => {
			const box = $('#vibewp-plan-editor-tasks');
			if (box) box.appendChild(planEditRow({}));
		});

		// --- Селектор агента (тип задачи) ---

		// Клик по кнопке — открыть/закрыть dropdown
		const agentBtn = $('#vibewp-agent-select-btn');
		const agentDropdown = $('#vibewp-agent-dropdown');
		if (agentBtn && agentDropdown) {
			agentBtn.addEventListener('click', (e) => {
				e.stopPropagation();
				const isOpen = !agentDropdown.hidden;
				agentDropdown.hidden = isOpen;
				agentBtn.classList.toggle('open', !isOpen);
			});

			// Клик по опции — выбрать агента
			$$('.vw-agent-option', agentDropdown).forEach((opt) => {
				opt.addEventListener('click', () => {
					const type = opt.dataset.type;
					
					// T-8: проверка на заблокированного агента
					if (opt.dataset.locked === '1') {
						showAgentLockedModal(type);
						agentDropdown.hidden = true;
						agentBtn.classList.remove('open');
						return;
					}
					
					if (!state.currentChatId) {
						updateAgentUI(type);
						agentDropdown.hidden = true;
						agentBtn.classList.remove('open');
						return;
					}
					api('vibecodewp_set_task_type', {
						chat_id: state.currentChatId,
						task_type: type
					}).then(() => {
						updateAgentUI(type);
						updateChatTaskType(state.currentChatId, type);
						renderChats();
						agentDropdown.hidden = true;
						agentBtn.classList.remove('open');
						console.log('[VibeCodeWP] Agent switched to:', type);
					}).catch((err) => {
						console.error('[VibeCodeWP] Agent switch error:', err);
					});
				});
			});
		}

		// Клик вне dropdown — закрыть все (агенты в композере и панели, режимы)
		document.addEventListener('click', (e) => {
			if (agentDropdown && !agentDropdown.hidden && !agentDropdown.contains(e.target) && e.target !== agentBtn) {
				agentDropdown.hidden = true;
				if (agentBtn) agentBtn.classList.remove('open');
			}
			const panelDropdown = $('#vibewp-panel-agent-dropdown');
			const agentCard = $('#vw-context-agent-card');
			if (panelDropdown && !panelDropdown.hidden && !panelDropdown.contains(e.target) && e.target !== agentCard) {
				panelDropdown.hidden = true;
				if (agentCard) agentCard.classList.remove('open');
			}
		});

		// --- Правая панель: карточка агента как дропдаун ---
		const panelAgentCard = $('#vw-context-agent-card');
		const panelAgentDropdown = $('#vibewp-panel-agent-dropdown');
		if (panelAgentCard && panelAgentDropdown) {
			panelAgentCard.addEventListener('click', (e) => {
				e.stopPropagation();
				const isOpen = !panelAgentDropdown.hidden;
				panelAgentDropdown.hidden = isOpen;
				panelAgentCard.classList.toggle('open', !isOpen);
			});

			$$('.vw-agent-option', panelAgentDropdown).forEach((opt) => {
				opt.addEventListener('click', () => {
					const type = opt.dataset.type;
					
					// T-8: проверка на заблокированного агента
					if (opt.dataset.locked === '1') {
						showAgentLockedModal(type);
						panelAgentDropdown.hidden = true;
						panelAgentCard.classList.remove('open');
						return;
					}
					
					if (!state.currentChatId) {
						updateAgentUI(type);
						panelAgentDropdown.hidden = true;
						panelAgentCard.classList.remove('open');
						return;
					}
					api('vibecodewp_set_task_type', {
						chat_id: state.currentChatId,
						task_type: type
					}).then(() => {
						updateAgentUI(type);
						updateChatTaskType(state.currentChatId, type);
						renderChats();
						panelAgentDropdown.hidden = true;
						panelAgentCard.classList.remove('open');
						console.log('[VibeCodeWP] Agent switched to:', type);
					}).catch((err) => {
						console.error('[VibeCodeWP] Agent switch error:', err);
					});
				});
			});
		}

		// Инициализация UI агента при загрузке
		updateAgentUI('auto');
		
		// T-8: Заблокированный агент — общее окно с тарифами (построитель showPlanModal).
		function showAgentLockedModal(agentType) {
			showPricingModal();
		}

		// --- AT-7: авто-рекомендация типа агента (только при выбранном Auto) ---
		initAgentRecommend();

		if (!API.configured) {
			const warn = $('#vibewp-warn');
			if (warn) warn.style.display = 'block';
		}
		// П.3: кружок у «WP Agent» рисуем и на старте (до первого ответа шлюза).
		updateAgentHealth();
		renderEnvWarn();

		// Уровень детализации (User/Pro/Dev) влияет ТОЛЬКО на ленту сообщений, но не
		// на органы управления: все кнопки панели — в первую очередь «Откат действий»
		// (Rollback) — остаются видимыми на любом уровне, иначе на User теряется доступ
		// к откату. Ничего на user-уровне не прячем.

		$on('#vibewp-new-chat-btn', 'click', newChat);
		$on('#vibewp-composer', 'submit', (e) => { e.preventDefault(); send(); });
		$on('#vibewp-input', 'keydown', (e) => {
			if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
				e.preventDefault();
				send();
			}
		});
		$on('#vibewp-btn-archive', 'click', () => archiveChat(state.currentChatId));
		$on('#vibewp-btn-restore', 'click', () => {
			if (!state.currentChatId) return;
			const id = state.currentChatId;
			api('vibecodewp_chat_restore', { chat_id: id }).then(() => refreshChats().then(() => openChat(id))).catch(showError);
		});
		$on('#vibewp-btn-rename', 'click', beginRename);
		$on('#vibewp-btn-delete', 'click', () => deleteChat(state.currentChatId));
		$on('#vibewp-btn-favorite', 'click', () => { if (state.currentChatId) toggleFavorite(state.currentChatId, state.currentFavorite); });
		$on('#vibewp-btn-files', 'click', openFilesModal);
		$on('#vibewp-btn-sandbox', 'click', openSandboxModal);
		$on('#vibewp-files-close', 'click', closeFilesModal);
		$on('#vibewp-files-modal', 'click', (e) => {
			if (e.target.id === 'vibewp-files-modal') closeFilesModal();
		});
		$on('#vibewp-rollback-all', 'click', () => {
			const btn = $('#vibewp-rollback-all');
			if (btn && btn.dataset.mode === 'reapply') reapplyAll(); else rollbackAll();
		});

		// Безопасный стоп и баннер отката этого запуска.
		$on('#vibewp-btn-stop', 'click', onStopClick);
		$on('#vibewp-stop-rollback', 'click', rollbackRun);
		$on('#vibewp-stop-dismiss', 'click', hideStopBanner);

		// Серая зона.
		$on('#vibewp-gray-close', 'click', () => grayDecision(false));
		$on('#vibewp-gray-decline', 'click', () => grayDecision(false));
		$on('#vibewp-gray-accept', 'click', () => grayDecision(true));
		$on('#vibewp-gray-modal', 'click', (e) => {
			if (e.target.id === 'vibewp-gray-modal') grayDecision(false);
		});

		// Список чатов и автооткрытие последнего — только на экране чата: на
		// «Настройках»/FAQ этого DOM нет, а openChat() пишет в #vibewp-chat-title
		// и падал бы на null (renderChats уже защищается той же проверкой).
		if ($('#vibewp-active-list')) {
			refreshChats().then(() => {
				// Если есть активные чаты, открыть первый и загрузить контекст.
				if (state.currentChatId) return;
				if (state.active.length > 0) {
					openChat(state.active[0].id);
				} else if (!state.archived.length) {
					// Ни одного чата (свежая установка / всё удалено): сразу открываем
					// рабочий draft, чтобы тумблеры Плана/Предпросмотра/Контекста были
					// живы немедленно, а не только после нажатия «Новый чат». newChat()
					// сам обрабатывает тарифный лимит.
					newChat();
				}
			});
		}

		// --- Фильтры списка чатов ---
		$$('.vw-filter-btn').forEach((btn) => {
			btn.addEventListener('click', () => {
				$$('.vw-filter-btn').forEach((b) => b.classList.remove('vw-filter-btn--active'));
				btn.classList.add('vw-filter-btn--active');
				state.filter = btn.dataset.filter || 'all';
				renderChats();
			});
		});

		// --- Поиск по чатам ---
		const searchInput = $('#vibewp-chat-search');
		if (searchInput) {
			searchInput.addEventListener('input', () => {
				const q = searchInput.value.toLowerCase().trim();
				$$('.vw-chat-list li').forEach((li) => {
					const title = (li.querySelector('.vibewp-item-title') || {}).textContent || '';
					li.style.display = (!q || title.toLowerCase().includes(q)) ? '' : 'none';
				});
			});
		}

		// --- Быстрые действия (правая панель) — заглушки ---
		$$('.vw-quick-action').forEach((btn) => {
			btn.addEventListener('click', () => {
				const input = $('#vibewp-input');
				if (input) input.focus();
			});
		});

		// --- Вкладки настроек ---
		$$('.vw-tab-btn').forEach((btn) => {
			btn.addEventListener('click', () => {
				const tab = btn.dataset.tab;
				console.log('[VibeWP] tab click:', tab);
				$$('.vw-tab-btn').forEach((b) => b.classList.remove('vw-tab-btn--active'));
				$$('.vw-tab-content').forEach((c) => c.classList.remove('vw-tab-content--active'));
				btn.classList.add('vw-tab-btn--active');
				const content = document.querySelector(`.vw-tab-content[data-tab="${tab}"]`);
				console.log('[VibeWP] tab content found:', content);
				if (content) {
					content.classList.add('vw-tab-content--active');
					console.log('[VibeWP] tab content classes:', content.className);
				}
			});
		});

		// CTA баннера ведёт на «?tab=subscription» — раскрываем вкладку из адреса,
		// иначе человек попадает на «Общее» и не видит форму активации.
		const tabParam = new URLSearchParams(window.location.search).get('tab');
		if (tabParam) {
			const wanted = $$('.vw-tab-btn').filter((b) => b.dataset.tab === tabParam)[0];
			if (wanted) wanted.click();
		}

		// --- BYOK: раскрытие формы по чекбоксу ---
		const byokToggle = document.querySelector('input[name="vibecodewp_byok_enabled"]');
		const byokFields = document.querySelector('[data-byok-fields]');
		if (byokToggle && byokFields) {
			byokToggle.addEventListener('change', () => {
				byokFields.hidden = !byokToggle.checked;
			});
		}

		// --- Пересборка контекст-снимка ---
		const snapshotBtn = $('#vibewp-snapshot-rebuild');
		if (snapshotBtn) {
			snapshotBtn.addEventListener('click', () => {
				snapshotBtn.disabled = true;
				snapshotBtn.innerHTML = '<svg class="vw-spinner" width="14" height="14" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" fill="none" stroke-dasharray="31.4" stroke-dashoffset="10"/></svg> Пересборка...';
				const formData = new FormData();
				formData.append('action', 'vibecodewp_snapshot_rebuild');
				formData.append('nonce', API.nonce);
				fetch(API.ajaxUrl, { method: 'POST', body: formData })
					.then(r => r.json())
					.then(res => {
						if (res.success) {
							snapshotBtn.innerHTML = '✓ ' + escapeHtml(t('ui.snapshotDone'));
							snapshotBtn.style.background = 'rgba(34, 197, 94, 0.2)';
							setTimeout(() => location.reload(), 1000);
						} else {
							snapshotBtn.innerHTML = '✗ ' + escapeHtml(t('ui.snapshotFailed'));
							snapshotBtn.style.background = 'rgba(239, 68, 68, 0.2)';
							snapshotBtn.disabled = false;
						}
					})
					.catch(err => {
						console.error('[VibeCodeWP] Snapshot rebuild error:', err);
						snapshotBtn.innerHTML = '✗ ' + escapeHtml(t('ui.snapshotFailed'));
						// Крестик обязан читаться как ошибка и здесь: без красного фона
						// он выглядел тем же «непонятным крестиком», что и в ленте шагов.
						snapshotBtn.style.background = 'rgba(239, 68, 68, 0.2)';
						snapshotBtn.disabled = false;
					});
			});
		}

		// --- Подписка: первичный рендер по API.gateway (повторные — после AJAX/прогона) ---
		$on('#vibewp-gw-banner-close', 'click', () => {
			gwBannerHidden = true;
			renderGwBanner();
		});

		$on('#vibewp-env-warn-close', 'click', () => {
			const bar = $('#vibewp-env-warn');
			if (!bar) return;
			try {
				window.localStorage.setItem(ENV_WARN_KEY, bar.dataset.limits || '');
			} catch (e) { /* приватный режим: плашка уйдёт до конца экрана и вернётся на перезагрузке */ }
			bar.style.display = 'none';
		});
		
		// T-9: кнопка обновления баланса
		$on('#vibewp-balance-refresh', 'click', () => {
			const btn = $('#vibewp-balance-refresh');
			if (!btn) return;
			btn.disabled = true;
			btn.classList.add('spinning');
			// Сброс — по обоим исходам (успех и отказ), иначе закрутка залипает:
			// раньше сюда вешался .then() на функцию без return, промис приходил
			// undefined, бросал TypeError — и spinning не снимался никогда.
			const done = () => {
				const b = $('#vibewp-balance-refresh');
				if (!b) return;
				b.disabled = false;
				b.classList.remove('spinning');
			};
			Promise.resolve(applyGwStatusRaw('vibecodewp_gateway_status', { refresh: 1 })).then(done, done);
		});

		// Плашка тарифа у лого — кликабельна на всех экранах плагина
		// (чат, Settings, Справка): открывает окно с тарифом.
		$on('#vibewp-plan-badge', 'click', showPlanBadgeModal);
		
		if (gw) {
			renderGwCard();
			renderGwBalance();
			renderGwBanner();
			renderGwAlert();
			restrictGwModes();
		}

		// Предупредить об уходе/перезагрузке страницы, пока агент работает.
		window.addEventListener('beforeunload', (e) => {
			if (!state.sending) return;
			e.preventDefault();
			e.returnValue = '';
			return '';
		});

		// Фокус в поле ввода при первом открытии плагина.
		focusInput();

		// Загрузка файлов в чат (кнопка-скрепка + drag&drop).
		initAttachmentUpload();
	});
})();
