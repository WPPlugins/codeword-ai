<?php
/**
 * VibeWP Tools — фасад «руки» агента.
 *
 * Делегирует исполнение трём подклассам:
 *   - VibeWP_FileTools  (fs_read, fs_list, fs_grep, fs_write, fs_patch, fs_delete, php_lint)
 *   - VibeWP_ExecTools  (wp_exec, wp_context, wp_action, post_edit)
 *   - VibeWP_HttpTools  (page_check, page_snapshot, health_check)
 *
 * Здесь же: site_map (базовая карта темы + расширенная через VibeWP_RepoMap, п.25),
 * theme_dna, locate_render (где рендерится элемент, Фаза C), schema/openai_tools,
 * execute()-диспетчер.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-vibewp-toolshelpers.php';

class VibeWP_Tools {

	use VibeWP_Tools_Helpers;

	private ?array $site_map_cache  = null;
	private ?array $theme_dna_cache = null;
	private ?VibeWP_RepoMap $repo_map = null;
	private ?VibeWP_RenderLocator $render_locator = null;

	private VibeWP_FileTools $file_tools;
	private VibeWP_ExecTools $exec_tools;
	private VibeWP_HttpTools $http_tools;

	/**
	 * Инструменты, которые что-то меняют на диске или в БД. После успешного
	 * вызова сбрасываются кэши карты сайта: отпечаток repo-карты считает файлы
	 * темы, но не видит правок в плагинах/БД, а `site_map()` держит результат
	 * в процессе — агент иначе продолжил бы работать по устаревшей структуре.
	 */
	const MUTATING_TOOLS = [ 'fs_write', 'fs_patch', 'fs_delete', 'wp_exec', 'wp_action', 'post_edit' ];

	/** Potential writes drive authorization; observed writes drive completion. */
	public static function call_mutates( string $name, array $args ): bool {
		if ( 'wp_action' === $name ) return VibeWP_ExecTools::wp_action_is_mutating( (string) ( $args['op'] ?? '' ) );
		if ( 'wp_exec' === $name ) return (bool) preg_match( '~\b(wp_update_post|wp_insert_post|wp_delete_post|wp_trash_post|untrash_post|add_post_meta|update_post_meta|delete_post_meta|update_option|delete_option|add_option|wp_set_auth_cookie|activate_plugin|deactivate_plugins|install_plugin|uninstall_plugin|wp_update_theme|file_put_contents|file_append|fputs|unlink|rmdir|mkdir|copy|rename|touch|wp_handle_upload)\b~', (string) ( $args['code'] ?? '' ) );
		return in_array( $name, self::MUTATING_TOOLS, true );
	}

	public static function result_changed( string $name, array $result ): bool {
		if ( ! empty( $result['skipped'] ) ) return false;
		if ( array_key_exists( 'changed', $result ) ) return true === $result['changed'];
		if ( 'wp_exec' === $name ) return ! empty( $result['files_changed'] ) || ! empty( $result['post_backups'] ) || ! empty( $result['side_backups'] );
		if ( empty( $result['ok'] ) ) return false;
		if ( 'wp_action' === $name ) return false; // Legacy success alone is not evidence.
		if ( 'post_edit' === $name && isset( $result['applied'] ) ) return $result['applied'] > 0;
		return in_array( $name, self::MUTATING_TOOLS, true );
	}

	public function __construct() {
		$this->init_paths();
		$this->file_tools = new VibeWP_FileTools();
		$this->exec_tools = new VibeWP_ExecTools();
		$this->http_tools = new VibeWP_HttpTools();
	}

	/* ---------- ПУБЛИЧНЫЙ ДИСПЕТЧЕР ---------- */

	/**
	 * Выполнить вызов инструмента. Делегирует подклассам.
	 */
	public function execute( string $name, array $args, int $chat_id ): array {
		// Проверяем доступность инструмента (гейтинг Lite/Pro).
		if ( class_exists( 'VibeWP_EnvProbe' ) ) {
			$info = VibeWP_EnvProbe::tool_info( $name );
			if ( null !== $info && empty( $info['available'] ) ) {
				return [
					'ok'          => false,
					'code'        => 'tool_unavailable',
					'error'       => 'Инструмент ' . $name . ' недоступен в текущей редакции.' . ( ! empty( $info['reason'] ) ? ' ' . $info['reason'] : '' ),
					'next_action' => ! empty( $info['fallback'] ) ? $info['fallback'] : 'Используй доступные инструменты: ' . implode( ', ', VibeWP_EnvProbe::available_tools() ) . '.',
				];
			}
		}

		$result = $this->dispatch( $name, $args, $chat_id );
		if ( self::result_changed( $name, $result ) ) {
			$this->forget_maps();
		}
		return $result;
	}

	/** Собственно диспетчер вызовов (бывшее тело execute). */
	private function dispatch( string $name, array $args, int $chat_id ): array {
		try {
			switch ( $name ) {
				// Файловые.
				case 'fs_read':    return $this->file_tools->fs_read( $args, $chat_id );
				case 'fs_list':    return $this->file_tools->fs_list( $args, $chat_id );
				case 'fs_grep':    return $this->file_tools->fs_grep( $args, $chat_id );
				case 'fs_write':   return $this->file_tools->fs_write( $args, $chat_id );
				case 'fs_patch':   return $this->file_tools->fs_patch( $args, $chat_id );
				case 'fs_delete':  return $this->file_tools->fs_delete( $args, $chat_id );
				case 'php_lint':   return $this->file_tools->php_lint( $args );
				// Исполнение.
				case 'wp_context': return $this->exec_tools->wp_context();
				case 'wp_action':  return $this->exec_tools->wp_action( $args, $chat_id );
				case 'wp_exec':    return $this->exec_tools->wp_exec( $args, $chat_id );
				case 'post_edit':  return $this->exec_tools->post_edit( $args, $chat_id );
				// HTTP.
				case 'page_check':    return $this->http_tools->page_check( $args );
				case 'page_snapshot': return $this->http_tools->page_snapshot( $args );
				case 'health_check':  return $this->http_tools->health_check( $args, $chat_id );
				// Мета-инструменты (остаются здесь).
				case 'site_map':       return $this->site_map( $args );
				case 'theme_dna':      return $this->theme_dna();
				case 'locate_render':  return $this->render_locator()->locate( $args );
				// Визуальный цикл «глаза»: скриншот делает браузер пользователя.
				case 'look':           return $this->look_request( $args, $chat_id );
				default:
					// Список инструментов обязателен: без него модель повторяет битое имя
					// шаг за шагом, упирается в loop guard и срывает выполнение плана.
					return [
						'ok' => false,
						'code' => 'unknown_tool',
						'error' => 'Неизвестный инструмент: ' . $name . '. Доступно: ' . implode( ', ', self::available_tool_names() ),
						'next_action' => 'Используй один из доступных инструментов. Если опечатался — исправь имя.',
					];
			}
		} catch ( \Throwable $e ) {
			// Фикс 2026-10-07: структурированная ошибка вместо голого сообщения.
			// Модель должна понимать причину и знать, что делать дальше.
			$cause = $e->getMessage();
			return [
				'ok' => false,
				'code' => 'tool_exception',
				'error' => 'Инструмент ' . $name . ' завершился с ошибкой: ' . $cause,
				'cause' => $cause,
				'next_action' => 'Проверь аргументы инструмента и повтори один раз. При повторном провале попробуй альтернативный инструмент (например, locate_render вместо page_snapshot, или fs_grep для поиска текста).',
			];
		}
	}

	/* ---------- ИМЕНА ИНСТРУМЕНТОВ ---------- */

	/** Кэш канонических имён: schema() каждый раз пересобирает полный массив. */
	private static ?array $tool_names = null;

	/** Имена всех объявленных инструментов. */
	public static function tool_names(): array {
		if ( null === self::$tool_names ) {
			$names = [];
			foreach ( self::schema() as $t ) {
				$name = (string) ( $t['name'] ?? '' );
				if ( '' !== $name ) {
					$names[] = $name;
				}
			}
			self::$tool_names = $names;
		}
		return self::$tool_names;
	}

	/**
	 * Привести имя инструмента из ответа модели к каноническому.
	 *
	 * Имена портятся по-разному: openai/gpt-oss дописывает в имя служебные каналы
	 * («fs_grep<|channel|>commentary»), часть провайдеров разрешает дефисы вместо
	 * подчёркиваний, встречаются префиксы `functions.` и кавычки. Пока имя не узнано,
	 * диспетчер отвечает «Неизвестный инструмент», модель повторяет вызов и упирается в
	 * loop guard — то есть теряется рабочий шаг задачи, а не опечатка. Поэтому чистка
	 * делается ДО исполнения, а не в момент ошибки.
	 *
	 * Угадывать молча нельзя: имя, подходящее сразу под два инструмента, оставляем как
	 * есть — лучше внятный ответ диспетчера, чем исполнение не того инструмента.
	 *
	 * @return string каноническое имя либо исходное, если не узнано вовсе.
	 */
	public static function normalize_tool_name( string $raw ): string {
		$names = self::tool_names();
		$lower = strtolower( trim( $raw ) );
		if ( in_array( $lower, $names, true ) ) {
			return $lower;
		}

		// 1) Служебные токены вида <|channel|> и приклеенные к имени слова каналов.
		$clean = preg_replace( '/<\|[^|>]*\|>?/u', ' ', $raw ) ?? '';
		$clean = preg_replace( '~^\s*(?:functions?|tools?)[.:/]\s*~i', '', $clean ) ?? '';
		$clean = preg_replace(
			'~\b(?:commentary|analysis|final|channel|thinking|reply|message|assistant|user|system|tool|functions?|calls?)\b~i',
			' ',
			$clean
		) ?? '';

		// 2) Обёртки и написания: кавычки, backtick, пробелы, дефис вместо подчёркивания.
		$tight = strtolower( str_replace( '-', '_', $clean ) );
		$tight = preg_replace( '~[^a-z0-9_]+~', '', $tight ) ?? '';
		if ( '' === $tight ) {
			return $raw;
		}
		if ( in_array( $tight, $names, true ) ) {
			return $tight;
		}

		// 3) Сравнение без подчёркиваний: «fs grep», «fsgrep», «fs-grep» — один инструмент.
		$loose = str_replace( '_', '', $tight );
		$bykey = [];
		foreach ( $names as $name ) {
			$bykey[ str_replace( '_', '', $name ) ] = $name;
		}
		if ( isset( $bykey[ $loose ] ) ) {
			return $bykey[ $loose ];
		}

		// 4) Известное имя — начало испорченного (к нему прилипли остатки).
		$best    = '';
		$bestlen = 0;
		foreach ( $bykey as $key => $name ) {
			if ( '' !== $key && 0 === strpos( $loose, $key ) && strlen( $key ) > $bestlen ) {
				$best    = $name;
				$bestlen = strlen( $key );
			}
		}
		if ( '' !== $best ) {
			return $best;
		}

		// 5) Единственное близкое написание (опечатка). Спорные варианты не угадываем.
		$cands = [];
		foreach ( $names as $name ) {
			$score = 0.0;
			similar_text( $loose, str_replace( '_', '', $name ), $score );
			if ( $score >= 80.0 ) {
				$cands[] = $name;
			}
		}
		return 1 === count( $cands ) ? $cands[0] : $raw;
	}

	/**
	 * Нативный OpenAI-формат tools для поля `tools` в Chat Completions API.
	 * Источник — available_schema(): недоступные инструменты модели не рекламируются,
	 * их вызов всё равно вернул бы tool_unavailable в dispatch-guard.
	 */
	public static function openai_tools(): array {
		$out = [];
		foreach ( self::available_schema() as $t ) {
			// Пустой JSON-Schema-объект обязан уходить в тело запроса как {} (объект),
			// а не [] (массив): json_encode([]) даёт `[]`, и строгие провайдеры
			// (DeepInfra) отвергают весь tools-запрос — «"properties": [] is not of type
			// object» (400) либо «inference exception» (500). OpenRouter это проглатывал,
			// поэтому баг всплыл только при подключении DeepInfra (05.10.2026).
			$params = $t['parameters'];
			if ( ! is_array( $params ) || [] === $params ) {
				$params = [ 'type' => 'object', 'properties' => new \stdClass() ];
			} elseif ( isset( $params['properties'] ) && [] === $params['properties'] ) {
				$params['properties'] = new \stdClass();
			}
			$out[] = [
				'type'     => 'function',
				'function' => [
					'name'        => $t['name'],
					'description' => $t['description'],
					'parameters'  => $params,
				],
			];
		}
		return $out;
	}

	/**
	 * Схема, отфильтрованная по доступности (редакция × возможности сервера × подписка).
	 * Именно этот список видят модель (openai_tools) и системный промпт (rules.php):
	 * недоступные инструменты не рекламируются, чтобы модель не вызывала их впустую.
	 */
	public static function available_schema(): array {
		if ( ! class_exists( 'VibeWP_EnvProbe' ) ) {
			return self::schema();
		}
		$avail = VibeWP_EnvProbe::available_tools();
		$out   = [];
		foreach ( self::schema() as $t ) {
			if ( in_array( (string) ( $t['name'] ?? '' ), $avail, true ) ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	/** Имена доступных в текущем окружении инструментов. */
	public static function available_tool_names(): array {
		$names = [];
		foreach ( self::available_schema() as $t ) {
			$names[] = (string) $t['name'];
		}
		return $names;
	}

	/**
	 * JSON Schema для инструментов — передаётся в системный промпт.
	 */
	public static function schema(): array {
		return [
			[
				'name'        => 'fs_read',
				'description' => 'Прочитать содержимое файла внутри wp-content. Возвращает текст, обрезанный при необходимости.',
				'parameters'  => [
					'type'       => 'object',
					'properties' => [
						'path' => [ 'type' => 'string', 'description' => 'Путь относительно корня WP, например wp-content/themes/twentytwentyfive/patterns/header.php' ],
					],
					'required' => [ 'path' ],
				],
			],
			[
				'name'        => 'fs_list',
				'description' => 'Список файлов и директорий внутри wp-content.',
				'parameters'  => [
					'type'       => 'object',
					'properties' => [
						'dir' => [ 'type' => 'string', 'description' => 'Директория для listing, по умолчанию wp-content/' ],
					],
				],
			],
			[
				'name'        => 'fs_grep',
				'description' => 'Поиск по содержимому файлов. query — буквенный, regex — регулярное выражение без разделителей.',
				'parameters'  => [
					'type'       => 'object',
					'properties' => [
						'query' => [ 'type' => 'string', 'description' => 'Точная строка для поиска.' ],
						'regex' => [ 'type' => 'string', 'description' => 'Регулярное выражение (без разделителей, до 300 байт).' ],
						'dir'   => [ 'type' => 'string', 'description' => 'Папка для поиска (не весь wp-content!). Например: wp-content/themes/twentytwentyfive/' ],
					],
				],
			],
			[
				'name'        => 'site_map',
				'description' => 'Repo-карта. scope="theme" (по умолчанию) — файлы активной темы; "components" — связи компонентов: какой файл template-part реально рендерится, где он используется, link на pattern, мёртвые копии, переопределения из БД; "site" — дерево за пределами темы (mu-plugins, плагины, темы, uploads); "all" — сводка счётчиков. focus="<текст задачи>" — целевая выдача: только релевантные узлы, русские словоформы понимают («шапка» → header).',
				'parameters'  => [
					'type'       => 'object',
					'properties' => [
						'scope' => [ 'type' => 'string', 'enum' => [ 'theme', 'components', 'site', 'all' ], 'description' => 'Глубина карты. theme — как раньше.' ],
						'focus' => [ 'type' => 'string', 'description' => 'Текст задачи или 2–4 ключевых слова: вернёт только совпавшие узлы вместо всего дерева.' ],
						'limit' => [ 'type' => 'integer', 'description' => 'Максимум узлов для focus (1–60).' ],
					],
				],
			],
			[
				'name'        => 'theme_dna',
				'description' => 'Снимок дизайн-системы активной темы: токены theme.json, CSS-переменные, block styles, style handles.',
				'parameters'  => [ 'type' => 'object', 'properties' => [] ],
			],
			[
				'name'        => 'locate_render',
				'description' => 'Где элемент или текст рендерится на самом деле и какой файл является источником истины. Кандидаты отсортированы по силе слоя: кастомизированный шаблон в БД (перекрывает файл темы) → разметка блока в post_content → templates/parts/patterns темы → theme.json → CSS темы → плагины. Обязателен перед правкой оформления, если непонятно какой файл отвечает за элемент: правка не того файла выглядит успешной, но страницу не меняет. В ответе есть decision (что открыть и чем править), token_meanings (классы has-*, которые задаются атрибутом блока и theme.json, а не CSS) и rendered (фактический слой со страницы).',
				'parameters'  => [
					'type'       => 'object',
					'properties' => [
						'selector' => [ 'type' => 'string', 'description' => 'CSS-селектор элемента: "#hero-quarter", ".hero__figure", "footer nav a".' ],
						'text'     => [ 'type' => 'string', 'description' => 'Дословный текст элемента (заголовок секции, подпись кнопки), если класс неизвестен.' ],
						'path'     => [ 'type' => 'string', 'description' => 'Путь страницы для проверки по фактическому HTML, по умолчанию "/". Передай "" чтобы не делать снимок.' ],
					],
				],
			],
			[
				'name'        => 'fs_write',
				'description' => 'Записать файл целиком. Только текстовые расширения. PHP линтуется перед записью.',
				'parameters'  => [
					'type'       => 'object',
					'properties' => [
						'path'    => [ 'type' => 'string', 'description' => 'Путь относительно корня WP.' ],
						'content' => [ 'type' => 'string', 'description' => 'Полное содержимое файла.' ],
					],
					'required' => [ 'path', 'content' ],
				],
			],
			[
				'name'        => 'fs_patch',
				'description' => 'Точечная правка файла блоками SEARCH/REPLACE (fuzzy-матчинг). Файл должен существовать.',
				'parameters'  => [
					'type'       => 'object',
					'properties' => [
						'path' => [ 'type' => 'string', 'description' => 'Путь к файлу.' ],
						'diff' => [ 'type' => 'string', 'description' => 'Блоки SEARCH/REPLACE.' ],
					],
					'required' => [ 'path', 'diff' ],
				],
			],
			[
				'name'        => 'fs_delete',
				'description' => 'Удалить файл. Создаёт бэкап.',
				'parameters'  => [
					'type'       => 'object',
					'properties' => [
						'path' => [ 'type' => 'string', 'description' => 'Путь к файлу.' ],
					],
					'required' => [ 'path' ],
				],
			],
			[
				'name'        => 'php_lint',
				'description' => 'Check PHP syntax without execution: CLI lint when available, otherwise token parsing.',
				'parameters'  => [
					'type'       => 'object',
					'properties' => [
						'code' => [ 'type' => 'string', 'description' => 'PHP-код для проверки.' ],
					],
					'required' => [ 'code' ],
				],
			],
			[
				'name'        => 'wp_context',
				'description' => 'Контекст сайта: версия WP, активная тема, плагины, PHP.',
				'parameters'  => [ 'type' => 'object', 'properties' => [] ],
			],
			[
				'name'        => 'wp_action',
				'description' => 'Bounded WordPress APIs. list_posts finds existing pages/posts; get_post reads persisted fields; create_post defaults to draft; update_post edits fields; post_edit patches content. On block themes get_template/update_template edit existing templates through native DB overrides without theme-file writes; get_global_styles/update_global_styles edit structured design settings. Native theme writes require the state_hash from a fresh read. Prefer block-local styles for a local change. Publish only when requested. No arbitrary code, SQL, routes, or metadata.',
				'parameters'  => VibeWP_ExecTools::wp_action_parameters(),
			],
			[
				'name'        => 'wp_exec',
				'description' => 'Выполнить PHP-код в изолированном подпроцессе с загруженным WP. Фатал не убивает основной процесс. Для HTTP-самопроверки бери URL из vibecodewp_self_url( "/путь" ), а не home_url(): home_url указывает на порт хоста-проброса, который изнутри сервера может быть недоступен.',
				'parameters'  => [
					'type'       => 'object',
					'properties' => [
						'code' => [ 'type' => 'string', 'description' => 'PHP-код (без <?php).' ],
					],
					'required' => [ 'code' ],
				],
			],
			[
				'name'        => 'page_check',
				'description' => 'HTTP-запрос к сайту: статус, редирект, contains-проверка, парсинг форм.',
				'parameters'  => [
					'type'       => 'object',
					'properties' => [
						'path'     => [ 'type' => 'string', 'description' => 'Путь на сайте, например / или /kontakty/.' ],
						'method'   => [ 'type' => 'string', 'description' => 'GET или POST.', 'enum' => [ 'GET', 'POST' ] ],
						'contains' => [ 'type' => 'string', 'description' => 'Строка, которая ОБЯЗАНА быть в raw HTML; если её нет — ok=false. Внешний вид не доказывает.' ],
						'not_contains' => [ 'type' => 'string', 'description' => 'Строка, которой в raw HTML быть НЕ должно (например удалённое правило CSS); если она осталась — ok=false.' ],
						'selector' => [ 'type' => 'string', 'description' => 'CSS selector for target-bound DOM assertions.' ],
						'expected_text' => [ 'type' => 'string', 'description' => 'Text required in EVERY matched element (unless match="any"), excluding script/style text. Select one element when checking its specific wording.' ],
						'match' => [ 'type' => 'string', 'enum' => [ 'all', 'any' ], 'description' => 'Как читать ассерт: "all" (по умолчанию) — каждое совпадение селектора обязано ему отвечать; "any" — достаточно одного подходящего элемента (проверка «на странице есть заголовок X»). Совпадение текста всегда по подстроке.' ],
						'expected_attributes' => [ 'type' => 'object', 'description' => 'Exact attributes on EVERY matched element; true means present, null means absent. Class strings require the complete class list; use the selector for individual class tokens.' ],
						'fields'   => [ 'type' => 'object', 'description' => 'Поля формы для POST.' ],
						'cookies'  => [ 'type' => 'string', 'description' => 'Cookie-строка.' ],
					],
				],
			],
			[
				'name'        => 'page_snapshot',
				'description' => 'Read-only снимок элемента страницы: HTML, классы, слой происхождения, стили.',
				'parameters'  => [
					'type'       => 'object',
					'properties' => [
						'path'     => [ 'type' => 'string', 'description' => 'Путь страницы.' ],
						'selector' => [ 'type' => 'string', 'description' => 'Простой CSS-селектор (#id, .class, tag[attr]).' ],
					],
					'required' => [ 'path', 'selector' ],
				],
			],
			[
				'name'        => 'health_check',
				'description' => 'Проверка здоровья сайта: главная + дополнительный path. Используется finish-gate.',
				'parameters'  => [
					'type'       => 'object',
					'properties' => [
						'path' => [ 'type' => 'string', 'description' => 'Дополнительный путь для проверки.' ],
					],
				],
			],
			[
				'name'        => 'look',
				'description' => 'Сделать скриншот страницы сайта в браузере пользователя и посмотреть на реальный рендер. Возвращает список визуальных дефектов (картинкой в контекст или текстовым ревью). Вызывай после любых правок оформления и перед завершением визуальных задач — не говори «готово», пока ревью не чистое. Без selector в кадр попадает только верх страницы (до 2400 px): для длинных страниц всегда указывай selector нужной области, иначе цель просто не будет видна.',
				'parameters'  => [
					'type'       => 'object',
					'properties' => [
						'url'   => [ 'type' => 'string', 'description' => 'URL страницы для скриншота. По умолчанию — главная страница сайта.' ],
						'width' => [ 'type' => 'integer', 'description' => 'Ширина вьюпорта в px (320–2880), по умолчанию 1440.' ],
						'selector' => [ 'type' => 'string', 'description' => 'CSS-селектор области, которую нужно увидеть (figure.wp-block-table, header, .wp-block-group.alignfull, #sravnenie). Снимается только этот элемент, крупно и читаемо; элемент ниже первого экрана без селектора в кадр не попадёт никогда.' ],
						'criteria' => [ 'type' => 'string', 'description' => 'Additional visual success criteria. The server also supplies the original user goal and active task; these criteria cannot replace them.' ],
					],
				],
			],
			[
				'name'        => 'post_edit',
				'description' => 'Точечная правка post_content записи блоками SEARCH/REPLACE (fuzzy-матчинг). Запись в БД.',
				'parameters'  => [
					'type'       => 'object',
					'properties' => [
						'post_id' => [ 'type' => 'integer', 'description' => 'ID записи.' ],
						'diff'    => [ 'type' => 'string', 'description' => 'Блоки SEARCH/REPLACE для post_content.' ],
					],
					'required' => [ 'post_id', 'diff' ],
				],
			],
		];
	}

	/* ---------- МЕТА-ИНСТРУМЕНТЫ ---------- */

	/**
	 * Запрос скриншота инструментом «look»: сам захват выполняет браузер
	 * пользователя (admin.js → vibecodewp_capture), сервер лишь отдаёт маркер
	 * capture_request и следит за лимитом look_cap.
	 */
	private function look_request( array $args, int $chat_id ): array {
		$cap = VibeWP_Config::look_cap();
		if ( $cap > 0 ) {
			$store = VibeWP_Store::instance();
			$rows = $store->get_messages( $chat_id );
			$brief = VibeWP_Store::request_context( $rows, $store->get_plan( $chat_id ) );
			$count = 0;
			foreach ( $rows as $row ) {
				if ( (int) $row['id'] < $brief['request_root_id'] || 'tool' !== $row['role'] || 'look' !== ( $row['meta']['tool'] ?? '' ) ) continue;
				// В бюджет идут только реально доставленные кадры. Отказ захвата,
				// ненайденный селектор и повторный look_limit бюджет не тратят:
				// иначе агент остаётся слепым уже после первой технической ошибки.
				$body = json_decode( (string) $row['content'], true );
				$res  = is_array( $body['result'] ?? null ) ? $body['result'] : [];
				if ( ! empty( $res['image_delivered'] ) || in_array( (string) ( $res['code'] ?? '' ), [ 'capture_ok', 'look_review' ], true ) ) $count++;
			}
			if ( $count >= $cap ) {
				return [
					'ok'          => false,
					'code'        => 'look_limit',
					'error'       => VibeWP_I18n::t( 'svc.lookLimit', [ (string) $cap ] ),
					'next_action' => 'Лимит визуальных проверок исчерпан. Опирайся на page_snapshot/page_check и завершай задачу.',
					'budget_exhausted' => true,
				];
			}
		}

		$width = (int) ( $args['width'] ?? 1440 );
		if ( $width < 320 || $width > 2880 ) {
			$width = 1440;
		}
		$url = trim( (string) ( $args['url'] ?? '' ) );
		if ( '' === $url ) {
			$url = home_url( '/' );
		} elseif ( ! preg_match( '~^https?://~i', $url ) ) {
			$url = home_url( '/' . ltrim( $url, '/' ) );
		}
		$selector = mb_substr( trim( (string) ( $args['selector'] ?? '' ) ), 0, 200 );

		if ( VibeWP_HttpTools::target_identity( $url ) === '' ) return [ 'ok' => false, 'code' => 'capture_target_invalid', 'error' => 'Only a same-site capture can verify this task.' ];
		return [
			'ok'      => true,
			'code'    => 'capture_request',
			'url'     => $url,
			'width'   => $width,
			'selector' => $selector,
			'message' => 'Захват скриншота выполняется в браузере пользователя (1–2 с). Если скриншот так и не пришёл — сообщи об этом и продолжай без глаз.',
		];
	}

	/**
	 * Компактная репо-карта активной темы для первичного выбора файла и — через
	 * scope/focus — расширенная карта всего сайта (п.25).
	 *
	 * Вызов без параметров обязан возвращать ровно прежнюю структуру
	 * (ok/theme/files/front_page): этот блок подставляется в системный промпт
	 * UI-задач и обкатан живыми прогонами.
	 */
	public function site_map( array $args = [] ): array {
		$scope = strtolower( trim( (string) ( $args['scope'] ?? 'theme' ) ) );
		$focus = trim( (string) ( $args['focus'] ?? '' ) );

		if ( 'theme' === $scope && '' === $focus ) {
			if ( null !== $this->site_map_cache ) {
				return $this->site_map_cache;
			}
			$this->site_map_cache = [ 'ok' => true ] + $this->repo_map()->theme_map();
			return $this->site_map_cache;
		}

		return $this->repo_map()->view( $args );
	}

	/** Расширенная карта (п.25): свой instance-кэш и трансиент по fingerprint. */
	private function repo_map(): VibeWP_RepoMap {
		if ( null === $this->repo_map ) {
			$this->repo_map = new VibeWP_RepoMap();
		}
		return $this->repo_map;
	}

	/** Локатор слоя рендеринга (Фаза C): read-only, своего кэша не требует. */
	private function render_locator(): VibeWP_RenderLocator {
		if ( null === $this->render_locator ) {
			$this->render_locator = new VibeWP_RenderLocator();
		}
		return $this->render_locator;
	}

	/**
	 * Сжатый текстовый дайджест расширенной карты для системного промпта (п.25).
	 * Наружу (в schema инструментов) не отдаётся: вызывается только Agent'ом и
	 * только при repomap_in_prompt = true.
	 */
	public function repo_map_digest( string $query = '' ): string {
		if ( ! VibeWP_Config::repomap_enabled() ) {
			return '';
		}
		return $this->repo_map()->digest_for( $query, VibeWP_Config::repomap_caps()['prompt_budget'] );
	}

	/** Сброс кэшей карты после мутации (в процессе и в трансиенте). */
	private function forget_maps(): void {
		$this->site_map_cache  = null;
		$this->theme_dna_cache = null;
		$this->repo_map        = null;
		VibeWP_RepoMap::purge();
	}

	/**
	 * Снимок дизайн-системы: theme.json, CSS-переменные, block styles, style handles.
	 */
	public function theme_dna(): array {
		if ( null !== $this->theme_dna_cache ) {
			return $this->theme_dna_cache;
		}
		$theme = wp_get_theme();
		$slug  = $theme->get_stylesheet();

		// theme.json и style.css — СТРОГО ЛОКАЛЬНЫЕ файлы активной темы, путь к ним
		// берётся у ядра (тема не обязана жить в wp-content/themes); никакого
		// удалённого доступа тут нет и быть не может — правило о remote-чтении
		// к этим строкам неприменимо.
		$theme_dir = $theme->get_stylesheet_directory();
		$tj_data   = [];
		$tj_path   = $theme_dir . '/theme.json';
		if ( is_file( $tj_path ) ) {
			$tj_data = json_decode( (string) file_get_contents( $tj_path ), true ) ?: [];
		}

		// Цвета и типографика из theme.json.
		$colors = [];
		foreach ( ( $tj_data['settings']['color']['palette'] ?? [] ) as $c ) {
			$colors[] = [ 'slug' => $c['slug'] ?? '', 'name' => $c['name'] ?? '', 'color' => $c['color'] ?? '' ];
		}
		$typography = [
			'font_families' => array_map(
				fn( $f ) => [ 'slug' => $f['slug'] ?? '', 'name' => $f['name'] ?? '', 'family' => $f['fontFamily'] ?? '' ],
				$tj_data['settings']['typography']['fontFamilies'] ?? []
			),
			'font_sizes' => array_map(
				fn( $s ) => [ 'slug' => $s['slug'] ?? '', 'name' => $s['name'] ?? '', 'size' => $s['size'] ?? '' ],
				$tj_data['settings']['typography']['fontSizes'] ?? []
			),
		];

		// CSS-переменные из локального style.css той же темы.
		$css_vars = [];
		$css_file = $theme_dir . '/style.css';
		if ( is_file( $css_file ) ) {
			$css = (string) file_get_contents( $css_file );
			if ( preg_match_all( '/--([a-zA-Z0-9_-]+)\s*:\s*([^;}{]+)/', $css, $m ) ) {
				foreach ( $m[1] as $i => $name ) {
					$css_vars[ trim( $name ) ] = trim( $m[2][ $i ] );
				}
			}
		}

		// Block styles из theme.json.
		$block_styles = [];
		foreach ( ( $tj_data['styles']['blocks'] ?? [] ) as $block_name => $bd ) {
			if ( ! empty( $bd ) ) {
				$block_styles[] = $block_name;
			}
		}

		// Style handles.
		$handles = [];
		foreach ( wp_styles()->registered as $handle => $dep ) {
			$src = $dep->src ?? '';
			if ( str_contains( $src, $slug ) || str_contains( $src, 'wp-includes' ) ) {
				$handles[] = [ 'handle' => $handle, 'src' => $src ];
			}
		}

		$this->theme_dna_cache = [
			'ok'           => true,
			'theme'        => [
				'slug'       => $slug,
				'name'       => $theme->get( 'Name' ),
				'theme_json' => ! empty( $tj_data ),
			],
			'colors'       => $colors,
			'typography'   => $typography,
			'css_variables' => $css_vars,
			'block_styles' => $block_styles,
			'style_handles' => array_slice( $handles, 0, 30 ),
		];
		return $this->theme_dna_cache;
	}
}
