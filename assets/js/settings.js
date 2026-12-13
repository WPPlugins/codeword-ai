/*
  Этот файл подключается через wp_enqueue_* в includes/class-vibewp-admin.php.
 * Источник текста — прежний inline-блок страницы, перенесён без изменений. */
(function() {
	// Переключение плашек транспорта.
	const cards = document.querySelectorAll('.vw-transport-card');

	cards.forEach(card => {
		card.addEventListener('click', function(e) {
			const radio = this.querySelector('.vw-transport-radio');
			if (!radio || radio.disabled) {
				// Залоченный BYOK — показываем модалку upgrade.
				if (this.classList.contains('vw-transport-card--locked')) {
					e.preventDefault();
					showUpgradeModal();
				}
				return;
			}
			// Активируем выбранную плашку.
			cards.forEach(c => c.classList.remove('vw-transport-card--active'));
			this.classList.add('vw-transport-card--active');
			radio.checked = true;
		});
	});


	// Клик по залоченному уровню детализации — тоже модалка тарифов.
	document.querySelectorAll('.vw-level--locked').forEach(level => {
		level.addEventListener('click', function(e) {
			e.preventDefault();
			showUpgradeModal();
		});
	});

	// Клик по ссылке upgrade внутри залоченной плашки.
	const upgradeLinks = document.querySelectorAll('[data-upgrade-modal]');
	upgradeLinks.forEach(link => {
		link.addEventListener('click', function(e) {
			e.preventDefault();
			e.stopPropagation();
			showUpgradeModal();
		});
	});

	// Chrome не трогает readonly-поля, поэтому ключ/модель/токен рендерятся
	// readonly. Первый клик или Tab снимает ограничение — пользователю ничто
	// не мешает, а автозаполнение на загрузке страницы уже не срабатывает.
	// v0.10.35: заодно снимаем CSS-маску vw-masked (ключ показывается полностью).
	document.querySelectorAll('.vibewp-wrap input.vw-field-input[readonly]').forEach(function(el){
		var lift = function(){
			el.removeAttribute('readonly');
			el.classList.remove('vw-masked');
		};
		el.addEventListener('focus', lift);
		el.addEventListener('mousedown', lift);
	});

})();
