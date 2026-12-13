<?php
/**
 * VibeWP_Admin — регистрация меню, страницы, ассетов.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Admin {

	private static ?VibeWP_Admin $instance = null;

	/** Hook-суффикс страницы настроек (для подключения ассетов). */
	private string $settings_hook = '';
	/** Hook-суффикс страницы FAQ/справки. */
	private string $faq_hook = '';
	/** Hook-суффикс страницы «Состояние системы» (Capability Probe). */
	private string $compat_hook = '';

	public static function instance(): VibeWP_Admin {
		if ( self::$instance === null ) {
			self::$instance = new self();
			self::$instance->boot();
		}
		return self::$instance;
	}

	private function boot(): void {
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		add_action( 'admin_post_vibecodewp_save_settings', [ $this, 'save_settings' ] );
		add_filter( 'admin_body_class', [ $this, 'body_class' ] );
		// Автопривязка: ленивая донастройка на экране плагина + плашка с повтором.
		add_action( 'admin_init', [ $this, 'maybe_attempt_register' ] );
		add_action( 'admin_notices', [ $this, 'register_notice' ] );
		add_action( 'admin_post_vibecodewp_retry_register', [ $this, 'retry_register' ] );
		add_action( 'admin_post_vibecodewp_snooze_register', [ $this, 'snooze_register' ] );
		// Ссылка на сайт продукта в строке списка плагинов.
		add_filter( 'plugin_row_meta', [ $this, 'row_meta' ], 10, 2 );
		// Описание в строке списка — по языку интерфейса плагина: ядро печатает
		// Description из шапки файла как есть, без gettext, и локаль WP его не
		// переводит: на английском админе русская строка выглядела ошибкой.
		add_filter( 'all_plugins', [ $this, 'localize_description' ] );
	}

	/**
	 * Meta-звено строки плагина в «Плагины» — адрес сайта продукта.
	 *
	 * Ядро выводит «By …» из шапки файла (Author + Author URI), но собственный
	 * адрес продукта в списке не показывает нигде, а готового фильтра под текст
	 * такой ссылки в ядре нет. Поэтому звено дописывается ровно одно и только для
	 * своего файла: чужие строки (Akismet, Woo, партнёрские плагины) не трогаем.
	 *
	 * @param string[] $links готовые звенья строки.
	 * @param string   $file  бейснейм плагина вида «folder/file.php».
	 * @return string[]
	 */
	public function row_meta( array $links, string $file ): array {
		if ( $file !== plugin_basename( VIBECODEWP_PLUGIN_FILE ) ) {
			return $links;
		}
		$links[] = '<a href="https://vibecodewp.pro" target="_blank" rel="noopener noreferrer">vibecodewp.pro</a>';
		return $links;
	}

	/**
	 * Описание своего плагина в списке — из словарей, по настройке языка UI.
	 *
	 * Чужие строки не трогаем; если ключ в словаре не найден (t вернул ключ
	 * как есть) — остаётся исходный Description из шапки, молча портить
	 * текст хуже, чем показать корректный дефолт.
	 *
	 * @param array $plugins данные из get_plugins().
	 * @return array
	 */
	public function localize_description( array $plugins ): array {
		$file = plugin_basename( VIBECODEWP_PLUGIN_FILE );
		if ( ! isset( $plugins[ $file ] ) || ! is_array( $plugins[ $file ] ) ) {
			return $plugins;
		}
		$key  = 'lite' === VIBECODEWP_EDITION ? 'plugin.descLite' : 'plugin.descPro';
		$text = VibeWP_I18n::t( $key );
		if ( '' !== $text && $text !== $key ) {
			$plugins[ $file ]['Description'] = $text;
		}
		return $plugins;
	}

	/**
	 * Класс темы на <body> — только на страницах плагина.
	 *
	 * CSS не может подняться от .vibewp-wrap к предку #wpbody-content по атрибуту
	 * темы, поэтому дублируем тему классом на body: он затемняет серый фон области
	 * контента WP и включает color-scheme для нативных контролов. Для auto факт
	 * темноты решается media-запросом prefers-color-scheme уже в CSS.
	 *
	 * @param string $classes Существующие классы body.
	 * @return string
	 */
	public function body_class( string $classes ): string {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'vibecodewp' === $page || 'vibecodewp-settings' === $page || 'vibecodewp-faq' === $page || 'vibecodewp-compat' === $page ) {
			$classes .= ' vibewp-theme-' . VibeWP_I18n::theme();
		}
		return $classes;
	}

	public function menu(): void {
		// SVG-иконка меню из assets/images/menu-icon.svg (файл icon-fixed.svg из дизайна).
		// Data URI обязателен: WP не инлайнит SVG-файлы по URL. Закрашивать нужно
		// явным цветом — currentColor внутри <img> резолвится в чёрный и на тёмном
		// меню не виден. Neutral #a7aaad читабелен в обеих цветовых схемах админки.
		$icon_file = VIBECODEWP_PLUGIN_DIR . 'assets/images/menu-icon.svg';
		$icon_svg  = 'dashicons-superhero-alt';
		if ( is_readable( $icon_file ) ) {
			$icon_svg = 'data:image/svg+xml;base64,' . base64_encode( (string) file_get_contents( $icon_file ) );
		}
		add_menu_page(
			'VibeCodeWP',
			'VibeCodeWP',
			'manage_options',
			'vibecodewp',
			[ $this, 'render_page' ],
			$icon_svg,
			58
		);
		$this->settings_hook = (string) add_submenu_page(
			'vibecodewp',
			VibeWP_I18n::t( 'settings.pageTitle' ),
			VibeWP_I18n::t( 'settings.menuTitle' ),
			'manage_options',
			'vibecodewp-settings',
			[ $this, 'render_settings' ]
		);
		// Скрытая страница FAQ/справки — нет пункта в меню, вход только через кнопку (i).
		$this->faq_hook = (string) add_submenu_page(
			'vibecodewp',
			VibeWP_I18n::t( 'settings.helpMenuTitle' ),
			VibeWP_I18n::t( 'settings.helpMenuTitle' ),
			'manage_options',
			'vibecodewp-faq',
			[ $this, 'render_faq' ]
		);
		// «Состояние системы» — зелёные/жёлтые/красные индикаторы Capability Probe:
		// PHP-функции, расширения, файловая система (WP_Filesystem), связь с Gateway.
		$this->compat_hook = (string) add_submenu_page(
			'vibecodewp',
			VibeWP_I18n::t( 'settings.healthMenuTitle' ),
			VibeWP_I18n::t( 'settings.healthMenuTitle' ),
			'manage_options',
			'vibecodewp-compat',
			[ $this, 'render_compat' ]
		);
	}

	public function assets( string $hook ): void {
		$is_chat     = ( 'toplevel_page_vibecodewp' === $hook );
		$is_settings = ( '' !== $this->settings_hook && $hook === $this->settings_hook );
		$is_faq      = ( '' !== $this->faq_hook && $hook === $this->faq_hook );
		$is_compat   = ( '' !== $this->compat_hook && $hook === $this->compat_hook );
		if ( ! $is_chat && ! $is_settings && ! $is_faq && ! $is_compat ) {
			return;
		}
		wp_enqueue_style(
			'vibecodewp-admin',
			VIBECODEWP_PLUGIN_URL . 'assets/css/admin.css',
			[],
			VIBECODEWP_VERSION
		);
		// TOS-экран: только собственный скрипт, основной JS не нужен (и может
		// конфликтовать). Подписи кнопок, адрес AJAX и nonce приходят через
		// wp_localize_script — в разметке страницы инлайновых тегов нет.
		if ( $is_chat && ! get_option( 'vibecodewp_tos_accepted' ) ) {
			wp_enqueue_script(
				'vibecodewp-tos',
				VIBECODEWP_PLUGIN_URL . 'assets/js/tos.js',
				[],
				VIBECODEWP_VERSION,
				true
			);
			wp_localize_script( 'vibecodewp-tos', 'VIBECODEWP_TOS', [
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'vibecodewp_admin' ),
				'strings' => [
					'accepting'   => VibeWP_I18n::t( 'tos.accepting' ),
					'registering' => VibeWP_I18n::t( 'tos.registering' ),
					'retry'       => VibeWP_I18n::t( 'tos.retryBtn' ),
				],
			] );
			return;
		}
		// Страница «Состояние системы»: вместо admin.js — компактный compat.js,
		// он перерисовывает отчёт после «Перепроверить» (vibecodewp_env_refresh).
		if ( $is_compat ) {
			wp_enqueue_style(
				'vibecodewp-compat',
				VIBECODEWP_PLUGIN_URL . 'assets/css/compat.css',
				[ 'vibecodewp-admin' ],
				VIBECODEWP_VERSION
			);
			// Два правила зависят от направления письма. Направление берётся из
			// собственного выбора языка плагина (VibeWP_I18n::is_rtl()), как и раньше
			// в вьюхе, а не из локализации WP-админки. Значение известно только в
			// рантайме, поэтому правила идут через wp_add_inline_style, а не тегом.
			if ( VibeWP_I18n::is_rtl() ) {
				wp_add_inline_style(
					'vibecodewp-compat',
					'.vw-compat-table th,.vw-compat-table td{text-align:right}'
					. '.vw-compat-recs{padding-left:0;padding-right:18px}'
				);
			}
			wp_enqueue_script(
				'vibecodewp-compat',
				VIBECODEWP_PLUGIN_URL . 'assets/js/compat.js',
				[],
				VIBECODEWP_VERSION,
				true
			);
			wp_localize_script( 'vibecodewp-compat', 'VIBECODEWP_COMPAT', [
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( 'vibecodewp_admin' ),
				'settingsUrl' => admin_url( 'admin.php?page=vibecodewp-settings' ),
				// Словарь для compat.js: у клиентского t() нет en-фоллбека, метки берутся отсюда.
				'i18n'        => VibeWP_I18n::js_dict(),
			] );
			return;
		}
		wp_enqueue_script(
			'vibecodewp-admin',
			VIBECODEWP_PLUGIN_URL . 'assets/js/admin.js',
			[],
			VIBECODEWP_VERSION . '.' . filemtime( VIBECODEWP_PLUGIN_DIR . 'assets/js/admin.js' ),
			true
		);
		$llm = VibeWP_Llm_TransportFactory::make();
		wp_localize_script( 'vibecodewp-admin', 'VIBECODEWP', [
			'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
			'nonce'           => wp_create_nonce( 'vibecodewp_admin' ),
			'pluginUrl'       => VIBECODEWP_PLUGIN_URL,
			'model'           => $llm->model(),
			'mode'            => VibeWP_Config::mode(),
			'transport'       => $llm->transport(),
			'availableModels' => VibeWP_Config::available_models(),
			'taskTypes'       => VibeWP_Config::task_types(),
			'configured'      => $llm->is_configured(),
			// Редакция ('lite'|'pro') — JS выбирает Lite-модалку управления кредитами.
			'edition'         => class_exists( 'VibeWP_Edition' ) ? VibeWP_Edition::slug() : 'pro',
			// Состояние подписки (тариф, остаток кредитов, блокировка) — без секретов.
			// JS рисует по нему панель баланса и не дёргает шлюз при открытии чата.
			'gateway'         => VibeWP_Gateway::status(),
			'settingsUrl'     => admin_url( 'admin.php?page=vibecodewp-settings' ),
			'i18n'            => VibeWP_I18n::js_dict(),
			'lang'            => VibeWP_I18n::lang(),
			'dir'             => VibeWP_I18n::dir(),
			'infoLevel'       => VibeWP_I18n::info_level(),
			'theme'           => VibeWP_I18n::theme(),
			'siteIcon'        => get_site_icon_url( '' ) ?: '',
		] );

		// FAQ: собственный CSS и скрипт аккордеона — оба статические и нужны
		// только на этой странице.
		if ( $is_faq ) {
			wp_enqueue_style(
				'vibecodewp-faq',
				VIBECODEWP_PLUGIN_URL . 'assets/css/faq.css',
				[ 'vibecodewp-admin' ],
				VIBECODEWP_VERSION
			);
			wp_enqueue_script(
				'vibecodewp-faq',
				VIBECODEWP_PLUGIN_URL . 'assets/js/faq.js',
				[],
				VIBECODEWP_VERSION,
				true
			);
		}
		// Настройки: скрипт переключения плашек транспорта. Зависит от admin.js,
		// потому что вызывает showUpgradeModal().
		if ( $is_settings ) {
			wp_enqueue_script(
				'vibecodewp-settings',
				VIBECODEWP_PLUGIN_URL . 'assets/js/settings.js',
				[ 'vibecodewp-admin' ],
				VIBECODEWP_VERSION,
				true
			);
		}
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( VibeWP_I18n::t( 'svc.noAccess' ) ) );
		}
		// Пользовательское соглашение: если не принято — показываем TOS вместо чата.
		// Настройки и FAQ остаются доступными, чтобы пользователь мог удалить плагин.
		if ( ! get_option( 'vibecodewp_tos_accepted' ) ) {
			include VIBECODEWP_PLUGIN_DIR . 'views/tos-page.php';
			return;
		}
		include VIBECODEWP_PLUGIN_DIR . 'views/admin-page.php';
	}

	public function render_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( VibeWP_I18n::t( 'svc.noAccess' ) ) );
		}
		include VIBECODEWP_PLUGIN_DIR . 'views/settings-page.php';
	}

	public function render_faq(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( VibeWP_I18n::t( 'svc.noAccess' ) ) );
		}
		include VIBECODEWP_PLUGIN_DIR . 'views/faq-page.php';
	}

	/**
	 * «Состояние системы» (Capability Probe): 4 ключевые проверки окружения
	 * с индикаторами ok/warn/bad + карта инструментов. Первичный отчёт рендерит
	 * сервер; кнопка «Перепроверить» обновляет его через AJAX (compat.js).
	 * Проб без сети (refresh(false)) — сеть тестируется только по кнопке,
	 * чтобы открытие страницы не зависело от доступности шлюза.
	 */
	public function render_compat(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( VibeWP_I18n::t( 'svc.noAccess' ) ) );
		}
		if ( class_exists( 'VibeWP_EnvProbe' ) ) {
			VibeWP_EnvProbe::refresh( false );
		}
		include VIBECODEWP_PLUGIN_DIR . 'views/compat-page.php';
	}

	/**
	 * Обработчик сохранения настроек (admin-post.php).
	 *
	 * Кроме интерфейсных (язык/уровень/тема) сохраняет транспорт LLM (п.17, п.72):
	 * UI-чекбокс BYOK переводится в direct|proxy; выбор модели принимается только
	 * когда BYOK разрешён. Dev-уровень детализации — функция платного тарифа: на Free
	 * он занижается до Pro и помечается в отклонённых как `info_level` (не «формат»,
	 * а «нет права»). Поля прокси (URL/site_id/token) проходят в Config только
	 * при включённом фильтре `vibewp_allow_ui_proxy_fields`.
	 * По кнопке «Проверить соединение» прогоняется test_connection() выбранного транспорта.
	 */
	public function save_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( VibeWP_I18n::t( 'svc.noAccess' ) ) );
		}
		check_admin_referer( 'vibecodewp_save_settings' );
		$level_requested = sanitize_text_field( wp_unslash( $_POST['vibecodewp_info_level'] ?? '' ) );
		$saved_i18n      = VibeWP_I18n::save_settings( [
			'language'   => sanitize_text_field( wp_unslash( $_POST['vibecodewp_language'] ?? '' ) ),
			'info_level' => $level_requested,
			'theme'      => sanitize_text_field( wp_unslash( $_POST['vibecodewp_theme'] ?? '' ) ),
		] );

		// UI-выбор транспорта: плашки-радио `vibecodewp_transport` (proxy|direct).
		// Редизайн заменил старый чекбокс `vibecodewp_byok_enabled` на радио, но сейвер
		// читал именно чекбокс — поэтому direct никогда не сохранялся и после F5
		// возвращался на «через серверы VibeCodeWP». Читаем радио; при выключенном
		// BYOK всегда proxy (гейт в Config::transport() страхует это же).
		$transport_choice = strtolower( sanitize_text_field( wp_unslash( $_POST['vibecodewp_transport'] ?? '' ) ) );
		$byok_checked     = ( 'direct' === $transport_choice );
		$transport        = $byok_checked ? 'direct' : 'proxy';

		// Провайдер BYOK: одиночное поле ключа пишем в поле активного провайдера
		// (карта PROVIDER_KEY_FIELD). Поле может не прийти (select disabled в залоченном
		// состоянии или снят перед submit) — тогда берём сохранённый провайдер, а не
		// openrouter: иначе удаление deepinfra-ключа снесло бы openrouter.
		$provider = strtolower( sanitize_text_field( wp_unslash( $_POST['vibecodewp_byok_provider'] ?? '' ) ) );
		if ( ! in_array( $provider, VibeWP_Config::PROVIDERS, true ) ) {
			$provider = VibeWP_Config::provider();
		}
		$api_key_raw = (string) wp_unslash( $_POST['vibecodewp_api_key'] ?? '' );
		$clear_key   = ! empty( $_POST['vibecodewp_clear_api_key'] );

		// Поле активного провайдера получает ввод, остальные — пустые (не трогаем):
		// так ключ одного провайдера не стирается при сохранении другого. Флаг очистки
		// из формы маршрутизируется активному полю (имя флага — clear_flag_for():
		// openrouter исторически живёт на коротком clear_api_key).
		$key_field = VibeWP_Config::provider_key_field( $provider );
		$key_input = array_fill_keys( array_values( VibeWP_Config::PROVIDER_KEY_FIELD ), '' );
		$key_input[ $key_field ]                                  = $api_key_raw;
		$key_input[ VibeWP_Config::clear_flag_for( $key_field ) ] = $clear_key;

		$rejected = VibeWP_Config::save_ui_settings( array_merge( $key_input, [
			'transport'             => $transport,
			'provider'              => $provider,
			'proxy_url'          => sanitize_text_field( (string) wp_unslash( $_POST['vibecodewp_proxy_url'] ?? '' ) ),
			'proxy_site_id'      => sanitize_text_field( (string) wp_unslash( $_POST['vibecodewp_proxy_site_id'] ?? '' ) ),
			'proxy_secret_token' => sanitize_text_field( (string) wp_unslash( $_POST['vibecodewp_proxy_token'] ?? '' ) ),
			'clear_proxy_token'  => ! empty( $_POST['vibecodewp_clear_proxy_token'] ),
		] ) );
		VibeWP_Config::reset();

		// Dev-детализация — функция платного тарифа: VibeWP_I18n::save_settings() занижает
		// её до Pro на Free. Отклонение не «неверный формат», а отсутствие права, поэтому
		// выделяем его отдельным ключом — экран настроек покажет по нему свой текст с CTA.
		if ( 'dev' === $level_requested && 'dev' !== (string) ( $saved_i18n['info_level'] ?? '' ) ) {
			$rejected['rejected']                   = isset( $rejected['rejected'] ) && is_array( $rejected['rejected'] ) ? $rejected['rejected'] : [];
			$rejected['rejected']['info_level']     = 'plan_locked';
		}

		// Смена модели — только когда BYOK активен (иначе сервер решает).
		if ( $byok_checked && VibeWP_Config::byok_allowed() ) {
			$model = sanitize_text_field( wp_unslash( $_POST['vibecodewp_byok_model'] ?? '' ) );
			if ( '' !== $model ) {
				VibeWP_Config::set_active_model( $model );
			}
		}

		$redirect = add_query_arg(
			[ 'page' => 'vibecodewp-settings', 'updated' => '1' ],
			admin_url( 'admin.php' )
		);

		if ( ! empty( $rejected['rejected'] ) ) {
			$redirect = add_query_arg( 'rejected', implode( ',', array_keys( $rejected['rejected'] ) ), $redirect );
		}

		if ( ! empty( $_POST['vibecodewp_test_transport'] ) ) {
			$result = VibeWP_Llm_TransportFactory::make()->test_connection();
			// Результат — в transient: сообщение может быть длинным, и тащить его в URL нельзя.
			set_transient( 'vibecodewp_transport_test', [
				'ok'      => ! empty( $result['ok'] ),
				'message' => (string) ( $result['message'] ?? '' ),
				'model'   => (string) ( $result['model_used'] ?? '' ),
				'latency' => (int) ( $result['latency_ms'] ?? 0 ),
			], 300 );
			$redirect = add_query_arg( 'tested', '1', $redirect );
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/* ---------- АВТОПРИВЯЗКА: ПЛАШКА И ПОВТОР ---------- */

	/**
	 * Только экраны плагина. На admin_init текущий экран ещё не определён,
	 * поэтому второй веткой смотрим на ?page= — тот же приём, что в body_class().
	 */
	private function is_plugin_screen(): bool {
		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if ( $screen && false !== strpos( (string) $screen->id, 'vibecodewp' ) ) {
				return true;
			}
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		return '' !== $page && false !== strpos( $page, 'vibecodewp' );
	}

	/**
	 * Ленивая донастройка привязки. Клиент не должен ничего искать: если сайт
	 * не привязан, а шлюз настроен — одна короткая попытка при открывании экрана
	 * плагина закрывает большинство случаев «отвязалось из-за сбоя». Пауза
	 * REGISTER_BACKOFF не даёт дёргать шлюз каждым reload'ом, таймаут в 5 секунд —
	 * вешать админку на недоступный шлюз. Фильтр vibewp_auto_register_lazy —
	 * выключатель для self-host'а и тестов.
	 */
	public function maybe_attempt_register(): void {
		if ( ! $this->is_plugin_screen() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		if ( ! apply_filters( 'vibewp_auto_register_lazy', true ) ) {
			return;
		}
		if ( ! VibeWP_Gateway::should_attempt_register() ) {
			return;
		}
		VibeWP_Gateway::attempt_register( 5 );
	}

	/**
	 * Плашка «не привязан» с кнопкой повторной авто-привязки. Ключ подписки
	 * клиенту не показываем и не просим ввести — поэтому единственный путь
	 * восстановления здесь: снова попросить шлюз зарегистрировать домен.
	 */
	public function register_notice(): void {
		if ( ! $this->is_plugin_screen() || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		if ( null !== VibeWP_Gateway::request_error() || VibeWP_Gateway::is_active() || VibeWP_Gateway::notice_snoozed() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- читаем только итог после редиректа.
		$state = isset( $_GET['vw_bind'] ) ? sanitize_key( wp_unslash( $_GET['vw_bind'] ) ) : '';
		$err   = VibeWP_Gateway::register_error();
		$code  = (string) ( $err['code'] ?? '' );

		if ( 'ok' === $state ) {
			$body = '<p><strong>' . esc_html( VibeWP_I18n::t( 'ui.registerNoticeOk' ) ) . '</strong></p>';
		} elseif ( 'existing' === $state ) {
			$body = '<p><strong>' . esc_html( VibeWP_I18n::t( 'svc.gw.existingNoSecrets' ) ) . '</strong></p>';
		} else {
			$body = '' !== (string) ( $err['message'] ?? '' )
				? (string) $err['message']
				: VibeWP_I18n::t( 'ui.registerNoticeLead' );
			$body = '<p>' . esc_html( $body ) . '</p>';
		}

		$actions = [];
		// «Повторить» бессмысленна, когда привязываться некуда (адрес шлюза пуст)
		// или когда домен этого сайта нельзя передать шлюзу — кнопка только соврёт.
		if ( ! in_array( $code, [ 'no_proxy', 'bad_site_url' ], true ) ) {
			$actions[] = '<a class="button button-primary" href="' . esc_url(
				wp_nonce_url( admin_url( 'admin-post.php?action=vibecodewp_retry_register' ), 'vibecodewp_retry_register' )
			) . '">' . esc_html( VibeWP_I18n::t( 'ui.registerNoticeRetry' ) ) . '</a>';
		}
		$actions[] = '<a class="button" href="' . esc_url(
			admin_url( 'admin.php?page=vibecodewp-settings&tab=subscription' )
		) . '">' . esc_html( VibeWP_I18n::t( 'ui.openSubscription' ) ) . '</a>';
		$actions[] = '<a href="' . esc_url(
			wp_nonce_url( admin_url( 'admin-post.php?action=vibecodewp_snooze_register' ), 'vibecodewp_snooze_register' )
		) . '">' . esc_html( VibeWP_I18n::t( 'ui.registerNoticeSnooze' ) ) . '</a>';

		echo '<div class="notice notice-' . ( 'ok' === $state ? 'success' : 'warning' ) . '">'
			. '<p><strong>' . esc_html( VibeWP_I18n::t( 'ui.registerNoticeTitle' ) ) . '</strong></p>'
			. wp_kses( $body, [ 'p' => [], 'strong' => [] ] )
			. '<p>' . wp_kses( implode( ' ', $actions ), [ 'a' => [ 'class' => [], 'href' => [] ] ] ) . '</p></div>';
	}

	/**
	 * Повторная авто-привязка по требованию. Важно: это не «активация по ключу» —
	 * клиент не вводит и не видит ни api_key, ни secret_token; шлюз сам
	 * регистрирует домен, а плагин складывает выданное в шифр.
	 */
	public function retry_register(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html( VibeWP_I18n::t( 'svc.noAccess' ) ) );
		}
		check_admin_referer( 'vibecodewp_retry_register' );
		if ( null !== ( $error = VibeWP_Gateway::request_error() ) ) {
			wp_die( esc_html( $error->get_error_message() ) );
		}

		// Ручной повтор сильнее паузы: клиент явно попросил, ждать 5 минут не нужно.
		delete_transient( VibeWP_Gateway::REGISTER_BACKOFF_KEY );
		$res   = VibeWP_Gateway::attempt_register( 20 );
		$state = is_wp_error( $res ) ? 'fail' : ( empty( $res['active'] ) ? 'existing' : 'ok' );

		wp_safe_redirect(
			add_query_arg(
				[ 'page' => 'vibecodewp-settings', 'tab' => 'subscription', 'vw_bind' => $state ],
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/** «Не показывать неделю» — у плашки должно быть дно, иначе её просто закрывают. */
	public function snooze_register(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html( VibeWP_I18n::t( 'svc.noAccess' ) ) );
		}
		check_admin_referer( 'vibecodewp_snooze_register' );
		VibeWP_Gateway::snooze_register_notice();

		wp_safe_redirect( add_query_arg( [ 'page' => 'vibecodewp' ], admin_url( 'admin.php' ) ) );
		exit;
	}
}
