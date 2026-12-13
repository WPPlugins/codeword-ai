<?php
/** Lite cannot restore Pro file mutations through the shared backup interface. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

trait VibeWP_File_Backups {
	protected function restore_file_payload( array $backup, string $rel ): bool { return false; }
	protected function reapply_file_payload( array $backup, string $rel ): bool { return false; }
}
