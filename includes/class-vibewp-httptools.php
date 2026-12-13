<?php
/**
 * HTTP-инструменты VibeWP: page_check, page_snapshot, health_check.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-vibewp-toolshelpers.php';

class VibeWP_HttpTools {

	/** Максимум собственных редиректов, которые мы проходим за один запрос. */
	const SELF_HTTP_MAX_HOPS = 3;

	use VibeWP_Tools_Helpers;

	public function __construct() {
		$this->init_paths();
	}

	/**
	 * Общий HTTP-запрос к собственному сайту. Канонический редирект WordPress сравнивает
	 * Host с home_url, поэтому заголовок Host обязан отдавать полный authority (хост + порт)
	 * — иначе вместо страницы получаем пустой 301-ответ (инцидент чата №7 на WSL-стенде).
	 *
	 * @return array{ok:bool,status?:int,body?:string,headers?:array,requested?:string,tried?:array,error?:string}
	 */
	private function fetch_site_page( string $path, string $method = 'GET', array $fields = [], string $cookies = '' ): array {
		if ( '' === $path ) {
			$path = '/';
		}
		if ( '/' !== $path[0] ) {
			$path = '/' . $path;
		}
		$home      = wp_parse_url( home_url( '/' ) );
		$host      = $home['host'] ?? '';
		$home_port = isset( $home['port'] ) ? (int) $home['port'] : null;
		if ( ! $host ) {
			return [ 'ok' => false, 'error' => 'Не удалось определить хост сайта' ];
		}
		$authority = $host . ( $home_port ? ':' . $home_port : '' );

		// Хосты, которые считаем «этим же сайтом": home_url и все кандидатные базы.
		// Нужны для реанкора редиректов (см. reanchor_to_base).
		$bases      = $this->self_http_bases();
		$site_hosts = [ strtolower( $host ) => true ];
		foreach ( $bases as $b ) {
			$bh = wp_parse_url( $b, PHP_URL_HOST );
			if ( $bh ) {
				$site_hosts[ strtolower( $bh ) ] = true;
			}
		}

		$tried    = [];
		$last_err = '';
		$last_code = '';
		foreach ( $bases as $base ) {
			$current = rtrim( $base, '/' ) . $path;
			$hops    = 0;

			while ( $hops <= self::SELF_HTTP_MAX_HOPS ) {
				if ( in_array( $current, $tried, true ) ) {
					$last_err = 'Страница зацикливается на собственном редиректе (канонический redirect loop).';
					$last_code = 'self_http_redirect_loop';
					break;
				}
				$tried[] = $current;

				$req = [
					'timeout'     => 20,
					'redirection' => 0, // редиректы проходим сами, чтобы остаться на этом же base
					'sslverify'   => $this->should_verify_ssl( $current, $authority ),
					'headers'     => [
						'Host'       => $authority,
						'User-Agent' => 'VibeWP-Agent/0.1',
					],
				];
				if ( $cookies ) {
					$req['headers']['Cookie'] = $cookies;
				}
				if ( 'POST' === $method ) {
					$req['body'] = $fields;
				}

				$resp = ( 'POST' === $method ) ? wp_remote_post( $current, $req ) : wp_remote_get( $current, $req );
				if ( is_wp_error( $resp ) ) {
					$last_err  = $resp->get_error_message();
					$last_code = '';
					break; // base недоступен — пробуем следующий
				}

				$hdr = $this->headers_map( $resp );
				$st  = (int) wp_remote_retrieve_response_code( $resp );

				if ( $st >= 300 && $st < 400 && ! empty( $hdr['location'] ) ) {
					$next = $this->absolutize( (string) $hdr['location'], $current );
					if ( '' === $next ) {
						break;
					}
					// Реанкор: канонический редирект WordPress отдаёт абсолютный Location
					// с хостом и портом home_url (например localhost:8081), а изнутри
					// контейнера этот порт недоступен — слепое следование уводило с базы на
					// мёртвый адрес, каждая база гибла одинаково, и последней ошибкой
					// оказывался cURL error 172.17.0.1 (инцидент чата #402: 9 провалов
					// page_check при живом работающем 127.0.0.1:80). Тот же сайт — тот же
					// путь и запрос, но хост/порт остаются текущей базы.
					if ( ! isset( $site_hosts[ strtolower( (string) wp_parse_url( $next, PHP_URL_HOST ) ) ] ) ) return [ 'ok' => false, 'code' => 'self_http_external_redirect', 'error' => 'The target redirects outside this site; it cannot verify a local change.' ];
					$next = $this->reanchor_to_base( $next, $base, $site_hosts );
					if ( $this->same_target( $next, $current ) ) {
						$last_err  = 'Страница зацикливается на собственном редиректе (канонический redirect loop).';
						$last_code = 'self_http_redirect_loop';
						break;
					}
					$current = $next;
					$hops++;
					continue;
				}

				return [
					'ok'        => true,
					'status'    => $st,
					'body'      => (string) wp_remote_retrieve_body( $resp ),
					'headers'   => $hdr,
					'requested' => $current,
				];
			}
		}

		$out = [ 'ok' => false, 'error' => 'Сайт не ответил: ' . $last_err, 'tried' => $tried ];
		if ( '' !== $last_code ) {
			$out['code'] = $last_code;
		}
		return $out;
	}

	/**
	 * Абсолютный URL этого же сайта, достижимый ИЗ ЕГО ЖЕ окружения.
	 *
	 * `home_url()` возвращает хост:порт проброса (например `localhost:8095`), который
	 * изнутри контейнера не слушается: проверочный код, который модель пишет сама в
	 * `wp_exec` (`wp_remote_get( home_url( '/?lang=ru' ) )`), падал с «cURL error 7», пока
	 * `page_check` в эту же секунду отдавал 200 (ручной тест 8095, чат Pro №1). Поэтому
	 * первая живая база берётся из того же списка, что и у HTTP-инструментов.
	 */
	public static function self_url( string $path = '/' ): string {
		$bases = ( new self() )->self_http_bases();
		$base  = isset( $bases[0] ) ? (string) $bases[0] : rtrim( (string) home_url( '/' ), '/' );
		$path  = trim( $path );
		if ( '' === $path ) {
			return $base . '/';
		}
		if ( preg_match( '~^https?://~i', $path ) ) {
			// Модель могла передать полный URL — оставляем от него путь и запрос.
			$part = (string) wp_parse_url( $path, PHP_URL_PATH );
			$query = (string) wp_parse_url( $path, PHP_URL_QUERY );
			$path  = ( '' !== $part ? $part : '/' ) . ( '' !== $query ? '?' . $query : '' );
		}
		return $base . '/' . ltrim( $path, '/' );
	}

	/**
	 * Список баз, с которых сайт опрашивает сам себя, в порядке предпочтения.
	 *
	 * Порядок важен: стенды в Docker резолвят home_url (`http://localhost:8081`) наружу
	 * через проброс портов хоста, и этот путь живёт только пока работает прокси портов
	 * Docker Desktop — во время инцидента чата №7 он был мёртв, и агент 30 минут получал
	 * «connection refused». Поэтому сначала идём на внутренний порт контейнера (он доступен
	 * изнутри всегда), а config-оверрайд имеет приоритет над любыми догадками.
	 *
	 * @return string[]
	 */
	private function self_http_bases(): array {
		$bases  = [];
		$cfg    = VibeWP_Config::self_check_base();
		if ( $cfg ) {
			$bases[] = rtrim( $cfg, '/' );
		}

		// Внутренние порты контейнера. Ловушка стендов Docker: в веб-SAPI $_SERVER['SERVER_PORT']
		// отдаёт порт проброса ХОСТА (8081), а Apache внутри контейнера слушает 80 — и базы,
		// построенные только из SERVER_PORT, оказываются мёртвыми изнутри (инциденты чатов
		// №202–204: «Сайт не ответил: cURL error 7» → дрейф → loop_guard). Поэтому 80
		// добавляется всегда, а SERVER_PORT — лишь как дополнительный кандидат: на нестандартных
		// стендах он может оказаться правильным. Отказ на чужом порту мгновенный (connection
		// refused за ~0 мс), так что лишний кандидат почти ничего не стоит.
		$ports = [ 80 ];
		if ( isset( $_SERVER['SERVER_PORT'] ) && (int) $_SERVER['SERVER_PORT'] > 0 ) {
			$ports[] = (int) $_SERVER['SERVER_PORT'];
		}
		foreach ( array_unique( $ports ) as $internal ) {
			$bases[] = 'http://127.0.0.1:' . $internal;
			$bases[] = 'http://localhost:' . $internal;
		}

		$bases[] = rtrim( home_url( '/' ), '/' );

		// Мост Docker: адрес шлюза по умолчанию, а не жёстко зашитый 172.17.0.1 —
		// на стендах сети получают 172.18/172.19, и прошлый адрес был мёртвым.
		foreach ( [ $this->docker_bridge_gateway(), '172.17.0.1' ] as $gw ) {
			if ( $gw ) {
				$bases[] = 'https://' . $gw;
				$bases[] = 'http://' . $gw;
			}
		}

		$out = [];
		foreach ( $bases as $b ) {
			$b = rtrim( $b, '/' );
			if ( $b && ! in_array( $b, $out, true ) ) {
				$out[] = $b;
			}
		}
		return $out;
	}

	/** Шлюз сети контейнера из таблицы маршрутов; '' если определить не удалось. */
	private function docker_bridge_gateway(): string {
		static $cached = null;
		if ( null !== $cached ) {
			return $cached;
		}
		$cached = '';
		$route  = @file_get_contents( '/proc/net/route' );
		if ( $route ) {
			foreach ( preg_split( '/\R/', trim( $route ) ) ?: [] as $line ) {
				$p = preg_split( '/\s+/', $line );
				if ( count( $p ) >= 3 && '00000000' === $p[1] ) {
					// В таблице маршрутов адрес лежит little-endian hexadecimal, поэтому
					// октеты разворачиваются: 010012AC → 1.0.18.172 → 172.18.0.1.
					$ip = long2ip( (int) hexdec( $p[2] ) );
					$ip = implode( '.', array_reverse( explode( '.', $ip ) ) );
					if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
						$cached = $ip;
					}
					break;
				}
			}
		}
		return $cached;
	}

	/** SSL-проверка нужна только когда схема и хост совпадают с home_url. */
	private function should_verify_ssl( string $url, string $authority ): bool {
		$p = wp_parse_url( $url );
		if ( ( $p['scheme'] ?? '' ) !== ( wp_parse_url( home_url( '/' ) )['scheme'] ?? '' ) ) {
			return false;
		}
		$host = $p['host'] ?? '';
		$port = isset( $p['port'] ) ? (int) $p['port'] : null;
		$home = wp_parse_url( home_url( '/' ) );
		if ( $host !== ( $home['host'] ?? '' ) ) {
			return false;
		}
		return ( $port ?: null ) === ( isset( $home['port'] ) ? (int) $home['port'] : null );
	}

	/** Заголовки ответа → плоский массив с нижним регистром. */
	private function headers_map( $resp ): array {
		$hdr = wp_remote_retrieve_headers( $resp );
		if ( is_object( $hdr ) && method_exists( $hdr, 'getAll' ) ) {
			$hdr = (array) $hdr->getAll();
		} elseif ( is_object( $hdr ) && method_exists( $hdr, 'all' ) ) {
			$hdr = (array) $hdr->all();
		}
		$hdr = is_array( $hdr ) ? array_change_key_case( $hdr, CASE_LOWER ) : [];
		/*
		 * Куки и авторизационные заголовки выбрасываются здесь, а не на этапе
		 * формирования ответа инструменту: ответ попадает в историю чата (таблица
		 * сообщений) и уходит во внешний AI-сервис. Заголовок Cookie в эти запросы может
		 * подставить сама модель (параметр cookies — например для проверки формы или
		 * закрытой страницы), поэтому Set-Cookie ответа способен нести живые
		 * wordpress_logged_in_* / wp_login_* значения — письмо wp.org «Improper
		 * handling of authentication cookies» прямо требует их не показывать.
		 * Инструментам нужны только location/content-type/статус: на них выгрузка
		 * кукольных заголовков не влияет.
		 */
		foreach ( [ 'set-cookie', 'cookie', 'authorization', 'proxy-authorization', 'x-wp-nonce' ] as $drop ) {
			unset( $hdr[ $drop ] );
		}
		if ( isset( $hdr['location'] ) && is_array( $hdr['location'] ) ) {
			$hdr['location'] = (string) reset( $hdr['location'] );
		}
		return $hdr;
	}

	/** Относительный Location → абсолютный URL (без разбора протокольных тонкостей). */
	private function absolutize( string $location, string $from ): string {
		$location = trim( $location );
		if ( '' === $location ) {
			return '';
		}
		if ( preg_match( '#^https?://#i', $location ) ) {
			return $location;
		}
		$base = wp_parse_url( $from );
		if ( empty( $base['host'] ) ) {
			return '';
		}
		$scheme = $base['scheme'] ?? 'http';
		$port   = isset( $base['port'] ) ? ':' . $base['port'] : '';
		if ( 0 === strpos( $location, '/' ) ) {
			return $scheme . '://' . $base['host'] . $port . $location;
		}
		$dir = preg_replace( '#/[^/]*$#', '/', $base['path'] ?? '/' );
		return $scheme . '://' . $base['host'] . $port . $dir . $location;
	}

	/**
	 * Реанкор собственного редиректа на текущую базу: если Location ведёт на тот же
	 * сайт (хост из home_url или из кандидатных баз), сохраняем путь и query, но
	 * хост/порт берём текущей базы — иначе канонический 301 на порт home_url (8081)
	 * изнутри контейнера гарантированно мёртв (инцидент чата #402). Внешний редирект
	 * возвращается как есть: за пределы сайта идти можно.
	 *
	 * @param array<string,bool> $site_hosts множество хостов этого сайта (lowercase).
	 */
	private function reanchor_to_base( string $url, string $base, array $site_hosts ): string {
		$p = wp_parse_url( $url );
		$h = isset( $p['host'] ) ? strtolower( $p['host'] ) : '';
		if ( '' === $h || empty( $site_hosts[ $h ] ) ) {
			return $url;
		}
		$b = wp_parse_url( $base );
		if ( empty( $b['host'] ) ) {
			return $url;
		}
		$new = ( $b['scheme'] ?? 'http' ) . '://' . $b['host'] . ( isset( $b['port'] ) ? ':' . $b['port'] : '' ) . ( $p['path'] ?? '/' );
		if ( ! empty( $p['query'] ) ) {
			$new .= '?' . $p['query'];
		}
		return $new;
	}

	/**
	 * Тот же ли это адрес, что уже запрашивали. Петля определяется по точному совпадению
	 * пути: канонический редирект «/sample-page → /sample-page/» — нормальное поведение,
	 * его надо пройти, а засчитывать как зацикливание должно только возврат к тому же URL.
	 */
	private function same_target( string $url, string $from ): bool {
		$p = wp_parse_url( $url );
		$q = wp_parse_url( $from );
		$a = (string) ( $p['path'] ?? '/' );
		$b = (string) ( $q['path'] ?? '/' );
		$qa = (string) ( $p['query'] ?? '' );
		$qb = (string) ( $q['query'] ?? '' );
		return $a === $b && $qa === $qb;
	}

	/** Canonical public target, never the loopback transport address. */
	public static function target_identity( string $path ): string {
		$home = wp_parse_url( home_url( '/' ) );
		$p = wp_parse_url( $path );
		if ( ! is_array( $p ) ) return '';
		if ( isset( $p['host'] ) && ( strtolower( $p['host'] ) !== strtolower( $home['host'] ?? '' ) || (int) ( $p['port'] ?? ( ( $p['scheme'] ?? '' ) === 'https' ? 443 : 80 ) ) !== (int) ( $home['port'] ?? ( ( $home['scheme'] ?? '' ) === 'https' ? 443 : 80 ) ) ) ) return '';
		$target = '/' . ltrim( (string) ( $p['path'] ?? '/' ), '/' );
		$target = rtrim( $target, '/' ) ?: '/';
		return $target . ( ! empty( $p['query'] ) ? '?' . $p['query'] : '' );
	}

	/** Assertions describe DOM facts, never visibility or computed CSS. */
	private function element_evidence( string $body, string $selector, ?string $text, array $attributes, string $mode = 'all' ): array {
		$compiled = $this->compile_selector( $selector );
		if ( $compiled['error'] !== '' ) return $this->unsupported_selector( $selector, $compiled['error'] );
		$prev = libxml_use_internal_errors( true );
		$doc = new DOMDocument();
		$doc->loadHTML( '<!DOCTYPE html><meta charset="utf-8">' . $body, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$xpath = new DOMXPath( $doc );
		$nodes = $xpath->query( $compiled['xpath'] );
		$found = $nodes !== false && $nodes->length > 0;
		$passed = $found;
		$passed_matches = 0;
		$details = $failures = [];
		foreach ( $nodes ?: [] as $index => $node ) {
			if ( ! $node instanceof DOMElement ) { $passed = false; continue; }
			$node_ok = true;
			$detail = [ 'match' => $index + 1, 'attributes' => [] ];
			foreach ( $attributes as $name => $value ) {
				if ( ! is_string( $name ) || ( ! is_scalar( $value ) && $value !== null ) ) { $node_ok = false; continue; }
				$actual = $node->hasAttribute( $name ) ? $node->getAttribute( $name ) : null;
				$attribute_ok = $value === null ? $actual === null : ( is_bool( $value ) ? ( $actual !== null ) === $value : $actual !== null && $actual === (string) $value );
				$node_ok = $node_ok && $attribute_ok;
				if ( count( $detail['attributes'] ) < 12 ) $detail['attributes'][ $name ] = [ 'expected' => is_string( $value ) ? mb_substr( $value, 0, 200 ) : $value, 'actual' => $actual === null ? null : mb_substr( $actual, 0, 200 ), 'satisfied' => $attribute_ok ];
			}
			if ( $text !== null ) {
				$visible_text = '';
				foreach ( $xpath->query( './/text()[not(ancestor::script or ancestor::style or ancestor::template)]', $node ) as $part ) $visible_text .= $part->nodeValue . ' ';
				$visible_text = (string) preg_replace( '/\s+/u', ' ', $visible_text );
				$text_ok = str_contains( $visible_text, $text );
				$node_ok = $node_ok && $text_ok;
				$detail['text'] = [ 'expected' => mb_substr( $text, 0, 200 ), 'actual' => mb_substr( $visible_text, 0, 300 ), 'satisfied' => $text_ok ];
			}
			$detail['satisfied'] = $node_ok;
			if ( $node_ok ) $passed_matches++;
			elseif ( count( $failures ) < 12 ) $failures[] = $detail;
			if ( count( $details ) < 12 ) $details[] = $detail;
			if ( 'any' === $mode ) $passed = $passed || $node_ok;
			else $passed = $passed && $node_ok;
		}
		if ( 'any' === $mode ) $passed = $found && $passed;
		return [ 'ok' => $passed, 'code' => $passed ? 'assertions_passed' : ( $found ? 'assertion_failed' : 'element_not_found' ),
			'element_assertions' => $failures ?: $details, 'assertion_mode' => ( 'any' === $mode ? 'any_matched_element' : 'all_matched_elements' ), 'details_truncated' => $nodes && $nodes->length > 12,
			'evidence' => [ 'kind' => 'dom_assertion', 'selector' => $selector, 'matches' => $nodes ? $nodes->length : 0, 'passed_matches' => $passed_matches, 'satisfied' => $passed, 'visual' => false ] ];
	}

	/**
	 * Ассерты по сырому HTML: contains (обязано присутствовать) и not_contains
	 * (обязано отсутствовать). Возвращают ok/code и детали — вызывающий код
	 * подставляет их в результат. Отсутствие строки больше не выглядит как успех.
	 */
	private function html_assertions( string $body, string $contains, string $not_contains ): array {
		if ( '' === $contains && '' === $not_contains ) {
			return [ 'ok' => true, 'code' => '', 'assertions' => [], 'detail' => [] ];
		}
		$flat    = (string) preg_replace( '/\s+/', ' ', $body );
		$ok      = true;
		$asserts = [];
		$detail  = [];
		foreach ( [ [ 'present', $contains, 'contains' ], [ 'absent', $not_contains, 'not_contains' ] ] as $rule ) {
			[ $expect, $needle, $key ] = $rule;
			if ( '' === $needle ) continue;
			$needle = mb_substr( $needle, 0, 200 );
			$found  = false !== stripos( $body, $needle );
			$hit    = 'present' === $expect ? $found : ! $found;
			$ok     = $ok && $hit;
			$asserts[] = [ 'needle' => $needle, 'expect' => $expect, 'found' => $found, 'satisfied' => $hit ];
			$detail[ $key ] = [ 'needle' => $needle, 'found' => $found ];
			if ( $found ) {
				$detail[ $key ]['snippet'] = mb_substr( $flat, max( 0, (int) stripos( $flat, $needle ) - 120 ), 320 );
			}
		}
		return [ 'ok' => $ok, 'code' => $ok ? 'assertions_passed' : 'contains_mismatch', 'assertions' => $asserts, 'detail' => $detail ];
	}

	/**
	 * Developer eyes: привилегированно отрендерить непубличную цель
	 * (draft/pending/private), которую текущий пользователь может редактировать.
	 * Анонимный self-HTTP её не видит (404), но редактор — да. Рендер идёт через
	 * те же the_content-фильтры, что видит залогиненный редактор, БЕЗ ослабления
	 * KSES: мы лишь читаем сохранённую запись от имени привилегированного вызова.
	 *
	 * @return array{ok:true,status:int,body:string,headers:array,requested:string,view:string}|null
	 */
	private function developer_preview( string $path ): ?array {
		$post_id = $this->resolve_preview_post_id( $path );
		if ( $post_id <= 0 ) {
			return null;
		}
		$post = get_post( $post_id );
		if ( ! $post || 'publish' === $post->post_status ) {
			return null; // публичное и так видно анонимно — это не наш случай
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return null;
		}
		$html = $this->render_post_preview_html( $post );
		if ( '' === $html ) {
			return null;
		}
		return [
			'ok'        => true,
			'status'    => 200,
			'body'      => $html,
			'headers'   => [],
			'requested' => $path,
			'view'      => 'developer',
		];
	}

	/** Разобрать id записи из пути /?page_id=N, /?p=N, по слагу или главной страницы. */
	private function resolve_preview_post_id( string $path ): int {
		$query = wp_parse_url( $path, PHP_URL_QUERY );
		if ( $query ) {
			parse_str( (string) $query, $qp );
			if ( ! empty( $qp['page_id'] ) ) {
				return (int) $qp['page_id'];
			}
			if ( ! empty( $qp['p'] ) ) {
				return (int) $qp['p'];
			}
		}
		$slug = trim( (string) wp_parse_url( $path, PHP_URL_PATH ), '/' );
		if ( '' === $slug ) {
			$front = (int) get_option( 'page_on_front' );
			return ( 'page' === get_option( 'show_on_front' ) && $front ) ? $front : 0;
		}
		// /?slug&preview=true → слаг может сидеть в query как page_id; тут — обычный путь.
		$post = get_page_by_path( $slug );
		if ( ! $post ) {
			// Черновики не отдаются по слагу в get_page_by_path для публичного статуса —
			// ищем любую запись этого слага (любой статус).
			global $wpdb;
			$found = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_status <> 'trash' ORDER BY post_status = 'publish' DESC, ID DESC LIMIT 1", $slug ) );
			return $found ? (int) $found : 0;
		}
		return (int) $post->ID;
	}

	/**
	 * Отрендерить сохранённый контент записи так, как его видит редактор.
	 * do_blocks + the_content применяют реальные фильтры текущего пользователя;
	 * это НЕ обход KSES — запись уже sanitizирована при сохранении.
	 */
	private function render_post_preview_html( $post ): string {
		$content = (string) $post->post_content;
		$prev_post = $GLOBALS['post'] ?? null;
		$GLOBALS['post'] = $post;
		setup_postdata( $post );
		if ( function_exists( 'has_blocks' ) && has_blocks( $content ) ) {
			$content = do_blocks( $content );
		}
		$content = apply_filters( 'the_content', $content );
		wp_reset_postdata();
		if ( null === $prev_post ) {
			unset( $GLOBALS['post'] );
		} else {
			$GLOBALS['post'] = $prev_post;
		}
		$title = get_the_title( $post );
		return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . esc_html( $title )
			. '</title></head><body class="vw-developer-preview"><h1 class="wp-block-heading">' . esc_html( $title )
			. '</h1><div class="entry-content">' . $content . '</div></body></html>';
	}

	/**
	 * page_check: реальный HTTP-запрос к сайту через хост-гейтвей.
	 */
	/**
	 * Рабочий адрес записи, когда постоянные ссылки выключены, а модель попросила ЧПУ-путь.
	 *
	 * Ручной приём 8091 (чат №3): 14 из 35 page_check упали на /menu/, /contacts/ и их
	 * англоязычных парах, потому что на сайте `permalink_structure` пуст. Модель сама
	 * обнаружила это посреди прогона и переключилась на /?page_id=N, но ссылки в контент
	 * оставило ЧПУ-ными — переключатель языков привёл в 404. Совет без адреса стоил
	 * нескольких обращений, поэтому отдаём адрес сразу.
	 */
	private static function plain_permalink_alternative( string $path ): string {
		if ( '' !== (string) get_option( 'permalink_structure' ) ) {
			return ''; // ЧПУ работают: 404 — настоящая проблема пути, подсказка не нужна
		}
		$slug = trim( (string) wp_parse_url( $path, PHP_URL_PATH ), '/' );
		if ( '' === $slug ) {
			return '';
		}
		$types = array_values( array_diff( (array) get_post_types( [ 'public' => true ], 'names' ), [ 'attachment', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_global_styles', 'wp_block' ] ) );
		if ( ! $types ) {
			return '';
		}
		$post = get_page_by_path( $slug, OBJECT, $types );
		if ( ! $post instanceof WP_Post ) {
			$parts = explode( '/', $slug );
			$post  = get_page_by_path( (string) end( $parts ), OBJECT, $types );
		}
		if ( ! $post instanceof WP_Post ) {
			return '';
		}
		$type = (string) $post->post_type;
		return 'page' === $type ? '/?page_id=' . (int) $post->ID : '/?post_type=' . $type . '&p=' . (int) $post->ID;
	}

	public function page_check( array $args ): array {
		$path = (string) ( $args['path'] ?? '/' );
		if ( '' === $path ) {
			$path = '/';
		}
		if ( '/' !== $path[0] ) {
			$path = '/' . $path;
		}
		$method   = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$method   = 'POST' === $method ? 'POST' : 'GET';
		$fields   = is_array( $args['fields'] ?? null ) ? (array) $args['fields'] : [];
		$cookies  = (string) ( $args['cookies'] ?? '' );
		$contains = (string) ( $args['contains'] ?? '' );
		$not_contains = (string) ( $args['not_contains'] ?? '' );
		$selector = trim( (string) ( $args['selector'] ?? '' ) );
		// Режим ассерта: 'all' (исторический, обязан выполняться на каждом совпадении
		// селектора) или 'any' — достаточно одного подходящего элемента. Без 'any'
		// модель, проверяющая «на странице есть заголовок X», ловит assertion_failed на
		// первом же постороннем совпадении и жжёт шаги на гадании (ручной приём 8095).
		$assert_mode = strtolower( trim( (string) ( $args['match'] ?? 'all' ) ) );
		if ( ! in_array( $assert_mode, array( 'all', 'any' ), true ) ) {
			$assert_mode = 'all';
		}
		if ( $selector === '' && ( isset( $args['expected_text'] ) || isset( $args['expected_attributes'] ) ) ) return [ 'ok' => false, 'code' => 'selector_required', 'error' => 'DOM assertions require a selector.' ];

		$home = wp_parse_url( home_url( '/' ) );
		$host = $home['host'] ?? '';
		if ( ! $host ) {
			return [ 'ok' => false, 'error' => 'Не удалось определить хост сайта' ];
		}

		$fetched = $this->fetch_site_page( $path, $method, $fields, $cookies );
		if ( empty( $fetched['ok'] ) ) {
			return $fetched;
		}
		// Developer eyes: непубличная цель отдаёт 404 анониму, но видна редактору —
		// рендерим её привилегированно, чтобы черновик можно было проверить заранее.
		if ( (int) ( $fetched['status'] ?? 0 ) >= 400 ) {
			$preview = $this->developer_preview( $path );
			if ( $preview ) {
				$fetched = $preview;
			}
		}
		// 4xx/5xx — не страница, а заглушка ошибки: ассерты по ней бессмысленны и
		// давали абсурд «ok=false, code=assertions_passed» (чат #6). Отказываем
		// явно, как page_snapshot, и ведём модель к чтению полей через get_post.
		if ( (int) ( $fetched['status'] ?? 0 ) >= 400 ) {
			$out = [
				'ok'         => false,
				'code'       => 'http_error_status',
				'status'     => (int) $fetched['status'],
				'path'       => self::target_identity( $path ),
				'requested'  => $fetched['requested'] ?? $path,
				'error'      => 'Страница ' . $path . ' отдаёт статус ' . (int) $fetched['status'] . ' — проверять по ней нечего.',
				'next_action' => 'Для аудита хранимых полей (title/excerpt/status) читай данные через wp_action get_post/list_posts, а не через HTTP. При отключённых постоянных ссылках страницы открываются по /?page_id=N, а не по ЧПУ-адресу.',
			];
			// 404 на ЧПУ-адресе при пустом permalink_structure — это не отсутствующая страница,
			// а формат адреса: отдаём рабочий путь сразу, иначе модель жжёт бюджет на угадывание.
			if ( 404 === (int) $fetched['status'] ) {
				$alt = self::plain_permalink_alternative( $path );
				if ( '' !== $alt ) {
					$out['alt_path']     = $alt;
					$out['permalink_mode'] = 'plain';
					$out['next_action']  = 'Постоянные ссылки на этом сайте выключены: запись живёт по ' . $alt . ', а не по ' . $path . '. Проверяй её по этому адресу, а ссылки в контент и в меню строй через get_permalink — иначе пользователь упрётся в 404.';
				}
			}
			return $out;
		}
		$body    = (string) $fetched['body'];
		$headers = $fetched['headers'];

		$effective = wp_parse_url( (string) $fetched['requested'] );
		$effective_path = ( $effective['path'] ?? '/' ) . ( ! empty( $effective['query'] ) ? '?' . $effective['query'] : '' );
		$out = [
			'ok'          => true,
			'path'        => self::target_identity( $effective_path ),
			'url'         => ( $home['scheme'] ?? 'http' ) . '://' . $host . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . $effective_path,
			'evidence'    => [ 'kind' => 'http', 'requested_target' => self::target_identity( $path ), 'target' => self::target_identity( $effective_path ), 'visual' => false ],
			'method'      => $method,
			'requested'   => $fetched['requested'],
			'site_host'   => $host,
			'status'      => (int) $fetched['status'],
			'redirect'    => ( $fetched['status'] >= 300 && $fetched['status'] < 400 ),
			'location'    => isset( $headers['location'] ) ? $headers['location'] : null,
			'body_length' => strlen( $body ),
			'php_fatal'   => (bool) preg_match( '/There has been a critical error on this website|<b>(Fatal|Parse) error/i', $body ),
			'body_excerpt' => mb_substr( $body, 0, 2000 ),
		];
		if ( ! empty( $fetched['view'] ) ) {
			$out['view']             = $fetched['view'];
			$out['evidence']['view'] = $fetched['view'];
			if ( 'developer' === $fetched['view'] ) {
				$out['view_note'] = 'Проверено «глазами разработчика»: запись ещё не опубликована и анонимному посетителю не видна. Это промежуточная, а не финальная проверка. В конце предложи пользователю: опубликовать/сделать главной → тогда можно проверить как обычный посетитель.';
			}
		}

		// Set-Cookie из ответа инструменту НЕ отдаётся никогда: он вырезан в
		// headers_map(), потому что может содержать живые куки авторизации сайта,
		// а результат инструмента сохраняется в чат и уходит во внешний сервис.

		// Ассерты по сырому HTML. ok ОБЯЗАН отражать их результат: раньше contains
		// возвращал ok=true даже когда строки не было, и модель рапортовала
		// «все проверки пройдены» (чат 1540, #7931–#7936).
		$html_assert = $this->html_assertions( $body, $contains, $not_contains );
		$assert_ok   = $html_assert['ok'];
		$assert_code = $html_assert['code'];
		$asserts     = $html_assert['assertions'];
		if ( $asserts ) {
			$out['evidence']['kind'] = 'raw_html_presence';
			$out['evidence']['satisfied'] = $assert_ok;
			$out['assertions'] = $asserts;
			foreach ( $html_assert['detail'] as $key => $value ) {
				$out[ $key ] = $value;
			}
		}

		if ( $selector !== '' ) {
			$checked = $this->element_evidence( $body, $selector, isset( $args['expected_text'] ) ? (string) $args['expected_text'] : null, (array) ( $args['expected_attributes'] ?? [] ), $assert_mode );
			$out['evidence'] = array_merge( $out['evidence'], $checked['evidence'] ?? [] );
			$out['element_assertions'] = $checked['element_assertions'] ?? [];
			$out['assertion_mode'] = $checked['assertion_mode'] ?? 'all_matched_elements';
			$out['details_truncated'] = ! empty( $checked['details_truncated'] );
			$assert_ok = $assert_ok && ! empty( $checked['ok'] );
			if ( ! empty( $checked['ok'] ) ) {
				$assert_code = $assert_code ?: (string) ( $checked['code'] ?? '' );
			} else {
				$assert_code = (string) ( $checked['code'] ?? 'assertion_failed' );
				if ( isset( $checked['error'] ) ) $out['error'] = $checked['error'];
				// Подсказка отказа обязана доходить до модели: раньше page_check
				// копировал только error, и «что поддержано и чем заменить» терялось —
				// агент повторял тот же селектор шаг за шагом (ручной тест 8095).
				if ( isset( $checked['next_action'] ) ) $out['next_action'] = (string) $checked['next_action'];
			}
		}

		if ( $asserts || $selector !== '' ) {
			$out['evidence']['satisfied'] = $assert_ok;
			$out['ok'] = $assert_ok && $out['status'] >= 200 && $out['status'] < 300 && ! $out['php_fatal'];
			$out['code'] = $assert_code ?: ( $out['ok'] ? 'assertions_passed' : 'assertion_failed' );
			if ( ! $out['ok'] && empty( $out['error'] ) ) {
				$out['error'] = $selector !== ''
					? 'Page verification failed. See status/php_fatal, assertions and element_assertions. DOM expectations apply to every selected element; attribute strings require exact equality, including class lists.'
					: 'Ассерт по HTML не сошёлся: смотри assertions/contains — чего именно нет или что осталось.';
				$out['next_action'] = 'Не считай проверку пройденной. Перечитай реальный источник (fs_read/wp_action get_post), сверь байты и повтори ассерт; raw HTML не доказывает внешний вид.';
				// Если цель — «хотя бы один такой элемент есть», строгий all её не доказывает.
				if ( $selector !== '' && 'any' !== $assert_mode && (int) ( $out['evidence']['matches'] ?? 0 ) > 1 ) {
					$out['next_action'] .= ' Совпадений селектора ' . (int) $out['evidence']['matches'] . ' и all требует ассерта на каждом: либо сузь селектор до одного элемента, либо повтори с match:"any".';
				}
			}
		}
		$forms = $this->extract_forms( $body );
		if ( $forms ) {
			$out['forms'] = $forms;
		}
		if ( 'POST' === $method && $fields ) {
			$out['posted'] = array_keys( $fields );
		}
		return $out;
	}

	/**
	 * 10b: безопасный read-only снимок отрендеренной страницы.
	 */
	public function page_snapshot( array $args ): array {
		$path     = (string) ( $args['path'] ?? '/' );
		$selector = trim( (string) ( $args['selector'] ?? '' ) );
		if ( '' === $selector ) {
			return $this->tool_error(
				'invalid_selector',
				'Не указан selector — снимок делается для конкретного элемента.',
				'Передай selector: #id, .class, tag, tag[attr="значение"], цепочку вида ".hero img" или список ".a, .b".'
			);
		}
		$compiled = $this->compile_selector( $selector );
		if ( '' !== $compiled['error'] ) {
			return $this->unsupported_selector( $selector, $compiled['error'] );
		}

		$fetched = $this->fetch_site_page( $path, 'GET' );
		if ( empty( $fetched['ok'] ) ) {
			return $fetched;
		}
		// Developer eyes: снимок черновика возможен от имени редактора, а не анонима.
		if ( (int) ( $fetched['status'] ?? 0 ) >= 400 ) {
			$preview = $this->developer_preview( $path );
			if ( $preview ) {
				$fetched = $preview;
			}
		}
		$body   = (string) $fetched['body'];
		$status = (int) $fetched['status'];

		// 4xx/5xx — это не вид страницы: страница ошибок (404 у FSE-тем — `<h1>Not Found</h1>`)
		// не должна разблокировать гейт «снимок до правки» и не может служить доказательством
		// визуального результата.
		if ( $status >= 400 ) {
			$err = $this->tool_error(
				'http_error_status',
				'Страница ' . $path . ' отдаёт статус ' . $status . ' — снимать с неё нечего.',
				'Уточни путь: при пустых постоянных ссылках (permalink_structure) страницы открываются по /?page_id=N, а не по ЧПУ-адресу. Проверь путь через page_check и повтори снимок.'
			);
			if ( 404 === $status ) {
				$alt = self::plain_permalink_alternative( $path );
				if ( '' !== $alt ) {
					$err['alt_path']     = $alt;
					$err['permalink_mode'] = 'plain';
					$err['next_action']  = 'Постоянные ссылки выключены: запись доступна по ' . $alt . '. Снимок делай с этого адреса, а ссылки на сайте строй через get_permalink.';
				}
			}
			return $err;
		}

		$prev = libxml_use_internal_errors( true );
		$doc  = new DOMDocument();
		$doc->loadHTML( '<!DOCTYPE html><meta charset="utf-8">' . $body );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		$xpath   = new DOMXPath( $doc );
		$matches = $xpath->query( $compiled['xpath'] );
		if ( false === $matches ) {
			// Комплятор в принципе не должен такое выдавать, но XPath-ошибка — это
			// не «элемента нет»: иначе модель получила бы ложный element_not_found.
			return $this->unsupported_selector( $selector, 'скомпилированный XPath отклонён парсером HTML' );
		}
		if ( 0 === $matches->length ) {
			return $this->tool_error(
				'element_not_found',
				'Элемент ' . $selector . ' не найден в итоговом HTML страницы ' . $path . ' (status ' . $status . ').',
				'Проверь селектор по фактическим классам или найди текст через page_check contains, затем повтори снимок.'
			);
		}
		$node = $matches->item( 0 );

		$inner     = $node->ownerDocument->saveHTML( $node );
		$max_inner = 4000;
		$truncated = strlen( $inner ) > $max_inner;
		if ( $truncated ) {
			$inner = substr( $inner, 0, $max_inner );
		}

		$classes = [];
		foreach ( $xpath->query( './/@class', $node ) as $attr ) {
			foreach ( preg_split( '/\s+/', trim( (string) $attr->nodeValue ) ) ?: [] as $c ) {
				if ( '' !== $c && ! in_array( $c, $classes, true ) ) {
					$classes[] = $c;
				}
			}
		}

		$parent = $node->parentNode;
		while ( $parent && XML_ELEMENT_NODE !== $parent->nodeType ) {
			$parent = $parent->parentNode;
		}
		$parent_ctx = null;
		if ( $parent instanceof DOMElement ) {
			$parent_ctx = [
				'tag'   => strtolower( $parent->nodeName ),
				'id'    => (string) $parent->getAttribute( 'id' ),
				'class' => (string) $parent->getAttribute( 'class' ),
			];
		}

		$page_id      = $this->resolve_page_id_from_path( $path );
		$raw_content  = $page_id > 0 ? (string) get_post_field( 'post_content', $page_id ) : '';
		$source_layer = null;
		if ( preg_match_all( '/<!--\s*wp:([a-z0-9-]+(?:\/[a-z0-9-]+)?)((?:\s+\{.*?\})?)\s*-->/is', $raw_content, $gm, PREG_SET_ORDER ) ) {
			foreach ( $gm as $g ) {
				if ( false !== stripos( $inner, 'wp-block-' . $g[1] ) ) {
					$source_layer['block_in_post_content'] = 'core/' . ltrim( (string) $g[1], '/' );
					if ( isset( $g[2] ) && '' !== trim( $g[2] ) ) {
						$atts = json_decode( trim( $g[2] ), true );
						if ( is_array( $atts ) ) {
							$source_layer['block_attrs'] = $atts;
						}
					}
					break;
				}
			}
		}
		$tp = $xpath->query( 'ancestor-or-self::*[contains(concat(" ",normalize-space(@class)," ")," wp-block-template-part ")]', $node );
		if ( $tp && $tp->length ) {
			$tp_node = $tp->item( $tp->length - 1 );
			$tp_cls  = $tp_node instanceof DOMElement ? preg_split( '/\s+/', trim( $tp_node->getAttribute( 'class' ) ) ) : [];
			$source_layer['template_part'] = (string) end( $tp_cls );
		}
		if ( $page_id <= 0 ) {
			$source_layer['note'] = 'Не удалось определить контент записи страницы — слой не определён.';
		}

		$stylesheets = [];
		$stylesheet_nodes = $xpath->query( '//link[@rel="stylesheet"]' );
		foreach ( $stylesheet_nodes as $link ) {
			if ( count( $stylesheets ) >= 25 ) {
				break;
			}
			$stylesheets[] = [
				'href'  => $link instanceof DOMElement ? $link->getAttribute( 'href' ) : '',
				'media' => $link instanceof DOMElement ? $link->getAttribute( 'media' ) : '',
				'id'    => $link instanceof DOMElement ? $link->getAttribute( 'id' ) : '',
			];
		}
		$inline_styles = [];
		$style_nodes = $xpath->query( '//style' );
		foreach ( $style_nodes as $style ) {
			if ( count( $inline_styles ) >= 25 ) {
				break;
			}
			$inline_styles[] = [
				'id'    => $style instanceof DOMElement ? $style->getAttribute( 'id' ) : '',
				'bytes' => strlen( (string) $style->textContent ),
			];
		}

		$snap_view = (string) ( $fetched['view'] ?? 'visitor' );
		return [
			'ok'          => true,
			'path'        => $path,
			'status'      => $status,
			'view'        => $snap_view,
			'view_note'   => 'developer' === $snap_view ? 'Снимок сделан «глазами разработчика» (черновик анониму не виден). Финальная проверка как посетитель — только после публикации.' : null,
			'selector'    => $selector,
			'evidence'    => [ 'kind' => 'dom_presence', 'target' => self::target_identity( $path ), 'selector' => $selector, 'visual' => false ],
			'xpath'       => $compiled['xpath'],
			'matches'     => $matches->length,
			'truncated'   => $truncated,
			'html'        => $inner,
			'classes'     => array_slice( $classes, 0, 60 ),
			'parent'      => $parent_ctx,
			'source_layer' => $source_layer,
			'stylesheets' => $stylesheets,
			'inline_styles' => $inline_styles,
			'style_inventory' => [
				'stylesheets_total' => $stylesheet_nodes->length, 'stylesheets_truncated' => $stylesheet_nodes->length > count( $stylesheets ),
				'inline_total' => $style_nodes->length, 'inline_truncated' => $style_nodes->length > count( $inline_styles ),
				'note' => 'A truncated inventory cannot establish that an unlisted style is absent.',
			],
			'computed_styles_available' => false,
		];
	}

	/**
	 * health_check: лёгкая обёртка над page_check — проверяет главную (и path, если задан).
	 */
	public function health_check( array $args, int $chat_id = 0 ): array {
		$paths   = [ '/' ];
		$extra   = trim( (string) ( $args['path'] ?? '' ) );
		if ( '' !== $extra && '/' !== $extra ) {
			$paths[] = $extra;
		}

		$checks  = [];
		$all_ok  = true;
		$fatal   = false;
		foreach ( $paths as $p ) {
			$r = $this->page_check( [ 'path' => $p, 'method' => 'GET' ] );
			$ok      = ! empty( $r['ok'] );
			$status  = isset( $r['status'] ) ? (int) $r['status'] : 0;
			$is_fatal = ! empty( $r['php_fatal'] );
			// 3xx сюда доходит только тот, что мы не смогли пройти (уход на логин или петля).
			// Для агента это не доказательство живого рендера: пустое тело нельзя проверить визуально.
			$healthy = $ok && ! $is_fatal && $status >= 200 && $status < 300;
			$checks[] = [
				'path'      => $p,
				'status'    => $status,
				'php_fatal' => $is_fatal,
				'healthy'   => $healthy,
				'error'     => $r['error'] ?? null,
			];
			if ( ! $healthy ) {
				$all_ok = false;
			}
			if ( $is_fatal ) {
				$fatal = true;
			}
		}

		$out = [
			'ok'        => $all_ok,
			'php_fatal' => $fatal,
			'checks'    => $checks,
		];

		if ( $fatal && $chat_id && $this->auto_rollback_enabled() ) {
			$rolled = VibeWP_Store::instance()->rollback_last_applied( $chat_id );
			if ( $rolled ) {
				$out['auto_rollback'] = 'Сайт был в фатале — автоматически откачен последний файл: ' . $rolled;
			}
		}

		return $out;
	}

	/** Путь страницы → ID записи. */
	private function resolve_page_id_from_path( string $path ): int {
		$query = [];
		parse_str( (string) wp_parse_url( $path, PHP_URL_QUERY ), $query );
		$requested_id = $query['page_id'] ?? $query['p'] ?? 0;
		$id = is_scalar( $requested_id ) ? absint( $requested_id ) : 0;
		if ( $id > 0 ) return get_post( $id ) ? $id : 0;
		$path = trim( (string) wp_parse_url( $path, PHP_URL_PATH ), '/' );
		if ( '' === $path || '.' === $path ) {
			return 'page' === get_option( 'show_on_front', 'posts' ) ? (int) get_option( 'page_on_front' ) : 0;
		}
		if ( function_exists( 'get_page_by_path' ) ) {
			$post = get_page_by_path( $path, 'OBJECT', [ 'page', 'post' ] );
			if ( $post instanceof WP_Post ) {
				return (int) $post->ID;
			}
		}
		return 0;
	}

	/**
	 * Компилятор подмножества CSS-селекторов в XPath (Фаза C).
	 *
	 * Раньше сюда допускался только плоский вид (`div.cls#id[attr="v"]`), из-за чего
	 * модель получала unsupported_selector на самых естественных запросах
	 * (`.hero__figure img`, `nav > ul`, `.a, .b`) и уходила в гадание по файлам темы.
	 * Теперь переводятся: списки через запятую, комбинаторы потомка (пробел),
	 * дочерний (>), соседний (+ и ~), составные части с id/классами/атрибутами и
	 * операторы атрибутов =, *=, ^=, $=, ~=, |= (плюс проверка наличия [attr]).
	 * Отказ остаётся ровно один и он честный: псевдоклассы и псевдоэлементы
	 * зависят от вычисленных стилей и состояния, которых в разметке нет.
	 *
	 * @return array{xpath: string, error: string} error непустой — причина отказа.
	 */
	private function compile_selector( string $selector ): array {
		$alternatives = $this->split_top_level( $selector, ',' );
		if ( ! $alternatives ) {
			return [ 'xpath' => '', 'error' => 'селектор пуст' ];
		}
		$paths = [];
		foreach ( $alternatives as $alternative ) {
			$error = '';
			$chain = $this->compile_chain( $alternative, $error );
			if ( '' !== $error ) {
				return [ 'xpath' => '', 'error' => $error ];
			}
			$paths[] = $chain;
		}
		return [ 'xpath' => implode( ' | ', $paths ), 'error' => '' ];
	}

	/** Сообщение отказа: что именно в селекторе неподдерживаемо. */
	private function unsupported_selector( string $selector, string $reason ): array {
		return $this->tool_error(
			'unsupported_selector',
			'Селектор "' . $selector . '" не переводится в XPath: ' . $reason . '.',
			'Поддерживаются #id, .class, tag, [attr], [attr="значение"] с операторами = *= ^= $= ~= |=, комбинаторы (пробел, >, +, ~), списки через запятую и позиционные псевдоклассы (:first-child, :last-child, :nth-child(N), :first-of-type, :last-of-type, :nth-of-type(N)). Убери :hover, :not(), :is(), :has(), :focus и псевдоэлементы — их нет в разметке; сравни нужное через contains или expected_text.'
		);
	}

	/**
	 * Цепочка «часть [комбинатор часть]» → XPath, начинающийся от корня документа.
	 */
	private function compile_chain( string $selector, string &$error ): string {
		$steps = $this->lex_chain( $selector, $error );
		if ( ! $steps ) {
			return '';
		}
		$xpath = '//' . $steps[0]['xpath'];
		for ( $i = 1; $i < count( $steps ); $i++ ) {
			$node = $steps[ $i ]['xpath'];
			switch ( $steps[ $i ]['comb'] ) {
				case '>':
					$xpath .= '/' . $node;
					break;
				case '+':
					// Сосед — строго следующий элемент: позиция [1] и проверка own имени.
					$xpath .= '/following-sibling::*[1][self::' . $node . ']';
					break;
				case '~':
					$xpath .= '/following-sibling::' . $node;
					break;
				default:
					$xpath .= '//' . $node;
					break;
			}
		}
		return $xpath;
	}

	/**
	 * Разобрать цепочку на части с комбинаторами.
	 *
	 * Пробел сам по себе ещё не комбинатор: `a > b` содержит два разделителя
	 * подряд, и явный `>` обязан побеждать, иначе child-селектор превратился бы
	 * в потомка и нашёл бы не тот элемент.
	 *
	 * @return array<int, array{comb: string|null, xpath: string}>|null пустой массив при ошибке
	 */
	private function lex_chain( string $selector, string &$error ): ?array {
		$steps    = [];
		$buf      = '';
		$comb     = null;
		$space    = false;
		$depth    = 0;
		$len      = strlen( $selector );
		$explicit = [ '>', '+', '~' ];
		for ( $i = 0; $i <= $len; $i++ ) {
			$ch   = $i < $len ? $selector[ $i ] : '';
			$edge = '' === $ch || ( 0 === $depth && ( ctype_space( $ch ) || in_array( $ch, $explicit, true ) ) );
			if ( ! $edge ) {
				if ( '[' === $ch || '(' === $ch ) {
					$depth++;
				} elseif ( ']' === $ch || ')' === $ch ) {
					$depth--;
				}
				if ( $space && null === $comb ) {
					// Пробел между частями — комбинатор потомка, но он не отменяет
					// уже зафиксированный явный («a > b» содержит пробел с двух сторон).
					$comb  = ' ';
					$space = false;
				}
				$buf .= $ch;
				continue;
			}
			if ( '' !== $buf ) {
				$node = $this->compile_compound( $buf, $error );
				if ( null === $node ) {
					return null;
				}
				$steps[] = [ 'comb' => $comb, 'xpath' => $node ];
				$buf     = '';
				$comb    = null;
				$space   = false;
			}
			if ( '' === $ch ) {
				break;
			}
			if ( ctype_space( $ch ) ) {
				$space = true;
				continue;
			}
			$comb  = $ch;
			$space = false;
		}
		if ( ! $steps ) {
			$error = 'селектор не содержит ни одной части';
			return null;
		}
		if ( null !== $comb ) {
			$error = 'селектор обрывается на комбинаторе «' . trim( $comb ) . '»';
			return null;
		}
		return $steps;
	}

	/**
	 * Одна составная часть (`div.card[data-x~="y"]#id`) → `div[...]` или `*[...]`.
	 */
	private function compile_compound( string $compound, string &$error ): ?string {
		$tag       = '*';
		$pred      = [];
		$child_pos = '';
		$type_pos  = '';
		$rest      = trim( $compound );
		if ( '' === $rest ) {
			$error = 'пустая часть селектора';
			return null;
		}
		if ( preg_match( '/^(\*|[a-zA-Z][a-zA-Z0-9_-]*)/', $rest, $m ) ) {
			if ( '*' !== $m[1] ) {
				$tag = strtolower( $m[1] );
			}
			$rest = substr( $rest, strlen( $m[1] ) );
		}
		while ( '' !== trim( $rest ) ) {
			$rest = ltrim( $rest );
			if ( preg_match( '/^#([a-zA-Z][a-zA-Z0-9_-]*)/', $rest, $m ) ) {
				$pred[] = '@id=' . $this->xpath_literal( $m[1] );
			} elseif ( preg_match( '/^\.(-?[a-zA-Z_][a-zA-Z0-9_-]*)/', $rest, $m ) ) {
				$pred[] = $this->contains_word( 'class', $m[1] );
			} elseif ( preg_match( '/^\[\s*([a-zA-Z_][a-zA-Z0-9_:.-]*)\s*\]/', $rest, $m ) ) {
				$pred[] = '@' . $m[1];
			} elseif ( preg_match( '/^\[\s*([a-zA-Z_][a-zA-Z0-9_:.-]*)\s*([~^$*|]?=)\s*(?:"([^"]*)"|\'([^\']*)\'|([^\]\s]*))\s*\]/', $rest, $m ) ) {
				// PHP заполняет непрошедшие группы пустыми строками, поэтому «какая ветка
				// сработала» определяется по порядку, а не по isset: пустая строка у кавычек
				// неотличима от «группа не участвовала», и значение терялось (регресс: [type=submit]).
				$value = '' !== $m[3] ? $m[3] : ( '' !== $m[4] ? $m[4] : $m[5] );
				$pred[] = $this->attr_predicate( $m[1], $m[2], $value );
			} elseif ( preg_match( '/^::?([a-zA-Z-]+)\(\s*([^()]*)\s*\)|^::?([a-zA-Z-]+)/', $rest, $m ) ) {
				// Псевдокласс. Раньше отвергалось всё подряд, и модель спотыкалась
				// на самом естественном запросе — `.hero:first-of-type` (ручной тест 8095:
				// 5 шагов «selector is not supported»). Разметка даёт выводимо определить
				// только позиционные псевдоклассы; :hover/:not/:is/:has зависят от
				// вычисленных стилей и состояния и остаются честным отказом.
				$name = strtolower( '' !== ( $m[1] ?? '' ) ? $m[1] : (string) ( $m[3] ?? '' ) );
				$arg  = trim( (string) ( $m[2] ?? '' ) );
				$is_double = str_starts_with( $m[0], '::' );
				if ( $is_double ) {
					$error = 'псевдоэлементы (::before, ::after) существуют только в вычисленных стилях, в разметке их нет';
					return null;
				}
				if ( in_array( $name, array( 'first-child', 'last-child', 'nth-child' ), true ) ) {
					$child_pos = $this->position_predicate( $name, $arg, $m[0], $error );
					if ( '' === $child_pos ) {
						return null;
					}
				} elseif ( in_array( $name, array( 'first-of-type', 'last-of-type', 'nth-of-type' ), true ) ) {
					if ( '*' === $tag ) {
						$error = '«' . $m[0] . '» без имени тега непонятен: какой именно тип считать — укажите его (например div.' . $m[0] . ') или возьмите :nth-child(N), который считается по всем детям';
						return null;
					}
					$type_pos = $this->position_predicate( $name, $arg, $m[0], $error );
					if ( '' === $type_pos ) {
						return null;
					}
				} else {
					$error = 'псевдокласс «' . $m[0] . '» зависит от вычисленных стилей или состояния';
					return null;
				}
			} else {
				$error  = 'не распознана часть селектора: «' . mb_substr( $rest, 0, 24 ) . '»';
				return null;
			}
			$rest = substr( $rest, strlen( $m[0] ) );
		}
		// Позиция по всем детям (:first-child) и позиция среди детей своего типа
		// (:first-of-type) — разное. Первая требует node-теста «*» с проверкой типа
		// СПРАВА от позиции, иначе XPath посчитает позицию только среди совпавших по
		// классу; вторая, наоборот, остаётся внутри уже отфильтрованного по тегу шага,
		// поэтому позиция обязана стоять ПЕРЕД остальными предикатами.
		if ( '' !== $child_pos ) {
			$guard = array_merge( array( $child_pos ), ( '*' === $tag ? array() : array( 'self::' . $tag ) ), $pred );
			return '*[' . implode( ' and ', $guard ) . ']';
		}
		if ( '' !== $type_pos ) {
			array_unshift( $pred, $type_pos );
		}
		return $tag . ( $pred ? '[' . implode( ' and ', $pred ) . ']' : '' );
	}

	/** XPath-предикат позиции для структурного псевдокласса ('' — отказ в $error). */
	private function position_predicate( string $name, string $arg, string $token, string &$error ): string {
		if ( 'nth-child' === $name || 'nth-of-type' === $name ) {
			if ( ! preg_match( '/^\d+$/', $arg ) ) {
				$error = '«' . $token . '» пока принимается только с целым числом (:nth-child(2)); формулы вида an+b не поддерживаются';
				return '';
			}
			return 'position()=' . (int) $arg;
		}
		return in_array( $name, array( 'last-child', 'last-of-type' ), true ) ? 'position()=last()' : 'position()=1';
	}

	/** Предикат атрибута по CSS-оператору. */
	private function attr_predicate( string $name, string $op, string $value ): string {
		$attr = '@' . $name;
		$lit  = $this->xpath_literal( $value );
		switch ( $op ) {
			case '=':
				return $attr . '=' . $lit;
			case '*=':
				return 'contains(' . $attr . ',' . $lit . ')';
			case '^=':
				return 'starts-with(' . $attr . ',' . $lit . ')';
			case '$=':
				// XPath 1.0 не знает ends-with: хвост сравниваем вручную, старт =
				// длина значения (ошибка на единицу срезала бы не тот символ).
				if ( '' === $value ) {
					return 'false()';
				}
				return 'substring(' . $attr . ', string-length(' . $attr . ') - ' . strlen( $value ) . ' + 1) = ' . $lit;
			case '~=':
				return $this->contains_word( $name, $value );
			case '|=':
				return '(' . $attr . '=' . $lit . ' or starts-with(' . $attr . ',' . $this->xpath_literal( $value . '-' ) . '))';
			default:
				return $attr . '=' . $lit;
			}
		}

	/** Точное совпадение слова в пространстве-разделителе (классы, value~="x"). */
	private function contains_word( string $attr, string $value ): string {
		return "contains(concat(' ',normalize-space(@" . $attr . "),' '),' " . str_replace( "'", '', $value ) . " ')";
	}

	/**
	 * Разделить селектор по разделителю верхнего уровня: запятая и пробел внутри
	 * `[attr="a,b"]` не должны резать селектор.
	 *
	 * @return string[]
	 */
	private function split_top_level( string $selector, string $delim ): array {
		$parts = [];
		$buf   = '';
		$depth = 0;
		$len   = strlen( $selector );
		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $selector[ $i ];
			if ( '[' === $ch || '(' === $ch ) {
				$depth++;
			} elseif ( ']' === $ch || ')' === $ch ) {
				$depth--;
			}
			if ( 0 === $depth && $ch === $delim ) {
				$parts[] = $buf;
				$buf     = '';
				continue;
			}
			$buf .= $ch;
		}
		$parts[] = $buf;
		return array_values( array_filter( array_map( 'trim', $parts ), static fn( $p ) => '' !== $p ) );
	}

	/** XPath-литерал с корректным экранированием кавычек. */
	private function xpath_literal( string $value ): string {
		if ( false === strpos( $value, "'" ) ) {
			return "'" . $value . "'";
		}
		if ( false === strpos( $value, '"' ) ) {
			return '"' . $value . '"';
		}
		return 'concat(' . implode( ', ', array_map(
			static fn( $part ) => "'" . $part . "'",
			explode( "'", $value )
		) ) . ")";
	}

	/** Вытащить из HTML все формы. */
	private function extract_forms( string $html ): array {
		$forms = [];
		if ( preg_match_all( '/<form\b[^>]*>(.*?)<\/form>/is', $html, $fm ) ) {
			foreach ( $fm[0] as $idx => $block ) {
				$inner  = $fm[1][ $idx ];
				$action = '';
				if ( preg_match( '/\baction\s*=\s*["\']([^"\']*)["\']/i', $block, $a ) ) {
					$action = $a[1];
				}
				$fields = [];
				if ( preg_match_all( '/<(?:input|textarea|select)\b[^>]*/i', $inner, $im ) ) {
					foreach ( $im[0] as $tag ) {
						if ( ! preg_match( '/\bname\s*=\s*["\']([^"\']+)["\']/i', $tag, $n ) ) {
							continue;
						}
						$type  = preg_match( '/\btype\s*=\s*["\']([^"\']+)["\']/i', $tag, $t ) ? $t[1] : 'text';
						$value = preg_match( '/\bvalue\s*=\s*["\']([^"\']*)["\']/i', $tag, $v ) ? $v[1] : '';
						$fields[ $n[1] ] = [ 'type' => $type, 'value' => $value ];
					}
				}
				$forms[] = [ 'action' => $action, 'method' => ( preg_match( '/\bmethod\s*=\s*["\']post["\']/i', $block ) ? 'POST' : 'GET' ), 'fields' => $fields ];
				if ( count( $forms ) >= 5 ) {
					break;
				}
			}
		}
		return $forms;
	}
}

/**
 * URL этого же сайта, достижимый из его же окружения — для проверочного кода,
 * который модель пишет сама (`wp_exec`). `home_url()` возвращает хост:порт проброса,
 * недоступный изнутри контейнера, и самопроверка на нём падает с «cURL error 7».
 */
if ( ! function_exists( 'vibecodewp_self_url' ) ) {
	function vibecodewp_self_url( string $path = '/' ): string {
		return VibeWP_HttpTools::self_url( $path );
	}
}
