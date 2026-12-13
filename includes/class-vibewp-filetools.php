<?php
/**
 * VibeWP_FileTools — Lite-заглушка (WordPress.org сборка).
 *
 * Подменяется build.sh поверх Pro-версии. Публичный API идентичен, но методы
 * записи/удаления (fs_write, fs_patch, fs_delete) возвращают ошибку: в Lite
 * физически отсутствует код записи файлов (guideline 8 wp.org).
 *
 * Read-only методы (fs_read, fs_list, fs_grep, php_lint) работают как в Pro.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-vibewp-toolshelpers.php';

class VibeWP_FileTools {

	use VibeWP_Tools_Helpers;

	public function __construct() {
		$this->init_paths();
	}

	/* ---------- Маршрутизация в общую песочницу (per-chat) ---------- */

	private function sandbox_path( string $live_abs, int $chat_id, string $mode ): array {
		if ( $chat_id <= 0 || ! VibeWP_Sandbox::enabled_for_chat( $chat_id ) ) {
			return [ $live_abs, false ];
		}
		$sbx = VibeWP_Sandbox::map_to_sandbox( $live_abs );
		if ( null === $sbx ) {
			return [ $live_abs, false ];
		}
		if ( 'read' === $mode && ! file_exists( $sbx ) && file_exists( $live_abs ) ) {
			return [ $live_abs, false ];
		}
		return [ $sbx, true ];
	}

	private function logical_path( string $pathname, bool $in_sandbox ): string {
		$p = str_replace( '\\', '/', $pathname );
		if ( $in_sandbox ) {
			$sbx_root = rtrim( VibeWP_Sandbox::content_dir(), '/' );
			if ( '' !== $sbx_root && 0 === strpos( $p, $sbx_root ) ) {
				$p = 'wp-content' . substr( $p, strlen( $sbx_root ) );
			}
		}
		return $p;
	}

	/* ---------- Read-only методы (работают как в Pro) ---------- */

	public function fs_read( array $args, int $chat_id = 0 ): array {
		$live = $this->resolve_path( $args['path'] ?? '', 'read' );
		if ( is_wp_error( $live ) ) {
			return [ 'ok' => false, 'error' => $live->get_error_message() ];
		}
		[ $abs, $in_sandbox ] = $this->sandbox_path( $live, $chat_id, 'read' );
		if ( ! is_file( $abs ) ) {
			return [ 'ok' => false, 'error' => 'Файal не найден: ' . $args['path'] ];
		}
		$content = file_get_contents( $abs );
		if ( $content === false ) {
			return [ 'ok' => false, 'error' => 'Не удалось прочитать файл' ];
		}
		$content = $this->redact_secrets( $content );
		$max = 200000;
		$truncated = strlen( $content ) > $max;
		if ( $truncated ) {
			$content = substr( $content, 0, $max ) . "\n\n[...обрезано, размер " . strlen( $content ) . " байт...]";
		}
		return [ 'ok' => true, 'path' => $args['path'], 'size' => filesize( $abs ), 'truncated' => $truncated, 'content' => $content, 'sandbox' => $in_sandbox ];
	}

	public function fs_list( array $args, int $chat_id = 0 ): array {
		$dir = $args['dir'] ?? 'wp-content/';
		$rel_clean = ltrim( str_replace( '\\', '/', $dir ), '/' );
		$abs       = $this->wp_root . $rel_clean;
		[ $abs, $in_sandbox ] = $this->sandbox_path( $abs, $chat_id, 'read' );

		if ( ! is_dir( $abs ) ) {
			return [ 'ok' => false, 'error' => 'Директория не найдена: ' . $dir ];
		}

		$real      = realpath( $abs );
		$base      = $in_sandbox ? VibeWP_Sandbox::content_dir() : $this->content_dir;
		$base_real = realpath( $base );
		if ( false === $real || false === $base_real || 0 !== strpos( $real, $base_real ) ) {
			return [ 'ok' => false, 'error' => 'Путь вне wp-content запрещён: ' . $dir ];
		}

		$items = [];
		$h = opendir( $real );
		while ( ( $entry = readdir( $h ) ) !== false ) {
			if ( $entry === '.' || $entry === '..' ) continue;
			$path = rtrim( $real, '/' ) . '/' . $entry;
			$items[] = [
				'name'  => $entry,
				'type'  => is_dir( $path ) ? 'dir' : 'file',
				'size'  => is_file( $path ) ? filesize( $path ) : null,
			];
		}
		closedir( $h );
		usort( $items, fn( $a, $b ) => [ $b['type'] <=> $a['type'], $a['name'] <=> $b['name'] ][0] ?: ($a['name'] <=> $b['name']) );
		return [ 'ok' => true, 'dir' => $dir, 'items' => $items ];
	}

	public function fs_grep( array $args, int $chat_id = 0 ): array {
		$query = (string) ( $args['query'] ?? $args['pattern'] ?? '' );
		$regex = (string) ( $args['regex'] ?? '' );
		if ( '' === $query && '' === $regex ) {
			return $this->tool_error( 'empty_search', 'Не указан query или regex.', 'Передай точный query либо regex без разделителей.' );
		}
		if ( '' !== $query && '' !== $regex ) {
			return $this->tool_error( 'ambiguous_search', 'Переданы одновременно query и regex.', 'Используй только один режим поиска за вызов.' );
		}
		if ( strlen( $regex ) > 300 ) {
			return $this->tool_error( 'invalid_regex', 'Регулярное выражение длиннее 300 байт.', 'Сократи regex или выполни несколько узких поисков.' );
		}

		$dir_rel = (string) ( $args['dir'] ?? 'wp-content/' );
		if ( $dir_rel === 'wp-content/' || $dir_rel === 'wp-content' || $dir_rel === '' ) {
			return $this->tool_error( 'search_scope_required', 'Поиск по всему wp-content запрещён.', 'Укажи конкретную папку темы, плагина или mu-plugins.' );
		}
		$live = $this->resolve_path( $dir_rel, 'read', true );
		if ( is_wp_error( $live ) ) {
			return $this->tool_error( 'path_forbidden', $live->get_error_message(), 'Выбери каталог внутри разрешённой темы, плагина или mu-plugins.' );
		}
		[ $abs, $in_sandbox ] = $this->sandbox_path( $live, $chat_id, 'read' );
		$exact_live = $this->wp_root . ltrim( str_replace( '\\', '/', $dir_rel ), '/' );
		[ $exact_dir ] = $this->sandbox_path( $exact_live, $chat_id, 'read' );
		if ( ! is_dir( $exact_dir ) ) {
			return $this->tool_error( 'directory_not_found', 'Директория не найдена: ' . $dir_rel, 'Сначала вызови fs_list для её родительского каталога.' );
		}

		$needle = null;
		$mode   = '' !== $regex ? 'regex' : 'query';
		if ( 'regex' === $mode ) {
			$needle = '~' . str_replace( '~', '\\~', $regex ) . '~iu';
			if ( false === @preg_match( $needle, '' ) ) {
				return $this->tool_error( 'invalid_regex', 'Некорректное регулярное выражение: ' . $regex, 'Исправь синтаксис regex или используй query для буквального поиска.' );
			}
		}

		$exts = [ 'php', 'js', 'css', 'html', 'json', 'txt', 'md' ];
		$hits = [];
		$max  = 40;
		$rii  = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $abs, FilesystemIterator::SKIP_DOTS ),
				function ( $current ) {
					$name = $current->getFilename();
					if ( $name[0] === '.' ) return false;
					if ( $current->isDir() ) {
						return ! in_array( $name, [ 'node_modules', 'vendor', '.git' ], true );
					}
					return true;
				}
			)
		);
		foreach ( $rii as $file ) {
			if ( ! $file->isFile() || ! in_array( strtolower( $file->getExtension() ), $exts, true ) || $file->getSize() > 500000 ) continue;
			if ( preg_match( '~(^|[-._])wp[-._]?config|\.env($|\.)|secrets?\.|credentials?\.|config[-._]backup~i', $file->getFilename() ) ) continue;
			$content = @file_get_contents( $file->getPathname() );
			if ( false === $content ) continue;
			$lines = preg_split( '/\r?\n/', $content );
			foreach ( $lines as $idx => $line ) {
				$matched = 'regex' === $mode ? @preg_match( $needle, $line, $match, PREG_OFFSET_CAPTURE ) : stripos( $line, $query );
				if ( 'regex' === $mode && 1 !== $matched ) continue;
				if ( 'query' === $mode && false === $matched ) continue;
				$offset = 'regex' === $mode ? (int) $match[0][1] : (int) $matched;
				$hits[] = [
					'file'    => str_replace( $this->wp_root, '', $this->logical_path( $file->getPathname(), $in_sandbox ) ),
					'line'    => $idx + 1,
					'column'  => mb_strlen( substr( $line, 0, $offset ) ) + 1,
					'text'    => $this->redact_secrets( trim( mb_substr( $line, 0, 300 ) ) ),
'before'    => $idx > 0 ? $this->redact_secrets( trim( mb_substr( $lines[ $idx - 1 ], 0, 300 ) ) ) : null,
'after'    => isset( $lines[ $idx + 1 ] ) ? $this->redact_secrets( trim( mb_substr( $lines[ $idx + 1 ], 0, 300 ) ) ) : null,
				];
				if ( count( $hits ) >= $max ) break 2;
			}
		}
		return [
			'ok'      => true,
			'code'    => $hits ? 'matches_found' : 'no_matches',
			'message' => $hits ? 'Совпадения найдены.' : 'Совпадений не найдено: это не ошибка.',
			'mode'    => $mode,
			'query'   => 'regex' === $mode ? $regex : $query,
			'hits'    => $hits,
			'count'   => count( $hits ),
			'limited' => count( $hits ) >= $max,
		];
	}

	public function php_lint( array $args ): array {
		$code = (string) ( $args['code'] ?? '' );
		return $this->do_lint( $code );
	}

	/* ---------- Write методы (заглушки — недоступны в Lite) ---------- */

	public function fs_write( array $args, int $chat_id ): array {
		return [
			'ok'      => false,
			'code'    => 'fs_write_unavailable',
			'error'   => 'Запись файлов недоступна в VibeCodeWP Lite.',
			'message' => 'Используйте VibeCodeWP Pro для записи файлов темы и плагина.',
		];
	}

	public function fs_patch( array $args, int $chat_id ): array {
		return [
			'ok'      => false,
			'code'    => 'fs_patch_unavailable',
			'error'   => 'Правка файлов недоступна в VibeCodeWP Lite.',
			'message' => 'Используйте VibeCodeWP Pro для правки файлов темы и плагина.',
		];
	}

	public function fs_delete( array $args, int $chat_id ): array {
		return [
			'ok'      => false,
			'code'    => 'fs_delete_unavailable',
			'error'   => 'Удаление файлов недоступно в VibeCodeWP Lite.',
			'message' => 'Используйте VibeCodeWP Pro для удаления файлов темы и плагина.',
		];
	}


}
