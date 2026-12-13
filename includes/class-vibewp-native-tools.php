<?php
/** Shared bounded WordPress operations; no subprocess or theme-file writes. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

trait VibeWP_Native_Tools {
	public function wp_context(): array {
		$active_theme = wp_get_theme();
		$plugins      = get_option( 'active_plugins', [] );
		$all_plugins  = function_exists( 'get_plugins' ) ? get_plugins() : [];
		$active_names = [];
		foreach ( $plugins as $p ) {
			$active_names[] = [ 'file' => $p, 'name' => $all_plugins[$p]['Name'] ?? $p ];
		}
		$themes = [];
		foreach ( wp_get_themes() as $slug => $t ) {
			$themes[] = [ 'slug' => $slug, 'name' => $t->get( 'Name' ) ];
		}
		return [
			'ok'             => true,
			'wp_version'     => get_bloginfo( 'version' ),
			'site_url'       => home_url( '/' ),
			'active_theme'   => [
				'slug'    => $active_theme->get_stylesheet(),
				'name'    => $active_theme->get( 'Name' ),
				'folder'  => 'wp-content/themes/' . $active_theme->get_stylesheet(),
			],
			'themes'         => $themes,
			'active_plugins' => $active_names,
			'php_version'    => PHP_VERSION,
			'uploads_dir'    => str_replace( $this->wp_root, '', wp_get_upload_dir()['basedir'] ),
		];
	}

	/* ---------- wp_action ---------- */

	/**
	 * wp_action: безопасные WP-API операции БЕЗ исполнения произвольного кода.
	 *
	 * Замена wp_exec там, где shell-исполнение недоступно (Lite-редакция или хостинг
	 * с exec в disable_functions): вместо «выполни любой PHP» агент выбирает операцию
	 * из белого списка, каждая исполняется in-request через штатные функции WordPress.
	 * Это то, что проходит модерацию WP.org: никакого eval/exec, только явные операции.
	 *
	 * @param array $args { op: string, ...параметры операции }
	 */
	public function wp_action( array $args, int $chat_id = 0 ): array {
		$op = strtolower( trim( (string) ( $args['op'] ?? '' ) ) );
		$result = $this->wp_action_dispatch( $op, $args, $chat_id );
		return $result + [ 'action' => $op, 'changed' => false, 'targets' => self::wp_action_targets( $args ) ];
	}

	public static function wp_action_is_mutating( string $op ): bool {
		return ! ( self::native_operations()[ strtolower( trim( $op ) ) ]['read'] ?? false );
	}

	/** The same descriptors drive schema, dispatch, and mutation accounting. */
	public static function native_operations(): array {
		return [
			'flush_rewrites' => [ 'read' => false ],
			'get_option' => [ 'read' => true ], 'update_option' => [ 'read' => false ], 'delete_option' => [ 'read' => false ],
			'set_transient' => [ 'read' => false ], 'delete_transient' => [ 'read' => false ],
			'create_post' => [ 'read' => false ], 'get_post' => [ 'read' => true ], 'update_post' => [ 'read' => false ], 'delete_post' => [ 'read' => false ],
			'term_create' => [ 'read' => false ], 'term_delete' => [ 'read' => false ], 'regenerate_thumbnails' => [ 'read' => false ],
			'list_posts' => [ 'read' => true ],
			// Библиотека медиа: нативные операции WordPress. Нужны, чтобы граница
			// «нет загрузки файлов извне» не превращалась в тупик: пользователь
			// загрузил картинку сам — агент её находит и назначает.
			'list_attachments' => [ 'read' => true ], 'set_site_logo' => [ 'read' => false ], 'set_site_icon' => [ 'read' => false ],
			'get_template' => [ 'read' => true, 'block_theme' => true ], 'update_template' => [ 'read' => false, 'block_theme' => true ],
			'get_global_styles' => [ 'read' => true, 'block_theme' => true ], 'update_global_styles' => [ 'read' => false, 'block_theme' => true ],
		];
	}

	public static function wp_action_parameters(): array {
		$properties = [
			'op' => [ 'type' => 'string', 'enum' => array_values( array_filter( self::wp_action_ops(), [ self::class, 'native_operation_available' ] ) ) ],
			'name' => [ 'type' => 'string', 'description' => 'Option name or term name. Security/credential options are protected.' ],
			'value' => [ 'type' => [ 'string', 'number', 'boolean', 'array', 'object', 'null' ] ],
			'key' => [ 'type' => 'string' ], 'expiration' => [ 'type' => 'integer' ],
			'post_id' => [ 'type' => 'integer', 'minimum' => 1 ],
			'attachment_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Media library item id (an image already uploaded by the user). Find it with list_attachments; never invent it.' ],
			'post_type' => [ 'type' => 'string', 'enum' => [ 'page', 'post' ], 'description' => 'For content creation/discovery only; templates use template_type.' ],
			'post_title' => [ 'type' => 'string' ], 'post_content' => [ 'type' => 'string' ], 'post_excerpt' => [ 'type' => 'string' ],
			'post_name' => [ 'type' => 'string' ], 'post_parent' => [ 'type' => 'integer', 'minimum' => 0 ], 'menu_order' => [ 'type' => 'integer' ],
			'post_status' => [ 'type' => 'string', 'enum' => [ 'draft', 'pending', 'private', 'publish' ], 'description' => 'Default draft; publish only when requested.' ],
			'force' => [ 'type' => 'boolean' ], 'slug' => [ 'type' => 'string', 'description' => 'Term slug, or existing active-theme template slug such as home.' ],
			'description' => [ 'type' => 'string' ], 'taxonomy' => [ 'type' => 'string' ], 'term_id' => [ 'type' => 'integer' ],
			'limit' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 50 ], 'page' => [ 'type' => 'integer', 'minimum' => 1 ], 'search' => [ 'type' => 'string' ],
			'mime_type' => [ 'type' => 'string', 'description' => 'list_attachments only: filter by MIME type, e.g. image/png or image.' ],
		];
		if ( self::native_operation_available( 'get_template' ) ) {
			$properties += [
				'template_type' => [ 'type' => 'string', 'enum' => [ 'wp_template', 'wp_template_part' ] ],
				'expected_hash' => [ 'type' => 'string', 'description' => 'Required for native theme writes: state_hash from a fresh get_template/get_global_styles.' ],
				'diff' => [ 'type' => 'string', 'description' => 'update_template: exact SEARCH/REPLACE blocks against effective content. Creates a native DB override when the source is a theme file.' ],
				'changes' => [ 'type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => [ 'type' => 'object', 'properties' => [
					'path' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'Global style path, e.g. [styles,blocks,core/table,border,color]. Settings: color.palette or typography.fontSizes.' ],
					'value' => [ 'type' => [ 'string', 'number', 'boolean', 'array', 'object', 'null' ], 'description' => 'Structured style value; null removes this override. No arbitrary CSS or URLs.' ],
				], 'required' => [ 'path', 'value' ], 'additionalProperties' => false ] ],
			];
		}
		return [ 'type' => 'object', 'properties' => $properties, 'required' => [ 'op' ], 'additionalProperties' => false ];
	}

	public static function native_operation_available( string $op ): bool {
		$descriptor = self::native_operations()[ $op ] ?? null;
		if ( ! $descriptor ) return false;
		if ( empty( $descriptor['block_theme'] ) ) return true;
		return function_exists( 'wp_is_block_theme' ) && wp_is_block_theme()
			&& function_exists( 'get_block_template' ) && class_exists( 'WP_REST_Templates_Controller' )
			&& class_exists( 'WP_REST_Global_Styles_Controller' );
	}

	public static function wp_action_targets( array $args ): array {
		$op = strtolower( trim( (string) ( $args['op'] ?? '' ) ) );
		if ( in_array( $op, [ 'get_post', 'update_post', 'delete_post' ], true ) ) {
			return [ 'post:' . absint( $args['post_id'] ?? 0 ) ];
		}
		if ( in_array( $op, [ 'create_post', 'list_posts' ], true ) ) {
			return [ 'site:' . ( 'page' === ( $args['post_type'] ?? 'page' ) ? 'pages' : 'posts' ) ];
		}
		if ( 'list_attachments' === $op ) {
			return [ 'site:media' ];
		}
		if ( 'set_site_logo' === $op ) {
			return [ 'theme:' . get_stylesheet() . '//custom-logo' ];
		}
		if ( 'set_site_icon' === $op ) {
			return [ 'option:site_icon' ];
		}
		if ( in_array( $op, [ 'get_template', 'update_template' ], true ) ) {
			return [ ( 'wp_template_part' === ( $args['template_type'] ?? '' ) ? 'template-part:' : 'template:' ) . get_stylesheet() . '//' . (string) ( $args['slug'] ?? '' ) ];
		}
		if ( in_array( $op, [ 'get_global_styles', 'update_global_styles' ], true ) ) return [ 'global-styles:' . get_stylesheet() ];
		if ( str_ends_with( $op, '_option' ) ) return [ 'option:' . (string) ( $args['name'] ?? '' ) ];
		if ( str_ends_with( $op, '_transient' ) ) return [ 'transient:' . (string) ( $args['key'] ?? '' ) ];
		if ( str_starts_with( $op, 'term_' ) ) return [ 'taxonomy:' . (string) ( $args['taxonomy'] ?? '' ) ];
		return [ 'site:' . $op ];
	}

	private function wp_action_dispatch( string $op, array $args, int $chat_id ): array {
		if ( '' === $op ) {
			return [ 'ok' => false, 'code' => 'missing_op', 'error' => 'Не указана операция (op).', 'next_action' => 'Допустимые op: ' . implode( ', ', self::wp_action_ops() ) . '.' ];
		}
		// Песочница не изолирует WP-API операции: клон SQLite перехватывает файлы и
		// записи wp_exec/post_edit, а update_option/term_* били бы в боевую БД даже
		// из «изолированного» чата. Поэтому в песочнице wp_action запрещён целиком.
		if ( VibeWP_Sandbox::enabled_for_chat( $chat_id ) ) {
			return [
				'ok'          => false,
				'code'        => 'sandbox_no_db_isolation',
				'error'       => 'Чат в песочнице, а wp_action меняет боевую БД (WP-API операции песочницей не изолируются).',
				'next_action' => 'Для правок в песочнице используй post_edit/fs_*; wp_action доступен только в боевом режиме чата.',
			];
		}
		if ( VibeWP_Sandbox::sandbox_requested_but_gone( $chat_id ) ) {
			return [
				'ok'          => false,
				'code'        => 'sandbox_inactive',
				'error'       => 'Чат переключён в песочницу, но она не активна (истекла или ещё не создана). Изменения в боевом сайте запрещены.',
				'next_action' => 'Пересоздай песочницу (кнопка «Песочница» → «Создать песочницу») или выключи режим песочницы в этом чате, если нужно править бой.',
			];
		}

		if ( ! in_array( $op, self::wp_action_ops(), true ) ) {
			return [ 'ok' => false, 'code' => 'unknown_op', 'error' => 'Unknown WordPress operation.' ];
		}
		// WordPress data APIs do not perform caller authorization themselves.
		if ( ! current_user_can( 'manage_options' ) ) {
			return [ 'ok' => false, 'code' => 'forbidden', 'error' => 'WordPress administration permission is required.' ];
		}
		if ( ! self::native_operation_available( $op ) ) return [ 'ok' => false, 'code' => 'native_api_unavailable', 'error' => 'This operation requires an active block theme and the native WordPress template/style APIs.', 'next_action' => 'Use ordinary page/post editing, or give instructions for the current theme. This is not a Pro subscription requirement.' ];
		$preview = $this->native_preview_error( $op, $args, $chat_id );
		if ( $preview ) return $preview;

		switch ( $op ) {
			case 'list_posts':
				return $this->native_list_posts( $args, $chat_id );
			case 'list_attachments':
				return $this->native_list_attachments( $args );
			case 'set_site_logo':
				return $this->native_set_site_logo( $args, $chat_id );
			case 'set_site_icon':
				return $this->native_set_site_icon( $args, $chat_id );
			case 'get_template':
			case 'update_template':
			case 'get_global_styles':
			case 'update_global_styles':
				return ( new VibeWP_Native_Theme() )->execute( $op, $args, $chat_id );
			case 'create_post':
				// Lite «Предпросмотр»: единственная рабочая поверхность — скрытая
				// тест-страница чата. Новые страницы-копии режем жёстким вето, иначе
				// агент дублирует лендинг (черновик + тест-страница, баг 0.10.55).
				if ( $chat_id > 0 && class_exists( 'VibeWP_Sandbox' ) && VibeWP_Sandbox::preview_mode_for_chat( $chat_id )
					&& 'page' === ( $args['post_type'] ?? 'page' ) ) {
					$pid = VibeWP_Sandbox::preview_page_id( $chat_id );
					return [
						'ok'          => false,
						'code'        => 'preview_no_create',
						'error'       => 'Preview mode: creating new pages is forbidden. The hidden test page already exists (post_id ' . $pid . ').',
						'next_action' => 'Write your content into the test page instead: wp_action op=update_post with post_id ' . $pid . ' and the full post_content, then verify with page_check on its URL.',
					];
				}
				return $this->create_content_post( $args, $chat_id );
			case 'get_post':
			case 'update_post':
				return $this->content_post_action( $op, $args, $chat_id );
			case 'flush_rewrites':
				$before = get_option( 'rewrite_rules' );
				flush_rewrite_rules( ! VibeWP_Edition::is_lite() );
				return [ 'ok' => true, 'changed' => $before !== get_option( 'rewrite_rules' ) ];

			case 'get_option':
				$name = (string) ( $args['name'] ?? '' );
				if ( '' === $name ) {
					return [ 'ok' => false, 'code' => 'missing_name', 'error' => 'Не указано имя опции.' ];
				}
				if ( self::native_sensitive_option( $name ) ) return [ 'ok' => false, 'code' => 'option_protected', 'error' => 'Credentials and internal/security options cannot be read by the agent.' ];
				$missing = new stdClass();
				$value = get_option( $name, $missing );
				$safe = $value === $missing ? null : $this->native_redact_value( $value );
				return [ 'ok' => true, 'name' => $name, 'exists' => $value !== $missing, 'value' => $safe, 'state' => [ 'exists' => $value !== $missing, 'value' => $safe ],
					'state_hash' => hash( 'sha256', wp_json_encode( [ $value !== $missing, $safe ] ) ) ];

			case 'update_option':
			case 'delete_option':
				$name = (string) ( $args['name'] ?? '' );
				if ( '' === $name ) {
					return [ 'ok' => false, 'code' => 'missing_name', 'error' => 'Не указано имя опции.' ];
				}
				if ( self::wp_action_option_protected( $name ) || self::wp_action_option_secret( $name ) ) {
					return [
						'ok'          => false,
						'code'        => 'option_protected',
						'error'       => 'Опция «' . $name . '» защищена: её меняет человек в админке (она управляет активными плагинами/темами, адресом сайта, доступом и ролями пользователей либо хранит ключ/секрет).',
						'next_action' => 'Не пытайся менять эту опцию — такие настройки пользователь меняет сам в админке WordPress.',
					];
				}
				$missing = new stdClass();
				$old = get_option( $name, $missing );
				if ( 'update_option' === $op && ! array_key_exists( 'value', $args ) ) {
					return [ 'ok' => false, 'code' => 'missing_value', 'error' => 'An explicit value is required.' ];
				}
				$expected_before = 'delete_option' === $op ? $missing : sanitize_option( $name, $args['value'] );
				if ( $old === $expected_before || ( $old !== $missing && $expected_before !== $missing && is_scalar( $old ) && is_scalar( $expected_before ) && (string) $old === (string) $expected_before ) ) {
					$safe = $old === $missing ? null : $this->native_redact_value( $old );
					return [ 'ok' => true, 'changed' => false, 'backup_id' => 0, 'code' => 'no_change', 'name' => $name, 'state' => [ 'exists' => $old !== $missing, 'value' => $safe ], 'state_hash' => hash( 'sha256', wp_json_encode( [ $old !== $missing, $safe ] ) ) ];
				}
				$bid = VibeWP_Store::instance()->add_backup( $chat_id, 'option:' . $name, $old === $missing ? null : wp_json_encode( $old ), 'edit' );
				if ( ! $bid ) return [ 'ok' => false, 'changed' => false, 'code' => 'backup_failed', 'error' => 'Could not back up the option before writing.' ];
				$written = 'delete_option' === $op ? delete_option( $name ) : ( $old === $missing ? add_option( $name, $args['value'] ) : update_option( $name, $args['value'] ) );
				$new = get_option( $name, $missing );
				$changed = $old !== $new;
				$expected = 'delete_option' === $op ? $missing : sanitize_option( $name, $args['value'] );
				// WordPress normalizes scalar options to strings after a database read.
				$matches = $new === $expected || ( $new !== $missing && $expected !== $missing && is_scalar( $new ) && is_scalar( $expected ) && (string) $new === (string) $expected );
				$ok = $matches && ( $written || ! $changed );
				$recorded = VibeWP_Store::instance()->record_backup_result( $bid, $new === $missing ? null : wp_json_encode( $new ) );
				$safe = $new === $missing ? null : $this->native_redact_value( $new );
				return [ 'ok' => $ok && $recorded, 'changed' => $changed, 'name' => $name, 'backup_id' => $bid, 'code' => $ok ? ( $changed ? 'updated' : 'no_change' ) : 'write_failed', 'error' => $ok ? '' : 'The stored option does not match the requested value.',
					'state' => [ 'exists' => $new !== $missing, 'value' => $safe ], 'state_hash' => hash( 'sha256', wp_json_encode( [ $new !== $missing, $safe ] ) ) ];

			case 'set_transient':
			case 'delete_transient':
				$key = (string) ( $args['key'] ?? '' );
				if ( '' === $key ) {
					return [ 'ok' => false, 'code' => 'missing_key', 'error' => 'Не указан ключ transient.' ];
				}
				$old = get_transient( $key );
				if ( 'delete_transient' === $op ) {
					$deleted = delete_transient( $key );
					return [ 'ok' => false === get_transient( $key ), 'changed' => $deleted, 'key' => $key ];
				}
				if ( ! array_key_exists( 'value', $args ) ) return [ 'ok' => false, 'code' => 'missing_value', 'error' => 'An explicit value is required.' ];
				$old_timeout = wp_using_ext_object_cache() ? null : get_option( '_transient_timeout_' . $key, null );
				$written = set_transient( $key, $args['value'], max( 0, (int) ( $args['expiration'] ?? 3600 ) ) );
				$new = get_transient( $key );
				$new_timeout = wp_using_ext_object_cache() ? null : get_option( '_transient_timeout_' . $key, null );
				$matches = $new === $args['value'] || ( is_scalar( $new ) && is_scalar( $args['value'] ) && (string) $new === (string) $args['value'] );
				$changed = $old !== $new || $old_timeout !== $new_timeout;
				return [ 'ok' => $matches && ( $written || ! $changed ), 'changed' => $changed, 'key' => $key ];

			case 'delete_post':
				$post_id = (int) ( $args['post_id'] ?? 0 );
				$force   = ! empty( $args['force'] );
				if ( $post_id <= 0 || ! get_post( $post_id ) ) {
					return [ 'ok' => false, 'code' => 'post_not_found', 'error' => 'Запись не найдена: post_id=' . $post_id ];
				}
				if ( ! current_user_can( 'delete_post', $post_id ) ) return [ 'ok' => false, 'code' => 'forbidden', 'error' => 'Cannot delete this post.' ];
				$before = get_post( $post_id )->post_status;
				$r = wp_delete_post( $post_id, $force );
				if ( false === $r || null === $r ) {
					return [ 'ok' => false, 'code' => 'delete_failed', 'error' => 'wp_delete_post не удался для post_id=' . $post_id ];
				}
				return [ 'ok' => true, 'changed' => ! get_post( $post_id ) || $before !== get_post_status( $post_id ), 'action' => 'delete_post', 'post_id' => $post_id, 'force' => $force ];

			case 'term_create':
			case 'term_delete':
				$taxonomy = (string) ( $args['taxonomy'] ?? '' );
				if ( '' === $taxonomy || ! taxonomy_exists( $taxonomy ) ) {
					return [ 'ok' => false, 'code' => 'bad_taxonomy', 'error' => 'Таксономия не существует: ' . $taxonomy ];
				}
				$tax = get_taxonomy( $taxonomy );
				$cap = 'term_delete' === $op ? $tax->cap->delete_terms : $tax->cap->manage_terms;
				if ( ! current_user_can( $cap ) ) return [ 'ok' => false, 'code' => 'forbidden', 'error' => 'Cannot manage this taxonomy.' ];
				if ( 'term_delete' === $op ) {
					$term_id = (int) ( $args['term_id'] ?? 0 );
					$r       = wp_delete_term( $term_id, $taxonomy );
					if ( is_wp_error( $r ) ) {
						return [ 'ok' => false, 'code' => 'term_delete_failed', 'error' => $r->get_error_message() ];
					}
					return [ 'ok' => true === $r, 'changed' => true === $r, 'action' => 'term_delete', 'term_id' => $term_id, 'targets' => [ 'term:' . $taxonomy . ':' . $term_id ], 'code' => true === $r ? 'deleted' : 'term_not_deleted' ];
				}
				$name = (string) ( $args['name'] ?? '' );
				if ( '' === $name ) {
					return [ 'ok' => false, 'code' => 'missing_name', 'error' => 'Не указано имя термина.' ];
				}
				$r = wp_insert_term( $name, $taxonomy, array_filter( [ 'slug' => $args['slug'] ?? null, 'description' => $args['description'] ?? null ] ) );
				if ( is_wp_error( $r ) ) {
					return [ 'ok' => false, 'code' => 'term_create_failed', 'error' => $r->get_error_message() ];
				}
				return [ 'ok' => true, 'changed' => true, 'action' => 'term_create', 'term_id' => (int) $r['term_id'], 'taxonomy' => $taxonomy, 'targets' => [ 'term:' . $taxonomy . ':' . (int) $r['term_id'] ], 'url' => is_wp_error( get_term_link( (int) $r['term_id'], $taxonomy ) ) ? '' : get_term_link( (int) $r['term_id'], $taxonomy ) ];

			case 'regenerate_thumbnails':
				if ( ! current_user_can( 'upload_files' ) ) return [ 'ok' => false, 'code' => 'forbidden', 'error' => 'Media permission is required.' ];
				require_once ABSPATH . 'wp-admin/includes/image.php';
				$limit = min( 50, max( 1, (int) ( $args['limit'] ?? 20 ) ) );
				$ids   = get_posts( [ 'post_type' => 'attachment', 'post_mime_type' => 'image', 'numberposts' => $limit, 'fields' => 'ids', 'post_status' => 'inherit' ] );
				$done  = 0;
				foreach ( $ids as $id ) {
					if ( ! current_user_can( 'edit_post', $id ) ) continue;
					$file = get_attached_file( $id );
					if ( ! $file || ! file_exists( $file ) ) {
						continue;
					}
					$meta = wp_generate_attachment_metadata( $id, $file );
					if ( ! is_wp_error( $meta ) && ! empty( $meta ) && wp_update_attachment_metadata( $id, $meta ) ) $done++;
				}
				return [ 'ok' => true, 'changed' => $done > 0, 'action' => 'regenerate_thumbnails', 'regenerated' => $done ];

			default:
				return [ 'ok' => false, 'code' => 'unknown_op', 'error' => 'Неизвестная операция wp_action: ' . $op, 'next_action' => 'Допустимые op: ' . implode( ', ', self::wp_action_ops() ) . '.' ];
		}
	}

	/** Белый список операций wp_action. */
	public static function wp_action_ops(): array {
		return array_keys( self::native_operations() );
	}

	public static function native_sensitive_option( string $name ): bool {
		return self::wp_action_option_protected( $name ) || (bool) preg_match( '/secret|token|passw|credential|api.?key|private.?key|salt|session|auth|cookie|^cron$/i', $name );
	}

	private function native_redact_value( $value ) {
		if ( is_object( $value ) ) return '[object omitted]';
		if ( is_array( $value ) ) {
			foreach ( $value as $key => &$part ) $part = self::native_sensitive_option( (string) $key ) ? '[redacted]' : $this->native_redact_value( $part );
			unset( $part );
			return $value;
		}
		return is_string( $value ) ? $this->redact_secrets( $value ) : $value;
	}

	private function native_preview_error( string $op, array $args, int $chat_id ): ?array {
		if ( ! self::wp_action_is_mutating( $op ) || ! VibeWP_Sandbox::preview_mode_for_chat( $chat_id ) ) return null;
		if ( in_array( $op, [ 'get_template', 'update_template', 'get_global_styles', 'update_global_styles' ], true ) ) return [ 'ok' => false, 'changed' => false, 'code' => 'native_live_only', 'error' => VibeWP_I18n::t( 'svc.nativePreview' ) ];
		$id = VibeWP_Sandbox::preview_page_id( $chat_id );
		if ( in_array( $op, [ 'update_post', 'post_edit' ], true ) && $id > 0 && $id === (int) ( $args['post_id'] ?? 0 )
			&& ! array_diff( array_keys( $args ), [ 'op', 'post_id', 'post_content', 'post_title', 'post_excerpt', 'diff' ] ) ) return null;
		return [ 'ok' => false, 'changed' => false, 'code' => 'create_post' === $op ? 'preview_no_create' : 'preview_scope',
			'error' => 'Preview mode only permits content edits to its existing hidden test page.',
			'next_action' => 'Use update_post/post_edit on post_id ' . $id . '. Live templates, global styles, settings, status and other posts require the user to leave preview mode.' ];
	}

	private function native_list_posts( array $args, int $chat_id ): array {
		$type = (string) ( $args['post_type'] ?? 'page' );
		if ( ! in_array( $type, [ 'page', 'post' ], true ) ) return [ 'ok' => false, 'code' => 'invalid_type', 'error' => 'Only pages and posts are supported.' ];
		$limit = min( 50, max( 1, (int) ( $args['limit'] ?? 20 ) ) );
		$page = max( 1, (int) ( $args['page'] ?? 1 ) );
		$query = [ 'post_type' => $type, 'post_status' => [ 'publish', 'draft', 'pending', 'private' ], 'posts_per_page' => $limit,
			'paged' => $page, 'orderby' => 'ID', 'order' => 'ASC', 's' => (string) ( $args['search'] ?? '' ) ];
		$plan = $chat_id ? VibeWP_Store::instance()->get_plan( $chat_id ) : null;
		$task = $plan ? VibeWP_Plan::active_task( $plan ) : null;
		if ( $task && ! in_array( 'site:' . ( 'page' === $type ? 'pages' : 'posts' ), $task['scope'], true ) ) {
			$ids = [];
			foreach ( $task['scope'] as $scope ) if ( preg_match( '/^post:([1-9][0-9]*)$/', $scope, $m ) ) $ids[] = (int) $m[1];
			$query['post__in'] = $ids ?: [ 0 ];
		}
		$found = new WP_Query( $query );
		$items = [];
		foreach ( $found->posts as $post ) {
			if ( ! current_user_can( 'read_post', $post->ID ) || ! current_user_can( 'edit_post', $post->ID ) ) continue;
			$items[] = [ 'post_id' => $post->ID, 'post_type' => $post->post_type, 'title' => $post->post_title, 'status' => $post->post_status,
				'url' => get_permalink( $post->ID ), 'edit_url' => get_edit_post_link( $post->ID, 'raw' ) ];
		}
		return [ 'ok' => true, 'changed' => false, 'items' => $items, 'page' => $page, 'has_more' => $page < $found->max_num_pages ];
	}

	/**
	 * Библиотека медиа — только чтение того, что уже загружено на сайте.
	 *
	 * Граница «в Lite нет загрузки файлов извне» не должна превращаться в тупик:
	 * пользователь доносит файл в «Медиафайлы → Добавить новый», а агент находит
	 * его здесь и назначает логотипом или иконкой штатными API WordPress.
	 */
	private function native_list_attachments( array $args ): array {
		$limit = min( 50, max( 1, (int) ( $args['limit'] ?? 20 ) ) );
		$page  = max( 1, (int) ( $args['page'] ?? 1 ) );
		$query = [
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'posts_per_page' => $limit,
			'paged'          => $page,
			'orderby'        => 'ID',
			'order'          => 'DESC',
			's'              => (string) ( $args['search'] ?? '' ),
		];
		$mime = (string) ( $args['mime_type'] ?? '' );
		if ( '' !== $mime ) {
			$query['mime_type'] = $mime;
		}
		$found = new WP_Query( $query );
		$items = [];
		foreach ( $found->posts as $post ) {
			if ( ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}
			$type = (string) get_post_mime_type( $post->ID );
			$full = wp_get_attachment_image_src( $post->ID, 'full' );
			$items[] = [
				'attachment_id' => (int) $post->ID,
				'title'         => (string) get_the_title( $post->ID ),
				'mime_type'     => $type,
				'url'           => (string) wp_get_attachment_url( $post->ID ),
				'width'         => $full ? (int) $full[1] : 0,
				'height'        => $full ? (int) $full[2] : 0,
				'is_image'      => 0 === strpos( $type, 'image/' ),
			];
		}
		return [ 'ok' => true, 'changed' => false, 'items' => $items, 'page' => $page, 'has_more' => $page < (int) $found->max_num_pages ];
	}

	/**
	 * Проверка вложения для логотипа/иконки: существует, это картинка, и её
	 * можно править. Возвращает ошибку массивом или WP_Post.
	 */
	private function native_image_attachment( int $id ) {
		if ( $id <= 0 ) {
			return [ 'ok' => false, 'changed' => false, 'code' => 'missing_attachment', 'error' => 'attachment_id is required.', 'next_action' => 'Найди файл в библиотеке через list_attachments и возьми настоящий id — не выдумывай его.' ];
		}
		$post = get_post( $id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return [ 'ok' => false, 'changed' => false, 'code' => 'attachment_not_found', 'error' => 'No such item in the media library.', 'next_action' => 'Список файлов возьми из list_attachments; если нужной картинки нет — попроси пользователя загрузить её в «Медиафайлы → Добавить новый».' ];
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return [ 'ok' => false, 'changed' => false, 'code' => 'forbidden', 'error' => 'This media item is not editable by the current user.' ];
		}
		$type = (string) get_post_mime_type( $id );
		if ( 0 !== strpos( $type, 'image/' ) ) {
			return [ 'ok' => false, 'changed' => false, 'code' => 'not_an_image', 'error' => 'The media item is ' . $type . ', not an image.' ];
		}
		return $post;
	}

	/** Логотип из уже загруженной картинки: theme mod custom_logo (нативный путь темы). */
	private function native_set_site_logo( array $args, int $chat_id ): array {
		$att = $this->native_image_attachment( (int) ( $args['attachment_id'] ?? 0 ) );
		if ( is_array( $att ) ) {
			return $att;
		}
		$id   = (int) $att->ID;
		$key  = 'theme_mods_' . get_stylesheet();
		$old  = (array) get_theme_mods();
		$was  = (int) ( $old['custom_logo'] ?? 0 );
		$hash = static fn( int $v ): string => hash( 'sha256', wp_json_encode( $v ) );
		if ( $was === $id ) {
			return [ 'ok' => true, 'changed' => false, 'backup_id' => 0, 'code' => 'no_change', 'attachment_id' => $id, 'state' => [ 'custom_logo' => $was, 'url' => (string) wp_get_attachment_image_url( $was, 'full' ) ], 'state_hash' => $hash( $was ) ];
		}
		$bid = VibeWP_Store::instance()->add_backup( $chat_id, $key, wp_json_encode( $old ), 'edit' );
		if ( ! $bid ) {
			return [ 'ok' => false, 'changed' => false, 'code' => 'backup_failed', 'error' => 'Could not back up theme settings before writing; no change performed.' ];
		}
		set_theme_mod( 'custom_logo', $id );
		$now  = (int) get_theme_mod( 'custom_logo', 0 );
		$kept = VibeWP_Store::instance()->record_backup_result( $bid, wp_json_encode( (array) get_theme_mods() ) );
		$ok   = ( $now === $id ) && $kept;
		$out  = [
			'ok'         => $ok,
			'changed'    => $now !== $was,
			'backup_id'  => $bid,
			'code'       => $ok ? 'updated' : 'write_failed',
			'error'      => $ok ? '' : 'The stored custom_logo does not match the requested attachment.',
			'state'      => [ 'custom_logo' => $now, 'url' => $now ? (string) wp_get_attachment_image_url( $now, 'full' ) : '' ],
			'state_hash' => $hash( $now ),
		];
		if ( $ok && ! current_theme_supports( 'custom-logo' ) ) {
			$out['theme_supports_custom_logo'] = false;
			$out['next_action']                = 'Тема не поддерживает custom-logo: значение сохранено, но в шапке оно не появится. Предложи пользователю вставить картинку блоком «Логотип»/«Изображение» в шаблон-чапку header.';
		} elseif ( $ok ) {
			$out['theme_supports_custom_logo'] = true;
		}
		return $out;
	}

	/** Иконка сайта (favicon) из уже загруженной картинки: опция site_icon. */
	private function native_set_site_icon( array $args, int $chat_id ): array {
		if ( self::wp_action_option_protected( 'site_icon' ) ) {
			return [ 'ok' => false, 'changed' => false, 'code' => 'option_protected', 'error' => 'Option site_icon is protected.' ];
		}
		$id  = (int) ( $args['attachment_id'] ?? 0 );
		$was = (int) get_option( 'site_icon', 0 );
		$hash = static fn( int $v ): string => hash( 'sha256', wp_json_encode( $v ) );
		if ( $id > 0 ) {
			$att = $this->native_image_attachment( $id );
			if ( is_array( $att ) ) {
				return $att;
			}
			$id = (int) $att->ID;
		}
		if ( $was === $id ) {
			return [ 'ok' => true, 'changed' => false, 'backup_id' => 0, 'code' => 'no_change', 'attachment_id' => $id, 'state' => [ 'site_icon' => $was ], 'state_hash' => $hash( $was ) ];
		}
		$bid = VibeWP_Store::instance()->add_backup( $chat_id, 'option:site_icon', wp_json_encode( $was ), 'edit' );
		if ( ! $bid ) {
			return [ 'ok' => false, 'changed' => false, 'code' => 'backup_failed', 'error' => 'Could not back up the option before writing; no change performed.' ];
		}
		update_option( 'site_icon', $id );
		$now  = (int) get_option( 'site_icon', 0 );
		$kept = VibeWP_Store::instance()->record_backup_result( $bid, wp_json_encode( $now ) );
		$ok   = ( $now === $id ) && $kept;
		$out  = [
			'ok'         => $ok,
			'changed'    => $now !== $was,
			'backup_id'  => $bid,
			'code'       => $ok ? ( 'updated' ) : 'write_failed',
			'error'      => $ok ? '' : 'The stored site_icon does not match the requested attachment.',
			'state'      => [ 'site_icon' => $now, 'url' => $now ? (string) wp_get_attachment_image_url( $now, 'full' ) : '' ],
			'state_hash' => $hash( $now ),
		];
		if ( $ok && $id > 0 ) {
			$full = wp_get_attachment_image_src( $id, 'full' );
			if ( $full && ( (int) $full[1] < 512 || (int) $full[2] < 512 ) ) {
				$out['warning']    = 'site_icon_small';
				$out['next_action'] = 'Иконка назначена, но ядро ожидает минимум 512×512 px — на части устройств она не появится. Предложи пользователю загрузить версию 512×512.';
			}
		}
		return $out;
	}

	/**
	 * Опции, которые агент менять не должен: активные плагины/темы, адреса сайта, доступ и роли пользователей.
	 * Инцидент #416 (active_plugins → [""]) и инцидент с обнулением siteurl/home.
	 */
	private static function wp_action_option_denylist(): array {
		global $wpdb;
		$prefix = ( isset( $wpdb->prefix ) && '' !== $wpdb->prefix ) ? (string) $wpdb->prefix : 'wp_';
		return [
			// Активные плагины/темы и адреса сайта (целостность ядра).
			'active_plugins', 'active_sitewide_plugins', 'recently_activated_plugins',
			'siteurl', 'home', 'template', 'stylesheet', 'theme_switched',
			// Захват доступа и эскалация привилегий (вектор prompt-инъекции):
			// смена admin email, открытая регистрация, роль по умолчанию, версия БД.
			'admin_email', 'new_admin_email', 'users_can_register', 'default_role',
			'initial_db_version',
			$prefix . 'user_roles',
		];
	}

	/**
	 * Защищена ли опция от записи агентом через wp_action. Помимо точного denylist:
	 * служебный префикс плагина vibecodewp_* (привязка/install_uuid, ToS, замки
	 * создания, KernelGuard — их пишет только внутренний код плагина, не агент) и
	 * любые *user_roles (карта возможностей ролей на любом блоге мультисайта:
	 * wp_user_roles, wp_2_user_roles, …). Fail-closed: неизвестное не пишется.
	 */
	private static function wp_action_option_protected( string $name ): bool {
		if ( str_starts_with( $name, 'vibecodewp_' ) || str_ends_with( $name, 'user_roles' ) ) {
			return true;
		}
		return in_array( $name, self::wp_action_option_denylist(), true );
	}

	/**
	 * Опция-учётные данные: ключи, секреты, соли, токены, пароли (письмо wp.org —
	 * «Improper handling of authentication cookies, keys, and salts»). Запись или
	 * удаление такой опции агентом запрещена, иначе сырое старое значение
	 * попадает в таблицу бэкапов плагина (option:*), а откат может его
	 * перезаписать или стереть. Shield-список намеренно уже read-регулярки
	 * native_sensitive_option(): названия вида «cookie_notice» — это обычные
	 * настройки, агент править их может; ключи AI-коннекторов (api key, secret,
	 * token, salt) — нет. Fail-closed: похожее на секрет имя не пишется.
	 */
	public static function wp_action_option_secret( string $name ): bool {
		// Регулярное выражение живёт в обычном классе: вызов статического метода по
		// имени трейта на PHP 8.3 помечается как deprecated и попадает в debug.log.
		if ( ! class_exists( 'VibeWP_Option_Guard' ) ) {
			require_once __DIR__ . '/class-vibewp-option-guard.php';
		}
		return VibeWP_Option_Guard::is_secret( $name );
	}

	/**
	 * Infrastructure options are written by WordPress itself during any request
	 * (cron locks, transients, plugin context caches). They must never be counted
	 * as an agent-made change: a read-only wp_exec otherwise looks like a write.
	 */
	public static function is_infra_option_name( string $name ): bool {
		foreach ( [ '_transient_', '_site_transient_', 'vibewp_ctx_', '_wp_session_', 'vibewp_sandbox_' ] as $prefix ) {
			if ( 0 === strpos( $name, $prefix ) ) return true;
		}
		return in_array( $name, [ 'cron', 'doing_cron', 'recently_activated' ], true );
	}

	/** Persisted fields shared with the existing post/newpost undo format. */
	private static function content_state( WP_Post $post ): array {
		return [ 'post_type' => $post->post_type, 'title' => $post->post_title, 'content' => $post->post_content,
			'excerpt' => $post->post_excerpt, 'status' => $post->post_status, 'name' => $post->post_name,
			'parent' => (int) $post->post_parent, 'menu_order' => (int) $post->menu_order ];
	}

	private function content_result( WP_Post $post ): array {
		$state = self::content_state( $post );
		$hash = hash( 'sha256', wp_json_encode( $state ) );
		$truncated = [];
		foreach ( [ 'title', 'content', 'excerpt' ] as $field ) {
			if ( strlen( $state[ $field ] ) > 12000 ) {
				$state[ $field ] = mb_strcut( $state[ $field ], 0, 12000, 'UTF-8' );
				$truncated[] = $field;
			}
		}
		return [ 'ok' => true, 'post_id' => $post->ID, 'post_status' => $post->post_status,
			'targets' => [ 'post:' . $post->ID ], 'state' => $state, 'state_hash' => $hash, 'truncated_fields' => $truncated,
			'edit_url' => get_edit_post_link( $post->ID, 'raw' ),
			'url' => 'publish' === $post->post_status ? get_permalink( $post->ID ) : get_preview_post_link( $post->ID ) ]
			+ $this->defects_field( (string) $post->post_content );
	}

	/** Defects are reported only when present; they are read-time evidence, not a refusal. */
	private function defects_field( string $content ): array {
		$defects = $this->content_defects( $content );
		return $defects ? [ 'content_defects' => $defects ] : [];
	}

	/** Validate only content fields; neither edition can use this API as a code runner. */
	private function content_payload( array $args, string $type, bool $create, array &$normalizations = [] ) {
		$normalizations = [];
		$allowed = [ 'op', 'post_id', 'post_type', 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name', 'post_parent', 'menu_order' ];
		if ( array_diff( array_keys( $args ), $allowed ) || ! in_array( $type, [ 'page', 'post' ], true ) ) {
			return new WP_Error( 'invalid_fields', 'Only page/post content fields are supported.' );
		}
		$object = get_post_type_object( $type );
		if ( ! $object || ( $create && ( ! current_user_can( $object->cap->create_posts ) || ! current_user_can( $object->cap->edit_posts ) ) ) ) {
			return new WP_Error( 'forbidden', 'Cannot create this post type.' );
		}
		$fields = [];
		foreach ( [ 'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_name', 'post_parent', 'menu_order' ] as $field ) {
			if ( ! array_key_exists( $field, $args ) ) continue;
			if ( ! is_scalar( $args[ $field ] ) ) return new WP_Error( 'invalid_fields', 'Content fields must be scalar values.' );
			$value = (string) $args[ $field ];
			if ( strlen( $value ) > 100000 ) return new WP_Error( 'content_too_large', 'Each content field is limited to 100000 bytes.' );
			if ( preg_match( '/<\?(?:php|=)|<script\b|\bon\w+\s*=|javascript\s*:/i', $value ) ) {
				return new WP_Error( 'executable_content', 'Executable content is not supported by the bounded content API.' );
			}
			// Mirror WordPress: KSES runs for users without unfiltered_html. Pre-validating
			// with wp_kses_post unconditionally refused <style> even where wp_update_post
			// legitimately stores it, and pushed the agent into raw wp_exec surgery.
			$checked = in_array( $field, [ 'post_content', 'post_excerpt' ], true )
				? ( current_user_can( 'unfiltered_html' ) ? $value : $this->checked_content( $value, $field ) )
				: sanitize_text_field( $value );
			if ( is_wp_error( $checked ) ) return $checked;
			$fields[ $field ] = $checked;
			if ( 'post_content' === $field ) {
				$dead_css = $this->unwrapped_css_block( $fields[ $field ] );
				if ( $dead_css ) {
					return new WP_Error( 'content_css_unwrapped', VibeWP_I18n::t( 'svc.contentCssUnwrapped' ), [
						'field' => $field, 'css' => $dead_css,
						'next_action' => VibeWP_I18n::t( 'svc.contentCssUnwrappedAlternative' ),
					] );
				}
			}
			if ( $fields[ $field ] !== $value ) $normalizations[] = $field;
		}
		if ( $create ) {
			$fields += [ 'post_type' => $type, 'post_status' => 'draft' ];
			if ( '' === trim( (string) ( $fields['post_title'] ?? '' ) ) ) return new WP_Error( 'missing_title', 'A title is required.' );
		}
		if ( isset( $fields['post_status'] ) ) {
			if ( ! in_array( $fields['post_status'], [ 'draft', 'pending', 'private', 'publish' ], true ) ) return new WP_Error( 'invalid_status', 'Unsupported post status.' );
			if ( in_array( $fields['post_status'], [ 'publish', 'private' ], true ) && ! current_user_can( $object->cap->publish_posts ) ) return new WP_Error( 'forbidden', 'Publication permission is required.' );
		}
		if ( isset( $fields['post_name'] ) ) $fields['post_name'] = sanitize_title( $fields['post_name'] );
		if ( isset( $fields['menu_order'] ) ) $fields['menu_order'] = (int) $fields['menu_order'];
		if ( isset( $fields['post_parent'] ) ) {
			$fields['post_parent'] = absint( $fields['post_parent'] );
			$parent = $fields['post_parent'] ? get_post( $fields['post_parent'] ) : null;
			if ( $fields['post_parent'] && ( ! $parent || $parent->post_type !== $type || ! current_user_can( 'edit_post', $parent->ID ) ) ) return new WP_Error( 'invalid_parent', 'The parent must be an editable post of the same type.' );
		}
		return $fields;
	}

	private function content_post_action( string $op, array $args, int $chat_id ): array {
		$id = absint( $args['post_id'] ?? 0 );
		$post = $id ? get_post( $id ) : null;
		if ( ! $post ) return [ 'ok' => false, 'code' => 'post_not_found', 'error' => 'Post not found.' ];
		if ( ! current_user_can( 'get_post' === $op ? 'read_post' : 'edit_post', $id ) ) return [ 'ok' => false, 'code' => 'forbidden', 'error' => 'Cannot access this post.' ];
		if ( 'get_post' === $op ) {
			if ( ! in_array( $post->post_type, [ 'page', 'post' ], true ) ) return [ 'ok' => false, 'code' => 'invalid_type', 'error' => 'Only pages and posts are supported.' ];
			return $this->content_result( $post );
		}
		if ( isset( $args['post_type'] ) && $args['post_type'] !== $post->post_type ) return [ 'ok' => false, 'code' => 'invalid_fields', 'error' => 'Post type cannot be changed.' ];
		$normalizations = [];
		$fields = $this->content_payload( $args, $post->post_type, false, $normalizations );
		if ( is_wp_error( $fields ) ) return $this->content_error_result( $fields );
		if ( ! $fields ) return [ 'ok' => false, 'code' => 'no_fields', 'error' => 'No fields to update.' ];
		$before = self::content_state( $post );
		if ( self::content_matches( $post, $fields ) ) return [ 'ok' => true, 'changed' => false, 'code' => 'no_change', 'backup_id' => 0 ] + $this->content_result( $post );
		$bid = VibeWP_Store::instance()->add_backup( $chat_id, 'post:' . $id, wp_json_encode( $before ), 'post_edit' );
		if ( ! $bid ) return [ 'ok' => false, 'changed' => false, 'code' => 'backup_failed', 'error' => 'Could not record a backup; no write performed.' ];
		$r = wp_update_post( wp_slash( [ 'ID' => $id ] + $fields ), true );
		if ( is_wp_error( $r ) || ! $r ) return [ 'ok' => false, 'code' => 'update_failed', 'error' => is_wp_error( $r ) ? $r->get_error_message() : 'Post update failed.' ];
		clean_post_cache( $id );
		$post = get_post( $id );
		if ( ! $post ) return [ 'ok' => false, 'changed' => true, 'post_id' => $id, 'code' => 'post_disappeared', 'error' => 'The post disappeared during the update; inspect WordPress hooks.' ];
		$after = self::content_state( $post );
		$changed = $before !== $after;
		$recorded = VibeWP_Store::instance()->record_backup_result( $bid, wp_json_encode( $after ) );
		$matches = self::content_matches( $post, $fields ) && $recorded;
		return [ 'ok' => $matches, 'changed' => $changed, 'normalizations' => $normalizations, 'backup_id' => $bid, 'code' => $matches ? ( $changed ? 'updated' : 'no_change' ) : 'write_mismatch', 'error' => $matches ? '' : 'Stored fields differ from the request; inspect the read-back state.' ] + $this->content_result( $post );
	}

	private static function content_matches( WP_Post $post, array $fields ): bool {
		foreach ( $fields as $field => $value ) {
			// WordPress may uniquify a requested slug; report the actual persisted slug.
			if ( 'post_name' === $field ) continue;
			if ( (string) $post->$field !== (string) $value ) return false;
		}
		return true;
	}

	private function replay_creation( array $receipt, array $fields ): array {
		$post = get_post( (int) $receipt['post_id'] );
		if ( ! $post || 'trash' === $post->post_status ) return [ 'ok' => false, 'code' => 'creation_reverted', 'error' => 'This creation was undone; start a new request to create another.' ];
		if ( ! current_user_can( 'edit_post', $post->ID ) ) return [ 'ok' => false, 'code' => 'forbidden', 'error' => 'Cannot access this creation.' ];
		return [ 'ok' => self::content_matches( $post, $fields ), 'changed' => false, 'replayed' => true, 'backup_id' => (int) $receipt['backup_id'] ] + $this->content_result( $post );
	}

	private function create_content_post( array $args, int $chat_id ): array {
		$normalizations = [];
		$fields = $this->content_payload( $args, (string) ( $args['post_type'] ?? 'page' ), true, $normalizations );
		if ( is_wp_error( $fields ) ) return $this->content_error_result( $fields );
		if ( isset( $args['post_id'] ) ) return [ 'ok' => false, 'code' => 'invalid_fields', 'error' => 'Creation cannot specify a post ID.' ];
		$store = VibeWP_Store::instance();
		$request = null;
		// The real user message is stable across ticks and stage transitions.
		foreach ( array_reverse( $store->get_messages( $chat_id ) ) as $row ) {
			if ( 'user' !== $row['role'] ) continue;
			$meta = (array) ( $row['meta'] ?? [] );
			if ( array_intersect( array_keys( array_filter( $meta ) ), [ 'gate_nudge', 'explore_nudge', 'loop_nudge', 'drift_nudge', 'action_nudge', 'stage_nudge', 'reasoning_nudge', 'intent_nudge', 'plan_continue' ] ) ) continue;
			$request = $row;
			break;
		}
		if ( ! $request || ! $chat_id ) return [ 'ok' => false, 'code' => 'request_required', 'error' => 'Creation requires a chat request for safe retry tracking.' ];
		ksort( $fields );
		$key = hash( 'sha256', $chat_id . ':' . $request['id'] . ':' . wp_json_encode( $fields ) );
		$receipt = $request['meta']['content_creations'][ $key ] ?? null;
		if ( $receipt ) return $this->replay_creation( $receipt, $fields );
		// Serialize receipt updates per request, including different creation payloads.
		// An interrupted claim fails closed; completed retries re-read under the claim.
		$lock = 'vibecodewp_create_' . hash( 'sha256', $chat_id . ':' . $request['id'] );
		if ( ! add_option( $lock, [ 'request_id' => (int) $request['id'] ], '', false ) ) return [ 'ok' => false, 'code' => 'creation_in_progress', 'error' => 'A creation attempt is pending. Inspect the site before starting another request.' ];
		$latest = $store->get_message( (int) $request['id'] );
		$receipt = $latest['meta']['content_creations'][ $key ] ?? null;
		if ( $receipt ) {
			delete_option( $lock );
			return $this->replay_creation( $receipt, $fields );
		}
		$bid = $store->add_backup( $chat_id, 'newpost:0', null, 'create' );
		if ( ! $bid ) {
			delete_option( $lock );
			return [ 'ok' => false, 'changed' => false, 'code' => 'backup_failed', 'error' => 'Could not record creation before writing.' ];
		}
		$id = wp_insert_post( wp_slash( $fields + [ 'post_author' => get_current_user_id() ] ), true );
		if ( is_wp_error( $id ) || ! $id ) {
			delete_option( $lock );
			return [ 'ok' => false, 'code' => 'create_failed', 'error' => is_wp_error( $id ) ? $id->get_error_message() : 'Post creation failed.' ];
		}
		clean_post_cache( $id );
		$post = get_post( $id );
		if ( ! $post ) return [ 'ok' => false, 'changed' => true, 'post_id' => $id, 'targets' => [ 'post:' . $id ], 'code' => 'post_disappeared', 'error' => 'The post disappeared during creation; inspect WordPress hooks before retrying.' ];
		$bound = $store->finalize_created_post_backup( $bid, (int) $id, wp_json_encode( self::content_state( $post ) ) );
		if ( ! $bound ) return [ 'ok' => false, 'changed' => true, 'code' => 'backup_failed', 'error' => 'Post created but undo could not be recorded. Do not repeat creation.' ] + $this->content_result( $post );
		$latest = $store->get_message( (int) $request['id'] );
		$receipts = (array) ( $latest['meta']['content_creations'] ?? [] );
		$receipts[ $key ] = [ 'post_id' => (int) $id, 'backup_id' => $bid ];
		$store->merge_message_meta( (int) $request['id'], [ 'content_creations' => $receipts ] );
		$check = $store->get_message( (int) $request['id'] );
		$recorded = isset( $check['meta']['content_creations'][ $key ] );
		if ( $recorded ) delete_option( $lock );
		$matches = self::content_matches( $post, $fields );
		return [ 'ok' => $recorded && $matches, 'changed' => true, 'normalizations' => $normalizations, 'backup_id' => $bid,
			'code' => ! $recorded ? 'receipt_failed' : ( $matches ? 'created' : 'write_mismatch' ),
			'error' => $recorded && $matches ? '' : 'Creation needs inspection; do not repeat it. See the persisted read-back.' ] + $this->content_result( $post );
	}

	protected function native_post_edit( array $args, int $chat_id ): array {
		$post_id = (int) ( $args['post_id'] ?? 0 );
		$diff = (string) ( $args['diff'] ?? '' );
		$preview = $this->native_preview_error( 'post_edit', $args, $chat_id );
		if ( $preview ) return $preview;
		if ( VibeWP_Sandbox::sandbox_requested_but_gone( $chat_id ) ) return [ 'ok' => false, 'changed' => false, 'code' => 'sandbox_inactive', 'error' => 'The requested sandbox is not active.' ];
		if ( $post_id <= 0 || '' === trim( $diff ) ) return [ 'ok' => false, 'changed' => false, 'code' => 'invalid_fields', 'error' => 'A positive post_id and nonempty diff are required.' ];
		$post = get_post( $post_id );
		if ( ! $post ) {
			return [ 'ok' => false, 'error' => 'Запись не найдена: post_id=' . $post_id ];
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) return [ 'ok' => false, 'changed' => false, 'code' => 'forbidden', 'error' => 'Cannot edit this post.' ];
		// Тип записи больше не ограничивается: post_edit правит содержимое любой записи,
		// которую может редактировать текущий пользователь (проверка edit_post выше), через
		// публичный wp_update_post — одинаково в Lite и Pro (guideline 5: в Lite нет
		// локальных функций, запертых редакцией).
		$original  = $post->post_content;
		$threshold = $this->fuzzy_threshold();
		$res       = VibeWP_Diff::apply( $original, $diff, $threshold );

		if ( ! empty( $res['error'] ) ) {
			return [
				'ok'      => false,
				'code'    => 'diff_error',
				'error'   => $res['error'],
				'applied' => 0,
				'failed'  => $res['failed'] ?? [],
			];
		}
		if ( 0 === (int) $res['applied'] ) {
			return [
				'ok'      => false,
				'code'    => 'no_match',
				'error'   => 'No SEARCH/REPLACE block matched post_content #' . $post_id . '. Read the current content with wp_action get_post, then retry with an exact fragment.',
				'applied' => 0,
				'failed'  => $res['failed'],
			];
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) return [ 'ok' => false, 'changed' => false, 'code' => 'forbidden', 'error' => 'Cannot edit this post.' ];
		$dead = $this->dead_css_regression( $original, $res['content'] );
		if ( $dead ) return $dead;
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$checked = $this->checked_content( $res['content'], 'post_content' );
			if ( is_wp_error( $checked ) ) return $this->content_error_result( $checked );
		}
		if ( VibeWP_Edition::is_lite() ) {
			// Валидация поля — типовая (post_content), контекстный тип здесь не играет роли:
			// гейт ниже проверяет права на запись, а не набор типов.
			$checked = $this->content_payload( [ 'post_content' => $res['content'] ], 'post', false );
			if ( is_wp_error( $checked ) ) return $this->content_error_result( $checked );
		}
		$before = self::content_state( $post );
		if ( $res['content'] === $original ) return [ 'ok' => true, 'changed' => false, 'code' => 'no_change', 'applied' => 0 ] + $this->content_result( $post );
		$backup_id = VibeWP_Store::instance()->add_backup( $chat_id, 'post:' . $post_id, wp_json_encode( $before ), 'post_edit' );
		if ( ! $backup_id ) return [ 'ok' => false, 'changed' => false, 'code' => 'backup_failed', 'error' => 'Could not record a backup; no write performed.' ];
		$updated = wp_update_post( wp_slash( [ 'ID' => $post_id, 'post_content' => $res['content'] ] ), true );
		if ( is_wp_error( $updated ) || ! $updated ) return [ 'ok' => false, 'changed' => false, 'code' => 'update_failed', 'error' => is_wp_error( $updated ) ? $updated->get_error_message() : 'Post update failed.' ];
		clean_post_cache( $post_id );
		$stored = get_post( $post_id );
		if ( ! $stored ) return [ 'ok' => false, 'changed' => true, 'code' => 'post_disappeared', 'targets' => [ 'post:' . $post_id ] ];
		$after = self::content_state( $stored );
		$changed = $before !== $after;
		$recorded = VibeWP_Store::instance()->record_backup_result( $backup_id, wp_json_encode( $after ) );
		$matches = $stored->post_content === $res['content'] && $recorded;
		return [ 'ok' => $matches, 'changed' => $changed, 'code' => $matches ? 'updated' : 'write_mismatch',
			'error' => $matches ? '' : VibeWP_I18n::t( 'svc.contentWriteMismatch' ),
			'action' => 'post_edit', 'applied' => (int) $res['applied'], 'failed' => $res['failed'],
			'backup_id' => $backup_id, 'bytes' => strlen( $stored->post_content ),
		] + $this->content_result( $stored );
	}
}
