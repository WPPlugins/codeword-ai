<?php
/**
 * VibeWP_SiteSnapshot — контекст-снимок сайта (п.21, Фаза 4).
 *
 * Паспорт сайта: что это за сайт — тема, плагины, страницы, меню. Создаётся при активации
 * плагина, хранится как опция WP. При каждом новом запросе агент получает снимок
 * (представление о сайте), но не опирается на него полностью — для актуальных данных
 * используются инструменты (fs_list, fs_read, wp_context).
 *
 * 25b: файловую структуру темы снимок НЕ перечисляет. Во-первых, она уже приходит в
 * # ACTIVE THEME MAP и в RepoMap (п.25) — дубль стоил 2957 из 4186 байт промпта.
 * Во-вторых, секция template_parts показывала мёртвые для блочной темы файлы как
 * живые, и агент по снимку шёл править не тот файл. Остались только счётчики
 * (theme.file_counts); инвалидация прежняя: theme_files_hash() входит в fingerprint.
 *
 * Умная инвалидация: сравнивает fingerprint (тема + WP + плагины + хэш файлов темы)
 * с текущим состоянием. При несовпадении — автоматическая перестройка.
 *
 * Настройки (через VibeWP_Config):
 *   - snapshot_enabled   — включить/выключить снимок (default: true)
 *   - snapshot_freshness — максимальный возраст снимка в секундах (default: 3600)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_SiteSnapshot {

	/** Опция WP с снимком. */
	const OPTION = 'vibecodewp_site_snapshot';

	/** Структура снимка. */
	private ?array $snapshot = null;

	/**
	 * Получить снимок (с проверкой актуальности).
	 * Основной метод для использования в агенте.
	 */
	public function get(): array {
		if ( ! VibeWP_Config::snapshot_enabled() ) {
			return [];
		}

		// 1) Instance-кэш (в рамках запроса).
		if ( null !== $this->snapshot ) {
			return $this->snapshot;
		}

		// 2) Читаем из опции.
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) || empty( $stored['data'] ) || empty( $stored['fingerprint'] ) ) {
			// Снимка нет или он битый — строим заново.
			return $this->rebuild_data();
		}

		// 3) Проверяем актуальность по fingerprint.
		$current_fingerprint = $this->fingerprint();
		if ( $stored['fingerprint'] !== $current_fingerprint ) {
			// Fingerprint изменился — перестраиваем.
			return $this->rebuild_data();
		}

		// 4) Проверяем возраст (freshness).
		$built_at = (int) ( $stored['built_at'] ?? 0 );
		$max_age  = VibeWP_Config::snapshot_freshness();
		if ( $max_age > 0 && ( time() - $built_at ) > $max_age ) {
			// Снимок устарел — перестраиваем.
			return $this->rebuild_data();
		}

		// 5) Снимок актуален.
		$this->snapshot = $stored['data'];
		return $this->snapshot;
	}

	/**
	 * Принудительная перестройка снимка.
	 * Используется при активации плагина или по запросу из UI.
	 *
	 * Возвращает обёртку опции целиком (data / fingerprint / built_at) — так UI
	 * показывает возраст и подпись сборки. Наружу для агента всегда идёт
	 * структура снимка: get() разворачивает обёртку сам (v0.7.4, п.21d).
	 */
	public function rebuild(): array {
		if ( ! VibeWP_Config::snapshot_enabled() ) {
			return [];
		}

		$data = $this->build();
		$stored = [
			'data'        => $data,
			'fingerprint' => $this->fingerprint(),
			'built_at'    => time(),
		];
		update_option( self::OPTION, $stored, false );
		$this->snapshot = $data;
		return $stored;
	}

	/**
	 * Перестроить и вернуть именно структуру снимка — единый формат для всех
	 * веток get(). Без этого get() на промахе кэша возвращал обёртку
	 * data/fingerprint вместо самого снимка (двойной слой в # SITE SNAPSHOT).
	 */
	private function rebuild_data(): array {
		$this->rebuild();
		return (array) $this->snapshot;
	}

	/**
	 * Собрать снимок (без сохранения).
	 */
	private function build(): array {
		return [
			'site'    => $this->collect_site_info(),
			'theme'   => $this->collect_theme_info(),
			'plugins' => $this->collect_plugins(),
			'pages'   => $this->collect_pages(),
			'menus'   => $this->collect_menus(),
		];
	}

	/**
	 * Сохранить снимок в опцию.
	 */
	private function save( array $data ): void {
		$stored = [
			'data'        => $data,
			'fingerprint' => $this->fingerprint(),
			'built_at'    => time(),
		];
		update_option( self::OPTION, $stored, false ); // autoload = false (большой массив).
	}

	/**
	 * Fingerprint для инвалидации: тема + WP + плагины + хэш файлов темы.
	 * При изменении любого из этих параметров fingerprint меняется.
	 */
	private function fingerprint(): string {
		$parts = [];

		// Тема.
		if ( function_exists( 'wp_get_theme' ) ) {
			$parts[] = (string) wp_get_theme()->get_stylesheet();
			$parts[] = (string) wp_get_theme()->get( 'Version' );
		}

		// WP version.
		if ( function_exists( 'get_bloginfo' ) ) {
			$parts[] = (string) get_bloginfo( 'version' );
		}

		// Плагины.
		if ( function_exists( 'get_option' ) ) {
			$active = (array) get_option( 'active_plugins', [] );
			sort( $active );
			$parts[] = implode( ',', $active );
		}

		// Хэш файлов темы (быстрая проверка изменений).
		$parts[] = $this->theme_files_hash();

		// Версия плагина: снимок хранится в опции и переживает обновление кода, а
		// формат его секций меняется (25b убрал theme_files). Без этой строки старый
		// дамп отдавался бы до истечения snapshot_freshness, «почему-то» показывая
		// то, чего сборка уже не формирует.
		$parts[] = defined( 'VIBECODEWP_VERSION' ) ? (string) VIBECODEWP_VERSION : '0';

		return substr( md5( implode( '|', $parts ) ), 0, 12 );
	}

	/**
	 * Хэш списка файлов темы (имена + размеры).
	 * Быстрая проверка: если добавился/удалился/изменился файл — хэш меняется.
	 */
	private function theme_files_hash(): string {
		if ( ! function_exists( 'wp_get_theme' ) ) {
			return '';
		}
		$theme = wp_get_theme();
		$slug  = $theme->get_stylesheet();
		// Каталог темы берём у ядра: темы не обязаны жить в WP_CONTENT_DIR/themes.
		$abs   = $theme->get_stylesheet_directory();
		if ( ! is_dir( $abs ) ) {
			return '';
		}

		$files = [];
		// 'parts' обязателен: в блочной теме канонические template-part'ы живут там,
		// и без него добавление parts/header.html снимок не инвалидировало бы.
		$dirs  = [ 'templates', 'parts', 'template-parts', 'patterns' ];
		foreach ( $dirs as $dir ) {
			$full = $abs . '/' . $dir;
			if ( ! is_dir( $full ) ) {
				continue;
			}
			foreach ( new DirectoryIterator( $full ) as $fi ) {
				if ( $fi->isDot() || $fi->isDir() ) {
					continue;
				}
				$ext = strtolower( $fi->getExtension() );
				if ( ! in_array( $ext, [ 'html', 'php' ], true ) ) {
					continue;
				}
				$files[] = $dir . '/' . $fi->getFilename() . ':' . $fi->getSize();
			}
		}

		// Корневые файлы темы (functions.php, style.css, theme.json).
		foreach ( [ 'functions.php', 'style.css', 'theme.json' ] as $root_file ) {
			$path = $abs . '/' . $root_file;
			if ( is_file( $path ) ) {
				$files[] = $root_file . ':' . filesize( $path );
			}
		}

		sort( $files );
		return substr( md5( implode( ',', $files ) ), 0, 8 );
	}

	/* ---------- СБОР ДАННЫХ ---------- */

	/**
	 * Базовая информация о сайте.
	 */
	private function collect_site_info(): array {
		return [
			'title'               => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '',
			'tagline'             => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'description' ) : '',
			'url'                 => function_exists( 'home_url' ) ? (string) home_url() : '',
			'wp_version'          => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '',
			'permalink_structure' => (string) get_option( 'permalink_structure', '' ),
			'page_on_front'       => (int) get_option( 'page_on_front', 0 ),
			'show_on_front'       => (string) get_option( 'show_on_front', 'posts' ),
		];
	}

	/**
	 * Информация об активной теме.
	 */
	private function collect_theme_info(): array {
		if ( ! function_exists( 'wp_get_theme' ) ) {
			return [];
		}
		$theme = wp_get_theme();
		return [
			'slug'           => (string) $theme->get_stylesheet(),
			'name'           => (string) $theme->get( 'Name' ),
			'version'        => (string) $theme->get( 'Version' ),
			'is_block_theme' => function_exists( 'wp_is_block_theme' ) ? (bool) wp_is_block_theme() : false,
			'parent'         => $theme->parent() ? (string) $theme->parent()->get_stylesheet() : null,
			// 25b: вместо перечисления файлов — только счётчики.
			'file_counts'    => $this->count_theme_files( (string) $theme->get_stylesheet() ),
		];
	}

	/**
	 * Число файлов темы по ключевым директориям.
	 *
	 * 25b: имена файлов без путей и связей ничего не решали (для связей есть
	 * site_map scope=components), а listing template-parts/ вводил в заблуждение:
	 * в блочной теме те файлы мёртвые, правка по ним не меняет страницу. Здесь —
	 * только количество, оно занимает ~60 байт и даёт не-UI задаче ориентир
	 * «карта темы вообще есть, за деталями — site_map».
	 */
	private function count_theme_files( string $slug ): array {
		// Путь каталога темы — от ядра, а не склейка WP_CONTENT_DIR.'/themes'.
		$abs  = wp_get_theme( $slug )->get_stylesheet_directory();
		$out  = [];
		$dirs = [ 'templates' => 'templates', 'patterns' => 'patterns', 'parts' => 'parts' ];

		foreach ( $dirs as $key => $dir ) {
			if ( ! is_dir( $abs . '/' . $dir ) ) {
				continue;
			}
			$n = 0;
			foreach ( new DirectoryIterator( $abs . '/' . $dir ) as $fi ) {
				if ( ! $fi->isDot() && $fi->isFile() && preg_match( '~\.(html|php|json)$~', strtolower( $fi->getFilename() ) ) ) {
					$n++;
				}
			}
			$out[ $key ] = $n;
		}

		// В классической теме канонического parts/ нет — там считаются template-parts/.
		if ( ! isset( $out['parts'] ) && is_dir( $abs . '/template-parts' ) ) {
			$n = 0;
			foreach ( new DirectoryIterator( $abs . '/template-parts' ) as $fi ) {
				if ( ! $fi->isDot() && $fi->isFile() && preg_match( '~\.(html|php)$~', strtolower( $fi->getFilename() ) ) ) {
					$n++;
				}
			}
			$out['parts'] = $n;
		}

		return $out;
	}

	/**
	 * Активные плагины.
	 */
	private function collect_plugins(): array {
		$active = (array) get_option( 'active_plugins', [] );
		if ( empty( $active ) ) {
			return [];
		}

		$all = [];
		if ( function_exists( 'get_plugins' ) ) {
			$all = (array) get_plugins();
		}

		$plugins = [];
		foreach ( $active as $p ) {
			$plugins[] = [
				'file'    => (string) $p,
				'name'    => (string) ( $all[ $p ]['Name'] ?? $p ),
				'version' => (string) ( $all[ $p ]['Version'] ?? '' ),
			];
		}
		return $plugins;
	}

	/**
	 * Опубликованные страницы (до 50 штук).
	 */
	private function collect_pages(): array {
		if ( ! function_exists( 'get_posts' ) ) {
			return [];
		}
		$posts = get_posts( [
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'posts_per_page' => 50,
			'orderby'        => 'title',
			'order'          => 'ASC',
		] );
		$pages = [];
		foreach ( $posts as $post ) {
			$pages[] = [
				'id'       => $post->ID,
				'title'    => $post->post_title,
				'slug'     => $post->post_name,
				'template' => (string) get_post_meta( $post->ID, '_wp_page_template', true ),
			];
		}
		return $pages;
	}

	/**
	 * Меню навигации.
	 */
	private function collect_menus(): array {
		if ( ! function_exists( 'wp_get_nav_menus' ) ) {
			return [];
		}
		$menus = wp_get_nav_menus( [ 'hide_empty' => true ] );
		if ( empty( $menus ) ) {
			return [];
		}
		$result = [];
		foreach ( $menus as $menu ) {
			$items = wp_get_nav_menu_items( $menu->term_id );
			$result[] = [
				'id'    => $menu->term_id,
				'name'  => $menu->name,
				'slug'  => $menu->slug,
				'items' => is_array( $items ) ? count( $items ) : 0,
			];
		}
		return $result;
	}

	/**
	 * Удалить снимок (при деактивации/удалении плагина).
	 */
	public static function delete(): void {
		delete_option( self::OPTION );
	}
}
