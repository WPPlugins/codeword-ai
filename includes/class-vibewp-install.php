<?php
/**
 * Установка / удаление таблицы БД плагина.
 * v0.10.0: миграция со старого VibeWP (таблицы, опции) на VibeCodeWP.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Install {

	public static function activate() {
		// Миграция со старого VibeWP (директория vibewp/ → vibecodewp/).
		self::migrate_from_vibewp();

		self::create_tables();
		update_option( 'vibecodewp_version', VIBECODEWP_VERSION );

		// Песочница/предпросмотр не переносятся между редакциями: сверяем
		// per-chat состояние с редакцией этого артефакта (Lite ⇄ Pro).
		if ( class_exists( 'VibeWP_Sandbox' ) ) {
			VibeWP_Sandbox::reconcile_edition();
		}

		// 25d: активация — единственный момент, когда гарантированно имеем право
		// перезаписать копию самоисцеления в wp-content/mu-plugins/. Это локальная
		// запись (без сети и без чтения контента сайта), поэтому остаётся здесь.
		if ( class_exists( 'VibeWP_KernelGuard' ) ) {
			VibeWP_KernelGuard::install_mu_plugin( true );
		}

		// Пользовательское соглашение: при активации помечаем как непринятое.
		// Пока пользователь не нажмёт «Принимаю» — основной UI плагина заблокирован.
		if ( ! get_option( 'vibecodewp_tos_accepted' ) ) {
			update_option( 'vibecodewp_tos_accepted', false );
		}

		// Важно (wp.org guideline 7): при активации НЕ обращаемся к шлюзу, НЕ строим
		// контекст-снимок сайта и НЕ прогоняем пробу совместимости. Всё, что читает
		// контент сайта или уходит во внешнюю сеть, отложено до явного согласия —
		// см. self::bootstrap_after_consent(), который дёргается из vibewp_tos_accept().
	}

	/**
	 * Бутстрап после принятия пользовательского соглашения.
	 *
	 * Единственная точка, где плагин впервые читает контент сайта и готовит
	 * окружение: Capability Probe (локально, без сети) и контекст-снимок сайта.
	 * Регистрация на шлюзе сюда не входит намеренно — её делает отдельный шаг
	 * онбординга (AJAX vibewp_auto_register) сразу после принятия ToS, чтобы
	 * кнопка «Принять» не висела на сетевом запросе.
	 *
	 * Вызывается из VibeWP_Ajax::vibewp_tos_accept(). Идемпотентна: повторный
	 * вызов просто пересобирает снимок и профиль.
	 */
	public static function bootstrap_after_consent(): void {
		// Capability Probe: профиль окружения без сетевого теста — «Состояние системы»
		// и graceful degradation (Virtual Preview) готовы к первому экрану чата.
		// Свежий сетевой ping выполняется по кнопке «Перепроверить» (vibecodewp_env_refresh).
		if ( class_exists( 'VibeWP_EnvProbe' ) ) {
			VibeWP_EnvProbe::refresh( false );
		}

		// п.21: первоначальный контекст-снимок сайта.
		if ( class_exists( 'VibeWP_SiteSnapshot' ) ) {
			( new VibeWP_SiteSnapshot() )->rebuild();
		}
	}

	/**
	 * Мягкая миграция при загрузке: если сохранённая версия ниже текущей —
	 * прогоняем dbDelta (он сам добавит недостающие колонки, напр. edited_content)
	 * и обновляем номер версии.
	 */
	public static function maybe_upgrade() {
		if ( version_compare( (string) get_option( 'vibecodewp_version', '0.0.0' ), VIBECODEWP_VERSION, '>=' ) ) {
			return;
		}
		self::create_tables();
		update_option( 'vibecodewp_version', VIBECODEWP_VERSION );
	}

	/**
	 * Полная очистка при удалении плагина: таблицы, опции, трансиенты.
	 * Вызывается из uninstall.php (WP запускает именно его, если файл в корне есть)
	 * и из register_uninstall_hook — точка одна, чтобы не разъезжалось.
	 *
	 * Опции чистим обязательно: с v0.6.8 в `vibecodewp_llm` лежат ключ OpenRouter и токен
	 * прокси, а после удаления плагина экрана, которым его стереть, уже нет.
	 *
	 * Щадящий режим (переход lite → pro): обе редакции держат креды подписки, таблицы
	 * чатов и настройки в ОДНИХ и тех же опциях, потому что лицензия на них одна.
	 * Удалять Lite, пока на диске лежит Pro (или наоборот), значит стереть чужую
	 * подписку и чужую историю — поэтому при наличии соседней редакции не делаем
	 * ничего: удаление файлов — и всё, данные принадлежат оставшейся копии.
	 */
	public static function uninstall( string $self_slug = '' ) {
		global $wpdb;

		$self_slug = '' !== $self_slug
			? $self_slug
			: ( defined( 'WP_UNINSTALL_PLUGIN' ) ? (string) WP_UNINSTALL_PLUGIN : '' );
		if ( self::sibling_edition_present( $self_slug ) ) {
			return;
		}

		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}vibecodewp_messages" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}vibecodewp_backups" );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}vibecodewp_chats" );

		// Имена — литералы: классы плагина при uninstall не загружаются.
		foreach ( [
			'vibecodewp_version',
			'vibecodewp_settings',
			'vibecodewp_active_model',
			'vibecodewp_llm',
			// Креды активации (api_key/secret_token в шифре) и кэш подписки.
			'vibecodewp_gateway',
			// install_uuid НЕ удаляем: при переустановке (Lite→Pro или наоборот)
			// gateway должен связать новую установку со старым сайтом по тому же UUID.
			'vibecodewp_byok_allowed',
			'vibecodewp_site_snapshot',
			'vibecodewp_pending_edition_upgrade',
			'vibecodewp_network_lite_override',
			// Штамп редакции для сверки состояния песочницы при переходе Lite ⇄ Pro.
			'vibecodewp_active_edition',
			// 25d: state guard'а целостности ядра.
			'vibecodewp_active_plugins_backup',
			'vibecodewp_guard_events',
			'vibecodewp_guard_off',
			'vibecodewp_muplugin_hash',
			// Пользовательское соглашение (FirstStart).
			'vibecodewp_tos_accepted',
			'vibecodewp_tos_accepted_at',
		] as $option ) {
			delete_option( $option );
		}

		// 25d: доставленный mu-plugin без плагина становится сиротой, молча
		// возвращающей в active_plugins несуществующий slug — убираем его.
		$guard = __DIR__ . '/class-vibewp-kernelguard.php';
		if ( is_file( $guard ) ) {
			require_once $guard;
			if ( class_exists( 'VibeWP_KernelGuard' ) ) {
				VibeWP_KernelGuard::uninstall_mu_plugin();
			}
		}

		// Трансиенты: результат теста транспорта и кэш контекста сайта.
		self::purge_transients();
	}

	/**
	 * Есть ли на диске копия другой редакции, кроме удаляемой.
	 *
	 * Каталог удаляемого плагина к этому моменту уже стёрт ядром, так что
	 * идентифицировать «себя» приходится по slug из WP_UNINSTALL_PLUGIN: он
	 * приходит до удаления файлов и позволяет не спутать соседа с собой.
	 * Неопознанную копию считаем соседом — потерять данные страшнее лишней опции.
	 */
	public static function sibling_edition_present( string $self_slug = '' ): bool {
		$switch = __DIR__ . '/class-vibewp-edition-switch.php';
		if ( ! is_readable( $switch ) ) {
			return false; // сборка без guard'а (легаси) — прежнее поведение
		}
		require_once $switch;
		if ( ! class_exists( 'VibeWP_EditionSwitch' ) ) {
			return false;
		}
		$own_dir = function_exists( 'vibewp_plugins_dir' ) ? vibewp_plugins_dir() : ( defined( 'WP_PLUGIN_DIR' ) ? trailingslashit( WP_PLUGIN_DIR ) : '' );
		$own_ed  = '' !== $self_slug && '' !== $own_dir
			? VibeWP_EditionSwitch::edition_of( $own_dir . $self_slug )
			: '';
		return VibeWP_EditionSwitch::sibling_installed( $self_slug, $own_ed );
	}

	/**
	 * Снимает все трансиенты плагина. Ключ кэша контекста содержит отпечаток темы
	 * и плагинов, поэтому точное имя неизвестно — работаем по маске (вместе с
	 * `_transient_timeout_`). Отдельный метод: его можно вызвать и без дропа таблиц.
	 */
	public static function purge_transients(): int {
		global $wpdb;
		$deleted = $wpdb->query(
			"DELETE FROM {$wpdb->options}
			 WHERE option_name LIKE '_transient_vibecodewp_%' OR option_name LIKE '_transient_timeout_vibecodewp_%'"
		);
		return (int) $deleted;
	}

	/**
	 * Миграция со старого плагина VibeWP (vibewp/) на VibeCodeWP (vibecodewp/).
	 * WordPress считает смену директории новым плагином, поэтому переносим:
	 *   - таблицы БД (RENAME),
	 *   - опции wp_options (переименование),
	 *   - запись в active_plugins (чтобы WP не думал, что плагин деактивирован).
	 *
	 * Вызывается один раз при активации: если старых таблиц/опций нет — ничего не делает.
	 */
	private static function migrate_from_vibewp() {
		global $wpdb;
		$prefix = $wpdb->prefix;

		// --- Таблицы БД ---
		$tables = [ 'chats', 'messages', 'backups' ];
		foreach ( $tables as $t ) {
			$old = $prefix . 'vibewp_' . $t;
			$new = $prefix . 'vibecodewp_' . $t;
			$exists = $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = %s AND table_name = %s",
				DB_NAME,
				$old
			) );
			if ( $exists ) {
				$wpdb->query( "RENAME TABLE `{$old}` TO `{$new}`" );
			}
		}

		// --- Опции wp_options ---
		$options = [
			'vibewp_version',
			'vibewp_settings',
			'vibewp_active_model',
			'vibewp_llm',
			'vibewp_site_snapshot',
			'vibewp_touched',
			'vibewp_before',
		];
		foreach ( $options as $opt ) {
			$new_opt = str_replace( 'vibewp_', 'vibecodewp_', $opt );
			$value = get_option( $opt );
			if ( false !== $value ) {
				update_option( $new_opt, $value );
				delete_option( $opt );
			}
		}

		// --- Транзиенты (переименование через прямой SQL) ---
		$wpdb->query(
			"UPDATE {$wpdb->options}
			 SET option_name = REPLACE(option_name, '_transient_vibewp_', '_transient_vibecodewp_')
			 WHERE option_name LIKE '_transient_vibewp_%'"
		);
		$wpdb->query(
			"UPDATE {$wpdb->options}
			 SET option_name = REPLACE(option_name, '_transient_timeout_vibewp_', '_transient_timeout_vibecodewp_')
			 WHERE option_name LIKE '_transient_timeout_vibewp_%'"
		);

		// --- active_plugins: замена vibewp/vibewp.php → vibecodewp/vibecodewp.php ---
		$active = get_option( 'active_plugins', [] );
		$updated = false;
		foreach ( $active as &$plugin ) {
			if ( 'vibewp/vibewp.php' === $plugin ) {
				$plugin = 'vibecodewp/vibecodewp.php';
				$updated = true;
			}
		}
		unset( $plugin );
		if ( $updated ) {
			// Заменяется СОБСТВЕННЫЙ старый slug на новый — чужие плагины не
			// затрагиваются. Миграция с `vibewp` касается только установок,
			// переезжающих на это имя, то есть self-hosted (Pro); в Lite такой
			// истории нет, и опцию active_plugins он не пишет вовсе.
		}
	}

	private static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$prefix  = $wpdb->prefix;

		$sql = [];

		$sql[] = "CREATE TABLE {$prefix}vibecodewp_chats (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			title VARCHAR(255) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			is_favorite TINYINT(1) NOT NULL DEFAULT 0,
			meta LONGTEXT NULL,
			plan LONGTEXT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY is_favorite (is_favorite)
		) {$charset};";

		$sql[] = "CREATE TABLE {$prefix}vibecodewp_messages (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			chat_id BIGINT(20) UNSIGNED NOT NULL,
			role VARCHAR(20) NOT NULL,
			content LONGTEXT NULL,
			meta LONGTEXT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY chat_id (chat_id)
		) {$charset};";

		$sql[] = "CREATE TABLE {$prefix}vibecodewp_backups (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			chat_id BIGINT(20) UNSIGNED NOT NULL,
			file_path VARCHAR(500) NOT NULL,
			original_content LONGTEXT NULL,
			edited_content LONGTEXT NULL,
			action VARCHAR(20) NOT NULL,
			applied TINYINT(1) NOT NULL DEFAULT 1,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY chat_id (chat_id),
			KEY applied (applied)
		) {$charset};";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}

		// Миграция: добавить колонку meta в wp_vibecodewp_chats (v0.8.4).
		$col = $wpdb->get_var( "SHOW COLUMNS FROM {$prefix}vibecodewp_chats LIKE 'meta'" );
		if ( ! $col ) {
			$wpdb->query( "ALTER TABLE {$prefix}vibecodewp_chats ADD COLUMN meta LONGTEXT NULL AFTER is_favorite" );
		}
	}
}
