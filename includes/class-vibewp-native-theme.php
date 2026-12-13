<?php
/** Bounded database-backed editing of existing WordPress templates and styles. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

// Класс использует трейт хелперов инструментов. Остальные файлы-потребители трейта
// подключают его сами; этот — нет, поэтому автозагрузка класса в AJAX-запросе
// (откат правки по чипу) падала фаталом «Trait "VibeWP_Tools_Helpers" not found»,
// а интерфейс получал пустой 500 и молчал (8095, клик «Откатить» на native_edit).
require_once __DIR__ . '/class-vibewp-toolshelpers.php';

class VibeWP_Native_Theme {
	use VibeWP_Tools_Helpers;

	private static function error( string $code, string $message, string $next = '' ): array {
		$key = match ( $code ) {
			'state_conflict', 'native_write_pending' => 'svc.nativeConflict',
			'invalid_fields', 'invalid_style', 'state_hash_required', 'executable_content' => 'svc.nativeFields',
			'forbidden', 'plan_scope_required' => 'svc.nativePermission',
			'native_api_unavailable' => 'svc.nativeUnavailable',
			'native_live_only' => 'svc.nativePreview',
			default => 'svc.nativeError',
		};
		return [ 'ok' => false, 'changed' => false, 'code' => $code, 'error' => VibeWP_I18n::t( $key ), 'detail' => $message,
			'next_action' => $next ?: 'Read the current native object and correct the request. Do not retry the same rejected write.' ];
	}

	/** Internal routes are constructed here; callers cannot supply a route or callback. */
	private static function request( string $method, string $route, array $params = [] ) {
		$request = new WP_REST_Request( $method, '/wp/v2/' . $route );
		foreach ( $params as $key => $value ) $request->set_param( $key, $value );
		$response = rest_do_request( $request );
		if ( $response->is_error() ) return $response->as_error();
		return $response->get_data();
	}

	public static function target( array $args ): string {
		if ( str_contains( (string) ( $args['op'] ?? '' ), 'global_styles' ) ) return 'global-styles:' . get_stylesheet();
		return ( 'wp_template_part' === ( $args['template_type'] ?? '' ) ? 'template-part:' : 'template:' ) . get_stylesheet() . '//' . (string) ( $args['slug'] ?? '' );
	}

	public static function scope_allows( array $scopes, array $args ): bool {
		$target = self::target( $args );
		$theme = get_stylesheet();
		if ( in_array( $target, $scopes, true ) || in_array( 'theme:active', $scopes, true ) || in_array( 'wp-content/themes/' . $theme, $scopes, true ) ) return true;
		if ( str_starts_with( $target, 'global-styles:' ) ) return (bool) array_intersect( [ 'theme:active:global-styles', 'theme:active:theme.json', 'theme:active:style.css' ], $scopes );
		$dir = 'wp_template_part' === ( $args['template_type'] ?? '' ) ? 'parts' : 'templates';
		$slug = (string) ( $args['slug'] ?? '' );
		foreach ( $scopes as $scope ) {
			$scope = rtrim( (string) $scope, '/*' );
			foreach ( [ 'theme:active:', 'wp-content/themes/' . $theme . '/' ] as $prefix ) {
				if ( $scope === $prefix . $dir || $scope === $prefix . $dir . '/' . $slug . '.html' ) return true;
			}
		}
		return false;
	}

	public function execute( string $op, array $args, int $chat_id ): array {
		$args['op'] = $op;
		if ( ! in_array( $op, [ 'get_template', 'update_template', 'get_global_styles', 'update_global_styles' ], true ) ) return self::error( 'unknown_op', 'Unknown native theme operation.' );
		if ( ! VibeWP_ExecTools::native_operation_available( $op ) ) return self::error( 'native_api_unavailable', 'Native block-theme APIs are unavailable.' );
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_theme_options' ) ) return self::error( 'forbidden', 'Theme editing permission is required.' );
		$allowed = [ 'op', 'slug', 'template_type', 'expected_hash', 'diff', 'changes' ];
		if ( array_diff( array_keys( $args ), $allowed ) ) return self::error( 'invalid_fields', 'Only the documented native theme fields are accepted.' );
		$styles = str_contains( $op, 'global_styles' );
		$type = (string) ( $args['template_type'] ?? 'wp_template' );
		if ( ! $styles && ( ! in_array( $type, [ 'wp_template', 'wp_template_part' ], true ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,150}$/D', (string) ( $args['slug'] ?? '' ) ) ) ) return self::error( 'invalid_fields', 'Provide an existing template slug and wp_template/wp_template_part type.' );
		$plan = $chat_id ? VibeWP_Store::instance()->get_plan( $chat_id ) : null;
		// Область этапа здесь не блокирует: заметку о выходе за неё даёт агентский
		// гейт (scope_advisory), а жёсткий пол — права ниже и KernelGuard.
		$write = str_starts_with( $op, 'update_' );
		if ( $write && ( VibeWP_Sandbox::chat_wants_sandbox( $chat_id ) || ( $plan && VibeWP_Plan::awaitingApproval( $plan ) ) ) ) return self::error( 'native_live_only', 'Native theme changes cannot write through preview, a sandbox, or an unapproved plan.' );
		if ( ! $write ) return $this->read( $styles, $args );
		if ( $chat_id <= 0 || ! preg_match( '/^[a-f0-9]{64}$/D', (string) ( $args['expected_hash'] ?? '' ) ) ) return self::error( 'state_hash_required', 'A chat request and expected_hash from a fresh read are required.' );

		// Serialize native writes to the same object, including creation of an override.
		$lock = 'vibecodewp_native_' . hash( 'sha256', self::target( $args ) );
		if ( ! add_option( $lock, time(), '', false ) ) return self::error( 'native_write_pending', 'Another write to this native object is pending. Inspect it before trying again.' );
		try {
			$before = $this->read( $styles, $args );
			if ( empty( $before['ok'] ) ) return $before;
			if ( ! hash_equals( $before['state_hash'], $args['expected_hash'] ) ) return self::error( 'state_conflict', 'The native object changed since it was read. No write performed.' );
			return $styles ? $this->write_styles( $args, $before, $chat_id ) : $this->write_template( $args, $before, $chat_id );
		} finally {
			delete_option( $lock );
		}
	}

	private function read( bool $styles, array $args ): array {
		if ( $styles ) {
			$theme = self::request( 'GET', 'global-styles/themes/' . rawurlencode( get_stylesheet() ) );
			if ( is_wp_error( $theme ) ) return self::error( $theme->get_error_code(), $theme->get_error_message() );
			$post = WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), false );
			$state = empty( $post['post_content'] ) ? [] : json_decode( $post['post_content'], true );
			if ( ! is_array( $state ) ) return self::error( 'invalid_stored_styles', 'Existing global styles are not valid JSON.' );
			$state = [ 'settings' => $state['settings'] ?? [], 'styles' => $state['styles'] ?? [] ];
			$id = (int) ( $post['ID'] ?? 0 );
			if ( $id && ! current_user_can( 'edit_post', $id ) ) return self::error( 'forbidden', 'Cannot access this global style record.' );
			return [ 'ok' => true, 'changed' => false, 'post_id' => $id, 'state' => $state, 'effective' => WP_Theme_JSON_Resolver::get_merged_data()->get_raw_data(),
				'state_hash' => hash( 'sha256', wp_json_encode( [ get_stylesheet(), $id, $state ] ) ), 'targets' => [ self::target( $args ) ],
				'edit_url' => admin_url( 'site-editor.php' ) ];
		}
		$type = (string) ( $args['template_type'] ?? 'wp_template' );
		$base = 'wp_template_part' === $type ? 'template-parts' : 'templates';
		$id = get_stylesheet() . '//' . $args['slug'];
		$data = self::request( 'GET', $base . '/' . $id, [ 'context' => 'edit' ] );
		if ( is_wp_error( $data ) ) return self::error( $data->get_error_code(), $data->get_error_message() );
		$content = (string) ( $data['content']['raw'] ?? '' );
		if ( strlen( $content ) > 100000 ) return self::error( 'content_too_large', 'This template exceeds the bounded edit limit.' );
		$state = [ 'content' => $content, 'title' => $data['title']['raw'] ?? '', 'source' => $data['source'] ?? '',
			'type' => $type, 'slug' => $args['slug'], 'theme' => $data['theme'] ?? get_stylesheet(), 'area' => $data['area'] ?? '' ];
		return [ 'ok' => true, 'changed' => false, 'state' => $state, 'post_id' => (int) ( $data['wp_id'] ?? 0 ),
			'state_hash' => hash( 'sha256', wp_json_encode( [ $state, $data['wp_id'] ?? 0 ] ) ), 'targets' => [ self::target( $args ) ],
			'edit_url' => add_query_arg( [ 'postId' => $id, 'postType' => $type ], admin_url( 'site-editor.php' ) ) ];
	}

	/**
	 * Короткие фрагменты непрошедших блоков SEARCH — чтобы модель чинила конкретную
	 * строку, а не угадывала причину. Без них отказ был однотипной фразой, и агент
	 * тратил повторы на догадки (ручной тест 8095: 3 шага из 15 на footer).
	 *
	 * @return array<int,array{error:string,line:int,search_head:string}>
	 */
	private static function diff_failure_details( array $failed ): array {
		$out = array();
		foreach ( array_slice( $failed, 0, 3 ) as $f ) {
			if ( ! is_array( $f ) ) { continue; }
			$search = trim( (string) ( $f['search'] ?? '' ) );
			if ( '' === $search ) { continue; }
			$out[] = array(
				'error'     => (string) ( $f['error'] ?? 'SEARCH block did not match the current content' ),
				'line'        => (int) ( $f['line'] ?? 0 ),
				'score'       => round( (float) ( $f['score'] ?? 0 ), 3 ),
				'search_head' => mb_substr( preg_replace( '/\s+/u', ' ', $search ), 0, 160 ),
			);
		}
		return $out;
	}

	private function write_template( array $args, array $before, int $chat_id ): array {
		$diff = (string) ( $args['diff'] ?? '' );
		if ( strlen( $diff ) > 200000 || '' === trim( $diff ) ) return self::error( 'invalid_fields', 'A bounded SEARCH/REPLACE diff is required.' );
		$patched = VibeWP_Diff::apply( $before['state']['content'], $diff, 1.0 );
		if ( empty( $patched['success'] ) || ! empty( $patched['failed'] ) ) {
			$err         = self::error(
				'diff_error',
				( (string) ( $patched['error'] ?? '' ) ) ?: 'Every template patch must match; no partial patch was written.',
				'Template patches match line by line with no fuzzy tolerance. Re-read the template with wp_action op=get_template and rebuild SEARCH from that exact content; a fragment copied from an older read or re-indented by the editor is the usual cause. Do not retry the same diff.'
			);
			$err['failed'] = self::diff_failure_details( (array) ( $patched['failed'] ?? array() ) );
			return $err;
		}
		$content = $patched['content'];
		if ( strlen( $content ) > 100000 || preg_match( '/<\?(?:php|=)|<script\b|\bon\w+\s*=|javascript\s*:/i', $content ) ) return self::error( 'executable_content', 'Template content must be bounded HTML/blocks, without executable code.' );
		$checked = $this->checked_content( $content, 'post_content' );
		if ( is_wp_error( $checked ) ) return $this->content_error_result( $checked );
		if ( function_exists( 'filter_block_content' ) && filter_block_content( $content, 'post', [] ) !== $content ) return self::error( 'content_sanitized', 'Block attributes would be sanitized. Use valid native block attributes.' );
		if ( $content === $before['state']['content'] ) return [ 'code' => 'no_change' ] + $before;
		$bid = $this->backup( $args, $before, $chat_id );
		if ( ! $bid ) return self::error( 'backup_failed', 'Could not record the native object before editing.' );
		$base = 'wp_template_part' === ( $args['template_type'] ?? '' ) ? 'template-parts' : 'templates';
		$result = self::request( 'POST', $base . '/' . get_stylesheet() . '//' . $args['slug'], [ 'content' => $content ] );
		$after = $this->read( false, $args );
		return $this->finish( $args, $before, $after, $bid, $result, ( $after['state']['content'] ?? null ) === $content );
	}

	/** Only structured design values are writable; no arbitrary CSS or resource URLs. */
	private static function safe_style_value( $value, int $depth = 0 ): bool {
		if ( $depth > 8 ) return false;
		if ( is_array( $value ) ) {
			if ( count( $value ) > 100 ) return false;
			foreach ( $value as $key => $part ) {
				if ( in_array( (string) $key, [ 'css', 'url', 'src', 'fontFace', 'backgroundImage', '__proto__', 'constructor' ], true ) || ! self::safe_style_value( $part, $depth + 1 ) ) return false;
			}
			return true;
		}
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) return true;
		if ( ! is_string( $value ) || strlen( $value ) > 500 ) return false;
		$normalized = preg_replace( '~/\*.*?\*/~s', '', $value );
		return ! preg_match( '/[<>;{}\\\\]|@|url\s*\(|expression\s*\(|(?:java|vb)script:|https?:|data:/i', $normalized );
	}

	/** Группы theme.json, доступные под `styles`. */
	private const STYLE_GROUPS = [ 'color', 'typography', 'spacing', 'border' ];

	/** Листья, которым разрешено структурное значение (карта/список), а не скаляр. */
	private const STYLE_GROUP_LEAVES = [ 'palette', 'fontSizes', 'color', 'typography', 'spacing', 'border', 'elements', 'padding', 'margin', 'radius' ];

	/**
	 * Почему путь структурированного дизайна недопустим ('' — допустим).
	 *
	 * Раньше был bool и один отказ на весь батч: модель, приславшая пять путей, получала
	 * «unsupported» без указания виновника, угадывала заново и сжигала шаги (ручной тест
	 * 8095: 3 шага из 15 на update_global_styles при валидных `styles.color` и
	 * `styles.elements.heading.typography`). Поэтому отказ теперь именованный: путь +
	 * причина + поддерживаемая форма.
	 */
	private static function style_path_error( array $path ): string {
		if ( ! $path ) {
			return 'path must name a style, e.g. styles.color.background';
		}
		if ( count( $path ) > 8 ) {
			return 'path is too deep (max 8 segments)';
		}
		foreach ( $path as $part ) {
			if ( ! is_string( $part ) || ! preg_match( '~^[a-zA-Z0-9_/-]+$~D', $part ) ) {
				return 'path segment "' . (string) $part . '" is not a plain key';
			}
		}
		if ( array_intersect( $path, [ 'css', 'backgroundImage', 'fontFace', 'src', 'url' ] ) ) {
			return 'CSS rules and resource URLs are not writable';
		}
		$root = $path[0];
		$rest = array_slice( $path, 1 );
		if ( 'settings' === $root ) {
			return 2 === count( $rest ) && in_array( implode( '.', $rest ), [ 'color.palette', 'typography.fontSizes' ], true )
				? '' : 'under settings only color.palette and typography.fontSizes are writable';
		}
		if ( 'styles' !== $root ) {
			return 'first segment must be "styles" or "settings"';
		}
		if ( ! $rest ) {
			return 'add a style group, e.g. styles.color';
		}
		if ( 'elements' === $rest[0] ) {
			return count( $rest ) >= 2 ? '' : 'add an element name, e.g. styles.elements.heading';
		}
		if ( 'blocks' === $rest[0] ) {
			if ( count( $rest ) < 3 ) {
				return 'use styles.blocks.<registered block>.<group>…';
			}
			if ( ! WP_Block_Type_Registry::get_instance()->is_registered( $rest[1] ) ) {
				return 'block "' . (string) $rest[1] . '" is not registered';
			}
			return in_array( $rest[2], self::STYLE_GROUPS, true ) ? '' : 'after the block name use color, typography, spacing or border';
		}
		return in_array( $rest[0], self::STYLE_GROUPS, true ) ? '' : 'style groups: color, typography, spacing, border, elements, blocks';
	}

	/** Принимает ли лист карты/список, а не скаляр. */
	private static function style_leaf_is_group( array $path ): bool {
		return in_array( (string) end( $path ), self::STYLE_GROUP_LEAVES, true ) || 'settings' === (string) $path[0];
	}

	/** Одна строка о поддерживаемых формах пути. */
	private static function style_path_hint(): string {
		return 'Supported: styles.color.*, styles.typography.*, styles.spacing.*, styles.border.*, styles.elements.<name>.*, styles.blocks.<block>.*, settings.color.palette, settings.typography.fontSizes — structured values only, no CSS or URLs.';
	}

	/** Человекочитаемое перечисление отклонённых изменений. */
	private static function rejected_note( array $rejected ): string {
		$parts = array();
		foreach ( array_slice( $rejected, 0, 6 ) as $r ) {
			$parts[] = (string) $r['path'] . ': ' . (string) $r['reason'];
		}
		return $parts ? 'Rejected — ' . implode( '; ', $parts ) . '.' : '';
	}

	/**
	 * Записывает значение по пути в дереве массивов.
	 *
	 * Возвращает копию узла; при пересечении со скаляром выставляет $bad и
	 * возвращает узел нетронутым вызывающей стороной (она отклонит этот путь).
	 */
	private static function style_path_set( array $node, array $path, $value, string &$bad ): array {
		$key = array_shift( $path );
		if ( $path ) {
			if ( isset( $node[ $key ] ) && ! is_array( $node[ $key ] ) ) {
				$bad = 'the path crosses a scalar value';
				return $node;
			}
			$child   = self::style_path_set( is_array( $node[ $key ] ?? null ) ? $node[ $key ] : [], $path, $value, $bad );
			$node[ $key ] = $child;
			return $node;
		}
		if ( null === $value ) {
			unset( $node[ $key ] );
		} else {
			$node[ $key ] = $value;
		}
		return $node;
	}

	/**
	 * Применяет принятые изменения поодиночке: путь, идущий через скаляр, отклоняется
	 * сам, а не роняет весь батч.
	 *
	 * @param array[] $accepted список ['path'=>string[], 'value'=>mixed]
	 */
	private function apply_style_changes( array $config, array $accepted, array &$rejected ): array {
		foreach ( $accepted as $change ) {
			$bad   = '';
			$trial = self::style_path_set( $config, array_values( (array) $change['path'] ), $change['value'], $bad );
			if ( '' !== $bad ) {
				$rejected[] = [ 'path' => implode( '.', array_values( (array) $change['path'] ) ), 'reason' => $bad ];
				continue;
			}
			$config = $trial;
		}
		return $config;
	}

	private function write_styles( array $args, array $before, int $chat_id ): array {
		$changes = $args['changes'] ?? null;
		if ( ! is_array( $changes ) || ! $changes || count( $changes ) > 50 ) return self::error( 'invalid_fields', 'Provide 1–50 typed path/value changes.' );
		$accepted = array();
		$rejected = array();
		foreach ( $changes as $change ) {
			$path  = is_array( $change ) && is_array( $change['path'] ?? null ) ? array_values( $change['path'] ) : array();
			$label = $path ? implode( '.', $path ) : wp_json_encode( $change );
			if ( ! is_array( $change ) || ! $path || ! array_key_exists( 'value', $change ) || array_diff( array_keys( $change ), [ 'path', 'value' ] ) ) {
				$rejected[] = [ 'path' => $label, 'reason' => 'expected exactly {path, value}' ];
				continue;
			}
			$why = self::style_path_error( $path );
			if ( '' !== $why ) {
				$rejected[] = [ 'path' => $label, 'reason' => $why ];
				continue;
			}
			if ( ! self::safe_style_value( $change['value'] ) ) {
				$rejected[] = [ 'path' => $label, 'reason' => 'value must be a structured design value (no CSS, resource URLs or scripts)' ];
				continue;
			}
			if ( is_array( $change['value'] ) && ! self::style_leaf_is_group( $path ) ) {
				$rejected[] = [ 'path' => $label, 'reason' => 'this leaf requires a scalar value' ];
				continue;
			}
			$accepted[] = [ 'path' => $path, 'value' => $change['value'] ];
		}
		if ( ! $accepted ) {
			return self::error( 'invalid_style', 'No supported style change in the request. ' . self::rejected_note( $rejected ), self::style_path_hint() );
		}
		$config   = $this->apply_style_changes( $before['state'], $accepted, $rejected );
		$schema   = new WP_Theme_JSON( [ 'version' => WP_Theme_JSON::LATEST_SCHEMA ] + $config, 'custom' );
		$sanitized = $schema->get_raw_data();
		// Значение, которое WordPress санифицировал иначе, не должно валить остальные
		// правки: оно отдельно возвращается модели как «не поддержано».
		$survived = array();
		foreach ( $accepted as $change ) {
			$actual = $sanitized;
			foreach ( $change['path'] as $part ) {
				$actual = is_array( $actual ) ? ( $actual[ $part ] ?? null ) : null;
			}
			if ( $actual === $change['value'] ) {
				$survived[] = $change;
			} else {
				$rejected[] = [ 'path' => implode( '.', $change['path'] ), 'reason' => 'WordPress sanitization dropped or altered this value' ];
			}
		}
		if ( ! $survived ) {
			return self::error( 'invalid_style', 'WordPress does not support any of the requested style values. ' . self::rejected_note( $rejected ), self::style_path_hint() );
		}
		if ( count( $survived ) !== count( $accepted ) ) {
			// записываем только выжившее, иначе честный read-back не сойдётся
			$extra  = array();
			$config = $this->apply_style_changes( $before['state'], $survived, $extra );
			$rejected = array_merge( $rejected, $extra );
		}
		if ( $config === $before['state'] ) return [ 'code' => 'no_change' ] + $before;
		$bid = $this->backup( $args, $before, $chat_id );
		if ( ! $bid ) return self::error( 'backup_failed', 'Could not record global styles before editing.' );
		$id = (int) $before['post_id'];
		if ( ! $id ) {
			// Core's global-style controller updates only existing user records.
			$post = WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), true );
			$id = (int) ( $post['ID'] ?? 0 );
		}
		$result = $id ? self::request( 'POST', 'global-styles/' . $id, [ 'styles' => (object) $config['styles'], 'settings' => (object) $config['settings'] ] ) : new WP_Error( 'create_failed', 'Could not create the native style record.' );
		self::clear_caches();
		$after = $this->read( true, $args );
		$done  = $this->finish( $args, $before, $after, $bid, $result, ( $after['state'] ?? null ) === $config );
		if ( $rejected ) {
			$done['rejected'] = array_values( $rejected );
			$done['note']     = trim( self::rejected_note( $rejected ) . ' ' . self::style_path_hint() );
		}
		return $done;
	}

	private static function snapshot( array $args, array $read ): array {
		$post = ! empty( $read['post_id'] ) ? get_post( $read['post_id'] ) : null;
		$out = [ 'target' => self::target( $args ), 'theme' => get_stylesheet(), 'args' => array_intersect_key( $args, array_flip( [ 'op', 'slug', 'template_type' ] ) ),
			'post_id' => $post ? $post->ID : 0, 'exists' => (bool) $post, 'state' => $read['state'] ?? [] ];
		if ( $post ) {
			$out['post'] = array_intersect_key( (array) $post, array_flip( [ 'post_type', 'post_name', 'post_content', 'post_title', 'post_excerpt', 'post_status' ] ) );
			$out['terms'] = [];
			foreach ( [ 'wp_theme', 'wp_template_part_area' ] as $tax ) {
				if ( is_object_in_taxonomy( $post->post_type, $tax ) ) $out['terms'][ $tax ] = wp_get_object_terms( $post->ID, $tax, [ 'fields' => 'names' ] );
			}
			$out['origin'] = get_post_meta( $post->ID, 'origin', true );
		}
		return $out;
	}

	private function backup( array $args, array $before, int $chat_id ): int {
		return VibeWP_Store::instance()->add_backup( $chat_id, 'native:' . self::target( $args ), wp_json_encode( self::snapshot( $args, $before ) ), 'native_edit' );
	}

	private function finish( array $args, array $before, array $after, int $bid, $result, bool $matches ): array {
		$recorded = VibeWP_Store::instance()->record_backup_result( $bid, wp_json_encode( self::snapshot( $args, $after ) ) );
		$changed = empty( $after['ok'] ) || $before['state_hash'] !== $after['state_hash'];
		$ok = ! is_wp_error( $result ) && ! empty( $after['ok'] ) && $matches && $recorded;
		return [ 'ok' => $ok, 'changed' => $changed, 'backup_id' => $bid, 'code' => $ok ? 'updated' : 'write_mismatch',
			'error' => $ok ? '' : VibeWP_I18n::t( 'svc.nativeError' ),
						'detail' => $ok ? '' : ( is_wp_error( $result ) ? $result->get_error_message() : 'The saved native object differs from the requested result; inspect read-back and undo.' ) ] + $after;
	}

	private static function clear_caches(): void {
		if ( method_exists( 'WP_Theme_JSON_Resolver', 'clean_cached_data' ) ) WP_Theme_JSON_Resolver::clean_cached_data();
		if ( function_exists( 'wp_clean_theme_json_cache' ) ) wp_clean_theme_json_cache();
	}

	/** Undo/redo only recorded native objects; never interpret a backup as a file path. */
	public static function restore( array $backup, string $field ): bool {
		if ( ! in_array( $field, [ 'original_content', 'edited_content' ], true ) || ! current_user_can( 'edit_theme_options' ) ) return false;
		$state = json_decode( (string) ( $backup[ $field ] ?? '' ), true );
		$other = json_decode( (string) ( $backup[ 'original_content' === $field ? 'edited_content' : 'original_content' ] ?? '' ), true );
		if ( ! is_array( $state ) || ( $state['theme'] ?? '' ) !== get_stylesheet() || 'native:' . ( $state['target'] ?? '' ) !== $backup['file_path'] ) return false;
		$args = $state['args'];
		$is_styles = str_contains( (string) $args['op'], 'global_styles' );
		$service = new self();
		$current = $service->read( $is_styles, $args );
		if ( empty( $current['ok'] ) ) return false;
		$id = (int) $current['post_id'];
		if ( empty( $state['exists'] ) ) {
			if ( ! $id ) return true;
			if ( $id !== (int) ( $other['post_id'] ?? 0 ) || ! current_user_can( 'delete_post', $id ) ) return false;
			$ok = (bool) wp_delete_post( $id, true );
			self::clear_caches();
			return $ok;
		}
		$post = $state['post'] ?? [];
		if ( ! in_array( $post['post_type'] ?? '', [ 'wp_template', 'wp_template_part', 'wp_global_styles' ], true ) ) return false;
		// Откат к «переопределение существовало» при уже удалённом объекте не должен
		// воссоздавать его: цепочка из двух записей на одну цель (сначала создание,
		// потом правка) при обратном порядке отката иначе возвращает ровно то, от чего
		// пользователь избавляется, а строку помечает «откачено» (8095: хидер остался
		// правленым после отката всех четырёх задач).
		if ( ! $id && 'original_content' === $field ) return false;
		if ( $id && ! current_user_can( 'edit_post', $id ) ) return false;
		$post['tax_input'] = $state['terms'] ?? [];
		$post['meta_input'] = [ 'origin' => $state['origin'] ?? '' ];
		$result = $id ? wp_update_post( wp_slash( [ 'ID' => $id ] + $post ), true ) : wp_insert_post( wp_slash( $post ), true );
		if ( is_wp_error( $result ) || ! $result ) return false;
		self::clear_caches();
		$read = $service->read( $is_styles, $args );
		if ( empty( $read['ok'] ) || $read['state'] !== $state['state'] ) return false;
		// Recreated records receive a new ID. Refresh the receipt for subsequent undo.
		if ( 'edited_content' === $field ) VibeWP_Store::instance()->record_backup_result( (int) $backup['id'], wp_json_encode( self::snapshot( $args, $read ) ) );
		return true;
	}
}
