<?php
/**
 * VibeWP_Gateway — клиент контрольной плоскости шлюза (tarifs.md, T-1…T-7).
 *
 * Данные LLM-запросов (mode/messages/tools) ходят через VibeWP_Llm_Proxy. Здесь —
 * всё остальное: привязка установки к подписке (/api/activate), актуализация
 * баланса (/api/config) и хранение кредов, которые выдаёт активация.
 *
 * api_key подписки и secret_token сайта — секреты: в wp_options они лежат
 * зашифрованными (AES-256-CBC, ключ — собственный секрет плагина из опции
 * vibecodewp_cipher_key), наружу отдаются только маски (T-6). Шифрование — не
 * панацея (доступ к БД вместе с ключом его снимет), но оно отсекает чтение опций
 * соседними плагинами и случайные дампы БД.
 *
 * Активация необратима по смыслу: шлюз перевыпускает secret_token, поэтому
 * повторная активация инвалидирует предыдущие креды сайта. Отсюда attempts=1 в
 * HTTP-вызове и правило «не дёргать /api/activate без запроса пользователя».
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Gateway {

	/** Опция с кредами и кэшем подписки. Секреты внутри — в шифре. */
	const OPTION = 'vibecodewp_gateway';

	/** Опция с UUID установки (идентификатор для различения установок на одном домене). */
	const INSTALL_UUID_OPTION = 'vibecodewp_install_uuid';

	/** Пути эндпоинтов относительно proxy_url (README2.md §3). */
	const ACTIVATE_PATH          = '/api/activate';
	const AUTO_REGISTER_PATH     = '/api/auto-register';
	const REISSUE_SECRET_PATH    = '/api/reissue-secret';
	const CONFIG_PATH            = '/api/config';
	const CHECKOUT_PATH          = '/api/billing/checkout-session';
	/** Stripe Customer Portal: самообслуживание подписки (отмена, карта, тариф, счета). */
	const BILLING_PORTAL_PATH    = '/api/billing/portal';
	/** Явный перенос установки lite → pro. Идемпотентен на стороне шлюза. */
	const EDITION_UPGRADE_PATH   = '/api/edition-upgrade';
	/** Список активных слотов подписки (какие сайты привязаны). */
	const ACTIVATIONS_LIST_PATH  = '/api/activations/list';
	/** Отвязать сайт (освободить слот). */
	const ACTIVATIONS_DEACTIVATE_PATH = '/api/activations/deactivate';
	/** Получить ключ подписки (license key) по хэшу. */
	const SUBSCRIPTION_KEY_PATH  = '/api/subscription-key';

	/** Префикс зашифрованного значения: отличаем его от легаси-plaintext. */
	const ENC_PREFIX = 'g1:';

	/**
	 * Коды шлюза, которые блокируют работу и требуют действия пользователя.
	 * UI по ним показывает баннер с CTA, а не сырое сообщение об ошибке.
	 */
	const BLOCK_CODES = [
		'no_credentials',
		'unauthorized',
		'invalid_api_key',
		'auth_blocked',
		'site_url_mismatch',
		'subscription_suspended',
		'subscription_canceled',
		'subscription_past_due',
		'subscription_expired',
		'subscription_not_found',
		// Сайт зарегистрирован, но подписки нет (отвязали/удалили в кабинете) — шлюз
		// отвечает 403 no_subscription на чат; показываем баннер, а не сырую ошибку.
		'no_subscription',
		'mode_not_allowed',
		'credits_exhausted',
		'insufficient_credits',
		// п.73: daily_requests_exceeded НЕ блокирующий — в отличие от кредитов.
		// Кредиты — жёсткая валюта, их считает шлюз и обход их обедняет нас.
		// Дневной счёт — наоборот: промпты суммируются по всем чатам сайта, а его
		// обход лишь быстрее съедает кредиты, поэтому баннер блокировки здесь не нужен.
		// Ответ шлюза при этом остаётся ошибкой (LLM-то не вызывался) — см. map_error().
		// 'daily_requests_exceeded', // убран из блокирующих
		'site_limit_reached',
		'site_taken',
	];

	/**
	 * Статусы подписки, при которых доступ закрыт. Всё, что не здесь и не пусто —
	 * считается действующим (active/trialing). Пустой статус решаем по наличию плана
	 * и features (см. lacks_active_subscription()).
	 */
	const INACTIVE_STATUSES = [
		'canceled',
		'cancelled',
		'expired',
		'past_due',
		'blocked',
		'suspended',
		'disputed',
	];

	/**
	 * Блокирующие коды «доступ к шлюзу закрыт»: сайт отключён/не найден, токен
	 * неверен, подписки нет или она недействующая. Пока такой блок висит в кэше,
	 * lacks_active_subscription() держит платные гейты закрытыми — даже если кэш
	 * тарифа ещё хранит прежний Standard. Иначе отключённый в кабинете шлюза сайт
	 * продолжал бы работать как платный (BYOK/Dev/чаты открыты).
	 */
	const NO_ACCESS_BLOCKS = [
		'no_credentials',
		'unauthorized',
		'invalid_api_key',
		'auth_blocked',
		'no_subscription',
		'subscription_not_found',
		'subscription_canceled',
		'subscription_expired',
		'subscription_suspended',
		'subscription_past_due',
	];

	/**
	 * Коды отказа авторизации. Успешный GET /api/config означает, что authenticate()
	 * на шлюзе прошёл, — значит такие блоки устарели и их надо снять. Без этого
	 * баннер «Шлюз не принял токен / Перепривяжи подписку» залипает навсегда после
	 * того, как сайт снова включили в кабинете.
	 */
	const AUTH_BLOCKS = [
		'no_credentials',
		'unauthorized',
		'invalid_api_key',
		'auth_blocked',
	];

	/**
	 * Лимит активных чатов на Free. Шлюз отдаёт его в features.chatLimit; если
	 * срез от шлюза старше этой опции (ключа нет) или подписки вовсе нет —
	 * держим дефолт на стороне плагина, иначе Free остаётся без ограничения.
	 */
	const FREE_CHAT_LIMIT = 5;

	/**
	 * Лимит пользовательских запросов в сутки на Free. Как и с chatLimit, шлюз
	 * отдаёт его в features.dailyRequests (там же индивидуальная надбавка подписки),
	 * а без свежего среза держим дефолт на стороне плагина.
	 */
	const FREE_DAILY_LIMIT = 10;

	/** Человекочитаемые имена тарифов для плашки возле логотипа. */
	const PLAN_LABELS = [
		'free'       => 'Free',
		'standard'   => 'Standard',
		'business'   => 'Business',
		'enterprise' => 'Enterprise',
	];

	private static ?array $cache = null;

	/* ---------- ДОМЕН И КРЕДЫ ---------- */

	/**
	 * Домен без схемы/пути/порта. Повторяет normalize_site_url() шлюза: сверка
	 * привязки идёт по этому значению, любая разница = 403 site_url_mismatch.
	 */
	public static function domain_of( string $url ): string {
		$s = strtolower( trim( $url ) );
		$pos = strpos( $s, '://' );
		if ( false !== $pos ) {
			$s = substr( $s, $pos + 3 );
		}
		$pos = strpos( $s, '/' );
		if ( false !== $pos ) {
			$s = substr( $s, 0, $pos );
		}
		$s = explode( ':', $s )[0];
		return trim( $s );
	}

	/** Домен текущей установки — то, что уезжает в заголовке X-Site-URL. */
	public static function install_domain(): string {
		return self::domain_of( (string) home_url() );
	}

	/**
	 * UUID установки: стабильный идентификатор для различения установок на одном домене.
	 * Создаётся один раз при первом вызове, хранится в опции БД, не зависит от домена.
	 * Нужен шлюзу для перевыпуска секретов (дыра 2): без UUID все установки на localhost
	 * неразличимы, и перевыпуск нельзя сделать безопасным.
	 */
	public static function install_uuid(): string {
		$uuid = (string) get_option( self::INSTALL_UUID_OPTION, '' );
		if ( '' === $uuid ) {
			$uuid = wp_generate_uuid4();
			update_option( self::INSTALL_UUID_OPTION, $uuid, false );
		}
		return $uuid;
	}

	/** IP клиента для регистрации на gateway (помогает различать стенды с одинаковым доменом).
	 *
	 * X-Forwarded-For контролируется клиентом, поэтому значение валидируем как IP —
	 * мусор из заголовка не должен уехать на шлюз. За reverse-proxy (HTTPS-прод)
	 * REMOTE_ADDR — это прокси, поэтому XFF остаётся первичным источником; шлюз
	 * при этом пишет наблюдаемый IP и использует самоотчёт только как подсказку.
	 */
	public static function get_client_ip(): string {
		$ips = [];
		// Серверные суперглобалы контролируются клиентом и обратным прокси, поэтому
		// каждое значение снимает экранирование, проходит sanitize_text_field() и
		// проверку FILTER_VALIDATE_IP прямо в момент чтения: не-адрес в список не
		// попадает и на шлюз не уезжает.
		if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$forwarded = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) );
			foreach ( explode( ',', $forwarded ) as $ip ) {
				$ip = trim( $ip );
				if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
					$ips[] = $ip;
				}
			}
		}
		if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			$ip = trim( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) );
			if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				$ips[] = $ip;
			}
		}
		// Первый валидный — самый близкий к клиенту из X-Forwarded-For.
		return $ips ? (string) $ips[0] : '';
	}

	public static function site_id(): string {
		return (string) ( self::raw()['site_id'] ?? '' );
	}

	public static function secret_token(): string {
		return (string) ( self::raw()['secret_token'] ?? '' );
	}

	/** api_key подписки (расшифрованный). Наружу не отдаётся — только masked(). */
	public static function api_key(): string {
		return (string) ( self::raw()['api_key'] ?? '' );
	}

	/** Сайт привязан к подписке: есть и site_id, и токен. */
	public static function is_active(): bool {
		return '' !== self::site_id() && '' !== self::secret_token();
	}

	/* ---------- СОСТОЯНИЕ ПОДПИСКИ ---------- */

	/** Что отдаёт активный тариф (modes/agents/sites/stepsPerRun/…). */
	public static function features(): array {
		$f = self::raw()['features'] ?? [];
		return is_array( $f ) ? $f : [];
	}

	/** Режимы, разрешённые тарифом. Пусто = не ограничивать (легаси/нет данных). */
	public static function allowed_modes(): array {
		$modes = [];
		if ( ! is_array( $modes ) || ! $modes ) {
			return [];
		}
		return array_values( array_map( 'strval', $modes ) );
	}

	/** Флаг byok из тарифа. Пока T-11 не реализован, UI по нему только информируется. */
	public static function byok_feature(): bool {
		return ! empty( self::features()['byok'] );
	}

	/**
	 * Запрет BYOK по тарифу: шлюз ответил `byok: false`, а при отсутствии явного
	 * флага — план Free или подписки нет вовсе (пустой план).
	 *
	 * Отличие от byok_feature(): та отвечает «разрешено ли», эта — «запрещено явно».
	 * Именно запрет важнее устаревшего флага `vibecodewp_byok_allowed` в БД: флаг
	 * ставится синхронизацией с шлюзом и после прежнего платного теста переживает
	 * откат на Free, открывая платную функцию (п.72, server-APIkey plan).
	 *
	 * Self-hosting и локальная разработка без шлюза разруливаются флагом/ключом в
	 * config.php, которые в byok_allowed() проверяются РАНЬШЕ этого гейта, поэтому
	 * здесь при пустых данных тарифа возвращаем запрет: нет подписки = нет BYOK.
	 */
	public static function byok_locked_by_plan(): bool {
		// В этом плагине собственного платного замка нет: сборка Lite не содержит
		// реализацию прямого транспорта вовсе, поэтому и решение «заперто по
		// тарифу» относится только к редакции, где транспорт есть (guideline 5).
		return false;
	}

	/**
	 * Уровни детализации ленты, разрешённые тарифом.
	 *
	 * Dev раскрывает сырые аргументы инструментов, результаты вызовов и построчные
	 * диффы — это платная возможность (та же строка «Dev detail level» в модалке
	 * тарифов). На Free остаются User и Pro.
	 *
	 * Нет данных подписки (план неизвестен и features пусты — сайт не зарегистрирован)
	 * — не гейтим: иначе self-hosted и локальная разработка теряют режим, который
	 * им продавать не за что. То же правило, что и в byok_locked_by_plan().
	 *
	 * @return string[]
	 */
	public static function allowed_detail_levels(): array {
		$all = class_exists( 'VibeWP_I18n' ) ? VibeWP_I18n::LEVELS : [ 'user', 'pro', 'dev' ];
		// Lite: все уровни доступны — регион тарифного гейта ниже build.sh вырезает целиком,
		// поэтому Dev-детализация не залочена планом (потолок — кредиты/запросы шлюза, не тариф).
		$levels = $all;
		return $levels;
	}

	/**
	 * Разрешён ли тарифу конкретный уровень (user | pro | dev).
	 *
	 * Фильтр `vibewp_allowed_detail_levels` — точка расширения для тестов и
	 * mu-обвязки: снять или сузить список без правки тарифной логики.
	 */
	public static function is_detail_level_allowed( string $level ): bool {
		$allowed = apply_filters( 'vibewp_allowed_detail_levels', self::allowed_detail_levels() );
		return is_array( $allowed ) && in_array( $level, array_map( 'strval', $allowed ), true );
	}

	/**
	 * Список агентов, разрешённых тарифом. Пустой массив = не ограничивать (легаси/нет данных).
	 *
	 * Типы агентов — акцентированные промты, а не отдельные способности, поэтому
	 * платный тариф обязан открывать ВСЕ из них: матрица «standard» на шлюзе перечисляет
	 * auto/dev/design/wp/seo/content и про `debug` забывает, из-за чего на оплаченном
	 * тарифе кнопка Debug оставалась закрытой (ручной приём 8095, plan=standard).
	 * Ограничение по списку остаётся только для Free.
	 *
	 * @return string[]
	 */
	public static function allowed_agents(): array {
		$agents = self::features()['agents'] ?? [];
		$list   = ( is_array( $agents ) && $agents ) ? array_values( array_map( 'strval', $agents ) ) : [];
		// Lite: типы агентов — акцентированные промты (советы, а не исполнение),
		// тарифом не ограничиваем: пустой список = разрешены все (включая Debug).
		$out = [];
		return $out;
	}

	/**
	 * Проверить, разрешён ли агент тарифом.
	 * Если allowed_agents() пуст — разрешены все (легаси-режим).
	 */
	public static function is_agent_allowed( string $agent_type ): bool {
		$allowed = self::allowed_agents();
		if ( ! $allowed ) {
			return true; // нет ограничений
		}
		return in_array( $agent_type, $allowed, true );
	}

	/**
	 * Free-план: только Auto-агент, нет плана/контекста, только fast-модель, 5 чатов.
	 */
	public static function is_free_plan(): bool {
		$plan = (string) ( self::raw()['plan'] ?? '' );
		return '' === $plan || 'free' === $plan;
	}

	/**
	 * Разрешён ли режим (fast/auto/deep) тарифом.
	 */
	public static function is_mode_allowed( string $mode ): bool {
		$modes = self::allowed_modes();
		if ( ! $modes ) {
			return true; // нет ограничений
		}
		return in_array( $mode, $modes, true );
	}

	/**
	 * Лимит активных чатов для тарифа. 0 = без лимита.
	 *
	 * Lite (письмо wp.org, guideline 5): количество локальных чатов — встроенная
	 * функция, её нельзя запирать тарифом; сборка Lite вырезает регион ниже,
	 * и остаётся 0. Тормоз расхода остаётся только у сервиса: кредиты и
	 * дневные запросы. Для Pro дефолт на Free — FREE_CHAT_LIMIT: ключ chatLimit
	 * приходит не из каждой версии шлюза, а без подписки features() пустой вовсе.
	 */
	public static function chat_limit(): int {
		$limit = 0;
		return $limit;
	}

	/**
	 * Лимит пользовательских промптов в сутки (0 = безлимит). Считаются промпты,
	 * а не шаги агента: служебные вызовы планировщика/заголовка сюда не входят.
	 * Сама счётка ведётся шлюзом (BYOK-транспорт её не видит вовсе).
	 */
	public static function daily_limit(): int {
		if ( self::lacks_active_subscription() ) {
			return self::FREE_DAILY_LIMIT;
		}
		$features = self::features();
		if ( isset( $features['dailyRequests'] ) && is_numeric( $features['dailyRequests'] ) ) {
			return max( 0, (int) $features['dailyRequests'] );
		}
		return self::is_free_plan() ? self::FREE_DAILY_LIMIT : 0;
	}

	/** Слаг тарифа: пустой (нет подписки) трактуем как free. */
	public static function plan(): string {
		$plan = strtolower( trim( (string) ( self::raw()['plan'] ?? '' ) ) );
		return '' === $plan ? 'free' : $plan;
	}

	/**
	 * Сайт зарегистрирован на шлюзе, но действующей подписки нет: статус блокирующий
	 * (canceled/past_due/...) или блок subscription вовсе не пришёл (подписку сняли /
	 * сайт отвязали в кабинете). Все тарифные гейты в этом состоянии закрываются до
	 * Free, а плашка показывает «Canceled». Для незарегистрированной установки
	 * (self-host/локаль) — false: подписки там и так нет, но и гейтить нечего.
	 */
	public static function lacks_active_subscription(): bool {
		if ( ! self::is_active() ) {
			return false;
		}
		// Шлюз явно отказал сайту (отключён в кабинете, не найден, токен неверен,
		// подписки нет/она недействующая) — доступ закрыт, даже если кэш тарифа ещё
		// хранит прежний Standard. Иначе отключённый сайт работал бы как платный.
		$block = (string) ( self::raw()['block']['code'] ?? '' );
		if ( in_array( $block, self::NO_ACCESS_BLOCKS, true ) ) {
			return true;
		}
		$status = strtolower( trim( (string) ( self::raw()['sub_status'] ?? '' ) ) );
		if ( in_array( $status, self::INACTIVE_STATUSES, true ) ) {
			return true;
		}
		// Оплаченный срок истёк (по сроку шлюза, а не по собственному счёту плагина):
		// шлюз отказывает в чате по этому же полю, поэтому и карточка тарифа не
		// должна обещать «Business, 2000 кредитов» тому, кого шлюз уже не пустит.
		if ( self::term_expired() ) {
			return true;
		}
		// Зарегистрирован, но ни плана, ни features — подписку сняли (блок не пришёл).
		return '' === (string) ( self::raw()['plan'] ?? '' ) && ! self::features();
	}

	/**
	 * Статус подписки для UI — с учётом истёкшего срока.
	 *
	 * Шлюз в /api/config гейт не зовёт, поэтому у подписки с истёкшим оплаченным
	 * сроком он честно отвечает status='active'. Плагин обязан показать правду:
	 * иначе бейдж у лого и карточка тарифа обещают действующий платный тариф
	 * тому, кого шлюз в чате уже не пустит.
	 *
	 * @return string
	 */
	public static function effective_sub_status(): string {
		$status = strtolower( trim( (string) ( self::raw()['sub_status'] ?? '' ) ) );
		if ( self::term_expired() ) {
			return 'expired';
		}
		return $status;
	}

	/**
	 * Истёк ли оплаченный срок подписки.
	 *
	 * Срок присылает шлюз (expires_at в блоке subscription) — это тот же самый
	 * срок, по которому шлюз отказывает в чате с кодом subscription_expired.
	 * Проверка касается только платного тарифа: у Free период продлевается по
	 * времени, и его срок ничего не значит. Если шлюз уже назвал другую причину
	 * (canceled/past_due/suspended), «истекло» её не подменяет — причина важнее.
	 *
	 * @return bool
	 */
	public static function term_expired(): bool {
		$opt = self::raw();
		if ( self::is_free_plan() ) {
			return false;
		}
		$status = strtolower( trim( (string) ( $opt['sub_status'] ?? '' ) ) );
		if ( in_array( $status, self::INACTIVE_STATUSES, true ) ) {
			return false;
		}
		$expires = $opt['expires_at'] ?? null;
		if ( null === $expires || '' === $expires ) {
			return false; // срока нет — значит и истекать нечему
		}
		return (float) $expires <= time();
	}

	/**
	 * Pro-инструменты (wp_exec, полная песочница) заблокированы из-за недействующей
	 * подписки. Lite-редакция не зависит от подписки (возвращает false).
	 */
	public static function pro_tools_locked(): bool {
		if ( ! class_exists( 'VibeWP_Edition' ) || ! VibeWP_Edition::is_pro() ) {
			return false; // Lite — бесплатная редакция, подписка не нужна.
		}
		return self::lacks_active_subscription();
	}

	/** Имя тарифа для плашки: Free/Standard/Business/Enterprise; без подписки — по статусу. */
	public static function plan_label(): string {
		if ( self::lacks_active_subscription() ) {
			// Срок истёк — это не «отменена»: разные причины требуют разных слов.
			if ( self::term_expired() ) {
				return 'Expired';
			}
			$sub_status = strtolower( trim( (string) ( self::raw()['sub_status'] ?? '' ) ) );
			// Показываем разные метки для разных причин неактивности:
			// пользователь должен понять причину без открытия настроек.
			return match( $sub_status ) {
				'expired'               => 'Expired',
				'past_due', 'blocked'   => 'Past Due',
				'suspended', 'disputed' => 'Suspended',
				default                 => 'Canceled',
			};
		}
		$plan = self::plan();
		return self::PLAN_LABELS[ $plan ] ?? ucfirst( $plan );
	}

	/** Слаг для CSS-класса плашки (vibewp-badge-plan--*): по статусу, если подписки нет. */
	public static function plan_slug(): string {
		if ( self::lacks_active_subscription() ) {
			if ( self::term_expired() ) {
				return 'expired';
			}
			$sub_status = strtolower( trim( (string) ( self::raw()['sub_status'] ?? '' ) ) );
			return match( $sub_status ) {
				'expired'               => 'expired',
				'past_due', 'blocked'   => 'past_due',
				'suspended', 'disputed' => 'suspended',
				default                 => 'canceled',
			};
		}
		$plan = self::plan();
		return '' === $plan ? 'free' : $plan;
	}

	/**
	 * Слаг редакции плагина (lite|pro) — для метрик/заголовков шкафа шлюза.
	 * Нормализация та же, что у VibeWP_Edition::slug(): неизвестное значение = pro.
	 */
	public static function edition_slug(): string {
		if ( class_exists( 'VibeWP_Edition' ) ) {
			return VibeWP_Edition::slug();
		}
		$ed = defined( 'VIBECODEWP_EDITION' ) ? strtolower( (string) VIBECODEWP_EDITION ) : 'pro';
		return 'lite' === $ed ? 'lite' : 'pro';
	}

	/**
	 * Заголовки сборки — в КАЖДЫЙ запрос к шлюзу.
	 *
	 * Редакция нужна шлюзу для аналитики (сколько Lite дошло до Pro) и как основа
	 * для будущей entitlement-логики: права читаются из подписки по site_id, но
	 * раздельный учёт редакций позволяет различать «платит ли Lite-пользователь».
	 * На BYOK-транспорте (прямой запрос к провайдеру) этих заголовков нет намеренно:
	 * редакция — внутреннее дело сайта и шлюза, третьим сторонам её показывать нечего.
	 *
	 * @return array<string,string>
	 */
	public static function identity_headers(): array {
		return [
			'X-VibeWP-Version'     => (string) VIBECODEWP_VERSION,
			'X-VibeWP-Edition'     => self::edition_slug(),
			'X-VibeWP-Install-ID'  => self::install_uuid(),
		];
	}

	/**
	 * Публичный срез состояния для UI/AJAX. Секретов здесь нет намеренно.
	 */
	public static function status(): array {
		$opt = self::raw();
		$left = array_key_exists( 'credits_remaining', $opt ) ? (int) $opt['credits_remaining'] : null;
		// Очищаем блок «кредиты закончились», если баланс восстановился (например, после сброса периода).
		$block = is_array( $opt['block'] ?? null ) ? $opt['block'] : null;
		if ( $block && 'credits_exhausted' === ( $block['code'] ?? '' ) && null !== $left && $left > 0 ) {
			$block = null;
			self::save( [ 'block' => null ] );
		}
		// Почему привязки нет: код причины, переведённое сообщение и время последней
		// неудачной попытки. idle-карточка и плашка отвечают клиенту на вопрос
		// «почему отвязалось», а не молчат.
		$bind_err = self::is_active() ? [] : self::register_error();
		if ( ! $bind_err && ! self::is_active() && '' === VibeWP_Config::proxy_url() ) {
			// Адреса шлюза нет вовсе: привязываться некуда. Это надо сказать сразу,
			// а не прятать за кнопкой «повтори», которая каждый раз кончится no_proxy.
			// Ленивая проверка и активация в этом состоянии попыток не делают вовсе.
			$bind_err = [ 'code' => 'no_proxy', 'message' => VibeWP_I18n::t( 'svc.gw.noGatewayUrl' ), 'at' => null ];
		}
		return [
			'active'            => self::is_active(),
			'siteId'            => (string) ( $opt['site_id'] ?? '' ),
			'siteUrl'           => (string) ( $opt['site_url'] ?? '' ),
			'installUrl'        => self::install_domain(),
			'installUuid'       => self::install_uuid(),
			'label'             => (string) ( $opt['label'] ?? '' ),
			'plan'              => (string) ( $opt['plan'] ?? '' ),
			'planLabel'         => self::plan_label(),
			'planSlug'          => self::plan_slug(),
			// false = подписка отменена/снята: UI рисует «Canceled» и прячет баланс.
			'subscriptionActive' => ! self::lacks_active_subscription(),
			'chatLimit'         => self::chat_limit(),
			'dailyLimit'        => self::daily_limit(),
			'subStatus'         => self::effective_sub_status(),
			'creditsTotal'      => array_key_exists( 'credits_total', $opt ) ? (int) $opt['credits_total'] : null,
			'creditsRemaining'  => $left,
			'renewsAt'         => $opt['renews_at'] ?? null,
			'expiresAt'        => $opt['expires_at'] ?? null,
			'warning'          => (string) ( $opt['warning'] ?? '' ),
			// Серверные сообщения из блока `gateway` ответа шлюза (§3.2).
			'alert'            => (string) ( $opt['alert'] ?? '' ),
			'updatePlugin'     => ! empty( $opt['update_plugin'] ),
			'updateUrl'        => (string) ( $opt['update_url'] ?? '' ),
			'latestVersion'    => (string) ( $opt['latest_version'] ?? '' ),
			'block'            => $block,
			'features'         => self::features(),
			'modes'            => self::allowed_modes(),
			'agents'           => self::allowed_agents(),
			'limitsMode'       => (string) ( $opt['limits_mode'] ?? ( self::is_active() ? 'credits' : 'usd' ) ),
			// apiKeyMask: если шлюз вернул apiKeyPrefix (актуальный префикс подписки),
			// используем его. Иначе — фоллбек на маску от локального api_key (легаси).
			'apiKeyMask'       => ! empty( $opt['api_key_prefix'] )
				? (string) $opt['api_key_prefix']
				: VibeWP_Config::masked( self::api_key() ),
			'tokenSet'         => '' !== self::secret_token(),
			'reactivated'      => ! empty( $opt['reactivated'] ),
			'activatedAt'      => $opt['activated_at'] ?? null,
			'updatedAt'        => $opt['updated_at'] ?? null,
			'encrypting'       => self::can_encrypt(),
			'dailyRequests'    => (int) ( $opt['daily_requests'] ?? 0 ),
			'bindNote'         => (string) ( $bind_err['code'] ?? '' ),
			'bindNoteMessage'  => (string) ( $bind_err['message'] ?? '' ),
			'bindNoteAt'       => $bind_err['at'] ?? null,
		];
	}

	/* ---------- АКТИВАЦИЯ ---------- */

	/** Local policy applies to every gateway request, including explicit retries. */
	public static function request_error(): ?WP_Error {
		if ( ! get_option( 'vibecodewp_tos_accepted' ) ) {
			return new WP_Error( 'consent_required', VibeWP_I18n::t( 'svc.consentRequired' ) );
		}
		if ( '' === VibeWP_Config::proxy_url() ) {
			return new WP_Error( 'no_proxy', VibeWP_I18n::t( 'svc.noProxy' ) );
		}
		return null;
	}

	/**
	 * Привязать установку к подписке. Возвращает status() или WP_Error.
	 *
	 * Существующие креды при ошибке НЕ трогаются: неудачная попытка (например
	 * 409 site_limit_reached) не должна оставлять сайт без работающего токена.
	 */
	public static function activate( string $api_key, string $site_url, string $label = '', string $site_id = '' ) {
		if ( null !== ( $error = self::request_error() ) ) {
			return $error;
		}
		$api_key = trim( $api_key );
		$base    = rtrim( VibeWP_Config::proxy_url(), '/' );
		if ( '' === $base ) {
			return new WP_Error( 'no_proxy', VibeWP_I18n::t( 'svc.noProxy' ) );
		}
		if ( ! self::api_key_sane( $api_key ) ) {
			return new WP_Error( 'bad_api_key', VibeWP_I18n::t( 'svc.gw.badApiKey' ) );
		}
		$domain = self::domain_of( $site_url );
		if ( '' === $domain || strlen( $domain ) > 253 ) {
			return new WP_Error( 'bad_site_url', VibeWP_I18n::t( 'svc.gw.badSiteUrl' ) );
		}

		$body = [ 'site_url' => $domain ];
		// install_uuid нужен шлюзу для claim'а своей же строки: та же установка
		// (домен + UUID) переезжает на новую подписку без дубликатов и 409.
		$body['install_uuid'] = self::install_uuid();
		$label = trim( sanitize_text_field( $label ) );
		if ( '' !== $label ) {
			$body['label'] = mb_substr( $label, 0, 100 );
		}
		$site_id = trim( sanitize_text_field( $site_id ) );
		if ( '' !== $site_id ) {
			$body['site_id'] = $site_id;
		}

		$timeout = min( 30, max( 15, VibeWP_Config::http_timeout() ) );
		$res     = VibeWP_Llm_HttpClient::post(
			$base . self::ACTIVATE_PATH,
			$body,
			array_merge(
				[
					'Authorization' => VibeWP_Llm_HttpClient::bearer( $api_key ),
					'Content-Type'  => 'application/json',
				],
				self::identity_headers()
			),
			$timeout,
			1
		);

		$code = (int) $res['code'];
		$json = is_array( $res['json'] ) ? $res['json'] : [];
		if ( 0 === $code ) {
			return new WP_Error( 'http', VibeWP_I18n::t( 'svc.httpError', [ $res['network_error'] ] ) );
		}
		if ( $code >= 400 || empty( $json['ok'] ) ) {
			return self::error_from(
				$code,
				(string) ( $json['error']['code'] ?? '' ),
				(string) ( $json['error']['message'] ?? $res['text'] )
			);
		}

		self::save(
			[
				'api_key'           => self::encrypt( $api_key ),
				'site_id'           => (string) ( $json['site_id'] ?? '' ),
				'secret_token'      => self::encrypt( (string) ( $json['secret_token'] ?? '' ) ),
				'site_url'          => $domain,
				'label'             => $body['label'] ?? '',
				'reactivated'       => ! empty( $json['reactivated'] ),
				'plan'              => (string) ( $json['plan'] ?? '' ),
				'sub_status'        => (string) ( $json['status'] ?? '' ),
				'credits_total'     => (int) ( $json['credits_total'] ?? 0 ),
				'credits_remaining' => (int) ( $json['credits_remaining'] ?? 0 ),
				'renews_at'         => (float) ( $json['renews_at'] ?? 0 ),
				'expires_at'        => $json['expires_at'] ?? null,
				'features'          => (array) ( $json['features'] ?? [] ),
				'limits_mode'       => 'credits',
				'warning'           => null,
				'block'             => null,
				'activated_at'      => time(),
			]
		);


		return self::status();
	}

	/**
	 * Автоматическая Free-подписка: POST /api/auto-register без api_key.
	 *
	 * Шлюз создаёт Free-подписку (plan=free, credits=20) и возвращает api_key,
	 * site_id, secret_token. Если site_url уже зарегистрирован — шлюз вернёт
	 * existing=true без секретов (используем существующую привязку).
	 *
	 * Метод чистый: состояние попыток (причина провала, пауза) ведёт
	 * attempt_register() — он же обёртка для плашки, ленивой проверки и кнопки.
	 *
	 * @param int $timeout 0 = обычная настройка http_timeout; для ленивой попытки
	 *                     на экране админки передаём короткий, чтобы не вешать страницу.
	 * @return array|WP_Error status() или ошибка.
	 */
	public static function auto_register( int $timeout = 0 ): array|WP_Error {
		if ( null !== ( $error = self::request_error() ) ) {
			return $error;
		}
		$base = rtrim( VibeWP_Config::proxy_url(), '/' );
		if ( '' === $base ) {
			return new WP_Error( 'no_proxy', VibeWP_I18n::t( 'svc.noProxy' ) );
		}

		$domain = self::install_domain();
		if ( '' === $domain || strlen( $domain ) > 253 ) {
			return new WP_Error( 'bad_site_url', VibeWP_I18n::t( 'svc.gw.badSiteUrl' ) );
		}

		$body     = [
			'site_url'     => $domain,
			'install_uuid' => self::install_uuid(),
			'install_ip'   => self::get_client_ip(),
		];
		$timeout  = $timeout > 0
			? min( 30, max( 5, $timeout ) )
			: min( 30, max( 15, VibeWP_Config::http_timeout() ) );
		$res      = VibeWP_Llm_HttpClient::post(
			$base . self::AUTO_REGISTER_PATH,
			$body,
			array_merge(
				[ 'Content-Type' => 'application/json' ],
				self::identity_headers()
			),
			$timeout,
			1 // attempts: одна попытка, не дёргать без нужды.
		);

		$code = (int) $res['code'];
		$json = is_array( $res['json'] ) ? $res['json'] : [];
		if ( 0 === $code ) {
			return new WP_Error( 'http', VibeWP_I18n::t( 'svc.httpError', [ $res['network_error'] ] ) );
		}
		if ( $code >= 400 || empty( $json['ok'] ) ) {
			return self::error_from(
				$code,
				(string) ( $json['error']['code'] ?? '' ),
				(string) ( $json['error']['message'] ?? $res['text'] )
			);
		}

		// Существующая привязка: шлюз не отдаёт секреты повторно.
		if ( ! empty( $json['existing'] ) ) {
			// Перевыпускаем секреты по install_uuid (дыра 2).
			$reissue = self::reissue_secret( $timeout );
			if ( is_wp_error( $reissue ) ) {
				// Перевыпуск не удался: возвращаем existing_no_secrets. Сначала
				// проверяем, наш ли сайт нашёл шлюз: «existing» по чужой платной
				// подписке на этом домене (дедуп AH-5) не должен подменять данные
				// нашей привязки чужим тарифом при несуществующем для нас site_id.
				$found_site_id = (string) ( $json['site_id'] ?? '' );
				$own_site_id   = (string) ( self::raw()['site_id'] ?? '' );
				if ( '' !== $found_site_id && $found_site_id === $own_site_id ) {
					self::save(
						[
							'plan'              => (string) ( $json['plan'] ?? 'free' ),
							'sub_status'        => (string) ( $json['status'] ?? 'active' ),
							'credits_total'     => (int) ( $json['credits_total'] ?? 0 ),
							'credits_remaining' => (int) ( $json['credits_remaining'] ?? 0 ),
							'limits_mode'       => 'credits',
							'warning'           => null,
							'block'             => null,
						]
					);
				} else {
					// Сайт шлюза не наш (или пуст): чужой план/кредиты сбрасываем,
					// чтобы UI не показывал чужой тариф. Привязка и блок остаются как есть.
					self::save(
						[
							'plan'              => '',
							'sub_status'        => '',
							'credits_total'     => null,
							'credits_remaining' => null,
						]
					);
				}
				$st                    = self::status();
				$st['bindNote']        = 'existing_no_secrets';
				$st['bindNoteMessage'] = VibeWP_I18n::t( 'svc.gw.existingNoSecrets' );
				return $st;
			}
			// Перевыпуск удался: возвращаем результат reissue_secret().
			return $reissue;
		}

		// Новая подписка: сохраняем все креды (api_key, site_id, secret_token).
		$api_key      = (string) ( $json['api_key'] ?? '' );
		$site_id      = (string) ( $json['site_id'] ?? '' );
		$secret_token = (string) ( $json['secret_token'] ?? '' );

		if ( '' === $api_key || '' === $site_id || '' === $secret_token ) {
			return new WP_Error( 'bad_response', VibeWP_I18n::t( 'svc.gw.badResponse' ) );
		}

		self::save(
			[
				'api_key'           => self::encrypt( $api_key ),
				'site_id'           => $site_id,
				'secret_token'      => self::encrypt( $secret_token ),
				'site_url'          => $domain,
				'label'             => '',
				'reactivated'       => false,
				'plan'              => (string) ( $json['plan'] ?? 'free' ),
				'sub_status'        => (string) ( $json['status'] ?? 'active' ),
				'credits_total'     => (int) ( $json['credits_total'] ?? 20 ),
				'credits_remaining' => (int) ( $json['credits_remaining'] ?? 20 ),
				'renews_at'         => (float) ( $json['renews_at'] ?? 0 ),
				'expires_at'        => $json['expires_at'] ?? null,
				'features'          => (array) ( $json['features'] ?? [] ),
				'limits_mode'       => 'credits',
				'warning'           => null,
				'block'             => null,
				'activated_at'      => time(),
			]
		);


		return self::status();
	}

	/**
	 * Перевыпуск secret_token и api_key по install_uuid (дыра 2).
	 *
	 * Вызывается, когда домен уже зарегистрирован на шлюзе, а локальные креды потеряны
	 * (переустановка плагина, перенос базы, смена солей). Шлюз проверяет совпадение
	 * install_uuid и перевыпускает секреты.
	 *
	 * @return array|WP_Error Результат аналогичен auto_register() для новой подписки.
	 */
	public static function reissue_secret( int $timeout = 0 ): array|WP_Error {
		if ( null !== ( $error = self::request_error() ) ) {
			return $error;
		}
		$base = rtrim( VibeWP_Config::proxy_url(), '/' );
		if ( '' === $base ) {
			return new WP_Error( 'no_proxy', VibeWP_I18n::t( 'svc.noProxy' ) );
		}

		$domain = self::install_domain();
		if ( '' === $domain || strlen( $domain ) > 253 ) {
			return new WP_Error( 'bad_site_url', VibeWP_I18n::t( 'svc.gw.badSiteUrl' ) );
		}

		$body     = [
			'site_url'     => $domain,
			'install_uuid' => self::install_uuid(),
		];
		$timeout  = $timeout > 0
			? min( 30, max( 5, $timeout ) )
			: min( 30, max( 15, VibeWP_Config::http_timeout() ) );
		$res      = VibeWP_Llm_HttpClient::post(
			$base . self::REISSUE_SECRET_PATH,
			$body,
			array_merge(
				[ 'Content-Type' => 'application/json' ],
				self::identity_headers()
			),
			$timeout,
			1 // attempts: одна попытка.
		);

		$code = (int) $res['code'];
		$json = is_array( $res['json'] ) ? $res['json'] : [];
		if ( 0 === $code ) {
			return new WP_Error( 'http', VibeWP_I18n::t( 'svc.httpError', [ $res['network_error'] ] ) );
		}
		if ( $code >= 400 || empty( $json['ok'] ) ) {
			return self::error_from(
				$code,
				(string) ( $json['error']['code'] ?? '' ),
				(string) ( $json['error']['message'] ?? $res['text'] )
			);
		}

		// Перевыпущенные креды: сохраняем как новую привязку.
		$api_key      = (string) ( $json['api_key'] ?? '' );
		$site_id      = (string) ( $json['site_id'] ?? '' );
		$secret_token = (string) ( $json['secret_token'] ?? '' );

		if ( '' === $api_key || '' === $site_id || '' === $secret_token ) {
			return new WP_Error( 'bad_response', VibeWP_I18n::t( 'svc.gw.badResponse' ) );
		}

		self::save(
			[
				'api_key'           => self::encrypt( $api_key ),
				'site_id'           => $site_id,
				'secret_token'      => self::encrypt( $secret_token ),
				'site_url'          => $domain,
				'label'             => '',
				'reactivated'       => false,
				'plan'              => (string) ( $json['plan'] ?? 'free' ),
				'sub_status'        => (string) ( $json['status'] ?? 'active' ),
				'credits_total'     => (int) ( $json['credits_total'] ?? 20 ),
				'credits_remaining' => (int) ( $json['credits_remaining'] ?? 20 ),
				'renews_at'         => (float) ( $json['renews_at'] ?? 0 ),
				'expires_at'        => $json['expires_at'] ?? null,
				'features'          => (array) ( $json['features'] ?? [] ),
				'limits_mode'       => 'credits',
				'warning'           => null,
				'block'             => null,
				'activated_at'      => time(),
			]
		);


		return self::status();
	}

	/* ---------- АВТОПРИВЯЗКА: ПОПЫТКИ, ПАУЗА, ПРИЧИНА ---------- */

	/** Причина последнего провала привязки — её видит клиент в плашке и на карточке. */
	const REGISTER_ERROR_KEY = 'vibecodewp_auto_register_error';

	/** Пауза после неудачи: ленивая проверка не должна долбить шлюз каждым экраном. */
	const REGISTER_BACKOFF_KEY = 'vibecodewp_auto_register_backoff';
	const REGISTER_BACKOFF     = 300;

	/** Причина живёт полсуток — чтобы не потерялась между рабочими днями. */
	const REGISTER_ERROR_TTL = 12 * HOUR_IN_SECONDS;

	/** «Не показывать неделю»: клиент мог решить, что подписка ему пока не нужна. */
	const REGISTER_SNOOZE_KEY = 'vibecodewp_auto_register_snooze';
	const REGISTER_SNOOZE_TTL = 7 * DAY_IN_SECONDS;

	/** Последний провал привязки: {code, message, at} или пустой массив. */
	public static function register_error(): array {
		$err = get_transient( self::REGISTER_ERROR_KEY );
		return is_array( $err ) ? $err : [];
	}

	/**
	 * Запомнить причину. Пустое сообщение подписываем по ключу svc.gw.<code>,
	 * чтобы плашка не показывала голый machine-код.
	 */
	public static function mark_register_error( string $code, string $message = '' ): void {
		if ( '' === $message ) {
			$key     = 'svc.gw.' . $code;
			$message = VibeWP_I18n::has( $key )
				? VibeWP_I18n::t( $key )
				: VibeWP_I18n::t( 'ui.registerNoticeFail' );
		}
		set_transient(
			self::REGISTER_ERROR_KEY,
			[ 'code' => $code, 'message' => $message, 'at' => time() ],
			self::REGISTER_ERROR_TTL
		);
		// Новая причина — плашка снова актуальна, прежнеё «не показывать» сбрасываем.
		delete_transient( self::REGISTER_SNOOZE_KEY );
	}

	/** Привязано — про причину и паузу забываем сразу. */
	public static function clear_register_error(): void {
		delete_transient( self::REGISTER_ERROR_KEY );
		delete_transient( self::REGISTER_BACKOFF_KEY );
	}

	public static function notice_snoozed(): bool {
		return (bool) get_transient( self::REGISTER_SNOOZE_KEY );
	}

	public static function snooze_register_notice(): void {
		set_transient( self::REGISTER_SNOOZE_KEY, 1, self::REGISTER_SNOOZE_TTL );
	}

	/**
	 * Пора ли пробовать привязаться самим: не привязан + шлюз хоть куда-то настроен
	 * + пауза после предыдущего провала истекла. Без адреса шлюза попытка бессмысленна
	 * (auto_register вернёт no_proxy), поэтому и backoff тут не заводим.
	 */
	public static function should_attempt_register(): bool {
		// wp.org guideline 7: никаких обращений к шлюзу до явного согласия пользователя.
		// Авто/ленивая привязка возможна только после принятия ToS; явные пользовательские
		// пути (кнопка онбординга, «Проверить и привязать заново») идут через attempt_register().
		if ( ! get_option( 'vibecodewp_tos_accepted' ) ) {
			return false;
		}
		if ( self::is_active() ) {
			return false;
		}
		if ( '' === VibeWP_Config::proxy_url() ) {
			return false;
		}
		return false === get_transient( self::REGISTER_BACKOFF_KEY );
	}

	/**
	 * Одна попытка привязки с учётом паузы. Точка входа для всех трёх путей
	 * восстановления: активация плагина, ленивая проверка на экране админки и
	 * кнопка «Проверить и привязать заново».
	 *
	 * @return array|WP_Error status() шлюза или ошибку.
	 */
	public static function attempt_register( int $timeout = 0 ): array|WP_Error {
		// A local policy refusal is not a failed network attempt or a backoff.
		if ( null !== ( $error = self::request_error() ) ) {
			return $error;
		}
		$res = self::auto_register( $timeout );
		if ( is_wp_error( $res ) ) {
			self::mark_register_error( (string) $res->get_error_code(), (string) $res->get_error_message() );
			set_transient( self::REGISTER_BACKOFF_KEY, time(), self::REGISTER_BACKOFF );
			return $res;
		}
		if ( empty( $res['active'] ) ) {
			// Шлюз ответил ok, но привязки нет: домен уже зарегистрирован, а креды
			// повторно не выдаются. Честно пишем об этом, а не делаем вид, что «готово».
			$code     = '' !== (string) ( $res['bindNote'] ?? '' ) ? (string) $res['bindNote'] : 'not_bound';
			$message  = (string) ( $res['bindNoteMessage'] ?? '' );
			self::mark_register_error( $code, $message );
			set_transient( self::REGISTER_BACKOFF_KEY, time(), self::REGISTER_BACKOFF );
			return $res;
		}
		self::clear_register_error();
		delete_transient( self::REGISTER_SNOOZE_KEY );
		return $res;
	}

	/**
	 * Явно сообщить шлюзу о переезде установки lite → pro (POST /api/edition-upgrade).
	 *
	 * Переносить креды не нужно: лицензия одна на обе редакции, шлюз ключует подписку
	 * по site_id. Переносится состояние установки — редакция в шкафу сайтов и счётчики
	 * Free-тарифа, которые Lite мог израсходовать. Шлюз делает это идемпотентно:
	 * повторный вызов тем же сайтом кредиты второй раз не начисляет.
	 *
	 * /api/activate в переходе не участвует намеренно — он перевыпускает secret_token
	 * и инвалидировал бы рабочие креды посреди сессии.
	 *
	 * @return array{switched:bool,reset:array,plan:string}|WP_Error
	 */
	public static function edition_upgrade(): array|WP_Error {
		if ( null !== ( $error = self::request_error() ) ) {
			return $error;
		}
		$base = rtrim( VibeWP_Config::proxy_url(), '/' );
		if ( '' === $base ) {
			return new WP_Error( 'no_proxy', VibeWP_I18n::t( 'svc.noProxy' ) );
		}
		// Без привязки переносить нечего: Lite мог умереть на экране приветствия.
		if ( ! self::is_active() ) {
			return new WP_Error( 'no_credentials', VibeWP_I18n::t( 'svc.gw.no_credentials' ) );
		}

		$timeout = min( 30, max( 15, VibeWP_Config::http_timeout() ) );
		$res     = VibeWP_Llm_HttpClient::post(
			$base . self::EDITION_UPGRADE_PATH,
			[
				'from' => 'lite',
				'to'   => 'pro',
			],
			array_merge(
				[
					'Authorization' => VibeWP_Llm_HttpClient::bearer( self::secret_token() ),
					'X-Site-ID'     => self::site_id(),
					'X-Site-URL'    => self::install_domain(),
					'Content-Type'  => 'application/json',
				],
				self::identity_headers()
			),
			$timeout,
			// Одна попытка: повтор здесь означал бы «перенести ещё раз», а не сетевой ретрай.
			1
		);

		$code = (int) $res['code'];
		$json = is_array( $res['json'] ) ? $res['json'] : [];
		if ( 0 === $code ) {
			return new WP_Error( 'http', VibeWP_I18n::t( 'svc.httpError', [ $res['network_error'] ] ) );
		}
		if ( $code >= 400 || empty( $json['ok'] ) ) {
			return self::error_from(
				$code,
				(string) ( $json['error']['code'] ?? '' ),
				(string) ( $json['error']['message'] ?? $res['text'] )
			);
		}

		$reset = (array) ( $json['reset'] ?? [] );
		$patch = self::subscription_patch( (array) ( $json['subscription'] ?? [] ) );
		// Заведение в опции нужно диагностикам и UI: по нему видно, что переход
		// действительно состоялся, а не растворился в сетевом сбое.
		$patch['edition_switch'] = [
			'at'       => time(),
			'from'     => 'lite',
			'to'       => 'pro',
			'switched' => ! empty( $json['switched'] ),
			'reset'    => $reset,
		];
		self::save( $patch );

		return [
			'switched' => ! empty( $json['switched'] ),
			'reset'    => $reset,
			'plan'     => (string) ( $json['subscription']['plan'] ?? $json['plan'] ?? '' ),
		];
	}

	/* ---------- ОПЛАТА ---------- */

	/**
	 * Запросить у шлюза платёжную сессию на смену тарифа (Stripe Managed Payments).
	 *
	 * Плагин не знает ни ключей платёжного сервиса, ни price_id: он называет только
	 * тариф и период, а шлюз заводит Checkout Session и возвращает ссылку на
	 * hosted-страницу оплаты. Ключи Stripe наружу не уезжают, поэтому ответ можно
	 * смело отдать браузеру.
	 *
	 * @return array{url:string,sessionId:string,plan:string,interval:string}|WP_Error
	 */
	public static function checkout_session( string $plan, string $interval = 'monthly' ) {
		if ( null !== ( $error = self::request_error() ) ) {
			return $error;
		}
		$base = rtrim( VibeWP_Config::proxy_url(), '/' );
		if ( '' === $base ) {
			return new WP_Error( 'no_proxy', VibeWP_I18n::t( 'svc.noProxy' ) );
		}
		// Платить может только привязанный сайт: без кредов и запрос уходить не должен.
		if ( ! self::is_active() ) {
			return new WP_Error( 'no_credentials', VibeWP_I18n::t( 'svc.gw.no_credentials' ) );
		}
		$plan     = strtolower( sanitize_key( $plan ) );
		$interval = 'yearly' === strtolower( trim( $interval ) ) ? 'yearly' : 'monthly';
		if ( '' === $plan || 'free' === $plan ) {
			return new WP_Error( 'invalid_request', VibeWP_I18n::t( 'svc.gw.invalid_request' ) );
		}

		$timeout = min( 30, max( 15, VibeWP_Config::http_timeout() ) );
		$res     = VibeWP_Llm_HttpClient::post(
			$base . self::CHECKOUT_PATH,
			[
				'plan'     => $plan,
				'interval' => $interval,
			],
			array_merge(
				[
					'Authorization' => VibeWP_Llm_HttpClient::bearer( self::secret_token() ),
					'X-Site-ID'     => self::site_id(),
					'X-Site-URL'    => self::install_domain(),
					'Content-Type'  => 'application/json',
				],
				self::identity_headers()
			),
			$timeout,
			// Одна попытка: повтор здесь значил бы «создать ещё одну сессию».
			1
		);

		$code = (int) $res['code'];
		$json = is_array( $res['json'] ) ? $res['json'] : [];
		if ( 0 === $code ) {
			return new WP_Error( 'http', VibeWP_I18n::t( 'svc.httpError', [ $res['network_error'] ] ) );
		}
		if ( $code >= 400 || empty( $json['ok'] ) ) {
			return self::error_from(
				$code,
				(string) ( $json['error']['code'] ?? '' ),
				(string) ( $json['error']['message'] ?? $res['text'] )
			);
		}
		$url = (string) ( $json['url'] ?? '' );
		if ( 0 !== strpos( $url, 'https://' ) ) {
			return new WP_Error( 'bad_response', VibeWP_I18n::t( 'svc.gw.badResponse' ) );
		}
		return [
			'url'        => $url,
			'sessionId'  => (string) ( $json['sessionId'] ?? '' ),
			'plan'       => (string) ( $json['plan'] ?? $plan ),
			'interval'   => (string) ( $json['interval'] ?? $interval ),
			'expiresAt'  => $json['expiresAt'] ?? null,
			'provider'   => (string) ( $json['provider'] ?? 'stripe' ),
		];
	}

	/**
	 * Запросить у шлюза ссылку на Stripe Customer Portal — самообслуживание
	 * подписки: отмена, смена карты и тарифа, скачивание счетов. Плагин не знает
	 * ни ключей Stripe, ни customer_id: он называет только себя (site_id +
	 * secret_token), а шлюз создаёт portal-сессию и возвращает готовую ссылку.
	 *
	 * return_url — куда Stripe вернёт пользователя после кабинета (вкладка
	 * «Подписка» этого сайта). Шлюз проверяет его и при расхождении подставляет
	 * свой fallback, так что открытым редиректом это не становится.
	 *
	 * @return array{url:string}|WP_Error
	 */
	public static function billing_portal() {
		if ( null !== ( $error = self::request_error() ) ) {
			return $error;
		}
		$base = rtrim( VibeWP_Config::proxy_url(), '/' );
		if ( '' === $base ) {
			return new WP_Error( 'no_proxy', VibeWP_I18n::t( 'svc.noProxy' ) );
		}
		// Кабинет доступен только привязанному сайту: без кредов запрос не уходит.
		if ( ! self::is_active() ) {
			return new WP_Error( 'no_credentials', VibeWP_I18n::t( 'svc.gw.no_credentials' ) );
		}
		$timeout = min( 30, max( 15, VibeWP_Config::http_timeout() ) );
		$res     = VibeWP_Llm_HttpClient::post(
			$base . self::BILLING_PORTAL_PATH,
			[ 'return_url' => admin_url( 'admin.php?page=vibecodewp&tab=subscription' ) ],
			array_merge(
				[
					'Authorization' => VibeWP_Llm_HttpClient::bearer( self::secret_token() ),
					'X-Site-ID'     => self::site_id(),
					'X-Site-URL'    => self::install_domain(),
					'Content-Type'  => 'application/json',
				],
				self::identity_headers()
			),
			$timeout,
			// Одна попытка: повтор здесь значил бы «создать ещё одну portal-сессию».
			1
		);
		$code = (int) $res['code'];
		$json = is_array( $res['json'] ) ? $res['json'] : [];
		if ( 0 === $code ) {
			return new WP_Error( 'http', VibeWP_I18n::t( 'svc.httpError', [ $res['network_error'] ] ) );
		}
		if ( $code >= 400 || empty( $json['ok'] ) ) {
			return self::error_from(
				$code,
				(string) ( $json['error']['code'] ?? '' ),
				(string) ( $json['error']['message'] ?? $res['text'] )
			);
		}
		// Шлюз отвечает portal_url (по спеке); url — на случай будущих сборок.
		$url = (string) ( $json['portal_url'] ?? $json['url'] ?? '' );
		if ( 0 !== strpos( $url, 'https://' ) ) {
			return new WP_Error( 'bad_response', VibeWP_I18n::t( 'svc.gw.badResponse' ) );
		}
		return [ 'url' => $url ];
	}

	/**
	 * Список активных слотов подписки: какие сайты привязаны к этому api_key.
	 * Возвращает массив активаций и счётчики слотов (всего/занято/свободно).
	 *
	 * @return array{activations:list,slotsTotal:int,slotsUsed:int,slotsFree:int}|WP_Error
	 */
	public static function activations_list() {
		if ( null !== ( $error = self::request_error() ) ) {
			return $error;
		}
		$base = rtrim( VibeWP_Config::proxy_url(), '/' );
		if ( '' === $base || ! self::is_active() ) {
			return new WP_Error( 'no_credentials', VibeWP_I18n::t( 'svc.gw.no_credentials' ) );
		}
		$timeout = min( 30, max( 15, VibeWP_Config::http_timeout() ) );
		$res     = VibeWP_Llm_HttpClient::post(
			$base . self::ACTIVATIONS_LIST_PATH,
			[],
			array_merge(
				[
					'Authorization' => VibeWP_Llm_HttpClient::bearer( self::secret_token() ),
					'X-Site-ID'     => self::site_id(),
					'Content-Type'  => 'application/json',
				],
				self::identity_headers()
			),
			$timeout,
			1
		);
		$code = (int) $res['code'];
		$json = is_array( $res['json'] ) ? $res['json'] : [];
		if ( 0 === $code ) {
			return new WP_Error( 'http', VibeWP_I18n::t( 'svc.httpError', [ $res['network_error'] ] ) );
		}
		if ( $code >= 400 || empty( $json['ok'] ) ) {
			return self::error_from(
				$code,
				(string) ( $json['error']['code'] ?? '' ),
				(string) ( $json['error']['message'] ?? $res['text'] )
			);
		}
		return [
			'activations' => (array) ( $json['activations'] ?? [] ),
			'slotsTotal'  => (int) ( $json['slots_total'] ?? 0 ),
			'slotsUsed'   => (int) ( $json['slots_used'] ?? 0 ),
			'slotsFree'   => (int) ( $json['slots_free'] ?? 0 ),
		];
	}

	/**
	 * Отвязать сайт (освободить слот) на шлюзе.
	 *
	 * @param string $site_id Идентификатор сайта в таблице activations.
	 * @return array{ok:bool}|WP_Error
	 */
	public static function deactivate_activation( string $site_id ) {
		if ( null !== ( $error = self::request_error() ) ) {
			return $error;
		}
		$base = rtrim( VibeWP_Config::proxy_url(), '/' );
		if ( '' === $base || ! self::is_active() ) {
			return new WP_Error( 'no_credentials', VibeWP_I18n::t( 'svc.gw.no_credentials' ) );
		}
		$timeout = min( 30, max( 15, VibeWP_Config::http_timeout() ) );
		$res     = VibeWP_Llm_HttpClient::post(
			$base . self::ACTIVATIONS_DEACTIVATE_PATH,
			[ 'target_site_id' => $site_id ],
			array_merge(
				[
					'Authorization' => VibeWP_Llm_HttpClient::bearer( self::secret_token() ),
					'X-Site-ID'     => self::site_id(),
					'Content-Type'  => 'application/json',
				],
				self::identity_headers()
			),
			$timeout,
			1
		);
		$code = (int) $res['code'];
		$json = is_array( $res['json'] ) ? $res['json'] : [];
		if ( 0 === $code ) {
			return new WP_Error( 'http', VibeWP_I18n::t( 'svc.httpError', [ $res['network_error'] ] ) );
		}
		if ( $code >= 400 || empty( $json['ok'] ) ) {
			return self::error_from(
				$code,
				(string) ( $json['error']['code'] ?? '' ),
				(string) ( $json['error']['message'] ?? $res['text'] )
			);
		}
		return [ 'ok' => true ];
	}

	/**
	 * Получить ключ подписки (license key) для показа пользователю.
	 * Запрашивает у шлюза полный api_key по хэшу подписки.
	 *
	 * @return array{apiKey:string}|WP_Error
	 */
	public static function subscription_key() {
		if ( null !== ( $error = self::request_error() ) ) {
			return $error;
		}
		$base = rtrim( VibeWP_Config::proxy_url(), '/' );
		if ( '' === $base || ! self::is_active() ) {
			return new WP_Error( 'no_credentials', VibeWP_I18n::t( 'svc.gw.no_credentials' ) );
		}
		$timeout = min( 30, max( 15, VibeWP_Config::http_timeout() ) );
		// Тело обязано быть JSON-объектом: пустой массив [] шлюз отвечает
		// invalid_json («The gateway did not accept the request body»). Авторизация
		// идёт заголовками, но поле в объекте должно быть.
		$res     = VibeWP_Llm_HttpClient::post(
			$base . self::SUBSCRIPTION_KEY_PATH,
			[ 'reveal' => 1 ],
			array_merge(
				[
					'Authorization' => VibeWP_Llm_HttpClient::bearer( self::secret_token() ),
					'X-Site-ID'     => self::site_id(),
					'Content-Type'  => 'application/json',
				],
				self::identity_headers()
			),
			$timeout,
			1
		);
		$code = (int) $res['code'];
		$json = is_array( $res['json'] ) ? $res['json'] : [];
		if ( 0 === $code ) {
			return new WP_Error( 'http', VibeWP_I18n::t( 'svc.httpError', [ $res['network_error'] ] ) );
		}
		if ( $code >= 400 || empty( $json['ok'] ) ) {
			return self::error_from(
				$code,
				(string) ( $json['error']['code'] ?? '' ),
				(string) ( $json['error']['message'] ?? $res['text'] )
			);
		}
		// Шлюз отвечает snake_case (api_key / api_key_mask); camelCase — на случай
		// будущих сборок шлюза. Повторно ключ не выдаётся: key_shown = 1 после
		// первого показа, тогда отдаётся маска и признак alreadyShown.
		$api_key = (string) ( $json['api_key'] ?? $json['apiKey'] ?? '' );
		return [
			'apiKey'       => $api_key,
			'mask'         => (string) ( $json['api_key_mask'] ?? $json['apiKeyMask'] ?? '' ),
			'alreadyShown' => '' === $api_key,
		];
	}

	/**
	 * Забыть креды активации. На шлюзе сайт остаётся — отвязка есть только в
	 * кабинете/API администратора, поэтому в UI это называется «отключить на этом сайте».
	 */
	public static function deactivate(): void {
		delete_option( self::OPTION );
		self::$cache = null;
		VibeWP_Config::reset();
	}

	/**
	 * Опросить шлюз и обновить кэш баланса (GET /api/config). Нужен, когда чата
	 * давно не было, а показать остаток кредитов надо.
	 */
	public static function refresh() {
		if ( null !== ( $error = self::request_error() ) ) {
			return $error;
		}
		$base = rtrim( VibeWP_Config::proxy_url(), '/' );
		if ( '' === $base || ! self::is_active() ) {
			return new WP_Error( 'no_proxy', VibeWP_I18n::t( 'svc.noProxy' ) );
		}
		$timeout = min( 20, max( 10, VibeWP_Config::http_timeout() ) );
		$res     = VibeWP_Llm_HttpClient::get(
			$base . self::CONFIG_PATH,
			array_merge(
				[
					'Authorization' => VibeWP_Llm_HttpClient::bearer( self::secret_token() ),
					'X-Site-ID'     => self::site_id(),
					'X-Site-URL'    => self::install_domain(),
				],
				self::identity_headers()
			),
			$timeout
		);
		$code = (int) $res['code'];
		$json = is_array( $res['json'] ) ? $res['json'] : [];
		if ( 0 === $code ) {
			return new WP_Error( 'http', VibeWP_I18n::t( 'svc.httpError', [ $res['network_error'] ] ) );
		}
		if ( $code >= 400 || empty( $json['ok'] ) ) {
			$error = self::error_from( $code, (string) ( $json['error']['code'] ?? '' ), (string) ( $json['error']['message'] ?? $res['text'] ) );
			// Раз шлюз на живом запросе сказал «этот сайт не может работать» (смена домена,
			// отменённая подписка), об этом надо узнать сразу, а не когда чат упадёт на 403.
			self::note_block( $error->get_error_code(), $error->get_error_message() );
			// При unauthorized/no_credentials сайт отвязан — сбрасываем кэш подписки,
			// иначе UI продолжает показывать старый тариф/кредиты (gwCardActive вместо gwCardIdle).
			$err_code = $error->get_error_code();
			if ( in_array( $err_code, self::AUTH_BLOCKS, true ) ) {
				self::save( self::cleared_subscription_patch() );
			}
			return $error;
		}
		$patch = [];
		if ( is_array( $json['subscription'] ?? null ) ) {
			$patch = self::subscription_patch( $json['subscription'] );
		} else {
			// Блок subscription не пришёл: сайт зарегистрирован, но подписки нет
			// (отвязали/удалили/отменили в кабинете). Стирам устаревший кэш тарифа —
			// иначе UI и гейты продолжают жить прошлым платным планом (500 кредитов,
			// BYOK, Dev), расходясь со шлюзом, который чат уже не пускает (403).
			$patch = self::cleared_subscription_patch();
			if ( is_array( $json['site'] ?? null ) ) {
				$patch['limits_mode'] = 'usd' === (string) ( $json['site']['limitsMode'] ?? '' ) ? 'usd' : 'credits';
			}
		}
		// п.73: dailyRequests может приходить в site.requestsDaily (не в subscription)
		if ( is_array( $json['site'] ?? null ) && isset( $json['site']['requestsDaily'] ) ) {
			$patch['daily_requests'] = (int) $json['site']['requestsDaily'];
		}
		// Серверные сигналы из /api/config: текст для пользователя и флаг обновления плагина.
		if ( array_key_exists( 'alertForUsers', $json ) ) {
			$patch['alert'] = trim( (string) $json['alertForUsers'] );
		}
		if ( array_key_exists( 'updatePlugin', $json ) ) {
			$patch['update_plugin'] = (bool) $json['updatePlugin'];
			$patch['update_url']    = trim( (string) ( $json['updateUrl'] ?? '' ) );
			$patch['latest_version'] = trim( (string) ( $json['latestPluginVersion'] ?? '' ) );
		}
		if ( $patch ) {
			self::save( $patch );
		}
		// Успешный опрос = authenticate() на шлюзе прошёл. Снимаем блоки:
		// 1) AUTH_BLOCKS (unauthorized/no_credentials/…) — сайт снова включили в кабинете.
		// 2) NO_ACCESS_BLOCKS — только когда доступ действительно есть.
		//    Раньше блок снимался по одному лишь факту наличия блока subscription в
		//    ответе, а этого недостаточно: шлюз гейт в /api/config НЕ зовёт, поэтому
		//    при истёкшем оплаченном сроке он честно отвечает 200 со status=active.
		//    Снимая собственный отказ по такому ответу, плагин снова показывал бы
		//    «Business, 2000 кредитов» тому, кого шлюз в чате уже не пустит.
		$cur = self::raw();
		$block_code = (string) ( $cur['block']['code'] ?? '' );
		$sub_status = strtolower( trim( (string) ( $cur['sub_status'] ?? '' ) ) );
		$sub_is_active = ! in_array( $sub_status, self::INACTIVE_STATUSES, true ) && '' !== $sub_status;
		// Срок приходит в subscription.expiresAt, и он же лежит в кэше. Проверяем его
		// локально: пока срок не истёк, отказ шлюза снимать нельзя.
		$access_ok = $sub_is_active && ! self::term_expired();
		$should_clear = in_array( $block_code, self::AUTH_BLOCKS, true )
			|| ( $access_ok
			     && in_array( $block_code, self::NO_ACCESS_BLOCKS, true ) );
		if ( $should_clear ) {
			self::save( [ 'block' => null ] );
		}
		// Очищаем блок «кредиты закончились», если баланс восстановился.
		$cur = self::raw();
		if ( ! empty( $cur['block']['code'] ) && 'credits_exhausted' === $cur['block']['code'] ) {
			$left = array_key_exists( 'credits_remaining', $cur ) ? (int) $cur['credits_remaining'] : null;
			if ( null !== $left && $left > 0 ) {
				self::save( [ 'block' => null ] );
			}
		}
		// Синхронизация баннера с кэшем подписки. Логика:
		// - Подписка неактивна → ставим блок (если его ещё нет).
		// - Подписка активна → снимаем subscription-блоки.
		// - credits_exhausted — отдельный блок, не трогаем.
		$cur = self::raw();
		$bc  = (string) ( $cur['block']['code'] ?? '' );
		if ( self::lacks_active_subscription() ) {
			if ( 0 !== strpos( $bc, 'subscription_' ) && 'no_subscription' !== $bc ) {
				$code = self::inactive_block_code();
				self::note_block( $code, VibeWP_I18n::t( 'svc.gw.' . $code ) );
			}
		} elseif ( 0 === strpos( $bc, 'subscription_' ) || 'no_subscription' === $bc ) {
			self::save( [ 'block' => null ] );
		}
		return self::status();
	}

	/**
	 * Код блока для недействующей подписки — по настоящей причине, а не всегда
	 * «отменена». Шлюз различает истёкший срок (subscription_expired), долг
	 * (subscription_past_due) и спор (subscription_suspended); путать их — значит
	 * показывать клиенту неверную причину и ненужную кнопку.
	 *
	 * @return string
	 */
	private static function inactive_block_code(): string {
		$status = strtolower( trim( (string) ( self::raw()['sub_status'] ?? '' ) ) );
		$plan   = strtolower( trim( (string) ( self::raw()['plan'] ?? '' ) ) );
		if ( self::term_expired() ) {
			return 'subscription_expired';
		}
		return match ( $status ) {
			'past_due', 'blocked'   => 'subscription_past_due',
			'suspended', 'disputed' => 'subscription_suspended',
			'canceled', 'cancelled' => 'subscription_canceled',
			// 'expired' у шлюза бывает двух сортов: срок оплаченного месяца истёк
			// (тариф известен) либо подписки нет вовсе (тариф пуст — это не «истекло»,
			// а «данных о подписке нет»; прежний код для этого случая давал
			// subscription_canceled, и тест T-12 это закрепляет).
			'expired'               => ( '' !== $plan && 'free' !== $plan ) ? 'subscription_expired' : 'subscription_canceled',
			default                 => 'subscription_canceled',
		};
	}

	/* ---------- ЗАПИСЬ ОТВЕТОВ ШЛЮЗА ---------- */

	/**
	 * Вытащить из ответа /api/vibe-chat блокирующий код шлюза и запомнить его для UI.
	 * Вызывается из транспорта на ошибке, чтобы баннер пережил перезагрузку страницы.
	 */
	public static function note_block( string $code, string $message ): void {
		if ( ! in_array( $code, self::BLOCK_CODES, true ) ) {
			return;
		}
		self::save( [ 'block' => [ 'code' => $code, 'message' => $message, 'ts' => time() ] ] );
	}

	/**
	 * Обновить кэш подписки по успешному ответу шлюза (README2.md §3.2).
	 * Блок `subscription` приходит и у легаси-сайтов отсутствует — тогда только
	 * снимаем прежний баннер: показывать «нет подписки» как ошибку не за чем.
	 */
	public static function record_from_response( array $json ): void {
		$patch   = [];
		$gateway = is_array( $json['gateway'] ?? null ) ? $json['gateway'] : [];
		if ( is_array( $json['subscription'] ?? null ) ) {
			$patch = self::subscription_patch( $json['subscription'] );
		}
		$warning = (string) ( $json['gateway']['warning'] ?? $json['subscription']['warning'] ?? '' );
		if ( '' !== $warning ) {
			$patch['warning'] = $warning;
		}
		// Серверные сигналы из блока `gateway` (README2.md §3.2): текст для пользователя
		// и флаг « пора обновить плагин». Храним как есть — рисует UI, а не логика.
		if ( array_key_exists( 'alertForUsers', $gateway ) ) {
			$patch['alert'] = trim( (string) $gateway['alertForUsers'] );
		}
		if ( array_key_exists( 'updatePlugin', $gateway ) ) {
			$patch['update_plugin'] = (bool) $gateway['updatePlugin'];
			$patch['update_url']    = trim( (string) ( $gateway['updateUrl'] ?? '' ) );
			$patch['latest_version'] = trim( (string) ( $gateway['latestPluginVersion'] ?? '' ) );
		}
		$cur = self::raw();
		// Снимаем блок только если в ответе есть subscription с активным статусом,
		// либо блок является credits_exhausted/daily_requests_exceeded
		// (те снимаются при любом успешном ответе: шлюз пустил запрос =
		// лимит больше не действует). Субскрипционные блоки
		// (subscription_canceled/past_due/…) не снимаем без подтверждения,
		// иначе кэш расходится с реальностью.
		if ( isset( $cur['block'] ) ) {
			$bc = (string) ( $cur['block']['code'] ?? '' );
			// Активная подписка в ответе — можно снять любой блок.
			$sub_ok = is_array( $json['subscription'] ?? null )
				&& ! in_array(
					strtolower( (string) ( $json['subscription']['status'] ?? '' ) ),
					self::INACTIVE_STATUSES,
					true
				);
			// Лимитные блоки снимаются при любом успешном ответе.
			$is_limit_block = in_array( $bc, [ 'credits_exhausted', 'insufficient_credits', 'daily_requests_exceeded', 'mode_not_allowed' ], true );
			if ( $sub_ok || $is_limit_block ) {
				$patch['block'] = null;
			}
		}
		if ( ! $patch ) {
			return;
		}
		// Не пишем опцию ради identical-значений: шаг агентского прогона — это запись.
		$diff = [];
		foreach ( $patch as $key => $value ) {
			if ( ( $cur[ $key ] ?? null ) !== $value ) {
				$diff[ $key ] = $value;
			}
		}
		if ( $diff ) {
			self::save( $diff );
		}
	}

	/**
	 * Ключи блока `subscription` → поля нашей опции. Берём только то, что изменимо
	 * между запросами, иначе на каждом шаге гоняли бы весь массив.
	 */
	private static function subscription_patch( array $sub ): array {
		$patch = [];
		$map   = [
			'plan'             => 'plan',
			'status'           => 'sub_status',
			'creditsTotal'     => 'credits_total',
			'creditsRemaining' => 'credits_remaining',
			'renewsAt'         => 'renews_at',
			'expiresAt'        => 'expires_at',
			'dailyRequests'    => 'daily_requests',
		];
		foreach ( $map as $from => $to ) {
			if ( array_key_exists( $from, $sub ) ) {
				$patch[ $to ] = $sub[ $from ];
			}
		}
		if ( is_array( $sub['features'] ?? null ) ) {
			$patch['features']    = $sub['features'];
			$patch['limits_mode'] = 'credits';
		}
		if ( array_key_exists( 'warning', $sub ) ) {
			$patch['warning'] = (string) $sub['warning'];
		}
		// Префикс ключа подписки (apiKeyPrefix) — для UI. При перепривязке сайта
		// к другой подписке через кабинет шлюз меняет sites.api_key_hash, но плагин
		// продолжает хранить старый api_key. Это поле позволяет получать актуальный
		// префикс при каждом опросе /api/config и показывать его в UI.
		if ( array_key_exists( 'apiKeyPrefix', $sub ) ) {
			$patch['api_key_prefix'] = (string) $sub['apiKeyPrefix'];
		}
		return $patch;
	}

	/**
	 * Сброс кэша подписки, когда шлюз не вернул блок subscription: сайт зарегистрирован,
	 * но тарифа нет (отвязали/удалили/истекла). null снимает ключ (save()),
	 * чтобы status() отдал null, а не 0.
	 *
	 * sub_status='expired' (а не 'canceled'): пользователь не отменял
	 * подписку явно — она просто перестала существовать. Это отличает
	 * «нет подписки» от «отменена пользователем/шлюзом», чтобы UI
	 * мог показать корректный текст.
	 */
	private static function cleared_subscription_patch(): array {
		return [
			'plan'              => '',
			'sub_status'        => 'expired',
			'credits_total'     => null,
			'credits_remaining' => null,
			'features'          => null,
			'renews_at'         => null,
			'expires_at'        => null,
			'daily_requests'    => null,
			'warning'           => null,
		];
	}

	/* ---------- ОШИБКИ ШЛЮЗА ---------- */

	/**
	 * Форма ошибки шлюза: {"ok":false,"error":{"code","message"}}. Код остаётся
	 * машинным (по нему UI выбирает CTA), текст — наш перевод, если он есть для
	 * этого кода; иначе отдаём серверное сообщение как есть.
	 */
	public static function error_from( int $status, string $code, string $server_message ): WP_Error {
		$data = [
			'http'    => $status,
			'code'    => $code,
			'message' => $server_message,
			'block'   => in_array( $code, self::BLOCK_CODES, true ),
		];
		$key  = 'svc.gw.' . ( '' !== $code ? $code : 'http' . $status );
		$text = VibeWP_I18n::has( $key ) ? VibeWP_I18n::t( $key ) : '';
		if ( '' === $text ) {
			$text = '' !== trim( $server_message )
				? $server_message
				: VibeWP_I18n::t( 'svc.gw.httpUnknown', [ $status ] );
		}
		return new WP_Error( '' !== $code ? $code : 'gw_http_' . $status, $text, $data );
	}

	/** Формат api_key: префиксы sk_live_ / sk_free_ + хвост без пробелов. Жёстче нельзя — формат выдаёт шлюз. */
	public static function api_key_sane( string $api_key ): bool {
		return (bool) preg_match( '/^sk_(live|free)_[A-Za-z0-9_\-]{8,128}$/', $api_key );
	}

	/* ---------- ШИФР ---------- */

	public static function can_encrypt(): bool {
		return function_exists( 'openssl_encrypt' );
	}

	/**
	 * Ключ шифра кредов шлюза — собственный секрет плагина (VibeWP_Config), а не
	 * соли WordPress: обращаться к константам аутентификации плагину не нужно.
	 * Креды, зашифрованные прежними версиями, не читаются — установка считается
	 * непривязанной и регистрируется заново по сохранённому install_uuid.
	 */
	private static function cipher_key(): string {
		return VibeWP_Config::cipher_key_for( 'vibewp-gateway' );
	}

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

	/* ---------- ХРАНЕНИЕ ---------- */

	/** Состояние опции с расшифрованными секретами. Кэш на время запроса. */
	public static function raw(): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$opt              = get_option( self::OPTION, [] );
		$opt              = is_array( $opt ) ? $opt : [];
		$opt['api_key']      = self::decrypt( (string) ( $opt['api_key'] ?? '' ) );
		$opt['secret_token'] = self::decrypt( (string) ( $opt['secret_token'] ?? '' ) );
		self::$cache         = $opt;
		return self::$cache;
	}

	/**
	 * Точечное обновление опции: null удаляет ключ. Значения-секреты передаются
	 * уже зашифрованными, чтобы не расшифровывать и не перешифровывать лишнее.
	 */
	private static function save( array $patch ): void {
		$opt = get_option( self::OPTION, [] );
		$opt = is_array( $opt ) ? $opt : [];
		foreach ( $patch as $key => $value ) {
			if ( null === $value ) {
				unset( $opt[ $key ] );
			} else {
				$opt[ $key ] = $value;
			}
		}
		$opt['updated_at'] = time();
		update_option( self::OPTION, $opt );
		self::$cache = null;
		// Геттеры транспорта читают наши креды — их кэш тоже сбрасываем.
		VibeWP_Config::reset();
	}

	/** Сброс кэша (тесты, смена солей, деплой). */
	public static function reset(): void {
		self::$cache = null;
	}
}
