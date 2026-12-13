<?php
/**
 * Работа с БД VibeWP: CRUD для чатов, сообщений и бэкапов.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-vibewp-file-backups.php';

class VibeWP_Store {
	use VibeWP_File_Backups;

	/**
	 * Заголовок нового чата хранится пустым: он не зависит от языка интерфейса,
	 * а подпись «Новый чат» подставляется при выводе (ui.newChat). Так чат,
	 * созданный в одной локали, остаётся корректно подписан после смены языка.
	 */
	const TITLE_DEFAULT = '';

	/**
	 * Заголовок, которым новые чаты назывались до 0.10.51. Тоже считается
	 * дефолтным и приводится к пустому при чтении — иначе такие чаты остались бы
	 * с русской подписью в нерусской локали.
	 */
	const TITLE_DEFAULT_LEGACY = 'Новый чат';

	/**
	 * Сколько байт снимков «look» (base64) остаётся в истории запроса. Всё, что
	 * старше, заменяется текстовой заглушкой: история растёт на сотни килобайт за
	 * прогон, и шлюз начинает отвечать 502 (инцидент #201, чаты #1251/#1264).
	 * Вложения пользователя бюджет не затрагивает — они всегда в контексте.
	 */
	const IMAGE_BUDGET_BYTES = 180 * 1024;

	private static ?VibeWP_Store $instance = null;
	private wpdb $db;
	private string $t_chats;
	private string $t_messages;
	private string $t_backups;

	private function __construct() {
		global $wpdb;
		$this->db         = $wpdb;
		$this->t_chats    = $wpdb->prefix . 'vibecodewp_chats';
		$this->t_messages = $wpdb->prefix . 'vibecodewp_messages';
		$this->t_backups  = $wpdb->prefix . 'vibecodewp_backups';
	}

	public static function instance(): VibeWP_Store {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** Service messages are never user requirements, regardless of their role. */
	public static function is_user_instruction( array $row ): bool {
		if ( 'user' !== ( $row['role'] ?? '' ) ) return false;
		$meta = (array) ( $row['meta'] ?? [] );
		foreach ( [ 'gate_nudge', 'explore_nudge', 'loop_nudge', 'drift_nudge', 'action_nudge', 'stage_nudge', 'reasoning_nudge', 'intent_nudge' ] as $key ) {
			if ( ! empty( $meta[ $key ] ) ) return false;
		}
		return true;
	}

	/** Build the authoritative brief from unsliced, same-chat messages. */
	public static function request_context( array $rows, ?array $plan = null ): array {
		$users = array_values( array_filter( $rows, [ self::class, 'is_user_instruction' ] ) );
		$latest = $users ? end( $users ) : [];
		$chat_id = (int) ( $latest['chat_id'] ?? 0 );
		$users = array_values( array_filter( $users, static fn( $m ) => (int) ( $m['chat_id'] ?? 0 ) === $chat_id ) );
		$root = null;
		$hint = (int) ( $latest['meta'][ VibeWP_Meta::REQUEST_ROOT_ID ] ?? 0 );
		foreach ( $users as $row ) {
			if ( $hint > 0 && (int) ( $row['id'] ?? 0 ) === $hint && $hint <= (int) ( $latest['id'] ?? 0 ) ) $root = $row;
		}
		// Якорь, указывающий на голое «продолжи»/«ок», целью быть не может: такие строки
		// уже лежат в истории с request_kind=new (чат 1540, #7929/#7948). Откатываемся
		// к настоящей инструкции — миграция БД для этого не нужна.
		if ( $root && VibeWP_Plan::is_continue( (string) $root['content'] ) ) {
			$root = null;
		}
		$legacy_request = (string) ( $plan['request'] ?? '' );
		if ( ! $root && $legacy_request !== '' && ! VibeWP_Plan::is_terminal( $plan ) ) {
			foreach ( $users as $row ) {
				if ( sanitize_textarea_field( (string) $row['content'] ) === $legacy_request ) $root = $row;
			}
		}
		if ( ! $root ) {
			foreach ( array_reverse( $users ) as $row ) {
				if ( ! VibeWP_Plan::is_continue( (string) $row['content'] ) ) { $root = $row; break; }
			}
		}
		$root_id = (int) ( $root['id'] ?? 0 );
		$amendments = $references = $ids = [];
		foreach ( $users as $row ) {
			$id = (int) ( $row['id'] ?? 0 );
			if ( $id < $root_id || VibeWP_Plan::is_continue( (string) $row['content'] ) ) continue;
			$ids[] = $id;
			if ( $id !== $root_id ) $amendments[] = [ 'message_id' => $id, 'text' => (string) $row['content'] ];
			foreach ( (array) ( $row['meta']['attachments'] ?? [] ) as $i => $att ) {
				$references[] = [ 'message_id' => $id, 'index' => $i, 'type' => $att['type'] ?? '', 'name' => $att['original_name'] ?? $att['name'] ?? '' ];
			}
		}
		return [ 'request_root_id' => $root_id, 'latest_instruction_id' => $ids ? end( $ids ) : $root_id,
			'original_goal' => (string) ( $root['content'] ?? $legacy_request ),
			'source' => $root ? 'user_message' : 'legacy_plan', 'amendments' => $amendments,
			'active_task' => $plan ? VibeWP_Plan::active_task( $plan ) : null,
			'references' => $references, 'instruction_ids' => $ids ];
	}

	/** Anchor only server-created user messages; never accept cross-chat pointers. */
	public function anchor_request( int $id, string $kind = 'new', int $root_id = 0 ): void {
		$row = $this->get_message( $id );
		if ( ! $row || ! self::is_user_instruction( $row ) ) return;
		$root = $root_id > 0 ? $this->get_message( $root_id ) : null;
		if ( ! in_array( $kind, [ 'continue', 'clarification' ], true ) || ! $root || ! self::is_user_instruction( $root ) || $root['chat_id'] !== $row['chat_id'] || $root_id > $id ) {
			$kind = 'new'; $root_id = $id;
		}
		$this->merge_message_meta( $id, [ VibeWP_Meta::REQUEST_ROOT_ID => $root_id, VibeWP_Meta::REQUEST_KIND => $kind ] );
	}

	/* ---------- CHATS ---------- */

	/**
	 * Заголовок дефолтный? (чат не переименован и ещё без авто-заголовка)
	 *
	 * Сравнение не зависит от языка интерфейса: иначе смена локали ломала бы
	 * авто-заголовок по первому сообщению.
	 */
	public static function is_default_title( string $title ): bool {
		return self::TITLE_DEFAULT === $title || self::TITLE_DEFAULT_LEGACY === $title;
	}

	/** Привести заголовок к каноническому виду: дефолтный — пустой. */
	private static function normalize_title( string $title ): string {
		return self::is_default_title( $title ) ? self::TITLE_DEFAULT : $title;
	}

	public function create_chat( string $title = '' ): int {
		$now = current_time( 'mysql', true );
		$this->db->insert(
			$this->t_chats,
			[
				'title'      => $title,
				'status'     => 'active',
				'created_at' => $now,
				'updated_at' => $now,
			],
			[ '%s', '%s', '%s', '%s' ]
		);
		return (int) $this->db->insert_id;
	}

	public function list_chats( string $status = 'active' ): array {
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT * FROM {$this->t_chats} WHERE status = %s ORDER BY is_favorite DESC, updated_at DESC LIMIT 200",
				$status
			),
			ARRAY_A
		) ?? [];
		foreach ( $rows as $i => $row ) {
			$rows[ $i ]['title'] = self::normalize_title( (string) ( $row['title'] ?? '' ) );
		}
		return $rows;
	}

	public function get_chat( int $id ): ?array {
		$row = $this->db->get_row(
			$this->db->prepare( "SELECT * FROM {$this->t_chats} WHERE id = %d", $id ),
			ARRAY_A
		);
		if ( ! $row ) {
			return null;
		}
		$row['title'] = self::normalize_title( (string) ( $row['title'] ?? '' ) );
		return $row;
	}

	/** Сохранённый Plan/Act-план чата; старые чаты без колонки/данных возвращают null. */
	public function get_plan( int $chat_id ): ?array {
		$raw = $this->db->get_var(
			$this->db->prepare( "SELECT plan FROM {$this->t_chats} WHERE id = %d", $chat_id )
		);
		$plan = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
		return is_array( $plan ) && ! empty( $plan['tasks'] ) ? $plan : null;
	}

	/** Атомарно сохраняет статус и задачи плана, одновременно обновляя чат. */
	public function save_plan( int $chat_id, array $plan ): void {
		$this->db->update(
			$this->t_chats,
			[
				'plan'       => wp_json_encode( $plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
				'updated_at' => current_time( 'mysql', true ),
			],
			[ 'id' => $chat_id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
	}

	/** Удаляет незавершённый план при начале независимой новой задачи в том же чате. */
	public function clear_plan( int $chat_id ): void {
		$this->db->update(
			$this->t_chats,
			[
				'plan'       => null,
				'updated_at' => current_time( 'mysql', true ),
			],
			[ 'id' => $chat_id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
	}

	public function set_chat_status( int $id, string $status ): void {
		$this->db->update(
			$this->t_chats,
			[ 'status' => $status, 'updated_at' => current_time( 'mysql', true ) ],
			[ 'id' => $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
	}

	public function rename_chat( int $id, string $title ): void {
		$this->db->update(
			$this->t_chats,
			[ 'title' => self::normalize_title( $title ), 'updated_at' => current_time( 'mysql', true ) ],
			[ 'id' => $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
	}

	/** Одно сообщение по id (meta декодируется). Нужно для проверки принадлежности чату. */
	public function get_message( int $message_id ): ?array {
		$row = $this->db->get_row(
			$this->db->prepare( "SELECT * FROM {$this->t_messages} WHERE id = %d", $message_id ),
			ARRAY_A
		);
		if ( ! $row ) {
			return null;
		}
		$meta = ( isset( $row['meta'] ) && $row['meta'] ) ? json_decode( $row['meta'], true ) : [];
		$row['meta'] = is_array( $meta ) ? $meta : [];
		return $row;
	}

	/** Дописать/обновить поля в meta сообщения (граница отката «вернуться к промту»). */
	public function merge_message_meta( int $message_id, array $patch ): void {
		$row = $this->get_message( $message_id );
		if ( ! $row ) {
			return;
		}
		$meta = array_merge( $row['meta'], $patch );
		$this->db->update(
			$this->t_messages,
			[ 'meta' => wp_json_encode( $meta, JSON_UNESCAPED_UNICODE ) ],
			[ 'id' => $message_id ],
			[ '%s' ],
			[ '%d' ]
		);
	}

	/** Удалить сообщение и все последующие в чате (откат «вернуться к промту»). */
	public function delete_messages_from( int $chat_id, int $message_id ): int {
		$deleted = $this->db->query(
			$this->db->prepare(
				"DELETE FROM {$this->t_messages} WHERE chat_id = %d AND id >= %d",
				$chat_id,
				$message_id
			)
		);
		$this->touch_chat( $chat_id );
		return (int) $deleted;
	}

	/** Флаг «избранное» — влияет на порядок (избранные первыми) и фильтр списка. */
	public function set_chat_favorite( int $id, bool $favorite ): void {
		$this->db->update(
			$this->t_chats,
			[ 'is_favorite' => $favorite ? 1 : 0 ],
			[ 'id' => $id ],
			[ '%d' ],
			[ '%d' ]
		);
	}

	/** Полное удаление чата вместе с сообщениями и бэкапами (таблицы — из единого источника имён). */
	public function delete_chat( int $id ): void {
		if ( $id <= 0 ) {
			return;
		}
		$this->db->delete( $this->t_messages, [ 'chat_id' => $id ], [ '%d' ] );
		$this->db->delete( $this->t_backups,  [ 'chat_id' => $id ], [ '%d' ] );
		$this->db->delete( $this->t_chats,    [ 'id' => $id ],      [ '%d' ] );
	}

	public function touch_chat( int $id ): void {
		$this->db->update(
			$this->t_chats,
			[ 'updated_at' => current_time( 'mysql', true ) ],
			[ 'id' => $id ],
			[ '%s' ],
			[ '%d' ]
		);
	}

	/** Вкл/выкл контекст-снимок для чата (сохраняется в meta). */
	public function set_chat_context_enabled( int $id, bool $enabled ): void {
		$chat = $this->get_chat( $id );
		if ( ! $chat ) {
			return;
		}
		$meta = json_decode( $chat['meta'] ?? '{}', true ) ?: [];
		$meta['context_enabled'] = $enabled;
		$this->db->update(
			$this->t_chats,
			[ 'meta' => wp_json_encode( $meta ), 'updated_at' => current_time( 'mysql', true ) ],
			[ 'id' => $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
	}

	/** Получить состояние контекст-снимка для чата. */
	public function get_chat_context_enabled( int $id ): bool {
		$chat = $this->get_chat( $id );
		if ( ! $chat ) {
			return true; // По умолчанию включено
		}
		$meta = json_decode( $chat['meta'] ?? '{}', true ) ?: [];
		return $meta['context_enabled'] ?? true;
	}

	/**
	 * Вкл/выкл режим песочницы для чата (сохраняется в meta чата).
	 * Песочница общая (один экземпляр на сайт), а флаг — per-chat: он решает,
	 * куда идут действия агента ЭТОГО чата — в песочницу или в бой.
	 * По умолчанию false: чат работает на боевом сайте, пока не переключён.
	 */
	public function set_chat_sandbox_enabled( int $id, bool $enabled ): void {
		$chat = $this->get_chat( $id );
		if ( ! $chat ) {
			return;
		}
		$meta = json_decode( $chat['meta'] ?? '{}', true ) ?: [];
		$meta['sandbox_enabled'] = $enabled;
		$this->db->update(
			$this->t_chats,
			[ 'meta' => wp_json_encode( $meta ), 'updated_at' => current_time( 'mysql', true ) ],
			[ 'id' => $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
	}

	/** Режим песочницы для чата: false = работаем в бою (по умолчанию). */
	public function get_chat_sandbox_enabled( int $id ): bool {
		$chat = $this->get_chat( $id );
		if ( ! $chat ) {
			return false;
		}
		$meta = json_decode( $chat['meta'] ?? '{}', true ) ?: [];
		return ! empty( $meta['sandbox_enabled'] );
	}

	/**
	 * ID скрытой preview-страницы Lite-песочницы (режим «Предпросмотр») для чата.
	 * Хранится рядом с sandbox_enabled в той же JSON-мете; 0 = страницы ещё нет.
	 */
	public function set_chat_preview_page_id( int $id, int $page_id ): void {
		$chat = $this->get_chat( $id );
		if ( ! $chat ) {
			return;
		}
		$meta = json_decode( $chat['meta'] ?? '{}', true ) ?: [];
		$meta['preview_page_id'] = $page_id > 0 ? $page_id : 0;
		$this->db->update(
			$this->t_chats,
			[ 'meta' => wp_json_encode( $meta ), 'updated_at' => current_time( 'mysql', true ) ],
			[ 'id' => $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
	}

	/** ID preview-страницы чата (0 = не создана). */
	public function get_chat_preview_page_id( int $id ): int {
		$chat = $this->get_chat( $id );
		if ( ! $chat ) {
			return 0;
		}
		$meta = json_decode( $chat['meta'] ?? '{}', true ) ?: [];
		return (int) ( $meta['preview_page_id'] ?? 0 );
	}

	/** Установить тип задачи (агента) для чата. */
	public function set_chat_task_type( int $id, string $type ): void {
		$types  = VibeWP_Config::task_types();
		if ( ! isset( $types[ $type ] ) ) {
			return;
		}
		$chat = $this->get_chat( $id );
		if ( ! $chat ) {
			return;
		}
		$meta = json_decode( $chat['meta'] ?? '{}', true ) ?: [];
		$meta['task_type'] = $type;
		$this->db->update(
			$this->t_chats,
			[ 'meta' => wp_json_encode( $meta ), 'updated_at' => current_time( 'mysql', true ) ],
			[ 'id' => $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
	}

	/** Получить тип задачи (агента) для чата. Дефолт — 'auto'. */
	public function get_chat_task_type( int $id ): string {
		$chat = $this->get_chat( $id );
		if ( ! $chat ) {
			return 'auto';
		}
		$meta = json_decode( $chat['meta'] ?? '{}', true ) ?: [];
		$type = (string) ( $meta['task_type'] ?? 'auto' );
		// Legacy-слиги (например 'docs' в чатах до 06.10) резолвим в актуальные.
		$legacy = VibeWP_Config::LEGACY_TASK_TYPES;
		if ( isset( $legacy[ $type ] ) ) {
			$type = $legacy[ $type ];
		}
		$types = VibeWP_Config::task_types();
		return isset( $types[ $type ] ) ? $type : 'auto';
	}

	/**
	 * Явный режим «только планирование» для чата (п.23): любая задача сначала
	 * раскладывается в план и не выполняется, пока пользователь не утвердит его.
	 */
	public function set_chat_plan_mode( int $id, bool $enabled ): void {
		$chat = $this->get_chat( $id );
		if ( ! $chat ) {
			return;
		}
		$meta = json_decode( $chat['meta'] ?? '{}', true ) ?: [];
		$meta['plan_mode'] = $enabled;
		$this->db->update(
			$this->t_chats,
			[ 'meta' => wp_json_encode( $meta ), 'updated_at' => current_time( 'mysql', true ) ],
			[ 'id' => $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
	}

	/** Включён ли режим «План» в чате; выбор пользователя отсутствует → значение из конфига. */
	public function get_chat_plan_mode( int $id ): bool {
		$chat = $this->get_chat( $id );
		if ( ! $chat ) {
			return VibeWP_Config::plan_mode_default();
		}
		$meta = json_decode( $chat['meta'] ?? '{}', true ) ?: [];
		return array_key_exists( 'plan_mode', $meta )
			? (bool) $meta['plan_mode']
			: VibeWP_Config::plan_mode_default();
	}

	/**
	 * Флаг «Автовыполнение» для чата: прогонять этапы плана непрерывно, без пауз
	 * между ними. Храним выбор пользователя в meta.plan_auto.
	 */
	public function set_chat_plan_auto( int $id, bool $enabled ): void {
		$chat = $this->get_chat( $id );
		if ( ! $chat ) {
			return;
		}
		$meta = json_decode( $chat['meta'] ?? '{}', true ) ?: [];
		$meta['plan_auto'] = $enabled;
		$this->db->update(
			$this->t_chats,
			[ 'meta' => wp_json_encode( $meta ), 'updated_at' => current_time( 'mysql', true ) ],
			[ 'id' => $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
	}

	/**
	 * Выполнять ли этапы непрерывно. Если режим «План» выключен — план собирается
	 * автоматически и выполняется без пауз между этапами (всегда true). При включённом
	 * «План» берём выбор пользователя, а если он ещё не сделан — значение из конфига.
	 */
	public function get_chat_plan_auto( int $id ): bool {
		if ( ! $this->get_chat_plan_mode( $id ) ) {
			return true;
		}
		$chat = $this->get_chat( $id );
		if ( ! $chat ) {
			return VibeWP_Config::plan_auto_execute_default();
		}
		$meta = json_decode( $chat['meta'] ?? '{}', true ) ?: [];
		return array_key_exists( 'plan_auto', $meta )
			? (bool) $meta['plan_auto']
			: VibeWP_Config::plan_auto_execute_default();
	}

	/**
	 * Подтвердить серую зону: снять флаг needs_confirmation с последнего ожидающего
	 * user-сообщения и выставить gray_confirmed. Возвращает id сообщения или null.
	 * Обновляем именно исходное сообщение (а не добавляем новое), чтобы классификация
	 * задачи в Agent продолжала опираться на оригинальный текст запроса.
	 */
	public function confirm_pending_gray( int $chat_id ): ?int {
		$rows   = $this->get_messages( $chat_id );
		$target = null;
		foreach ( $rows as $r ) {
			if ( 'user' === $r['role'] && ! empty( $r['meta'][VibeWP_Meta::NEEDS_CONFIRM] ) ) {
				$target = $r;
			}
		}
		if ( null === $target ) {
			return null;
		}
		$meta = is_array( $target['meta'] ) ? $target['meta'] : [];
		unset( $meta[VibeWP_Meta::NEEDS_CONFIRM] );
		$meta[VibeWP_Meta::GRAY_CONFIRMED] = true;
		$this->db->update(
			$this->t_messages,
			[ 'meta' => wp_json_encode( $meta, JSON_UNESCAPED_UNICODE ) ],
			[ 'id' => (int) $target['id'] ],
			[ '%s' ],
			[ '%d' ]
		);
		return (int) $target['id'];
	}

	/* ---------- MESSAGES ---------- */

	public function add_message( int $chat_id, string $role, string $content = '', array $meta = [] ): int {
		$this->db->insert(
			$this->t_messages,
			[
				'chat_id'    => $chat_id,
				'role'       => $role,
				'content'    => $content,
				'meta'       => $meta ? wp_json_encode( $meta, JSON_UNESCAPED_UNICODE ) : null,
				'created_at' => current_time( 'mysql', true ),
			],
			[ '%d', '%s', '%s', '%s', '%s' ]
		);
		$this->touch_chat( $chat_id );
		return (int) $this->db->insert_id;
	}

	public function get_messages( int $chat_id ): array {
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT * FROM {$this->t_messages} WHERE chat_id = %d ORDER BY id ASC",
				$chat_id
			),
			ARRAY_A
		) ?? [];
		foreach ( $rows as &$r ) {
			$r['meta'] = $r['meta'] ? json_decode( $r['meta'], true ) : null;
		}
		return $rows;
	}

	/* ---------- Визуальный цикл «look» (AWAITING_CAPTURE) ---------- */

	/**
	 * Последнее tool-сообщение, ожидающее скриншот от браузера пользователя.
	 * Возвращает строку сообщения с декодированной meta или null, если ожидания нет.
	 */
	public function find_awaiting_capture( int $chat_id ): ?array {
		$rows = $this->get_messages( $chat_id );
		for ( $i = count( $rows ) - 1; $i >= 0; $i-- ) {
			$r = $rows[ $i ];
			if ( 'tool' === $r['role'] && ! empty( $r['meta'][ VibeWP_Meta::AWAITING_CAPTURE ] ) ) {
				return $r;
			}
		}
		return null;
	}

	/** Перезаписать контент и meta сообщения (завершение ожидающего захвата). */
	public function update_message( int $message_id, string $content, array $meta ): bool {
		$ok = $this->db->update(
			$this->t_messages,
			[
				'content' => $content,
				'meta'    => $meta ? wp_json_encode( $meta, JSON_UNESCAPED_UNICODE ) : null,
			],
			[ 'id' => $message_id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
		return false !== $ok;
	}

	/**
	 * Сколько раз инструмент уже вызывался в чате — по полю tool в meta tool-сообщений.
	 * Используется для антипетли `look` (look_cap).
	 */
	public function count_tool_calls( int $chat_id, string $tool ): int {
		$n = $this->db->get_var(
			$this->db->prepare(
				"SELECT COUNT(*) FROM {$this->t_messages} WHERE chat_id = %d AND role = 'tool' AND meta LIKE %s",
				$chat_id,
				'%' . $this->db->esc_like( '"tool":"' . $tool . '"' ) . '%'
			)
		);
		return (int) $n;
	}

	/**
	 * История сообщений в формате OpenAI для передачи в LLM.
	 * Системный промпт сюда НЕ включаем — он добавляется отдельно.
	 */
	public function get_openai_history( int $chat_id, int $limit = 40 ): array {
		$messages = $this->get_messages( $chat_id );
		$filtered = [];
		$pending  = []; // очередь tool_call_id из последнего assistant-сообщения
		// Какие картинки влезают в бюджет истории — решаем до сборки (см. keep_image_message_ids).
		$keep_images = $this->keep_image_message_ids( $messages );
		$brief = self::request_context( $messages, $this->get_plan( $chat_id ) );
		$pinned = [];
		$pending_images = [];

		foreach ( $messages as $m ) {
			$role = $m['role'];
			// A synthetic image message must not split assistant -> tool A -> tool B.
			if ( $role !== 'tool' && $pending_images ) {
				$filtered = array_merge( $filtered, $pending_images );
				$pending_images = [];
			}

			if ( 'user' === $role ) {
				// Проверяем attachments в meta для мультимодальности.
				$raw_meta = $m['meta'] ?? '';
				$meta     = is_array( $raw_meta ) ? $raw_meta : ( json_decode( (string) $raw_meta, true ) ?: [] );
				$attachments = (array) ( $meta['attachments'] ?? [] );

				// Картинки уходят отдельными блоками image_url. Текстовые файлы в meta
				// живут только как подпись (имя в бабле сообщения), их содержимое уже
				// влито в текст сообщения — content обязан остаться строкой, иначе
				// провайдер получил бы массив из одного текстового блока без всякой нужды.
				$image_parts = [];
				foreach ( $attachments as $att ) {
					if ( ( $att['type'] ?? '' ) === 'image' && ! empty( $att['data_url'] ) ) {
						$image_parts[] = [
							'type' => 'image_url',
							'image_url' => [ 'url' => $att['data_url'] ],
						];
					}
				}

				if ( ! empty( $image_parts ) ) {
					// Мультимодальное сообщение: текст + картинки. Картинка, не влезшая
					// в бюджет истории, заменяется текстовой заглушкой.
					$filtered[] = $this->image_entry(
						(string) $m['content'],
						$image_parts,
						isset( $keep_images[ (int) $m['id'] ] )
					);
				} else {
					// Обычное текстовое сообщение.
					$filtered[] = [ 'role' => 'user', 'content' => (string) $m['content'] ];
				}
				if ( in_array( (int) $m['id'], $brief['instruction_ids'], true ) ) $pinned[] = end( $filtered );
				$pending = [];
				continue;
			}

			if ( 'assistant' === $role ) {
				// meta уже декодирована в get_messages(); на всякий случай поддерживаем строку.
				$raw    = $m['meta'] ?? '';
				$meta   = is_array( $raw ) ? $raw : ( json_decode( (string) $raw, true ) ?: [] );
				$calls = (array) ( $meta[VibeWP_Meta::TOOL_CALLS] ?? [] );
				$entry = [ 'role' => 'assistant', 'content' => (string) $m['content'] ];
				$native  = [];
				$pending = [];
				foreach ( array_values( $calls ) as $i => $c ) {
					if ( empty( $c['name'] ) ) continue;
					$id   = ! empty( $c['id'] ) ? (string) $c['id'] : 'call_' . (int) $m['id'] . '_' . $i;
					$args = isset( $c['args'] ) && is_array( $c['args'] ) ? $c['args'] : [];
					$native[] = [
						'id'       => $id,
						'type'     => 'function',
						'function' => [
							'name'      => (string) $c['name'],
							'arguments' => wp_json_encode( (object) $args, JSON_UNESCAPED_UNICODE ),
						],
					];
					$pending[] = $id;
				}
				if ( $native ) {
					$entry['content']    = '' !== (string) $m['content'] ? (string) $m['content'] : null;
					$entry[VibeWP_Meta::TOOL_CALLS] = $native;
				}
				$filtered[] = $entry;
				continue;
			}

			if ( 'tool' === $role ) {
				$raw  = $m['meta'] ?? '';
				$meta = is_array( $raw ) ? $raw : ( json_decode( (string) $raw, true ) ?: [] );
				$id   = ! empty( $meta[VibeWP_Meta::TOOL_CALL_ID] ) ? (string) $meta[VibeWP_Meta::TOOL_CALL_ID] : array_shift( $pending );
				if ( ! $id ) {
					// Осиротевый tool-ответ (старые данные без id) — не отправляем:
					// строгие провайдеры отклонят всю историю.
					continue;
				}
				$filtered[] = [
					'role'         => 'tool',
					VibeWP_Meta::TOOL_CALL_ID => $id,
					'content'      => (string) $m['content'],
				];
				// Скриншот «look» (meta.attachments) уходит отдельным user-сообщением
				// сразу после tool-ответа: провайдеры принимают image_url только в
				// user-роли, а tool с массивом content отклоняется (чаты #1251/#1264 —
				// 502 от шлюза). Ровно так же работают вложения пользователя.
				$image_parts = [];
				foreach ( (array) ( $meta['attachments'] ?? [] ) as $att ) {
					if ( ( $att['type'] ?? '' ) === 'image' && ! empty( $att['data_url'] ) ) {
						$image_parts[] = [
							'type' => 'image_url',
							'image_url' => [ 'url' => $att['data_url'] ],
						];
					}
				}
				if ( ! empty( $image_parts ) ) {
					$pending_images[] = $this->image_entry(
						$this->image_caption( (string) $m['content'] ),
						$image_parts,
						isset( $keep_images[ (int) $m['id'] ] )
					);
				}
			}
		}

		$filtered = array_merge( $filtered, $pending_images );

		// Схлопываем соседние дубли пар «assistant(tool_calls) → tool(тот же ответ)»: если модель
		// уже повторяла вызов 1-в-1 и получала тот же результат, не стоит тиражировать это в контексте
		// как «пример поведения» — это разгоняет циклы.
		$dedup    = [];
		$prev_key = null;
		$count    = count( $filtered );
		for ( $i = 0; $i < $count; $i++ ) {
			$e = $filtered[ $i ];
			if ( 'assistant' === $e['role'] && ! empty( $e[VibeWP_Meta::TOOL_CALLS] ) ) {
				$j       = $i + 1;
				$answers = [];
				while ( $j < $count && 'tool' === $filtered[ $j ]['role'] ) {
					// Контент может быть массивом (image_url-блоки «look») — для ключа дедупа нормализуем.
					$answers[] = is_string( $filtered[ $j ]['content'] )
						? $filtered[ $j ]['content']
						: wp_json_encode( $filtered[ $j ]['content'] );
					$j++;
				}
				$key = (string) wp_json_encode(
					array_map(
						static function ( $c ) {
							return $c['function']['name'] . '|' . $c['function']['arguments'];
						},
						$e[VibeWP_Meta::TOOL_CALLS]
					)
				);
				$key .= '#' . implode( '|', array_map( 'md5', $answers ) );
				if ( $key === $prev_key ) {
					$i = $j - 1; // выбрасываем повторяющуюся пару целиком
					continue;
				}
				$prev_key = $key;
			} elseif ( 'user' === $e['role'] ) {
				$prev_key = null;
			}
			$dedup[] = $e;
		}
		$filtered = $dedup;

		$filtered = array_slice( $filtered, -$limit );
		$missing = array_values( array_filter( $pinned, static fn( $entry ) => ! in_array( $entry, $filtered, true ) ) );
		$filtered = array_merge( $missing, $filtered );

		// Срез может разорвать пары assistant.tool_calls ↔ tool.tool_call_id.
		// Строгие провайдеры за такое отдают 400 — чиним:
		// 1) собираем все id, на которые есть ответы role:tool внутри среза;
		$answered = [];
		foreach ( $filtered as $e ) {
			if ( 'tool' === $e['role'] && ! empty( $e[VibeWP_Meta::TOOL_CALL_ID] ) ) {
				$answered[ $e[VibeWP_Meta::TOOL_CALL_ID] ] = true;
			}
		}
		// 2) в assistant оставляем только tool_calls с ответами; если не осталось — убираем поле;
		// 3) осиротевшие tool-сообщения (ответ на вырезанный вызов) удаляем.
		$assistant_ids = [];
		foreach ( $filtered as $e ) {
			if ( 'assistant' === $e['role'] && ! empty( $e[VibeWP_Meta::TOOL_CALLS] ) ) {
				foreach ( $e[VibeWP_Meta::TOOL_CALLS] as $c ) {
					$assistant_ids[ $c['id'] ] = true;
				}
			}
		}
		$clean = [];
		foreach ( $filtered as $e ) {
			if ( 'tool' === $e['role'] ) {
				$id = $e[VibeWP_Meta::TOOL_CALL_ID] ?? '';
				if ( $id === '' || ! isset( $assistant_ids[ $id ] ) ) {
					continue; // сирота — не отправляем
				}
				$clean[] = $e;
				continue;
			}
			if ( 'assistant' === $e['role'] && ! empty( $e[VibeWP_Meta::TOOL_CALLS] ) ) {
				$kept = array_values( array_filter( $e[VibeWP_Meta::TOOL_CALLS], function ( $c ) use ( $answered ) {
					return isset( $answered[ $c['id'] ] );
				} ) );
				if ( $kept ) {
					$e[VibeWP_Meta::TOOL_CALLS] = $kept;
				} else {
					unset( $e[VibeWP_Meta::TOOL_CALLS] );
					if ( null === $e['content'] ) $e['content'] = '';
				}
			}
			$clean[] = $e;
		}

		return $this->digest_old_tool_results( $clean );
	}

	/**
	 * id сообщений, чьи картинки остаются в истории.
	 *
	 * Разделение по источнику:
	 * — вложение пользователя (user) — всегда в контексте: это его собственный кадр,
	 *   и модель обязана его видеть. Бюджет снимков «look» его не касается;
	 * — снимок «look» (tool) — под общим бюджетом на всю историю: каждый вызов
	 *   добавляет картинку, и без потолка история растёт на сотни килобайт за прогон,
	 *   а шлюз отвечает 502 (инцидент чатов #1251/#1264).
	 *
	 * Всё, что не влезло, заменяется текстовой заглушкой: модель должна знать, что
	 * снимок был, иначе строит выводы по картинке, которой не видит.
	 */
	private function keep_image_message_ids( array $messages ): array {
		$keep  = [];
		$bytes = 0;
		for ( $i = count( $messages ) - 1; $i >= 0; $i-- ) {
			$m    = $messages[ $i ];
			$raw  = $m['meta'] ?? '';
			$meta = is_array( $raw ) ? $raw : ( json_decode( (string) $raw, true ) ?: [] );
			$size = 0;
			foreach ( (array) ( $meta['attachments'] ?? [] ) as $att ) {
				if ( ( $att['type'] ?? '' ) === 'image' && ! empty( $att['data_url'] ) ) {
					$size += strlen( (string) $att['data_url'] );
				}
			}
			if ( $size <= 0 ) {
				continue;
			}
			// Вложение пользователя: всегда оставляем (прежнее поведение не трогаем).
			if ( 'user' === $m['role'] ) {
				$keep[ (int) ( $m['id'] ?? 0 ) ] = true;
				continue;
			}
			// Снимок «look»: бюджет жёсткий — снимок крупнее всего бюджета не уходит
			// вовсе, иначе один старый снимок в 750 КБ снова роняет запрос.
			if ( $bytes + $size > self::IMAGE_BUDGET_BYTES ) {
				continue;
			}
			$bytes += $size;
			$keep[ (int) ( $m['id'] ?? 0 ) ] = true;
		}
		return $keep;
	}

	/**
	 * user-сообщение с картинкой. Если картинка не влезла в бюджет истории — вместо
	 * неё уходит текстовая заглушка: модель должна знать, что снимок был, иначе
	 * она строит выводы по картинке, которой не видит.
	 */
	private function image_entry( string $text, array $image_parts, bool $keep ): array {
		$parts = [];
		if ( '' !== trim( $text ) ) {
			$parts[] = [ 'type' => 'text', 'text' => $text ];
		}
		if ( $keep ) {
			return [ 'role' => 'user', 'content' => array_merge( $parts, $image_parts ) ];
		}
		$parts[] = [ 'type' => 'text', 'text' => '[image omitted from context to fit the request budget]' ];
		return [ 'role' => 'user', 'content' => $parts ];
	}

	/**
	 * Подпись к скриншоту «look»: модель должна понимать, что перед ней рендер
	 * страницы, а не картинка из контента.
	 */
	private function image_caption( string $tool_content ): string {
		$data = json_decode( $tool_content, true );
		$data = is_array( $data ) ? $data : [];
		$url  = (string) ( $data['result']['url'] ?? '' );
		$args = (array) ( $data['args'] ?? [] );
		$w    = (int) ( $args['width'] ?? 0 );
		$cap  = 'Screenshot of the rendered page';
		if ( '' !== $url ) {
			$cap .= ' ' . $url;
		}
		if ( $w > 0 ) {
			$cap .= ' at ' . $w . 'px width';
		}
		// Границы кадра — часть подписи: модель обязана знать, что НЕ попало в снимок,
		// иначе она объявляет проверенной всю страницу по её верху (чат 1540).
		$scope = (string) ( $data['result']['capture']['scope'] ?? '' );
		if ( '' !== $scope ) {
			$cap .= '. ' . $scope;
		}
		return $cap . ' (captured by the look tool — this is the live render, inspect it directly).';
	}

	/**
	 * Сжатие старых tool-ответов (п.23, совместно с п.9): записи НЕ удаляются —
	 * пары assistant.tool_calls ↔ tool.tool_call_id остаются интактными, меняется
	 * только содержимое. Свежие $keep ответов остаются полными, остальные
	 * превращаются в однострочный дайджест: иначе пара десятков fs_read съедает
	 * всё окно контекста, и план из системного промпта выдавливается наружу.
	 *
	 * @param array $clean История в формате OpenAI (после среза и починки пар).
	 */
	private function digest_old_tool_results( array $clean ): array {
		$keep   = VibeWP_Config::history_tool_digest_keep();
		$tool_at = [];
		$names  = [];
		foreach ( $clean as $i => $e ) {
			if ( 'tool' === $e['role'] ) {
				$tool_at[] = $i;
				continue;
			}
			if ( 'assistant' === $e['role'] && ! empty( $e[ VibeWP_Meta::TOOL_CALLS ] ) ) {
				foreach ( $e[ VibeWP_Meta::TOOL_CALLS ] as $c ) {
					if ( ! empty( $c['id'] ) ) {
						$names[ (string) $c['id'] ] = (string) ( $c['function']['name'] ?? '' );
					}
				}
			}
		}
		$total  = count( $tool_at );
		$digest = $total - $keep;
		if ( $digest <= 0 ) {
			return $clean;
		}
		foreach ( array_slice( $tool_at, 0, $digest ) as $i ) {
			$content = (string) $clean[ $i ]['content'];
			// Короткие ответы сжимать незачем, уже сжатые — повторно не трогаем.
			if ( strlen( $content ) <= 200 || 0 === strpos( $content, '[compressed]' ) ) {
				continue;
			}
			$id            = (string) ( $clean[ $i ][ VibeWP_Meta::TOOL_CALL_ID ] ?? '' );
			$clean[ $i ]['content'] = self::digest_tool_content( $names[ $id ] ?? '', $content );
		}
		return $clean;
	}

	/**
	 * Однострочный дайджест tool-ответа. Текст служебный (его читает модель),
	 * поэтому метки на английском — правила подсказок агента тоже англоязычные.
	 */
	public static function digest_tool_content( string $name, string $content ): string {
		$decoded = json_decode( $content, true );
		if ( is_array( $decoded ) ) {
			$name = (string) ( $decoded['tool'] ?? $name );
			$result = (array) ( $decoded['result'] ?? $decoded );
			if ( in_array( $name, VibeWP_Tools::MUTATING_TOOLS, true ) || in_array( $name, [ 'page_check', 'page_snapshot', 'health_check', 'look' ], true ) ) {
				$evidence = array_intersect_key( $result, array_flip( [ 'ok', 'code', 'changed', 'skipped', 'targets', 'path', 'url', 'post_id', 'post_status', 'state_hash', 'backup_id', 'contains', 'status', 'php_fatal', 'error', 'field', 'loss', 'css', 'next_action', 'normalizations', 'evidence', 'verdict', 'findings', 'limitations', 'provenance', 'review', 'capture', 'content_defects', 'element_assertions', 'assertion_mode', 'details_truncated', 'style_inventory', 'computed_styles_available' ] ) );
				if ( isset( $evidence['element_assertions'] ) && count( $evidence['element_assertions'] ) > 3 ) {
					$evidence['element_assertions'] = array_slice( $evidence['element_assertions'], 0, 3 );
					$evidence['details_truncated'] = true;
				}
				$evidence['changed'] = VibeWP_Tools::result_changed( $name, $result );
				$evidence['compacted'] = true;
				// 'selector' нужен только look: по нему видно, какую область страницы снимали.
				return wp_json_encode( [ 'tool' => $name, 'args' => array_intersect_key( (array) ( $decoded['args'] ?? [] ), array_flip( [ 'op', 'path', 'post_id', 'name', 'key', 'selector', 'slug', 'template_type' ] ) ), 'result' => $evidence ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			}
		}
		$bits    = [];
		if ( is_array( $decoded ) ) {
			foreach ( [ 'ok', 'code', 'path', 'file', 'dir', 'target', 'url', 'status', 'error', 'message', 'note', 'reason' ] as $key ) {
				if ( isset( $decoded[ $key ] ) && is_scalar( $decoded[ $key ] ) ) {
					$bits[] = $key . '=' . preg_replace( '~\s+~u', ' ', substr( (string) $decoded[ $key ], 0, 70 ) );
				}
			}
			foreach ( $decoded as $key => $value ) {
				if ( is_array( $value ) ) {
					$bits[] = $key . '[' . count( $value ) . ']';
				}
			}
		} else {
			$bits[] = preg_replace( '~\s+~u', ' ', substr( $content, 0, 90 ) );
		}
		$line = '[compressed] ' . ( '' !== $name ? $name . ' → ' : '' ) . implode( ' ', array_slice( $bits, 0, 5 ) );
		return substr( $line, 0, 200 ) . ' (' . strlen( $content ) . ' chars omitted)';
	}

	/* ---------- BACKUPS ---------- */

	/**
	 * Префиксы логических (не файловых) путей бэкапа: правки в БД и в песочнице.
	 * Единый список для диспетчеров restore/reapply и для внешних проверок: раньше
	 * UI-эндпоинты отката отдельной правки знали только про файлы и отсекали
	 * `native:…` по whitelist wp-content как «файл вне wp-content» (8095).
	 */
	const LOGICAL_PATH_PREFIXES = [ 'native:', 'sandbox:', 'post:', 'meta:', 'option:', 'attachment:', 'newpost:' ];

	/** Есть ли у записи бэкапа файл на ФС вообще. */
	public static function is_logical_backup_path( string $path ): bool {
		foreach ( self::LOGICAL_PATH_PREFIXES as $prefix ) {
			if ( 0 === strpos( $path, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Абсолютный путь цели файлового отката по пути, сохранённому в БД.
	 *
	 * Формат истории — путь от каталога содержимого (`wp-content/themes/x/y.css`).
	 * Относительный путь схлопывается (`.`, `..`) по сегментам ДО обращений к
	 * ФС (файл мог быть удалён), затем ведущий сегмент `wp-content` разрешается
	 * против реального WP_CONTENT_DIR — ядро само знает, где живёт содержимое,
	 * и ABSPATH для склеек не участвует.
	 *
	 * @return string|null Нормализованный абсолютный путь внутри каталога содержимого или null.
	 */
	public static function resolve_backup_target( string $rel ): ?string {
		$rel = str_replace( '\\', '/', $rel );
		if ( '' === $rel || false !== strpos( $rel, "\0" ) ) {
			return null;
		}
		$out = [];
		foreach ( explode( '/', $rel ) as $seg ) {
			if ( '' === $seg || '.' === $seg ) {
				continue;
			}
			if ( '..' === $seg ) {
				array_pop( $out );
				continue;
			}
			$out[] = $seg;
		}
		// После схлопывания путь обязан начинаться с сегмента wp-content —
		// иначе это выход за каталог содержимого («wp-content/../wp-admin/…»
		// схлопывается в wp-admin/… и отклоняется).
		if ( ! isset( $out[0] ) || 'wp-content' !== $out[0] ) {
			return null;
		}
		$root = rtrim( str_replace( '\\', '/', function_exists( 'vibewp_content_dir' ) ? vibewp_content_dir() : ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '' ) ), '/' );
		if ( '' === $root ) {
			return null;
		}
		$sub = implode( '/', array_slice( $out, 1 ) );
		return $root . ( '' !== $sub ? '/' . $sub : '' );
	}

	public function add_backup( int $chat_id, string $path, ?string $original, string $action, ?string $edited = null ): int {
		$this->db->insert(
			$this->t_backups,
			[
				'chat_id'          => $chat_id,
				'file_path'        => $path,
				'original_content' => $original,
				'edited_content'   => $edited,
				'action'           => $action,
				'applied'          => 1,
				'created_at'       => current_time( 'mysql', true ),
			],
			[ '%d', '%s', '%s', '%s', '%s', '%d', '%s' ]
		);
		return (int) $this->db->insert_id;
	}

	/** Finalize a pre-write backup with the actual persisted bytes. */
	public function record_backup_result( int $id, ?string $edited ): bool {
		return $id > 0 && false !== $this->db->update( $this->t_backups, [ 'edited_content' => $edited ], [ 'id' => $id ], [ '%s' ], [ '%d' ] );
	}

	/** Bind a pre-creation receipt only after WordPress has assigned its post ID. */
	public function finalize_created_post_backup( int $id, int $post_id, string $state ): bool {
		return $id > 0 && $post_id > 0 && 1 === $this->db->update( $this->t_backups,
			[ 'file_path' => 'newpost:' . $post_id, 'edited_content' => $state ],
			[ 'id' => $id, 'file_path' => 'newpost:0' ], [ '%s', '%s' ], [ '%d', '%s' ] );
	}

	public function list_chat_backups( int $chat_id ): array {
		return $this->db->get_results(
			$this->db->prepare(
				"SELECT id, chat_id, file_path, action, applied, created_at,
						( action = 'delete' OR edited_content IS NOT NULL ) AS can_reapply
				 FROM {$this->t_backups} WHERE chat_id = %d ORDER BY id ASC",
				$chat_id
			),
			ARRAY_A
		) ?? [];
	}

	public function get_backup( int $id ): ?array {
		$row = $this->db->get_row(
			$this->db->prepare( "SELECT * FROM {$this->t_backups} WHERE id = %d", $id ),
			ARRAY_A
		);
		return $row ?: null;
	}

	public function mark_backup_rolled_back( int $id ): void {
		$this->db->update(
			$this->t_backups,
			[ 'applied' => 0 ],
			[ 'id' => $id ],
			[ '%d' ],
			[ '%d' ]
		);
	}

	/** Пометить бэкап снова применённым (для «Применить снова»). */
	public function mark_backup_applied( int $id ): void {
		$this->db->update(
			$this->t_backups,
			[ 'applied' => 1 ],
			[ 'id' => $id ],
			[ '%d' ],
			[ '%d' ]
		);
	}

	/**
	 * Все применённые бэкапы чата (для пакетного отката), свежие первыми.
	 */
	public function list_applied_backups_desc( int $chat_id ): array {
		return $this->db->get_results(
			$this->db->prepare(
				"SELECT * FROM {$this->t_backups} WHERE chat_id = %d AND applied = 1 ORDER BY id DESC",
				$chat_id
			),
			ARRAY_A
		) ?? [];
	}

	/**
	 * Восстановить файл на ФС (или запись в БД) по строке бэкапа. Проверяет whitelist (только wp-content).
	 * Не помечает applied — это делает вызывающий. Возвращает true при успехе.
	 */
	public function restore_backup_files( array $backup ): bool {
		if ( str_starts_with( (string) ( $backup['file_path'] ?? '' ), 'native:' ) ) {
			// Откат вызывается и из AJAX-запроса, где инструменты не инициализированы:
			// класс обязан быть загружен до статического вызова.
			if ( ! class_exists( 'VibeWP_Native_Theme' ) ) {
				require_once VIBECODEWP_PLUGIN_DIR . 'includes/class-vibewp-native-theme.php';
			}
			return VibeWP_Native_Theme::restore( $backup, 'original_content' );
		}
		if ( 0 === strpos( (string) ( $backup['file_path'] ?? '' ), 'sandbox:' ) ) {
			return VibeWP_Sandbox::apply_backup( $backup, 'original_content' );
		}
		$rel = ltrim( str_replace( '\\', '/', (string) ( $backup['file_path'] ?? '' ) ), '/' );
		// 10i: «post:<ID>» — правка контента в БД (прилетает из wp_exec), на ФС её нет.
		if ( 0 === strpos( $rel, 'post:' ) ) {
			return $this->apply_post_backup( $backup, 'original_content' );
		}
		// 10q: meta:<post_id>:<key> — откат meta.
		if ( 0 === strpos( $rel, 'meta:' ) ) {
			return $this->restore_meta_backup( $backup, 'original_content' );
		}
		// 10q: option:<name> — откат опции.
		if ( 0 === strpos( $rel, 'option:' ) ) {
			return $this->restore_option_backup( $backup, 'original_content' );
		}
		// 10q: attachment:<ID> — удаление созданного вложения.
		if ( 0 === strpos( $rel, 'attachment:' ) ) {
			return $this->restore_attachment_backup( $backup );
		}
		// 10q: newpost:<ID> — удаление созданной записи.
		if ( 0 === strpos( $rel, 'newpost:' ) ) {
			return $this->restore_newpost_backup( $backup );
		}
		return $this->restore_file_payload( $backup, $rel );
	}

	/**
	 * Повторно применить изменение на ФС (для «Применить снова»).
	 * edit/create — записываем edited_content; delete — снова удаляем файл.
	 * Проверяет whitelist (только wp-content). Не помечает applied — это делает вызывающий.
	 */
	public function reapply_backup_files( array $backup ): bool {
		if ( str_starts_with( (string) ( $backup['file_path'] ?? '' ), 'native:' ) ) {
			if ( ! class_exists( 'VibeWP_Native_Theme' ) ) {
				require_once VIBECODEWP_PLUGIN_DIR . 'includes/class-vibewp-native-theme.php';
			}
			return VibeWP_Native_Theme::restore( $backup, 'edited_content' );
		}
		if ( 0 === strpos( (string) ( $backup['file_path'] ?? '' ), 'sandbox:' ) ) {
			return VibeWP_Sandbox::apply_backup( $backup, 'edited_content' );
		}
		$rel = ltrim( str_replace( '\\', '/', (string) ( $backup['file_path'] ?? '' ) ), '/' );
		// 10i: возврат к изменённому контенту записи (тот же механизм, что и откат).
		if ( 0 === strpos( $rel, 'post:' ) ) {
			return $this->apply_post_backup( $backup, 'edited_content' );
		}
		// 10q: meta:<post_id>:<key> — повторное применение meta.
		if ( 0 === strpos( $rel, 'meta:' ) ) {
			return $this->restore_meta_backup( $backup, 'edited_content' );
		}
		// 10q: option:<name> — повторное применение опции.
		if ( 0 === strpos( $rel, 'option:' ) ) {
			return $this->restore_option_backup( $backup, 'edited_content' );
		}
		// 10q: newpost: — возвращаем созданную запись (из корзины, а если её там уже
		// нет — воссоздаём из сохранённого полного содержимого).
		if ( 0 === strpos( $rel, 'newpost:' ) ) {
			return $this->reapply_newpost_backup( $backup );
		}
		// 10q: attachment: — бинарник файла не хранится, откат удаляет его безвозвратно,
		// поэтому повторно применить нельзя (информативная запись).
		if ( 0 === strpos( $rel, 'attachment:' ) ) {
			return true;
		}
		return $this->reapply_file_payload( $backup, $rel );
	}

	/**
	 * Откат/повторное применение правки записи (10i).
	 * original_content/edited_content для таких строк — JSON вида
	 * {title, content, status}; $field выбирает, куда катим: «до» или «после».
	 */
	private function apply_post_backup( array $backup, string $field ): bool {
		$post_id = (int) substr( (string) $backup['file_path'], 5 );
		$state   = json_decode( (string) ( $backup[ $field ] ?? '' ), true );
		if ( $post_id <= 0 || ! is_array( $state ) || ! isset( $state['content'] ) ) {
			return false;
		}
		if ( ! get_post( $post_id ) ) {
			return false; // запись уже удалена — откатывать некуда
		}
		// wp_update_post() — публичный API из wp-includes/post.php, он загружен
		// всегда: подключать ради него административный include было нечем.
		$payload = [ 'ID' => $post_id, 'post_content' => (string) $state['content'] ];
		if ( isset( $state['title'] ) ) {
			$payload['post_title'] = (string) $state['title'];
		}
		if ( isset( $state['status'] ) ) {
			$payload['post_status'] = (string) $state['status'];
		}
		foreach ( [ 'excerpt' => 'post_excerpt', 'name' => 'post_name', 'parent' => 'post_parent', 'menu_order' => 'menu_order' ] as $key => $column ) {
			if ( array_key_exists( $key, $state ) ) $payload[ $column ] = $state[ $key ];
		}
		$res = wp_update_post( wp_slash( $payload ), true );
		return ! is_wp_error( $res ) && (int) $res > 0;
	}

	/**
	 * 10q: Откат/повтор meta записи.
	 * file_path = meta:<post_id>:<key>, $field = original_content (откат) или edited_content (повтор).
	 * original_content=null => meta была создана (откат = удаление).
	 * edited_content=null => meta была удалена (повтор = удаление).
	 */
	private function restore_meta_backup( array $backup, string $field ): bool {
		$rel = (string) $backup['file_path'];
		// meta:<post_id>:<key>
		$parts = explode( ':', $rel, 3 );
		if ( count( $parts ) < 3 ) {
			return false;
		}
		$post_id = (int) $parts[1];
		$key     = $parts[2];
		if ( $post_id <= 0 || '' === $key ) {
			return false;
		}
		$value_json = $backup[ $field ] ?? null;
		if ( null === $value_json || '' === $value_json ) {
			// Откат создания = удаление meta.
			return delete_post_meta( $post_id, $key );
		}
		$value = json_decode( $value_json, true );
		// update_post_meta работает и для создания, и для обновления.
		$result = update_post_meta( $post_id, $key, $value );
		return false !== $result;
	}

	/**
	 * 10q: Откат/повтор опции.
	 * file_path = option:<name>, $field = original_content (откат) или edited_content (повтор).
	 */
	private function restore_option_backup( array $backup, string $field ): bool {
		$rel  = (string) $backup['file_path'];
		$name = substr( $rel, 7 ); // после «option:»
		if ( '' === $name ) {
			return false;
		}
		// Письмо wp.org (keys and salts): опции-учётные данные не восстанавливаются
		// и не удаляются из бэкапа — иначе откат чата может стереть или перезаписать
		// ключ AI-коннектора либо соль доступа. Записывать их агенту запрещено
		// на месте (wp_action), здесь закрывается обратный путь — restoration.
		$guard = __DIR__ . '/class-vibewp-option-guard.php';
		if ( is_readable( $guard ) ) {
			require_once $guard;
			if ( class_exists( 'VibeWP_Option_Guard' ) && VibeWP_Option_Guard::is_secret( $name ) ) {
				return false;
			}
		}
		$value_json = $backup[ $field ] ?? null;
		$missing = new stdClass();
		if ( null === $value_json || '' === $value_json ) {
			delete_option( $name );
			return get_option( $name, $missing ) === $missing;
		}
		$value = json_decode( $value_json, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) return false;
		if ( get_option( $name, $missing ) === $missing ) add_option( $name, $value );
		else update_option( $name, $value );
		$actual = get_option( $name, $missing );
		return $actual === $value || ( is_scalar( $actual ) && is_scalar( $value ) && (string) $actual === (string) $value );
	}

	/**
	 * 10q: Откат созданного вложения — удаление файла и записи.
	 */
	private function restore_attachment_backup( array $backup ): bool {
		$rel     = (string) $backup['file_path'];
		$post_id = (int) substr( $rel, 11 ); // после «attachment:»
		if ( $post_id <= 0 ) {
			return false;
		}
		if ( ! get_post( $post_id ) ) {
			return true; // уже удалён
		}
		// wp_delete_attachment() — публичная функция из wp-includes/post.php,
		// загружена на любом запросе; подключение админского файла не требовалось.
		$result = wp_delete_attachment( $post_id, true );
		return false !== $result;
	}

	/**
	 * 10q: Откат созданной записи — перенос в корзину.
	 */
	private function restore_newpost_backup( array $backup ): bool {
		$rel     = (string) $backup['file_path'];
		$post_id = (int) substr( $rel, 8 ); // после «newpost:»
		if ( $post_id <= 0 ) {
			return false;
		}
		if ( ! get_post( $post_id ) ) {
			return true; // уже удалена
		}
		// wp_trash_post() — публичный API, административный include ему не нужен.
		if ( 'trash' === get_post_status( $post_id ) ) return true;
		$result = wp_trash_post( $post_id );
		return $result && ( ! get_post( $post_id ) || 'trash' === get_post_status( $post_id ) );
	}

	/**
	 * 10q: Повторное применение созданной записи (newpost:).
	 * Откат переносит запись в корзину, поэтому сначала пробуем вернуть её оттуда —
	 * это сохраняет исходный ID и не плодит дубли. Если записи уже нет (корзину
	 * очистили) — воссоздаём из полного содержимого, сохранённого в edited_content
	 * (wp_insert_post выдаст новый ID).
	 */
	private function reapply_newpost_backup( array $backup ): bool {
		$post_id = (int) substr( (string) $backup['file_path'], 8 ); // после «newpost:»
		// wp_insert_post()/wp_untrash_post() — публичный API ядра, загруженный на
		// любом запросе; дополнительных админских файлов ради них подключать не нужно.
		// 1) Запись жива (скорее всего в корзине после отката) — возвращаем без дубля.
		if ( $post_id > 0 && get_post( $post_id ) ) {
			if ( 'trash' === get_post_status( $post_id ) && false === wp_untrash_post( $post_id ) ) {
				return false;
			}
			// wp_untrash_post может вернуть запись как draft (если _wp_trash_meta_status пуст),
			// поэтому явно восстанавливаем исходный статус, сохранённый в бэкапе.
			$state0 = json_decode( (string) ( $backup['edited_content'] ?? '' ), true );
			$want   = ( is_array( $state0 ) && ! empty( $state0['status'] ) ) ? (string) $state0['status'] : 'draft';
			clean_post_cache( $post_id );
			if ( get_post_status( $post_id ) !== $want ) {
				$result = wp_update_post( [ 'ID' => $post_id, 'post_status' => $want ], true );
				if ( is_wp_error( $result ) || ! $result ) return false;
			}
			return get_post_status( $post_id ) === $want;
		}
		// 2) Записи больше нет — воссоздаём из сохранённого содержимого.
		$state = json_decode( (string) ( $backup['edited_content'] ?? '' ), true );
		if ( ! is_array( $state ) || '' === (string) ( $state['post_type'] ?? '' ) ) {
			return false;
		}
		$payload = [
			'post_type'    => (string) $state['post_type'],
			'post_title'   => (string) ( $state['title'] ?? '' ),
			'post_content' => (string) ( $state['content'] ?? '' ),
			'post_status'  => (string) ( $state['status'] ?? 'draft' ),
		];
		if ( '' !== (string) ( $state['name'] ?? '' ) ) {
			$payload['post_name'] = (string) $state['name'];
		}
		if ( '' !== (string) ( $state['excerpt'] ?? '' ) ) {
			$payload['post_excerpt'] = (string) $state['excerpt'];
		}
		if ( ! empty( $state['parent'] ) ) {
			$payload['post_parent'] = (int) $state['parent'];
		}
		if ( ! empty( $state['menu_order'] ) ) {
			$payload['menu_order'] = (int) $state['menu_order'];
		}
		$new_id = wp_insert_post( wp_slash( $payload ), true );
		if ( is_wp_error( $new_id ) || ! $new_id ) return false;
		// Future undo must address the recreated object, not the deleted original ID.
		$this->db->update( $this->t_backups, [ 'file_path' => 'newpost:' . $new_id ], [ 'id' => (int) $backup['id'] ], [ '%s' ], [ '%d' ] );
		return true;
	}

	/**
	 * Откатить последний применённый бэкап чата (для авто-отката при фатале).
	 * Возвращает путь откаченного файла или null.
	 */
	public function rollback_last_applied( int $chat_id ): ?string {
		$rows = $this->list_applied_backups_desc( $chat_id );
		foreach ( $rows as $b ) {
			if ( $this->restore_backup_files( $b ) ) {
				$this->mark_backup_rolled_back( (int) $b['id'] );
				return (string) $b['file_path'];
			}
		}
		return null;
	}

	/**
	 * Пакетный откат ВСЕХ применённых изменений чата (от свежих к старым,
	 * чтобы более ранние бэкапы того же файла перетёрли поздние).
	 * Возвращает список откаченных путей.
	 */
	public function rollback_chat( int $chat_id ): array {
		$restored = [];
		foreach ( $this->list_applied_backups_desc( $chat_id ) as $b ) {
			if ( $this->restore_backup_files( $b ) ) {
				$this->mark_backup_rolled_back( (int) $b['id'] );
				$restored[] = (string) $b['file_path'];
			}
		}
		return $restored;
	}

	/**
	 * Пакетное повторное применение ВСЕХ откаченных изменений чата (кнопка «Вернуть всё»).
	 * Парная операция к rollback_chat: берёт только те строки, что можно применить заново
	 * (delete или с сохранённым edited_content), от старых к свежим, чтобы поздние правки
	 * того же файла перетёрли ранние. Возвращает список возвращённых путей.
	 */
	public function reapply_chat( int $chat_id ): array {
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT * FROM {$this->t_backups}
				 WHERE chat_id = %d AND applied = 0
				   AND ( action = 'delete' OR edited_content IS NOT NULL )
				 ORDER BY id ASC",
				$chat_id
			),
			ARRAY_A
		) ?? [];
		$reapplied = [];
		foreach ( $rows as $b ) {
			if ( $this->reapply_backup_files( $b ) ) {
				$this->mark_backup_applied( (int) $b['id'] );
				$reapplied[] = (string) $b['file_path'];
			}
		}
		return $reapplied;
	}

	/** Максимальный id бэкапа чата (0 если нет) — граница «текущего запуска». */
	public function max_backup_id( int $chat_id ): int {
		$max = $this->db->get_var(
			$this->db->prepare( "SELECT MAX(id) FROM {$this->t_backups} WHERE chat_id = %d", $chat_id )
		);
		return (int) $max;
	}

	/**
	 * Откат применённых изменений, созданных ПОСЛЕ заданного id (граница запуска).
	 * От свежих к старым. Возвращает список откаченных путей.
	 */
	public function rollback_run( int $chat_id, int $since_id ): array {
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT * FROM {$this->t_backups} WHERE chat_id = %d AND applied = 1 AND id > %d ORDER BY id DESC",
				$chat_id,
				$since_id
			),
			ARRAY_A
		) ?? [];
		$restored = [];
		foreach ( $rows as $b ) {
			if ( $this->restore_backup_files( $b ) ) {
				$this->mark_backup_rolled_back( (int) $b['id'] );
				$restored[] = (string) $b['file_path'];
			}
		}
		return $restored;
	}
}
