<?php
/**
 * Plugin Name:       CodeWord AI – Vibecoding Agent
 * Description:       VibeCodeWP Lite: a vibecode agent for content, block templates and site styles via native APIs. No developer, no MCP. Free plan included.
 * Version:           0.11.06
 * Author:            Artyom Paschenko
 * Author URI:        https://shtet.lol
 * License:           GPL-2.0-or-later
 * Text Domain:       codeword-ai
 * Requires at least: 6.0
 * Requires PHP:      8.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Редакция плагина: build.sh подставляет 'lite' для Lite-артефакта.
$vibecodewp_edition = 'lite';

// Guard взаимозаменяемости редакций. Lite и Pro — один код в двух папках: константы,
// классы, опции и таблицы у них общие, поэтому два артефакта в одном запросе значат,
// что второй define() проиграл первому и автозагрузка читает классы из чужого каталога.
// Проверка стоит ДО первого define() — позже разводить редакции уже нечем.
// Приоритет у Pro: Lite выходит из файла молча, Pro снимает Lite с активности.
//
// Сам класс guard'а объявляется ровно один раз на процесс: ядро WordPress при
// активации подключает файл плагина (plugin_sandbox_scrape), поэтому в момент,
// когда пользователь жмёт «Активировать» Pro поверх работающего Lite, класс
// VibeWP_EditionSwitch уже пришёл из чужой папки, а require_once другим путём его не
// отменяет — было бы fatal ещё до решения guard'а. Если класс уже есть, решение
// принимает тот же код: аргументами передаются путь и каталог уже загруженной копии,
// так что сам класс от редакции не зависит.
$vibecodewp_loaded_dir = defined( 'VIBECODEWP_PLUGIN_DIR' ) ? (string) VIBECODEWP_PLUGIN_DIR : '';
// Pro-модуль снятия sibling-редакции грузится ДО enforce: в смешанном процессе
// класс VibeWP_EditionSwitch мог прийти из Lite-копии, где модуля нет, и тогда
// его __DIR__ указывает не туда. Здесь путь всегда от собственного файла копии,
// а в Lite-артефакте модуль физически отсутствует (build.sh) — require не
// случится, retire() останется пустым ходом.
if ( is_readable( __DIR__ . '/includes/class-vibewp-proretire.php' ) ) {
	require_once __DIR__ . '/includes/class-vibewp-proretire.php';
}
if ( ! class_exists( 'VibeWP_EditionSwitch', false ) ) {
	require_once __DIR__ . '/includes/class-vibewp-edition-switch.php';
}
if ( ! VibeWP_EditionSwitch::enforce( $vibecodewp_edition, __FILE__, $vibecodewp_loaded_dir ) ) {
	return; // в этом процессе правит другая копия — выходим до первого define()
}

define( 'VIBECODEWP_VERSION', '0.11.06' );
define( 'VIBECODEWP_PLUGIN_FILE', __FILE__ );
define( 'VIBECODEWP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'VIBECODEWP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/*
 * Родственные каталоги выводятся от файла плагина, а не склейкой констант ядра
 * (требование ревью wordpress.org, раздел «Determine files and directories
 * locations correctly»). VIBECODEWP_PLUGIN_DIR уже получен от plugin_dir_path()
 * на __FILE__, поэтому каталог плагинов и каталог содержимого остаются верными
 * и при перенесённом wp-content, и при нестандартном корне установки.
 */
define( 'VIBECODEWP_PLUGINS_DIR', trailingslashit( dirname( VIBECODEWP_PLUGIN_DIR ) ) );
define( 'VIBECODEWP_CONTENT_DIR', trailingslashit( dirname( VIBECODEWP_PLUGINS_DIR ) ) );

if ( ! function_exists( 'vibewp_plugins_dir' ) ) {
	/** Каталог плагинов с завершающим слешем. */
	function vibewp_plugins_dir(): string {
		if ( defined( 'VIBECODEWP_PLUGINS_DIR' ) ) {
			return VIBECODEWP_PLUGINS_DIR;
		}
		// Файл загружен без главного bootstrap (изолированный подпроцесс guard'а).
		return defined( 'WP_PLUGIN_DIR' ) ? trailingslashit( WP_PLUGIN_DIR ) : '';
	}
}

