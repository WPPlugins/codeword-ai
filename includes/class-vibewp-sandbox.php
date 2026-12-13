<?php
/**
 * VibeWP_Sandbox — изолированная песочница (sandboxTZ.md).
 *
 * Зачем: на legacy-сайтах, которые приносят деньги, никто не решится ставить
 * эксперименты вживую. Песочница даёт агенту место, где можно создавать и тестить,
 * не трогая бой: SQLite-клон скоупа таблиц БД + своя копия темы/mu-plugins +
 * изолированный exec. Готовое применяется на сайт через существующий механизм
 * бэкапов (VibeWP_Store::add_backup), поэтому «авто-откат» получается бесплатным.
 *
 * ВАЖНО (п.85 TZ): этот класс НЕ должен нагружать обычные запросы. Поэтому:
 *   - класс грузится автолоадером только когда к нему реально обращаются;
 *   - is_active() — одно чтение опции (autoload = false), без ФС-обходов;
 *   - никаких хуков на каждый запрос: WP-Cron чистки ставится только при provision().
 *
 * Режимы (can_use_sandbox()):
 *   - full    — есть pdo_sqlite + drop-in SQLite для WP: полный клон, exec/preview;
 *   - virtual — pdo_sqlite/drop-in нет: «виртуальный предпросмотр» на хуках (следующая фаза);
 *   - off     — песочница выключена или нет shell-exec: работаем как раньше.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-vibewp-sandbox-runtime.php';

class VibeWP_Sandbox {
	use VibeWP_Sandbox_Runtime;

	/** Опция с записью активной песочницы (autoload = false — не грузится каждый запрос). */
	const ACTIVE_OPTION = 'vibecodewp_sandbox_active';

	/** Хук WP-Cron автоочистки протухших песочниц. */
	const GC_CRON = 'vibecodewp_sandbox_gc';

	/** Префикс каталога песочницы внутри uploads. */
	const DIR_PREFIX = 'vibewp-sandbox-';

	/** Префикс транзиента одноразового токена предпросмотра (кэш статического HTML). */
	const PREVIEW_TOKEN_PREFIX = 'vibecodewp_sbpv_';

	/**
	 * Скоуп клонируемых таблиц (TZ п.1): только ядро контента, БЕЗ WooCommerce,
	 * аналитики, кэша и логов. Ключ — логическое имя (без префикса), значение —
	 * ограничение строк (null = вся таблица). users/usermeta — только админ (ID 1).
	 */
	const SCOPED_TABLES = [
		'options'           => null,
		'posts'             => null,
		'postmeta'          => null,
		'users'             => 1,   // только ID = 1
		'usermeta'          => 1,   // только user_id = 1
		'terms'             => null,
		// term_taxonomy обязателен: без него таксономии (в т.ч. wp_theme для
		// блок-тем) не резолвятся — падает locate_block_template() и WP_Tax_Query.
		'term_taxonomy'     => null,
		'term_relationships' => null,
	];

	/** Размер чанка при экспорте больших таблиц. */
	const EXPORT_CHUNK = 1000;

	/** Кэш can_use_sandbox() в рамках запроса. */
	private static ?array $can_cache = null;

	/* ======================================================================
	 * ДЕТЕКТ: можно ли вообще и в каком режиме
	 * ==================================================================== */

	/** Есть ли pdo_sqlite (расширение + драйвер PDO). */
	public static function has_pdo_sqlite(): bool {
		if ( ! extension_loaded( 'pdo' ) || ! class_exists( 'PDO' ) ) {
			return false;
		}
		if ( ! extension_loaded( 'pdo_sqlite' ) ) {
			return false;
		}
		$drivers = \PDO::getAvailableDrivers(); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__PDO -- Capability detection only; no database access.
		return in_array( 'sqlite', $drivers, true );
	}

	/**
	 * Доступен ли drop-in, поднимающий WP поверх SQLite. Без него full-режим
	 * (exec/preview на клоне БД) невозможен — честный сигнал, а не фейк.
	 * Файл кладётся в плагин отдельно (wp-sqlite-integration); здесь только проверка.
	 */
	public static function sqlite_dropin_available(): bool {
		$dir = self::dropin_dir();
		// Официальный drop-in — файл db.copy (копируется в db.php) + загрузчик load.php.
		return is_readable( $dir . '/db.copy' ) && is_readable( $dir . '/load.php' );
	}

	/** Каталог вендоренного официального плагина SQLite Database Integration. */
	public static function dropin_dir(): string {
		return VIBECODEWP_PLUGIN_DIR . 'includes/sqlite-integration';
	}

	/** Путь к bundled drop-in (db.copy) — копируется в content/db.php песочницы. */
	public static function dropin_source(): string {
		return self::dropin_dir() . '/db.copy';
	}

	/**
	 * Готовый сниппет для серверного конфига Nginx (TZ, шаг 1). На уровне приложения
	 * мы сделали всё: 32-символьный хеш (160 бит энтропии) + chmod 700 + немой
	 * index.php + deny-all .htaccess. Но .htaccess на Nginx НЕ работает, поэтому
	 * файл sandbox.sqlite на Nginx-хостинге теоретически может отдаваться на скачивание.
	 * Финальный барьер — правило в server-блоке, которое добавляет админ хостинга.
	 */
	public static function nginx_snippet(): string {
		$uploads_url = function_exists( 'wp_get_upload_url' ) ? wp_get_upload_url() : ( wp_upload_dir()['baseurl'] ?? '' );
		$rel = 'wp-content/uploads/' . self::DIR_PREFIX;
		if ( '' !== $uploads_url ) {
			$p = wp_parse_url( $uploads_url );
			$path = rtrim( (string) ( $p['path'] ?? '' ), '/' );
			if ( '' !== $path ) {
				$rel = ltrim( $path, '/' ) . '/' . self::DIR_PREFIX;
			}
		}
		return "# VibeCodeWP sandbox protection (Nginx)\n"
			. "# .htaccess на Nginx не работает. Добавьте этот блок в server { } вашего сайта,\n"
			. "# чтобы исключить отдачу файлов песочницы (в т.ч. sandbox.sqlite) наружу.\n"
			. "location ~* /" . preg_quote( $rel, '#' ) . " {\n"
			. "    deny all;\n"
			. "    return 403;\n"
			. "}\n";
	}

	/**
	 * Итоговая проверка доступности и режима. Структурированный ответ, чтобы UI
	 * и агент понимали причину отказа и что делать дальше.
	 *
	 * @return array{ok:bool,mode:string,reason:string,checks:array<string,bool>}
	 */
	public static function can_use_sandbox(): array {
		if ( null !== self::$can_cache ) {
			return self::$can_cache;
		}

		$checks = [
			'enabled'    => VibeWP_Config::sandbox_enabled(),
			'exec'       => self::exec_available(),
			'php_cli'    => null !== VibeWP_Subprocess::find_binary(),
			'edition'    => VibeWP_Edition::is_pro(),
			'pdo_sqlite' => self::has_pdo_sqlite(),
			'dropin'     => self::sqlite_dropin_available(),
			'writable'   => self::sandbox_root_writable(),
		];

		$res = self::evaluate_checks( $checks );
		// Lite: полная изоляция (Pro/exec/SQLite) недоступна, но контент-инструменты
		// есть — вместо клона сайта предлагаем лёгкий preview-режим (скрытая тест-страница).
		// Pro-путь (full/virtual/off) остаётся без изменений.
		if ( 'off' === $res['mode'] && self::preview_available() ) {
			$res['mode']   = 'preview';
			$res['reason'] = VibeWP_I18n::t( 'sandbox.reasonPreview' );
		}
		self::$can_cache = $res;
		return self::$can_cache;
	}

	/** Shared full-only capability contract for provisioning and System Health. */
	public static function evaluate_checks( array $checks ): array {
		$mode   = 'off';
		$reason = '';

		if ( empty( $checks['enabled'] ) ) {
			$reason = VibeWP_I18n::t( 'sandbox.reasonOff' );
		} elseif ( empty( $checks['writable'] ) ) {
			$reason = VibeWP_I18n::t( 'sandbox.reasonNoUploads' );
		} elseif ( empty( $checks['edition'] ) || empty( $checks['exec'] ) || empty( $checks['php_cli'] ) ) {
			$reason = VibeWP_I18n::t( 'sandbox.requiresProcess' );
		} elseif ( ! empty( $checks['pdo_sqlite'] ) && ! empty( $checks['dropin'] ) ) {
			$mode   = 'full';
			$reason = VibeWP_I18n::t( 'sandbox.reasonFull' );
		} else {
			$reason = VibeWP_I18n::t( 'sandbox.requiresSqlite' );
		}

		return [
			'ok'     => 'full' === $mode,
			'mode'   => $mode,
			'reason' => $reason,
			'checks' => $checks,
		];
	}

	/** Корень песочниц (uploads) существует и доступен на запись. */
	private static function sandbox_root_writable(): bool {
		$uploads = function_exists( 'wp_get_upload_dir' ) ? wp_get_upload_dir() : wp_upload_dir();
		$base    = $uploads['basedir'] ?? '';
		return '' !== $base && is_dir( $base ) && wp_is_writable( $base );
	}

	/**
	 * Доступен ли shell-exec на этом хостинге. Нюанс: function_exists() возвращает
	 * true и для функции из disable_functions — запрет живёт в ini, а не в таблице
	 * функций, поэтому дополнительно проверяем ini_get('disable_functions').
	 */
	private static function exec_available(): bool {
		return VibeWP_Subprocess::available();
	}

	/* ======================================================================
	 * ЖИЗНЕННЫЙ ЦИКЛ: активна ли, где лежит
	 * ==================================================================== */

	/**
	 * Дёшево: активна ли песочница сейчас. Одно чтение опции (autoload = false),
	 * вызывается из wp_exec/fs_* — не должно стоить ничего на обычном запросе.
	 */
	public static function is_active(): bool {
		if ( VibeWP_Edition::is_lite() ) return false;
		$rec = get_option( self::ACTIVE_OPTION, null );
		return is_array( $rec ) && ! empty( $rec['path'] ) && is_dir( (string) $rec['path'] );
	}

	/** Запись активной песочницы или null. */
	public static function active(): ?array {
		if ( ! self::is_active() ) {
			return null;
		}
		$rec = get_option( self::ACTIVE_OPTION, null );
		return is_array( $rec ) ? $rec : null;
	}

	/** Абсолютный путь активной песочницы или null. */
	public static function path(): ?string {
		$rec = self::active();
		return $rec['path'] ?? null;
	}

	/* ======================================================================
	 * PER-CHAT РЕЖИМ: песочница общая, а флаг «работать в песочнице» — у чата
	 *
	 * Песочница одна на сайт (provision создаёт единственный экземпляр, он живёт
	 * и хранит состояние между чатами). Каждый чат тумблером выбирает, куда идут
	 * действия его агента: в общую песочницу или в бой. Поэтому маршрутизация
	 * инструментов смотрит НЕ на глобальный is_active(), а на enabled_for_chat().
	 * ==================================================================== */

	/** Флаг чата «хочет песочницу» (без проверки, что она реально активна). */
	public static function chat_wants_sandbox( int $chat_id ): bool {
		if ( $chat_id <= 0 ) {
			return false;
		}
		return VibeWP_Store::instance()->get_chat_sandbox_enabled( $chat_id );
	}

	/**
	 * Песочница активна И чат переключён в неё → действия агента этого чата
	 * обязаны идти в песочницу. Только full-режим даёт реальную изоляцию.
	 */
	public static function enabled_for_chat( int $chat_id ): bool {
		if ( VibeWP_Edition::is_lite() || ! self::chat_wants_sandbox( $chat_id ) ) {
			return false;
		}
		$rec = self::active();
		return null !== $rec && 'full' === ( $rec['mode'] ?? '' );
	}

	/**
	 * Чат просит песочницу, но она не активна (снесена GC/не создана). Писать в бой
	 * в этом случае НЕЛЬЗЯ — агент думает, что изолирован. Возвращаем структурированную
	 * ошибку, чтобы инструменты отказали, а не молча правили боевой сайт.
	 *
	 * Lite preview-режим — НЕ «исчезнувшая песочница»: это рабочий режим (скрытая
	 * тест-страница), поэтому записи в нём разрешены и отказ не срабатывает.
	 */
	public static function sandbox_requested_but_gone( int $chat_id ): bool {
		return self::chat_wants_sandbox( $chat_id )
			&& ! self::enabled_for_chat( $chat_id )
			&& ! self::preview_mode_for_chat( $chat_id );
	}

	/* ======================================================================
	 * PREVIEW-РЕЖИМ (Lite): лёгкая «песочница» на скрытой тест-странице.
	 * Полной изоляции (Pro/exec/SQLite) в Lite нет, поэтому вместо клона сайта
	 * агент правит одну невидимую страницу-предпросмотр, а перенос на бой
	 * делает разговорно по команде пользователя. Pro этот режим не включает.
	 * ==================================================================== */

	/**
	 * Доступен ли preview-режим: только НЕ-Pro (Lite) и при включённой общей
	 * настройке песочницы. В Pro всегда false — там full/virtual/off без изменений.
	 */
	public static function preview_available(): bool {
		return ! VibeWP_Edition::is_pro() && VibeWP_Config::sandbox_enabled();
	}

	/** Чат в Lite-режиме предпросмотра: хочет песочницу, full недоступен, но есть preview. */
	public static function preview_mode_for_chat( int $chat_id ): bool {
		return self::chat_wants_sandbox( $chat_id )
			&& ! self::enabled_for_chat( $chat_id )
			&& self::preview_available();
	}

	/**
	 * Валидный ID preview-страницы чата (0 = нет). Страница могла быть удалена или
	 * отправлена в корзину — валидной считаем только живую publish с маркером.
	 */
	public static function preview_page_id( int $chat_id ): int {
		if ( $chat_id <= 0 ) {
			return 0;
		}
		$id = VibeWP_Store::instance()->get_chat_preview_page_id( $chat_id );
		if ( $id <= 0 ) {
			return 0;
		}
		$post = get_post( $id );
		if ( ! $post || 'publish' !== $post->post_status || ! get_post_meta( $id, '_vibewp_preview', true ) ) {
			return 0;
		}
		return $id;
	}

	/**
	 * Создать (или вернуть существующую) скрытую preview-страницу чата.
	 * Страница публикуется (чтобы рендерилась и агент мог проверить её «глазами»),
	 * но невидима: случайный slug + маркер _vibewp_preview, по которому хуки в
	 * bootstrap добавляют noindex и исключают её из поиска/sitemap/меню.
	 *
	 * @return array{ok:bool,id:int,url:string}
	 */
	public static function ensure_preview_page( int $chat_id ): array {
		if ( $chat_id <= 0 ) {
			return [ 'ok' => false, 'id' => 0, 'url' => '' ];
		}
		$id = self::preview_page_id( $chat_id );
		if ( $id > 0 ) {
			return [ 'ok' => true, 'id' => $id, 'url' => (string) get_permalink( $id ) ];
		}
		$slug = 'vibewp-preview-' . strtolower( wp_generate_password( 10, false, false ) );
		$new  = wp_insert_post(
			[
				'post_title'   => VibeWP_I18n::t( 'preview.pageTitle' ),
				'post_name'    => $slug,
				'post_status'  => 'publish',
				'post_type'    => 'page',
				'post_content' => '',
				'meta_input'   => [
					'_vibewp_preview'      => 1,
					'_vibewp_preview_chat' => $chat_id,
				],
			],
			true
		);
		if ( is_wp_error( $new ) || ! $new ) {
			return [ 'ok' => false, 'id' => 0, 'url' => '' ];
		}
		$id = (int) $new;
		VibeWP_Store::instance()->set_chat_preview_page_id( $chat_id, $id );
		return [ 'ok' => true, 'id' => $id, 'url' => (string) get_permalink( $id ) ];
	}

	/** Удалить (в корзину) preview-страницу чата и очистить мету. */
	public static function discard_preview_page( int $chat_id ): array {
		$id = VibeWP_Store::instance()->get_chat_preview_page_id( $chat_id );
		VibeWP_Store::instance()->set_chat_preview_page_id( $chat_id, 0 );
		if ( $id > 0 && get_post( $id ) && get_post_meta( $id, '_vibewp_preview', true ) ) {
			wp_trash_post( $id );
			return [ 'ok' => true, 'trashed' => $id ];
		}
		return [ 'ok' => true, 'trashed' => 0 ];
	}

	/**
	 * Песочница и редакция: per-chat флаг и preview-страница НЕ переносятся между
	 * Lite и Pro — семантики кардинально разные (Lite: предпросмотр на скрытой
	 * странице; Pro: полная SQLite-изоляция). В Pro остаток флага из Lite ещё и
	 * блокировал бы записи агента через sandbox_requested_but_gone(). Поэтому при
	 * смене редакции per-chat состояние сбрасывается, а при первом штампе после
	 * обновления кода чужие остатки вычищаются эвристикой по типу артефакта.
	 */
	public static function reconcile_edition(): void {
		$cur  = VibeWP_Edition::slug();
		$prev = get_option( 'vibecodewp_active_edition', false );
		if ( $prev === $cur ) {
			return;
		}
		if ( false === $prev || '' === $prev ) {
			// Штамп ещё не писали (обновление кода или свежая установка): явной смены
			// не было, чужие остатки определяем по артефактам редакции.
			self::heal_foreign_sandbox_state( $cur );
		} else {
			// Явная смена редакции (в любую сторону): сброс целиком.
			self::reset_chat_sandbox_state();
		}
		update_option( 'vibecodewp_active_edition', $cur );
	}

	/** Полный сброс per-chat флагов песочницы и preview-страниц (смена редакции). */
	private static function reset_chat_sandbox_state(): void {
		$store = VibeWP_Store::instance();
		foreach ( self::all_chat_ids() as $id ) {
			self::discard_preview_page( $id );
			$store->set_chat_sandbox_enabled( $id, false );
		}
	}

	/**
	 * Вычистка остатков ДРУГОЙ редакции без штампа: в Pro — preview-страницы и их
	 * флаги (артефакт Lite), в Lite — флаги без preview-страницы (артефак Pro:
	 * включённый в Lite тумблер всегда штамповал бы страницу).
	 */
	private static function heal_foreign_sandbox_state( string $cur ): void {
		$store = VibeWP_Store::instance();
		foreach ( self::all_chat_ids() as $id ) {
			$pid  = $store->get_chat_preview_page_id( $id );
			$flag = $store->get_chat_sandbox_enabled( $id );
			if ( 'pro' === $cur && $pid > 0 ) {
				self::discard_preview_page( $id );
				$store->set_chat_sandbox_enabled( $id, false );
			} elseif ( 'lite' === $cur && $flag && 0 === $pid ) {
				$store->set_chat_sandbox_enabled( $id, false );
			}
		}
	}

	/** ID всех чатов (active + archived): флаги песочницы живут в обоих. */
	private static function all_chat_ids(): array {
		$store = VibeWP_Store::instance();
		$ids   = [];
		foreach ( [ 'active', 'archived' ] as $status ) {
			foreach ( $store->list_chats( $status ) as $row ) {
				$ids[] = (int) $row['id'];
			}
		}
		return $ids;
	}

	/** Сводка preview-режима для UI (sandbox_status). */
	public static function preview_info( int $chat_id ): array {
		$id = self::preview_page_id( $chat_id );
		return [
			'mode'     => 'preview',
			'page_id'  => $id,
			'url'      => $id > 0 ? (string) get_permalink( $id ) : '',
			'has_page' => $id > 0,
		];
	}

	/** Content-директория активной песочницы (изолированный WP_CONTENT_DIR). */
	public static function content_dir(): string {
		$rec = self::active();
		$content = (string) ( $rec['content'] ?? '' );
		if ( '' === $content && ! empty( $rec['path'] ) ) {
			$content = rtrim( (string) $rec['path'], '/' ) . '/content';
		}
		return $content;
	}

	/**
	 * Смапить абсолютный путь в боевом wp-content на соответствующий путь в
	 * изолированном content песочницы. Вне wp-content → null (не мапится).
	 *
	 * @param string $live_abs Путь, уже разрешённый resolve_path() внутри WP_CONTENT_DIR.
	 */
	public static function map_to_sandbox( string $live_abs ): ?string {
		$content = self::content_dir();
		if ( '' === $content ) {
			return null;
		}
		$live_content = rtrim( str_replace( '\\', '/', function_exists( 'vibewp_content_dir' ) ? vibewp_content_dir() : WP_CONTENT_DIR ), '/' );
		$norm         = str_replace( '\\', '/', $live_abs );
		if ( $norm !== $live_content && 0 !== strpos( $norm, $live_content . '/' ) ) {
			return null;
		}
		$rel = substr( $norm, strlen( $live_content ) ); // напр. /themes/twentytwentyfive/x.php
		return self::contained_path( $content, ltrim( $rel, '/' ) );
	}

	/** Bind backup identity to the sandbox that actually received the mutation. */
	public static function backup_key( string $logical ): string {
		$rec = self::active();
		return 'sandbox:' . (string) ( $rec['id'] ?? 'inactive' ) . ':' . $logical;
	}

	/** Resolve a local path without following links or accepting traversal segments. */
	private static function contained_path( string $base, string $rel ): ?string {
		$root = realpath( $base );
		if ( false === $root || is_link( $base ) || str_contains( $rel, '\\' ) || str_contains( $rel, "\0" ) ) {
			return null;
		}
		if ( '' === $rel ) {
			return $root;
		}
		$path = $root;
		foreach ( explode( '/', $rel ) as $part ) {
			if ( '' === $part || '.' === $part || '..' === $part ) {
				return null;
			}
			$path .= '/' . $part;
			if ( is_link( $path ) ) {
				return null;
			}
		}
		return $path;
	}


}
