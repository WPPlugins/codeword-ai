<?php
/**
 * VibeWP_Llm_HttpClient — общий HTTP-слой транспорта (Фаза 3, п.16).
 *
 * Единственное, что отличает direct от proxy на уровне сети: URL, заголовки и количество
 * попыток. Ретраи одинаковые: переходящие сетевые сбои (DNS/соединение/таймаут) и
 * 429/5xx от отдалённой стороны лечатся повтором, 4xx — нет.
 *
 * Класс намеренно не знает ни про OpenRouter, ни про прокси: он возвращает сырой
 * результат (код ответа, текст, декодированный JSON, сетевую ошибку), а уже транспорт
 * решает, в какое сообщение WP_Error его превратить.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Llm_HttpClient {

	/** Переходящие сетевые сбои — их имеет смысл повторять быстрее и мягче. */
	const TRANSIENT_PATTERN = '/resolv|could not resolve|timed out|connection|temporar|cURL error (6|7|28|35|52|56)/i';

	/**
	 * Обрыв уже установленного соединения: сокет закрыт, HTTP-ответ не получен
	 * (cURL 55/56, «unexpected eof», broken pipe, reset by peer).
	 *
	 * Это НЕ «сервер упал». Замеры на живом гейтвее: то же тело, отправленное
	 * другой дорогой, проходит целиком, а на LAN-пути поток обрывается за ~0.03 с
	 * и порог дрейфует (от 30 КБ до 3 КБ). В дампе на сервере видно причину: сегменты
	 * одного TCP-потока приходят с двух source-IP (роутер отдаёт их то напрямую, то
	 * через себя), ядро отвечает RST на «чужой» источник — чем крупнее тело, тем
	 * вернее хоть один сегмент попадёт на второй путь. Ретраи не помогают: новая
	 * попытка идёт тем же маршрутом, поэтому для обрыва остаётся одна попытка.
	 */
	const ABORT_PATTERN = '/cURL error (55|56)|unexpected eof|broken pipe|SSL_read|SSL_write|Connection reset by peer/i';

	/**
	 * Сетевая ошибка без адреса сервера: сырой текст cURL содержит хост («Could not
	 * resolve host: …») или IP, а пользователю адрес нашего сервера не показываем —
	 * называем его просто сервером. Паттерны TRANSIENT/ABORT выше работают по сырому
	 * тексту ДО этой редакции, поэтому классификация сбоя не меняется.
	 */
	public static function redact_network_error( string $raw ): string {
		$word = class_exists( 'VibeWP_I18n' ) ? VibeWP_I18n::t( 'svc.serverWord' ) : 'server';
		$out  = $raw;
		$host = (string) ( wp_parse_url( class_exists( 'VibeWP_Config' ) ? VibeWP_Config::proxy_url() : '', PHP_URL_HOST ) ?: '' );
		if ( '' !== $host ) {
			$out = str_ireplace( $host, $word, $out );
		}
		// Любые IP (вдруг путь пошёл через другой адрес) и хвостовой порт после них.
		// IPv6-паттерн требует минимум одну hex-группу и 5+ двоеточий, чтобы не
		// цеплять время вида 18:56:54 в тексте ошибки.
		$out = preg_replace( '/\b\d{1,3}(?:\.\d{1,3}){3}(?::\d+)?\b/', $word, $out );
		$out = preg_replace( '/(?<![0-9a-f:])(?:[0-9a-f]{1,4}:){5,7}[0-9a-f]{0,4}(?::\d+)?(?![0-9a-f:])/i', $word, $out );
		$out = preg_replace( '/(?<![0-9a-f:])(?:[0-9a-f]{1,4}:){1,6}:[0-9a-f]{0,4}(?::\d+)?(?![0-9a-f:])/i', $word, $out );
		return (string) $out;
	}

	/**
	 * POST JSON с ретраями.
	 *
	 * @param string $url      Абсолютный URL эндпоинта.
	 * @param array  $body     Тело запроса (будет закодировано в JSON, unicode не экранируется).
	 * @param array  $headers  Полный набор заголовков (транспорт сам добавляет Authorization).
	 * @param int    $timeout  Таймаут одной попытки, сек.
	 * @param int    $attempts Максимум попыток (1 = без ретраев).
	 * @return array{text:string, json:?array, code:int, attempts:int, network_error:string, transient:bool,
	 *               aborted:bool, body_bytes:int}
	 *               code = 0, если ни один HTTP-ответ не получен (сетевая ошибка).
	 *               body_bytes — сколько байт мы отправили: нужно, чтобы в ошибке назвать
	 *               пользователю объём запроса (обрыв зависит от него).
	 */
	public static function post( string $url, array $body, array $headers, int $timeout, int $attempts = 3 ): array {
		$args = [
			'timeout'    => $timeout,
			'headers'    => $headers,
			'body'       => wp_json_encode( $body, JSON_UNESCAPED_UNICODE ),
			// LAN-разработчик может выключить SAN-валидацию через config.php (see Config::http_sslverify).
			'sslverify'  => class_exists( 'VibeWP_Config' ) ? VibeWP_Config::http_sslverify() : true,
		];

		$result = [
			'text'          => '',
			'json'          => null,
			'code'          => 0,
			'attempts'      => 0,
			'network_error' => '',
			'transient'     => false,
			'aborted'       => false,
			'body_bytes'    => strlen( (string) $args['body'] ),
		];

		$attempts = max( 1, $attempts );
		for ( $attempt = 1; $attempt <= $attempts; $attempt++ ) {
			$result['attempts'] = $attempt;
			$resp               = wp_remote_post( $url, $args );

			if ( is_wp_error( $resp ) ) {
				$raw                     = $resp->get_error_message();
				$result['network_error'] = (string) $raw;
				$result['aborted']       = (bool) preg_match( self::ABORT_PATTERN, $raw );
				// Обрыв — частный случай «сетевого» текста, но повторять его бесполезно:
				// transient остаётся false, чтобы транспорт не обещал «просто повторите».
				$result['transient']     = ! $result['aborted'] && (bool) preg_match( self::TRANSIENT_PATTERN, $raw );
				$result['network_error'] = self::redact_network_error( (string) $raw );
				if ( $result['aborted'] ) {
					return $result;
				}
				if ( $attempt < $attempts ) {
					sleep( $result['transient'] ? $attempt : 2 * $attempt );
					continue;
				}
				return $result;
			}

			$result['code'] = (int) wp_remote_retrieve_response_code( $resp );
			$result['text'] = (string) wp_remote_retrieve_body( $resp );
			$decoded        = json_decode( $result['text'], true );
			$result['json'] = is_array( $decoded ) ? $decoded : null;

			// Повторяем только при 429 (rate-limit) / 5xx.
			$is_retryable = ( 429 === $result['code'] ) || ( $result['code'] >= 500 && $result['code'] < 600 );
			if ( $result['code'] >= 400 && $is_retryable && $attempt < $attempts ) {
				sleep( 2 * $attempt );
				continue;
			}
			break;
		}

		return $result;
	}

	/** Заголовок Bearer по токену/ключу (пустая строка = заголовок не отдаётся). */
	public static function bearer( string $token ): string {
		return 'Bearer ' . $token;
	}

	/**
	 * GET без ретраев — для опроса состояния (/api/config).
	 *
	 * Возвращает тот же набор ключей, что и post(), только body_bytes = 0: тело у GET
	 * пустое, а транспорт ниже полагается на единую форму результата.
	 *
	 * @return array{text:string, json:?array, code:int, attempts:int, network_error:string, transient:bool,
	 *               aborted:bool, body_bytes:int}
	 */
	public static function get( string $url, array $headers, int $timeout ): array {
		$args = [
			'timeout'   => $timeout,
			'headers'   => $headers,
			'sslverify' => class_exists( 'VibeWP_Config' ) ? VibeWP_Config::http_sslverify() : true,
		];

		$result = [
			'text'          => '',
			'json'          => null,
			'code'          => 0,
			'attempts'      => 1,
			'network_error' => '',
			'transient'     => false,
			'aborted'       => false,
			'body_bytes'    => 0,
		];

		$resp = wp_remote_get( $url, $args );
		if ( is_wp_error( $resp ) ) {
			$raw                     = $resp->get_error_message();
			$result['network_error'] = (string) $raw;
			$result['aborted']       = (bool) preg_match( self::ABORT_PATTERN, $raw );
			$result['transient']     = ! $result['aborted'] && (bool) preg_match( self::TRANSIENT_PATTERN, $raw );
			$result['network_error'] = self::redact_network_error( (string) $raw );
			return $result;
		}
		$result['code']   = (int) wp_remote_retrieve_response_code( $resp );
		$result['text']   = (string) wp_remote_retrieve_body( $resp );
		$decoded          = json_decode( $result['text'], true );
		$result['json']   = is_array( $decoded ) ? $decoded : null;
		return $result;
	}

	/**
	 * Сообщение об ошибке от отдалённой стороны: текст ошибки провайдера + подсказка
	 * (safe-модерация / перекос пула). Формат совпадает с прежним прямым вызовом.
	 *
	 * @param string $label Имя сервиса для префикса сообщения (уже переведённый шаблон '%s').
	 */
	public static function api_error( ?array $json, string $text, int $code, string $label ): \WP_Error {
		$msg  = (string) ( $json['error']['message'] ?? ( '' !== $text ? $text : 'HTTP ' . $code ) );
		$hint = '';
		if ( stripos( $msg, 'safety' ) !== false || stripos( $msg, 'moderation' ) !== false ) {
			$hint = VibeWP_I18n::t( 'svc.hintSafety' );
		} elseif ( 429 === $code || stripos( $msg, 'rate-limit' ) !== false || stripos( $msg, 'Provider returned error' ) !== false ) {
			$hint = VibeWP_I18n::t( 'svc.hintRateLimit' );
		}
		return new WP_Error( 'api', VibeWP_I18n::t( $label, [ $msg . $hint ] ) );
	}
}
