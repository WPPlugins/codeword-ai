/*
  Этот файл подключается через wp_enqueue_* в includes/class-vibewp-admin.php.
 * Источник текста — прежний inline-блок страницы, перенесён без изменений. */
(function() {
	// Переключение языка на экране TOS — через URL-параметр.
	const langSelect = document.getElementById('vibewp-tos-lang');
	if (langSelect) {
		langSelect.addEventListener('change', function() {
			const url = new URL(window.location.href);
			url.searchParams.set('lang', this.value);
			window.location.href = url.toString();
		});
	}
	// Убираем ?lang из URL после загрузки (история остаётся чистой).
	const urlParams = new URLSearchParams(window.location.search);
	if (urlParams.has('lang')) {
		urlParams.delete('lang');
		const clean = window.location.pathname + (urlParams.toString() ? '?' + urlParams.toString() : '') + window.location.hash;
		history.replaceState(null, '', clean);
	}

	const checkbox = document.getElementById('vibewp-tos-checkbox');
	const acceptBtn = document.getElementById('vibewp-tos-accept');
	const hint = document.getElementById('vibewp-tos-hint');

	if (!acceptBtn) return;

	acceptBtn.addEventListener('click', async function() {
		if (!checkbox.checked) {
			hint.style.display = 'block';
			checkbox.focus();
			return;
		}
		hint.style.display = 'none';
		acceptBtn.disabled = true;
		acceptBtn.textContent = VIBECODEWP_TOS.strings.accepting;

		const ajaxUrl = VIBECODEWP_TOS.ajaxUrl;
		const nonce = VIBECODEWP_TOS.nonce;

		try {
			// Шаг 1: сохранить флаг принятия TOS (и выбранный язык как настройку плагина).
			const formData = new FormData();
			formData.append('action', 'vibecodewp_tos_accept');
			formData.append('nonce', nonce);
			formData.append('lang', langSelect ? langSelect.value : '');

			const tosResponse = await fetch(ajaxUrl, { method: 'POST', body: formData });
			const tosResult = await tosResponse.json();

			if (!tosResult.success) {
				throw new Error(tosResult.data?.message || 'TOS error');
			}

			// Шаг 2: автоматическая регистрация на шлюзе (Free-подписка).
			acceptBtn.textContent = VIBECODEWP_TOS.strings.registering;
			const regForm = new FormData();
			regForm.append('action', 'vibecodewp_auto_register');
			regForm.append('nonce', nonce);

			const regResponse = await fetch(ajaxUrl, { method: 'POST', body: regForm });
			const regResult = await regResponse.json();

			if (regResult.success) {
				// Успех: перезагрузка → основной UI (агент работает).
				window.location.reload();
			} else {
				// Ошибка регистрации: показываем сообщение и кнопку retry.
				const errMsg = regResult.data?.message || 'Registration error';
				showError(errMsg);
			}
		} catch (e) {
			showError(e.message || 'Network error');
		}
	});

	// Показать ошибку с кнопкой retry.
	function showError(msg) {
		acceptBtn.disabled = false;
		acceptBtn.textContent = VIBECODEWP_TOS.strings.retry;
		const errEl = document.getElementById('vibewp-tos-error');
		if (errEl) {
			errEl.textContent = msg;
			errEl.style.display = 'block';
		}
	}

	// Скрываем подсказку при отметке чекбокса.
	checkbox.addEventListener('change', function() {
		if (this.checked) {
			hint.style.display = 'none';
		}
	});
})();
