<?php
/**
 * VibeWP Rules — динамическая сборка системного промпта (dynamic-p).
 *
 * Вместо монолитного промпта «всё сразу» классифицируем задачу детерминированно
 * (по триггерам, без LLM и latency), проверяем серую/чёрную зоны и собираем
 * system-промпт ТОЛЬКО из релевантных правил: base + категории + контекст темы/плагинов.
 * Экономия токенов ~50-75% на запрос и меньше путаницы у модели.
 *
 * Правила — JSON-файлы в каталоге rules/:
 *   base/*              — всегда (system-core, wp-standards, output-format)
 *   categories/*        — по triggers[] из текста задачи
 *   categories/plugin-integrations/* — по triggers[] (упоминание плагина в задаче)
 *   zones/{gray,black}-zone.json — по keywords[]
 *   context/{theme,plugin}-rules.json — по активной теме/плагинам из site_context
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Rules {

	private static ?VibeWP_Rules $instance = null;

	/** Кэш загруженных JSON-правил: относительный путь → массив|null. */
	private array $cache = [];

	/** Кэш списка файлов категорий (id → относительный путь). */
	private ?array $category_index = null;

	/** Кэш site_context() на время запроса. */
	private ?array $site_context_cache = null;

	public static function instance(): VibeWP_Rules {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function rules_dir(): string {
		$base = defined( 'VIBEWP_PLUGIN_DIR' ) ? VIBEWP_PLUGIN_DIR : ( dirname( __DIR__ ) . '/' );
		return trailingslashit( $base ) . 'rules/';
	}

	/** Загрузить и закэшировать JSON-правило по относительному пути (напр. 'base/system-core.json'). */
	private function load( string $rel ): ?array {
		if ( array_key_exists( $rel, $this->cache ) ) {
			return $this->cache[ $rel ];
		}
		$path = $this->rules_dir() . ltrim( $rel, '/' );
		$data = null;
		if ( is_readable( $path ) ) {
			$raw  = file_get_contents( $path );
			$json = false !== $raw ? json_decode( $raw, true ) : null;
			if ( is_array( $json ) ) {
				$data = $json;
			}
		}
		$this->cache[ $rel ] = $data;
		return $data;
	}

	/**
	 * Индекс всех файлов категорий: id → относительный путь.
	 * Сканируем categories/ рекурсивно (включая plugin-integrations/).
	 *
	 * @return array<string,string>
	 */
	private function category_index(): array {
		if ( null !== $this->category_index ) {
			return $this->category_index;
		}
		$index = [];
		$dir   = $this->rules_dir() . 'categories';
		if ( is_dir( $dir ) ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $file ) {
				if ( ! $file->isFile() || 'json' !== strtolower( $file->getExtension() ) ) {
					continue;
				}
				$rel  = str_replace( $this->rules_dir(), '', $file->getPathname() );
				$data = $this->load( $rel );
				if ( is_array( $data ) && ! empty( $data['id'] ) ) {
					$index[ (string) $data['id'] ] = $rel;
				}
			}
		}
		$this->category_index = $index;
		return $index;
	}

	/**
	 * Контекст сайта для классификации/сборки: активная тема + активные плагины.
	 * Безопасен к вызову, даже если WP-функции частично недоступны.
	 *
	 * Кэширование:
	 *   - На уровне запроса (instance cache) — снимок не меняется в рамках одного запуска.
	 *   - Transient (1 час) — между запросами. Ключ включает хэш темы/плагинов,
	 *     поэтому при смене темы или активации/деактивации плагина transient
	 *     автоматически становится недействительным (новый ключ ≠ старый).
	 */
	public function site_context(): array {
		// 1) Instance-кэш (внутри запроса).
		if ( null !== $this->site_context_cache ) {
			return array_merge( $this->site_context_cache, $this->live_content_context() );
		}

		// 2) Transient-кэш (между запросами).
		$fingerprint = $this->context_fingerprint();
		$transient_key = 'vibewp_ctx_' . $fingerprint;
		$cached = get_transient( $transient_key );
		if ( is_array( $cached ) && isset( $cached['_fingerprint'] ) && $cached['_fingerprint'] === $fingerprint ) {
			unset( $cached['_fingerprint'] );
			$this->site_context_cache = $cached;
			return array_merge( $cached, $this->live_content_context() );
		}

		// 3) Собираем заново.
		$ctx = $this->build_site_context();
		$ctx['_fingerprint'] = $fingerprint;
		set_transient( $transient_key, $ctx, HOUR_IN_SECONDS );
		unset( $ctx['_fingerprint'] );

		$this->site_context_cache = $ctx;
		return array_merge( $ctx, $this->live_content_context() );
	}

	/** Cheap live facts must not inherit the theme/plugin transient lifetime. */
	private function live_content_context(): array {
		return [
			'show_on_front' => get_option( 'show_on_front', 'posts' ),
			'page_on_front' => (int) get_option( 'page_on_front', 0 ),
			'page_for_posts' => (int) get_option( 'page_for_posts', 0 ),
			'theme_functions' => [
				'stylesheet' => [ 'path' => 'wp-content/themes/' . get_stylesheet() . '/functions.php', 'exists' => is_file( get_stylesheet_directory() . '/functions.php' ) ],
				'template' => [ 'path' => 'wp-content/themes/' . get_template() . '/functions.php', 'exists' => is_file( get_template_directory() . '/functions.php' ) ],
			],
		];
	}

	/**
	 * Собрать контекст сайта (без кэширования). Вынесен для чистоты.
	 */
	private function build_site_context(): array {
		$theme_slug = '';
		$theme_name = '';
		$is_fse     = false;
		if ( function_exists( 'wp_get_theme' ) ) {
			$t          = wp_get_theme();
			$theme_slug = (string) $t->get_stylesheet();
			$theme_name = (string) $t->get( 'Name' );
			$is_fse     = function_exists( 'wp_is_block_theme' ) ? (bool) wp_is_block_theme() : false;
		}

		$plugins = [];
		if ( function_exists( 'get_option' ) ) {
			$active = (array) get_option( 'active_plugins', [] );
			$all    = [];
			if ( function_exists( 'get_plugins' ) ) {
				$all = (array) get_plugins();
			}
			foreach ( $active as $p ) {
				$plugins[] = [
					'file' => (string) $p,
					'name' => (string) ( $all[ $p ]['Name'] ?? $p ),
				];
			}
		}

		return [
			'theme'        => $theme_slug,
			'theme_name'   => $theme_name,
			'is_block_theme' => $is_fse,
			'plugins'      => $plugins,
			'wp_version'   => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '',
			// Формат адресов сайта. Без него агент строит ЧПУ-ссылки на сайте с пустым
			// permalink_structure (ручной приём 8091, чат №3: переключатель языков и
			// cross-ссылки страниц вели в 404, а план при этом числился выполненным).
			'permalink_structure' => (string) get_option( 'permalink_structure' ),
			'permalink_mode'      => '' === (string) get_option( 'permalink_structure' ) ? 'plain' : 'pretty',
		];
	}

	/**
	 * Хэш-отпечаток контекста: тема + версия WP + список плагинов.
	 * При изменении любого из этих параметров отпечаток меняется,
	 * и старый transient автоматически становится недействительным (новый ключ).
	 */
	private function context_fingerprint(): string {
		$parts = [];
		if ( function_exists( 'wp_get_theme' ) ) {
			$parts[] = (string) wp_get_theme()->get_stylesheet();
		}
		if ( function_exists( 'get_bloginfo' ) ) {
			$parts[] = (string) get_bloginfo( 'version' );
		}
		if ( function_exists( 'get_option' ) ) {
			$active = (array) get_option( 'active_plugins', [] );
			sort( $active );
			$parts[] = implode( ',', $active );
			// Смена постоянных ссылок меняет все адреса сайта — кеш контекста обязан протухнуть.
			$parts[] = 'links:' . (string) get_option( 'permalink_structure' );
		}
		return substr( md5( implode( '|', $parts ) ), 0, 10 );
	}

	/**
	 * Классифицировать задачу детерминированно (по triggers/keywords).
	 *
	 * AT-4 (agent-types.md): $task_type — выбранный агент. Правила категорий могут
	 * ограничивать применимость полем `applies_to_agents` (список слигов). Политика
	 * дефолта: поле отсутствует → правило применяется ко всем агентам; для 'auto'
	 * (и пустого типа) фильтр НЕ действует — авто-режим получает все категории.
	 *
	 * @return array{categories:string[],zone:string,risk_note:string,reject:?array,gray:?array}
	 */
	public function classify( string $user_text, ?array $site_context = null, string $task_type = '' ): array {
		$hay = mb_strtolower( $user_text );

		// 1) Чёрная зона — немедленный отказ (приоритет над серой).
		$black = $this->load( 'zones/black-zone.json' );
		foreach ( (array) ( $black['groups'] ?? [] ) as $g ) {
			if ( $this->match_keywords( $hay, (array) ( $g['keywords'] ?? [] ) ) ) {
				$bid    = (string) ( $g['id'] ?? 'black' );
				$title  = $this->zone_text( 'black', $bid, 'title', (string) ( $g['title'] ?? 'Not allowed' ) );
				$reason = $this->zone_text( 'black', $bid, 'reason', (string) ( $g['reason'] ?? 'The task is forbidden.' ) );
				$alt    = $this->zone_text( 'black', $bid, 'alternative', (string) ( $g['alternative'] ?? '' ) );
				return [
					'categories' => [],
					'zone'       => 'black',
					'risk_note'  => $reason,
					'reject'     => [
						'id'          => $bid,
						'title'       => $title,
						'reason'      => $reason,
						'alternative' => $alt,
					],
					'gray'       => null,
				];
			}
		}

		// 2) Серая зона — предупреждение + подтверждение.
		$gray_notes = [];
		$gray_hit   = null;
		$gray       = $this->load( 'zones/gray-zone.json' );
		foreach ( (array) ( $gray['patterns'] ?? [] ) as $p ) {
			if ( $this->match_keywords( $hay, (array) ( $p['keywords'] ?? [] ) ) ) {
				$gid  = (string) ( $p['id'] ?? 'gray' );
				$warn = $this->zone_text( 'gray', $gid, 'warning', (string) ( $p['warning'] ?? '' ) );
				$gray_notes[] = $warn;
				if ( null === $gray_hit ) {
					$gray_hit = [
						'id'      => $gid,
						'warning' => $warn,
						'action'  => (string) ( $p['action'] ?? '' ),
					];
				}
			}
		}

		// 3) Категории — по triggers в тексте задачи.
		$categories = [];
		foreach ( $this->category_index() as $id => $rel ) {
			$data = $this->load( $rel );
			if ( ! is_array( $data ) ) {
				continue;
			}
			$triggers = (array) ( $data['triggers'] ?? [] );
			if ( ! $this->match_keywords( $hay, $triggers ) ) {
				continue;
			}
			// Категории plugin-* учитываются ТОЛЬКО если плагин реально активен.
			// Иначе URL вроде mebelstore.by матчит «store» → plugin-woocommerce
			// и отравляет план + scope-гейт (чат #248).
			$requires = (array) ( $data['requires_plugins'] ?? [] );
			if ( $requires && ! $this->plugins_active( $requires, $site_context ) ) {
				continue;
			}
			// AT-4: фильтр по типу агента. Поле `applies_to_agents` ограничивает,
			// каким агентам нужна эта категория. Пустой список → всем; 'auto' → всем.
			$applies = (array) ( $data['applies_to_agents'] ?? [] );
			if ( $applies && '' !== $task_type && 'auto' !== $task_type
				&& ! in_array( $task_type, $applies, true ) ) {
				continue;
			}
			$categories[] = $id;
		}

		if ( $gray_hit ) {
			return [
				'categories' => $categories,
				'zone'       => 'gray',
				'risk_note'  => implode( ' ', array_filter( $gray_notes ) ),
				'reject'     => null,
				'gray'       => $gray_hit,
			];
		}

		// Опционально дополняем категории через LLM (выключено по умолчанию).
		$categories = $this->llm_enrich_categories( $user_text, $categories );

		return [
			'categories' => $categories,
			'zone'       => 'white',
			'risk_note'  => '',
			'reject'     => null,
			'gray'       => null,
		];
	}

	/**
	 * Категории, для которых нужен тяжёлый UI-стек (карта темы, DNA, калибровка).
	 */
	const UI_CATEGORIES = [ 'ui-design', 'layout-skeleton' ];

	/**
	 * Стемы запроса на изменение для is_edit_intent(). Подстроковое совпадение
	 * намеренно широкое: сюда попадают и «сделай», и «переделаю», и «надо», и
	 * «чтобы» — лишнее срабатывание лишь возвращает прежнее поведение, а
	 * недостаточное сняло бы гарантии Фазы 1.5.
	 */
	private const WRITE_MARKERS = [
		'сдел', 'сдела', 'сделай', 'добав', 'измени', 'поменя', 'постав', 'убер', 'удал',
		'замен', 'настрой', 'исправ', 'передел', 'встав', 'поправ', 'почин', 'созда',
		'обнов', 'прикру', 'привяж', 'подключ', 'отключ', 'выров', 'увелич', 'уменьш',
		'перекрас', 'закрас', 'переимен', 'налад', 'реализ', 'сверст', 'стилиз', 'отформат',
		'перемест', 'допил', 'скрой', 'спряч', 'нарис', 'переклю', 'допиши', 'напиши',
		'задать', 'убав', 'прибав', 'сотри', 'надо', 'нужн', 'хочу', 'чтобы', 'пора',
		'add', 'make', 'chang', 'creat', 'remov', 'delet', 'replac', 'fix', 'updat',
		'inser', 'adjust', 'style', 'align', 'implement', 'build', 'redesign', 'edit',
		'modify', 'hide', 'install', 'enable', 'disable', 'rename', 'move', 'set up',
		'want', 'should', 'need', 'please',
	];

	/**
	 * Глаголы собственно изменения — по ним is_change_outcome() решает, требует ли
	 * этап правки. От WRITE_MARKERS отличается отсутствием модальностей («надо»,
	 * «нужно», «чтобы», want/should/need/please): они описывают необходимость, а не
	 * результат, и превращали честный читательский этап («найти таблицу») в правочный
	 * (инцидент чата №1 на raw-wp: пинок вынудил модель создать мусорный файл-паттерн).
	 * Стем «настрой» заменён на «настрои»: существительное «настройкам» в done_when
	 * («согласно настройкам show_on_front») не должно читаться как «настроить».
	 */
	private const CHANGE_VERBS = [
		'сдел', 'сдела', 'сделай', 'добав', 'измени', 'поменя', 'постав', 'убер', 'удал',
		'замен', 'настрои', 'исправ', 'передел', 'встав', 'поправ', 'почин', 'созда',
		'обнов', 'прикру', 'привяж', 'подключ', 'отключ', 'выров', 'увелич', 'уменьш',
		'перекрас', 'закрас', 'переимен', 'налад', 'реализ', 'сверст', 'стилиз', 'отформат',
		'перемест', 'допил', 'скрой', 'спряч', 'нарис', 'переклю', 'допиши', 'напиши',
		'задать', 'убав', 'прибав', 'сотри', 'перенес', 'размест', 'повес',
		'add', 'make', 'chang', 'creat', 'remov', 'delet', 'replac', 'fix', 'updat',
		'inser', 'adjust', 'style', 'align', 'implement', 'build', 'redesign', 'edit',
		'modify', 'hide', 'install', 'enable', 'disable', 'rename', 'move', 'set up',
	];

	/**
	 * Стемы запроса на чтение/осмотр. Проверяются только когда не найден ни один
	 * глагол изменения, поэтому столкновения не опасны: «доведи до ума» или
	 * «как сделать кнопку» содержат маркер правки и ловятся раньше.
	 */
	private const READ_MARKERS = [
		'покажи', 'показат', 'списк', 'перечисл', 'сколько', 'какие', 'какой', 'какая',
		'какое', 'что за', 'что такое', 'где', 'куда', 'откуда', 'почему', 'зачем',
		'как устро', 'как работает', 'как сделан', 'найти', 'найди', 'осмотр', 'изучи',
		'узнай', 'опиши', 'расскажи', 'доклажи', 'статус', 'итог', 'отчет', 'отчёт',
		'ревиз', 'проверь', 'просмотри', 'посмотри', 'посмотреть', 'посмотрим',
		'list', 'show', 'what', 'which', 'where', 'why', 'how much', 'how many',
		'find', 'look', 'check', 'report', 'status', 'describe', 'tell', 'overview',
	];

	/**
	 * 25a: намерение править. Категории сами по себе не различают «поменяй кнопку
	 * в шапке» и «сколько страниц на сайте» — слово «страниц» является триггером
	 * layout-skeleton, и на справочный вопрос вешалось 19 КБ контекста плюс
	 * обязательный page_snapshot. Решает текст задачи, а не только категория.
	 *
	 * Значение по умолчанию — true: неясная формулировка без явных маркеров должна
	 * вести себя как раньше, иначе ослабляется визуальная верификация.
	 */
	public function is_edit_intent( string $text ): bool {
		$hay = mb_strtolower( trim( $text ) );
		if ( '' === $hay ) {
			return true;
		}
		if ( $this->match_keywords( $hay, self::WRITE_MARKERS ) ) {
			return true;
		}
		if ( $this->match_keywords( $hay, self::READ_MARKERS ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Требует ли текст изменения на сайте — строго. В отличие от is_edit_intent()
	 * здесь нет «неясного» значения по умолчанию: нет глагола изменения — нет и
	 * требования. Нужно это для формулировок, которые нельзя трактовать односторонне:
	 * этап плана «Аудит стилей. Выявлены файлы, влияющие на цвет кнопок» не содержит
	 * ни одного маркера, а is_edit_intent() вернул бы true — и этап требовал бы правку,
	 * которую он дать не может, превратив проверку в ловушку.
	 *
	 * Один стоп-принцип (инцидент чата №1 на raw-wp): этап аналитический, если его
	 * цель «узнать/найти/зафиксировать», а не «изменить». Поэтому явный глагол
	 * изменения побеждает цель чтения (этап «найти и заменить» — правочный), а цель
	 * чтения без глагола изменения — нет. Модель сохраняет свободу выбора
	 * инструментов: гейт лишь не наказывает её за честное чтение.
	 */
	public function is_change_outcome( string $text ): bool {
		$hay = mb_strtolower( trim( $text ) );
		if ( '' === $hay ) {
			return false;
		}
		if ( $this->match_keywords( $hay, self::CHANGE_VERBS ) ) {
			return true;
		}
		if ( $this->match_keywords( $hay, self::READ_MARKERS ) ) {
			return false;
		}
		return false;
	}

	/**
	 * 25a: нужен ли задаче тяжёлый UI-стек — категория И намерение править.
	 * Единственный источник правды и для сборок промпта, и для гейтов (10j, finish).
	 */
	public function needs_ui_stack( array $cls, string $user_text ): bool {
		if ( ! array_intersect( self::UI_CATEGORIES, (array) ( $cls['categories'] ?? [] ) ) ) {
			return false;
		}
		return $this->is_edit_intent( $user_text );
	}

	/**
	 * Опциональный LLM-классификатор (dynamic-p): используется только если задан
	 * classifier_model и включён флаг use_llm_classifier, и триггеры не дали категорий.
	 * Зоны при этом НЕ повышаются (black/gray решаются детерминированно) — LLM лишь
	 * дополняет список категорий для сборки промпта. По умолчанию выключено (без latency).
	 */
	private function llm_enrich_categories( string $user_text, array $categories ): array {
		if ( ! VibeWP_Config::use_llm_classifier() || $categories ) {
			return $categories;
		}
		$llm = VibeWP_Llm_TransportFactory::make();
		if ( '' === $llm->classifier_model() || ! $llm->is_configured() ) {
			return $categories;
		}
		$index = $this->category_index();
		$sys   = 'You are a WordPress task classifier. Return ONLY JSON: {"categories":[...]} — the ids of the relevant categories from the available ones: ' . implode( ', ', array_keys( $index ) ) . '. If nothing fits — return an empty array.';
		$data  = $llm->complete_json( $sys, 'Task: ' . $user_text );
		if ( ! is_array( $data ) || empty( $data['categories'] ) || ! is_array( $data['categories'] ) ) {
			return $categories;
		}
		foreach ( $data['categories'] as $id ) {
			$id = (string) $id;
			if ( isset( $index[ $id ] ) && ! in_array( $id, $categories, true ) ) {
				$categories[] = $id;
			}
		}
		return $categories;
	}

	/**
	 * Пользовательский текст зоны (title/reason/alternative/warning) из i18n по id правила.
	 * Если ключа zone.{zone}.{id}.{field} нет ни в текущем словаре, ни в en — фоллбек на текст из JSON.
	 */
	private function zone_text( string $zone, string $id, string $field, string $fallback ): string {
		if ( '' === $id || ! class_exists( 'VibeWP_I18n' ) ) {
			return $fallback;
		}
		$key  = 'zone.' . $zone . '.' . $id . '.' . $field;
		$dict = VibeWP_I18n::dict();
		$en   = VibeWP_I18n::dict( 'en' );
		if ( isset( $dict[ $key ] ) || isset( $en[ $key ] ) ) {
			$val = VibeWP_I18n::t( $key );
			return '' !== $val ? $val : $fallback;
		}
		return $fallback;
	}

	/**
	 * Проверка активности плагинов: все slug'и из $slugs должны быть в списке
	 * активных плагинов site_context. Используется для фильтрации plugin-*
	 * категорий — если WooCommerce не установлен, plugin-woocommerce не нужна.
	 */
	private function plugins_active( array $slugs, ?array $site_context ): bool {
		if ( ! is_array( $site_context ) || empty( $site_context['plugins'] ) ) {
			return false;
		}
		$active_hay = '';
		foreach ( (array) $site_context['plugins'] as $p ) {
			$active_hay .= mb_strtolower( (string) ( $p['file'] ?? '' ) ) . ' ';
		}
		foreach ( $slugs as $slug ) {
			if ( false === mb_strpos( $active_hay, mb_strtolower( (string) $slug ) ) ) {
				return false;
			}
		}
		return true;
	}

	/** Есть ли хотя бы одно совпадение keyword/trigger (подстрока, lowercase). */
	private function match_keywords( string $hay, array $needles ): bool {
		foreach ( $needles as $n ) {
			$n = mb_strtolower( trim( (string) $n ) );
			if ( '' === $n ) {
				continue;
			}
			if ( false !== mb_strpos( $hay, $n ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Собрать системный промпт из релевантных правил.
	 *
	 * @param array  $classification результат classify()
	 * @param array  $site_context   результат site_context()
	 * @param string $model          имя основной модели (для строки «Model:»)
	 */
	public function assemble( array $classification, array $site_context, string $model = '' ): string {
		$parts = [];

		// База — всегда.
		foreach ( [ 'base/system-core.json', 'base/wp-standards.json', 'base/output-format.json' ] as $rel ) {
			$data = $this->load( $rel );
			if ( is_array( $data ) && ! empty( $data['rules'] ) ) {
				$parts[] = $this->render_rules( (string) ( $data['id'] ?? $rel ), null, (array) $data['rules'] );
			}
		}

		// Категории задачи.
		$index = $this->category_index();
		$cat_titles = [];
		foreach ( (array) ( $classification['categories'] ?? [] ) as $id ) {
			if ( ! isset( $index[ $id ] ) ) {
				continue;
			}
			$data = $this->load( $index[ $id ] );
			if ( is_array( $data ) && ! empty( $data['rules'] ) ) {
				$title = (string) ( $data['title'] ?? $id );
				$cat_titles[] = $title;
				$parts[] = $this->render_rules( $id, $title, (array) $data['rules'] );
			}
		}

		// Контекст темы.
		$parts[] = $this->render_theme_context( $site_context );

		// Контекст активных плагинов.
		$plugin_ctx = $this->render_plugin_context( $site_context );
		if ( '' !== $plugin_ctx ) {
			$parts[] = $plugin_ctx;
		}

		// Живой контекст сайта (JSON) + схема инструментов + модель.
		$parts[] = "# SITE CONTEXT\n" . wp_json_encode(
			[
				'theme'      => $site_context['theme'] ?? '',
				'theme_name' => $site_context['theme_name'] ?? '',
				'is_block_theme' => (bool) ( $site_context['is_block_theme'] ?? false ),
				'wp_version' => $site_context['wp_version'] ?? '',
				'active_plugins' => array_map(
					static fn( $p ) => $p['name'] ?? $p['file'] ?? '',
					(array) ( $site_context['plugins'] ?? [] )
				),
				'task_categories' => (array) ( $classification['categories'] ?? [] ),
				'content_facts' => $this->live_content_context(),
			],
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);

		// Рекламируем модели ТОЛЬКО доступные инструменты (редакция × возможности
		// сервера × подписка): недоступные не должны попадать в промпт, иначе модель
		// бьётся в tool_unavailable вместо смены стратегии.
		$schema = implode( ', ', VibeWP_Tools::available_tool_names() );

		// Ограничения редакции (Lite vs Pro) — ПЕРЕД списком инструментов,
		// чтобы модель сразу увидела контекст доступных возможностей.
		$cap_notice = $this->capability_notice();
		if ( '' !== $cap_notice ) {
			$parts[] = $cap_notice;
		}

		$parts[] = "# EVIDENCE BOUNDARIES\n"
			. "User global-style overrides are wp_global_styles posts, not options. A missing get_option result cannot prove that database style overrides are absent. If the available tools cannot inspect the relevant storage, state that it is unknown. "
			. "Global CSS rules do not require has-*-color classes on the element. HTML presence is not appearance: use target-bound DOM assertions for structure and look for visual quality. PHP tools do not measure computed styles. "
			. "Report only capabilities present in the effective tool schema, including lint. Keep intermediate stage results to at most three short sentences; save the overall outcome summary for the end.";
		$parts[] = "# YOUR TOOLS (native API schemas are authoritative)\n" . $schema;

		if ( '' !== $model ) {
			$parts[] = 'Model: ' . $model . '.';
		}

		// Языковая директива здесь не дублируется: единственный авторитетный блок
		// `# LANGUAGE` добавляет агент (VibeWP_Agent::build_system_prompt) — он знает язык
		// настроек и язык сообщения. Две формулировки в одном промпте конфликтовали: более
		// слабая («keep identifiers in English») сбивала модель и план выходил английским.
		return implode( "\n\n", array_filter( $parts ) );
	}

	/**
	 * Блок системного промпта о фактических возможностях окружения: честно сообщает
	 * модели, что недоступно в Lite-редакции и как себя вести.
	 *
	 * @return string Markdown-блок или '' если ограничений нет (Pro).
	 */
	public function capability_notice(): string {
		// Проверяем, Lite ли это.
		if ( ! class_exists( 'VibeWP_Edition' ) || ! VibeWP_Edition::is_lite() ) {
			return ''; // Pro — никаких ограничений не добавляем.
		}

		// Lite-редакция: объясняем модели, чего НЕТ и что ЕСТЬ.
		return <<<'LITE_NOTICE'
# ENVIRONMENT: VibeCodeWP Lite (WordPress.org edition)

Lite has no fs_write, fs_patch, fs_delete, arbitrary PHP execution (wp_exec),
CLI lint, or sandbox. Never write executable files or bypass these boundaries.
Available tools are listed below; only their effective schemas are authoritative.

CONTENT FIRST:
- Create a page/post with wp_action op=create_post, post_type=page/post and HTML or
  Gutenberg post_content. Default to draft; publish ONLY if the user requested it.
  Read back with wp_action op=get_post. Report the actual status and edit link.
- post_edit ONLY patches post_content of an EXISTING post_id; it never creates.
- wp_action update_post updates existing fields; use post_edit for local patches.
- Creating ordinary content needs no new theme template, PHP hook, or Pro upgrade.
- Discover existing IDs with wp_action list_posts. Never probe post_id=0.
- When available in the operation schema, get_template/update_template read and
  patch existing block templates/parts through native DB overrides. A theme-file
  source alone is NOT an edition blocker. Preserve the actual homepage and content.
- Prefer block-local style attributes; get_global_styles/update_global_styles can
  change authorized structured theme styles. They do not expose arbitrary CSS.
- Native theme writes need a fresh state_hash as expected_hash. Read the actual
  target page first, verify that same render afterwards, and never broaden scope.
- For appearance/reference matching use look after the change. Stored data and
  text-only tasks use read-back/DOM evidence. Missing screenshots mean unverified,
  not that Lite cannot edit. Do not claim a picture was assessed without evidence.
- Block themes still display ordinary posts/pages. Use locate_render when the
  source is unknown; never infer a theme-file source merely from a block theme.

LIMITATIONS:
- Media: Lite cannot download a file from an external URL into the library, but it
  DOES assign files that are already there: list_attachments finds them, and
  set_site_logo / set_site_icon assign a real image by attachment_id through native
  WordPress settings. So for "set my logo/favicon from a link": say in one line
  that the download itself is the user's step, ask them to add the file in
  «Медиафайлы → Добавить новый», then finish the job with list_attachments +
  set_site_logo/set_site_icon in the same run when the file exists. Never claim a
  logo or favicon is installed while the stored option points at nothing, and do
  not burn steps probing upload or template workarounds.
- If the active task genuinely requires unavailable capabilities, finish THAT
  task with a concise factual limitation. Include [Edition blocked] in the answer.
  Independent content tasks must still run. Do not promise unavailable actions.
- Lead with the actual result and its link. If work remains blocked, explain it
  once, then give specific native-editor/manual instructions from inspected facts.
  If facts are missing, label the instructions as general guidance. Preserve code.
- Pro at https://vibecodewp.pro/ is one option for file/PHP work, not the first
  response to an ordinary content task. Never repeat upgrade lists or imply that
  a missing API, host permission, screenshot or service quota is a wp.org ban.
- Never infer that functions.php is absent because a theme is a block theme.
- Do not retry unavailable tools. Never claim Pro bypasses permissions or safety.
- Keep stage reports to one short result and its evidence; do not restate the plan.
LITE_NOTICE;
	}

	/** Отрендерить блок правил: заголовок + маркированный список. */
	private function render_rules( string $id, ?string $title, array $rules ): string {
		$head = $title ? ( '# ' . $title ) : ( '# ' . strtoupper( str_replace( '-', ' ', $id ) ) );
		$lines = [];
		foreach ( $rules as $r ) {
			$r = trim( (string) $r );
			if ( '' !== $r ) {
				$lines[] = '- ' . $r;
			}
		}
		return $head . "\n" . implode( "\n", $lines );
	}

	/** Правила для активной темы (первый подходящий entry + default). */
	private function render_theme_context( array $site_context ): string {
		$data = $this->load( 'context/theme-rules.json' );
		if ( ! is_array( $data ) ) {
			return '';
		}
		$haystack = mb_strtolower(
			( $site_context['theme'] ?? '' ) . ' ' .
			( $site_context['theme_name'] ?? '' ) . ' ' .
			( ! empty( $site_context['is_block_theme'] ) ? 'fse block full site' : 'classic php' )
		);
		$rules = [];
		$label = '';
		foreach ( (array) ( $data['entries'] ?? [] ) as $e ) {
			if ( $this->match_keywords( $haystack, (array) ( $e['match'] ?? [] ) ) ) {
				$label = (string) ( $e['label'] ?? '' );
				$rules = (array) ( $e['rules'] ?? [] );
				break;
			}
		}
		$rules = array_merge( (array) ( $data['default'] ?? [] ), $rules );
		if ( ! $rules ) {
			return '';
		}
		return $this->render_rules( 'theme', 'THEME: ' . ( $label ?: ( $site_context['theme_name'] ?? 'active' ) ), $rules );
	}

	/** Правила для активных плагинов (все сработавшие entries). */
	private function render_plugin_context( array $site_context ): string {
		$data = $this->load( 'context/plugin-rules.json' );
		if ( ! is_array( $data ) ) {
			return '';
		}
		$parts = [];
		$hay   = '';
		foreach ( (array) ( $site_context['plugins'] ?? [] ) as $p ) {
			$hay .= mb_strtolower( ( $p['file'] ?? '' ) . ' ' . ( $p['name'] ?? '' ) ) . ' ';
		}
		foreach ( (array) ( $data['entries'] ?? [] ) as $e ) {
			if ( $this->match_keywords( $hay, (array) ( $e['match'] ?? [] ) ) ) {
				foreach ( (array) ( $e['rules'] ?? [] ) as $r ) {
					$parts[] = '- ' . trim( (string) $r );
				}
			}
		}
		if ( ! $parts ) {
			return '';
		}
		return "# ACTIVE PLUGINS (respect their APIs)\n" . implode( "\n", $parts );
	}
}
