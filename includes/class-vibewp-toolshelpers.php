<?php
/**
 * Общие хелперы для инструментов VibeWP.
 *
 * Трейт используется VibeWP_Tools (фасад) и подклассами
 * VibeWP_FileTools, VibeWP_ExecTools, VibeWP_HttpTools.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait VibeWP_Tools_Helpers {

	protected string $wp_root;
	protected string $content_dir;
	protected array  $write_roots;

	/**
	 * Ordered structural signature of real elements. Parsed by WP_HTML_Tag_Processor when
	 * available (WP 6.2+), otherwise by DOMDocument. Both are real parsers: escaped examples
	 * are never treated as markup, and an environment with neither parser fails closed.
	 */
	protected function markup_signature( string $html ): array {
		$boolean = [ 'required', 'disabled', 'checked', 'selected', 'multiple', 'readonly', 'autofocus', 'hidden', 'open', 'controls', 'loop', 'muted', 'autoplay', 'novalidate', 'formnovalidate' ];
		$nodes   = [];
		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$p = new WP_HTML_Tag_Processor( $html );
			while ( $p->next_tag( [ 'tag_closers' => 'visit' ] ) ) {
				$attrs = [];
				foreach ( ( $p->get_attribute_names_with_prefix( '' ) ?: [] ) as $name ) {
					$name = strtolower( (string) $name );
					$attrs[ $name ] = in_array( $name, $boolean, true ) ? true : $p->get_attribute( $name );
				}
				ksort( $attrs );
				$nodes[] = [ 'tag' => strtolower( (string) $p->get_tag() ), 'closing' => $p->is_tag_closer(), 'attributes' => $attrs ];
			}
			return $nodes;
		}
		if ( ! class_exists( 'DOMDocument' ) ) return [];
		return $this->dom_markup_signature( $html );
	}

	/** DOM fallback used before WordPress 6.2; compares tags and attributes, not text. */
	protected function dom_markup_signature( string $html ): array {
		$boolean = [ 'required', 'disabled', 'checked', 'selected', 'multiple', 'readonly', 'autofocus', 'hidden', 'open', 'controls', 'loop', 'muted', 'autoplay', 'novalidate', 'formnovalidate' ];
		$nodes   = [];
		$prev = libxml_use_internal_errors( true );
		$doc  = new DOMDocument();
		$doc->loadHTML( '<!DOCTYPE html><meta charset="utf-8">' . $html, LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$xpath = new DOMXPath( $doc );
		foreach ( $xpath->query( '//*' ) ?: [] as $node ) {
			if ( ! $node instanceof DOMElement ) continue;
			$attrs = [];
			foreach ( $node->attributes ?: [] as $attr ) {
				$name = strtolower( (string) $attr->nodeName );
				$attrs[ $name ] = in_array( $name, $boolean, true ) && ( '' === $attr->nodeValue || strtolower( $attr->nodeValue ) === $name ) ? true : $attr->nodeValue;
			}
			ksort( $attrs );
			$nodes[] = [ 'tag' => strtolower( (string) $node->nodeName ), 'closing' => false, 'attributes' => $attrs ];
		}
		return $nodes;
	}

	/** Compare parsed markup, without treating escaped examples as HTML. */
	protected function markup_loss( string $before, string $after ) {
		if ( $before === $after ) return [];
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) && ! class_exists( 'DOMDocument' ) ) {
			return new WP_Error( 'content_validation_unavailable', VibeWP_I18n::t( 'svc.contentValidationUnavailable' ) );
		}
		$a = $this->markup_signature( $before );
		$b = $this->markup_signature( $after );
		if ( $a === $b ) return [];
		$loss = [];
		foreach ( $a as $i => $node ) {
			if ( $node === ( $b[ $i ] ?? null ) ) continue;
			$loss[] = [ 'element' => $node['tag'], 'attributes' => array_slice( array_keys( $node['attributes'] ), 0, 12 ) ];
			if ( count( $loss ) >= 12 ) break;
		}
		return $loss ?: [ [ 'element' => 'structure', 'attributes' => [] ] ];
	}

	/**
	 * Bare CSS inside a core/html block is printed as text, not applied as styles.
	 * Returns bounded snippets so the agent can fix the source instead of stacking dead rules.
	 */
	protected function unwrapped_css_block( string $html ): array {
		if ( ! preg_match_all( '~<!--\s*wp:html\b[^>]*-->(.*?)<!--\s*/wp:html\s*-->~is', $html, $matches ) ) {
			return [];
		}
		$found = [];
		foreach ( $matches[1] as $inner ) {
			$inner = trim( (string) $inner );
			if ( '' === $inner || false !== strpos( $inner, '<' ) ) continue;
			if ( preg_match( '/[.#@][^{}]{0,200}\{/', $inner ) && str_contains( $inner, '}' ) ) {
				$found[] = mb_substr( preg_replace( '/\s+/u', ' ', $inner ), 0, 120 );
				if ( count( $found ) >= 5 ) break;
			}
		}
		return $found;
	}

	/**
	 * Дефекты сохранённого контента, которые модель обязана увидеть при первом же
	 * чтении записи. Голый CSS в блоке «HTML» выводится на страницу текстом и не
	 * применяется: без этого сигнала агент правит значения внутри мёртвых правил
	 * и не чинит причину (чат 1540 — 25 шагов вокруг невидимого CSS).
	 */
	protected function content_defects( string $html ): array {
		$defects = [];
		$bare = $this->unwrapped_css_block( $html );
		if ( $bare ) {
			$defects[] = [
				'code'        => 'bare_css_in_html_block',
				'detail'      => $bare,
				'meaning'     => VibeWP_I18n::t( 'svc.contentCssUnwrapped' ),
				'next_action' => VibeWP_I18n::t( 'svc.contentCssUnwrappedAlternative' ),
			];
		}
		return $defects;
	}

	/**
	 * Правка не имеет права оставлять голый CSS в блоке «HTML»: такие правила выводятся
	 * на страницу текстом и не применяются. Запись отклоняется, если мёртвых блоков не
	 * стало меньше — одна правка обязана чинить причину, а не значения внутри неё.
	 */
	protected function dead_css_regression( string $before, string $after ): array {
		$found = $this->unwrapped_css_block( $after );
		if ( ! $found || count( $found ) < count( $this->unwrapped_css_block( $before ) ) ) {
			return [];
		}
		return [
			'ok'          => false,
			'changed'     => false,
			'code'        => 'content_css_unwrapped',
			'error'       => VibeWP_I18n::t( 'svc.contentCssUnwrapped' ),
			'css'         => $found,
			'next_action' => VibeWP_I18n::t( 'svc.contentCssUnwrappedAlternative' ),
		];
	}

	/** Validate before persistence; neither edition may silently degrade markup. */
	protected function checked_content( string $value, string $field ) {
		$clean = wp_kses_post( $value );
		$loss = $this->markup_loss( $value, $clean );
		if ( is_wp_error( $loss ) ) return $loss;
		if ( $loss ) {
			return new WP_Error( 'content_sanitized', VibeWP_I18n::t( 'svc.contentSanitized' ), [
				'field' => $field, 'loss' => $loss,
				'next_action' => VibeWP_I18n::t( 'svc.contentSanitizedAlternative' ),
			] );
		}
		return $clean;
	}

	protected function content_error_result( WP_Error $error ): array {
		return [ 'ok' => false, 'changed' => false, 'code' => $error->get_error_code(), 'error' => $error->get_error_message() ]
			+ array_intersect_key( (array) $error->get_error_data(), array_flip( [ 'field', 'loss', 'css', 'next_action' ] ) );
	}

	/** Инициализация общих путей (вызывается из конструктора подкласса). */
	protected function init_paths(): void {
		// Все корни выводятся от файла плагина (см. vibewp_plugins_dir()/vibewp_content_dir()
		// в главном файле), а не склейкой констант ядра: ревью wordpress.org требует
		// определять расположения через функции. Фоллбэки на константы остаются для
		// изолированного подпроцесса, где главный bootstrap не загружен.
		$this->wp_root = function_exists( 'vibewp_wp_root' ) ? vibewp_wp_root() : trailingslashit( ABSPATH );
		// Реальный каталог содержимого: на установках с перенесённым wp-content
		// склейка корня и 'wp-content' указывает мимо.
		$norm = static function ( $path ) {
			return rtrim( str_replace( '\\', '/', (string) $path ), '/' );
		};
		$this->content_dir = $norm( function_exists( 'vibewp_content_dir' ) ? vibewp_content_dir() : WP_CONTENT_DIR );
		// Корни записи — из профильных API ядра, а не склейкой строк: плагины
		// из каталога плагинов, загрузки из wp_upload_dir() (уважает фильтры и
		// нештатный каталог), mu-plugins из соответствующего резолвера.
		$uploads  = function_exists( 'wp_upload_dir' ) ? (array) wp_upload_dir() : [];
		$plugins  = function_exists( 'vibewp_plugins_dir' ) ? $norm( rtrim( vibewp_plugins_dir(), '/' ) ) : ( defined( 'WP_PLUGIN_DIR' ) ? $norm( WP_PLUGIN_DIR ) : $this->content_dir . '/plugins' );
		$mu       = function_exists( 'vibewp_mu_plugins_dir' ) ? $norm( rtrim( vibewp_mu_plugins_dir(), '/' ) ) : ( defined( 'WPMU_PLUGIN_DIR' ) ? $norm( WPMU_PLUGIN_DIR ) : $this->content_dir . '/mu-plugins' );
		$uploads  = isset( $uploads['basedir'] ) && $uploads['basedir'] ? $norm( $uploads['basedir'] ) : $this->content_dir . '/uploads';
		$this->write_roots = [
			$this->content_dir . '/themes/',
			$plugins . '/',
			$uploads . '/',
			$mu . '/',
		];
	}

	/** Структурированная ошибка инструмента. */
	protected function tool_error( string $code, string $message, string $next_action, string $cause = '' ): array {
		$result = [ 'ok' => false, 'code' => $code, 'error' => $message, 'next_action' => $next_action ];
		if ( '' !== $cause ) {
			$result['cause'] = $cause;
		}
		return $result;
	}

	/**
	 * Диагностика провала записи файла: вместо голого «Не удалось записать файл»
	 * возвращает причину (владелец каталога, права, провал mkdir) и стратегию
	 * следующего шага. Инцидент чата #356: mu-plugins принадлежал root, www-data
	 * физически не мог писать, а модель без причины в error раз за разом меняла
	 * путь и упёрлась в loop_guard — тупик между средой и предохранителями.
	 *
	 * @param string $abs   Абсолютный путь целевого файла.
	 * @param string $stage Этап провала: write|rename.
	 */
	protected function write_failure( string $abs, string $stage = 'write' ): array {
		$dir     = dirname( $abs );
		$dir_rel = rtrim( str_replace( $this->wp_root, '', $dir ), '/' ) ?: $dir;
		$who     = $this->process_user_label();

		// Каталог так и не создан — сообщаем владельца ближайшего существующего родителя.
		if ( ! is_dir( $dir ) ) {
			return $this->tool_error(
				'directory_create_failed',
				"Не удалось создать каталог {$dir_rel}: родительский каталог не записываем для процесса {$who}" . $this->owner_label( $dir ) . '. Файл НЕ изменён.',
				'Это проблема прав окружения, а не кода: повторять запись в тот же каталог бессмысленно. Размести правку в записываемом месте (functions.php, patterns/parts/templates активной темы) и в финальном ответе сообщи пользователю, какой каталог требует chown.'
			);
		}
		if ( ! wp_is_writable( $dir ) ) {
			return $this->tool_error(
				'write_permission_denied',
				"Каталог {$dir_rel} не записываем для процесса {$who}" . $this->owner_label( $dir ) . '. Файл НЕ изменён.',
				'Это проблема прав окружения, а не кода: повторять запись в тот же каталог бессмысленно. Размести правку в записываемом месте (functions.php, patterns/parts/templates активной темы) и в финальном ответе сообщи пользователю, какой каталог требует chown.'
			);
		}
		$last = error_get_last();
		$hint = is_array( $last ) && ! empty( $last['message'] ) ? ' Последняя ошибка PHP: ' . $last['message'] : '';
		return $this->tool_error(
			'rename' === $stage ? 'rename_failed' : 'write_failed',
			( 'rename' === $stage ? "Не удалось заменить файл (rename): {$dir_rel}" : "Не удалось записать файл в {$dir_rel}" ) . $hint,
			'Проверь, что путь указывает внутрь wp-content/{themes,plugins,uploads,mu-plugins}, и повтори один раз; при повторном провале смени место правки и сообщи пользователю.'
		);
	}

	/** Метка текущего процесса: имя (uid) — для сообщений о правах. */
	protected function process_user_label(): string {
		if ( function_exists( 'posix_getuid' ) ) {
			$uid  = posix_getuid();
			$name = function_exists( 'posix_getpwuid' ) ? ( @posix_getpwuid( $uid )['name'] ?? '' ) : '';
			return $name !== '' ? "{$name} (uid {$uid})" : "uid {$uid}";
		}
		return 'uid ' . getmyuid();
	}

	/** Метка владельца ближайшего существующего предка пути: «, владелец: root (uid 0)». */
	protected function owner_label( string $path ): string {
		$probe = $path;
		while ( ! file_exists( $probe ) ) {
			$parent = dirname( $probe );
			if ( $parent === $probe ) {
				return '';
			}
			$probe = $parent;
		}
		$uid = @fileowner( $probe );
		if ( false === $uid ) {
			return '';
		}
		$name = function_exists( 'posix_getpwuid' ) ? ( @posix_getpwuid( $uid )['name'] ?? '' ) : '';
		$who  = $name !== '' ? "{$name} (uid {$uid})" : "uid {$uid}";
		return ', владелец: ' . $who . ', режим ' . substr( sprintf( '%o', @fileperms( $probe ) ), -4 );
	}

	/** Авто-откат включён? */
	protected function auto_rollback_enabled(): bool {
		return VibeWP_Config::auto_rollback_on_fatal();
	}

	/** Порог fuzzy-матчинга для fs_patch из конфига (дефолт 0.85). */
	protected function fuzzy_threshold(): float {
		return VibeWP_Config::fuzzy_threshold();
	}

	/**
	 * Сбросить запись OPcache для изменённого PHP-файла.
	 *
	 * apache-SAPI держит скомпилированные файлы и при opcache.revalidate_freq (на
	 * стенде 60 с) не смотрит на mtime, поэтому page_snapshot/page_check сразу после
	 * правки видят УСТАРЕВШИЙ рендер: замер на dev-стенде — правка легла на диск, а
	 * страница отдаёт старую версию ~20 с. Агент в этот момент решает, что его правка
	 * «не применилась», отступает к чтениям и уходит в дрейф вплоть до loop_guard
	 * (инцидент чата №7). Инвалидация пишется в общий SHM, поэтому видна всем
	 * процессам того же SAPI — следующий HTTP-запрос перекомпилирует файл.
	 *
	 * Возвращаем состояние, а не молча false: в CLI (opcache.enable_cli=Off) сброс
	 * невозможен в принципе, и модель обязана знать, что отрицательная проверка
	 * сразу после правки может быть следствием кеша, а не сломанной правки.
	 *
	 * @return string invalidated|not_php|disabled|failed
	 */
	protected function invalidate_php_opcache( string $abs ): string {
		if ( 'php' !== strtolower( pathinfo( $abs, PATHINFO_EXTENSION ) ) ) {
			return 'not_php';
		}
		if ( ! function_exists( 'opcache_invalidate' ) ) {
			return 'disabled';
		}
		if ( function_exists( 'opcache_get_status' ) ) {
			$status = @opcache_get_status( false );
			if ( ! is_array( $status ) || empty( $status['opcache_enabled'] ) ) {
				return 'disabled';
			}
		}
		return opcache_invalidate( $abs, true ) ? 'invalidated' : 'failed';
	}

	/**
	 * Сброс OPcache для списка файлов, изменённых шагом (пути абсолютные).
	 *
	 * @param string[] $abs_list
	 * @return array<string,mixed>|null null — если PHP-файлов среди изменений нет
	 */
	protected function opcache_refresh_payload( array $abs_list ): ?array {
		$invalidated = [];
		$stale_risk  = [];
		foreach ( array_unique( $abs_list ) as $abs ) {
			$state = $this->invalidate_php_opcache( (string) $abs );
			if ( 'not_php' === $state ) {
				continue;
			}
			if ( 'invalidated' === $state ) {
				$invalidated[] = (string) $abs;
			} else {
				$stale_risk[] = (string) $abs;
			}
		}
		if ( ! $invalidated && ! $stale_risk ) {
			return null;
		}
		$payload = [
			'state'       => $invalidated ? 'invalidated' : 'disabled',
			'invalidated' => array_slice( $invalidated, 0, 10 ),
		];
		if ( $stale_risk ) {
			$freq              = (int) ini_get( 'opcache.revalidate_freq' );
			$payload['state']  = $payload['state'] === 'invalidated' ? 'partial' : 'disabled';
			$payload['pending'] = array_slice( $stale_risk, 0, 10 );
			$payload['revalidate_freq'] = $freq;
			$payload['next_action']     = 'Сбросить OPcache для ' . implode( ', ', array_slice( $stale_risk, 0, 3 ) )
				. ' из этого процесса не удалось (кеш PHP отключён или недоступен). Если проверка сразу после '
				. 'правки не находит изменённый код — это может быть устаревший кеш, а не отсутствующая правка: '
				. 'перепроверь один раз, и только потом переделывай правку.';
		}
		return $payload;
	}

	/**
	 * Разрешить путь и проверить whitelist.
	 * @param string $rel  Путь относительно корня WP (wp-content/...).
	 * @param string $mode read|write
	 * @param bool   $dir  true если это директория
	 * @return string|WP_Error Абсолютный путь или ошибка.
	 */
	protected function resolve_path( string $rel, string $mode = 'read', bool $dir = false ) {
		$rel = ltrim( str_replace( '\\', '/', $rel ), '/' );
		if ( $rel === '' ) {
			// Инцидент чата #204: модель дважды звала fs_read с пустым path и получила
			// в ответ голое «Путь пуст» — после чего бросила инструмент. Ошибка обязана
			// объяснять формат пути и способ его узнать, иначе агент теряет ход.
			$theme = function_exists( 'get_template' ) ? get_template() : '';
			$hint  = $theme ? ' например wp-content/themes/' . $theme . '/style.css' : '';
			return new WP_Error( 'path', 'Путь пуст: укажи путь относительно корня WordPress' . $hint . '. Посмотреть структуру можно через fs_list (dir "wp-content").' );
		}
		// Исторический формат путей агента и бэкапов — «wp-content/…» от корня WP.
		// На установках с перенесённым каталогом содержимого подменяем базу на
		// реальный WP_CONTENT_DIR; канонический вид для модели сохраняется.
		if ( 'wp-content' === $rel || 0 === strpos( $rel, 'wp-content/' ) ) {
			$abs = $this->content_dir . substr( $rel, strlen( 'wp-content' ) );
		} else {
			$abs = $this->wp_root . $rel;
		}

		// Реальное разрешение симлинков / .. (если файла нет — работаем с тем что есть).
		$check_path = $abs;
		while ( ! file_exists( $check_path ) ) {
			$parent = dirname( $check_path );
			if ( $parent === $check_path ) break;
			$check_path = $parent;
		}
		$resolved = realpath( $check_path );
		if ( $resolved === false ) {
			return new WP_Error( 'path', 'Не удалось разрешить путь' );
		}
		// Дописываем недостающую часть.
		$tail = substr( $abs, strlen( $check_path ) );
		$final = $dir ? rtrim( $resolved, '/' ) . '/' : $resolved . $tail;

		// Внутри wp-content?
		$content_real = realpath( $this->content_dir );
		if ( $content_real === false || strpos( $final, $content_real ) !== 0 ) {
			return new WP_Error( 'path', 'Путь вне wp-content запрещён: ' . $rel );
		}

		// Blacklist: папка самого плагина VibeCodeWP — терра инкогнита для агента.
		// Слаг различается по редакции (vibecodewp / vibecodewp-lite / vibecodewp-pro),
		// поэтому собственный каталог берём из константы, а не из жёсткого имени.
		// Каталог самого плагина берётся только из константы установки: имя
		// пакета диктует wordpress.org и оно может отличаться от исторического,
		// а проверка по строковому литералу в таком случае молча перестаёт
		// защищать — агент начинает видеть собственные исходники.
		$self_real = defined( 'VIBECODEWP_PLUGIN_DIR' ) ? realpath( VIBECODEWP_PLUGIN_DIR ) : false;
		if ( false === $self_real ) {
			return new WP_Error( 'path', 'Не удалось определить каталог плагина — доступ к его собственным файлам закрыт.' );
		}
		$self_prefix = rtrim( $self_real, '/' ) . '/';
		if ( strpos( $final, $self_prefix ) === 0 ) {
			return new WP_Error( 'path', 'Папка плагина VibeCodeWP недоступна для чтения/записи. Это внутренний плагин системы — не трогай его файлы.' );
		}

		if ( $mode === 'write' ) {
			$allowed = false;
			foreach ( $this->write_roots as $root ) {
				if ( strpos( $final, $root ) === 0 ) { $allowed = true; break; }
			}
			if ( ! $allowed ) {
				return new WP_Error( 'path', 'Запись в это место запрещена whitelist. Разрешено: wp-content/{themes,plugins,uploads,mu-plugins}/' );
			}
			// 25d: папка чужого плагина закрыта и для записи. Инцидент чата #416: агент
			// переписал vibewp-request-modal, потом полез его активировать и выключил весь
			// плагин агента. Правило «правка темы, а не плагин» должно держаться кодом, а не
			// только текстом промпта.
			$plugins_dir = $content_real . '/plugins/';
			if ( strpos( $final, $plugins_dir ) === 0 && ! VibeWP_Config::allow_plugin_writes() ) {
				$guard = VibeWP_KernelGuard::guard_write_path( 'wp-content/plugins/' . substr( $final, strlen( $plugins_dir ) ) );
				if ( null !== $guard ) {
					return new WP_Error( 'path', $guard['error'] . ' ' . $guard['next_action'] );
				}
			}
		}

		return $final;
	}

	/**
	 * Запустить php -l на переданном PHP-коде.
	 * Делегирует VibeWP_Subprocess (единая точка shell-вызовов).
	 */
	protected function do_lint( string $code ): array {
		if ( ! class_exists( 'VibeWP_Subprocess' ) ) {
			return [ 'ok' => true, 'skipped' => true, 'reason' => 'VibeWP_Subprocess недоступен' ];
		}
		return VibeWP_Subprocess::lint_code( $code );
	}

	/**
	 * Путь к PHP CLI для подпроцесса wp_exec.
	 * Делегирует VibeWP_Subprocess (единая точка shell-вызовов); в Lite-сборке
	 * подпроцесс заменён заглушкой и вернёт null.
	 */
	protected function find_php_binary(): ?string {
		if ( ! class_exists( 'VibeWP_Subprocess' ) ) {
			return null;
		}
		return VibeWP_Subprocess::find_binary();
	}

	/**
	 * Redaction секретов: маскирует ключи/пароли перед отправкой в LLM.
	 * Применяется к содержимому файлов при fs_read.
	 */
	protected function redact_secrets( string $content ): string {
		// Паттерны для маскирования:
		// 1. API-ключи (sk-..., sk-or-..., key_..., token_...)
		$content = preg_replace(
			'/([\'"])(sk-[a-zA-Z0-9_-]{20,}|key_[a-zA-Z0-9_-]{20,}|token_[a-zA-Z0-9_-]{20,}|ghp_[a-zA-Z0-9]{36}|github_pat_[a-zA-Z0-9_]+)\1/',
			'$1[REDACTED_SECRET]$1',
			$content
		);
		// 2. Пароли в константах WordPress (DB_PASSWORD, AUTH_KEY, etc.)
		$content = preg_replace(
			"/(define\s*\(\s*['\"](?:DB_PASSWORD|AUTH_KEY|SECURE_AUTH_KEY|LOGGED_IN_KEY|NONCE_KEY|AUTH_SALT|SECURE_AUTH_SALT|LOGGED_IN_SALT|NONCE_SALT)['\"]\s*,\s*['\"])([^'\"]+)(['\"]\s*\))/",
			'$1[REDACTED_SECRET]$3',
			$content
		);
		// 3. Переменные с паролями ($password = '...', $secret = '...')
		$content = preg_replace(
			'/(\$(?:password|secret|api_key|apikey|token|auth_token)\s*=\s*[\'"])([^\'"]{8,})([\'"])/i',
			'$1[REDACTED_SECRET]$3',
			$content
		);
		// 4. OpenRouter/OpenAI ключи (sk-or-v1-...)
		$content = preg_replace(
			'/sk-or-v1-[a-zA-Z0-9]{40,}/',
			'[REDACTED_SECRET]',
			$content
		);
		// 5. Именованные секреты в любой форме записи: define/константа класса —
		// длина значения не важна, достаточно имени с KEY/SALT/PASSWORD/SECRET/TOKEN.
		$content = preg_replace(
			'/(\b(?:define|const)\s*\(\s*[\x27"][A-Z0-9_]*(?:KEY|SALT|PASSWORD|SECRET|TOKEN)[A-Z0-9_]*[\x27"]\s*,\s*)([\x27"])[^\x27"]*\2/',
			'$1$2[REDACTED_SECRET]$2',
			$content
		);
		// 5b. Константы без скобок: const AUTH_KEY = '...' (классы, конфиг-шаблоны).
		$content = preg_replace(
			'/(\bconst\s+[A-Z0-9_]*(?:KEY|SALT|PASSWORD|SECRET|TOKEN)[A-Z0-9_]*\s*=\s*)([\x27"])[^\x27"]*\2/',
			'$1$2[REDACTED_SECRET]$2',
			$content
		);
		// 6. putenv('AUTH_KEY=...')
		$content = preg_replace(
			'/(\bputenv\s*\(\s*[\x27"][A-Z0-9_]*(?:KEY|SALT|PASSWORD|SECRET|TOKEN)[A-Z0-9_]*=)[^\x27"]*([\x27"])/',
			'$1[REDACTED_SECRET]$2',
			$content
		);
		// 7. Присваивания в суперглобалах: $_ENV['DB_PASSWORD'] = '...' и т.п.
		$content = preg_replace(
			'/(\$_(?:ENV|SERVER)\s*\[\s*[\x27"][A-Z0-9_]*(?:KEY|SALT|PASSWORD|SECRET|TOKEN)[A-Z0-9_]*[\x27"]\s*\]\s*=\s*)([\x27"])[^\x27"]*\2/',
			'$1$2[REDACTED_SECRET]$2',
			$content
		);
		return $content;
	}
}
