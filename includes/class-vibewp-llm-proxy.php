<?php
/**
 * VibeWP_Llm_Proxy — транспорт ViaProxy (Фаза 3, п.16; второй после direct).
 *
 * Плагин НЕ знает ключ провайдера и не выбирает модель: он обращается к gateway
 * (VibeWP_Config::proxy_url()) со своими site_id + secret_token и передаёт mode (fast/auto/deep).
 * Gateway сам выбирает модель и провайдера, возвращает cost для расчёта кредитов.
 *
 * Контракт (README2.md §3, README_PLUGIN.md):
 *   POST {proxy_url}/api/vibe-chat
 *   Headers: Authorization: Bearer <secret_token>, X-Site-ID: <site_id>,
 *            X-Site-URL: <домен установки>  — сверка привязки (tarifs.md §3.4)
 *   Body:    {"mode": "fast|auto|deep", "messages": [...], "tools": [...],
 *             "temperature": 0.2, "stop": [...]}
 *   200  {"ok": true, "mode", "model", "provider",
 *         "choices": [{"message": {...}, "finish_reason": "stop|tool_calls"}],
 *         "usage": {"prompt_tokens", "completion_tokens", "total_tokens", "cost", "credits"},
 *         "subscription": {"creditsRemaining", ...},
 *         "gateway": {"alertForUsers", "updatePlugin", "updateUrl", "warning"}}
 *   401/403 — нет подписки/плохой токен/чужой домен, 402 — кредиты, 429 — лимит,
 *   5xx — upstream. Коды ошибок разбирает VibeWP_Gateway::error_from().
 *
 * Инструменты по-прежнему исполняются локально: транспорт возвращает только
 * «намерение» модели (content + tool_calls).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Llm_Proxy implements VibeWP_Llm_Transport {

	/** Путь эндпоинта относительно base URL прокси. */
	const ENDPOINT = '/api/vibe-chat';

	private string $base;
	private string $site_id;
	private string $token;
	private string $mode;
	private string $fallback_model;
	private string $classifier_model;
	private int    $timeout;
	private string $run_id = '';
	private string $agent = '';

	public function __construct() {
		$this->base             = rtrim( VibeWP_Config::proxy_url(), '/' );
		$this->site_id          = VibeWP_Config::proxy_site_id();
		$this->token            = VibeWP_Config::proxy_secret_token();
		$this->mode             = VibeWP_Config::mode();
		$this->fallback_model   = VibeWP_Config::fallback_model();
		$this->classifier_model = VibeWP_Config::classifier_model();
		$this->timeout          = VibeWP_Config::llm_timeout();
	}

	/** Установить run_id для текущего прогона. */
	public function set_run_id( string $run_id ): void {
		$this->run_id = $run_id;
	}

	/** Тип агента для метрики шлюза (usage_log.agent). */
	public function set_agent( string $agent ): void {
		$this->agent = $agent;
	}

	public function transport(): string {
		return 'proxy';
	}

	/** Прокси считается настроенным, если есть адрес и токен сайта. */
	public function is_configured(): bool {
		return '' !== $this->base && '' !== $this->token;
	}

	public function not_configured_message(): string {
		return VibeWP_I18n::t( 'svc.noProxy' );
	}

	public function not_configured_short(): string {
		return VibeWP_I18n::t( 'svc.noProxyTick' );
	}

	public function model(): string {
		return $this->mode;
	}

	/**
	 * Резервная модель. Для прокси её обычно назначает сервер (§9.3), поэтому
	 * локальный fallback применяется только если он явно задан в конфиге.
	 */
	public function fallback_model(): string {
		return $this->fallback_model;
	}

	public function classifier_model(): string {
		return $this->classifier_model;
	}

	/** Полный URL эндпоинта (пусто, если адрес не задан). */
	public function endpoint(): string {
		return '' === $this->base ? '' : $this->base . self::ENDPOINT;
	}

	/**
	 * @param array  $messages
	 * @param array  $tools
	 * @param string $override_mode
	 * @param bool   $is_service_call Служебный вызов (tool result, continue) — не считается в dailyRequests
	 * @return array|WP_Error
	 */
	public function chat( array $messages, array $tools = [], string $override_mode = '', bool $is_service_call = false ) {
		if ( null !== ( $error = VibeWP_Gateway::request_error() ) ) {
			return $error;
		}
		if ( ! $this->is_configured() ) {
			return new WP_Error( 'no_proxy', $this->not_configured_message() );
		}

		$mode = $override_mode !== '' ? $override_mode : $this->mode;
		$body = [
			'mode'          => $mode,
			'messages'      => $messages,
			'temperature'   => 0.2,
		];
		if ( '' !== $this->run_id ) {
			$body['run_id'] = $this->run_id;
		}
		if ( '' !== $this->agent ) {
			$body['agent'] = $this->agent;
		}
		// п.73: служебные вызовы (tool results, continue) не считаются в dailyRequests
		if ( $is_service_call ) {
			$body['is_service_call'] = true;
		}
		if ( ! empty( $tools ) ) {
			$body['tools'] = $tools;
		}

		// The gateway owns retries; replaying a timed-out chat can charge twice.
		$res = VibeWP_Llm_HttpClient::post( $this->endpoint(), $body, $this->headers(), $this->timeout, 1 );
		$error = $this->map_error( $res );
		if ( null !== $error ) {
			return $error;
		}
		// Баланс и предупреждения тарифа приезжают в каждом успешном ответе —
		// отдельный опрос /api/config для этого не нужен.
		VibeWP_Gateway::record_from_response( (array) $res['json'] );

		return $this->normalize( (array) $res['json'], $mode );
	}

	/**
	 * Обёртка с локальным fallback: у прокси есть свои резоны (429/5xx) — повторяем
	 * на резервной модели, только если она явно задана в конфиге сайта.
	 *
	 * `Config::fallback_model()` без явного назначения возвращает пустую строку, поэтому
	 * ошибка доходит до пользователя как есть, а не прощается тихим ответом другой
	 * модели вместо выбранной.
	 *
	 * @param bool $is_service_call Служебный выззов (tool result, continue) — не считается в dailyRequests
	 * @return array|WP_Error
	 */
	public function chat_with_fallback( array $messages, array $tools = [], bool $is_service_call = false ) {
		$result = $this->chat( $messages, $tools, '', $is_service_call );
		if ( ! is_wp_error( $result ) ) {
			return $result;
		}
		// Для proxy fallback не применяется — gateway сам делает ретраи и fallback.
		// Локальный fallback_model может использоваться только для complete_json.
		return $result;
	}

	/**
	 * Компактный JSON-вызов (классификатор, автозаголовок, планировщик). null — если не получилось.
	 * $timeout_override > 0 — явный таймаут одной попытки, см. VibeWP_Llm::complete_json.
	 * п.73: служебные вызовы НЕ считаются в dailyRequests (is_service_call=true).
	 */
	public function complete_json( string $system, string $user, ?string $model = null, int $timeout_override = 0 ): ?array {
		if ( null !== VibeWP_Gateway::request_error() || ! $this->is_configured() ) {
			return null;
		}
		// Для служебных вызовов используем mode='fast' (быстрая модель).
		$use_mode = 'fast';
		$body = [
			'mode'            => $use_mode,
			'messages'        => [
				[ 'role' => 'system', 'content' => $system ],
				[ 'role' => 'user', 'content' => $user ],
			],
			'temperature'     => 0.1,
			'response_format' => [ 'type' => 'json_object' ],
			// п.73: служебный вызов — gateway НЕ считает в dailyRequests.
			'is_service_call' => true,
		];
		if ( '' !== $this->agent ) {
			$body['agent'] = $this->agent;
		}
		$timeout = $timeout_override > 0 ? min( $timeout_override, $this->timeout ) : min( 30, $this->timeout );
		$res = VibeWP_Llm_HttpClient::post( $this->endpoint(), $body, $this->headers(), $timeout, 1 );
		if ( 0 === $res['code'] || $res['code'] >= 400 || ! is_array( $res['json'] ) ) {
			if ( $res['code'] >= 400 ) {
				// Служебный вызов не показывает ошибок сам, но блокирующий код шлюза
				// (кредиты/подписка) обязан попасть в UI: иначе пользователь увидит
				// «планировщик не справился» вместо «закончились кредиты».
				$error = $this->map_error( $res );
				if ( null !== $error ) {
					VibeWP_Gateway::note_block( $error->get_error_code(), $error->get_error_message() );
				}
			}
			return null;
		}
		VibeWP_Gateway::record_from_response( (array) $res['json'] );
		$content = $this->extract_content( (array) $res['json'] );
		if ( ! is_string( $content ) || '' === trim( $content ) ) {
			return null;
		}
		// Метрика служебного вызова идёт в тот же счётчик, что и у direct-транспорта:
		// планировщик/заголовок/классификатор иначе вовсе не попадали бы в стоимость.
		VibeWP_Llm::record_service_usage(
			VibeWP_Llm::mark_asked_model( VibeWP_Llm::normalize_usage( (array) $res['json'], $use_mode ), $use_mode )
		);
		$data = json_decode( $content, true );
		return is_array( $data ) ? $data : null;
	}

	public function test_connection(): array {
		if ( ! $this->is_configured() ) {
			return [ 'ok' => false, 'message' => $this->not_configured_message() ];
		}
		$started = microtime( true );
		$resp    = $this->chat( [ [ 'role' => 'user', 'content' => 'ping' ] ] );
		$ms      = (int) round( ( microtime( true ) - $started ) * 1000 );
		if ( is_wp_error( $resp ) ) {
			return [ 'ok' => false, 'message' => $resp->get_error_message(), 'code' => $resp->get_error_code(), 'latency_ms' => $ms ];
		}
		// Показываем ту модель, которая реально ответила:
		$used = trim( (string) ( $resp['raw']['model'] ?? $this->mode ) );
		if ( '' === $used ) {
			$used = $this->mode;
		}
		return [
			'ok'         => true,
			'message'    => VibeWP_I18n::t( 'svc.proxyOk' ),
			'model_used' => $used,
			'latency_ms' => $ms,
		];
	}

	/* ---------- внутреннее ---------- */

	/** Заголовки: токен сайта вместо ключа провайдера + домен для сверки привязки. */
	private function headers(): array {
		// Редакция и версия плагина — из общего источника (VibeWP_Gateway), чтобы чат
		// и служебные вызовы шифровались одинаково: шлюз по ним считает, сколько Lite
		// дошло до Pro.
		$headers = array_merge(
			[
				'Authorization' => VibeWP_Llm_HttpClient::bearer( $this->token ),
				'X-Site-ID'     => $this->site_id,
				'Content-Type'  => 'application/json',
			],
			VibeWP_Gateway::identity_headers()
		);
		// X-Site-URL — идентичность сайта для тарифной проверки (T-3). Шлюз сверяет его
		// только если у сайта есть привязка, поэтому легаси-сайты это не ломает.
		$domain = VibeWP_Gateway::install_domain();
		if ( '' !== $domain ) {
			$headers['X-Site-URL'] = $domain;
		}
		return $headers;
	}

	/** Превращает ответ HttpClient в WP_Error (или null, если всё в порядке). */
	private function map_error( array $res ): ?WP_Error {
		if ( 0 === $res['code'] ) {
			// Сервер оборвал соединение без ответа. Отдельный код и отдельный текст:
			// «похоже на временный сбой, повторите отправку» при таком сбое врёт —
			// повтор того же тела даёт ровно тот же обрыв.
			if ( ! empty( $res['aborted'] ) ) {
				return new WP_Error( 'http_aborted', VibeWP_I18n::t( 'svc.httpAborted', [ VibeWP_Llm::request_kb( $res ) ] ) );
			}
			$msg  = VibeWP_I18n::t( 'svc.httpError', [ $res['network_error'] ] );
			$hint = $res['transient'] ? VibeWP_I18n::t( 'svc.httpTransientHint' ) : '';
			return new WP_Error( 'http', $msg . $hint );
		}
		$code = (int) $res['code'];
		if ( $code < 400 ) {
			if ( ! is_array( $res['json'] ) ) {
				return new WP_Error( 'parse', VibeWP_I18n::t( 'svc.parseError', [ mb_substr( (string) $res['text'], 0, 500 ) ] ) );
			}
			return null;
		}
		// Тарифные коды шлюза (README2.md §3.3) важнее статус-кода: у 403 несколько
		// разных причин — от чужого домена до истёкшей подписки, и UI для каждой свой.
		$gcode = (string) ( $res['json']['error']['code'] ?? '' );
		if ( '' !== $gcode ) {
			// daily_requests_exceeded намеренно НЕ в BLOCK_CODES: дневной счёт —
			// смягчённее кредитов (его обход не обедняет нас, просто быстрее съедает
			// кредиты), поэтому он не рисует баннер блокировки. Но и притворяться
			// успешным ответом нельзя: в 429 нет ни choices, ни subscription,
			// «продолжить обработку» означало бы скормить нормализатору тело ошибки.
			$error = VibeWP_Gateway::error_from(
				$code,
				$gcode,
				(string) ( $res['json']['error']['message'] ?? '' )
			);
			// Шлюз кладёт актуальный срез подписки и в тело ошибки дневного лимита:
			// именно в этот момент счётчик в UI важнее всего, а отдельный опрос
			// /api/config делать не будем — лишний запрос к шлюзу не нужен.
			if ( is_array( $res['json']['subscription'] ?? null ) ) {
				VibeWP_Gateway::record_from_response( (array) $res['json'] );
			}
			VibeWP_Gateway::note_block( $error->get_error_code(), $error->get_error_message() );
			return $error;
		}
		if ( 401 === $code || 403 === $code ) {
			return new WP_Error( 'proxy_auth', VibeWP_I18n::t( 'svc.proxyAuth' ) );
		}
		if ( 451 === $code ) {
			return new WP_Error( 'proxy_moderation', VibeWP_I18n::t( 'svc.proxyModeration' ) );
		}
		if ( $code >= 502 && $code < 600 ) {
			return new WP_Error( 'proxy_upstream', VibeWP_I18n::t( 'svc.proxyUpstream', [ $code ] ) );
		}
		if ( 429 === $code ) {
			return new WP_Error( 'api', VibeWP_I18n::t( 'svc.proxyLimit' ) );
		}
		return VibeWP_Llm_HttpClient::api_error( $res['json'], (string) $res['text'], $code, 'svc.proxyError' );
	}

	/** content из нормализованного или «сырого» OpenAI-ответа. */
	private function extract_content( array $json ): ?string {
		if ( isset( $json['content'] ) && is_string( $json['content'] ) ) {
			return $json['content'];
		}
		$msg = $json['choices'][0]['message'] ?? null;
		if ( is_array( $msg ) && isset( $msg['content'] ) && is_string( $msg['content'] ) ) {
			return $msg['content'];
		}
		return null;
	}

	/**
	 * Список намерений модели → канонический вид [{name,args,id}].
	 * Терпит и нормализованную форму прокси {name,args,id}, и OpenAI {id,function:{name,arguments}}.
	 */
	private function extract_calls( array $raw_calls, string $prefix = 'call_proxy' ): array {
		$calls = [];
		foreach ( $raw_calls as $i => $tc ) {
			$tc = (array) $tc;
			if ( isset( $tc['function'] ) ) {
				$fn       = (array) $tc['function'];
				$name     = (string) ( $fn['name'] ?? '' );
				$args_raw = $fn['arguments'] ?? '{}';
				$args     = is_string( $args_raw ) ? json_decode( $args_raw, true ) : $args_raw;
			} else {
				$name = (string) ( $tc['name'] ?? '' );
				$args = $tc['args'] ?? [];
			}
			if ( '' === $name ) {
				continue;
			}
			$calls[] = [
				'name' => $name,
				'args' => is_array( $args ) ? $args : [],
				'id'   => (string) ( $tc['id'] ?? ( $prefix . '_' . $i ) ),
			];
		}
		return $calls;
	}

	/**
	 * Ответ gateway → формат транспорта ['content','tool_calls','raw','usage'].
	 * Работает с форматом gateway-spec.md: choices[0].message + usage с cost.
	 *
	 * Поле usage обязательно для п.71–72: без него run_cost() не видит метрику
	 * и пилюля «Кредитов: N» не появляется.
	 *
	 * @return array|WP_Error
	 */
	private function normalize( array $json, string $requested_mode = '' ) {
		$content = $this->extract_content( $json );
		if ( null === $content && empty( $json['tool_calls'] ) && empty( $json['choices'] ) ) {
			return new WP_Error( 'parse', VibeWP_I18n::t( 'svc.parseError', [ 'пустой ответ gateway' ] ) );
		}
		$content = (string) $content;

		// Модель из ответа gateway — нужна для normalize_usage() (логировает фактическую модель).
		$model_used = (string) ( $json['model'] ?? $requested_mode );

		$calls = $this->extract_calls( (array) ( $json['tool_calls'] ?? [] ) );
		if ( empty( $calls ) && ! empty( $json['choices'] ) ) {
			// OpenAI-форма: tool_calls лежат внутри choices[0].message.
			$msg   = (array) ( $json['choices'][0]['message'] ?? [] );
			$calls = $this->extract_calls( (array) ( $msg['tool_calls'] ?? [] ) );
		}

		if ( ! empty( $calls ) ) {
			return [ 'content' => $content, 'tool_calls' => $calls, 'raw' => $json, 'usage' => VibeWP_Llm::mark_asked_model( VibeWP_Llm::normalize_usage( $json, $model_used ), $requested_mode ) ];
		}

		// Модель ответила текстом — разбираем текстовый протокол тем же парсером, что и direct.
		$parsed = VibeWP_Protocol::parse( $content );
		foreach ( $parsed['tool_calls'] as $i => $c ) {
			$parsed['tool_calls'][ $i ]['id'] = 'call_text_' . $i . '_' . wp_generate_password( 6, false, false );
		}
		return [ 'content' => $parsed['content'], 'tool_calls' => $parsed['tool_calls'], 'raw' => $json, 'usage' => VibeWP_Llm::mark_asked_model( VibeWP_Llm::normalize_usage( $json, $model_used ), $requested_mode ) ];
	}
}
