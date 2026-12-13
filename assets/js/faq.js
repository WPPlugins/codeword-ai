/*
  Этот файл подключается через wp_enqueue_* в includes/class-vibewp-admin.php.
 * Источник текста — прежний inline-блок страницы, перенесён без изменений. */
(function(){
	var acc = document.querySelectorAll('.vw-accordion');
	var uid = 0;
	acc.forEach(function(root){
		var items = root.querySelectorAll('.vw-accordion-item');
		var sync = function(item){
			var head = item.querySelector('.vw-accordion-head');
			var body = item.querySelector('.vw-accordion-body');
			if (!head) return;
			var open = item.classList.contains('vw-accordion-item--open');
			head.setAttribute('aria-expanded', open ? 'true' : 'false');
			if (body) {
				// inert снимает фокус и попадание в дерево доступности сразу, не дожидаясь
				// конца анимации закрытия: иначе ссылка в схлопывающейся статье
				// остаётся фокусируемой при aria-hidden="true".
				// Порядок важен: inert идёт первым — если фокус ещё внутри схлопывающейся
				// статьи (тап по кнопке не переводит фокус), Chrome блокирует aria-hidden
				// и ругается в консоль.
				if (open) {
					body.removeAttribute('inert');
					body.setAttribute('aria-hidden', 'false');
				} else {
					body.setAttribute('inert', '');
					body.setAttribute('aria-hidden', 'true');
				}
			}
		};
		items.forEach(function(item){
			var head = item.querySelector('.vw-accordion-head');
			var body = item.querySelector('.vw-accordion-body');
			if (!head) return;
			// Связываем кнопку с телом: скринридеру нужен aria-controls.
			if (body) {
				if (!body.id) body.id = 'vw-acc-' + (++uid) + '-body';
				if (!head.id) head.id = 'vw-acc-' + uid + '-head';
				head.setAttribute('aria-controls', body.id);
			}
			sync(item);
			head.addEventListener('click', function(){
				var isOpen = item.classList.contains('vw-accordion-item--open');
				items.forEach(function(it){ it.classList.remove('vw-accordion-item--open'); });
				if (!isOpen) item.classList.add('vw-accordion-item--open');
				items.forEach(sync);
			});
		});
	});
})();
