<?php
/**
 * Единый детектор имён опций с учётными данными.
 *
 * Раньше регулярное выражение жило статическим методом трейта VibeWP_Native_Tools,
 * и его вызывали по имени трейта из VibeWP_Store. На PHP 8.3 такой вызов помечается
 * как deprecated («Calling static trait method … is deprecated, it should only be
 * called on a class using the trait») и попадает в debug.log — то есть к ревьюеру
 * wordpress.org. Метод вынесен в обычный класс; трейт сохраняет прежнюю точку
 * входа и делегирует сюда.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class VibeWP_Option_Guard {

	/**
	 * Имена опций, которые нельзя ни писать агенту, ни восстанавливать из бэкапа:
	 * ключи, секреты, соли, токены, пароли (письмо wp.org — «Improper handling of
	 * authentication cookies, keys, and salts»). Список намеренно уже read-регулярки
	 * native_sensitive_option(): «cookie_notice» — обычная настройка, её агент
	 * править может; ключи AI-коннекторов — нет. Fail-closed: похожее на секрет имя
	 * не пишется.
	 */
	const SECRET_PATTERN = '/secret|token|passw|salt|credential|api.?key|access.?key|private.?key|_keys?$|^keys?_|auth_key|auth_salt|nonce_key|logged_in_key|secure_auth/i';

	/** Похоже ли имя опции на учётные данные. */
	public static function is_secret( string $name ): bool {
		return (bool) preg_match( self::SECRET_PATTERN, $name );
	}
}
