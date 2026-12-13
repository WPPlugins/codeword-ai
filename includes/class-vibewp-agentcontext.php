<?php
/**
 * VibeWP_AgentContext — контекст-пак по типу агента (AT-2, agent-types.md).
 *
 * Роль (prompt_hint) говорит модели, КТО она; этот пакет добавляет, ГДЕ она работает:
 * Design — где лежат CSS/шрифты и какие дизайн-токены заданы в :root;
 * SEO    — какие плагины активны и есть ли Yoast/Rank Math;
 * Content— какие типы записей и меню есть на сайте.
 *
 * Инструменты общие — «если SEO-агенту нужен CSS, он его найдёт» (решение заказчика).
 * Пакет грузится ТОЛЬКО для выбранного типа (auto — пакет пустой), и жёстко ограничен
 * по размеру (лимит ~500 токенов → MAX_CHARS), чтобы не раздувать бюджет контекста.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_AgentContext {

	/** Жёсткий потолок пакета в символах (~500 токенов с запасом на латиницу/CSS). */
	const MAX_CHARS = 2000;

	/** Сколько CSS-переменных из :root максимум включать в Design-пакет. */
	const MAX_ROOT_VARS = 40;

	/** Типы, для которых пакет строится. Прочие (dev, wp, debug, auto) — пустой блок. */
	private const BUILDABLE = [ 'design', 'seo', 'content' ];

	/**
	 * Собрать контекст-пак для типа агента. Возвращает готовый к доклейке блок
	 * промпта (начинается с заголовка) или пустую строку, если пакета нет.
	 *
	 * @param string $task_type    слиг выбранного агента.
	 * @param array  $site_context результат VibeWP_Rules::site_context().
	 */
	public static function for_type( string $task_type, array $site_context ): string {
		if ( ! in_array( $task_type, self::BUILDABLE, true ) ) {
			return '';
		}
		$body = '';
		switch ( $task_type ) {
			case 'design':
				$body = self::design_pack();
				break;
			case 'seo':
				$body = self::seo_pack( $site_context );
				break;
			case 'content':
				$body = self::content_pack();
				break;
		}
		$body = trim( $body );
		if ( '' === $body ) {
			return '';
		}
		if ( strlen( $body ) > self::MAX_CHARS ) {
			$body = substr( $body, 0, self::MAX_CHARS );
			$cut  = strrpos( $body, "\n" );
			if ( $cut > 0 ) {
				$body = substr( $body, 0, $cut );
			}
			$body .= "\n… (truncated)";
		}
		return "\n\n# AGENT CONTEXT (" . strtoupper( $task_type ) . ")\n" . $body;
	}

	/**
	 * Design: CSS-файлы темы, зарегистрированные шрифты и CSS-переменные из :root.
	 * Критерий приёмки AT-2: пакет ≤500 токенов и включает эти три секции.
	 */
	private static function design_pack(): string {
		$lines = [];

		// 1) CSS-файлы активной темы (корень + типовые подкаталоги, без рекурсии вглубь).
		$css = self::theme_css_files();
		if ( $css ) {
			$lines[] = 'Theme CSS files: ' . implode( ', ', $css );
		}

		// 2) Зарегистрированные шрифты (WP 6.5+ wp_fonts), иначе — подсказка про @font-face.
		$fonts = self::registered_fonts();
		if ( $fonts ) {
			$lines[] = 'Registered fonts: ' . implode( ', ', $fonts );
		}

		// 3) Дизайн-токены: кастомные свойства из :root в style.css темы.
		$vars = self::root_css_vars();
		if ( $vars ) {
			$lines[] = 'CSS variables (:root, prefer these over new values): ' . implode( ', ', $vars );
		}

		// 3b) FSE/блочные темы держат токены в theme.json (палитра, размеры, шрифты),
		// а не в :root — читаем их, иначе Design-пак был бы пуст на twentytwentyfive.
		$tj = self::theme_json_tokens();
		foreach ( $tj as $row ) {
			$lines[] = $row;
		}

		if ( ! $lines ) {
			return '';
		}
		$lines[] = 'These are available theme resources, not mandatory aesthetics. Preserve them for continuity; a new design may introduce a coherent replacement through supported sources.';
		return implode( "\n", $lines );
	}

	/**
	 * Токены из theme.json активной темы (FSE/блочные): палитра цветов, размеры
	 * шрифтов, семейства. Возвращает готовые строки для Design-пака или [].
	 */
	private static function theme_json_tokens(): array {
		$file = '';
		if ( function_exists( 'get_stylesheet_directory' ) && is_readable( get_stylesheet_directory() . '/theme.json' ) ) {
			$file = get_stylesheet_directory() . '/theme.json';
		} elseif ( function_exists( 'get_template_directory' ) && is_readable( get_template_directory() . '/theme.json' ) ) {
			$file = get_template_directory() . '/theme.json';
		}
		if ( '' === $file ) {
			return [];
		}
		$raw  = file_get_contents( $file, false, null, 0, 200000 );
		$json = false !== $raw ? json_decode( $raw, true ) : null;
		if ( ! is_array( $json ) ) {
			return [];
		}
		$settings = (array) ( $json['settings'] ?? [] );
		$lines    = [];

		// В theme.json тема задаёт палитру/размеры плоским массивом; рантайм WP и
		// правки пользователя оборачивают их в {default:[...], custom:[...]}.
		// Нормализуем обе формы через flatten_node().
		$palette = self::flatten_node( $settings['color']['palette'] ?? [] );
		$colors  = [];
		foreach ( $palette as $c ) {
			$slug = (string) ( is_array( $c ) ? ( $c['slug'] ?? '' ) : '' );
			if ( '' !== $slug ) {
				$colors[] = $slug;
			}
		}
		if ( $colors ) {
			$lines[] = 'theme.json color palette: ' . implode( ', ', array_slice( $colors, 0, 24 ) );
		}

		$sizes = self::flatten_node( $settings['typography']['fontSizes'] ?? [] );
		$fs    = [];
		foreach ( $sizes as $s ) {
			$slug = (string) ( is_array( $s ) ? ( $s['slug'] ?? '' ) : '' );
			if ( '' !== $slug ) {
				$fs[] = $slug;
			}
		}
		if ( $fs ) {
			$lines[] = 'theme.json font sizes: ' . implode( ', ', array_slice( $fs, 0, 16 ) );
		}

		$fonts = self::flatten_node( $settings['typography']['fontFamilies'] ?? [] );
		$ff    = [];
		foreach ( $fonts as $f ) {
			$slug = '';
			if ( is_array( $f ) ) {
				$slug = (string) ( $f['slug'] ?? ( $f['name'] ?? '' ) );
			}
			if ( '' !== $slug ) {
				$ff[] = $slug;
			}
		}
		if ( $ff ) {
			$lines[] = 'theme.json font families: ' . implode( ', ', array_slice( $ff, 0, 12 ) );
		}

		return $lines;
	}

	/**
	 * Привести узел theme.json к плоскому списку: если это карта {default:[..],custom:[..]}
	 * — склеиваем подсписки; если уже список — возвращаем как есть.
	 */
	private static function flatten_node( $node ): array {
		if ( ! is_array( $node ) ) {
			return [];
		}
		if ( isset( $node['default'] ) || isset( $node['custom'] ) ) {
			$out = [];
			foreach ( [ 'default', 'custom' ] as $k ) {
				if ( isset( $node[ $k ] ) && is_array( $node[ $k ] ) ) {
					$out = array_merge( $out, array_values( $node[ $k ] ) );
				}
			}
			return $out;
		}
		return array_values( $node );
	}

	/** Список относительных путей CSS-файлов активной темы (ограниченное число). */
	private static function theme_css_files(): array {
		if ( ! function_exists( 'get_stylesheet_directory' ) ) {
			return [];
		}
		$dir = get_stylesheet_directory();
		if ( ! is_dir( $dir ) ) {
			return [];
		}
		$out    = [];
		$limits = 12;
		// Корневые *.css + типовые подкаталоги assets/css, css, styles.
		$candidates = glob( trailingslashit( $dir ) . '*.css' ) ?: [];
		foreach ( [ 'assets/css', 'css', 'styles', 'inc/css' ] as $sub ) {
			if ( is_dir( trailingslashit( $dir ) . $sub ) ) {
				$candidates = array_merge( $candidates, glob( trailingslashit( $dir ) . $sub . '/*.css' ) ?: [] );
			}
		}
		foreach ( array_slice( $candidates, 0, $limits ) as $path ) {
			$rel = ltrim( str_replace( $dir, '', $path ), '/' );
			$out[] = $rel;
		}
		return $out;
	}

	/** Зарегистрированные семейства шрифтов через wp_fonts() (если доступно). */
	private static function registered_fonts(): array {
		if ( ! function_exists( 'wp_fonts' ) ) {
			return [];
		}
		$names = [];
		try {
			$registry = wp_fonts();
			if ( is_object( $registry ) && method_exists( $registry, 'get_registered' ) ) {
				// get_registered() возвращает карту: slug => WP_Font_Family|массив.
				foreach ( (array) $registry->get_registered() as $slug => $font ) {
					$name = '';
					if ( is_object( $font ) && method_exists( $font, 'get_name' ) ) {
						$name = (string) $font->get_name();
					} elseif ( is_array( $font ) ) {
						$name = (string) ( $font['name'] ?? $slug );
					} else {
						$name = (string) $slug;
					}
					if ( '' !== $name ) {
						$names[] = $name;
					}
				}
			}
		} catch ( \Throwable $e ) {
			return [];
		}
		return array_slice( array_values( array_unique( $names ) ), 0, 10 );
	}

	/**
	 * Кастомные свойства (переменные) из блока :root в style.css темы.
	 * Читаем только theme stylesheet (не дочернюю), сканируем на `--name:` в пределах :root{}.
	 */
	private static function root_css_vars(): array {
		if ( ! function_exists( 'get_stylesheet_file' ) ) {
			return [];
		}
		$file = get_stylesheet_file();
		if ( ! is_readable( $file ) ) {
			return [];
		}
		// Ограничиваем чтение: берём первые 64 КБ — обычно :root в начале.
		$raw = file_get_contents( $file, false, null, 0, 65536 );
		if ( empty( $raw ) ) {
			return [];
		}
		$vars = [];
		if ( preg_match( '/:root[^{]*\{([^}]*)\}/s', $raw, $m ) ) {
			if ( preg_match_all( '/(--[a-zA-Z0-9_-]+)\s*:/', $m[1], $names ) ) {
				$vars = $names[1];
			}
		}
		// Если в style.css :root нет — не ищем дальше (дешевле, чем рекурсия по всем CSS).
		return array_slice( array_values( array_unique( $vars ) ), 0, self::MAX_ROOT_VARS );
	}

	/**
	 * SEO: активные плагины и наличие SEO-плагина (Yoast / Rank Math / AIOSEO).
	 * Модели важно configure через API найденного плагина, а не хардкодить meta.
	 */
	private static function seo_pack( array $site_context ): string {
		$names = [];
		foreach ( (array) ( $site_context['plugins'] ?? [] ) as $p ) {
			$label = trim( (string) ( $p['name'] ?? $p['file'] ?? '' ) );
			if ( '' !== $label ) {
				$names[] = $label;
			}
		}
		$lines = [];
		$hay   = '';
		foreach ( (array) ( $site_context['plugins'] ?? [] ) as $p ) {
			$hay .= mb_strtolower( (string) ( $p['file'] ?? '' ) . ' ' . (string) ( $p['name'] ?? '' ) ) . ' ';
		}
		$seo_plugin = '';
		if ( false !== mb_strpos( $hay, 'wordpress-seo' ) || false !== mb_strpos( $hay, 'yoast' ) ) {
			$seo_plugin = 'Yoast SEO';
		} elseif ( false !== mb_strpos( $hay, 'seo-by-rank-math' ) || false !== mb_strpos( $hay, 'rank math' ) ) {
			$seo_plugin = 'Rank Math';
		} elseif ( false !== mb_strpos( $hay, 'all-in-one-seo' ) ) {
			$seo_plugin = 'All in One SEO';
		}
		if ( $seo_plugin ) {
			$lines[] = 'SEO plugin active: ' . $seo_plugin . ' — configure it via its options/hooks; do NOT hardcode meta tags in templates.';
		} else {
			$lines[] = 'No SEO plugin detected — meta tags, schema, sitemaps are not handled. For complex SEO tasks, a dedicated plugin (Yoast, Rank Math, AIOSEO) is usually the best solution.';
		}
		if ( $names ) {
			$lines[] = 'Active plugins: ' . implode( ', ', array_slice( $names, 0, 20 ) );
		}
		return implode( "\n", $lines );
	}

	/**
	 * Content: публичные типы записей и навигационные меню — чтобы агент создавал
	 * записи в правильных типах и трогал реальные пункты меню.
	 */
	private static function content_pack(): string {
		$lines = [];
		if ( function_exists( 'get_post_types' ) ) {
			$types = get_post_types( [ 'public' => true ], 'names' );
			$types = array_values( array_filter( (array) $types, static fn( $t ) => 'attachment' !== $t ) );
			if ( $types ) {
				$lines[] = 'Public post types: ' . implode( ', ', array_slice( $types, 0, 15 ) );
			}
		}
		if ( function_exists( 'has_nav_menu' ) && function_exists( 'get_nav_menu_locations' ) ) {
			$locations = get_nav_menu_locations();
			if ( $locations ) {
				$parts = [];
				foreach ( $locations as $loc => $menu_id ) {
					$menu = function_exists( 'wp_get_nav_menu_object' ) ? wp_get_nav_menu_object( $menu_id ) : null;
					$parts[] = $loc . '=' . ( $menu ? $menu->name : '#' . $menu_id );
				}
				$lines[] = 'Menu locations: ' . implode( ', ', $parts );
			}
		}
		return implode( "\n", $lines );
	}
}
