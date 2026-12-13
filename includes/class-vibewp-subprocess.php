<?php
/**
 * VibeWP_Subprocess — Lite-заглушка (WordPress.org сборка).
 *
 * Подменяется build.sh поверх Pro-версии. Публичный API идентичен, но НЕ содержит ни
 * одного shell-вызова (exec/shell_exec/proc_open/popen/eval): все методы сообщают,
 * что исполнение недоступно. Проверка синтаксиса деградирует до лексического разбора
 * token_get_all() (это не shell-функция и модерацией не помечается).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Subprocess {

	/** В Lite-редакции shell-исполнение недоступно всегда. */
	public static function available(): bool {
		return false;
	}

	public static function find_binary(): ?string {
		return null;
	}

	/**
	 * @return array{ok:bool,exit_code:int,output:string,code:string,error:string}
	 */
	public static function run_file( string $file, array $opts = [] ): array {
		return [
			'ok'        => false,
			'exit_code' => -1,
			'output'    => '',
			'code'      => 'exec_unavailable',
			'error'     => 'Исполнение кода в подпроцессе недоступно в VibeCodeWP Lite. Используйте инструмент wp_action (безопасные WP-API операции) или VibeCodeWP Pro на хостинге с PHP CLI.',
		];
	}

	public static function lint_file( string $path ): ?bool {
		return null;
	}

	/**
	 * @return array{ok:bool,skipped?:bool,degraded?:bool,reason?:string,error?:string}
	 */
	public static function lint_code( string $code ): array {
		if ( '' === $code ) {
			return [ 'ok' => true, 'skipped' => true, 'reason' => 'Пустой код' ];
		}
		if ( ! preg_match( '/<\?php|<\?=/', $code ) ) {
			return [ 'ok' => true, 'skipped' => true, 'reason' => 'Файл не содержит PHP — линт не нужен' ];
		}
		if ( ! function_exists( 'token_get_all' ) ) {
			return [ 'ok' => true, 'degraded' => true, 'reason' => 'PHP CLI и token_get_all() недоступны — линт пропущен' ];
		}
		try {
			if ( defined( 'TOKEN_PARSE' ) ) {
				token_get_all( $code, TOKEN_PARSE );
			} else {
				token_get_all( $code );
			}
			return [ 'ok' => true, 'degraded' => true, 'reason' => 'PHP CLI недоступен — проверено лексическим разбором (token_get_all).' ];
		} catch ( \Throwable $e ) {
			return [ 'ok' => false, 'degraded' => true, 'error' => 'Синтаксическая ошибка (лексический разбор): ' . $e->getMessage() ];
		}
	}
}
