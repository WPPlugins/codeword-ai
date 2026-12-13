<?php
/** Lite does not install or replace executable MU-plugin files. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

trait VibeWP_KernelGuard_Runtime {
	public static function install_mu_plugin( bool $force = false ): array {
		return [ 'ok' => true, 'installed' => false, 'code' => 'lite_edition' ];
	}
	public static function uninstall_mu_plugin(): void {}
}
