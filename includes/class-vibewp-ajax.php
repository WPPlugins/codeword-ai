<?php
/**
 * VibeWP_Ajax — все AJAX-эндпоинты плагина.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Ajax {

	private static ?VibeWP_Ajax $instance = null;

	public static function instance(): VibeWP_Ajax {
		if ( self::$instance === null ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	private function boot(): void {
		// Публичные AJAX-экшны: vibecodewp_* (WordPress.org).
		// Методы класса сохранены как vibewp_* (внутренняя реализация).
		$actions = [
			'vibecodewp_chats_list',
			'vibecodewp_chat_create',
			'vibecodewp_chat_messages',
			'vibecodewp_chat_archive',
			'vibecodewp_chat_restore',
			'vibecodewp_chat_rename',
			'vibecodewp_chat_favorite',
			'vibecodewp_chat_delete',
			'vibecodewp_send',
			'vibecodewp_confirm_gray',
			'vibecodewp_tick',
			'vibecodewp_capture',
			'vibecodewp_stop',
			'vibecodewp_files_list',
			'vibecodewp_rollback',
			'vibecodewp_reapply',
			'vibecodewp_rollback_all',
			'vibecodewp_reapply_all',
			'vibecodewp_rollback_run',
			'vibecodewp_revert_to',
			'vibecodewp_file_diff',
			'vibecodewp_set_mode',
			'vibecodewp_snapshot_rebuild',
			'vibecodewp_set_context_enabled',
			'vibecodewp_set_sandbox_enabled',
			'vibecodewp_chat_models',
			'vibecodewp_chat_credits',
			'vibecodewp_set_task_type',
			'vibecodewp_recommend_agent',
			'vibecodewp_set_plan_mode',
			'vibecodewp_set_plan_auto',
			'vibecodewp_plan_update',
			'vibecodewp_plan_approve',
			'vibecodewp_plan_cancel',
			'vibecodewp_upload_attachment',
			'vibecodewp_gateway_status',
			'vibecodewp_billing_checkout',
			'vibecodewp_billing_portal',
			'vibecodewp_activations_list',
			'vibecodewp_deactivate_activation',
			'vibecodewp_subscription_key',
			'vibecodewp_activate_with_key',
			'vibecodewp_tos_accept',
			'vibecodewp_tos_lang',
			'vibecodewp_auto_register',
			'vibecodewp_env_refresh',
			'vibecodewp_sandbox_status',
			'vibecodewp_sandbox_provision',
			'vibecodewp_sandbox_preview',
			'vibecodewp_sandbox_preview_html',
			'vibecodewp_sandbox_discard',
			'vibecodewp_sandbox_promote',
			'vibecodewp_preview_discard',
		];
		foreach ( $actions as $a ) {
			// Метод = старое имя (vibewp_*), экшн = новое (vibecodewp_*).
			$method = str_replace( 'vibecodewp_', 'vibewp_', $a );
			add_action( 'wp_ajax_' . $a, [ $this, $method ] );
		}
	}

	private function guard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noAccess' ) ], 403 );
		}
		check_ajax_referer( 'vibecodewp_admin', 'nonce' );
	}

	/**
	 * Удалить управляемый файл (загрузка в uploads/предпросмотр) без сырого unlink():
	 * штатный API WP — wp_delete_file() с 6.2, ниже — WP_Filesystem. Не фаталит на 6.0.
	 */
	private function delete_managed_file( string $abs ): bool {
		if ( '' === $abs || ! is_file( $abs ) ) {
			return true;
		}
		if ( function_exists( 'wp_delete_file' ) ) {
			wp_delete_file( $abs );
			return ! is_file( $abs );
		}
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			WP_Filesystem();
		}
		if ( $wp_filesystem instanceof WP_Filesystem_Base ) {
			$wp_filesystem->delete( $abs, false, 'f' );
		}
		return ! is_file( $abs );
	}

	/* ---------- СПИСОК / CRUD ЧАТОВ ---------- */

	public function vibewp_chats_list(): void {
		$this->guard();
		$store  = VibeWP_Store::instance();
		$active = $store->list_chats( 'active' );
		$arch   = $store->list_chats( 'archived' );
		wp_send_json_success( [ 'active' => $active, 'archived' => $arch ] );
	}

	public function vibewp_chat_create(): void {
		$this->guard();
		// Тарифный лимит активных чатов (Free — 5). Отсечка на сервере, а не только
		// в UI: иначе лимит обходится прямым AJAX-вызовом или вторым окном браузера.
		$limit = VibeWP_Gateway::chat_limit();
		if ( $limit > 0 && count( VibeWP_Store::instance()->list_chats( 'active' ) ) >= $limit ) {
			wp_send_json_error(
				[
					'code'    => 'chat_limit_reached',
					'limit'   => $limit,
					'message' => VibeWP_I18n::t( 'svc.chatLimitReached', [ $limit ] ),
				],
				403
			);
		}
		// Заголовок нового чата не переводим здесь: он хранится пустым, а подпись
		// «Новый чат» подставляется при выводе (ui.newChat). Иначе чат получил бы
		// название на языке момента создания и остался бы на нём после смены локали.
		$title = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		$id    = VibeWP_Store::instance()->create_chat( $title );
		wp_send_json_success( [ 'id' => $id ] );
	}

	public function vibewp_chat_messages(): void {
		$this->guard();
		$id = (int) ( $_POST['chat_id'] ?? 0 );
		if ( ! $id ) wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noChatId' ) ] );
		$chat = VibeWP_Store::instance()->get_chat( $id );
		if ( ! $chat ) wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.chatNotFound' ) ] );
		$store = VibeWP_Store::instance();
		$msgs  = $store->get_messages( $id );
		wp_send_json_success( [ 'chat' => $chat, 'messages' => $msgs, 'plan' => $store->get_plan( $id ), 'max_backup_id' => $store->max_backup_id( $id ) ] );
	}

	public function vibewp_chat_archive(): void {
		$this->guard();
		$id = (int) ( $_POST['chat_id'] ?? 0 );
		VibeWP_Store::instance()->set_chat_status( $id, 'archived' );
		wp_send_json_success();
	}

	public function vibewp_chat_restore(): void {
		$this->guard();
		$id = (int) ( $_POST['chat_id'] ?? 0 );
		VibeWP_Store::instance()->set_chat_status( $id, 'active' );
		wp_send_json_success();
	}

	public function vibewp_chat_rename(): void {
		$this->guard();
		$id    = (int) ( $_POST['chat_id'] ?? 0 );
		$title = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		// Пустым чат не переименовываем: он снова стал бы «дефолтным» и потерял бы
		// право на авто-заголовок по первому сообщению.
		if ( '' !== trim( $title ) ) {
			VibeWP_Store::instance()->rename_chat( $id, $title );
		}
		wp_send_json_success();
	}

	public function vibewp_chat_favorite(): void {
		$this->guard();
		$id  = (int) ( $_POST['chat_id'] ?? 0 );
		$fav = ! empty( $_POST['favorite'] );
		VibeWP_Store::instance()->set_chat_favorite( $id, $fav );
		wp_send_json_success( [ 'is_favorite' => $fav ? 1 : 0 ] );
	}

	public function vibewp_chat_delete(): void {
		$this->guard();
		$id = (int) ( $_POST['chat_id'] ?? 0 );
		VibeWP_Store::instance()->delete_chat( $id );
		wp_send_json_success();
	}

	/* ---------- ОТПРАВКА СООБЩЕНИЯ (старт) И ШАГИ ЦИКЛА ---------- */

	/**
	 * Нормализация текста запроса — проверка по сути поля, а не по шаблону.
	 *
	 * Поле «сообщение» — промпт: пользователь сознательно присылает фрагменты
	 * HTML, PHP и SQL, и любой санитайзер, вырезающий теги
	 * (sanitize_textarea_field(), wp_kses*()), испортил бы сам запрос, то есть
	 * работу агента. Поэтому здесь убирается только то, что реально опасно или
	 * бесполезно: байт NUL, не-UTF-8 последовательности, Windows-переоды строк и
	 * избыточная длина. Наружу текст уходит экранированным: PHP-шаблоны —
	 * esc_html()/esc_attr(), JS пишет содержимое через textContent (innerHTML для
	 * пользовательских данных в этом плагине не используется).
	 */
	/**
	 * Имя вложения из JSON пользователя. Оно уходит и в meta сообщения
	 * (рендерится в бабле), и в текст промпта. Управляющие символы и переводы
	 * строк вырезаются: иначе файл с именем вида «x] [SYSTEM: …» подмешивал
	 * в промпт собственную служебную строку с новой строки.
	 */
	private static function sanitize_attachment_name( $value ): string {
		$value = sanitize_text_field( (string) $value );
		$value = preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', (string) $value );
		$value = trim( (string) $value );
		if ( '' === $value ) {
			$value = 'file';
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 180 ) : substr( $value, 0, 180 );
	}

	/** data:URL картинки: только формат данных изображения, иначе — пусто. */
	private static function sanitize_attachment_data_url( string $value ): string {
		if ( '' === $value ) {
			return '';
		}
		// Длина здесь не ограничивается: за бюджет изображения отвечает
		// VibeWP_Store::IMAGE_BUDGET_BYTES при сборке payload'а.
		return preg_match( '~^data:image/[a-z0-9.+-]{1,32};base64,[A-Za-z0-9+/=]+$~D', $value ) ? $value : '';
	}

	/** MIME вложения: вид image/<поддомен>, иначе прежний дефолт image/jpeg. */
	private static function sanitize_attachment_mime( string $value ): string {
		$value = strtolower( trim( sanitize_text_field( $value ) ) );
		return preg_match( '#^image/[a-z0-9.+-]{1,32}$#', $value ) ? $value : 'image/jpeg';
	}

	/**
	 * Поля вложения из JSON: всё, кроме content, чистится прямо на чтении.
	 *
	 * content — это ДАННЫЕ для агента (пользователь прикладывает HTML/CSS/XML),
	 * теги в нём сохраняются намеренно, поэтому он сюда не попадает и нормализуется
	 * отдельно через normalize_prompt(). Остальные поля служебные (type, name,
	 * original_name, mime, data_url): они чистятся здесь и дополнительно проходят
	 * строгие проверки ниже по коду.
	 */
	private static function sanitize_attachment_fields( $att ): array {
		if ( ! is_array( $att ) ) {
			return [];
		}
		$out = [];
		foreach ( $att as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key ) {
				continue;
			}
			if ( 'content' === $key ) {
				$out['content'] = is_scalar( $value ) ? (string) $value : '';
				continue;
			}
			if ( is_array( $value ) ) {
				$out[ $key ] = map_deep( $value, 'sanitize_text_field' );
			} elseif ( is_scalar( $value ) ) {
				$out[ $key ] = sanitize_textarea_field( (string) $value );
			}
		}
		return $out;
	}

	/**
	 * Нормализация пользовательского текста (промт и содержимое текстовых вложений).
	 *
	 * Что здесь sanitize, а что нет — принципиально: вырезаются только байты, не
	 * являющиеся валидным текстом (NUL, control-символы кроме табуляции и переводов
	 * строк, не-UTF-8 последовательности), плюс потолок длины. HTML/CSS-разметка
	 * СОХРАНЯЕТСЯ намеренно: промт агента — это данные, а не разметка для показа
	 * (пользователь просит «оберни это в <div>», прикладывает XML или фрагмент
	 * style.css). Любое удаление тегов здесь (wp_kses/sanitize_text_field) ломает
	 * основной сценарий плагина. Отдача в интерфейс идёт через escapeHtml в admin.js
	 * (formatText/renderMarkdown экранируют leaf-блоки), в БД значение уходит
	 * подготовленным запросом через $wpdb, наружу — только JSON этому же
	 * администратору (guard(): manage_options + nonce).
	 */
	private static function normalize_prompt( string $text, int $max = 200000 ): string {
		$text = str_replace( [ "\r\n" ], [ "\n" ], $text );
		/*
		 * Невалидные UTF-8 последовательности ВЫРЕЗАЮТСЯ (iconv //IGNORE), а не
		 * заменяются на U+FFFD: промт обязан остаться тем текстом, что ввёл
		 * пользователь. Проверка — собственный детектор, а НЕ ядровый
		 * wp_check_invalid_utf8(): он возвращает исходную строку для ВАЛИДНОГО ввода
		 * и пустую строку для НЕВАЛИДНОГО, из-за чего условие легко перепутать
		 * знаком (в 0.10.99 так и случилось: битые байты проходили чистку мимо).
		 */
		$valid = function_exists( 'mb_check_encoding' )
			? mb_check_encoding( $text, 'UTF-8' )
			: (bool) preg_match( '!!u', $text );
		if ( ! $valid ) {
			$text = (string) iconv( 'UTF-8', 'UTF-8//IGNORE', $text );
		}
		// Control-байты (кроме \t и \n) не имеют смысла в тексте запроса и умеют
		// ломать терминалы/логи: NUL, BEL, ESC и прочие вырезаются.
		$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text ) ?? '';
		if ( $max > 0 ) {
			$len = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
			if ( $len > $max ) {
				$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
			}
		}
		return trim( $text );
	}

	public function vibewp_send(): void {
		$this->guard();
		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		$text    = self::normalize_prompt( (string) wp_unslash( $_POST['message'] ?? '' ) );
		if ( ! $chat_id ) {
			$chat_id = VibeWP_Store::instance()->create_chat();
		}

		// Обработка прикреплённых файлов (v0.10.8).
		$attachments_raw = $_POST['attachments'] ?? '';
		$attachments_data = null; // Сохраняем для meta.
		if ( $attachments_raw ) {
			// Снимаем экранирование: wp_magic_quotes() добавил слэши к кавычкам JSON,
			// а URLSearchParams экранирует их сверху. Разэкранируем ровно один раз.
			$attachments_raw = wp_unslash( $attachments_raw );
			$attachments = json_decode( $attachments_raw, true );
			// json_decode не санитайзит: КАЖДОЕ поле вложения чистится сразу здесь, до
			// любого использования. Исключение — content (данные для агента, теги в нём
			// сохраняются намеренно): он нормализуется отдельно ниже.
			$attachments = is_array( $attachments ) ? array_map( [ __CLASS__, 'sanitize_attachment_fields' ], $attachments ) : [];
			if ( $attachments ) {
				$attachments_data = []; // Для сохранения в meta.
				foreach ( $attachments as $att ) {
					if ( ! is_array( $att ) ) {
						continue;
					}
					$type = (string) ( $att['type'] ?? '' );
					if ( ! in_array( $type, [ 'text', 'image' ], true ) ) {
						continue; // неизвестный род вложения не попадает ни в промпт, ни в meta
					}
					$name = self::sanitize_attachment_name( $att['name'] ?? 'file' );
					// Полное имя, которое дал пользователь: на диске файл лежит под
					// очищенным уникальным именем, а в бабле сообщения обязано
					// показываться исходное.
					$orig = self::sanitize_attachment_name( $att['original_name'] ?? '' );
					if ( '' === $orig ) {
						$orig = $name;
					}
					if ( 'text' === $type && ! empty( $att['content'] ) ) {
						// Текстовый файл: добавляем содержимое в текст сообщения.
						// Содержимое файла идёт в промпт, поэтому проходит ту же нормализацию,
						// что и текст запроса (NUL, валидный UTF-8, потолок длины). Метка файла
						// раньше была хардкодной русской строкой в коде — теперь из словаря.
						$text .= "\n\n" . VibeWP_I18n::t( 'ui.promptFileMarker', [ $orig ] ) . "\n"
							. self::normalize_prompt( (string) $att['content'] );
						// Содержимое в meta не пишем (он уже в тексте сообщения), но имя
						// обязательно: иначе скрепка в бабле была бы только у картинок.
						$attachments_data[] = [
							'type'          => 'text',
							'name'          => $name,
							'original_name' => $orig,
						];
					} elseif ( 'image' === $type ) {
						// Картинка: сохраняем для meta (не добавляем в текст).
						$attachments_data[] = [
							'type' => 'image',
							'name' => $name,
							'original_name' => $orig,
							'data_url' => self::sanitize_attachment_data_url( (string) ( $att['data_url'] ?? '' ) ),
							'mime' => self::sanitize_attachment_mime( (string) ( $att['mime'] ?? '' ) ),
						];
					}
				}
			}
		}

		// Картинка/файл без текста — полноценное сообщение (мультимодальность):
		// пустым считаем только запрос без текста И без вложений.
		if ( $text === '' && empty( $attachments_data ) ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.emptyMessage' ) ] );
		}
		// Граница «текущего запуска»: все бэкапы, созданные во время работы агента,
		// получат id больше этого — используется безопасным стопом для точечного отката.
		$base   = VibeWP_Store::instance()->max_backup_id( $chat_id );
		$agent  = new VibeWP_Agent();
		// run_id промпта пришёл от клиента: привязываем его сразу, чтобы шлюз мог
		// посчитать именно пользовательский запрос, а не число шагов агента.
		$run_id = sanitize_text_field( (string) wp_unslash( $_POST['run_id'] ?? '' ) );
		if ( '' !== $run_id ) {
			$agent->set_run_id( $run_id );
		}
		$result = $agent->start( $chat_id, $text );
		if ( ! empty( $result['error'] ) ) {
			wp_send_json_error( [ 'message' => $result['error'] ] );
		}
		// Точка возврата «как в Курсоре»: фиксируем границу бэкапов в meta
		// пользовательского сообщения, чтобы позже откатить файлы и данные
		// ровно к этому промту (все бэкапы запуска имеют id > $base).
		if ( ! empty( $result['message_id'] ) ) {
			$meta_update = [ 'base_backup_id' => $base ];
			// Сохраняем attachments в meta для мультимодальности.
			if ( $attachments_data ) {
				$meta_update['attachments'] = $attachments_data;
			}
			VibeWP_Store::instance()->merge_message_meta( (int) $result['message_id'], $meta_update );
		}
		$result['base_backup_id'] = $base;
		wp_send_json_success( $result );
	}

	/**
	 * Подтверждение серой зоны: пользователь принял риски — разблокируем цикл.
	 * Снимаем needs_confirmation с исходного user-сообщения (чтобы классификация
	 * опиралась на оригинальный текст задачи), затем клиент стартует tick.
	 */
	public function vibewp_confirm_gray(): void {
		$this->guard();
		$chat_id  = (int) ( $_POST['chat_id'] ?? 0 );
		$accepted = ! empty( $_POST['accept'] );
		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noChatId' ) ] );
		}
		$store = VibeWP_Store::instance();
		if ( ! $accepted ) {
			// Отказ от рискованной задачи — помечаем ожидание снятым, цикл не стартует.
			$store->confirm_pending_gray( $chat_id );
			$store->add_message( $chat_id, 'assistant', VibeWP_I18n::t( 'svc.grayDeclined' ), [ VibeWP_Meta::ZONE => 'gray_declined' ] );
			wp_send_json_success( [ 'chat_id' => $chat_id, 'declined' => true ] );
		}
		$id = $store->confirm_pending_gray( $chat_id );
		wp_send_json_success( [ 'chat_id' => $chat_id, 'message_id' => $id, 'confirmed' => true ] );
	}

	/**
	 * Один шаг агента. Клиент дёргает в цикле, пока done=false,
	 * и инкрементально показывает new_messages.
	 */
	public function vibewp_tick(): void {
		$this->guard();
		@set_time_limit( 120 );
		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		$cursor  = (int) ( $_POST['cursor'] ?? 0 );
		$run_id  = sanitize_text_field( wp_unslash( $_POST['run_id'] ?? '' ) );
		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noChatId' ) ] );
		}
		// Страховка: если шаг упадёт с фаталом, в чате остаётся запись с незакрытыми tool_calls
		// и UI крутится вечно. Пишем ошибку в историю — следующий tick её залечит.
		register_shutdown_function(
			function () use ( $chat_id ) {
				$e = error_get_last();
				if ( $e && in_array( $e['type'], [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ], true ) ) {
					VibeWP_Store::instance()->add_message(
						$chat_id,
						'assistant',
						'⚠️ ' . VibeWP_I18n::t( 'svc.stepFatal', [ $e['message'] ] ),
						[ VibeWP_Meta::ERROR => true, VibeWP_Meta::FATAL => true ]
					);
				}
			}
		);
		$agent = new VibeWP_Agent();
		if ( '' !== $run_id ) {
			$agent->set_run_id( $run_id );
		}
		// 25d: перед шагом — проверка целостности active_plugins. В нормальном состоянии
		// это один SELECT; если предыдущий шаг испортил список, чиним молча (без сообщений
		// в чат: лишний assistant-ход без tool_calls модель прочитала бы как остановку) и
		// пишем событие в журнал guard'а.
		VibeWP_KernelGuard::ensure_alive( 'tick' );
		$tick_result = $agent->tick( $chat_id, $cursor );
		// Для скрытия «Вернуть без изменений: клиенту нужен текущий максимум бэкапов.
		if ( ! empty( $tick_result['done'] ) ) {
			$store = VibeWP_Store::instance();
			// План закрыт (выполнен или заблокирован) ⇒ снимаем режим «План» и «Автовыполнение».
			// Иначе тумблер «залипает» включённым, и следующее короткое сообщение (например
			// «перенеси на боевой сайт») снова полезет строить план — инцидент чата #28, где
			// такой паразитный ребилд упал в plan_failed. Доработки идут напрямую; новую
			// комплексную задачу пользователь снова включит «План» вручную (а объективно
			// сложную задачу и с выключенным тумблером поймает VibeWP_Plan::required()).
			$plan = $store->get_plan( $chat_id );
			$pm   = $store->get_chat_plan_mode( $chat_id );
			$pa   = $store->get_chat_plan_auto( $chat_id );
			if ( is_array( $plan ) && VibeWP_Plan::is_terminal( $plan ) ) {
				if ( $pm ) {
					$store->set_chat_plan_mode( $chat_id, false );
					$pm = false;
				}
				if ( $pa ) {
					$store->set_chat_plan_auto( $chat_id, false );
					$pa = false;
				}
			}
			$tick_result['max_backup_id'] = $store->max_backup_id( $chat_id );
			// Авторитетное состояние тумблеров — клиент гасит их живьём, без переоткрытия чата.
			$tick_result['plan_mode'] = $pm;
			$tick_result['plan_auto'] = $pa;
		}
		wp_send_json_success( $tick_result );
	}

	/**
	 * Завершение захвата «look»: браузер снял скриншот (или прислал честную
	 * ошибку) — заполняем pending tool-сообщение и продолжаем тик с его id.
	 * fast/auto — картинка уходит в контекст агента; deep — ревью через Flash.
	 */
	public function vibewp_capture(): void {
		$this->guard();
		@set_time_limit( 120 );
		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		$run_id  = sanitize_text_field( wp_unslash( $_POST['run_id'] ?? '' ) );
		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noChatId' ) ] );
		}

		$capture_error = sanitize_text_field( wp_unslash( (string) ( $_POST['capture_error'] ?? '' ) ) );
		$capture_raw   = wp_unslash( (string) ( $_POST['capture'] ?? '' ) );
		// Честные факты кадра от браузера: что снято (регион/страница), найден ли
		// селектор, обрезан ли кадр. Сервер включает их в результат инструмента,
		// чтобы модель не принимала снимок верха страницы за всю страницу.
		$capture_meta  = json_decode( sanitize_textarea_field( wp_unslash( (string) ( $_POST['capture_meta'] ?? '' ) ) ), true );
		// json_decode не санитайзит: очищаем каждое строковое поле рекурсивно
		// (числа/булевы приводятся ниже в capture_facts).
		$capture_meta  = is_array( $capture_meta ) ? map_deep( $capture_meta, 'sanitize_text_field' ) : [];
		$data_url      = '';
		$mime          = 'image/png';

		if ( '' === $capture_error ) {
			// Строгий формат data URL: только картинки, только base64, без постороннего мусора.
			if ( ! preg_match( '~^data:(image/[a-z0-9.+-]+);base64,([A-Za-z0-9+/=\r\n]+)$~i', $capture_raw, $m ) ) {
				wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.captureBadPayload' ) ] );
			}
			// Лимит сервера запасом к клиентскому (~1.2 МБ PNG/JPEG): защита от раздутого POST.
			if ( strlen( $capture_raw ) > 6 * 1024 * 1024 ) {
				wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.captureTooBig' ) ] );
			}
			$mime     = strtolower( $m[1] );
			$data_url = 'data:' . $mime . ';base64,' . str_replace( [ "\r", "\n" ], '', $m[2] );
		}

		$agent = new VibeWP_Agent();
		if ( '' !== $run_id ) {
			$agent->set_run_id( $run_id );
		}
		// Страховка от фатала внутри тика — та же, что в vibewp_tick.
		register_shutdown_function(
			function () use ( $chat_id ) {
				$e = error_get_last();
				if ( $e && in_array( $e['type'], [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ], true ) ) {
					VibeWP_Store::instance()->add_message(
						$chat_id,
						'assistant',
						'⚠️ ' . VibeWP_I18n::t( 'svc.stepFatal', [ $e['message'] ] ),
						[ VibeWP_Meta::ERROR => true, VibeWP_Meta::FATAL => true ]
					);
				}
			}
		);
		VibeWP_KernelGuard::ensure_alive( 'tick' );

		$cursor = $agent->complete_capture( $chat_id, $data_url, $mime, $capture_error, $capture_meta );
		if ( null === $cursor ) {
			// Ожидающего захвата нет (повторный POST / чужая гонка) — не падаем,
			// отдаём пустой тик-результат, клиент продолжит обычный цикл.
			wp_send_json_success( [ 'done' => true, 'cursor' => 0, 'new_messages' => [], 'steps' => 0, 'stale_capture' => true ] );
		}
		// Захваченный шаг перезаписан СОВПАДАЮЩИМ id (complete_capture обновляет
		// pending-сообщение), поэтому он не попадёт в new_messages последующих тиков.
		// Без этой строки карточка шага вживую осталась бы «ожидает скриншот»
		// до перезагрузки чата, хотя картинка агенту уже ушла (регресс look).
		$resolved_message = VibeWP_Store::instance()->get_message( (int) $cursor );
		$tick_result = $agent->tick( $chat_id, $cursor );
		if ( $resolved_message ) {
			$tick_result['resolved_message'] = $resolved_message;
		}

		if ( ! empty( $tick_result['done'] ) ) {
			$store = VibeWP_Store::instance();
			$plan  = $store->get_plan( $chat_id );
			$pm    = $store->get_chat_plan_mode( $chat_id );
			$pa    = $store->get_chat_plan_auto( $chat_id );
			if ( is_array( $plan ) && VibeWP_Plan::is_terminal( $plan ) ) {
				if ( $pm ) {
					$store->set_chat_plan_mode( $chat_id, false );
					$pm = false;
				}
				if ( $pa ) {
					$store->set_chat_plan_auto( $chat_id, false );
					$pa = false;
				}
			}
			$tick_result['max_backup_id'] = $store->max_backup_id( $chat_id );
			$tick_result['plan_mode']     = $pm;
			$tick_result['plan_auto']     = $pa;
		}
		wp_send_json_success( $tick_result );
	}

	/* ---------- ИЗМЕНЁННЫЕ ФАЙЛЫ / ROLLBACK ---------- */

	public function vibewp_files_list(): void {
		$this->guard();
		$id = (int) ( $_POST['chat_id'] ?? 0 );
		$rows = VibeWP_Store::instance()->list_chat_backups( $id );
		wp_send_json_success( [ 'files' => $rows ] );
	}

	/**
	 * Diff одного изменения: содержимое бэкапа (до правки) vs текущий файл.
	 * Для рендера построчного diff в модалке «Изменённые файлы».
	 */
	public function vibewp_file_diff(): void {
		$this->guard();
		$backup_id = (int) ( $_POST['backup_id'] ?? 0 );
		$backup    = VibeWP_Store::instance()->get_backup( $backup_id );
		if ( ! $backup ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.backupNotFound' ) ] );
		}
		$rel = ltrim( str_replace( '\\', '/', (string) $backup['file_path'] ), '/' );
		// 10i: у правки контента записи нет файла — сравниваем сохранённый JSON с текущим состоянием БД.
		if ( 0 === strpos( $rel, 'post:' ) ) {
			wp_send_json_success( $this->post_backup_diff( $backup ) );
		}
		// Логические правки (native:, option:, meta:, attachment:, newpost:, sandbox:) файла
		// не имеют вообще: прежний whitelist отклонял их как «файл вне wp-content», и чип
		// native_edit нельзя было ни посмотреть, ни откатить (8095, ручной прогон).
		if ( VibeWP_Store::is_logical_backup_path( $rel ) ) {
			wp_send_json_success( $this->logical_backup_diff( $backup ) );
		}
		$abs = VibeWP_Store::resolve_backup_target( $rel );
		if ( null === $abs ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.fileOutsideContent' ) ] );
		}
		$original = ( 'create' === $backup['action'] ) ? '' : (string) $backup['original_content'];
		$current  = is_file( $abs ) ? (string) file_get_contents( $abs ) : '';
		wp_send_json_success(
			[
				'file_path' => $backup['file_path'],
				'action'    => $backup['action'],
				'applied'   => (int) $backup['applied'],
				'original'  => $original,
				'current'   => $current,
			]
		);
	}

	public function vibewp_rollback(): void {
		$this->guard();
		$backup_id = (int) ( $_POST['backup_id'] ?? 0 );
		$backup    = VibeWP_Store::instance()->get_backup( $backup_id );
		if ( ! $backup ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.backupNotFound' ) ] );
		}
		$store = VibeWP_Store::instance();
		if ( (int) $backup['applied'] === 0 ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.alreadyRolledBack' ) ] );
		}
		// Единый диспетчер стора: логические правки (БД/песочница) и файловые.
		// Файловую запись делает трейт VibeWP_File_Backups: в Pro — реальное
		// восстановление, в Lite сборка подменяет трейт заглушкой (файловых
		// правок в Lite нет, писать некуда).
		if ( ! $store->restore_backup_files( $backup ) ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.restoreFailed' ) ] );
		}
		$store->mark_backup_rolled_back( $backup_id );
		wp_send_json_success( [ 'restored' => $backup['file_path'] ] );
	}

	/**
	 * Диф логической (не файловой) правки. Живым состоянием считается edited_content
	 * пока правка применена и original_content после отката — иного источника истины
	 * у этих путей нет; UI помечает их как logical и не зовёт файловый сравнитель.
	 */
	private function logical_backup_diff( array $backup ): array {
		$pretty = static function ( $raw ): string {
			if ( null === $raw || '' === (string) $raw ) {
				return '';
			}
			$state = json_decode( (string) $raw, true );
			if ( ! is_array( $state ) ) {
				return (string) $raw;
			}
			if ( isset( $state['content'] ) && is_string( $state['content'] ) ) {
				return $state['content'];
			}
			return (string) wp_json_encode( $state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		};
		$applied = (int) ( $backup['applied'] ?? 0 );
		return [
			'file_path' => (string) $backup['file_path'],
			'action'    => (string) $backup['action'],
			'applied'   => $applied,
			'original'  => $pretty( $backup['original_content'] ?? null ),
			'current'   => $pretty( $applied > 0 ? ( $backup['edited_content'] ?? null ) : ( $backup['original_content'] ?? null ) ),
			'logical'   => true,
		];
	}

	/**
	 * 10i: diff для бэкапа правки записи (file_path = post:<ID>, original/edited — JSON).
	 * «Текущим» считается живой post_content, поэтому после отката diff пустеет сам.
	 */
	private function post_backup_diff( array $backup ): array {
		$pick      = static function ( $json ): string {
			$state = json_decode( (string) $json, true );
			return is_array( $state ) && isset( $state['content'] ) ? (string) $state['content'] : '';
		};
		$post_id   = (int) substr( (string) $backup['file_path'], 5 );
		$current   = get_post_field( 'post_content', $post_id );
		return [
			'file_path' => $backup['file_path'],
			'action'    => $backup['action'],
			'applied'   => (int) $backup['applied'],
			'original'  => $pick( $backup['original_content'] ?? '' ),
			'current'   => null !== $current ? (string) $current : $pick( $backup['edited_content'] ?? '' ),
		];
	}

	/**
	 * Пакетный откат ВСЕХ изменений чата (кнопка «Откатить всё»).
	 * Восстанавливает файлы от свежих бэкапов к старым.
	 */
	public function vibewp_rollback_all(): void {
		$this->guard();
		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noChatId' ) ] );
		}
		$restored = VibeWP_Store::instance()->rollback_chat( $chat_id );
		wp_send_json_success( [ 'restored' => $restored, 'count' => count( $restored ) ] );
	}

	/**
	 * «Вернуть всё»: повторно применить ВСЕ откаченные изменения чата
	 * (парная операция к vibewp_rollback_all).
	 */
	public function vibewp_reapply_all(): void {
		$this->guard();
		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noChatId' ) ] );
		}
		$reapplied = VibeWP_Store::instance()->reapply_chat( $chat_id );
		wp_send_json_success( [ 'reapplied' => $reapplied, 'count' => count( $reapplied ) ] );
	}

	/**
	 * «Применить снова»: повторно применить ранее откаченное изменение
	 * (записывает edited_content или, для delete, снова удаляет файл).
	 */
	public function vibewp_reapply(): void {
		$this->guard();
		$backup_id = (int) ( $_POST['backup_id'] ?? 0 );
		$store     = VibeWP_Store::instance();
		$backup    = $store->get_backup( $backup_id );
		if ( ! $backup ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.backupNotFound' ) ] );
		}
		if ( (int) $backup['applied'] === 1 ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.alreadyApplied' ) ] );
		}
		// Парный откату redo: логические правки применяет обратно стор.
		// Отдельная честность: вложение откатывается удалением, а его байты нигде не
		// хранятся, поэтому «применить снова» физически невозможно. Стор на это
		// отвечает true («нечего делать»), и UI молча рапортовал успех — этого быть не
		// должно: refusal обязан называть причину.
		if ( 0 === strpos( (string) $backup['file_path'], 'attachment:' ) ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.reapplyAttachment' ), 'code' => 'reapply_impossible' ] );
		}
		if ( $store->is_logical_backup_path( (string) $backup['file_path'] ) ) {
			if ( ! $store->reapply_backup_files( $backup ) ) {
				wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.reapplyFailed' ) ] );
			}
			$store->mark_backup_applied( $backup_id );
			wp_send_json_success( [ 'reapplied' => $backup['file_path'] ] );
		}
		// Whitelist и запись — внутри стора/трейта (resolve_backup_target);
		// в Lite файловая ветка трейта — заглушка, повтор файловой правки невозможен.
		if ( ! $store->reapply_backup_files( $backup ) ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.reapplyFailed' ) ] );
		}
		$store->mark_backup_applied( $backup_id );
		wp_send_json_success( [ 'reapplied' => $backup['file_path'] ] );
	}

	/**
	 * Безопасная остановка: клиент больше не дёргает tick (текущий шаг доделан).
	 * Фиксируем маркер «Остановлено», проверяем здоровье сайта и возвращаем
	 * результат — по нему UI предлагает откат запуска при фатале/ошибке.
	 */
	public function vibewp_stop(): void {
		$this->guard();
		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noChatId' ) ] );
		}
		$store = VibeWP_Store::instance();
		$store->add_message( $chat_id, 'assistant', '⏹ ' . VibeWP_I18n::t( 'svc.stopped' ), [ VibeWP_Meta::STOPPED => true ] );
		$health = ( new VibeWP_Tools() )->execute( 'health_check', [ 'path' => '/' ], $chat_id );
		wp_send_json_success(
			[
				VibeWP_Meta::STOPPED => true,
				'health'  => [
					'ok'        => ! empty( $health['ok'] ),
					'php_fatal' => ! empty( $health['php_fatal'] ),
					'checks'    => $health['checks'] ?? [],
				],
			]
		);
	}

	/**
	 * Откат изменений ЭТОГО запуска (бэкапы с id > since). Вызывается из баннера
	 * после безопасной остановки, если проверка здоровья не прошла.
	 */
	public function vibewp_rollback_run(): void {
		$this->guard();
		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		$since   = (int) ( $_POST['since'] ?? 0 );
		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noChatId' ) ] );
		}
		$restored = VibeWP_Store::instance()->rollback_run( $chat_id, $since );
		wp_send_json_success( [ 'restored' => $restored, 'count' => count( $restored ) ] );
	}

	/**
	 * Возврат к промту («как в Курсоре»): откатывает файлы, созданные во время
	 * этого промта и позже (since = meta.base_backup_id), и удаляет сам промт
	 * вместе со всеми последующими сообщениями. Для первого сообщения чата это
	 * фактически полный откат.
	 */
	public function vibewp_revert_to(): void {
		$this->guard();
		$chat_id    = (int) ( $_POST['chat_id'] ?? 0 );
		$message_id = (int) ( $_POST['message_id'] ?? 0 );
		if ( ! $chat_id || ! $message_id ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noChatId' ) ] );
		}
		$store = VibeWP_Store::instance();
		$msg   = $store->get_message( $message_id );
		if ( ! $msg || (int) $msg['chat_id'] !== $chat_id ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.chatNotFound' ) ] );
		}
		// Без сохранённой границы не откатываем: since=0 снёс бы все файлы чата.
		if ( ! array_key_exists( 'base_backup_id', $msg['meta'] ) ) {
			wp_send_json_error( [ 'code' => 'no_checkpoint', 'message' => VibeWP_I18n::t( 'svc.noCheckpoint' ) ] );
		}
		$since    = (int) $msg['meta']['base_backup_id'];
		$restored = $store->rollback_run( $chat_id, $since );
		$deleted  = $store->delete_messages_from( $chat_id, $message_id );
		wp_send_json_success( [ 'restored' => count( $restored ), 'deleted' => $deleted ] );
	}

	/**
	 * Переключение режима работы LLM (fast/auto/deep). Сохраняет в wp_options, сбрасывает кеш Config.
	 */
	public function vibewp_set_mode(): void {
		$this->guard();
		$mode = sanitize_text_field( wp_unslash( $_POST['mode'] ?? '' ) );
		if ( '' === $mode || ! in_array( $mode, VibeWP_Config::MODES, true ) ) {
			wp_send_json_error( [ 'message' => 'Invalid mode specified' ] );
		}
		$ok = VibeWP_Config::set_active_mode( $mode );
		if ( ! $ok ) {
			wp_send_json_error( [ 'message' => 'Failed to save mode' ] );
		}
		VibeWP_Config::reset();
		wp_send_json_success( [
			'mode' => $mode,
		] );
	}

	/**
	 * Пересборка контекст-снимка сайта.
	 */
	public function vibewp_snapshot_rebuild(): void {
		$this->guard();

		if ( ! class_exists( 'VibeWP_SiteSnapshot' ) ) {
			wp_send_json_error( [ 'message' => 'Snapshot class not found' ] );
		}

		$snapshot = new VibeWP_SiteSnapshot();
		$data     = $snapshot->rebuild();

		if ( empty( $data ) ) {
			wp_send_json_error( [ 'message' => 'Snapshot rebuild failed' ] );
		}

		wp_send_json_success( [
			// rebuild() наружу отдаёт обёртку опции: data / fingerprint / built_at (п.21d).
			'built_at'    => gmdate( 'Y-m-d H:i:s', (int) ( $data['built_at'] ?? time() ) ),
			'fingerprint' => (string) ( $data['fingerprint'] ?? '' ),
			'message'     => 'Snapshot rebuilt successfully',
		] );
	}

	/**
	 * Вкл/выкл контекст-снимок для чата.
	 */
	public function vibewp_set_context_enabled(): void {
		$this->guard();

		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		$enabled = ! empty( $_POST['enabled'] );

		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => 'chat_id required' ] );
		}

		VibeWP_Store::instance()->set_chat_context_enabled( $chat_id, $enabled );

		wp_send_json_success( [ 'context_enabled' => $enabled ] );
	}

	/**
	 * Вкл/выкл режим песочницы для чата. Песочница ОБЩАЯ: флаг лишь выбирает,
	 * работает ли ЭТОТ чат в песочнице или в бою. Возвращаем и фактический
	 * статус (enabled_for_chat), чтобы UI знал, активна ли сама песочница.
	 */
	public function vibewp_set_sandbox_enabled(): void {
		$this->guard();

		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		$enabled = ! empty( $_POST['enabled'] );

		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => 'chat_id required' ] );
		}

		VibeWP_Store::instance()->set_chat_sandbox_enabled( $chat_id, $enabled );

		// Lite preview-режим: при включении создаём (или возвращаем существующую)
		// скрытую тест-страницу, чтобы агент сразу получил её ID/URL в системном промте.
		$preview_mode = $enabled && VibeWP_Sandbox::preview_mode_for_chat( $chat_id );
		$preview      = null;
		if ( $preview_mode ) {
			$res     = VibeWP_Sandbox::ensure_preview_page( $chat_id );
			$preview = [ 'ok' => $res['ok'], 'page_id' => $res['id'], 'url' => $res['url'] ];
		}

		wp_send_json_success( [
			'sandbox_enabled'  => $enabled,
			// Фактическая изоляция действует, только если песочница ещё и активна.
			'sandbox_isolated' => VibeWP_Sandbox::enabled_for_chat( $chat_id ),
			'sandbox_active'   => null !== VibeWP_Sandbox::active(),
			'preview_mode'     => $preview_mode,
			'preview'          => $preview,
		] );
	}

	/**
	 * Получить список режимов, использованных в чате.
	 */
	public function vibewp_chat_models(): void {
		$this->guard();

		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => 'chat_id required' ] );
		}

		$store    = VibeWP_Store::instance();
		$messages = $store->get_messages( $chat_id );
		$models   = [];

		foreach ( $messages as $msg ) {
			// Читаем режим (asked) из usage, а не реальную модель.
			$usage = $msg['meta'][ VibeWP_Meta::USAGE ] ?? null;
			if ( is_array( $usage ) ) {
				$mode = $usage['asked'] ?? $usage['model'] ?? null;
				if ( ! empty( $mode ) ) {
					if ( ! isset( $models[ $mode ] ) ) {
						$models[ $mode ] = 0;
					}
					$models[ $mode ]++;
				}
			}
		}

		// Преобразуем в массив для JSON
		$result = [];
		foreach ( $models as $name => $count ) {
			$result[] = [
				'name'  => $name,
				'count' => $count,
			];
		}

		// Сортируем по количеству использований (убывание)
		usort( $result, fn( $a, $b ) => $b['count'] <=> $a['count'] );

		wp_send_json_success( [ 'models' => $result ] );
	}

	/**
	 * Итог по кредитам за весь чат (п.72: правая панель — «сколько потрачено во всём чате»).
	 *
	 * Возвращает готовую форму VibeWP_Credits::chat_cost(): measurable различает
	 * «стоимость недоступна» (чаты до v0.10.3) и «задача бесплатна».
	 */
	public function vibewp_chat_credits(): void {
		$this->guard();
		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noChatId' ) ] );
		}
		wp_send_json_success( VibeWP_Credits::chat_cost( $chat_id ) );
	}

	/* ---------- СОСТОЯНИЕ ПОДПИСКИ (tarifs.md, T-7) ---------- */

	/**
	 * Привязка вручную (POST /api/activate с api_key из формы) из UI убрана.
	 * Сайты регистрирует шлюз: auto_register() при активации плагина, при
	 * принятии соглашения и по кнопке «Повторить» в админ-плашке. Сам
	 * VibeWP_Gateway::activate() остаётся — им пользуются tests/test-gateway.php
	 * и внутренняя логика перепривязки.
	 */

	/**
	 * Состояние подписки для UI. По умолчанию — кэш (его обновляет каждый чат-ответ);
	 * refresh=1 — опросить шлюз через /api/config (кредитов не списывает).
	 */
	public function vibewp_gateway_status(): void {
		$this->guard();
		if ( ! empty( $_POST['refresh'] ) ) {
			$result = VibeWP_Gateway::refresh();
			if ( is_wp_error( $result ) ) {
				wp_send_json_error(
					[
						'message' => $result->get_error_message(),
						'code'    => $result->get_error_code(),
						'gateway' => VibeWP_Gateway::status(),
					]
				);
			}
			wp_send_json_success( [ 'status' => $result ] );
		}
		wp_send_json_success( [ 'status' => VibeWP_Gateway::status() ] );
	}

	/**
	 * Запустить оплату: шлюз создаёт Checkout Session и возвращает ссылку.
	 *
	 * URL уходит в ответе, но ключей Stripe там нет — плагин их не знает и не
	 * передаёт. Ошибку отдаём с machine-кодом: UI по нему различает «биллинг ещё
	 * не настроен» и «тариф не выбран».
	 */
	public function vibewp_billing_checkout(): void {
		$this->guard();
		$result = VibeWP_Gateway::checkout_session(
			(string) wp_unslash( $_POST['plan'] ?? '' ),
			(string) wp_unslash( $_POST['interval'] ?? 'monthly' )
		);
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				[
					'message' => $result->get_error_message(),
					'code'    => $result->get_error_code(),
					'gateway' => VibeWP_Gateway::status(),
				],
				400
			);
		}
		wp_send_json_success( $result );
	}

	/**
	 * Открыть Stripe Customer Portal: отмена подписки, смена карты/тарифа, счета.
	 *
	 * Шлюз создаёт portal-сессию по site_id + secret_token и возвращает ссылку;
	 * ключей Stripe плагин не знает и не передаёт. Кнопка показывается для платных
	 * подписок (в т.ч. past_due — тогда это способ обновить карту и снять блок).
	 */
	public function vibewp_billing_portal(): void {
		$this->guard();
		$result = VibeWP_Gateway::billing_portal();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				[
					'message' => $result->get_error_message(),
					'code'    => $result->get_error_code(),
					'gateway' => VibeWP_Gateway::status(),
				],
				400
			);
		}
		wp_send_json_success( $result );
	}

	/* ---------- СЛОТЫ АКТИВАЦИИ ---------- */

	/**
	 * Список активных слотов подписки: какие сайты привязаны к этому api_key.
	 * Возвращает массив активаций и счётчики слотов (всего/занято/свободно).
	 */
	public function vibewp_activations_list(): void {
		$this->guard();
		$result = VibeWP_Gateway::activations_list();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				[
					'message' => $result->get_error_message(),
					'code'    => $result->get_error_code(),
				],
				400
			);
		}
		wp_send_json_success( $result );
	}

	/**
	 * Отвязать сайт (освободить слот) на шлюзе.
	 * Принимает site_id — идентификатор сайта в таблице activations.
	 */
	public function vibewp_deactivate_activation(): void {
		$this->guard();
		$site_id = isset( $_POST['site_id'] ) ? sanitize_text_field( wp_unslash( $_POST['site_id'] ) ) : '';
		if ( '' === $site_id ) {
			wp_send_json_error( [ 'message' => 'site_id required' ], 400 );
		}
		$result = VibeWP_Gateway::deactivate_activation( $site_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				[
					'message' => $result->get_error_message(),
					'code'    => $result->get_error_code(),
				],
				400
			);
		}
		wp_send_json_success( $result );
	}

	/**
	 * Получить ключ подписки (license key) для показа пользователю.
	 * Запрашивает у шлюза полный api_key по хэшу подписки.
	 */
	public function vibewp_subscription_key(): void {
		$this->guard();
		$result = VibeWP_Gateway::subscription_key();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				[
					'message' => $result->get_error_message(),
					'code'    => $result->get_error_code(),
				],
				400
			);
		}
		wp_send_json_success( $result );
	}

	/**
	 * Активация сайта с явным ключом подписки (api_key).
	 * Используется, когда пользователь хочет привязать сайт к существующей подписке
	 * (например, купил Pro на другом сайте и хочет использовать тот же ключ).
	 */
	public function vibewp_activate_with_key(): void {
		$this->guard();
		$api_key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
		if ( '' === trim( $api_key ) ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.gw.badApiKey' ) ], 400 );
		}
		if ( ! VibeWP_Gateway::api_key_sane( $api_key ) ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.gw.badApiKey' ) ], 400 );
		}
		$result = VibeWP_Gateway::activate(
			$api_key,
			VibeWP_Gateway::install_domain(),
			'',
			VibeWP_Gateway::site_id()
		);
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				[
					'message' => $result->get_error_message(),
					'code'    => $result->get_error_code(),
					'gateway' => VibeWP_Gateway::status(),
				],
				400
			);
		}
		wp_send_json_success( [ 'status' => $result ] );
	}

	/* ---------- ПОЛЬЗОВАТЕЛЬСКОЕ СОГЛАШЕНИЕ (TOS) ---------- */

	/**
	 * Смена языка на экране TOS.
	 * Сохраняет выбранный язык в user_meta и перезагружает страницу.
	 */
	public function vibewp_tos_lang(): void {
		$this->guard();
		$lang = isset( $_POST['lang'] ) ? sanitize_key( wp_unslash( $_POST['lang'] ) ) : '';
		$allowed = [ 'en', 'ru', 'es', 'de', 'fr', 'pt', 'it', 'ja', 'ar', 'zh' ];
		if ( ! in_array( $lang, $allowed, true ) ) {
			wp_send_json_error( [ 'message' => 'Invalid language' ] );
		}
		update_user_meta( get_current_user_id(), 'vibewp_tos_language', $lang );
		wp_send_json_success( [ 'lang' => $lang ] );
	}

	/**
	 * Принятие пользовательского соглашения.
	 * Вызывается из экрана TOS, который показывается при первом входе в плагин.
	 * Сохраняет флаг и метку времени, после чего основной UI становится доступен.
	 */
	public function vibewp_tos_accept(): void {
		$this->guard();
		// Язык, выбранный на экране соглашения, становится настройкой всего плагина —
		// ровно как если бы он был сохранён на странице «Настройки». Берём значение из
		// формы (точное состояние селекта), при его отсутствии — текущий определённый
		// язык (он уже резолвится из user_meta через detect_default_lang). Валидируем по
		// whitelist и пишем в глобальную опцию vibewp_settings через save_settings().
		$lang = isset( $_POST['lang'] ) ? sanitize_key( wp_unslash( $_POST['lang'] ) ) : '';
		if ( ! in_array( $lang, VibeWP_I18n::LANGUAGES, true ) ) {
			$lang = VibeWP_I18n::lang();
		}
		VibeWP_I18n::save_settings( [ 'language' => $lang ] );
		update_option( 'vibecodewp_tos_accepted', true );
		update_option( 'vibecodewp_tos_accepted_at', time() );

		// Согласие получено — теперь (и только теперь) можно читать контент сайта и
		// готовить окружение: Capability Probe + контекст-снимок. Сетевую регистрацию
		// на шлюзе делает следующий шаг онбординга (vibewp_auto_register), чтобы эта
		// кнопка не висела на внешнем запросе.
		if ( class_exists( 'VibeWP_Install' ) ) {
			VibeWP_Install::bootstrap_after_consent();
		}

		wp_send_json_success( [ 'accepted' => true, 'lang' => $lang ] );
	}

	/**
	 * Автоматическая регистрация на шлюзе: Free-подписка без api_key.
	 *
	 * Точка входа для всех, кто зовёт из UI: принятие TOS, кнопка «Проверить и
	 * привязать заново» на вкладке «Подписка». Делает POST на gateway
	 * /api/auto-register, получает api_key (sk_free_...), site_id, secret_token и
	 * сохраняет их через VibeWP_Gateway::save() (шифрование AES-256-CBC).
	 *
	 * attempt_register(), а не auto_register(): провал должен запоминаться с
	 * причиной, иначе плашка и карточка остаются молчать, а клиент видеть
	 * безликое «не привязано» вместо ответа «почему и что делать».
	 */
	public function vibewp_auto_register(): void {
		$this->guard();
		$result = VibeWP_Gateway::attempt_register( 20 );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				[
					'message' => $result->get_error_message(),
					'code'    => $result->get_error_code(),
					'gateway' => VibeWP_Gateway::status(),
				],
				400
			);
		}
		wp_send_json_success( [ 'status' => $result ] );
	}

	/**
	 * Установить тип задачи (агента) для чата.
	 */
	public function vibewp_set_task_type(): void {
		$this->guard();

		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		$type    = sanitize_text_field( wp_unslash( $_POST['task_type'] ?? 'auto' ) );

		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => 'chat_id required' ] );
		}

		$types = VibeWP_Config::task_types();
		if ( ! isset( $types[ $type ] ) ) {
			wp_send_json_error( [ 'message' => 'Unknown task type' ] );
		}

		VibeWP_Store::instance()->set_chat_task_type( $chat_id, $type );

		wp_send_json_success( [
			'task_type' => $type,
			'name'      => $types[ $type ]['name'],
		] );
	}

	/**
	 * AT-7: авто-рекомендация типа агента по тексту запроса (детерминированно, без LLM).
	 * Возвращает null (no-recommend), если тип уже выбран вручную или распознать нечего.
	 */
	public function vibewp_recommend_agent(): void {
		$this->guard();

		$text      = (string) wp_unslash( $_POST['text'] ?? '' );
		$current   = sanitize_text_field( wp_unslash( $_POST['task_type'] ?? 'auto' ) );
		$recommend = VibeWP_AgentRecommender::widget_data( $text, $current );

		wp_send_json_success( [ 'recommend' => $recommend ] );
	}

	/* ---------- ПЛАН / ACT (п.23) ---------- */

	/**
	 * Переключатель «План» в чате: планировать каждую задачу перед выполнением.
	 */
	public function vibewp_set_plan_mode(): void {
		$this->guard();

		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		$enabled = ! empty( $_POST['enabled'] );
		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noChatId' ) ] );
		}

		VibeWP_Store::instance()->set_chat_plan_mode( $chat_id, $enabled );

		wp_send_json_success( [ 'plan_mode' => $enabled ] );
	}

	/**
	 * Флаг «Автовыполнение» в чате: прогонять этапы плана непрерывно, без пауз
	 * между ними (при включённом режиме «План»).
	 */
	public function vibewp_set_plan_auto(): void {
		$this->guard();

		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		$enabled = ! empty( $_POST['enabled'] );
		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noChatId' ) ] );
		}

		VibeWP_Store::instance()->set_chat_plan_auto( $chat_id, $enabled );

		wp_send_json_success( [ 'plan_auto' => $enabled ] );
	}

	/**
	 * Ручная правка плана пользователем (п.23). Принимает tasks — JSON-массив
	 * [{title, scope, depends_on, done_when}]. Выполненные этапы сервер сохраняет
	 * сам, а правка всегда возвращает план в состояние «ждёт утверждения».
	 */
	public function vibewp_plan_update(): void {
		$this->guard();

		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noChatId' ) ] );
		}
		$store = VibeWP_Store::instance();
		$plan  = $store->get_plan( $chat_id );
		if ( ! $plan ) {
			wp_send_json_error( [ 'code' => 'no_plan', 'message' => VibeWP_I18n::t( 'svc.planNone' ) ] );
		}

		// json_decode не санитайзит: сырая строка проходит sanitize_textarea_field
		// (теги и невалидные октеты вырезаются, переводы строк остаются), а каждое
		// поле задачи дополнительно приводится в VibeWP_Plan::normalize()
		// (sanitize_text_field/absint) до сохранения. Для планов без разметки ранняя
		// чистка ничего не меняет: effect_fingerprint сравнивает уже чистые поля.
		$raw   = json_decode( sanitize_textarea_field( (string) wp_unslash( $_POST['tasks'] ?? '' ) ), true );
		$tasks = [];
		foreach ( is_array( $raw ) ? $raw : [] as $task ) {
			if ( is_array( $task ) ) {
				$tasks[] = $task;
			}
		}
		$edited = VibeWP_Plan::edit( $plan, $tasks );
		if ( null === $edited ) {
			wp_send_json_error( [ 'code' => 'plan_invalid', 'message' => VibeWP_I18n::t( 'svc.planInvalid' ) ] );
		}

		$store->save_plan( $chat_id, $edited );
		wp_send_json_success( [
			'chat_id'  => $chat_id,
			'plan'     => $edited,
			'progress' => VibeWP_Plan::progress( $edited ),
		] );
	}

	/**
	 * Утвердить план — снять фазу планирования и разрешить правки (п.23).
	 * Дальше клиент сам стартует tick-цикл (beginTicking).
	 */
	public function vibewp_plan_approve(): void {
		$this->guard();

		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noChatId' ) ] );
		}
		$store = VibeWP_Store::instance();
		$plan  = $store->get_plan( $chat_id );
		if ( ! $plan ) {
			wp_send_json_error( [ 'code' => 'no_plan', 'message' => VibeWP_I18n::t( 'svc.planNone' ) ] );
		}
		if ( ! VibeWP_Plan::awaitingApproval( $plan ) ) {
			// Уже утверждён или закрыт — повторяемое действие, возвращаем как есть.
			wp_send_json_success( [ 'chat_id' => $chat_id, 'plan' => $plan, 'already' => true ] );
		}

		$plan = VibeWP_Plan::approve( $plan );
		$store->save_plan( $chat_id, $plan );
		// Служебная реплика-граница: после неё tick видит сводку активного плана
		// и продолжает цикл первым этапом, а не завершает запуск.
		$id = $store->add_message( $chat_id, 'assistant', VibeWP_I18n::t( 'svc.planApproved' ), [ VibeWP_Meta::PLAN => true ] );

		wp_send_json_success( [
			'chat_id'    => $chat_id,
			'plan'       => $plan,
			'progress'   => VibeWP_Plan::progress( $plan ),
			'message_id' => $id,
		] );
	}

	/**
	 * Убрать план из чата: когда уже идём не по нему или режим плана выключили,
	 * а старый план продолжает висеть в панели. Выполненные этапы и правки на
	 * сайте остаются — удаляется только сам план.
	 */
	public function vibewp_plan_cancel(): void {
		$this->guard();
		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noChatId' ) ] );
		}
		VibeWP_Store::instance()->clear_plan( $chat_id );
		wp_send_json_success( [ 'chat_id' => $chat_id ] );
	}

	/**
	 * Загрузка файла в чат (v0.10.8): картинки для vision-моделей, текстовые файлы
	 * (TXT, CSV, JSON) для контекста. Файл сохраняется во временную директорию,
	 * возвращается URL для LLM (картинки) или содержимое (текстовые).
	 *
	 * Поддерживаемые типы:
	 * - image/* (jpg, png, gif, webp) — для моделей с vision (👁)
	 * - text/* (txt, csv, json, xml, md) — вставка содержимого в контекст
	 *
	 * Ограничения: макс. 5 МБ на файл, только для администраторов.
	 */
	public function vibewp_upload_attachment(): void {
		$this->guard();

		if ( empty( $_FILES['file'] ) ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noFile' ) ] );
		}

		$file = $_FILES['file'];
		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.noChatId' ) ] );
		}

		// Проверка размера (макс. 5 МБ). Поле берётся через absint: $_FILES —
		// клиентский ввод, в ответ и метаданные оно обязано уходить целым числом.
		$size     = absint( $file['size'] ?? 0 );
		$max_size = 5 * 1024 * 1024;
		if ( $size > $max_size ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.fileTooLarge' ) ] );
		}

		// Проверка типа MIME.
		$mime = sanitize_text_field( (string) ( $file['type'] ?? '' ) );
		// Имя из $_FILES — пользовательская строка: в ответ и контекст оно уходит
		// только после sanitize_file_name (путь, теги, контрольные символы вырезаны).
		$raw_name     = (string) $file['name'];
		$name         = sanitize_file_name( $raw_name );
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );

		$allowed_image = [ 'jpg', 'jpeg', 'png', 'gif', 'webp' ];
		$allowed_text  = [ 'txt', 'csv', 'json', 'xml', 'md' ];

		$is_image = in_array( $ext, $allowed_image, true ) || strpos( $mime, 'image/' ) === 0;
		$is_text  = in_array( $ext, $allowed_text, true ) || strpos( $mime, 'text/' ) === 0;

		if ( ! $is_image && ! $is_text ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.unsupportedFileType' ) ] );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$upload_dir = wp_upload_dir();
		$attach_dir = trailingslashit( $upload_dir['basedir'] ) . 'vibewp-attachments/';
		wp_mkdir_p( $attach_dir );
		if ( ! file_exists( $attach_dir . '.htaccess' ) ) {
			if ( ! function_exists( 'WP_Filesystem' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
			global $wp_filesystem;
			if ( $wp_filesystem instanceof WP_Filesystem_Base ) {
				$wp_filesystem->put_contents( $attach_dir . '.htaccess', "Require all denied\nDeny from all\n", FS_CHMOD_FILE );
				$wp_filesystem->put_contents( $attach_dir . 'index.html', '', FS_CHMOD_FILE );
			}
		}
		$mimes = [ 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
			'txt' => 'text/plain', 'csv' => 'text/plain', 'json' => 'text/plain', 'xml' => 'text/plain', 'md' => 'text/plain' ];
		$uploaded = wp_handle_upload( $file, [ 'test_form' => false, 'mimes' => $mimes,
			'unique_filename_callback' => static fn( $dir, $filename ) => wp_unique_filename( $dir, $filename ) ] );
		if ( ! empty( $uploaded['error'] ) || empty( $uploaded['file'] ) ) {
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.uploadFailed' ) ] );
		}
		$dest = $uploaded['file'];
		$safe_name = wp_basename( $dest );
		$mime = (string) $uploaded['type'];
		$is_image = str_starts_with( $mime, 'image/' );
		if ( $is_image && false === @getimagesize( $dest ) ) {
			$this->delete_managed_file( $dest );
			wp_send_json_error( [ 'message' => VibeWP_I18n::t( 'svc.unsupportedFileType' ) ] );
		}
		$url = (string) $uploaded['url'];

		if ( $is_image ) {
			// Для картинок: возвращаем URL + base64 для LLM.
			$content   = file_get_contents( $dest );
			$base64    = base64_encode( $content );
			$data_url  = 'data:' . $mime . ';base64,' . $base64;

			wp_send_json_success( [
				'type'          => 'image',
				'name'          => $safe_name,
				// Исходное имя, каким файл назвал пользователь: `name` — очищенное
				// уникальное имя на диске, в интерфейсе оно показывать не должно.
				'original_name' => $name,
				'url'           => $url,
				'data_url'      => $data_url,
				'mime'          => $mime,
				'size'          => $size,
				'chat_id'       => $chat_id,
			] );
		} else {
			// Для текстовых: читаем содержимое и возвращаем.
			$content = (string) file_get_contents( $dest );
			// Ограничение: макс. 100 КБ текста (иначе слишком большой контекст).
			$max_text_size = 100 * 1024;
			if ( strlen( $content ) > $max_text_size ) {
				$content = substr( $content, 0, $max_text_size ) . "\n\n[... файл обрезан, полных " . strlen( $content ) . " байт ...]";
			}
			// Содержимое файла — ДАННЫЕ для агента (HTML/CSS/JSON фрагменты), а не разметка
			// для показа: теги сохраняются намеренно. Тот же конвейер, что у текста запроса:
			// вырезаются NUL, control-байты и невалидный UTF-8 (см. normalize_prompt).
			$content = self::normalize_prompt( $content );

			wp_send_json_success( [
				'type'          => 'text',
				'name'          => $safe_name,
				'original_name' => $name,
				'url'           => $url,
				'content'       => $content,
				'mime'          => $mime,
				'size'          => $size,
				'chat_id'       => $chat_id,
			] );
		}
	}

	/* ---------- ПЕСОЧНИЦА (sandboxTZ.md) ---------- */

	/**
	 * Статус песочницы для UI: режим (full/virtual/off), активна ли, дельта файлов.
	 * Абсолютные пути ФС наружу НЕ отдаём — только сводку (defense-in-depth).
	 */
	public function vibewp_sandbox_status(): void {
		$this->guard();
		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		$can    = VibeWP_Sandbox::can_use_sandbox();
		$active = VibeWP_Sandbox::active();
		$resp = [
			'can'           => $can,
			'is_active'     => null !== $active,
			'active'        => $active ? [
				'mode'    => $active['mode'] ?? '',
				'created' => (int) ( $active['created'] ?? 0 ),
				'tables'  => $active['tables'] ?? [],
				'copied'  => $active['copied'] ?? [],
			] : null,
			'diff'          => null !== $active ? VibeWP_Sandbox::diff() : [],
			'nginx_snippet' => VibeWP_Sandbox::nginx_snippet(),
			// per-chat: переключён ли этот чат в песочницу и действует ли изоляция.
			'sandbox_enabled'  => $chat_id > 0 ? VibeWP_Store::instance()->get_chat_sandbox_enabled( $chat_id ) : false,
			'sandbox_isolated' => $chat_id > 0 ? VibeWP_Sandbox::enabled_for_chat( $chat_id ) : false,
		];
		// Lite preview-режим: отдаём ссылку на скрытую тест-страницу для модалки.
		if ( 'preview' === ( $can['mode'] ?? '' ) ) {
			$resp['preview_mode'] = true;
			$resp['preview']      = $chat_id > 0
				? VibeWP_Sandbox::preview_info( $chat_id )
				: [ 'mode' => 'preview', 'page_id' => 0, 'url' => '', 'has_page' => false ];
		}
		wp_send_json_success( $resp );
	}

	/** Создать песочницу (provision). */
	public function vibewp_sandbox_provision(): void {
		$this->guard();
		$res = VibeWP_Sandbox::provision();
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( $res, 400 );
		}
		wp_send_json_success( [
			'mode'          => $res['mode'],
			'tables'        => $res['tables'] ?? [],
			'copied'        => $res['copied'] ?? [],
			'size'          => $res['size'] ?? 0,
			'nginx_notice'  => $res['nginx_notice'] ?? '',
			'nginx_snippet' => $res['nginx_snippet'] ?? '',
		] );
	}

	/** Выдать одноразовый токен + URL предпросмотра (для src iframe). */
	public function vibewp_sandbox_preview(): void {
		$this->guard();
		$raw  = isset( $_POST['path'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['path'] ) ) : '/';
		$only = (string) ( wp_parse_url( $raw, PHP_URL_PATH ) ?: '' );
		$path = '/' . ltrim( $only, '/' );
		$res  = VibeWP_Sandbox::issue_preview_token( $path );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( $res, 400 );
		}
		wp_send_json_success( $res );
	}

	/**
	 * Отдать статический HTML снапшот по токену — это src для iframe. НЕ JSON.
	 * Только manage_options + валидный одноразовый токен; контент уже отрендерен
	 * внутри песочницы и здесь лишь эхоится — никакого выполнения PHP из снапшота
	 * и никакого доступа к БД песочницы (модель gateway из TZ, но локально).
	 */
	public function vibewp_sandbox_preview_html(): void {
		$this->guard();
		$token = isset( $_REQUEST['token'] )
			? sanitize_key( (string) wp_unslash( $_REQUEST['token'] ) )
			: '';
		$snap  = VibeWP_Sandbox::get_preview_snapshot( (string) $token );
		nocache_headers();
		if ( null === $snap ) {
			status_header( 404 );
			header( 'Content-Type: text/html; charset=utf-8' );
			echo '<!doctype html><html><head><meta charset="utf-8"><title>Preview</title></head>'
				. '<body style="font:14px system-ui,sans-serif;padding:24px;color:#333">'
				. '<h3>' . esc_html( VibeWP_I18n::t( 'svc.previewExpired' ) ) . '</h3>'
				. '<p>' . esc_html( VibeWP_I18n::t( 'svc.previewRegenerate' ) ) . '</p>'
				. '</body></html>';
			exit;
		}
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Frame-Options: SAMEORIGIN' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $snap['html']; // phpcs:ignore WordPress.Security.EscapeOutput -- готовый снапшот страницы, не исполняется.
		exit;
	}

	/** Снести песочницу. */
	public function vibewp_sandbox_discard(): void {
		$this->guard();
		wp_send_json_success( VibeWP_Sandbox::discard() );
	}

	/** Удалить скрытую preview-страницу (Lite preview-режим «Предпросмотр»). */
	public function vibewp_preview_discard(): void {
		$this->guard();
		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		if ( ! $chat_id ) {
			wp_send_json_error( [ 'message' => 'chat_id required' ] );
		}
		wp_send_json_success( VibeWP_Sandbox::discard_preview_page( $chat_id ) );
	}

	/** Перенести изменения песочницы на бой (через VibeWP_Store::add_backup). */
	public function vibewp_sandbox_promote(): void {
		$this->guard();
		$chat_id = (int) ( $_POST['chat_id'] ?? 0 );
		$res     = VibeWP_Sandbox::promote( $chat_id );
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( $res, 400 );
		}
		wp_send_json_success( $res );
	}

	/* ---------- СОСТОЯНИЕ СИСТЕМЫ (CAPABILITY PROBE) ---------- */

	/**
	 * «Перепроверить» на странице «Состояние системы»: свежий проб окружения,
	 * включая исходящий ping до Gateway (медленный тест — только по кнопке, не при
	 * открытии страницы). Ответ — тот же профиль, что рендерит сервер в
	 * compat-page.php (включая health-строки), плюс живая карта инструментов
	 * (оверлей подписки) и флаг блокировки Pro-инструментов для баннера.
	 */
	public function vibewp_env_refresh(): void {
		$this->guard();
		$profile = VibeWP_EnvProbe::refresh( true );
		$profile['tools']            = VibeWP_EnvProbe::tools_map();
		$profile['pro_tools_locked'] = class_exists( 'VibeWP_Gateway' ) && VibeWP_Gateway::pro_tools_locked();
		wp_send_json_success( $profile );
	}
}
