<?php
/**
 * Uninstall-скрипт VibeCodeWP.
 *
 * Полностью автономный: не требует class-vibewp-install.php и другие файлы,
 * чтобы избежать конфликта классов при одновременном наличии Lite и Pro.
 * WordPress загружает uninstall.php при удалении плагина; если в этот момент
 * активна другая редакция, её классы уже загружены — повторная декларация
 * вызвала бы fatal "Cannot declare class VibeWP_Install".
 *
 * Логика: если на диске есть соседняя редакция (Lite при удалении Pro или наоборот),
 * ничего не делаем — данные принадлежат оставшейся копии. Иначе чистим таблицы,
 * опции, трансиенты и mu-plugin.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Определяем slug удаляемого плагина (например, "vibecodewp-lite/vibecodewp.php").
$self_slug = defined( 'WP_UNINSTALL_PLUGIN' ) ? (string) WP_UNINSTALL_PLUGIN : '';

// Проверяем наличие соседней редакции: ищем в wp-content/plugins/ каталог,
// отличный от удаляемого, содержащий vibecodewp.php.
$sibling_present = false;
// Каталог плагинов — резолвером от файла плагина; при uninstall главный файл не
// загружен, поэтому оставляем фоллбэк на константу ядра.
$vw_plugins_dir = function_exists( 'vibewp_plugins_dir' ) ? rtrim( vibewp_plugins_dir(), '/' ) : ( defined( 'WP_PLUGIN_DIR' ) ? rtrim( WP_PLUGIN_DIR, '/' ) : '' );
if ( '' !== $vw_plugins_dir && is_dir( $vw_plugins_dir ) ) {
	$self_dir = basename( dirname( $vw_plugins_dir . '/' . $self_slug ) );
	foreach ( [ 'codeword-ai', 'shtet-code-ai-agent', 'code-ai-agent', 'temuks-content-agent-ai', 'temuks-vibecode-agent', 'vibecodewp-lite', 'vibecodewp-pro', 'vibecodewp' ] as $candidate ) {
		if ( $candidate === $self_dir ) {
			continue; // это удаляемый плагин
		}
		if ( is_file( $vw_plugins_dir . '/' . $candidate . '/vibecodewp.php' ) ) {
			$sibling_present = true;
			break;
		}
	}
}

// Если есть соседняя редакция — не трогаем данные (подписку, чаты, настройки).
if ( $sibling_present ) {
	return;
}

// --- Очистка таблиц БД ---
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}vibecodewp_messages" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}vibecodewp_backups" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}vibecodewp_chats" );

// --- Очистка опций ---
foreach ( [
	'vibecodewp_version',
	'vibecodewp_settings',
	'vibecodewp_active_model',
	'vibecodewp_llm',
	'vibecodewp_gateway',
	// Секрет шифра плагина: удаляется вместе с остальными опциями, но только
	// когда соседней редакции нет (см. ранний выход выше) — ключ общий на Lite и Pro.
	'vibecodewp_cipher_key',
	// install_uuid НЕ удаляем: при переустановке (Lite→Pro или наоборот)
	// gateway должен связать новую установку со старым сайтом по тому же UUID.
	'vibecodewp_byok_allowed',
	'vibecodewp_site_snapshot',
	'vibecodewp_pending_edition_upgrade',
	'vibecodewp_network_lite_override',
	'vibecodewp_active_edition',
	'vibecodewp_active_plugins_backup',
	'vibecodewp_guard_events',
	'vibecodewp_guard_off',
	'vibecodewp_muplugin_hash',
	'vibecodewp_tos_accepted',
	'vibecodewp_tos_accepted_at',
] as $option ) {
	delete_option( $option );
}

// --- Удаление mu-plugin самоисцеления ---
$vw_mu_dir = function_exists( 'vibewp_mu_plugins_dir' ) ? rtrim( vibewp_mu_plugins_dir(), '/' ) : ( defined( 'WPMU_PLUGIN_DIR' ) ? rtrim( WPMU_PLUGIN_DIR, '/' ) : '' );
$muplugin  = $vw_mu_dir . '/vibecodewp-kernel-guard.php';
if ( is_file( $muplugin ) ) {
	// wp_delete_file() есть с WordPress 6.2; минимум плагина 6.0 — для более ранней
	// версии штатный WP_Filesystem. Сырой unlink() не используется (гигиена WP.org).
	if ( function_exists( 'wp_delete_file' ) ) {
		wp_delete_file( $muplugin );
	} else {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
		global $wp_filesystem;
		if ( $wp_filesystem ) {
			$wp_filesystem->delete( $muplugin, false, 'f' );
		}
	}
}

// --- Очистка трансиентов ---
$wpdb->query(
	"DELETE FROM {$wpdb->options}
	 WHERE option_name LIKE '_transient_vibecodewp_%' OR option_name LIKE '_transient_timeout_vibecodewp_%'"
);
