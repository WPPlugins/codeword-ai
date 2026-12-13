<?php
/**
 * Инструменты исполнения VibeWP: wp_context, wp_action, wp_exec, post_edit.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-vibewp-toolshelpers.php';
require_once __DIR__ . '/class-vibewp-native-tools.php';

class VibeWP_ExecTools {

	use VibeWP_Tools_Helpers;
	use VibeWP_Native_Tools;

	public function __construct() {
		$this->init_paths();
	}

	/* ---------- wp_exec ---------- */

	/**
	 * wp_exec: выполнение PHP-кода в изолированном дочернем процессе с загруженным WP.
	 * Почему не eval в текущем запросе: фатал (напр. коллизия имён функций при
	 * activate_plugin) убивает весь AJAX-запрос — агент не получает обратную связь
	 * и шаг «зависает». В subprocess фатал — это просто текст в выводе.
	 *
	 * 10i: правки записей (wp_update_post) тоже меняют сайт, но лежат не на ФС.
	 * Bootstrap подписывается на хуки обновления и возвращает родителю JSON
	 * «до/после», откуда он попадает в общий журнал wp_vibewp_backups.
	 */

	/* ---------- Write/exec методы (заглушки — недоступны в Lite) ---------- */

	public function wp_exec( array $args, int $chat_id = 0 ): array {
		return [
			'ok'      => false,
			'code'    => 'wp_exec_unavailable',
			'error'   => 'Исполнение кода недоступно в VibeCodeWP Lite.',
			'message' => 'Используйте VibeCodeWP Pro для исполнения PHP-кода в подпроцессе.',
		];
	}

	public function post_edit( array $args, int $chat_id ): array {
		return $this->native_post_edit( $args, $chat_id );
	}
}