if ( ! function_exists( 'vibewp_content_dir' ) ) {
	/** Каталог содержимого (wp-content) без завершающего слеша. */
	function vibewp_content_dir(): string {
		if ( defined( 'VIBECODEWP_CONTENT_DIR' ) ) {
			return rtrim( VIBECODEWP_CONTENT_DIR, '/' );
		}
		$plugins = rtrim( vibewp_plugins_dir(), '/' );
		if ( '' !== $plugins ) {
			return dirname( $plugins );
		}
		return defined( 'WP_CONTENT_DIR' ) ? rtrim( WP_CONTENT_DIR, '/' ) : '';
	}
}

if ( ! function_exists( 'vibewp_wp_root' ) ) {
	/** Корень установки с завершающим слешем. */
	function vibewp_wp_root(): string {
		$content = vibewp_content_dir();
		if ( '' !== $content ) {
			return trailingslashit( dirname( $content ) );
		}
		return defined( 'ABSPATH' ) ? trailingslashit( ABSPATH ) : '';
	}
}

if ( ! function_exists( 'vibewp_mu_plugins_dir' ) ) {
	/** Каталог mu-plugins, выводимый из каталога содержимого. */
	function vibewp_mu_plugins_dir(): string {
		$content = vibewp_content_dir();
		if ( '' !== $content ) {
			return trailingslashit( $content . '/mu-plugins' );
		}
		return defined( 'WPMU_PLUGIN_DIR' ) ? trailingslashit( WPMU_PLUGIN_DIR ) : '';
	}
}

define( 'VIBECODEWP_EDITION', $vibecodewp_edition );

// Совместимость: старые константы VIBEWP_* → VIBECODEWP_*.
if ( ! defined( 'VIBEWP_VERSION' ) ) {
	define( 'VIBEWP_VERSION', VIBECODEWP_VERSION );
}
if ( ! defined( 'VIBEWP_PLUGIN_FILE' ) ) {
	define( 'VIBEWP_PLUGIN_FILE', VIBECODEWP_PLUGIN_FILE );
}
if ( ! defined( 'VIBEWP_PLUGIN_DIR' ) ) {
	define( 'VIBEWP_PLUGIN_DIR', VIBECODEWP_PLUGIN_DIR );
}
if ( ! defined( 'VIBEWP_PLUGIN_URL' ) ) {
	define( 'VIBEWP_PLUGIN_URL', VIBECODEWP_PLUGIN_URL );
}

// Загрузка конфигурации (API-ключ, модель). config.php не коммитится.
$vibecodewp_config_sample = VIBECODEWP_PLUGIN_DIR . 'config.sample.php';
$vibecodewp_config_real   = VIBECODEWP_PLUGIN_DIR . 'config.php';

if ( is_readable( $vibecodewp_config_real ) ) {
	$vibecodewp_config = require $vibecodewp_config_real;
} elseif ( is_readable( $vibecodewp_config_sample ) ) {
	$vibecodewp_config = require $vibecodewp_config_sample;
} else {
	$vibecodewp_config = [];
}

if ( ! defined( 'VIBECODEWP_CONFIG' ) ) {
	define( 'VIBECODEWP_CONFIG', $vibecodewp_config );
}
// Совместимость для внутреннего кода (классы ещё используют VIBEWP_CONFIG).
if ( ! defined( 'VIBEWP_CONFIG' ) ) {
	define( 'VIBEWP_CONFIG', VIBECODEWP_CONFIG );
}

// Автозагрузка классов.
// Имена классов (VibeWP_*) и файлов (class-vibewp-*) сохранены — это внутренняя
// реализация, не видимая пользователю. WordPress.org ревью проверяет только
// публичные идентификаторы (Plugin Name, Text Domain, slug).
spl_autoload_register( function ( $class ) {
	if ( strpos( $class, 'VibeWP_' ) !== 0 ) {
		return;
	}
	$short = substr( $class, 7 ); // убираем "VibeWP_"
	$slug  = strtolower( str_replace( '_', '-', $short ) );
	$file  = VIBECODEWP_PLUGIN_DIR . 'includes/class-vibewp-' . $slug . '.php';
	if ( is_readable( $file ) ) {
		require_once $file;
	}
});

