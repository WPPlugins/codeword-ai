<?php
/**
 * Редакция плагина: Lite или Pro.
 *
 * Единая кодовая база, две сборки (build.sh). Редакция задаётся константой
 * VIBECODEWP_EDITION ('lite'|'pro') и неизменна для артефакта. От неё зависят:
 *   - доступность инструментов, опирающихся на shell (wp_exec, песочница-клон);
 *   - авто-установка mu-плагина KernelGuard (в Lite запрещена правилами WP.org);
 *   - поведение сборки (Lite-артефакт физически не содержит exec/shell_exec).
 *
 * Лицензия одна на обе редакции: гейтвей ключует подписку по site_id, а не по сборке.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Edition {

	/** Канонический слаг редакции: 'lite' или 'pro'. */
	public static function slug(): string {
		$ed = defined( 'VIBECODEWP_EDITION' ) ? strtolower( (string) VIBECODEWP_EDITION ) : 'pro';
		return 'lite' === $ed ? 'lite' : 'pro';
	}

	public static function is_lite(): bool {
		return 'lite' === self::slug();
	}

	public static function is_pro(): bool {
		return ! self::is_lite();
	}

	/** Человекочитаемое имя для UI/отчётов. */
	public static function label(): string {
		return self::is_lite() ? 'VibeCodeWP Lite' : 'VibeCodeWP Pro';
	}

	/**
	 * Может ли редакция в принципе использовать shell-исполнение (wp_exec, php -l,
	 * full-песочница). В Lite shell-код физически вырезан на этапе сборки, поэтому
	 * здесь жёсткий false — фактическую доступность exec уточняет VibeWP_EnvProbe.
	 */
	public static function shell_allowed(): bool {
		return self::is_pro();
	}

	/**
	 * Разрешена ли авто-установка mu-плагина KernelGuard в wp-content/mu-plugins/.
	 * WP.org запрещает плагинам писать файлы вне собственного каталога, поэтому в Lite
	 * защита ядра живёт только внутри includes/ (текстовый guard + veto + ensure_alive).
	 */
	public static function mu_plugin_allowed(): bool {
		return self::is_pro();
	}
}
