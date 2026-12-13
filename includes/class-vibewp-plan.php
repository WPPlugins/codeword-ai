<?php
/**
 * VibeWP Plan — чистая модель Plan/Act: триггеры планирования, валидация,
 * порядок этапов, фазы «план → утверждение → выполнение» и ручная правка.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Plan {

	public const STATUS_READY = 'ready';
	/** План составлен и ждёт утверждения: в этой фазе правки запрещены (п.23). */
	public const STATUS_AWAITING_APPROVAL = 'awaiting_approval';
	public const STATUS_ACTIVE = 'active';
	public const STATUS_AWAITING_CONTINUE = 'awaiting_continue';
	public const STATUS_DONE = 'done';
	public const STATUS_BLOCKED = 'blocked';

	/** Верхняя граница плана: дальше им невозможно управлять ни модели, ни человеку. */
	public const MAX_TASKS = 8;

	/** Максимум областей у одной задачи. */
	public const MAX_SCOPE = 5;

	public static function effect( array $task ): string {
		$value = $task['effect'] ?? 'unknown';
		return in_array( $value, [ 'read', 'write' ], true ) ? $value : 'unknown';
	}

	/** Legacy plans keep their previous evidence policy until explicitly normalized. */
	public static function verification( array $task ): string {
		$value = $task['verification'] ?? 'legacy';
		return in_array( $value, [ 'state', 'render', 'visual' ], true ) ? $value : 'legacy';
	}

	public static function effect_fingerprint( array $task ): string {
		return hash( 'sha256', wp_json_encode( [ $task['title'] ?? '', $task['done_when'] ?? '', $task['scope'] ?? [] ] ) );
	}

	/**
	 * Сложная задача требует явного планирования; простые UI-правки остаются быстрыми.
	 *
	 * Триггеры (п.23 — расширены): категории dynamic-p, формулировки запроса на
	 * нескольких языках, длина, готовое перечисление пунктов и несколько целей
	 * (файлов/путей) в тексте. $limits позволяет переопределить пороги в тестах.
	 */
	public static function required( string $text, array $categories, array $limits = [] ): bool {
		$limits = array_merge(
			[
				'categories' => VibeWP_Config::plan_categories(),
				'patterns'   => VibeWP_Config::plan_trigger_patterns(),
				'min_chars'  => VibeWP_Config::plan_min_chars(),
				'min_items'  => VibeWP_Config::plan_min_items(),
			],
			$limits
		);
		if ( array_intersect( (array) $limits['categories'], $categories ) ) {
			return true;
		}
		$text = trim( $text );
		if ( '' === $text ) {
			return false;
		}
		foreach ( (array) $limits['patterns'] as $pattern ) {
			if ( is_string( $pattern ) && '' !== $pattern && preg_match( $pattern, $text ) ) {
				return true;
			}
		}
		// Длинный запрос почти всегда распадается на этапы — угадывать нечем.
		if ( mb_strlen( $text ) >= (int) $limits['min_chars'] ) {
			return true;
		}
		// Пользователь сам разложил задачу на пункты — план уже есть в тексте.
		if ( (int) preg_match_all( '~^\s*(?:\d+[.)]|[-*•])\s+\S~mu', $text ) >= (int) $limits['min_items'] ) {
			return true;
		}
		// Несколько разных целей (файлы, пути) — это не одна точечная правка.
		if ( count( self::distinct_targets( $text ) ) >= (int) $limits['min_items'] ) {
			return true;
		}
		return false;
	}

	/**
	 * Явная просьба «сначала план, правки потом» — утверждение обязательно,
	 * даже если автоматический гейт выключен в конфиге.
	 */
	public static function reviewRequested( string $text ): bool {
		foreach ( VibeWP_Config::plan_review_patterns() as $pattern ) {
			if ( is_string( $pattern ) && '' !== $pattern && preg_match( $pattern, $text ) ) {
				return true;
			}
		}
		return false;
	}

	/** Уникальные файлы/пути, названные в тексте задачи. */
	private static function distinct_targets( string $text ): array {
		$targets = [];
		if ( preg_match_all( '~[\w./-]*\.(?:php|css|js|json|html|xml|md|png|svg)\b~i', $text, $found ) ) {
			foreach ( $found[0] as $file ) {
				$targets[ strtolower( ltrim( $file, '/' ) ) ] = true;
			}
		}
		if ( preg_match_all( '~(?<![\w./-])wp-content/[\w./-]+~', $text, $found ) ) {
			foreach ( $found[0] as $path ) {
				$targets[ strtolower( rtrim( $path, '/' ) ) ] = true;
			}
		}
		return array_keys( $targets );
	}

	/**
	 * Короткое сообщение-эхо: не больше четырёх слов и сорока символов. Само по себе
	 * продолжением не является — только в связке с «сразу после паузы».
	 */
	public static function is_short_followup( string $text ): bool {
		$t = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( '' === $t ) {
			return false;
		}
		$words = preg_split( '/\s+/u', $t, -1, PREG_SPLIT_NO_EMPTY ) ?: [];
		return mb_strlen( $t ) <= 40 && count( $words ) <= 4;
	}

	/**
	 * Признак новой цели в коротком сообщении: императив работы (или его основа) либо
	 * конкретный адрес/файл/id. Нужен, чтобы «удали меню», набранное после паузы, не
	 * было съедено как возобновление плана.
	 */
	public static function has_new_goal( string $text ): bool {
		$raw   = (string) $text;
		$t    = mb_strtolower( trim( (string) preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $raw ) ) );
		$words = preg_split( '/\s+/u', $t, -1, PREG_SPLIT_NO_EMPTY ) ?: [];
		$markers = [
			'сделай', 'создай', 'добавь', 'удали', 'убери', 'переделай', 'измени', 'поменяй', 'перенеси',
			'перемести', 'замени', 'починь', 'исправь', 'настрой', 'напиши', 'включи', 'выключи', 'опубликуй',
			'закоммить', 'загрузи', 'запусти', 'положи', 'поставь', 'сгенери', 'create', 'add', 'delete',
			'remove', 'make', 'change', 'move', 'fix', 'edit', 'build', 'set', 'put', 'install', 'update', 'rename',
		];
		foreach ( $markers as $marker ) {
			foreach ( $words as $word ) {
				if ( 0 === strpos( $word, $marker ) ) {
					return true;
				}
			}
		}
		return (bool) preg_match( '~(?:wp-content|wp-admin|/\w[\w.-]*/[\w.-]+\.\w{2,5})|\bpost\s*#?\d+|\bid\s*\d+~iu', $raw );
	}

	public static function is_continue( string $text ): bool {
		$t = trim( (string) $text );
		if ( '' === $t ) {
			return false;
		}
		// Только короткая команда: длинный текст — уже новая задача, даже если
		// начинается с «продолжи».
		if ( mb_strlen( $t ) > 60 ) {
			return false;
		}
		$t = mb_strtolower( (string) preg_replace( '/\s+/u', ' ', $t ) );
		$t = trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[!.?…,;:]+/u', ' ', $t ) ) );
		// Голая команда-подтверждение при живом плане — тоже «продолжай».
		if ( in_array( $t, [ 'да', 'ага', 'ок', 'окей', 'ok', 'okay', 'хорошо', 'ладно', 'давай', 'давайте', 'го', 'y', 'yes', 'yep', 'yeah', 'sure', 'please', 'pls' ], true ) ) {
			return true;
		}
		// Стемм-матчинг, а не список дословных фраз: «продолжи» — самая естественная
		// русская форма — раньше не распознавалась, сообщение становилось НОВЫМ запросом,
		// план уничтожался, а целью пользователя становилось слово «продолжи» (чат 1540).
		$lead = '(?:(?:ну|и|так|тогда|ок|окей|okay|ok|да|ага|хорошо|ладно|пожалуйста|please|pls|давай|давайте)\s*)*';
		// Хвост допускает объект команды («продолжай работу», «continue the task»): раньше
		// кроме «пожалуйста/же/дальше» ничего не разрешалось, и частотная форма
		// «продолжай работу» считалась новой задачей — с уничтожением незакрытого плана.
		$tail = '(?:\s*(?:пожалуйста|please|же|дальше|далее|работ\w*|начат\w*|дел[оау]|the\s+(?:work|task)))*';
		// Стемминг и типовые опечатки вместо дословных форм: «continu» (живой регресс
		// чата №1 на 8091 — опечатка стёрла план из 5 этапов), «продлжай», «cotinue».
		$core = '(?:продолж\w*|продл\w*|продовж\w*|прадолж\w*|дальше|далее|следующ\w*|двигай\w*|валяй|поехали|contin\w*|cont|cotinue|contunie|next(?:\s+step)?|go\s+on|keep\s+going|carry\s+on|proceed|resume|move\s+on)';
		// Нетерпеливый вопрос о статусе ПЕРЕД командой («что застыл? продолжай!»,
		// «ты завис? продолжай», «ну что там, давай дальше») — та же команда продолжения,
		// а не новая задача. Раньше такая фраза не распознавалась: start() принимал её за
		// новый запрос и молча уничтожал план (чат #2 на 8095: «План работы» озвучен,
		// объекта плана в БД нет, терминальная сводка невозможна).
		// Набор слов закрытый, а ядро команды обязано стоять в конце фразы, поэтому
		// настоящая новая инструкция («продолжай читать», «сделай таблицу и продолжай»)
		// под шаблон не подходит.
		$status = '(?:(?:что|ну|ты|вы|агент|бот|эй|алло|там|давай|давайте)\s+)*(?:(?:застыл|завис|встал|стоишь|спишь|молчишь|тормозишь|умер|сдох|stopped|stuck|frozen|sleeping|hello|hey)\s*)?' . $lead;
		return (bool) preg_match( '~^' . $lead . $status . $core . $tail . '$~iu', $t );
	}

	/**
	 * Признаком отказа служит формулировка inability-утверждения, а не отдельное
	 * слово: задача «Заблокировать спам-комментарии» содержит «блокировать» и обязана
	 * оставаться валидной. Поэтому ловим только связки «не могу / unable / cannot /
	 * невозможно / не удалось» и явные серверные метки вида [Edition blocked].
	 */
	private static function is_refusal( string $text ): bool {
		$text = trim( $text );
		if ( '' === $text ) {
			return false;
		}
		if ( preg_match( '/\[\s*[a-z ]*blocked\s*\]/iu', $text ) ) {
			return true;
		}
		$patterns = [
			'/\bunable\s+to\b/iu',
			'/\bnot\s+able\s+to\b/iu',
			'/\bcannot\b/iu',
			'/\bcan\'t\b/iu',
			'/\bimpossible\s+to\b/iu',
			'/\bno\s+\w[\w\s-]{0,40}?\s+is\s+available\b/iu',
			'/\bnot\s+possible\s+to\b/iu',
			'/\bне\s+(могу|удастся|получается|возможно|available)\b/iu',
			'/\bнет\s+(доступн|возможн)/iu',
		];
		foreach ( $patterns as $p ) {
			if ( preg_match( $p, $text ) ) {
				return true;
			}
		}
		return false;
	}

	/** Приводит ответ модели (или правку пользователя) к безопасному компактному плану. */
	public static function normalize( array $raw, string $request, string $status = self::STATUS_READY ): ?array {
		$source = isset( $raw['tasks'] ) && is_array( $raw['tasks'] ) ? array_values( $raw['tasks'] ) : [];
		if ( empty( $source ) ) {
			return null;
		}
		// Планировщик иногда выдаёт больше этапов, чем разрешено: обрезаем до MAX_TASKS,
		// а не роняем весь план в холостой fallback.
		if ( count( $source ) > self::MAX_TASKS ) {
			$source = array_slice( $source, 0, self::MAX_TASKS );
		}
		// Первый проход: оставляем только валидные задачи и запоминаем соответствие
		// «исходный номер → новый id», чтобы корректно переназначить depends_on.
		// Фаза B (ревизия #334): одна кривая задача больше не сносит весь план — раньше
		// normalize был all-or-nothing, и единственная задача без scope уводила прогон в
		// fallback. Строгость к мусору сохранена: если валидных задач не осталось — null.
		$kept   = [];
		$id_map = [];
		foreach ( $source as $i => $task ) {
			if ( ! is_array( $task ) ) {
				continue;
			}
			$title = sanitize_text_field( (string) ( $task['title'] ?? '' ) );
			$done  = sanitize_text_field( (string) ( $task['done_when'] ?? '' ) );
			// Планировщик иногда пишет в критерий успеха собственный отказ: живой случай
			// чата №4 — done_when «Unable to add language switcher RU/EN blocks because no
			// multilingual plugin is available. [Edition blocked]». Такой этап нечитаем и
			// не может быть закрыт никогда: критерий описывает бездействие. Отказ — не
			// критерий, поэтому подставляем формулировку результата из title; если и он
			// отказ — задача отбраковывается обычным путём ($done пуст).
			if ( '' !== $done && self::is_refusal( $done ) ) {
				$done = self::is_refusal( $title ) ? '' : $title;
			}
			$scope = array_values( array_filter( array_map( 'sanitize_text_field', (array) ( $task['scope'] ?? [] ) ) ) );
			if ( '' === $title || '' === $done || empty( $scope ) ) {
				continue;
			}
			// Область этапа — подсказка агенту, а не жёсткий контракт: планировщик
			// любит перечислять все шаблоны темы и легко превышает лимит. Обрезаем до
			// MAX_SCOPE, а не отбраковываем весь план целиком (регресс чата №175).
			$scope_trimmed = false;
			if ( count( $scope ) > self::MAX_SCOPE ) {
				$scope = array_slice( $scope, 0, self::MAX_SCOPE );
				$scope_trimmed = true;
			}
			$new_id           = count( $kept ) + 1;
			$id_map[ $i + 1 ] = $new_id;
			$task_data        = [
				'id'         => $new_id,
				'title'      => $title,
				'scope'      => $scope,
				'depends_on' => array_values( array_filter( array_map( 'absint', (array) ( $task['depends_on'] ?? [] ) ) ) ),
				'done_when'  => $done,
				'effect'     => self::effect( $task ),
				'status'     => 'pending',
			];
			if ( 'legacy' !== self::verification( $task ) ) $task_data['verification'] = self::verification( $task );
			if ( $scope_trimmed ) {
				$task_data['scope_trimmed'] = true;
			}
			$kept[] = $task_data;
		}
		if ( empty( $kept ) ) {
			return null;
		}
		// Второй проход: переназначаем зависимости через id_map. Зависимость на будущий,
		// отсутствующий или свой же этап по-прежнему отбраковывает план целиком — иначе
		// dependencies_done() её никогда не удовлетворит и activate_next() заклинит.
		foreach ( $kept as &$task ) {
			$deps = [];
			foreach ( $task['depends_on'] as $dependency ) {
				$mapped = $id_map[ $dependency ] ?? 0;
				if ( $mapped < 1 || $mapped >= $task['id'] ) {
					return null;
				}
				$deps[] = $mapped;
			}
			$task['depends_on'] = array_values( array_unique( $deps ) );
		}
		unset( $task );
		self::group_adjacent_scope( $kept );
		return [
			'version'    => 1,
			'request'    => sanitize_textarea_field( $request ),
			'status'     => $status,
			'active_id'  => 0,
			'tasks'      => $kept,
			'created_at' => current_time( 'mysql', true ),
		];
	}

	/** Помечает соседние задачи с общей областью единым этапом, не меняя зависимости. */
	private static function group_adjacent_scope( array &$tasks ): void {
		$group = 0;
		$previous_scope = [];
		foreach ( $tasks as $i => &$task ) {
			if ( 0 === $i || empty( array_intersect( $previous_scope, $task['scope'] ) ) ) {
				$group++;
			}
			$task['group'] = $group;
			$previous_scope = $task['scope'];
		}
		unset( $task );
	}

	/** Settle dependencies without confusing an ended run with fulfilled work. */
	public static function settle( array $plan ): array {
		if ( self::awaitingApproval( $plan ) ) return $plan;
		for ( $pass = 0; $pass < count( $plan['tasks'] ); $pass++ ) {
			$blocked = [];
			foreach ( $plan['tasks'] as $task ) {
				if ( 'blocked' === $task['status'] ) $blocked[] = (int) $task['id'];
			}
			$changed = false;
			foreach ( $plan['tasks'] as &$task ) {
				if ( 'pending' !== $task['status'] ) continue;
				$failed = array_values( array_intersect( (array) $task['depends_on'], $blocked ) );
				if ( ! $failed ) continue;
				$task['status'] = 'blocked';
				$task['blocked_reason'] = 'dependency_blocked';
				$task['blocked_by'] = (int) $failed[0];
				$changed = true;
			}
			unset( $task );
			if ( ! $changed ) break;
		}
		if ( self::active_task( $plan ) ) return $plan;
		$plan['active_id'] = 0;
		if ( self::has_ready_task( $plan ) ) {
			$plan['status'] = self::STATUS_AWAITING_CONTINUE;
			return $plan;
		}
		foreach ( $plan['tasks'] as &$task ) {
			if ( in_array( $task['status'], [ 'pending', 'active' ], true ) ) {
				$task['status'] = 'blocked';
				$task['blocked_reason'] = 'unsatisfied_dependency';
			}
		}
		unset( $task );
		$plan['status'] = self::is_fulfilled( $plan ) ? self::STATUS_DONE : self::STATUS_BLOCKED;
		return $plan;
	}

	public static function is_terminal( array $plan ): bool {
		return in_array( $plan['status'] ?? '', [ self::STATUS_DONE, self::STATUS_BLOCKED ], true );
	}

	/**
	 * Reopen a blocked plan on an explicit "продолжай": remaining tasks must not vanish
	 * just because one stage was reported unproven. Stages blocked by an unavailable
	 * edition capability stay blocked; dependency/proof failures become pending again.
	 */
	public static function reopen( array $plan ): array {
		if ( self::STATUS_BLOCKED !== ( $plan['status'] ?? '' ) ) {
			return $plan;
		}
		foreach ( $plan['tasks'] as &$task ) {
			if ( 'done' === ( $task['status'] ?? '' ) || 'edition_unavailable' === ( $task['blocked_reason'] ?? '' ) ) {
				continue;
			}
			$task['status'] = 'pending';
			unset( $task['blocked_reason'], $task['blocked_by'] );
		}
		unset( $task );
		$plan['status']    = self::STATUS_ACTIVE;
		$plan['active_id'] = 0;
		$plan = self::activate_next( $plan );
		if ( ! self::active_task( $plan ) ) {
			$plan['status'] = self::STATUS_BLOCKED;
		}
		return $plan;
	}

	public static function activate_next( array $plan ): array {
		if ( self::awaitingApproval( $plan ) || self::is_terminal( $plan ) ) return $plan;
		$plan = self::settle( $plan );
		if ( self::active_task( $plan ) || self::is_terminal( $plan ) ) return $plan;
		foreach ( $plan['tasks'] as &$task ) {
			if ( 'pending' !== $task['status'] || ! self::dependencies_done( $plan['tasks'], $task['depends_on'] ) ) {
				continue;
			}
			$task['status']    = 'active';
			$plan['active_id'] = (int) $task['id'];
			$plan['status']    = self::STATUS_ACTIVE;
			unset( $task );
			return $plan;
		}
		unset( $task );
		return self::settle( $plan );
	}

	public static function complete_active( array $plan ): array {
		foreach ( $plan['tasks'] as &$task ) {
			if ( (int) $task['id'] === (int) ( $plan['active_id'] ?? 0 ) ) {
				$task['status'] = 'done';
				break;
			}
		}
		unset( $task );
		$plan['active_id'] = 0;
		return self::settle( $plan );
	}

	/**
	 * Закрыть активный этап как НЕвыполненный.
	 *
	 * Нужен для авто-режима (тумблер «План» выключен): доказательств по этапу нет, а
	 * останавливаться и просить пользователя написать «продолжай» прогон права не имеет —
	 * об этом прямо говорит обещание в start(). Поэтому этап помечается `blocked`: он
	 * остаётся в незакрытых (`outstanding`), финальная сводка честно назовёт прогресс,
	 * а цикл возьмёт следующий готовый этап. Этапы, зависимые от заблокированного,
	 * `activate_next` не активирует — `dependencies_done` требует `done`, и прогон
	 * доходит до честного финала вместо бесконечного перебора.
	 */
	public static function block_active( array $plan, string $reason = 'unproven' ): array {
		foreach ( $plan['tasks'] as &$task ) {
			if ( (int) $task['id'] === (int) ( $plan['active_id'] ?? 0 ) ) {
				$task['status'] = 'blocked';
				$task['blocked_reason'] = $reason;
				break;
			}
		}
		unset( $task );
		$plan['active_id'] = 0;
		return self::settle( $plan );
	}

	/**
	 * Пометить ВСЕ незакрытые этапы как `blocked` и завершить план.
	 *
	 * Нужен для жёсткого блокера редакции (Lite): оставшиеся этапы физически
	 * невыполнимы (требуется запись файлов / исполнение кода, которых в Lite нет),
	 * поэтому прогон не активирует следующий этап, а честно останавливается. Статус
	 * DONE гасит activate_next, но outstanding() по-прежнему видит заблокированные
	 * этапы, поэтому финальная сводка и панель плана показывают реальный прогресс.
	 */
	public static function block_outstanding( array $plan ): array {
		$plan['status'] = self::STATUS_READY;
		unset( $plan['awaiting_clarification'] );
		foreach ( $plan['tasks'] as &$task ) {
			if ( 'done' !== (string) ( $task['status'] ?? '' ) ) {
				$task['status'] = 'blocked';
			}
		}
		unset( $task );
		$plan['active_id'] = 0;
		return self::settle( $plan );
	}

	public static function active_task( array $plan ): ?array {
		foreach ( (array) ( $plan['tasks'] ?? [] ) as $task ) {
			if ( (int) ( $task['id'] ?? 0 ) === (int) ( $plan['active_id'] ?? 0 ) && 'active' === ( $task['status'] ?? '' ) ) {
				return $task;
			}
		}
		return null;
	}

	/** План ещё не утверждён пользователем — это фаза планирования, не выполнения. */
	public static function awaitingApproval( array $plan ): bool {
		return self::STATUS_AWAITING_APPROVAL === ( $plan['status'] ?? '' );
	}

	/**
	 * Утвердить план (ручное решение пользователя): первый готовый этап становится
	 * активным, с этого момента разрешены правки.
	 */
	public static function approve( array $plan ): array {
		if ( self::is_terminal( $plan ) ) return $plan;
		$plan['approved_at'] = current_time( 'mysql', true );
		$plan['status'] = self::STATUS_READY;
		return self::activate_next( $plan );
	}

	/** Прогресс плана: выполнено этапов / всего этапов. */
	public static function progress( array $plan ): array {
		$tasks = (array) ( $plan['tasks'] ?? [] );
		$done  = 0;
		foreach ( $tasks as $task ) {
			if ( 'done' === ( $task['status'] ?? '' ) ) {
				$done++;
			}
		}
		return [ 'done' => $done, 'total' => count( $tasks ) ];
	}

	/* ---------- КРИТЕРИЙ ВЫПОЛНЕННОСТИ ---------- */

	/**
	 * Незакрытые этапы — всё, что ещё не `done` (pending, active, blocked).
	 *
	 * Как только план составлен, критерий успешности перестаёт быть «похоже, промпт
	 * выполнен по факту»: контрактом становится весь план целиком, и каждый его
	 * незакрытый этап — это невыполненная часть запроса пользователя, даже если
	 * один этап-Agent успел сделать.
	 *
	 * @return array<int,array> незакрытые этапы в исходном порядке
	 */
	public static function outstanding( array $plan ): array {
		$out = [];
		foreach ( (array) ( $plan['tasks'] ?? [] ) as $task ) {
			if ( is_array( $task ) && 'done' !== (string) ( $task['status'] ?? '' ) ) {
				$out[] = $task;
			}
		}
		return $out;
	}

	/** Есть ли у плана незакрытые этапы. */
	public static function has_outstanding( array $plan ): bool {
		return [] !== self::outstanding( $plan );
	}

	/**
	 * Контракт выполнен: этапы есть и все закрыты.
	 * Пустой план контрактом не считается — тогда критерием остаётся запрос пользователя.
	 */
	public static function is_fulfilled( array $plan ): bool {
		return (array) ( $plan['tasks'] ?? [] ) !== [] && ! self::has_outstanding( $plan );
	}

	/** Первый незакрытый этап: «на чём встали» для честного отчёта. */
	public static function next_outstanding( array $plan ): ?array {
		$out = self::outstanding( $plan );
		return $out ? $out[0] : null;
	}

	/**
	 * Компактный текст всего плана — для системного промпта (удержание плана в окне
	 * контекста, п.23) и для сводки в чате.
	 */
	public static function render( array $plan, bool $with_criteria = false ): string {
		$lines = [];
		foreach ( (array) ( $plan['tasks'] ?? [] ) as $task ) {
			$status = (string) ( $task['status'] ?? 'pending' );
			$mark   = 'done' === $status ? '✓' : ( 'active' === $status ? '→' : ( 'blocked' === $status ? '⛔' : '•' ) );
			$line   = $mark . ' ' . (int) ( $task['id'] ?? 0 ) . '. ' . (string) ( $task['title'] ?? '' )
				. ' — ' . implode( ', ', (array) ( $task['scope'] ?? [] ) );
			if ( ! empty( $task['scope_trimmed'] ) ) {
				$line .= ' [обрезано]';
			}
			if ( $with_criteria && '' !== (string) ( $task['done_when'] ?? '' ) ) {
				$line .= ' (готово, когда: ' . (string) $task['done_when'] . ')';
			}
			$lines[] = $line;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Ручная правка плана пользователем (п.23).
	 *
	 * Выполненные этапы не трогаем: они уже отразились на сайте, «вернуть» их в
	 * ожидание нельзя. $incoming — список будущих задач; он проходит те же
	 * валидаторы, что и ответ модели, и получает ids после выполненных.
	 * Любая правка возвращает план в состояние «ждёт утверждения» — работа
	 * продолжается только после явного согласия пользователя.
	 *
	 * @param array $incoming задачи [{title, scope, depends_on, done_when}]
	 */
	public static function edit( array $plan, array $incoming ): ?array {
		if ( self::is_terminal( $plan ) ) {
			return null; // завершённый план — это уже история чата, а не рабочий документ
		}
		$done = [];
		foreach ( (array) ( $plan['tasks'] ?? [] ) as $task ) {
			if ( 'done' === ( $task['status'] ?? '' ) ) {
				$done[] = $task;
			}
		}
		if ( count( $incoming ) + count( $done ) > self::MAX_TASKS ) {
			return null;
		}
		if ( empty( $incoming ) ) {
			if ( empty( $done ) ) {
				return null; // обесценить план до нуля нельзя — это удаление задачи
			}
			$plan['tasks']     = $done;
			$plan['active_id'] = 0;
			$plan['status']    = self::STATUS_DONE;
			$plan['edited_at'] = current_time( 'mysql', true );
			return $plan;
		}
		foreach ( $incoming as &$item ) {
			$item['effect'] = 'unknown';
			foreach ( $plan['tasks'] as $existing ) {
				if ( self::effect_fingerprint( $item ) === self::effect_fingerprint( $existing ) ) {
					$item['effect'] = self::effect( $existing );
					if ( 'legacy' !== self::verification( $existing ) ) $item['verification'] = self::verification( $existing );
					break;
				}
			}
		}
		unset( $item );
		$edited = self::normalize( [ 'tasks' => $incoming ], (string) ( $plan['request'] ?? '' ), self::STATUS_AWAITING_APPROVAL );
		if ( null === $edited ) {
			return null;
		}
		$shift = count( $done );
		$tasks = $done;
		foreach ( $edited['tasks'] as $i => $task ) {
			$task['id'] = $shift + $i + 1;
			// Зависимости внутри нового списка сдвигаются, ссылки на выполненные
			// этапы сбрасываются: они уже удовлетворены по факту.
			$task['depends_on'] = array_values(
				array_filter(
					array_map( static fn( $dep ) => (int) $dep + $shift, (array) $task['depends_on'] ),
					static fn( $dep ) => $dep > $shift && $dep < $task['id']
				)
			);
			$tasks[] = $task;
		}
		self::group_adjacent_scope( $tasks );
		$plan['tasks']     = $tasks;
		$plan['active_id'] = 0;
		$plan['status']    = self::STATUS_AWAITING_APPROVAL;
		$plan['edited_at'] = current_time( 'mysql', true );
		return $plan;
	}

	private static function has_ready_task( array $plan ): bool {
		foreach ( $plan['tasks'] as $task ) {
			if ( 'pending' === $task['status'] && self::dependencies_done( $plan['tasks'], $task['depends_on'] ) ) {
				return true;
			}
		}
		return false;
	}

	private static function dependencies_done( array $tasks, array $dependencies ): bool {
		foreach ( $dependencies as $id ) {
			if ( ! isset( $tasks[ $id - 1 ] ) || 'done' !== $tasks[ $id - 1 ]['status'] ) {
				return false;
			}
		}
		return true;
	}
}
