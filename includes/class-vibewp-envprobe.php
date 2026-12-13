<?php
/**
 * VibeWP_EnvProbe — Capability Probe: диагностика окружения сервера.
 *
 * Одна и та же сборка работает на любом хостинге, но часть фич зависит от окружения.
 * Проб честно определяет, что доступно, а что заблокировано, и возвращает:
 *   - capabilities  — сырые флаги возможностей, включая 4 ключевые проверки:
 *       php_functions (disable_functions: exec, shell_exec, proc_open, popen,
 *       passthru, system), extensions (pdo, pdo_sqlite), filesystem (живой тест
 *       записи/удаления временного файла в wp-content через WP_Filesystem) и
 *       network (исходящий wp_remote_get до Gateway /ping);
 *   - health        — те же 4 проверки в виде строк ok/warn/bad для блока
 *       «Состояние системы» (System Health);
 *   - tier          — итоговый уровень совместимости: full | limited | read_only;
 *   - tools         — карта доступности каждого инструмента + fallback;
 *   - report        — человекочитаемые строки «что работает / что нет / что делать»;
 *   - recommendations — как добиться 100% (если вышло не 100%).
 *
 * Логика адаптации (graceful degradation): exec недоступен → песочница честно
 * переключается на Virtual Preview (жёлтый статус), WP_Filesystem не пишет →
 * красный статус с инструкцией, исходящие запросы заблокированы → красный
 * «Нет связи с Gateway». Текст WAF-подсказки — waf_notice(), детектор кодов —
 * is_waf_status(); перехват на фронте — assets/js/admin.js (api/apiRaw).
 *
 * Результат кэшируется в опции self::OPT (с версией структуры PROBE_VERSION —
 * при смене формата старый кэш пересобирается) и обновляется кнопкой «Перепроверить».
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_EnvProbe {

	const OPT = 'vibecodewp_env_profile';

	/** Версия структуры профиля: при росте кэш в опции пересобирается. */
	const PROBE_VERSION = 3;

	/** Уровень совместимости. */
	const TIER_FULL      = 'full';
	const TIER_LIMITED   = 'limited';
	const TIER_READ_ONLY = 'read_only';

	/** Shell-функции, которые хостинги чаще всего кладут в disable_functions. */
	const SHELL_FUNCTIONS = [ 'exec', 'shell_exec', 'proc_open', 'popen', 'passthru', 'system' ];

	/**
	 * Свежий проб окружения (без кэша).
	 *
	 * @param bool $test_network Делать ли исходящий HTTP-запрос (медленно) — по умолчанию нет.
	 */
	public static function run( bool $test_network = false ): array {
		$caps = self::capabilities( $test_network );
		$tier = self::compute_tier( $caps );
		return [
			'version'         => defined( 'VIBECODEWP_VERSION' ) ? VIBECODEWP_VERSION : '',
			'edition'         => class_exists( 'VibeWP_Edition' ) ? VibeWP_Edition::slug() : 'pro',
			'probe_version'   => self::PROBE_VERSION,
			// Язык снимка: строки health/report генерируются переводом t(), при смене
			// языка кэш пересобирается — иначе UI показал бы смешанные языки.
			'lang'            => class_exists( 'VibeWP_I18n' ) ? VibeWP_I18n::lang() : 'en',
			'checked_at'      => time(),
			'capabilities'    => $caps,
			'tier'            => $tier,
			'tools'           => self::tool_availability( $caps ),
			'sandbox_mode'    => self::sandbox_mode( $caps ),
			'health'          => self::health_rows( $caps ),
			'report'          => self::build_report( $caps, $tier ),
			'recommendations' => self::build_recommendations( $caps, $tier ),
		];
	}

	/** Профиль из кэша; если кэша нет, устарел по версии структуры или редакция изменилась — делает проб и сохраняет. */
	public static function profile(): array {
		$cached = get_option( self::OPT, null );
		$current_edition = class_exists( 'VibeWP_Edition' ) ? VibeWP_Edition::slug() : 'pro';
		if ( is_array( $cached ) && ! empty( $cached['capabilities'] ) ) {
			// Кэш валиден, только если редакция не менялась (Lite → Pro или обратно)
			// и структура профиля актуальна (probe_version).
			$cached_edition = (string) ( $cached['edition'] ?? '' );
			$cached_lang    = (string) ( $cached['lang'] ?? '' );
			$current_lang   = class_exists( 'VibeWP_I18n' ) ? VibeWP_I18n::lang() : 'en';
			if ( $cached_edition === $current_edition && $cached_lang === $current_lang && (int) ( $cached['probe_version'] ?? 0 ) >= self::PROBE_VERSION ) {
				return $cached;
			}
		}
		return self::refresh();
	}

	/** Пересчитать и сохранить профиль. */
	public static function refresh( bool $test_network = false ): array {
		$profile = self::run( $test_network );
		update_option( self::OPT, $profile, false );
		return $profile;
	}

	/** Текущий уровень совместимости (из кэша). */
	public static function tier(): string {
		$p = self::profile();
		return (string) ( $p['tier'] ?? self::TIER_LIMITED );
	}

	public static function is_read_only(): bool {
		return self::TIER_READ_ONLY === self::tier();
	}

	/**
	 * Ограничения, которые создаёт именно хостинг, а не редакция: без поправки на
	 * Lite. Возвращает список недостающих признаков ('write', 'shell', 'php_cli');
	 * пустой список — окружение даёт агенту всё, что ему положено.
	 *
	 * Проб не запускается: берётся сохранённый снимок, чтобы экран чата не ждал
	 * файловых проверок. Снимка нет или он по структуре старше текущей версии —
	 * ограничивать нечего: плашка по пустому месту была бы выдумкой.
	 *
	 * @return string[]
	 */
	public static function hosting_limits(): array {
		// В Lite недоступные инструменты запрещены редакцией (нет права писать файлы
		// и исполнять команды), а не настройками сервера: плашка про хостинг соврёт.
		if ( class_exists( 'VibeWP_Edition' ) && VibeWP_Edition::is_lite() ) {
			return [];
		}
		$cached = get_option( self::OPT, null );
		if ( ! is_array( $cached ) ) {
			return [];
		}
		$caps = $cached['capabilities'] ?? null;
		if ( ! is_array( $caps ) || (int) ( $cached['probe_version'] ?? 0 ) < self::PROBE_VERSION ) {
			return [];
		}
		return self::compute_hosting_limits( $caps );
	}

	/* ======================================================================
	 * ВОЗМОЖНОСТИ
	 * ==================================================================== */

	private static function capabilities( bool $test_network ): array {
		$paths = self::write_paths();

		$writable = [];
		foreach ( $paths as $key => $abs ) {
			$writable[ $key ] = [
				'path'     => self::rel( $abs ),
				'exists'   => is_dir( $abs ),
				'writable' => is_dir( $abs ) && wp_is_writable( $abs ),
			];
		}

		$fs_method = function_exists( 'get_filesystem_method' ) ? get_filesystem_method() : 'direct';

		// Сеть: один ping до шлюза — статус идёт в health-строку, детали (в т.ч.
		// сообщение о WAF-блокировке 403/406) — в подсказку «Связи с Gateway».
		$ping = $test_network ? self::gateway_ping() : null;

		$caps = [
			'edition'        => class_exists( 'VibeWP_Edition' ) ? VibeWP_Edition::slug() : 'pro',
			'shell'          => VibeWP_Subprocess::available(),
			'php_cli'        => null !== VibeWP_Subprocess::find_binary(),
			'pdo_sqlite'     => VibeWP_Sandbox::has_pdo_sqlite(),
			'sqlite_dropin'  => VibeWP_Sandbox::sqlite_dropin_available(),
			'mysqli'         => extension_loaded( 'mysqli' ),
			'fs_method'      => $fs_method,
			'fs_direct'      => 'direct' === $fs_method,
			'open_basedir'   => (string) ( @ini_get( 'open_basedir' ) ?: '' ),
			'opcache'        => extension_loaded( 'Zend OPcache' ),
			'max_exec_time'  => (int) @ini_get( 'max_execution_time' ),
			'memory_limit'   => (string) @ini_get( 'memory_limit' ),
			'writable'       => $writable,
			// Может ли агент в принципе менять файлы темы: direct-запись ИЛИ WP_Filesystem.
			'can_write'      => self::compute_can_write( $writable, $fs_method ),
			'outbound_http'  => null !== $ping ? $ping['status'] : 'not_tested',
			'outbound_ping'  => $ping,
		];
		$caps['theme_writable'] = ! empty( $writable['theme']['writable'] );
		// Capability Probe: детальные карты для блока «Состояние системы» (System Health).
		$caps['php_functions'] = self::php_functions_map();
		$caps['extensions']    = self::extensions_map( $caps['pdo_sqlite'] );
		$caps['filesystem']    = self::test_filesystem( $fs_method );
		return $caps;
	}

	/**
	 * Карта shell-функций против disable_functions. Важный нюанс: function_exists()
	 * возвращает true и для заблокированных функций — запрет живёт в ini, а не в
	 * таблице функций. Честный ответ — оба признака: есть ли функция и не в списке ли
	 * она (disable_functions учитывается и при вызове, и при ini_get ниже).
	 *
	 * @return array<string,array{exists:bool,disabled:bool}>
	 */
	private static function php_functions_map(): array {
		$raw      = strtolower( (string) @ini_get( 'disable_functions' ) );
		$disabled = [];
		foreach ( array_map( 'trim', explode( ',', $raw ) ) as $fn ) {
			if ( '' !== $fn ) {
				$disabled[ $fn ] = true;
			}
		}
		$map = [];
		foreach ( self::SHELL_FUNCTIONS as $fn ) {
			$map[ $fn ] = [
				'exists'   => function_exists( $fn ),
				'disabled' => isset( $disabled[ $fn ] ),
			];
		}
		return $map;
	}

	/**
	 * Расширения PHP, от которых зависит песочница и работа с БД.
	 *
	 * @param bool $pdo_sqlite Уже вычисленный флаг драйвера (shared с has_pdo_sqlite()).
	 * @return array<string,bool>
	 */
	private static function extensions_map( bool $pdo_sqlite ): array {
		return [
			'pdo'        => extension_loaded( 'pdo' ) && class_exists( '\PDO' ),
			'pdo_sqlite' => $pdo_sqlite,
			'mysqli'     => extension_loaded( 'mysqli' ),
		];
	}

	/**
	 * Живой тест записи через WP_Filesystem: временный файл в wp-content, запись +
	 * удаление. wp_is_writable() смотрит только на права каталога — он не видит
	 * read-only mount, open_basedir и модули защиты сервера. Тест даёт честный ответ
	 * «пишется ли реально» и различает два рода отказа: нет прав (chown) и
	 * WP_Filesystem требует учётные данные (FTP/SSH).
	 *
	 * @param string $fs_method Метод файловой системы, определённый ядром.
	 * @return array{method:string,wrote:bool,deleted:bool,creds_required:bool,message:string}
	 */
	private static function test_filesystem( string $fs_method ): array {
		$res = [
			'method'         => $fs_method,
			'wrote'          => false,
			'deleted'        => false,
			'creds_required' => false,
			'message'        => '',
		];
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		// Для ftp/ssh без кред WP_Filesystem() возвращает false и может вывести форму
		// запроса кред — гасим вывод и разбираем состояние сами, без HTML в ответе.
		ob_start();
		$initialized = WP_Filesystem();
		ob_end_clean();

		global $wp_filesystem;
		if ( ! $initialized || ! ( $wp_filesystem instanceof WP_Filesystem_Base ) ) {
			$res['creds_required'] = 'direct' !== $fs_method;
			$res['message']        = $res['creds_required']
				? VibeWP_I18n::t( 'probe.fsCredsMsg' )
				: VibeWP_I18n::t( 'probe.fsNotInitMsg' );
			return $res;
		}
		$res['method'] = (string) ( $wp_filesystem->method ?? $fs_method );

		// Проба записи — в собственной подпапке загрузок: это разрешённое временное
		// расположение (гайдлайны .org), а не корень wp-content.
		$uploads   = function_exists( 'wp_upload_dir' ) ? wp_upload_dir() : [ 'basedir' => vibewp_content_dir() . '/uploads' ];
		$probe_dir = trailingslashit( str_replace( '\\', '/', (string) ( $uploads['basedir'] ?? ( vibewp_content_dir() . '/uploads' ) ) ) ) . 'vibewp-probe';
		if ( ! $wp_filesystem->is_dir( $probe_dir ) ) {
			$wp_filesystem->mkdir( $probe_dir, FS_CHMOD_DIR );
		}
		$probe   = $probe_dir . '/vibewp-fsprobe-' . strtolower( wp_generate_password( 8, false, false ) ) . '.tmp';
		$res['wrote'] = (bool) $wp_filesystem->put_contents( $probe, 'vibewp probe', FS_CHMOD_FILE );
		if ( ! $res['wrote'] ) {
			$last           = error_get_last();
			$res['message'] = is_array( $last ) && ! empty( $last['message'] )
				? (string) $last['message']
				: VibeWP_I18n::t( 'probe.fsWriteFailMsg' );
			return $res;
		}
		$res['deleted'] = (bool) $wp_filesystem->delete( $probe, false, 'f' );
		if ( $res['deleted'] ) {
			$wp_filesystem->rmdir( $probe_dir, false ); // подпапка живёт, только пока в ней есть пробы
		}
		return $res;
	}

	/** Ключевые каталоги для проверки прав записи. */
	private static function write_paths(): array {
		// Каталоги выводятся от файла плагина (см. vibewp_content_dir() в главном файле),
		// а не берутся склейкой констант ядра; фоллбэк на константу — для загрузки без bootstrap.
		$content = function_exists( 'vibewp_content_dir' ) ? vibewp_content_dir() : ( defined( 'WP_CONTENT_DIR' ) ? rtrim( WP_CONTENT_DIR, '/' ) : '' );
		$theme   = function_exists( 'get_stylesheet_directory' ) ? get_stylesheet_directory() : $content . '/themes';
		$uploads = function_exists( 'wp_get_upload_dir' ) ? wp_get_upload_dir() : ( function_exists( 'wp_upload_dir' ) ? wp_upload_dir() : [ 'basedir' => $content . '/uploads' ] );
		return [
			'abspath'     => rtrim( function_exists( 'vibewp_wp_root' ) ? vibewp_wp_root() : ABSPATH, '/' ),
			'content'     => $content,
			'theme'       => $theme,
			'mu_plugins'  => function_exists( 'vibewp_mu_plugins_dir' ) ? rtrim( str_replace( '\\', '/', vibewp_mu_plugins_dir() ), '/' ) : $content . '/mu-plugins',
			'uploads'     => (string) ( $uploads['basedir'] ?? $content . '/uploads' ),
			'plugin_dir'  => defined( 'VIBECODEWP_PLUGIN_DIR' ) ? rtrim( VIBECODEWP_PLUGIN_DIR, '/' ) : $content . '/plugins',
		];
	}

	private static function compute_can_write( array $writable, string $fs_method ): bool {
		if ( ! empty( $writable['theme']['writable'] ) || ! empty( $writable['content']['writable'] ) ) {
			return true;
		}
		// Direct-запись не удалась, но WP_Filesystem может уметь FTP/SSH — считаем, что
		// запись достижима через учётные данные (фактический успех проверит fs_write).
		return 'direct' !== $fs_method;
	}

	private static function has_pdo_sqlite(): bool {
		if ( ! class_exists( '\PDO' ) || ! in_array( 'sqlite', \PDO::getAvailableDrivers(), true ) ) { // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__PDO -- Capability detection only; no database access.
			return false;
		}
		return true;
	}

	/**
	 * Тест исходящего HTTP до Gateway (proxy_url + /ping) с деталями для UI:
	 * URL, статус, код ответа, сообщение. Проверяем именно сеть: любой HTTP-ответ —
	 * связь есть (даже 404 на /ping — эндпоинт может не существовать). WP_Error —
	 * исходящие запросы заблокированы (firewall/allow_url_fopen) → красный статус
	 * «Нет связи с Gateway». 403/406 — защита на пути (WAF/ModSecurity) режет
	 * запросы: сеть формально работает, но LLM-транспорт упрётся в то же место →
	 * тоже блокировка, с подсказкой waf_notice().
	 *
	 * @return array{url:string,status:string,code:int,message:string}
	 */
	private static function gateway_ping(): array {
		if ( null !== ( $error = VibeWP_Gateway::request_error() ) ) {
			return [ 'url' => '', 'status' => 'skipped', 'code' => 0, 'message' => $error->get_error_message() ];
		}
		$base = VibeWP_Config::proxy_url();
		$url  = rtrim( $base, '/' ) . '/ping';
		$res  = [ 'url' => $url, 'status' => 'ok', 'code' => 0, 'message' => '' ];
		$resp = wp_remote_get( $url, [ 'timeout' => 6, 'redirection' => 2 ] );
		if ( is_wp_error( $resp ) ) {
			$res['status']  = 'blocked';
			$res['message'] = (string) $resp->get_error_message();
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$res['code'] = $code;
		if ( self::is_waf_status( $code ) ) {
			$res['status']  = 'blocked';
			$res['message'] = self::waf_notice();
		}
		return $res;
	}

	/**
	 * Единый текст подсказки о блокировке WAF (ModSecurity) на стороне хостинга.
	 * Показывается пользователю при 403/406 на операциях записи (перехват на фронте —
	 * assets/js/admin.js) и в отчёте о связи с Gateway.
	 */
	public static function waf_notice(): string {
		return VibeWP_I18n::t( 'svc.wafBlocked' );
	}

	/** Коды ответов, которыми WAF (ModSecurity) обычно режет запросы с кодом/HTML. */
	public static function is_waf_status( int $status ): bool {
		return 403 === $status || 406 === $status;
	}

	/* ======================================================================
	 * УРОВЕНЬ СОВМЕСТИМОСТИ
	 * ==================================================================== */

	/**
	 * Чего не хватает самому окружению, независимо от редакции.
	 *
	 * @param array<string,mixed> $caps
	 * @return string[]
	 */
	private static function compute_hosting_limits( array $caps ): array {
		$limits = [];
		if ( empty( $caps['can_write'] ) ) {
			$limits[] = 'write';
		}
		if ( empty( $caps['shell'] ) ) {
			$limits[] = 'shell';
		}
		if ( empty( $caps['php_cli'] ) ) {
			$limits[] = 'php_cli';
		}
		return $limits;
	}

	private static function compute_tier( array $caps ): string {
		if ( empty( $caps['can_write'] ) ) {
			return self::TIER_READ_ONLY;
		}
		// 'full' требует Pro: в Lite запись и shell закрыты самой редакцией, поэтому
		// на идеальном сервере Lite всё равно остаётся 'limited'.
		if ( [] === self::compute_hosting_limits( $caps ) && 'pro' === ( $caps['edition'] ?? '' ) ) {
			return self::TIER_FULL;
		}
		return self::TIER_LIMITED;
	}

	private static function sandbox_mode( array $caps ): string {
		$result = VibeWP_Sandbox::evaluate_checks( [
			'enabled'    => VibeWP_Config::sandbox_enabled(),
			'edition'    => 'pro' === ( $caps['edition'] ?? '' ),
			'exec'       => ! empty( $caps['shell'] ),
			'php_cli'    => ! empty( $caps['php_cli'] ),
			'pdo_sqlite' => ! empty( $caps['pdo_sqlite'] ),
			'dropin'     => ! empty( $caps['sqlite_dropin'] ),
			'writable'   => ! empty( $caps['writable']['uploads']['writable'] ),
		] );
		return $result['mode'];
	}

	/* ======================================================================
	 * КАРТА ДОСТУПНОСТИ ИНСТРУМЕНТОВ
	 * ==================================================================== */

	/**
	 * Для каждого инструмента: доступен ли, в каком режиме, причина и fallback.
	 * Используется и для гейтинга (VibeWP_Tools), и для отчёта в UI.
	 *
	 * @return array<string,array{available:bool,mode:string,reason?:string,fallback?:string}>
	 */
	public static function tool_availability( array $caps ): array {
		$shell     = ! empty( $caps['shell'] ) && ! empty( $caps['php_cli'] );
		$can_write = ! empty( $caps['can_write'] );
		$tier      = self::compute_tier( $caps );

		$write_mode = self::TIER_READ_ONLY === $tier
			? 'read_only'
			: ( ! empty( $caps['fs_direct'] ) && ! empty( $caps['theme_writable'] ) ? 'direct' : 'wp_filesystem' );

		$map = [
			'fs_read'       => [ 'available' => true, 'mode' => 'on' ],
			'fs_list'       => [ 'available' => true, 'mode' => 'on' ],
			'fs_grep'       => [ 'available' => true, 'mode' => 'on' ],
			'site_map'      => [ 'available' => true, 'mode' => 'on' ],
			'theme_dna'     => [ 'available' => true, 'mode' => 'on' ],
			'locate_render' => [ 'available' => true, 'mode' => 'on' ],
			'wp_context'    => [ 'available' => true, 'mode' => 'on' ],
			'page_check'    => [ 'available' => true, 'mode' => 'on' ],
			'page_snapshot' => [ 'available' => true, 'mode' => 'on' ],
			'health_check'  => [ 'available' => true, 'mode' => 'on' ],
			// Визуальный цикл «глаза»: скриншот делает браузер пользователя, серверу
			// писать ничего не нужно — доступен в обеих редакциях.
			'look'          => [ 'available' => true, 'mode' => 'on' ],
			'post_edit'     => [ 'available' => true, 'mode' => 'on' ],
			// Безопасные WP-API операции — доступны всегда (замена произвольного exec).
			'wp_action'     => [ 'available' => true, 'mode' => 'on' ],

			'fs_write'  => [
				'available' => $can_write && 'pro' === ( $caps['edition'] ?? '' ),
				// В READ_ONLY-окружении режим честно показан как read_only (Pro), а не off:
				// off — это редакционный запрет Lite, read_only — отсутствие прав записи.
				'mode'      => 'pro' === ( $caps['edition'] ?? '' ) ? $write_mode : 'off',
				'reason'    => ( $can_write && 'pro' === ( $caps['edition'] ?? '' ) )
					? ''
					: ( 'pro' !== ( $caps['edition'] ?? '' )
						? VibeWP_I18n::t( 'probe.reasonFsWriteLite' )
						: VibeWP_I18n::t( 'probe.reasonFsWriteNoPerms' ) ),
				'fallback'  => ( $can_write && 'pro' === ( $caps['edition'] ?? '' ) )
					? ''
					: ( 'pro' !== ( $caps['edition'] ?? '' )
						? VibeWP_I18n::t( 'probe.fbFsWriteLite' )
						: VibeWP_I18n::t( 'probe.fbFsWriteReadOnly' ) ),
			],
			'fs_patch'  => [
				'available' => $can_write && 'pro' === ( $caps['edition'] ?? '' ),
				'mode'      => 'pro' === ( $caps['edition'] ?? '' ) ? $write_mode : 'off',
				'reason'    => ( $can_write && 'pro' === ( $caps['edition'] ?? '' ) )
					? ''
					: ( 'pro' !== ( $caps['edition'] ?? '' )
						? VibeWP_I18n::t( 'probe.reasonFsPatchLite' )
						: VibeWP_I18n::t( 'probe.reasonFsPatchNoPerms' ) ),
				'fallback'  => ( $can_write && 'pro' === ( $caps['edition'] ?? '' ) )
					? ''
					: ( 'pro' !== ( $caps['edition'] ?? '' )
						? VibeWP_I18n::t( 'probe.fbFsPatchLite' )
						: VibeWP_I18n::t( 'probe.fbFsPatchManual' ) ),
			],
			'fs_delete' => [
				'available' => $can_write && 'pro' === ( $caps['edition'] ?? '' ),
				'mode'      => 'pro' === ( $caps['edition'] ?? '' ) ? $write_mode : 'off',
				'reason'    => ( $can_write && 'pro' === ( $caps['edition'] ?? '' ) )
					? ''
					: ( 'pro' !== ( $caps['edition'] ?? '' )
						? VibeWP_I18n::t( 'probe.reasonFsDeleteLite' )
						: VibeWP_I18n::t( 'probe.reasonFsDeleteNoPerms' ) ),
				'fallback'  => ( $can_write && 'pro' === ( $caps['edition'] ?? '' ) )
					? ''
					: ( 'pro' !== ( $caps['edition'] ?? '' )
						? VibeWP_I18n::t( 'probe.fbFsDeleteLite' )
						: VibeWP_I18n::t( 'probe.fbFsDeleteMark' ) ),
			],

			'php_lint'  => [
				'available' => true,
				'mode'      => $shell ? 'cli' : 'tokens',
				'reason'    => $shell ? '' : VibeWP_I18n::t( 'probe.reasonLintNoCli' ),
			],

			'wp_exec'   => [
				'available' => $shell && 'pro' === ( $caps['edition'] ?? '' ),
				'mode'      => ( $shell && 'pro' === ( $caps['edition'] ?? '' ) ) ? 'subprocess' : 'off',
				'reason'    => ( $shell && 'pro' === ( $caps['edition'] ?? '' ) )
					? ''
					: ( 'pro' !== ( $caps['edition'] ?? '' )
						? VibeWP_I18n::t( 'probe.reasonWpExecLite' )
						: VibeWP_I18n::t( 'probe.reasonWpExecNoShell' ) ),
				'fallback'  => VibeWP_I18n::t( 'probe.fbWpExec' ),
			],
		];
		return $map;
	}

	/**
	 * Полная карта доступности инструментов с живым оверлеем подписки.
	 *
	 * Единственный источник и для гейтинга (available_tools/tool_info), и для отчёта
	 * в UI (compat-экран), чтобы кэшированный profile()['tools'] и фактическое
	 * состояние подписки не расходились: profile() кэшируется в опции, а подписка
	 * меняется в рантайме, поэтому карту каждый раз пересобираем с оверлеем.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function tools_map(): array {
		$caps = self::profile()['capabilities'] ?? self::capabilities( false );
		return self::apply_subscription_overlay( self::tool_availability( $caps ) );
	}

	/** Имена инструментов, доступных в текущем окружении (для гейтинга). */
	public static function available_tools(): array {
		$names = [];
		foreach ( self::tools_map() as $name => $info ) {
			if ( ! empty( $info['available'] ) ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/** Информация об одном инструменте (для dispatch-guard). */
	public static function tool_info( string $name ): ?array {
		$map = self::tools_map();
		return $map[ $name ] ?? null;
	}

	/**
	 * Живой оверлей подписки поверх кэшированной карты инструментов.
	 *
	 * Состояние подписки меняется в рантайме (продлили/отменили/отвязали сайт),
	 * а профиль окружения кэшируется в опции, поэтому гейт Pro-инструментов нельзя
	 * запекать в tool_availability() — применяем его здесь, на каждом чтении карты,
	 * и в модели (available_schema), и в dispatch-guard (tool_info) он виден сразу.
	 *
	 * Для Lite и для self-host/незарегистрированной установки oверлей пустой
	 * (VibeWP_Gateway::pro_tools_locked() = false): бесплатная и локальная работа
	 * не блокируется. Блокируется только Pro с недействующей подпиской.
	 *
	 * @param array<string,array<string,mixed>> $map
	 * @return array<string,array<string,mixed>>
	 */
	private static function apply_subscription_overlay( array $map ): array {
		if ( ! class_exists( 'VibeWP_Gateway' ) || ! VibeWP_Gateway::pro_tools_locked() ) {
			return $map;
		}
		if ( isset( $map['wp_exec'] ) && ! empty( $map['wp_exec']['available'] ) ) {
			$map['wp_exec']['available'] = false;
			$map['wp_exec']['mode']      = 'off';
			$map['wp_exec']['reason']    = VibeWP_I18n::t( 'probe.reasonWpExecLocked' );
			$map['wp_exec']['fallback']  = VibeWP_I18n::t( 'probe.fbWpExecLocked' );
		}
		return $map;
	}

	/* ======================================================================
	 * СОСТОЯНИЕ СИСТЕМЫ (System Health): 4 ключевые проверки
	 * ==================================================================== */

	/**
	 * Четыре ключевые проверки окружения строками ok/warn/bad для UI. Те же строки
	 * входят и в общий отчёт (build_report), и в отдельный блок «Состояние системы»
	 * на экране совместимости — источник один, чтобы UI и отчёт не разъезжались.
	 *
	 * Деградация (graceful degradation):
	 *   - exec/proc_open… отключены → warn + жёлтый статус Virtual Preview;
	 *   - WP_Filesystem не пишет → bad + инструкция (права или FTP-данные);
	 *   - исходящие запросы заблокированы → bad «Нет связи с Gateway».
	 *
	 * @param array $caps Сырые возможности (capabilities).
	 * @return array<int,array{key:string,label:string,state:string,value:string,hint:string}>
	 */
	private static function health_rows( array $caps ): array {
		$rows = [];

		// 1. PHP-функции: exec, shell_exec, proc_open, popen, passthru, system.
		$pf       = is_array( $caps['php_functions'] ?? null ) ? $caps['php_functions'] : [];
		$disabled = [];
		foreach ( $pf as $fn => $info ) {
			if ( empty( $info['exists'] ) || ! empty( $info['disabled'] ) ) {
				$disabled[] = (string) $fn;
			}
		}
		if ( empty( $pf ) ) {
			// Кэш старой структуры без карты функций — честно считаем по сводному флагу.
			$shell_ok = ! empty( $caps['shell'] ) && ! empty( $caps['php_cli'] );
			$rows[] = [
				'key'   => 'php_functions',
				'label' => VibeWP_I18n::t( 'probe.labelPhpFunctions' ),
				'state' => $shell_ok ? 'ok' : 'warn',
				'value' => VibeWP_I18n::t( $shell_ok ? 'probe.phpAvailable' : 'probe.phpDisabledHost' ),
				'hint'  => $shell_ok ? '' : VibeWP_I18n::t( 'probe.phpHintExecLocked' ),
			];
		} elseif ( empty( $disabled ) ) {
			$rows[] = [
				'key'   => 'php_functions',
				'label' => VibeWP_I18n::t( 'probe.labelPhpFunctions' ),
				'state' => 'ok',
				'value' => VibeWP_I18n::t( 'probe.phpAllAvailable', [ (string) count( $pf ) ] ),
				'hint'  => '',
			];
		} else {
			$all_gone = count( $disabled ) === count( $pf );
			$rows[] = [
				'key'   => 'php_functions',
				'label' => VibeWP_I18n::t( 'probe.labelPhpFunctions' ),
				'state' => 'warn',
				'value' => $all_gone
					? VibeWP_I18n::t( 'probe.phpAllDisabled' )
					: VibeWP_I18n::t( 'probe.phpDisabledList', [ implode( ', ', $disabled ) ] ),
				'hint'  => VibeWP_I18n::t( 'sandbox.requiresProcess' ),
			];
		}

		// 2. Расширения: pdo и pdo_sqlite (от них зависит полная песочница).
		$ext = is_array( $caps['extensions'] ?? null ) ? $caps['extensions'] : [];
		$pdo        = ! empty( $ext['pdo'] );
		$pdo_sqlite = ! empty( $ext['pdo_sqlite'] );
		if ( empty( $ext ) ) {
			// Старый кэш: расширения не снимались — берём сводный флаг pdo_sqlite.
			$pdo_sqlite = ! empty( $caps['pdo_sqlite'] );
			$pdo        = $pdo_sqlite;
		}
		if ( $pdo_sqlite ) {
			$rows[] = [ 'key' => 'extensions', 'label' => VibeWP_I18n::t( 'probe.labelExtensions' ), 'state' => 'ok', 'value' => VibeWP_I18n::t( 'probe.extPdoSqliteOk' ), 'hint' => '' ];
		} elseif ( $pdo ) {
			$rows[] = [ 'key' => 'extensions', 'label' => VibeWP_I18n::t( 'probe.labelExtensions' ), 'state' => 'warn', 'value' => VibeWP_I18n::t( 'probe.extNoPdoSqlite' ), 'hint' => VibeWP_I18n::t( 'sandbox.requiresSqlite' ) ];
		} else {
			$rows[] = [ 'key' => 'extensions', 'label' => VibeWP_I18n::t( 'probe.labelExtensions' ), 'state' => 'warn', 'value' => VibeWP_I18n::t( 'probe.extNone' ), 'hint' => VibeWP_I18n::t( 'sandbox.requiresSqlite' ) ];
		}

		// 3. Файловая система: живой тест записи через WP_Filesystem в wp-content.
		$fs = is_array( $caps['filesystem'] ?? null ) ? $caps['filesystem'] : [];
		if ( empty( $fs ) ) {
			// Старый кэш: живого теста не было — сводим к can_write.
			$can = ! empty( $caps['can_write'] );
			$rows[] = [ 'key' => 'filesystem', 'label' => VibeWP_I18n::t( 'probe.labelFilesystem' ), 'state' => $can ? 'ok' : 'bad', 'value' => $can ? VibeWP_I18n::t( 'probe.fsWriteOk', [ (string) ( $caps['fs_method'] ?? 'direct' ) ] ) : VibeWP_I18n::t( 'probe.fsWriteBad' ), 'hint' => $can ? '' : VibeWP_I18n::t( 'probe.fsHintPerms' ) ];
		} elseif ( ! empty( $fs['wrote'] ) ) {
			$rows[] = [
				'key'   => 'filesystem',
				'label' => VibeWP_I18n::t( 'probe.labelFilesystem' ),
				'state' => empty( $fs['deleted'] ) ? 'warn' : 'ok',
				'value' => VibeWP_I18n::t( 'probe.fsWriteWorks', [ (string) ( $fs['method'] ?? 'direct' ) ] ) . ( empty( $fs['deleted'] ) ? VibeWP_I18n::t( 'probe.fsNotDeleted' ) : '' ),
				'hint'  => empty( $fs['deleted'] ) ? VibeWP_I18n::t( 'probe.fsHintDeleteBlocked' ) : '',
			];
		} elseif ( ! empty( $fs['creds_required'] ) ) {
			$rows[] = [
				'key'   => 'filesystem',
				'label' => VibeWP_I18n::t( 'probe.labelFilesystem' ),
				'state' => 'bad',
				'value' => VibeWP_I18n::t( 'probe.fsCredsNeeded' ),
				'hint'  => VibeWP_I18n::t( 'probe.fsHintFixPerms' ),
			];
		} else {
			$rows[] = [
				'key'   => 'filesystem',
				'label' => VibeWP_I18n::t( 'probe.labelFilesystem' ),
				'state' => 'bad',
				'value' => VibeWP_I18n::t( 'probe.fsWriteFailed' ),
				'hint'  => VibeWP_I18n::t( 'probe.fsHintFixPerms' ) . ( '' !== (string) ( $fs['message'] ?? '' ) ? VibeWP_I18n::t( 'probe.details', [ (string) $fs['message'] ] ) : '' ),
			];
		}

		// 4. Сеть: исходящий запрос до Gateway.
		$http = (string) ( $caps['outbound_http'] ?? 'not_tested' );
		if ( 'skipped' === $http ) {
			$rows[] = [ 'key' => 'network', 'label' => VibeWP_I18n::t( 'probe.labelNetwork' ), 'state' => 'warn', 'value' => VibeWP_I18n::t( 'probe.netSkipped' ), 'hint' => (string) ( $caps['outbound_ping']['message'] ?? '' ) ];
		} elseif ( 'not_tested' === $http ) {
			$rows[] = [ 'key' => 'network', 'label' => VibeWP_I18n::t( 'probe.labelNetwork' ), 'state' => 'warn', 'value' => VibeWP_I18n::t( 'probe.netNotTested' ), 'hint' => VibeWP_I18n::t( 'probe.netHintNotTested' ) ];
		} elseif ( 'ok' === $http ) {
			$rows[] = [ 'key' => 'network', 'label' => VibeWP_I18n::t( 'probe.labelNetwork' ), 'state' => 'ok', 'value' => VibeWP_I18n::t( 'probe.netOk' ), 'hint' => '' ];
		} else {
			// Детали из ping: текст ошибки WP_Error или подсказка о WAF-блокировке 403/406.
			$ping   = is_array( $caps['outbound_ping'] ?? null ) ? $caps['outbound_ping'] : [];
			$detail = trim( (string) ( $ping['message'] ?? '' ) );
			$rows[] = [ 'key' => 'network', 'label' => VibeWP_I18n::t( 'probe.labelNetwork' ), 'state' => 'bad', 'value' => VibeWP_I18n::t( 'probe.netBad' ), 'hint' => VibeWP_I18n::t( 'probe.netHintBlocked' ) . ( '' !== $detail ? VibeWP_I18n::t( 'probe.details', [ $detail ] ) : '' ) ];
		}

		return $rows;
	}

	/** Блок «Состояние системы» для UI (по кэшированному профилю). */
	public static function health(): array {
		return self::health_rows( self::profile()['capabilities'] ?? [] );
	}

	/* ======================================================================
	 * ОТЧЁТ И РЕКОМЕНДАЦИИ
	 * ==================================================================== */

	private static function build_report( array $caps, string $tier ): array {
		$rows = [];
		$rows[] = self::row( VibeWP_I18n::t( 'probe.rowEdition' ), 'VibeCodeWP ' . ( 'pro' === $caps['edition'] ? 'Pro' : 'Lite' ), 'ok' );
		$rows[] = self::row( VibeWP_I18n::t( 'probe.rowTier' ), self::tier_label( $tier ), self::TIER_FULL === $tier ? 'ok' : ( self::TIER_READ_ONLY === $tier ? 'bad' : 'warn' ) );
		// Capability Probe: 4 ключевые проверки окружения — источник один с блоком
		// «Состояние системы», чтобы отчёт и UI не расходились.
		foreach ( self::health_rows( $caps ) as $h ) {
			$rows[] = self::row( (string) $h['label'], (string) $h['value'], (string) $h['state'] );
		}
		$rows[] = self::row( VibeWP_I18n::t( 'probe.rowThemeWrite' ), $caps['theme_writable'] ? VibeWP_I18n::t( 'probe.themeWriteDirect' ) : ( $caps['can_write'] ? VibeWP_I18n::t( 'probe.themeWriteFs', [ (string) $caps['fs_method'] ] ) : VibeWP_I18n::t( 'probe.themeWriteNone' ) ), $caps['can_write'] ? 'ok' : 'bad' );
		// Песочница: человеческая метка режима (Virtual Preview — жёлтый статус деградации).
		$sbx       = self::sandbox_mode( $caps );
		$sbx_label = [
			'full'    => VibeWP_I18n::t( 'probe.sbxFull' ),
			'off'     => VibeWP_I18n::t( 'probe.sbxOff' ),
		][ $sbx ] ?? $sbx;
		$rows[] = self::row( VibeWP_I18n::t( 'probe.rowSandbox' ), $sbx_label, 'full' === $sbx ? 'ok' : 'warn' );
		$rows[] = self::row( VibeWP_I18n::t( 'probe.rowWpExec' ), ( $caps['shell'] && $caps['php_cli'] && 'pro' === $caps['edition'] ) ? VibeWP_I18n::t( 'probe.execAvailable' ) : VibeWP_I18n::t( 'probe.execUnavailable' ), ( $caps['shell'] && $caps['php_cli'] && 'pro' === $caps['edition'] ) ? 'ok' : 'warn' );
		$rows[] = self::row( VibeWP_I18n::t( 'probe.rowLint' ), ( $caps['shell'] && $caps['php_cli'] ) ? VibeWP_I18n::t( 'probe.lintCli' ) : VibeWP_I18n::t( 'probe.lintTokens' ), 'ok' );
		if ( '' !== $caps['open_basedir'] ) {
			$rows[] = self::row( 'open_basedir', $caps['open_basedir'], 'warn' );
		}
		return $rows;
	}

	private static function build_recommendations( array $caps, string $tier ): array {
		$recs = [];
		if ( self::TIER_READ_ONLY === $tier ) {
			$recs[] = VibeWP_I18n::t( 'probe.recReadOnly' );
		}
		if ( ! $caps['shell'] || ! $caps['php_cli'] ) {
			$recs[] = VibeWP_I18n::t( 'probe.recNoShell' );
		} elseif ( 'lite' === $caps['edition'] ) {
			$recs[] = VibeWP_I18n::t( 'probe.recLite' );
		}
		if ( ( empty( $caps['pdo_sqlite'] ) || empty( $caps['sqlite_dropin'] ) ) && 'pro' === $caps['edition'] ) {
			$recs[] = VibeWP_I18n::t( 'sandbox.requiresSqlite' );
		}
		if ( 'blocked' === $caps['outbound_http'] ) {
			$recs[] = VibeWP_I18n::t( 'probe.recOutbound' );
		}
		if ( empty( $recs ) ) {
			$recs[] = VibeWP_I18n::t( 'probe.recAllOk' );
		}
		return $recs;
	}

	private static function row( string $label, string $value, string $state ): array {
		return [ 'label' => $label, 'value' => $value, 'state' => $state ];
	}

	public static function tier_label( string $tier ): string {
		switch ( $tier ) {
			case self::TIER_FULL:
				return VibeWP_I18n::t( 'compat.tierFull' );
			case self::TIER_READ_ONLY:
				return VibeWP_I18n::t( 'compat.tierReadOnly' );
			default:
				return VibeWP_I18n::t( 'compat.tierLimited' );
		}
	}

	/** Путь относительно корня установки для отображения. */
	private static function rel( string $abs ): string {
		$root = rtrim( function_exists( 'vibewp_wp_root' ) ? vibewp_wp_root() : ( defined( 'ABSPATH' ) ? ABSPATH : '' ), '/' );
		if ( '' === $root ) {
			return $abs;
		}
		return 0 === strpos( $abs, $root ) ? ltrim( substr( $abs, strlen( $root ) ), '/' ) : $abs;
	}
}
