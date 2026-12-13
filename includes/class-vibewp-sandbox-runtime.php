<?php
/** Lite adapter: native preview state is shared; full-sandbox code is absent. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

trait VibeWP_Sandbox_Runtime {
	private static function runtime_unavailable(): array {
		return [ 'ok' => false, 'changed' => false, 'code' => 'sandbox_unavailable', 'mode' => 'off',
			'error' => VibeWP_I18n::t( 'sandbox.reasonPreview' ) ];
	}
	public static function provision( array $scope = [] ): array { return self::runtime_unavailable(); }
	public static function apply_backup( array $backup, string $field ): bool { return false; }
	public static function discard(): array { return [ 'ok' => true, 'nothing' => true ]; }
	public static function gc(): int { return 0; }
	public static function exec_in_sandbox( string $code, int $chat_id = 0 ): array { return self::runtime_unavailable(); }
	public static function get_preview_html( string $path = '/' ): array { return self::runtime_unavailable(); }
	public static function issue_preview_token( string $path = '/' ): array { return self::runtime_unavailable(); }
	public static function preview_token_url( string $token ): string { return ''; }
	public static function get_preview_snapshot( string $token ): ?array { return null; }
	public static function drop_preview_token( string $token ): void {}
	public static function diff(): array { return []; }
	public static function promote( int $chat_id ): array { return self::runtime_unavailable() + [ 'promoted' => [] ]; }
}
