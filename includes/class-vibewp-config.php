<?php
/**
 * VibeWP_Config — единая точка чтения конфигурации плагина.
 *
 * Раньше дефолты были раскиданы по четырём классам (Agent, Llm, Rules, Tools), и
 * каждое место читало константу VIBEWP_CONFIG по-своему. Здесь собраны ВСЕ значения
 * по умолчанию, а типы и границы (0 < fuzzy ≤ 1, шаги ≥ 1) нормализуются один раз.
 *
 * Источники (в порядке убывания приоритета):
 *   - опция WP `vibewp_llm` — то, что ввёл администратор в UI настроек (п.17, BYOK);
 *   - файл `config.php` (не коммитится) → константа VIBEWP_CONFIG в vibewp.php;
 *   - фильтр WP `vibewp_config` — позволяет переопределить отдельный ключ без файла.
 *
 * Транспорт (п.16) выбирается здесь же: `llm_transport` = direct | proxy.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Config {

	/** Прямой вызов OpenRouter своим ключом (BYOK). */
	const TRANSPORT_DIRECT = 'direct';

	/** Вызов через наш прокси (ключ живёт на прокси). */
	const TRANSPORT_PROXY = 'proxy';

	/** Допустимые значения транспорта. */
	const TRANSPORTS = [ self::TRANSPORT_DIRECT, self::TRANSPORT_PROXY ];

	/**
	 * Режимы работы LLM (proxy-транспорт): gateway сам выбирает модель по режиму.
	 * Единый список: UI-переключение, сохранение и разбор usage (proxy пишет режим
	 * в usage.asked) должны согласованно отличать режим от слага модели.
	 */
	const MODES = [ 'fast', 'auto', 'deep' ];

	/** Провайдер прямого (BYOK) транспорта: OpenRouter. */
	const PROVIDER_OPENROUTER = 'openrouter';

	/** Провайдер прямого (BYOK) транспорта: DeepInfra. */
	const PROVIDER_DEEPINFRA = 'deepinfra';

	/** Провайдер прямого (BYOK) транспорта: Anthropic (OpenAI-совместимый эндпоинт). */
	const PROVIDER_ANTHROPIC = 'anthropic';

	/** Провайдер прямого (BYOK) транспорта: OpenAI. */
	const PROVIDER_OPENAI = 'openai';

	/**
	 * Адрес шлюза по умолчанию для установки, где config.php нет вовсе (каталог
	 * WordPress.org: пользователь распаковывает ZIP, править конфиг он не будет).
	 *
	 * Адрес `api.shtet.lol` защищён Cloudflare (Authenticated Origin Pulls), поэтому
	 * публичный хост не раскрывает origin-сервер. В UI-текстах плагина (i18n hints,
	 * placeholder поля адреса) адрес не показываем — называем «Серверы VibeCodeWP».
	 * Сменить хост — одна строка здесь; приоритет: поле в UI → config.php → константа.
	 * Выключатель обращений к шлюзу — фильтр `vibewp_proxy_url_default`, вернувший
	 * пустую строку (стенды им и пользуются).
	 */
	const DEFAULT_PROXY_URL = 'https://api.shtet.lol';

	/** Допустимые провайдеры прямого транспорта. */
	const PROVIDERS = [ self::PROVIDER_OPENROUTER, self::PROVIDER_DEEPINFRA, self::PROVIDER_ANTHROPIC, self::PROVIDER_OPENAI ];

	/**
	 * Поле ключа для каждого провайдера. Единая карта: сохранение из UI, расшифровка,
	 * миграция plaintext→encrypted и диагностика ходят по ней, поэтому новый провайдер
	 * добавляется одним патчем, а не пятью согласованными строками в разных методах.
	 */
	const PROVIDER_KEY_FIELD = [
		self::PROVIDER_OPENROUTER => 'openrouter_api_key',
		self::PROVIDER_DEEPINFRA  => 'deepinfra_api_key',
		self::PROVIDER_ANTHROPIC  => 'anthropic_api_key',
		self::PROVIDER_OPENAI     => 'openai_api_key',
	];

	/** Опция WP с настройками LLM из UI (транспорт, ключ, адрес прокси). */
	const UI_OPTION = 'vibecodewp_llm';

	/** Значения по умолчанию. Единственный список во всём плагине. */
	const DEFAULTS = [
		// Штатный режим — всегда через сервер VibeCodeWP; прямой вызов (BYOK)
		// включается только когда `byok_allowed()` вернёт true (п.72, server-APIkey plan).
		'llm_transport'          => self::TRANSPORT_PROXY,
		// Провайдер прямого (BYOK) транспорта: 'openrouter' | 'deepinfra' | 'anthropic' | 'openai'.
		// Нужен только для direct-транспорта. Для proxy-транспорта gateway сам выбирает провайдера.
		'llm_provider'           => self::PROVIDER_OPENROUTER,
		'openrouter_api_key'     => '',
		'deepinfra_api_key'      => '',
		'anthropic_api_key'      => '',
		'openai_api_key'         => '',
		'openrouter_model'       => '',
		// Режим работы LLM (fast/auto/deep) — для proxy-транспорта.
		// Gateway сам выбирает модель на основе режима (gateway-spec.md).
		'llm_mode'               => 'fast',
		'proxy_url'              => '',
		'proxy_site_id'          => '',
		'proxy_secret_token'     => '',
		'fallback_model'         => '',
		// Служебная модель для однородных вызовов complete_json: планировщик, авто-заголовок,
		// классификатор. Намеренно отделена от модели чата — пользовательские режимы
		// (fast/auto/deep) бывают «задумчивыми» reasoning-моделями и на структурном промпте
		// планировщика не успевают в лимит таймаута.
		// Пустое значение → complete_json берёт основную модель чата (прежнее поведение).
		'classifier_model'       => '',
		'use_llm_classifier'     => false,
		'autotitle_llm'          => true,
		'http_timeout'           => 60,
		// Таймаут одного обращения к модели (чат). Шлюз ждёт провайдера до 300 с и сам
		// ретраит 504, а плагин с 60 с обрывал запрос раньше, чем тот успевал родиться;
		// повтор чата намеренно не делается (может зарядить дважды) — поэтому прогон
		// умирал на первом же тяжёлом ходе со скриншотом (ручной тест 8095, чат #1).
		// Держим запас под max_execution_time, чтобы не словить фатал на дешёвом хостинге.
		'llm_timeout'            => 180,
		// TLS-проверка исходящих HTTP-запросов транспорта. По умолчанию — включена.
		// На LAN-стенде можно выключить: сертификат может не совпадать. В проде всегда true.
		'http_sslverify'         => true,
		// Предельная защита от бесконечного цикла (цикл LLM ↔ tools), НЕ квота
		// тарифа: сколько шагов отдавать клиенту, решает шлюз. Одинаково для всех
		// планов и обеих редакций, чтобы в коде плагина не оставалось локального
		// замка, зависящего от подписки. Должно быть выше максимального
		// stepsPerRun в тарифах шлюза, иначе плагин резал бы раньше сервиса.
		'max_agent_steps'        => 60,
		// Байтовый порог запроса для ОДНОЙ повторной попытки после обрыва соединения
		// без ответа. Порог обрыва зависит от объёма тела, поэтому повтор ровно того
		// же запроса бесполезен — повтор идёт урезанной историей (старые tool-сводки
		// компактнее, часть блоков вырезается). 0 = повтор не делать.
		'retry_request_bytes'    => 32768,
		'fuzzy_threshold'        => 0.85,
		'require_verification'   => true,
		// Пока план составлен, критерий выполненности — весь план, а не «похоже,
		// промт сделан по факту». Флаг включает этапный гейт: этап не закрывается без
		// доказательства в его границах, а любой финал при незакрытых этапах обязан
		// назвать прогресс. false — старое поведение (закрыть этап со слова модели).
		'require_plan_completion' => true,
		'max_gate_nudges'        => 2,
		'max_drift_steps'        => 5,
		// Сколько раз агент может вызвать «look» за чат (антипетля визуального цикла).
		// 0 — без лимита. Шесть кадров хватало на одну проверенную правку и кончались на
		// втором-третьем изменённом адресе (ручной тест 8095: тёмная тема закрылась с
		// look_cap=6 и непроверенным видом), десять — реалистичный бюджет на 2–3 проверки.
		'look_cap'               => 10,
		// Максимум секунд ожидания скриншота от браузера. Если pending tool-сообщение
		// «look» висит дольше (устаревший кэш admin.js, закрытая вкладка), tick сам
		// закрывает ожидание честным capture_failed — иначе клиент без поддержки
		// захвата будет крутить идемпотентный маркер awaiting_capture вечно.
		'look_capture_timeout'   => 120,
		// Бюджет читающих шагов ПОСЛЕ успешной правки. Finish-gate сам требует проверки
		// результата, поэтому лимит «до правки» здесь лишь срезал бы верификацию
		// (инцидент чата №7: задача выполнена, а прогон отчётлился как остановленный по дрейфу).
		'post_edit_read_steps'   => 10,
		'max_wp_exec_reads_per_target' => 3,
		/* ---------- Защита целостности ядра (п.25d) ---------- */
		// Запись в wp-content/plugins/* по умолчанию закрыта: правка чужого плагина или
		// постройка нового ради одного элемента выключает сайт вместе с агентом.
		'allow_plugin_writes'  => false,
		/* ---------- Reasoning-контракт (п.24) ---------- */
		'reasoning_contract'     => true,
		'reasoning_strict'       => false,
		'auto_rollback_on_fatal' => false,
		'self_check_base'        => '',
		'snapshot_enabled'       => true,
		'snapshot_freshness'     => 86400,
		/* ---------- Песочница (sandboxTZ.md) ---------- */
		// Изолированная среда: SQLite-клон скоупа таблиц + своя копия темы, где агент
		// работает, не трогая боевой сайт. По умолчанию включена, но фактически доступна
		// только если can_use_sandbox() нашла pdo_sqlite и исполняемое окружение.
		'sandbox_enabled'          => true,
		// Жёсткий потолок суммарного размера экспортируемых таблиц (МБ). Превышение —
		// отказ и переход в режим «Безопасное применение» с полным бэкапом.
		'sandbox_max_export_mb'    => 50,
		// Максимальное время provision (сек), чтобы не вешать сервер.
		'sandbox_provision_timeout' => 30,
		// Время жизни песочницы (сек); по истечении каталог сносит WP-Cron.
		'sandbox_ttl'              => 86400,
		// Время жизни одноразового токена предпросмотра (сек). Токен — ключ кэша
		// со статическим HTML снапшота; по истечении снапшот недоступен (TZ: 15 мин).
		'sandbox_preview_ttl'      => 900,
		/* ---------- Расширенная repo-карта (п.25) ---------- */
		'repomap_enabled'        => true,
		// В системный промпт по умолчанию НЕ добавляется: риск раздувания (п.25).
		'repomap_in_prompt'      => false,
		'repomap_ttl'            => 3600,
		'repomap_max_files'      => 400,
		// Записей в одной секции components (parts/templates/patterns). На темах со
		// 100+ pattern'ов 120 давали 50 КБ вывода — потолок ниже, порядок сортировки
		// (по числу подключений) решает, что попадёт в эти 30 записей.
		'repomap_max_links'      => 30,
		// Сколько рефереров показывать внутри одной записи (полное число — в used_count).
		'repomap_max_used_by'    => 6,
		'repomap_max_symbols'    => 80,
		'repomap_focus_limit'    => 25,
		'repomap_scan_max_bytes' => 262144,
		'repomap_tree_depth'     => 2,
		'repomap_prompt_budget'  => 2600,
		/* ---------- Plan/Act (п.23) ---------- */
		'plan_review_required'   => true,
		'plan_mode_default'      => false,
		'plan_auto_execute_default' => false,
		'plan_categories'        => [ 'complex-logic', 'database' ],
		'plan_trigger_patterns'  => [
			'~\b(полностью|по пунктам|несколько|весь|всю|всё|с нуля|переделай|переработай|перенес|рефактор|поэтапно|этапами|разбей|раздели|структурно|по этапам)\b~iu',
			'~\b(entirely|from scratch|rework|refactor|restructure|step[- ]by[- ]step|in phases|multiple files)\b~i',
		],
		'plan_review_patterns'   => [
			'~\b(сначала план|план работы|покажи план|согласуй план|утверди план|сначала составь план)\b~iu',
			'~\b(только план|без правок|без изменений|ничего не меняй)\b~iu',
			'~\b(plan first|show (me )?the plan|outline first|wait for my approval|no edits yet)\b~i',
		],
		'plan_min_chars'         => 320,
		'plan_min_items'         => 2,
		/* ---------- История контекста (п.9, п.23) ---------- */
		'history_limit'          => 60,
		'history_tool_digest_keep' => 8,
		// Лимит входных токенов запроса для отдельных моделей. Нужен только для direct-транспорта.
		// При превышении агент вырезает старейшие пары «tool_call → tool-результат» из запроса.
		// 0 или отсутствие модели в списке — не ограничивать.
		'model_token_budget'      => [],
		// Каталоги моделей для UI выбора. Нужны только для direct-транспорта (BYOK).
		// Для proxy-транспорта gateway сам выбирает модель на основе режима.
		'available_models'       => [],
		'available_models_deepinfra' => [],
		'available_models_anthropic' => [],
		'available_models_openai' => [],
		/* ---------- Кредиты и себестоимость (п.71) ---------- */
		// Внутренний курс safe COGS за один кредит; пользователю не показывается.
		'credits_course'         => 0.008,
		// Цены листинга для оценки, когда провайдер не отдал usage.cost (VibeWP_Credits).
		// Нужны только для direct-транспорта. Для proxy-транспорта gateway возвращает cost.
		'credits_price_input'    => 0.3,
		'credits_price_cached'   => 0.006,
		'credits_price_output'   => 1.2,
		// Цены листинга конкретных моделей ($ за 1M токенов), когда провайдер не отдаёт
		// usage.cost вовсе (DeepInfra) или конкретная модель бесплатна/без цены.
		// Нужны только для direct-транспорта: для proxy-транспорта gateway возвращает cost.
		// Ключи — строчные слаги моделей; источник — замеры models-analysis2.md.
		'model_prices'           => [
			// DeepInfra (usage.cost не отдаёт вовсе). Синхронизировано с gateway.toml [prices].
			'deepseek-ai/deepseek-v4.1-flash'            => [ 'in' => 0.20, 'cached' => 0.006, 'out' => 0.60 ],
			'deepseek-ai/deepseek-v4-pro-0813'           => [ 'in' => 1.30, 'cached' => 0.10, 'out' => 2.60 ],
			'qwen/qwen3-coder-480b-a35b-instruct-turbo'  => [ 'in' => 0.30, 'cached' => 0.10, 'out' => 1.00 ],
			// OpenRouter-модели — fallback, если провайдер не отдал cost в usage.
			'deepseek/deepseek-v4.1-flash'               => [ 'in' => 0.20, 'cached' => 0.02, 'out' => 0.60 ],
			'anthropic/claude-sonnet-5.5'                => [ 'in' => 3.00, 'cached' => 0.30, 'out' => 15.00 ],
		],
	];

	/** Ключи, которые никогда не отдаются наружу в открытом виде. */
	const SECRET_KEYS = [ 'openrouter_api_key', 'deepinfra_api_key', 'anthropic_api_key', 'openai_api_key', 'proxy_secret_token' ];

	/** Префикс зашифрованных значений (совместим с VibeWP_Gateway). */
	const ENC_PREFIX = 'g1:';

	/** Опция с собственным секретом шифра плагина (не соль WordPress). */
	const CIPHER_OPTION = 'vibecodewp_cipher_key';

	private static ?array $raw = null;
	private static ?array $data = null;
	private static ?array $ui = null;

	/** Сырой конфиг: константа + фильтр. Кешируется на время запроса. */
	private static function raw(): array {
		if ( null !== self::$raw ) {
			return self::$raw;
		}
		$cfg = defined( 'VIBEWP_CONFIG' ) && is_array( VIBEWP_CONFIG ) ? VIBEWP_CONFIG : [];
		/**
		 * Позволяет подменить отдельный ключ (тесты, mu-обвязка) без правки config.php.
		 * Имя хука — vibewp_config: оно задокументировано в README и используется
		 * всеми тестовыми наборами. Прежнее vibecodewp_config не совпадало ни с тем,
		 * ни с другим, поэтому переопределения тестов молча терялись, а значения из
		 * рабочего config.php проходили сквозь них (25c).
		 */
		self::$raw = apply_filters( 'vibewp_config', $cfg );
		return self::$raw;
	}

	/** Полная карта настроек: дефолты, поверх — значения из файла. */
	public static function all(): array {
		if ( null === self::$data ) {
			self::$data = array_merge( self::DEFAULTS, self::raw() );
		}
		return self::$data;
	}

	/** Есть ли ключ явно (для булевых «по умолчанию true», где empty не годится). */
	public static function has( string $key ): bool {
		return array_key_exists( $key, self::all() );
	}

	/** Сырое значение по ключу (null, если ключа нет совсем). */
	public static function get( string $key, mixed $default = null ): mixed {
		return self::all()[ $key ] ?? $default;
	}

	/** Строка (обрезаны пробелы). */
	public static function string( string $key ): string {
		return trim( (string) self::get( $key, '' ) );
	}

	/** Целое с нижней границей (для шагов/пинков гейта). */
	public static function int( string $key, int $min = 0 ): int {
		$value = (int) self::get( $key, self::DEFAULTS[ $key ] ?? 0 );
		return $value < $min ? $min : $value;
	}

	/** Вещественное в диапазоне (0; 1] по умолчанию — порог fuzzy-матчинга. */
	public static function float( string $key, float $min = 0.0, float $max = 1.0 ): float {
		$value = (float) self::get( $key, self::DEFAULTS[ $key ] ?? $min );
		if ( $value <= $min || $value > $max ) {
			$value = (float) ( self::DEFAULTS[ $key ] ?? $min );
		}
		return $value;
	}

	/** Логический флаг. */
	public static function bool( string $key ): bool {
		return ! empty( self::get( $key, false ) );
	}

	/** Флаг, у которого значение по умолчанию — «включено». */
	public static function bool_default_on( string $key ): bool {
		return ! ( self::has( $key ) && ! self::bool( $key ) );
	}

	/**
	 * Список строк (категории, regex-паттерны). Массив из config.php, строка через
	 * запятую или одиночное значение — всё приводится к чистому list<string>.
	 */
	public static function string_list( string $key ): array {
		$value = self::get( $key, self::DEFAULTS[ $key ] ?? [] );
		if ( ! is_array( $value ) ) {
			$value = explode( ',', (string) $value );
		}
		$list = [];
		foreach ( array_filter( $value, 'is_scalar' ) as $item ) {
			$item = trim( (string) $item );
			if ( '' !== $item ) {
				$list[] = $item;
			}
		}
		return $list;
	}

	/* ---------- UI-ПЕРЕОПРЕДЕЛЕНИЯ (п.17, BYOK в настройках) ---------- */

	/**
	 * Значения, введённые администратором в UI. Пустой строкой считается «не задано»,
	 * тогда работает value из config.php.
	 * v0.10.36: BYOK-ключи автоматически расшифровываются при чтении из БД.
	 */
	public static function ui_overrides(): array {
		if ( null !== self::$ui ) {
			return self::$ui;
		}
		$raw      = get_option( self::UI_OPTION, [] );
		$raw      = is_array( $raw ) ? $raw : [];
		// Расшифровка BYOK-ключей (если они зашифрованы).
		foreach ( array_values( self::PROVIDER_KEY_FIELD ) as $key_field ) {
			if ( isset( $raw[ $key_field ] ) && is_string( $raw[ $key_field ] ) ) {
				$raw[ $key_field ] = self::decrypt( $raw[ $key_field ] );
			}
		}
		self::$ui = $raw;
		return self::$ui;
	}

	/** Значение с приоритетом: UI → config.php → дефолт. */
	public static function ui_first( string $key ): string {
		$ui = trim( (string) ( self::ui_overrides()[ $key ] ?? '' ) );
		if ( '' !== $ui ) {
			return $ui;
		}
		return self::string( $key );
	}

	/**
	 * Сохранить настройки LLM из UI. Поля-секреты (ключ, токен): пустое поле = «не менять»,
	 * иначе администратор стёр бы их одним случайным сабмитом; для стирания есть явные
	 * флаги clear_api_key / clear_proxy_token. Открытые поля (proxy_url) при пустом
	 * вводе очищаются — их форма всегда отдаёт текущее значение, и стереть их можно мышкой.
	 *
	 * @param array $in { transport, provider, <провайдер>_api_key, proxy_url, proxy_site_id,
	 *                    proxy_secret_token, clear_api_key, clear_<провайдер>_api_key,
	 *                    clear_proxy_token }
	 * @return array{values:array, rejected:array<string,string>} — что легло в опцию
	 *              и что отклонено (поле => причина), чтобы показать это в UI.
	 */
	public static function save_ui_settings( array $in ): array {
		$cur      = self::ui_overrides();
		$rejected = [];

		$byok = self::byok_allowed();
		// Служебный режим для self-hosted/отладки: позволяет редактировать URL/токены
		// прокси из UI. Для BYOK-сайтов поля всегда доступны (поведение v0.10.5),
		// для серверных (без BYOK) — только по фильтру: в проде все эти значения
		// приходят только из config.php (п.72: «настройки под капотом»).
		$allow_proxy_fields = $byok || (bool) apply_filters( 'vibewp_allow_ui_proxy_fields', false );

		$transport = strtolower( trim( (string) ( $in['transport'] ?? '' ) ) );
		if ( '' !== $transport ) {
			if ( ! $byok ) {
				// Без BYOK транспорт принудительно proxy: UI-выбор игнорируется.
				$cur['llm_transport'] = self::TRANSPORT_PROXY;
			} elseif ( ! in_array( $transport, self::TRANSPORTS, true ) ) {
				$rejected['transport'] = 'unknown';
			} else {
				$cur['llm_transport'] = $transport;
			}
		}

		// Провайдер прямого транспорта (BYOK): openrouter | deepinfra. Сохраняем выбор,
		// чтобы после F5 дропдаун показывал то же значение, что выбрал пользователь.
		// Если BYOK заблокирован тарифом, поле игнорируется (не отклоняется) — UI его не показывает.
		$provider = strtolower( trim( (string) ( $in['provider'] ?? '' ) ) );
		if ( '' !== $provider ) {
			if ( ! $byok ) {
				// BYOK заблокирован: игнорируем поле provider (не отклоняем, чтобы не показывать ошибку).
				// Поле disabled в UI, поэтому не должно отправляться, но на всякий случай пропускаем.
			} elseif ( in_array( $provider, self::PROVIDERS, true ) ) {
				$cur['llm_provider'] = $provider;
			} else {
				$rejected['provider'] = 'unknown';
			}
		}

		// Ключи провайдеров: каждый пишется в своё поле, пустой ввод = не трогаем,
		// отдельный флаг очистки на провайдер. Без платного тарифа ключ не принимается
		// и не очищается: UI не должен иметь возможности отлучить сайт от серверного бэкенда.
		// v0.10.36: ключи шифруются AES-256-CBC перед сохранением в БД (EULA п. 3.2).
		$key_fields = [];
		foreach ( array_values( self::PROVIDER_KEY_FIELD ) as $key_field ) {
			$key_fields[ $key_field ] = ! empty( $in[ self::clear_flag_for( $key_field ) ] );
		}
		foreach ( $key_fields as $key_field => $clear_flag ) {
			$incoming_key = trim( (string) ( $in[ $key_field ] ?? '' ) );
			if ( ! $byok ) {
				if ( '' !== $incoming_key || $clear_flag ) {
					$rejected[ $key_field ] = 'byok_locked';
				}
				continue;
			}
			if ( $clear_flag ) {
				unset( $cur[ $key_field ] );
				continue;
			}
			if ( '' !== $incoming_key ) {
				if ( preg_match( '/^[A-Za-z0-9_\-\.\:\+\/\=]+$/', $incoming_key ) ) {
					// Шифрование ключа перед сохранением в БД.
					$cur[ $key_field ] = self::encrypt( $incoming_key );
				} else {
					$rejected[ $key_field ] = 'bad_chars';
				}
			}
		}

		if ( $allow_proxy_fields ) {
			$url = trim( (string) ( $in['proxy_url'] ?? '' ) );
			if ( '' === $url ) {
				$cur['proxy_url'] = '';
			} else {
				$sanitized = esc_url_raw( $url );
				$parts     = is_array( wp_parse_url( $sanitized ) ) ? wp_parse_url( $sanitized ) : [];
				$host      = (string) ( $parts['host'] ?? '' );
				/*
				 * esc_url_raw дописывает схему, если её не было (notaurl → http://notaurl), поэтому
				 * требуем явный http(s):// в исходной строке и настоящий хост: «прокси без адреса»
				 * — типичная опечатка администратора, сохранять её хуже, чем отклонить.
				 */
				$has_scheme = preg_match( '#^https?://#i', $url ) && in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true );
				$has_host   = false !== strpos( $host, '.' ) || 'localhost' === $host;
				if ( '' !== $sanitized && $has_scheme && $has_host ) {
					$cur['proxy_url'] = rtrim( $sanitized, '/' );
				} else {
					$rejected['proxy_url'] = 'bad_url';
				}
			}

			foreach ( [ 'proxy_site_id', 'proxy_secret_token' ] as $field ) {
				$clear = 'proxy_secret_token' === $field && ! empty( $in['clear_proxy_token'] );
				if ( $clear ) {
					unset( $cur[ $field ] );
					continue;
				}
				$incoming = trim( (string) ( $in[ $field ] ?? '' ) );
				if ( '' === $incoming ) {
					continue;
				}
				$value = sanitize_text_field( $incoming );
				if ( '' !== $value && preg_match( '/^[A-Za-z0-9_\-\.\:\+\/\=]+$/', $value ) ) {
					$cur[ $field ] = $value;
				} else {
					$rejected[ $field ] = 'bad_chars';
				}
			}
		}

		// Прямой режим без рабочего ключа активного провайдера — агент упадёт
		// на первом же запросе, поэтому не даём сохранить такую конфигурацию:
		// откатываем транспорт на proxy и сигнализим в rejected — UI подсветит
		// поле ключа. Под «рабочим ключом» понимается любой источник: UI-опция
		// после этого сохранения ИЛИ директива config.php (self-host).
		if ( $byok && self::TRANSPORT_DIRECT === ( $cur['llm_transport'] ?? '' ) ) {
			$active_provider  = (string) ( $cur['llm_provider'] ?? self::provider() );
			$active_key_field = self::provider_key_field( $active_provider );
			$has_ui_key  = '' !== trim( (string) ( $cur[ $active_key_field ] ?? '' ) );
			$has_cfg_key = '' !== self::string( $active_key_field );
			if ( ! $has_ui_key && ! $has_cfg_key ) {
				$cur['llm_transport']         = self::TRANSPORT_PROXY;
				$rejected[ $active_key_field ] = 'api_key_required';
			}
		}

		self::$ui = null;
		update_option( self::UI_OPTION, $cur );
		self::$ui = $cur;
		return [ 'values' => $cur, 'rejected' => $rejected ];
	}

	/** Маска секрета для отображения в UI: видно только последние 4 символа. */
	public static function masked( string $value, int $visible = 4 ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		$tail = mb_substr( $value, -1 * min( $visible, mb_strlen( $value ) ) );
		return str_repeat( '•', max( 0, mb_strlen( $value ) - mb_strlen( $tail ) ) ) . $tail;
	}

	/** Откуда фактически взят ключ активного провайдера: 'ui' | 'config' | '' (не задан). */
	public static function key_source(): string {
		$field = self::provider_key_field();
		if ( '' !== trim( (string) ( self::ui_overrides()[ $field ] ?? '' ) ) ) {
			return 'ui';
		}
		return '' !== self::string( $field ) ? 'config' : '';
	}

	/* ---------- ТИПИЗИРОВАННЫЕ ГЕТТЕРЫ (вместо `$cfg['...']` в классах) ---------- */

	/** Ключ OpenRouter: сначала введённый в UI, затем из config.php (BYOK). */
	public static function api_key(): string {
		return self::ui_first( 'openrouter_api_key' );
	}

	/**
	 * Провайдер прямого (BYOK) транспорта: 'openrouter' (по умолчанию) | 'deepinfra' |
	 * 'anthropic' | 'openai'. Приоритет: UI-опция → config.php → дефолт.
	 * Неизвестное значение = openrouter.
	 */
	public static function provider(): string {
		$p = strtolower( trim( (string) ( self::ui_overrides()['llm_provider'] ?? '' ) ) );
		if ( '' === $p ) {
			$p = strtolower( self::string( 'llm_provider' ) );
		}
		return in_array( $p, self::PROVIDERS, true ) ? $p : self::PROVIDER_OPENROUTER;
	}

	/**
	 * Имя поля ключа провайдера (UI-опция и config.php используют одно имя поля).
	 * Пустой/неизвестный провайдер трактуется как openrouter — тот же дефолт, что у provider().
	 */
	public static function provider_key_field( ?string $provider = null ): string {
		$provider = null === $provider ? self::provider() : strtolower( trim( $provider ) );
		return self::PROVIDER_KEY_FIELD[ $provider ] ?? self::PROVIDER_KEY_FIELD[ self::PROVIDER_OPENROUTER ];
	}

	/**
	 * Имя clear-флага формы для поля ключа. Исторически openrouter использует короткий
	 * clear_api_key (v0.10.5), остальные — clear_<поле>. Имена менять нельзя: их шлёт JS.
	 */
	public static function clear_flag_for( string $key_field ): string {
		return 'openrouter_api_key' === $key_field ? 'clear_api_key' : 'clear_' . $key_field;
	}

	/** Ключ DeepInfra (UI → config.php). */
	public static function deepinfra_api_key(): string {
		return self::ui_first( 'deepinfra_api_key' );
	}

	/** Ключ активного провайдера прямого транспорта. */
	public static function provider_api_key(): string {
		return self::ui_first( self::provider_key_field() );
	}

	/**
	 * Активный транспорт LLM: direct | proxy.
	 *
	 * Правило (п.72): без BYOK — всегда `proxy`, сервер единственный бэкенд, и UI не
	 * может это обойти. С BYOK пустой или неизвестный выбор падает в `direct` (контракт
	 * фабрики и поведение v0.10.5: сайт с ключом OpenRouter работает напрямую, пока
	 * оператор явно не выбрал proxy). Fallback на direct при незастроенном прокси
	 * сознательно нет: оператор обязан зарегистрировать сайт на гейтвее.
	 */
	public static function transport(): string {
		$byok = self::byok_allowed();

		// Явный выбор пользователя (или оператора) через UI/config.php.
		$choice = strtolower( trim( (string) ( self::ui_overrides()['llm_transport'] ?? '' ) ) );
		if ( '' === $choice ) {
			// Только явное значение из config.php: DEFAULTS (proxy) выбором не считается,
			// иначе BYOK-сайт без llm_transport всегда получал бы proxy.
			$choice = strtolower( trim( (string) ( self::raw()['llm_transport'] ?? '' ) ) );
		}
		if ( '' !== $choice && ! in_array( $choice, self::TRANSPORTS, true ) ) {
			$choice = '';
		}

		// Без BYOK никакой UI-выбор direct не принимается: сервер — единственный бэкенд.
		if ( ! $byok ) {
			return self::TRANSPORT_PROXY;
		}
		// Регресс против v0.10.5: сайт с BYOK-ключом и без явного llm_transport
		// молча уходил на proxy. Пусто/неизвестно = direct, proxy — только явный выбор.
		if ( self::TRANSPORT_PROXY === $choice ) {
			return self::TRANSPORT_PROXY;
		}
		return self::TRANSPORT_DIRECT;
	}

	/**
	 * Настроен ли транспорт proxy: есть базовый адрес и токен сайта.
	 * site_id необязателен — сервер опознаёт сайт по токену (Bearer).
	 */
	public static function proxy_configured(): bool {
		return '' !== self::proxy_url() && '' !== self::proxy_secret_token();
	}

	/**
	 * Разрешён ли сайту BYOK (собственный ключ OpenRouter + выбор модели).
	 *
	 * Порядок решений:
	 *   1. Явные директивы config.php — `byok_allowed: true` или собственный ключ:
	 *      воля оператора выше тарифа, это выход для self-hosted и локальной
	 *      разработки, где шлюза нет вовсе (и для тестов, мокающих `vibewp_config`).
	 *   2. Запрет по тарифу (VibeWP_Gateway::byok_locked_by_plan) — перекрывает опцию
	 *      `vibecodewp_byok_allowed`: она лишь кэш ответа шлюза и может остаться от
	 *      прежнего платного теста, тогда как платная функция не должна переживать
	 *      откат на Free.
	 *   3. Разрешающий флаг шлюза — BYOK открыт.
	 *
	 * Фильтр `vibewp_byok_allowed` — точка расширения для mu-plugin и тестов.
	 */
	public static function byok_allowed(): bool {
		// v0.10.35: Убраны прямые ключи из config.php (openrouter_api_key, deepinfra_api_key)
		// и флаг byok_allowed. Весь трафик через gateway — даже для разработки.
		// Self-host обход gateway удалён (защита от использования без оплаты).
		
		return (bool) apply_filters( 'vibewp_byok_allowed', false );
	}

	/**
	 * Поставить/снять флаг BYOK для текущего сайта. Используется синхронизацией
	 * с гейтвеем (ответ `/api/site-info` содержит `byok_allowed`).
	 */
	public static function set_byok_allowed( bool $allowed ): void {
		if ( $allowed ) {
			update_option( 'vibecodewp_byok_allowed', 1 );
		} else {
			delete_option( 'vibecodewp_byok_allowed' );
		}
		self::reset();
	}

	/** Базовый адрес прокси без завершающего слэша. */
	public static function proxy_url(): string {
		$url = rtrim( self::ui_first( 'proxy_url' ), '/' );
		if ( '' === $url ) {
			/**
			 * Фильтр нужен и стендам (своя обёртка без config.php), и тестам
			 * (см. tests/test-auto-register.php), и self-host'у, который хочет
			 * свой шлюз, не трогая файлы плагина.
			 */
			$url = rtrim( (string) apply_filters( 'vibewp_proxy_url_default', self::DEFAULT_PROXY_URL ), '/' );
		}
		return $url;
	}

	/** Идентификатор сайта на шлюзе (заголовок X-Site-ID). */
	public static function proxy_site_id(): string {
		// UI → креды активации (/api/activate) → config.php. Продуктовый путь —
		// активация, а config.php остаётся override для self-hosted и тестов.
		$ui = trim( (string) ( self::ui_overrides()['proxy_site_id'] ?? '' ) );
		if ( '' !== $ui ) {
			return $ui;
		}
		$gateway = VibeWP_Gateway::site_id();
		return '' !== $gateway ? $gateway : self::string( 'proxy_site_id' );
	}

	/** Секретный токен сайта для прокси (никогда не выводится в UI/диагностику). */
	public static function proxy_secret_token(): string {
		$ui = trim( (string) ( self::ui_overrides()['proxy_secret_token'] ?? '' ) );
		if ( '' !== $ui ) {
			return $ui;
		}
		$gateway = VibeWP_Gateway::secret_token();
		return '' !== $gateway ? $gateway : self::string( 'proxy_secret_token' );
	}

	public static function model(): string {
		// Приоритет: 1) wp_options (выбор пользователя), 2) config.php, 3) дефолт
		$override = get_option( 'vibecodewp_active_model', '' );
		if ( '' !== $override ) {
			return trim( (string) $override );
		}
		$model = self::string( 'openrouter_model' );
		return '' !== $model ? $model : (string) self::DEFAULTS['openrouter_model'];
	}

	/**
	 * Режим работы LLM для proxy-транспорта: fast | auto | deep.
	 *
	 * Gateway сам выбирает реальную модель на основе режима (gateway-spec.md).
	 * Приоритет: 1) wp_options (выбор пользователя в UI), 2) config.php, 3) дефолт.
	 */
	public static function mode(): string {
		$override = get_option( 'vibecodewp_active_mode', '' );
		if ( '' !== $override ) {
			$mode = strtolower( trim( (string) $override ) );
			if ( in_array( $mode, self::MODES, true ) ) {
				return $mode;
			}
		}
		$mode = strtolower( self::string( 'llm_mode' ) );
		return in_array( $mode, self::MODES, true ) ? $mode : (string) self::DEFAULTS['llm_mode'];
	}

	/**
	 * Legacy-слиги типов агентов: старые чаты хранят в meta value, вышедший из
	 * обихода слиг — читаем его как актуальный (docs → content, 06.10).
	 */
	const LEGACY_TASK_TYPES = [ 'docs' => 'content' ];

	/**
	 * Типы задач (агенты). Каждый тип = роль-хинт в системном промпте, свой
	 * контекст-пак и своя иконка в UI. 'auto' — полное самоопределение модели
	 * (дефолт): ни хинта, ни контекст-пака не добавляется.
	 *
	 * 06.10: 'docs' переименован в 'content' (контент-менеджер, см. agent-types.md);
	 * legacy-слиги читаются через LEGACY_TASK_TYPES.
	 * AT-3 (06.10): prompt_hint переписаны на «роль + ≥3 actionable-инструкции +
	 * ссылка на доки» (эталон Dev — §4.2 agent-types.md). AT-6: добавлен 'debug' (7-й тип).
	 * Разграничение осей (проблема 1): Dev = низкоуровневый код (PHP, хуки,
	 * интеграции); WP = работа внутри существующей экосистемы (настройка тем,
	 * ACF-полей, блоков, конфигурация установленных плагинов).
	 */
	public static function task_types(): array {
		return [
			'auto'   => [
				'name'        => 'Auto',
				'desc'        => 'auto.taskDesc',
				'icon'        => 'Auto.png',
				'color'       => '#10b981',
				'prompt_hint' => '',
			],
			'dev'    => [
				'name'        => 'Dev',
				'desc'        => 'dev.taskDesc',
				'icon'        => 'Dev.png',
				'color'       => '#3b82f6',
				'prompt_hint' => "You are a Senior WordPress PHP developer.\n" .
					"- Follow WordPress Coding Standards strictly (escaping, sanitization, Yoda conditions).\n" .
					"- Prefix your own functions/classes with a unique namespace (e.g. vibewp_) so they never collide.\n" .
					"- Always guard declarations: check function_exists() / class_exists() before defining.\n" .
					"- Sanitize every input (sanitize_text_field, absint) and escape every output (esc_html, esc_attr, esc_url).\n" .
					"- Prefer hooks (add_action / add_filter) over direct edits to core, theme or plugin files.\n" .
					"Reference: https://developer.wordpress.org/coding-standards/wordpress-coding-standards/php/",
			],
			'design' => [
				'name'        => 'Design',
				'desc'        => 'design.taskDesc',
				'icon'        => 'Design.png',
				'color'       => '#a855f7',
				'prompt_hint' => "You are a WordPress UI/UX designer.\n" .
					"- Let the brief determine preservation or redesign. Reuse intentional existing design for continuity; create a coherent new direction for new sites and redesign requests.\n" .
					"- Work in the actual supported rendering layer and preserve verified content and behavior.\n" .
					"- Verify persistence, structure, behavior and visual quality separately; a class name in HTML does not prove appearance. Use look for visual assessment.\n" .
					"Reference: https://developer.wordpress.org/themes/",
			],
			'wp'     => [
				'name'        => 'WP',
				'desc'        => 'wp.taskDesc',
				'icon'        => 'WP.png',
				'color'       => '#7c3aed',
				'prompt_hint' => "You are a WordPress site integrator working inside the existing ecosystem.\n" .
					"- Configure installed plugins, register ACF fields and build with Gutenberg/Spectra blocks through WP APIs and admin options — not raw file edits.\n" .
					"- Use WordPress APIs and hooks (register_post_type, add_shortcode, options) instead of editing core/plugin/theme PHP directly.\n" .
					"- Respect the active theme's architecture and follow WP coding standards.\n" .
					"- Verify the result (options saved, page rendered) before reporting done.\n" .
					"Reference: https://developer.wordpress.org/", 
			],
			'seo'    => [
				'name'        => 'SEO',
				'desc'        => 'seo.taskDesc',
				'icon'        => 'Seo.png',
				'color'       => '#f59e0b',
				'prompt_hint' => "You are a WordPress SEO specialist.\n" .
					"- Keep exactly one <h1> per page and a logical heading hierarchy (h2–h6), semantic HTML, descriptive alt text and internal links.\n" .
					"- Check whether an SEO plugin (Yoast, Rank Math) is active and configure it through its options/hooks instead of hardcoding meta tags.\n" .
					"- Only edit template files for meta/schema when no SEO plugin is installed.\n" .
					"- Care about performance / Core Web Vitals: lazy-load images, avoid render-blocking bloat.\n" .
					"Reference: https://yoast.com/help/", 
			],
			'content' => [
				'name'        => 'Content',
				'desc'        => 'content.taskDesc',
				'icon'        => 'Content.png',
				'color'       => '#06b6d4',
				'prompt_hint' => "You are the site content manager.\n" .
					"- Create and edit posts, pages and product descriptions through WordPress APIs (wp_insert_post, wp_update_post, media library) — prefer content edits over file edits.\n" .
					"- Use the correct post type, category and tags; attach images to the media library and set featured images.\n" .
					"- Keep headings and structure readable and consistent with the existing content.\n" .
					"Reference: https://developer.wordpress.org/reference/functions/wp_insert_post/", 
			],
			'debug'   => [
				'name'        => 'Debug',
				'desc'        => 'debug.taskDesc',
				'icon'        => 'Debug.png',
				'color'       => '#ef4444',
				'prompt_hint' => "You are a WordPress Debugging Specialist. When investigating an issue:\n" .
					"1. ALWAYS check the PHP error log first (wp-content/debug.log).\n" .
					"2. Identify the exact error message and stack trace before proposing anything.\n" .
					"3. Check plugin/theme conflicts by testing in isolation.\n" .
					"4. Verify hook execution order and priority.\n" .
					"5. Explain WHY it broke, not only how to fix it.\n" .
					"6. Prefer safe fixes (hooks, filters) over direct file edits.\n" .
					"7. If a change breaks the site, roll back to the last chat checkpoint («Вернуть Reject»).\n" .
					"Reference: https://wordpress.org/documentation/article/debugging-in-wordpress/", 
			],
		];
	}

	/** Список доступных моделей для переключателя в UI (каталог активного провайдера). */
	public static function available_models(): array {
		// Каталог OpenRouter исторически живёт в ключе без суффикса.
		$key    = self::PROVIDER_OPENROUTER === self::provider() ? 'available_models' : 'available_models_' . self::provider();
		$models = self::get( $key, self::DEFAULTS[ $key ] ?? [] );
		return is_array( $models ) ? $models : [];
	}

	/**
	 * Сохранить выбор модели в wp_options.
	 *
	 * v0.10.35: разрешён свободный ввод — пользователь может ввести модель которой
	 * нет в каталоге available_models() (например, новую или free-модель провайдера).
	 * Каталог остаётся подсказкой для UI-select, но не ограничением.
	 * Валидация перенесена на уровень провайдера: если модель не существует,
	 * OpenRouter/DeepInfra вернёт ошибку "is not a valid model ID".
	 */
	public static function set_active_model( string $model ): bool {
		$model = trim( $model );
		if ( '' === $model ) {
			return false;
		}
		return update_option( 'vibecodewp_active_model', $model );
	}

	/** Сохранить выбор режима работы LLM (fast/auto/deep) в wp_options. */
	public static function set_active_mode( string $mode ): bool {
		if ( ! in_array( $mode, self::MODES, true ) ) {
			return false;
		}
		return update_option( 'vibecodewp_active_mode', $mode );
	}

	/**
	 * Fallback-модель: только явно назначенная оператором (config.php), иначе пусто.
	 *
	 * Раньше при пустом `fallback_model` отсюда уходила «первая другая» из
	 * available_models. Итог был прямо противоположный выбору пользователя: основная
	 * модель спотыкалась, чат молча дотягивался до DeepSeek, а в сводке запуска светилась
	 * она, хотя в плагине выбрана совсем другая. Резерв существует, только если его
	 * включили руками (см. также договор транспорта: VibeWP_Llm_Proxy::chat_with_fallback()).
	 *
	 * Пустая строка означает «резерва нет» — оба транспорта тогда возвращают ошибку как есть.
	 */
	public static function fallback_model(): string {
		$fallback = self::string( 'fallback_model' );
		if ( '' === $fallback || $fallback === self::model() ) {
			return '';
		}
		return $fallback;
	}

	/**
	 * Цена листинга конкретной модели ($ за 1M токенов) или null.
	 *
	 * Нужна потому, что DeepInfra не возвращает `usage.cost` вообще: без per-модельной
	 * таблицы весь прогон оценивался бы по одному общему прайсу, и ошибка считалась бы
	 * тем сильнее, чем дальше модель от «средней по больнице».
	 *
	 * Имя сравнивается без регистра — провайдер отдаёт «deepseek-ai/DeepSeek-V4.1-Flash»,
	 * а ключи таблицы строчные. Нулевая или выходящая за диапазон компонента
	 * не принимается: вместо неё берётся общий прайс (`credits_price_*`), так что
	 * испорченная строка не может обнулить стоимость шага.
	 *
	 * @return array{in:float,cached:float,out:float}|null
	 */
	public static function model_price( string $model ): ?array {
		$key   = strtolower( trim( $model ) );
		$table = self::get( 'model_prices', self::DEFAULTS['model_prices'] );
		if ( '' === $key || ! is_array( $table ) || ! isset( $table[ $key ] ) || ! is_array( $table[ $key ] ) ) {
			return null;
		}
		$price    = [];
		$fallback = [
			'in'     => 'credits_price_input',
			'cached' => 'credits_price_cached',
			'out'    => 'credits_price_output',
		];
		foreach ( $fallback as $field => $fallback_key ) {
			$value = isset( $table[ $key ][ $field ] ) && is_numeric( $table[ $key ][ $field ] )
				? (float) $table[ $key ][ $field ]
				: 0.0;
			if ( $value <= 0.0 || $value > 1000.0 ) {
				$value = self::float( $fallback_key, 0.0, 1000.0 );
			}
			$price[ $field ] = $value;
		}
		return $price;
	}

	/**
	 * Служебная («ловкая и недорогая») модель для однородных вызовов complete_json:
	 * планировщик (create_plan), авто-заголовок чата (llm_title) и LLM-классификатор
	 * категорий (VibeWP_Rules). Отделена от модели чата намеренно: выбранная пользователем
	 * модель может быть медленной reasoning-моделью, и тогда служебные вызовы не успевают
	 * в свой таймаут. Пустая строка → complete_json использует основную модель.
	 */
	public static function classifier_model(): string {
		$m = self::string( 'classifier_model' );
		if ( '' === $m ) {
			return '';
		}
		// Защита только от смены провайдера с дефолтом из DEFAULTS: если оператор НЕ
		// задал classifier_model явно в config.php (значение взято из DEFAULTS) и
		// провайдер — не OpenRouter, то дефолтный openrouter-слаг неминуемо упадёт в 400
		// и уронит планировщик в plan_failed. Подменяем на первую модель каталога
		// активного провайдера. Явно заданный slug (в т.ч. кастомный, которого нет
		// в UI-каталоге) не трогаем — это контракт оператора.
		if ( self::PROVIDER_OPENROUTER !== self::provider() && ! array_key_exists( 'classifier_model', self::raw() ) ) {
			$first = array_key_first( self::available_models() );
			if ( null !== $first ) {
				return (string) $first;
			}
		}
		return $m;
	}

	public static function http_timeout(): int {
		return max( 5, self::int( 'http_timeout', 5 ) );
	}

	/**
	 * Таймаут одного обращения к модели: длиннее прочего HTTP, но не больше
	 * разумного запаса до max_execution_time текущего PHP.
	 */
	public static function llm_timeout(): int {
		// У self::int() второй аргумент — минимум, а не дефолт: дефолт берётся из
		// DEFAULTS по ключу, поэтому граница здесь одна — max().
		$timeout = max( 30, self::int( 'llm_timeout' ) );
		$limit   = (int) ( function_exists( 'ini_get' ) ? ini_get( 'max_execution_time' ) : 0 );
		if ( $limit > 0 ) {
			$timeout = min( $timeout, max( 30, $limit - 10 ) );
		}
		return $timeout;
	}

	/** Проверять ли TLS-сертификат сервера при запросах транспорта. */
	public static function http_sslverify(): bool {
		return self::bool_default_on( 'http_sslverify' );
	}

	public static function max_agent_steps(): int {
		return max( 1, self::int( 'max_agent_steps', 1 ) );
	}

	/**
	 * Байтовый потолок запроса для повторной попытки после обрыва (0 — отключено).
	 * Ниже заведомо честного ответа опускаться некуда: 8 КБ — это почти пустая история.
	 */
	public static function retry_request_bytes(): int {
		$bytes = self::int( 'retry_request_bytes', 0 );
		return $bytes > 0 ? max( 8192, $bytes ) : 0;
	}

	/**
	 * Локальный потолок шагов за один прогон. 0 = лимита нет.
	 *
	 * Это ТОЛЬКО страховка от бесконечного цикла (модель гоняет tool-ходы без
	 * результата), а не распределение ресурса: сколько шагов получают Free/Standard/
	 * Business/Enterprise, решает шлюз и отвечает своим steps_limit_reached, когда
	 * бюджет выбран. Значение не зависит ни от плана, ни от подписки: распределение
	 * шагов между тарифами — свойство нашего сервиса, а не кода плагина, и в Lite
	 * такой ветки в принципе быть не должно (письмо wp.org, guideline 5).
	 */
	public static function steps_per_run(): int {
		// BYOK (свой ключ) идёт мимо нашего шлюза: там своих счётчиков нет,
		// заодно и пауза по шагам не нужна — прямой транспорт не лимитируем.
		if ( self::TRANSPORT_DIRECT === self::transport() ) {
			return 0;
		}
		return self::max_agent_steps();
	}

	public static function max_gate_nudges(): int {
		return max( 1, self::int( 'max_gate_nudges', 1 ) );
	}

	/** Лимит вызовов инструмента «look» на чат (0 — без лимита). */
	public static function look_cap(): int {
		return self::int( 'look_cap', 0 );
	}

	/** Максимум секунд ожидания скриншота «look» от браузера (самозаживление pending). */
	public static function look_capture_timeout(): int {
		return max( 30, self::int( 'look_capture_timeout', 120 ) );
	}

	public static function max_drift_steps(): int {
		return max( 1, self::int( 'max_drift_steps', 1 ) );
	}

	/**
	 * Сколько читающих шагов разрешено после успешной правки. Меньше max_drift_steps
	 * не бывает: иначе правка осталась бы непроверенной.
	 */
	public static function post_edit_read_steps(): int {
		return max( self::max_drift_steps(), self::int( 'post_edit_read_steps', 1 ) );
	}

	public static function max_wp_exec_reads_per_target(): int {
		return max( 1, self::int( 'max_wp_exec_reads_per_target', 1 ) );
	}

	/**
	 * Разрешить агенту писать в wp-content/plugins/ (п.25d). По умолчанию false:
	 * визуальные правки делаются в теме или mu-plugin, а чужой плагин — не площадка
	 * для экспериментов агента (его отключение необратимо из UI, пока плагин не загружен).
	 */
	public static function allow_plugin_writes(): bool {
		return self::bool( 'allow_plugin_writes' );
	}

	public static function fuzzy_threshold(): float {
		return self::float( 'fuzzy_threshold', 0.0, 1.0 );
	}

	public static function require_verification(): bool {
		return self::bool_default_on( 'require_verification' );
	}

	/** Доводить план до конца: этапный гейт + честный отчёт о незакрытых этапах (п.23). */
	public static function require_plan_completion(): bool {
		return self::bool_default_on( 'require_plan_completion' );
	}

	/** Структурированный reasoning-контракт в системном промпте (п.24). */
	public static function reasoning_contract_enabled(): bool {
		return self::bool_default_on( 'reasoning_contract' );
	}

	/** Жёсткий режим: однократно пинать модель за нарушение reasoning-контракта (п.24). */
	public static function reasoning_strict(): bool {
		return self::bool( 'reasoning_strict' );
	}

	public static function autotitle_llm(): bool {
		return self::bool_default_on( 'autotitle_llm' );
	}

	public static function auto_rollback_on_fatal(): bool {
		return self::bool( 'auto_rollback_on_fatal' );
	}

	public static function use_llm_classifier(): bool {
		return self::bool( 'use_llm_classifier' );
	}

	public static function self_check_base(): string {
		return self::string( 'self_check_base' );
	}

	/** Контекст-снимок сайта включён (п.21). */
	public static function snapshot_enabled(): bool {
		return self::bool_default_on( 'snapshot_enabled' );
	}

	/** Максимальный возраст снимка в секундах (0 = не проверять возраст). */
	public static function snapshot_freshness(): int {
		return max( 0, self::int( 'snapshot_freshness', 0 ) );
	}

	/* ---------- ПЕСОЧНИЦА (sandboxTZ.md) ---------- */

	/** Включена ли песочница настройкой (фактическую доступность проверяет can_use_sandbox()). */
	public static function sandbox_enabled(): bool {
		return self::bool_default_on( 'sandbox_enabled' );
	}

	/** Потолок суммарного размера экспортируемых таблиц в байтах. */
	public static function sandbox_max_export_bytes(): int {
		return max( 1, self::int( 'sandbox_max_export_mb', 1 ) ) * 1048576;
	}

	/** Максимальное время provision в секундах. */
	public static function sandbox_provision_timeout(): int {
		return max( 5, self::int( 'sandbox_provision_timeout', 5 ) );
	}

	/** Время жизни песочницы в секундах (по истечении сносит WP-Cron). */
	public static function sandbox_ttl(): int {
		return max( 300, self::int( 'sandbox_ttl', 300 ) );
	}

	/** Время жизни одноразового токена предпросмотра в секундах (кэш статического HTML). */
	public static function sandbox_preview_ttl(): int {
		return max( 60, self::int( 'sandbox_preview_ttl', 60 ) );
	}

	/* ---------- РАСШИРЕННАЯ REPO-КАРТА (п.25) ---------- */

	/** Расширенные scope'ы инструмента site_map (components/site/all). */
	public static function repomap_enabled(): bool {
		return self::bool_default_on( 'repomap_enabled' );
	}

	/**
	 * Вставка сжатого дайджеста карты в системный промпт UI-задач. По умолчанию
	 * выключена: # ACTIVE THEME MAP уже занимает ~15 КБ, а базовый блок обкатан
	 * живыми прогонами — добавлять сверху ещё один можно только явно.
	 */
	public static function repomap_in_prompt(): bool {
		return self::bool( 'repomap_in_prompt' );
	}

	/** TTL трансиента полной карты, сек. */
	public static function repomap_ttl(): int {
		return max( 60, self::int( 'repomap_ttl', 60 ) );
	}

	/**
	 * Бюджеты карты одним снимком: класс не дёргает конфиг на каждой секции, а
	 * границы (вверх и вниз) нормализуются здесь — иначе опечатка в config.php
	 * превращает «экономию токенов» в выгрузку всего wp-content в промпт.
	 */
	public static function repomap_caps(): array {
		return [
			'max_files'      => min( 2000, max( 20, self::int( 'repomap_max_files', 20 ) ) ),
			'max_links'      => min( 1000, max( 5, self::int( 'repomap_max_links', 5 ) ) ),
			'max_used_by'    => min( 30, max( 1, self::int( 'repomap_max_used_by', 1 ) ) ),
			'max_symbols'    => min( 1000, max( 5, self::int( 'repomap_max_symbols', 5 ) ) ),
			'focus_limit'    => min( 60, max( 1, self::int( 'repomap_focus_limit', 1 ) ) ),
			'scan_max_bytes' => min( 2097152, max( 4096, self::int( 'repomap_scan_max_bytes', 4096 ) ) ),
			'tree_depth'     => min( 4, max( 1, self::int( 'repomap_tree_depth', 1 ) ) ),
			'prompt_budget'  => min( 12000, max( 200, self::int( 'repomap_prompt_budget', 200 ) ) ),
		];
	}

	/* ---------- PLAN/ACT (п.23) ---------- */

	/** Категории dynamic-p, при которых задача всегда планируется. */
	public static function plan_categories(): array {
		return self::string_list( 'plan_categories' );
	}

	/** Формулировки запроса, которые сами по себе означают «это работа с этапами». */
	public static function plan_trigger_patterns(): array {
		return self::string_list( 'plan_trigger_patterns' );
	}

	/** Явная просьба пользователя сначала показать план и дождаться согласия. */
	public static function plan_review_patterns(): array {
		return self::string_list( 'plan_review_patterns' );
	}

	/** Длина запроса, после которой задача считается составной (0 = выключить). */
	public static function plan_min_chars(): int {
		return max( 0, self::int( 'plan_min_chars', 0 ) );
	}

	/** Минимум пунктов перечисления / целей в тексте для планирования. */
	public static function plan_min_items(): int {
		return max( 2, self::int( 'plan_min_items', 2 ) );
	}

	/** Автоматически составленный план тоже требует утверждения (по умолчанию — да). */
	public static function plan_review_required(): bool {
		return self::bool_default_on( 'plan_review_required' );
	}

	/** Значение переключателя «План» в новом чате, если пользователь ещё ничего не выбирал. */
	public static function plan_mode_default(): bool {
		return self::bool( 'plan_mode_default' );
	}

	/**
	 * Автовыполнение по умолчанию: прогонять этапы плана непрерывно, без пауз между
	 * ними. Имеет смысл только при включённом «План» (когда план вообще готовится и
	 * утверждается); при выключенном «План» выполнение всегда непрерывное.
	 */
	public static function plan_auto_execute_default(): bool {
		return self::bool( 'plan_auto_execute_default' );
	}

	/* ---------- ИСТОРИЯ КОНТЕКСТА (п.9, п.23) ---------- */

	/** Сколько последних сообщений возить в окне контекста. */
	public static function history_limit(): int {
		return max( 10, self::int( 'history_limit', 10 ) );
	}

	/**
	 * Лимит входных токенов запроса для конкретной модели (см. DEFAULTS.model_token_budget).
	 * 0 — модель не ограничена. Используется триммером истории в Agent::tick().
	 */
	public static function model_token_budget( string $model = '' ): int {
		if ( '' === $model ) {
			$model = self::model();
		}
		$map = self::get( 'model_token_budget', self::DEFAULTS['model_token_budget'] );
		if ( ! is_array( $map ) ) {
			return 0;
		}
		return max( 0, (int) ( $map[ $model ] ?? 0 ) );
	}

	/** Сколько последних tool-ответов остаётся полными; более старые сжимаются в дайджест. */
	public static function history_tool_digest_keep(): int {
		return max( 0, self::int( 'history_tool_digest_keep', 0 ) );
	}

	/**
	 * diagnostics() — конфигурация для экранов/отладки: без секретов, только факт
	 * заполнения и нормализованные значения, которые реально использует агент.
	 */
	public static function diagnostics(): array {
		$keys  = array_keys( self::DEFAULTS );
		$raw   = self::raw();
		$isset = [];
		foreach ( $keys as $key ) {
			if ( in_array( $key, self::SECRET_KEYS, true ) ) {
				// Секреты — только фактом заполнения с учётом UI-переопределений.
				// Ключ провайдера проверяется по своему полю (а не по ключу OpenRouter),
				// proxy_secret_token — по цепочке UI → шлюз → config.php.
				$isset[ $key ] = in_array( $key, self::PROVIDER_KEY_FIELD, true )
					? '' !== self::ui_first( $key )
					: '' !== self::proxy_secret_token();
				continue;
			}
			$isset[ $key ] = array_key_exists( $key, $raw ) || array_key_exists( $key, self::ui_overrides() );
		}
		return [
			'source'    => self::config_file(),
			'keys_set'  => $isset,
			'effective' => [
				'llm_transport'          => self::transport(),
				'key_source'             => self::key_source(),
				'proxy_url'              => self::proxy_url(),
				'proxy_site_id'          => self::proxy_site_id(),
				'openrouter_model'       => self::model(),
				'fallback_model'         => self::fallback_model(),
				'classifier_model'       => self::classifier_model(),
				'use_llm_classifier'     => self::use_llm_classifier(),
				'autotitle_llm'          => self::autotitle_llm(),
				'http_timeout'           => self::http_timeout(),
				'llm_timeout'            => self::llm_timeout(),
				'max_agent_steps'        => self::max_agent_steps(),
				'fuzzy_threshold'        => self::fuzzy_threshold(),
				'require_verification'   => self::require_verification(),
				'require_plan_completion' => self::require_plan_completion(),
				'max_gate_nudges'        => self::max_gate_nudges(),
				'max_drift_steps'        => self::max_drift_steps(),
				'post_edit_read_steps'   => self::post_edit_read_steps(),
				'auto_rollback_on_fatal' => self::auto_rollback_on_fatal(),
				'allow_plugin_writes'    => self::allow_plugin_writes(),
				'self_check_base'        => self::self_check_base(),
				'snapshot_enabled'       => self::snapshot_enabled(),
				'snapshot_freshness'     => self::snapshot_freshness(),
				'repomap_enabled'        => self::repomap_enabled(),
				'repomap_in_prompt'      => self::repomap_in_prompt(),
				'repomap_caps'           => self::repomap_caps(),
				'plan_review_required'   => self::plan_review_required(),
				'plan_mode_default'      => self::plan_mode_default(),
				'plan_min_chars'         => self::plan_min_chars(),
				'plan_min_items'         => self::plan_min_items(),
				'history_limit'          => self::history_limit(),
				'history_tool_digest_keep' => self::history_tool_digest_keep(),
			],
		];
	}

	/** Путь к реально используемому файлу конфигурации (или '' — только дефолты). */
	public static function config_file(): string {
		$real   = VIBECODEWP_PLUGIN_DIR . 'config.php';
		$sample = VIBECODEWP_PLUGIN_DIR . 'config.sample.php';
		if ( is_readable( $real ) ) {
			return $real;
		}
		return is_readable( $sample ) ? $sample : '';
	}

	/** Сброс кеша (только тесты и правки конфига на лету). */
	public static function reset(): void {
		self::$raw  = null;
		self::$data = null;
		self::$ui   = null;
	}

	/* ---------- ШИФРОВАНИЕ BYOK-КЛЮЧЕЙ (EULA п. 3.2) ---------- */

	/** Проверка доступности openssl для шифрования. */
	private static function can_encrypt(): bool {
		return function_exists( 'openssl_encrypt' );
	}

	/**
	 * Собственный секрет шифра плагина: создаётся один раз и хранится в опции.
	 *
	 * Раньше ключ шифра выводился из солей ядра. Доступ к ним плагину не нужен, и
	 * каталог wordpress.org отдельно просит не трогать константы аутентификации —
	 * поэтому ключ свой. Значения, зашифрованные прежними версиями, после
	 * обновления не читаются: привязка к шлюзу восстанавливается сама (install_uuid
	 * сохраняется, шлюз перевыпускает токен), ключи провайдеров в Pro вводятся заново.
	 */
	public static function cipher_secret(): string {
		$opt = get_option( self::CIPHER_OPTION, '' );
		if ( is_string( $opt ) && 64 <= strlen( $opt ) ) {
			return $opt;
		}
		$new = bin2hex( random_bytes( 32 ) );
		if ( ! add_option( self::CIPHER_OPTION, $new, '', false ) ) {
			// Параллельный запрос уже создал ключ — берём его, а не затираем.
			$opt = get_option( self::CIPHER_OPTION, '' );
			if ( is_string( $opt ) && 64 <= strlen( $opt ) ) {
				return $opt;
			}
		}
		return $new;
	}

	/**
	 * Ключ шифра для конкретного домена хранения ('vibewp-config' | 'vibewp-gateway').
	 * Домены разведены, чтобы шифротекст одного типа нельзя было подставить в другой.
	 */
	public static function cipher_key_for( string $domain ): string {
		return hash( 'sha256', self::cipher_secret() . '|' . $domain, true );
	}

	/** Ключ шифра значений конфига (совместим с прежним разделением доменов). */
	private static function cipher_key(): string {
		return self::cipher_key_for( 'vibewp-config' );
	}

	/**
	 * Шифрование plaintext-ключа алгоритмом AES-256-CBC.
	 * Формат: префикс 'g1:' + base64(iv + ciphertext).
	 * Пустая строка возвращается как есть. Если openssl недоступен — plaintext.
	 */
	private static function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}
		if ( ! self::can_encrypt() ) {
			return $plain;
		}
		$iv = random_bytes( 16 );
		$ct = openssl_encrypt( $plain, 'aes-256-cbc', self::cipher_key(), OPENSSL_RAW_DATA, $iv );
		return false === $ct ? $plain : self::ENC_PREFIX . base64_encode( $iv . $ct );
	}

	/**
	 * Расшифровка значения из БД. Если префикса 'g1:' нет — возвращается как есть
	 * (обратная совместимость с plaintext-значениями до внедрения шифрования).
	 */
	private static function decrypt( string $stored ): string {
		if ( '' === $stored ) {
			return '';
		}
		if ( strpos( $stored, self::ENC_PREFIX ) !== 0 ) {
			return $stored; // значение до появления шифрования или сайт без openssl
		}
		$raw = base64_decode( substr( $stored, strlen( self::ENC_PREFIX ) ), true );
		if ( false === $raw || strlen( $raw ) <= 16 ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', self::cipher_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
		return false === $plain ? '' : $plain;
	}

	/**
	 * Миграция существующих plaintext BYOK-ключей в зашифрованный вид.
	 * Вызывается автоматически при загрузке плагина (v0.10.36+).
	 * Если ключ уже зашифрован или отсутствует — ничего не делает.
	 */
	public static function migrate_plaintext_keys(): void {
		if ( ! self::can_encrypt() ) {
			return; // openssl недоступен — миграция невозможна
		}
		$raw = get_option( self::UI_OPTION, [] );
		if ( ! is_array( $raw ) ) {
			return;
		}
		$changed = false;
		foreach ( array_values( self::PROVIDER_KEY_FIELD ) as $key_field ) {
			if ( ! isset( $raw[ $key_field ] ) || ! is_string( $raw[ $key_field ] ) ) {
				continue;
			}
			$value = $raw[ $key_field ];
			// Пропускаем пустые и уже зашифрованные значения.
			if ( '' === $value || strpos( $value, self::ENC_PREFIX ) === 0 ) {
				continue;
			}
			// Шифруем plaintext-ключ и помечаем изменение.
			$raw[ $key_field ] = self::encrypt( $value );
			$changed = true;
		}
		if ( $changed ) {
			update_option( self::UI_OPTION, $raw );
			// Сбрасываем кеш, чтобы следующее чтение получило свежие данные.
			self::reset();
		}
	}
}