// Хуки активации/деактивации.
register_activation_hook( __FILE__, [ 'VibeWP_Install', 'activate' ] );
register_uninstall_hook( __FILE__, [ 'VibeWP_Install', 'uninstall' ] );

// 25d: деактивация руками (или пауза после фатала) — сигнал guard'у не восстанавливать
// нас в active_plugins. При включении флаг снимается, защита снова полная.
register_deactivation_hook( __FILE__, static function () {
	VibeWP_KernelGuard::mark_user_deactivation();
});
add_action( 'activated_plugin', static function ( $plugin ) {
	if ( plugin_basename( __FILE__ ) === $plugin ) {
		VibeWP_KernelGuard::clear_user_deactivation();
		VibeWP_KernelGuard::remember();
		VibeWP_KernelGuard::install_mu_plugin( true );
	}
}, 10, 1 );

// Инициализация.
add_action( 'plugins_loaded', function () {
	// Эталонный список активных плагинов должен быть снят до того, как шаг агента
	// его испортит — иначе чинить будет нечем (п.25d, инцидент чата #416).
	VibeWP_KernelGuard::remember();
	// 25d: mu-plugin с самоисцелением живёт вне плагина, поэтому доставляем его сами —
	// иначе перенос/переустановка сайта остаётся без единственной работающей защиты.
	if ( empty( VibeWP_KernelGuard::install_mu_plugin()['ok'] ) ) {
		VibeWP_KernelGuard::hook_mu_notice();
	}
	// Переход lite → pro: плашка о снятом Lite и явный перенос подписки на шлюзе.
	// В момент самого переключения этого делать нельзя — только следующим админ-запросом.
	VibeWP_EditionSwitch::boot();
	VibeWP_Install::maybe_upgrade();
	// Песочница/предпросмотр привязаны к редакции: при смене Lite ⇄ Pro per-chat
	// состояние сбрасывается (флаг из Lite в Pro иначе блокировал бы записи агента).
	// Активация это уже делает; admin_init страхует подмену артефакта без переактивации.
	add_action( 'admin_init', static function () {
		if ( class_exists( 'VibeWP_Sandbox' ) ) {
			VibeWP_Sandbox::reconcile_edition();
		}
	} );
	// v0.10.36: миграция plaintext BYOK-ключей в зашифрованный вид (EULA п. 3.2).
	VibeWP_Config::migrate_plaintext_keys();
	VibeWP_Admin::instance();
	VibeWP_Ajax::instance();
	// Запросы к нашему серверу форсируем в IPv4: в контейнерах/WSL путь до
	// IPv6-адресов регулярно флапает, и cURL отдаёт «Could not resolve host» при
	// живом DNS (диагностика 8091: curl -6 не соединяется, curl -4 стабилен).
	// Хук действует только на наш хост, чужие HTTP-запросы сайта не трогаем.
	add_action( 'http_api_curl', static function ( $handle, $parsed_args, $url ) {
		if ( ! class_exists( 'VibeWP_Config' ) ) {
			return;
		}
		$host = (string) ( wp_parse_url( VibeWP_Config::proxy_url(), PHP_URL_HOST ) ?: '' );
		if ( '' !== $host && 0 === strcasecmp( (string) ( wp_parse_url( $url, PHP_URL_HOST ) ?: '' ), $host ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- настройка cURL-ручки через штатный хук ядра http_api_curl; сами запросы идут через wp_remote_post/get.
			curl_setopt( $handle, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4 );
		}
	}, 10, 3 );
	// Песочница (sandboxTZ п.2): автоочистка протухших каталогов. Регистрация хука
	// бесплатна, а имя написано строкой (не VibeWP_Sandbox::GC_CRON), чтобы НЕ тянуть
	// автозагрузку класса на каждом запросе — класс встанет только когда WP-Cron выстрелит.
	add_action( 'vibecodewp_sandbox_gc', [ 'VibeWP_Sandbox', 'gc' ] );

	// Lite «Предпросмотр»: скрытая тест-страница публикуется (чтобы рендерилась и
	// агент мог проверить её «глазами»), но обязана быть невидимой — без ссылок и
	// индекса. Хуки ниже проверяют пост-мету _vibewp_preview НАПРЯМУЮ, поэтому не
	// тянут автозагрузку VibeWP_Sandbox на каждый запрос и ничего не стоят на обычных
	// страницах (у которых такой меты нет). Случайный slug и отсутствие в меню
	// закрывают «без ссылок», а noindex + исключение из поиска/sitemap — «без индекса».
	add_filter( 'wp_robots', static function ( $robots ) {
		if ( is_singular() ) {
			$qid = get_queried_object_id();
			if ( $qid && get_post_meta( $qid, '_vibewp_preview', true ) ) {
				$robots['noindex'] = true;
				$robots['nofollow'] = true;
			}
		}
		return $robots;
	} );
	// Тема без add_theme_support('title-tag') не рендерит wp_robots() — дублируем
	// запрет индексации HTTP-заголовком X-Robots-Tag: он не зависит от темы и
	// проверяется краулером до разбора HTML.
	add_action( 'send_headers', static function () {
		if ( is_singular() && ! headers_sent() ) {
			$qid = get_queried_object_id();
			if ( $qid && get_post_meta( $qid, '_vibewp_preview', true ) ) {
				header( 'X-Robots-Tag: noindex, nofollow', true );
			}
		}
	} );
	// И мета-тег в <head> тем же путём — для краулеров, читающих только тело страницы.
	add_action( 'wp_head', static function () {
		if ( is_singular() ) {
			$qid = get_queried_object_id();
			if ( $qid && get_post_meta( $qid, '_vibewp_preview', true ) ) {
				echo '<meta name="robots" content="noindex, nofollow" />' . "\n";
			}
		}
	}, 1 );
	add_action( 'pre_get_posts', static function ( $query ) {
		if ( is_admin() || ! $query->is_main_query() ) {
			return;
		}
		if ( $query->is_search() || $query->is_archive() ) {
			$existing = (array) $query->get( 'meta_query' );
			$existing[] = [ 'key' => '_vibewp_preview', 'compare' => 'NOT EXISTS' ];
			$query->set( 'meta_query', $existing );
		}
	} );
	add_filter( 'wp_sitemaps_posts_query_args', static function ( $args, $post_type ) {
		if ( 'page' === $post_type ) {
			$existing   = (array) ( $args['meta_query'] ?? [] );
			$existing[] = [ 'key' => '_vibewp_preview', 'compare' => 'NOT EXISTS' ];
			$args['meta_query'] = $existing;
		}
		return $args;
	}, 10, 2 );
	// Блочные темы сами собирают меню из всех опубликованных страниц (блок Page List
	// → wp_list_pages() → get_pages()), поэтому «без ссылок» ломается: превью-страница
	// попадает в меню и виджет страниц. Фильтр wp_list_pages — НЕ аргументный (первым
	// приходит готовый HTML), поэтому исключаем на уровне get_pages: вырезаем ID
	// превью-страниц из результата. Список ID кэшируется в static и стоит один
	// лёгкий meta-запрос на запрос (и только если get_pages вообще вызывался).
	add_filter( 'get_pages', static function ( $pages, $r ) {
		if ( empty( $pages ) || is_admin() ) {
			return $pages;
		}
		static $preview_ids = null;
		if ( null === $preview_ids ) {
			$preview_ids = get_posts( [
				'post_type'      => 'page',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'numberposts'    => 100,
				'suppress_filters' => false,
				'meta_query'     => [ [ 'key' => '_vibewp_preview', 'compare' => 'EXISTS' ] ],
			] );
			$preview_ids = array_map( 'intval', (array) $preview_ids );
		}
		if ( ! $preview_ids ) {
			return $pages;
		}
		return array_values( array_filter( $pages, static function ( $p ) use ( $preview_ids ) {
			return ! in_array( (int) $p->ID, $preview_ids, true );
		} ) );
	}, 10, 2 );
}, 5 );
