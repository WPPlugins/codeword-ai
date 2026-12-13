<?php
/**
 * VibeWP_RepoMap — расширенная repo-карта сайта (п.25, Фаза 4).
 *
 * Базовый уровень (`site_map`, v0.5.6) умел показывать только плоский список файлов
 * активной темы. Здесь — следующий уровень, который нужен агенту, чтобы не ходить
 * каскадом fs_list/fs_grep и не править «мёртвую» копию файла:
 *
 *   1. ДЕРЕВО ЗА ПРЕДЕЛАМИ ТЕМЫ: mu-plugins, активные и неактивные плагины,
 *      установленные темы, uploads, структура wp-content (только директории, без свала файлов);
 *   2. СИГНАТУРЫ И СВЯЗИ КОМПОНЕНТОВ: template-part → реальный файл → какие шаблоны его
 *      используют, pattern → slug/title → где подключён, PHP-символы и add_action/add_filter,
 *      переопределения из БД (wp_template / wp_template_part перекрывают файл темы);
 *   3. ЦЕЛЕВАЯ ВЫДАЧА ПО ЗАДАЧЕ: `focus` (текст задачи или ключевые слова, включая русские)
 *      оставляет только релевантные узлы в пределах лимита.
 *
 * Риск этого пункта — раздувание промпта, поэтому:
 *   - в промпт по умолчанию ничего не добавляется (`repomap_in_prompt` = false);
 *   - полная карта собирается один раз и кэшируется трансиентом с fingerprint;
 *   - у каждой секции свой лимит, факт среза возвращается в `limited`.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-vibewp-toolshelpers.php';

class VibeWP_RepoMap {

	use VibeWP_Tools_Helpers;

	const SCOPE_THEME      = 'theme';
	const SCOPE_COMPONENTS = 'components';
	const SCOPE_SITE       = 'site';
	const SCOPE_ALL        = 'all';

	/** Допустимые значения scope. */
	const SCOPES = [ self::SCOPE_THEME, self::SCOPE_COMPONENTS, self::SCOPE_SITE, self::SCOPE_ALL ];

	/** Префикс трансиента полного дерева. */
	const TRANSIENT_PREFIX = 'vibecodewp_repomap_';

	/**
	 * Каталоги FSE-компонентов в порядке фактического разрешения WordPress.
	 * `parts/` — канонический каталог template-part блочной темы; `template-parts/`
	 * в классических темах используется через get_template_part(), и для FSE он
	 * НЕ подключается — именно там живут «мёртвые» копии, созданные агентом.
	 */
	const PART_DIRS = [ 'parts', 'template-parts' ];

	/** Каталог pattern'ов блочной темы. */
	const PATTERN_DIR = 'patterns';

	/** Шаблонные каталоги, которые не считаются «сиротами» (иерархия WP резолвит их по имени). */
	const HIERARCHY_DIRS = [ 'templates', 'styles' ];

	/** Сколько «мёртвых» файлов и переопределений из БД показывать в секции. */
	const MAX_FLAGGED = 12;

	/** Каталоги самого плагина: для агента закрыты (п.8a), в дереве — только отметка. */
	const SELF_DIRS = [ 'vibecodewp', 'vibewp' ];

	/**
	 * Русские/английские синонимы для целевой выдачи: пользователь пишет «шапка»,
	 * а файлы и слаги — `header`. Без этого focus на русском не находил бы ничего.
	 */
	const SYNONYMS = [
		'шапк'          => 'header',
		'хедер'         => 'header',
		'подвал'        => 'footer',
		'футер'         => 'footer',
		'меню'          => 'nav',
		'навиг'         => 'nav',
		'сайдбар'       => 'sidebar',
		'боков'         => 'sidebar',
		'колонк'        => 'column',
		'секци'         => 'section',
		'блок'          => 'block',
		'кнопо'         => 'button',
		'кнопк'         => 'button',
		'форм'          => 'form',
		'заявк'         => 'form',
		'поиск'         => 'search',
		'архив'         => 'archive',
		'запис'         => 'single',
		'стран'         => 'page',
		'главн'         => 'home',
		'новост'        => 'posts',
		'картинк'       => 'image',
		'изображен'     => 'image',
		'логотип'       => 'logo',
		'зголовок'      => 'heading',
		'заголовок'     => 'heading',
		'титул'         => 'title',
		'цвет'          => 'color',
		'фон'           => 'background',
		'тень'          => 'shadow',
		'отступ'        => 'spacing',
		'сетк'          => 'grid',
		'видео'         => 'video',
		'галер'         => 'gallery',
		'слайдер'       => 'slider',
		'аккорде'       => 'accordion',
		'таблиц'        => 'table',
		'корзин'        => 'cart',
		'товар'         => 'product',
		'цен'           => 'price',
		'регистрац'     => 'register',
		'вход'          => 'login',
		'куки'          => 'cookie',
		'контакт'       => 'contact',
		'телефон'       => 'phone',
		'почт'          => 'mail',
		'соцсет'        => 'social',
		'перевод'       => 'lang',
		'язык'          => 'lang',
		'тема оформлен' => 'style',
		'иконк'         => 'icon',
		'ссылк'         => 'link',
		'виджет'        => 'widget',
	];

	private array $caps;
	private ?array $cached = null;

	public function __construct() {
		$this->init_paths();
		$this->caps = VibeWP_Config::repomap_caps();
	}

	/* ---------- ПУБЛИЧНОЕ API ---------- */

	/**
	 * Точка входа инструмента `site_map` для расширенных scope'ов.
	 *
	 * @param array $args scope|focus|limit
	 */
	public function view( array $args ): array {
		$scope = strtolower( trim( (string) ( $args['scope'] ?? self::SCOPE_THEME ) ) );
		if ( ! in_array( $scope, self::SCOPES, true ) ) {
			return $this->tool_error(
				'unknown_scope',
				'Неизвестный scope: ' . $scope . '. Допустимо: theme, components, site, all.',
				'scope="components" — связи компонентов темы, scope="site" — дерево вне темы, scope="all" — сводка всего.'
			);
		}
		if ( ! VibeWP_Config::repomap_enabled() && self::SCOPE_THEME !== $scope ) {
			return $this->tool_error(
				'repomap_disabled',
				'Расширенная repo-карта отключена настройкой repomap_enabled.',
				'Используй scope="theme" или включи repomap_enabled в config.php.'
			);
		}

		$focus = trim( (string) ( $args['focus'] ?? '' ) );
		$limit = $this->focus_limit( $args['limit'] ?? null );

		$out = [ 'ok' => true, 'scope' => $scope ];

		// scope=theme остаётся совместимым: старые ключи не трогаем, дерево добавляем,
		// только если его явно попросили через focus (тогда нужна связная выдача).
		if ( self::SCOPE_THEME === $scope ) {
			$out = array_merge( $out, $this->theme_map() );
			if ( '' === $focus ) {
				return $out;
			}
		}

		$full = $this->full();

		// Срез по бюджетам делается проекцией здесь, а не при сборке: полная карта
		// лежит в кэше и используется фокусом целиком, иначе focus иска бы по
		// уже обрубленным данным.
		$limited = $full['limited'];

		// scope=all без focus — сводка, а не дамп всего дерева (защита от раздувания).
		if ( self::SCOPE_ALL === $scope && '' === $focus ) {
			return $out + [
				'stats' => $full['stats'],
				'sections_available' => [ 'components', 'symbols', 'site' ],
				'next_action' => 'Передай focus (текст задачи) или сузь scope до components/site.',
			];
		}

		$sections = [
			'components' => self::SCOPE_COMPONENTS === $scope || self::SCOPE_ALL === $scope,
			'symbols'    => self::SCOPE_ALL === $scope,
			'site'       => self::SCOPE_SITE === $scope || self::SCOPE_ALL === $scope,
		];

		if ( '' !== $focus ) {
			// Целевая выдача: узлы со всего дерева, отранжированные по задаче.
			$out['focus'] = $this->focus_result( $full, $focus, $limit );
			$out['stats'] = $full['stats'];
			if ( empty( $out['focus']['matched'] ) ) {
				$out['next_action'] = 'Совпадений нет: убери лишние слова из focus или вызови scope="components" / scope="site" без него.';
			}
			return $out;
		}

		if ( $sections['components'] ) {
			$out['components'] = $this->project_components( $full['components'], $limited );
		}
		if ( $sections['symbols'] ) {
			$out['symbols'] = $this->project_symbols( $full['symbols'], $limited );
		}
		if ( $sections['site'] ) {
			$out['site'] = $this->project_site( $full['site'], $limited );
		}
		$out['stats']   = $full['stats'];
		$out['limited'] = $limited;
		return $out;
	}

	/**
	 * Базовая карта активной темы — прежнее поведение `site_map` без параметров:
	 * плоский (не рекурсивный) список templates/template-parts/patterns + главная.
	 * Формат намеренно не меняется: этот блок уже много живых прогонов.
	 *
	 * Из состава `files` убраны файлы, которые ни на одной странице не рендерятся
	 * (Фаза C) — снимок попадает в системный промпт каждой UI-задачи.
	 */
	public function theme_map(): array {
		$theme  = wp_get_theme();
		$slug   = (string) $theme->get_stylesheet();
		$base   = 'wp-content/themes/' . $slug;
		$abs    = $this->wp_root . $base;
		$groups = [ 'templates' => [], 'template-parts' => [], 'patterns' => [] ];
		foreach ( $groups as $dir => $_ ) {
			$full = $abs . '/' . $dir;
			if ( ! is_dir( $full ) ) {
				continue;
			}
			foreach ( new DirectoryIterator( $full ) as $fi ) {
				if ( $fi->isDot() || $fi->isDir() ) {
					continue;
				}
				if ( ! in_array( strtolower( $fi->getExtension() ), [ 'html', 'php' ], true ) ) {
					continue;
				}
				$groups[ $dir ][] = [
					'path' => $base . '/' . $dir . '/' . $fi->getFilename(),
					'size' => $fi->getSize(),
				];
			}
		}
		$front = (int) get_option( 'page_on_front' );
		$map   = [
			'theme'      => $slug,
			'files'      => array_merge( $groups['templates'], $groups['template-parts'], $groups['patterns'] ),
			'front_page' => [
				'id'   => $front,
				'path' => $front > 0 ? get_permalink( $front ) : null,
			],
		];
		return VibeWP_Config::repomap_enabled() ? $this->drop_unrendered( $map ) : $map;
	}

	/**
	 * Убирает из снимка файлы, правка в которых не видна на сайте: pattern'ы
	 * галереи темы, которые никто не подключает, и мёртвые копии parts.
	 * В #267 агент именно так правил созданный им patterns/hero-order.php: файл
	 * изменён, инструмент зелёный, а страница не изменилась.
	 *
	 * Полный список остаётся доступным через scope="components" — здесь только
	 * состав `files` плюс честный счётчик отброшенного.
	 */
	private function drop_unrendered( array $map ): array {
		$full  = $this->full();
		$live  = [];
		foreach ( (array) ( $full['components']['patterns'] ?? [] ) as $pattern ) {
			if ( (int) ( $pattern['used_count'] ?? 0 ) > 0 && '' !== (string) ( $pattern['file'] ?? '' ) ) {
				$live[] = (string) $pattern['file'];
			}
		}
		$dead = [];
		foreach ( (array) ( $full['components']['orphans'] ?? [] ) as $orphan ) {
			if ( '' !== (string) ( $orphan['path'] ?? '' ) ) {
				$dead[] = (string) $orphan['path'];
			}
		}
		$keep    = [];
		$skipped = 0;
		foreach ( (array) $map['files'] as $file ) {
			$path = (string) ( $file['path'] ?? '' );
			if ( in_array( $path, $dead, true ) || ( str_contains( $path, '/patterns/' ) && ! in_array( $path, $live, true ) ) ) {
				$skipped++;
				continue;
			}
			$keep[] = $file;
		}
		$map['files'] = $keep;
		if ( $skipped > 0 ) {
			$map['unrendered_skipped'] = $skipped;
			$map['note']               = 'в списке только те файлы, которые реально рендерятся; не рендерящиеся (галерея pattern\'ов, мёртвые копии) — в site_map scope="components"';
		}
		return $map;
	}

	/**
	 * Компактный текстовый дайджест для системного промпта (opt-in).
	 * Возвращает '' если говорить не о чем или бюджет слишком мал.
	 */
	public function digest_for( string $query = '', int $budget = 0 ): string {
		$budget = $budget > 0 ? $budget : $this->caps['prompt_budget'];
		$full   = $this->full();
		$lines  = [];

		$stats = $full['stats'];
		$lines[] = sprintf(
			'theme=%s%s | templates=%d parts=%d patterns=%d | mu-plugins=%d active-plugins=%d',
			$full['theme']['slug'],
			empty( $full['theme']['is_fse'] ) ? '' : ' (fse)',
			$stats['templates'],
			$stats['parts'],
			$stats['patterns'],
			$stats['mu_plugins'],
			$stats['plugins_active']
		);

		$pick = '' !== $query ? $this->focus_result( $full, $query, min( 8, $this->caps['focus_limit'] ) ) : null;
		if ( $pick ) {
			foreach ( $pick['matched'] as $node ) {
				$lines[] = sprintf( '%s: %s -> %s', $node['kind'], $node['name'], $node['path'] );
			}
		} else {
			foreach ( array_slice( $full['components']['parts'], 0, 6 ) as $part ) {
				$lines[] = sprintf(
					'part:%s -> %s (used_by: %s%s)',
					$part['slug'],
					$part['file'],
					implode( ',', array_slice( (array) ( $part['used_by'] ?? [] ), 0, 3 ) ) ?: '-',
					empty( $part['pattern'] ) ? '' : ' -> pattern ' . $part['pattern']
				);
			}
		}

		foreach ( array_slice( $full['components']['orphans'], 0, 4 ) as $orphan ) {
			$lines[] = sprintf( 'orphan: %s — %s', $orphan['path'], $orphan['reason'] );
		}
		foreach ( array_slice( $full['components']['db_overrides'], 0, 4 ) as $override ) {
			$lines[] = sprintf( 'db_override: %s (%s) перекрывает файл темы', $override['slug'], $override['type'] );
		}

		$out   = '';
		$bytes = 0;
		foreach ( $lines as $line ) {
			$line = mb_substr( $line, 0, 240 );
			$add  = strlen( $line ) + 1;
			if ( $bytes + $add > $budget ) {
				$out .= "\n[... карта срезана бюджетом repomap_prompt_budget ...]";
				break;
			}
			$out   .= ( '' === $out ? '' : "\n" ) . $line;
			$bytes  += $add;
		}
		return $out;
	}

	/** Сброс кэша карты (используется тестами и после массовых правок). */
	public static function purge(): void {
		delete_transient( self::TRANSIENT_PREFIX . 'index' );
		foreach ( (array) get_option( 'vibecodewp_repomap_keys', [] ) as $key ) {
			delete_transient( (string) $key );
		}
		delete_option( 'vibecodewp_repomap_keys' );
	}

	/* ---------- ПОЛНАЯ КАРТА И КЭШ ---------- */

	/**
	 * Полная карта: instance-кэш → трансиент по fingerprint → сборка.
	 */
	private function full(): array {
		if ( null !== $this->cached ) {
			return $this->cached;
		}
		$fp     = $this->fingerprint();
		$key    = self::TRANSIENT_PREFIX . $fp;
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['map'] ) && is_array( $cached['map'] ) ) {
			$this->cached = $cached['map'];
			return $this->cached;
		}

		$map                  = $this->build();
		$map['fingerprint']   = $fp;
		$map['generated_at']  = time();
		$this->cached         = $map;

		// Ключей может быть несколько (старые fingerprint), храним список, чтобы чистить.
		$keys              = array_slice( (array) get_option( 'vibecodewp_repomap_keys', [] ), -8 );
		$keys[]            = $key;
		update_option( 'vibecodewp_repomap_keys', array_values( array_unique( $keys ) ), false );
		set_transient( $key, [ 'map' => $map ], max( 60, VibeWP_Config::repomap_ttl() ) );

		return $map;
	}

	/**
	 * Отпечаток: версия плагина + тема + версия WP + активные плагины + список файлов темы/mu-plugins
	 * (имя:size:mtime) + число кастомных шаблонов в БД + бюджеты. Меняется при любой правке
	 * структуры — старый трансиент автоматически перестаёт попадать в ключ.
	 */
	private function fingerprint(): string {
		global $wpdb;

		$parts   = [];
		// Версия и бюджеты входят в ключ: иначе после обновления плагина (формат карты
		// изменился) или правки repomap_* час ездили бы по старому кэшу.
		$parts[] = defined( 'VIBECODEWP_VERSION' ) ? (string) VIBECODEWP_VERSION : '0';
		$parts[] = (string) json_encode( $this->caps );
		$theme   = wp_get_theme();
		$parts[] = (string) $theme->get_stylesheet();
		$parts[] = (string) get_bloginfo( 'version' );
		$active  = (array) get_option( 'active_plugins', [] );
		sort( $active );
		$parts[] = implode( ',', $active );

		$slug = (string) $theme->get_stylesheet();
		$abs  = $this->content_dir . '/themes/' . $slug;
		$files = [];
		foreach ( array_merge( self::PART_DIRS, [ self::PATTERN_DIR, 'templates', 'styles' ] ) as $dir ) {
			foreach ( $this->walk( $abs . '/' . $dir, 2 ) as $file ) {
				$files[] = $dir . '/' . $this->rel( $file, $abs . '/' . $dir ) . ':' . $file->getSize() . ':' . $file->getMTime();
			}
		}
		foreach ( [ 'functions.php', 'style.css', 'theme.json' ] as $root_file ) {
			if ( is_file( $abs . '/' . $root_file ) ) {
				$files[] = $root_file . ':' . filesize( $abs . '/' . $root_file ) . ':' . filemtime( $abs . '/' . $root_file );
			}
		}
		sort( $files );
		$parts[] = substr( md5( implode( ',', $files ) ), 0, 10 );

		$mu = glob( $this->content_dir . '/mu-plugins/*.php' ) ?: [];
		sort( $mu );
		$parts[] = implode( ',', array_map( 'basename', $mu ) );

		$parts[] = (string) $this->count_posts_type( 'wp_template' ) . '/' . $this->count_posts_type( 'wp_template_part' );

		// Контент записей тоже входит в карту (rendered_in у pattern'ов), поэтому
		// в отпечаток берётся число опубликованных записей и дата последней правки:
		// иначе вставка блока на страницу час не попадала бы в связи.
		$last_modified = (string) $wpdb->get_var( "SELECT post_modified FROM {$wpdb->posts} WHERE post_status = 'publish' ORDER BY post_modified DESC LIMIT 1" );
		$parts[]       = $this->count_posts_type( 'page' ) . '/' . $this->count_posts_type( 'post' ) . '/' . $last_modified;

		return substr( md5( implode( '|', $parts ) ), 0, 12 );
	}

	/**
	 * Сборка полной карты.
	 */
	private function build(): array {
		$limited    = [];
		$theme      = wp_get_theme();
		$slug       = (string) $theme->get_stylesheet();
		$theme_abs  = $this->content_dir . '/themes/' . $slug;
		$theme_base = 'wp-content/themes/' . $slug;

		$components = $this->collect_components( $theme_abs, $theme_base, $slug );
		$symbols    = $this->collect_symbols( $theme_abs, $limited );
		$site       = $this->collect_site();

		return [
			'theme' => [
				'slug'           => $slug,
				'name'           => (string) $theme->get( 'Name' ),
				'parent'         => $theme->parent() ? (string) $theme->parent()->get_stylesheet() : null,
				'is_fse'         => function_exists( 'wp_is_block_theme' ) ? (bool) wp_is_block_theme() : false,
				'path'           => $theme_base,
			],
			'components' => $components,
			'symbols'    => $symbols,
			'site'       => $site,
			'stats'      => [
				'templates'      => count( $components['templates'] ),
				'parts'          => count( $components['parts'] ),
				'patterns'       => count( $components['patterns'] ),
				'orphans'        => count( $components['orphans'] ),
				'db_overrides'   => count( $components['db_overrides'] ),
				'symbols'        => count( $symbols['declarations'] ) + count( $symbols['hooks'] ),
				'mu_plugins'     => count( $site['mu_plugins'] ),
				'plugins_active' => count( $site['plugins_active'] ),
				'themes_installed' => count( $site['themes_installed'] ),
			],
			'limited' => $limited,
		];
	}

	/* ---------- 2. СВЯЗИ И СИГНАТУРЫ КОМПОНЕНТОВ ---------- */

	/**
	 * Template-part'ы, patterns, шаблоны и связи между ними.
	 */
	private function collect_components( string $theme_abs, string $theme_base, string $slug ): array {
		$part_files    = [];   // slug => [[файл, ссылки, canonical?]]
		$pattern_files = [];   // slug => метаданные + ссылки

		// 1) Файлы частей: parts/ приоритетнее template-parts/ (FSE резолвит slug из parts/).
		// Ссылки вынимаются сразу и содержимое не хранится: в кэше живёт только карта,
		// иначе трансиент темы со 100+ pattern'ами весил бы сотни килобайт.
		foreach ( self::PART_DIRS as $i => $dir ) {
			foreach ( $this->walk( $theme_abs . '/' . $dir, 2 ) as $file ) {
				if ( 'html' !== strtolower( $file->getExtension() ) ) {
					continue;
				}
				$rel  = $dir . '/' . $this->rel( $file->getPathname(), $theme_abs . '/' . $dir );
				$p    = $theme_base . '/' . $rel;
				$key  = $this->base_name( $file->getFilename() );
				$refs = $this->parse_refs( (string) $this->read_small( $file->getPathname() ) );
				$part_files[ $key ][] = [
					'file'      => $p,
					'canonical' => 0 === $i,
					'size'      => $file->getSize(),
					'parts'     => $refs['parts'],
					'patterns'  => $refs['patterns'],
					'blocks'    => $refs['blocks'],
				];
			}
		}

		// 2) Patterns: Title/Slug/Categories — из шапки файла, а ссылки — из всего файла:
		//    template-part в чужих pattern'ах встречается ниже шапки, и при разборе
		//    первых 4 КБ связи терялись (компонент выглядел «никем не используемым»).
		foreach ( $this->walk( $theme_abs . '/' . self::PATTERN_DIR, 2 ) as $file ) {
			if ( 'php' !== strtolower( $file->getExtension() ) ) {
				continue;
			}
			$body     = (string) $this->read_small( $file->getPathname() );
			$head     = mb_substr( $body, 0, 4000 );
			$refs     = $this->parse_refs( $body );
			$pattern_slug = $this->header_field( $head, 'Slug' ) ?: ( $slug . '/' . $this->base_name( $file->getFilename() ) );
			$rel      = self::PATTERN_DIR . '/' . $this->rel( $file->getPathname(), $theme_abs . '/' . self::PATTERN_DIR );
			$pattern_files[ $pattern_slug ] = [
				'slug'       => $pattern_slug,
				'title'      => $this->header_field( $head, 'Title' ) ?: $this->base_name( $file->getFilename() ),
				'categories' => $this->header_field( $head, 'Categories' ) ?: '',
				'file'       => $theme_base . '/' . $rel,
				'parts'      => $refs['parts'],
				'patterns'   => $refs['patterns'],
			];
		}

		// 3) Шаблоны и styles: что они подключают.
		$templates = [];
		foreach ( [ 'templates', 'styles' ] as $dir ) {
			foreach ( $this->walk( $theme_abs . '/' . $dir, 2 ) as $file ) {
				if ( ! in_array( strtolower( $file->getExtension() ), [ 'html', 'json' ], true ) ) {
					continue;
				}
				$rel  = $dir . '/' . $this->rel( $file->getPathname(), $theme_abs . '/' . $dir );
				$body = (string) $this->read_small( $file->getPathname() );
				$refs = $this->parse_refs( $body );
				if ( 'templates' === $dir ) {
					$name = $this->base_name( $file->getFilename() );
					$templates[] = [
						'slug'     => $name,
						'file'     => $theme_base . '/' . $rel,
						'parts'    => $refs['parts'],
						'patterns' => $refs['patterns'],
					];
				}
			}
		}

		// 4) Кто подключает patterns (шаблоны, сами parts и другие patterns).
		$pattern_users = [];
		foreach ( $templates as $tpl ) {
			foreach ( $tpl['patterns'] as $ps ) {
				$pattern_users[ $ps ][] = $tpl['file'];
			}
		}
		foreach ( $part_files as $copies ) {
			foreach ( $copies as $copy ) {
				foreach ( $copy['patterns'] as $ps ) {
					$pattern_users[ $ps ][] = $copy['file'];
				}
			}
		}
		foreach ( $pattern_files as $ps => $meta ) {
			foreach ( $meta['patterns'] as $nested ) {
				$pattern_users[ $nested ][] = $meta['file'];
			}
		}

		// 4b) Кто подключает сами parts. Учёт только по templates давал бы ложные
		// «никем не используемые» компоненты: footer-columns и sidebar подключаются
		// из pattern'ов и из других parts.
		$part_users = [];
		foreach ( $templates as $tpl ) {
			foreach ( $tpl['parts'] as $used_slug ) {
				$part_users[ $used_slug ][] = $tpl['file'];
			}
		}
		foreach ( $part_files as $own_slug => $copies ) {
			foreach ( $copies as $copy ) {
				foreach ( $copy['parts'] as $nested ) {
					if ( $nested !== $own_slug ) {
						$part_users[ $nested ][] = $copy['file'];
					}
				}
			}
		}
		foreach ( $pattern_files as $meta ) {
			foreach ( $meta['parts'] as $nested ) {
				$part_users[ $nested ][] = $meta['file'];
			}
		}

		// 4c) Контент записей: страницы собираются pattern'ами. Без этой связи
		// агент правит файл темы, который на странице ни при чём (типичный кейс —
		// «поменяй блок на главной», где блок живёт в pattern'е, а не в templates).
		$content_users = $this->collect_content_refs();

		// 5) Сборка parts с разрешением в канонический файл и связью с pattern.
		$parts         = [];
		$canonical_of  = [];
		foreach ( $part_files as $part_slug => $copies ) {
			$canonical = $copies[0];
			foreach ( $copies as $copy ) {
				if ( ! empty( $copy['canonical'] ) ) {
					$canonical = $copy;
					break;
				}
			}
			$canonical_of[ $part_slug ] = $canonical['file'];
			$used_by       = array_values( array_unique( $part_users[ $part_slug ] ?? [] ) );
			$pattern_out   = null;
			if ( 1 === count( $canonical['patterns'] ) ) {
				$pattern_out = $canonical['patterns'][0];
			} elseif ( count( $canonical['patterns'] ) > 1 ) {
				// Несколько паттернов: предпочитать тот, что совпадает со слагом part
				// (например, parts/header.html → twentytwentyfive/header).
				$matched = null;
				foreach ( $canonical['patterns'] as $p ) {
					if ( false !== strrpos( $p, '/' . $part_slug ) ) {
						$matched = $p;
						break;
					}
				}
				$pattern_out = $matched ?? $canonical['patterns'][0];
			}
			$parts[] = [
				'slug'      => $part_slug,
				'file'      => $canonical['file'],
				'used_by'   => $used_by,
				'used_count' => count( $used_by ),
				'pattern'   => $pattern_out,
				'pattern_file' => $pattern_out && isset( $pattern_files[ $pattern_out ] ) ? $pattern_files[ $pattern_out ]['file'] : null,
				'blocks'    => array_values( array_unique( $canonical['blocks'] ) ),
				'copies'    => array_map( fn( $c ) => $c['file'], $copies ),
			];
		}
		usort( $parts, fn( $a, $b ) => $b['used_count'] <=> $a['used_count'] ?: strcmp( $a['slug'], $b['slug'] ) );

		// 6) Patterns: файл + кто подключает. Порядок — по числу реальных
		// подключений: при срезке до repomap_max_links наружу уходят связные
		// pattern'ы, а не первые по алфавиту (в tt5 их 98, а показывается 40).
		$patterns = [];
		foreach ( $pattern_files as $ps => $meta ) {
			$users          = array_values( array_unique( $pattern_users[ $ps ] ?? [] ) );
			$patterns[] = [
				'slug'         => $meta['slug'],
				'title'        => $meta['title'],
				'categories'   => $meta['categories'],
				'file'         => $meta['file'],
				'used_by'      => $users,
				'used_count'   => count( $users ) + count( $content_users[ $ps ] ?? [] ),
				'rendered_in'  => array_values( $content_users[ $ps ] ?? [] ),
			];
		}
		usort( $patterns, fn( $a, $b ) => $b['used_count'] <=> $a['used_count'] ?: strcmp( $a['slug'], $b['slug'] ) );

		// 7) Мёртвые копии и сироты: файл с тем же slug, что и канонический part,
		//    но не разрешающийся WordPress'ом, либо файл без единой ссылки.
		$orphans = [];
		foreach ( $part_files as $part_slug => $copies ) {
			foreach ( $copies as $copy ) {
				if ( ! empty( $copy['canonical'] ) ) {
					continue;
				}
				$orphans[] = [
					'path'   => $copy['file'],
					'slug'   => $part_slug,
					'reason' => 'не разрешается WordPress: part "' . $part_slug . '" берётся из ' . ( $canonical_of[ $part_slug ] ?? 'parts/' . $part_slug . '.html' ) . ' (для блочной темы каноничен parts/)',
					'size'   => (int) $copy['size'],
				];
			}
		}
		foreach ( $this->walk( $theme_abs, 2 ) as $file ) {
			$ext = strtolower( $file->getExtension() );
			if ( ! in_array( $ext, [ 'html', 'php' ], true ) ) {
				continue;
			}
			$rel = $this->rel( $file->getPathname(), $theme_abs );
			$this->classify_orphan( $rel, $theme_base, $file, $orphans );
		}

		// 8) Переопределения из БД: кастомизированный шаблон перекрывает файл темы.
		$db_overrides = $this->collect_db_overrides( $slug );

		// Полные списки: срез по бюджетам делается проекцией в view(), иначе focus
		// искал бы уже по обрубленной карте.
		return [
			'parts'        => $parts,
			'patterns'     => $patterns,
			'templates'    => $templates,
			'orphans'      => $orphans,
			'db_overrides' => $db_overrides,
		];
	}

	/**
	 * Файл темы вне зоны разрешения WordPress — кандидат на «мёртвую» правку.
	 *
	 * Ветка «ни один шаблон не подключает этот pattern» убрана: в FSE
	 * pattern'ы подключаются из post_content записей и из редактора, поэтому на
	 * теме со 100+ pattern'ов она давала десятки ложных сирот и только шумела
	 * в карте. parts/ и template-parts/ разбираются выше по конкретным причинам
	 * (мёртвая копия с тем же slug), templates/ и styles/ резолвятся иерархией.
	 */
	private function classify_orphan( string $rel, string $theme_base, \SplFileInfo $file, array &$orphans ): void {
		$path = $theme_base . '/' . $rel;
		$dir  = strtok( $rel, '/' );
		if ( in_array( $dir, self::HIERARCHY_DIRS, true ) || in_array( $dir, self::PART_DIRS, true ) || self::PATTERN_DIR === $dir ) {
			return; // эти каталоги уже разобраны выше
		}
		// Прочие каталоги темы (например, корневые *.php в классической теме).
		$name = $this->base_name( $file->getFilename() );
		if ( in_array( $name, [ 'functions', 'theme', 'index', 'header', 'footer', 'sidebar', 'single', 'page', 'archive', 'search', '404', 'front-page', 'style' ], true ) ) {
			return; // резолвится иерархией WP по имени
		}
		if ( 0 === strpos( $rel, 'assets/' ) || false !== strpos( $rel, '/assets/' ) ) {
			return;
		}
		$orphans[] = [
			'path'   => $path,
			'slug'   => $name,
			'reason' => 'вне иерархии шаблонов и без ссылок из parts/patterns — вероятно, агентный артефакт',
			'size'   => $file->getSize(),
		];
	}

	/**
	 * Ссылки на pattern'ы из контента опубликованных записей: slug pattern'а =>
	 * [метка записи]. Метка вида «page:21 «Home» /» — по ней агент понимает,
	 * что секция на конкретной странице рендерится именно этим файлом темы.
	 */
	private function collect_content_refs(): array {
		$refs = [];
		if ( ! function_exists( 'get_posts' ) ) {
			return $refs;
		}
		$front = (int) get_option( 'page_on_front' );
		$ids   = (array) get_posts( [
			'post_type'      => [ 'page', 'post' ],
			'post_status'    => 'publish',
			'posts_per_page' => min( 60, $this->caps['max_files'] ),
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'fields'         => 'ids',
		] );
		if ( $front > 0 ) {
			$ids[] = $front; // главная обязана быть разобрана, даже если не попала в выборку
		}
		foreach ( array_unique( $ids ) as $post_id ) {
			$post = get_post( (int) $post_id );
			if ( ! $post || '' === (string) $post->post_content ) {
				continue;
			}
			if ( strlen( (string) $post->post_content ) > $this->caps['scan_max_bytes'] ) {
				continue; // гигантский контент не разбираем, карта не должна его читать
			}
			$path   = (string) wp_parse_url( (string) get_permalink( $post ), PHP_URL_PATH );
			$label  = sprintf( '%s:%d «%s» %s', $post->post_type, $post->ID, mb_substr( (string) get_the_title( $post ), 0, 40 ), $path ?: '/' );
			foreach ( $this->parse_refs( (string) $post->post_content )['patterns'] as $ps ) {
				$refs[ $ps ][ $label ] = $label;
			}
		}
		foreach ( $refs as $ps => $labels ) {
			$refs[ $ps ] = array_values( $labels );
		}
		return $refs;
	}

	/**
	 * Кастомизированные шаблоны в БД перекрывают файлы темы — важная связь,
	 * без неё правка файла «не применяется».
	 */
	private function collect_db_overrides( string $theme_slug ): array {
		$out = [];
		foreach ( [ 'wp_template', 'wp_template_part' ] as $post_type ) {
			if ( ! function_exists( 'get_posts' ) || ! post_type_exists( $post_type ) ) {
				continue;
			}
			$posts = get_posts( [
				'post_type'      => $post_type,
				'post_status'    => 'any',
				'posts_per_page' => min( 50, $this->caps['max_files'] ),
				'orderby'        => 'name',
				'order'          => 'ASC',
				'fields'         => 'ids', // WP_Query читает именно `fields`, а не `_fields`
			] );
			foreach ( $posts as $post_id ) {
				$post = get_post( $post_id );
				if ( ! $post ) {
					continue;
				}
				$theme_of = (string) get_post_meta( $post_id, '_wp_theme', true );
				if ( '' !== $theme_of && $theme_of !== $theme_slug ) {
					continue;
				}
				$origin = (string) get_post_meta( $post_id, '_wp_origin', true );
				$out[] = [
					'type'    => $post_type,
					'slug'    => (string) $post->post_name,
					'theme'   => $theme_of ?: $theme_slug,
					'post_id' => (int) $post_id,
					'modified' => 'custom' === $origin || '' === $origin, // custom = перекрыт файл темы
				];
			}
		}
		return $out;
	}

	/* ---------- 1. СИГНАТУРЫ PHP ---------- */

	/**
	 * Объявления (функции/классы/константы) и регистрации хуков в PHP, который
	 * реально исполняется: корень темы, mu-plugins, главные файлы активных плагинов.
	 */
	private function collect_symbols( string $theme_abs, array &$limited ): array {
		$declarations = [];
		$hooks        = [];

		$targets = [];
		foreach ( $this->walk( $theme_abs, 1 ) as $file ) {
			if ( 'php' === strtolower( $file->getExtension() ) ) {
				$targets[] = $file->getPathname();
			}
		}
		foreach ( $this->walk( $this->content_dir . '/mu-plugins', 1 ) as $file ) {
			if ( 'php' === strtolower( $file->getExtension() ) ) {
				$targets[] = $file->getPathname();
			}
		}
		foreach ( (array) get_option( 'active_plugins', [] ) as $plugin_file ) {
			$abs = $this->content_dir . '/plugins/' . $plugin_file;
			// Папка самого плагина — терра инкогнита (8a), наружу не отдаём.
			if ( $this->is_self_plugin( (string) $plugin_file ) ) {
				continue;
			}
			if ( is_file( $abs ) ) {
				$targets[] = $abs;
			}
		}

		$seen = [];
		foreach ( array_slice( $targets, 0, $this->caps['max_files'] ) as $abs ) {
			$real = realpath( $abs );
			if ( false === $real || isset( $seen[ $real ] ) ) {
				continue;
			}
			$seen[ $real ] = true;
			$this->scan_php( $real, $declarations, $hooks );
		}

		if ( count( $targets ) > count( $seen ) ) {
			$limited['symbols_files'] = true;
		}
		usort( $declarations, fn( $a, $b ) => strcmp( $a['path'], $b['path'] ) ?: strcmp( $a['name'], $b['name'] ) );
		usort( $hooks, fn( $a, $b ) => strcmp( $a['hook'], $b['hook'] ) ?: strcmp( $a['path'], $b['path'] ) );

		return [
			'declarations' => $declarations,
			'hooks'        => $hooks,
		];
	}

	/**
	 * Разбор одного PHP-файла: объявления через token_get_all (без ложных срабатываний
	 * в комментариях), хуки — построчным regex (нужен номер строки для fs_read).
	 */
	private function scan_php( string $abs, array &$declarations, array &$hooks ): void {
		$code = $this->read_small( $abs );
		if ( null === $code ) {
			return;
		}
		$rel = 'wp-content/' . $this->rel( $abs, $this->content_dir );

		if ( function_exists( 'token_get_all' ) ) {
			$tokens = @token_get_all( $code );
			if ( is_array( $tokens ) ) {
				$count = count( $tokens );
				for ( $i = 0; $i < $count; $i++ ) {
					$token = $tokens[ $i ];
					if ( ! is_array( $token ) ) {
						continue;
					}
					if ( in_array( $token[0], [ T_FUNCTION, T_CLASS, T_INTERFACE, T_TRAIT ], true ) ) {
						for ( $j = $i + 1; $j < $count; $j++ ) {
							if ( is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
								continue;
							}
							if ( is_array( $tokens[ $j ] ) && T_STRING === $tokens[ $j ][0] ) {
								$declarations[] = [
									'kind' => $this->symbol_kind( $token[0] ),
									'name' => (string) $tokens[ $j ][1],
									'path' => $rel,
									'line' => (int) $tokens[ $j ][2],
								];
							}
							break;
						}
					}
				}
			}
		}

		$lines = preg_split( '/\r?\n/', $code );
		$types = [ 'action' => 'add_action', 'filter' => 'add_filter' ];
		foreach ( $lines as $idx => $line ) {
			if ( false === strpos( $line, 'add_' ) ) {
				continue;
			}
			foreach ( $types as $kind => $call ) {
				if ( preg_match( "~" . $call . "\\s*\\(\\s*(['\"])([^'\"]+)\\1\\s*,\\s*([^,)]+)~i", $line, $m ) ) {
					$hooks[] = [
						'kind'     => $kind,
						'hook'     => $m[2],
						'callback' => trim( preg_replace( "~^['\"]|['\"]$~", '', $m[3] ) ),
						'path'     => $rel,
						'line'     => $idx + 1,
					];
					break;
				}
			}
		}
	}

	private function symbol_kind( int $token_id ): string {
		if ( $token_id === T_FUNCTION ) {
			return 'function';
		}
		if ( defined( 'T_CLASS' ) && $token_id === T_CLASS ) {
			return 'class';
		}
		if ( defined( 'T_INTERFACE' ) && $token_id === T_INTERFACE ) {
			return 'interface';
		}
		if ( defined( 'T_TRAIT' ) && $token_id === T_TRAIT ) {
			return 'trait';
		}
		return 'other';
	}

	/* ---------- 1. ДЕРЕВО ЗА ПРЕДЕЛАМИ ТЕМЫ ---------- */

	private function collect_site(): array {
		$active_slug = (string) wp_get_theme()->get_stylesheet();

		$mu = [];
		foreach ( $this->walk( $this->content_dir . '/mu-plugins', 2 ) as $file ) {
			$mu[] = [
				'path' => 'wp-content/mu-plugins/' . $this->rel( $file->getPathname(), $this->content_dir . '/mu-plugins' ),
				'size' => $file->getSize(),
			];
		}

		$active_files = (array) get_option( 'active_plugins', [] );
		$all_plugins  = [];
		if ( function_exists( 'get_plugins' ) ) {
			$all_plugins = (array) get_plugins();
		}
		$plugins_active = [];
		foreach ( $active_files as $plugin_file ) {
			$dir     = strtok( (string) $plugin_file, '/' );
			$is_self = $this->is_self_plugin( (string) $plugin_file );
			$plugins_active[] = [
				'file'    => 'wp-content/plugins/' . $plugin_file,
				'name'    => (string) ( $all_plugins[ $plugin_file ]['Name'] ?? $dir ),
				'version' => (string) ( $all_plugins[ $plugin_file ]['Version'] ?? '' ),
				'dir'     => 'wp-content/plugins/' . $dir,
				'self'    => $is_self,
				'php_top' => $is_self ? [] : $this->top_php( $this->content_dir . '/plugins/' . $dir ),
			];
		}

		$inactive = [];
		foreach ( $all_plugins as $file => $data ) {
			if ( in_array( $file, $active_files, true ) ) {
				continue;
			}
			$inactive[] = [
				'dir'  => 'wp-content/plugins/' . strtok( (string) $file, '/' ),
				'name' => (string) ( $data['Name'] ?? '' ),
				'note' => 'not active',
			];
		}

		$themes_installed = [];
		if ( function_exists( 'wp_get_themes' ) ) {
			foreach ( wp_get_themes() as $theme ) {
				$slug = (string) $theme->get_stylesheet();
				$themes_installed[] = [
					'slug'   => $slug,
					'name'   => (string) $theme->get( 'Name' ),
					'active' => $slug === $active_slug,
					'parent' => $theme->parent() ? (string) $theme->parent()->get_stylesheet() : null,
				];
			}
		}

		$uploads      = $this->uploads_summary();
		$wpcontent    = $this->top_php( $this->content_dir );
		$tree         = $this->dir_tree( $this->content_dir, 'wp-content', $this->caps['tree_depth'] );

		// Без нарезки: в кэше живёт полная карта, бюджеты применяются проекцией в view().
		return [
			'mu_plugins'       => $mu,
			'plugins_active'   => $plugins_active,
			'plugins_inactive' => $inactive,
			'themes_installed' => $themes_installed,
			'uploads'          => $uploads,
			'wp_content_files' => $wpcontent,
			'tree'             => $tree,
		];
	}

	/** PHP-файлы верхнего уровня директории (без рекурсии), не больше $limit штук. */
	private function top_php( string $abs, int $limit = 12 ): array {
		$out = [];
		if ( ! is_dir( $abs ) ) {
			return $out;
		}
		foreach ( new DirectoryIterator( $abs ) as $file ) {
			if ( $file->isDot() || $file->isDir() || 'php' !== strtolower( $file->getExtension() ) ) {
				continue;
			}
			$out[] = [ 'path' => 'wp-content/' . $this->rel( $file->getPathname(), $this->content_dir ), 'size' => $file->getSize() ];
		}
		return array_slice( $out, 0, max( 1, $limit ) );
	}

	/** Файл плагина относится к самому плагину — его внутренность агенту не показываем (п.8a). */
	private function is_self_plugin( string $plugin_file ): bool {
		return in_array( (string) strtok( $plugin_file, '/' ), $this->self_dir_names(), true );
	}

	/**
	 * Имена каталогов самого плагина: базовые слаги плюс фактический каталог
	 * текущей редакции (vibecodewp-lite/-pro), чтобы собственное дерево не утекало
	 * наружу при любом слаге установки.
	 */
	private function self_dir_names(): array {
		$names = self::SELF_DIRS;
		if ( defined( 'VIBECODEWP_PLUGIN_DIR' ) ) {
			$self = basename( rtrim( str_replace( '\\', '/', VIBECODEWP_PLUGIN_DIR ), '/' ) );
			if ( '' !== $self ) {
				$names[] = $self;
			}
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * Дерево директорий: путь + количество файлов, глубина ограничена,
	 * тяжёлые каталоги (node_modules, vendor, uploads/*) не разворачиваются.
	 */
	private function dir_tree( string $abs, string $rel, int $depth, int $current_depth = 0 ): array {
		$out = [];
		if ( $current_depth >= $depth || ! is_dir( $abs ) ) {
			return $out;
		}
		$skip = [ 'node_modules', 'vendor', '.git', 'backupbuddy_backups', 'ai1wm-backups' ];
		foreach ( new DirectoryIterator( $abs ) as $entry ) {
			if ( $entry->isDot() || ! $entry->isDir() ) {
				continue;
			}
			$name = $entry->getFilename();
			if ( '.' === $name[0] || in_array( $name, $skip, true ) ) {
				continue;
			}
			$path   = rtrim( $rel, '/' ) . '/' . $name;
			if ( in_array( $name, $this->self_dir_names(), true ) ) {
				$out[] = [
					'path'     => $path . '/',
					'depth'    => $current_depth + 1,
					'files'    => 0,
					'blocked'  => true,
					'note'     => 'каталог самого плагина: доступ агента закрыт (п.8a)',
					'children' => [],
				];
				continue;
			}
			$files  = 0;
			$handle = @opendir( $entry->getPathname() );
			if ( false === $handle ) {
				continue;
			}
			while ( ( $item = readdir( $handle ) ) !== false ) {
				if ( '.' === $item[0] ) {
					continue;
				}
				if ( is_file( $entry->getPathname() . '/' . $item ) ) {
					$files++;
				}
			}
			closedir( $handle );
			$out[] = [
				'path'      => $path . '/',
				'depth'     => $current_depth + 1,
				'files'     => $files,
				'children'  => $this->dir_tree( $entry->getPathname(), $path, $depth, $current_depth + 1 ),
			];
		}
		return $out;
	}

	/** Uploads: только верхние директории и количество файлов — файловый свал не нужен. */
	private function uploads_summary(): array {
		$abs = $this->content_dir . '/uploads';
		if ( ! is_dir( $abs ) ) {
			return [];
		}
		$out = [];
		foreach ( new DirectoryIterator( $abs ) as $entry ) {
			if ( $entry->isDot() ) {
				continue;
			}
			if ( $entry->isDir() ) {
				$count = iterator_count( new FilesystemIterator( $entry->getPathname(), FilesystemIterator::SKIP_DOTS ) );
				$out[] = [ 'path' => 'wp-content/uploads/' . $entry->getFilename() . '/', 'kind' => 'dir', 'entries' => $count ];
			} else {
				$out[] = [ 'path' => 'wp-content/uploads/' . $entry->getFilename(), 'kind' => 'file', 'size' => $entry->getSize() ];
			}
		}
		usort( $out, fn( $a, $b ) => strcmp( $a['path'], $b['path'] ) );
		return $out;
	}

	/* ---------- СРЕЗКА СЕКЦИЙ ПОД БЮДЖЕТ (проекция полной карты) ---------- */

	/**
	 * Компактная проекция компонентов. Полная карта на теме с 98 pattern'ами
	 * давала 50 КБ вывода — здесь от записей остаются только поля, по которым
	 * агент принимает решение (где канонический файл, кто его подключает, во что
	 * он разворачивается), а списки рефереров урезаны до max_used_by.
	 */
	private function project_components( array $components, array &$limited ): array {
		$max      = $this->caps['max_links'];
		$max_used = $this->caps['max_used_by'];

		$items = function ( array $list, callable $compact, string $section ) use ( $max, $max_used, &$limited ): array {
			$out = [];
			foreach ( array_slice( $list, 0, $max ) as $item ) {
				$out[] = $compact( $item, $max_used );
			}
			if ( count( $list ) > count( $out ) ) {
				$limited[ $section ] = true;
			}
			return $out;
		};

		$flagged = function ( array $list, string $section ) use ( &$limited ): array {
			$out = array_slice( $list, 0, self::MAX_FLAGGED );
			if ( count( $list ) > count( $out ) ) {
				$limited[ $section ] = true;
			}
			return $out;
		};

		$out = [
			'parts'        => $items( (array) $components['parts'], fn( $i, $u ) => $this->compact_part( $i, $u ), 'components.parts' ),
			'templates'    => $items( (array) $components['templates'], fn( $i, $u ) => $this->compact_template( $i, $u ), 'components.templates' ),
			'patterns'     => $items( (array) $components['patterns'], fn( $i, $u ) => $this->compact_pattern( $i, $u ), 'components.patterns' ),
			'orphans'      => $flagged( (array) $components['orphans'], 'components.orphans' ),
			'db_overrides' => $flagged( (array) $components['db_overrides'], 'components.db_overrides' ),
			'counts'       => [
				'parts'        => count( (array) $components['parts'] ),
				'templates'    => count( (array) $components['templates'] ),
				'patterns'     => count( (array) $components['patterns'] ),
				'orphans'      => count( (array) $components['orphans'] ),
				'db_overrides' => count( (array) $components['db_overrides'] ),
			],
		];
		// Если что-то не попало в выдачу — сразу говорим как это достать, чтобы
		// агент не лез в fs_grep по всей теме.
		if ( array_filter( $limited, fn( $v, $k ) => 0 === strpos( $k, 'components.' ), ARRAY_FILTER_USE_BOTH ) ) {
			$out['next_action'] = 'Показана часть записей (см. counts и limited): сузь выдачу параметром focus (текст задачи) либо подними repomap_max_links.';
		}
		return $out;
	}

	/** Template-part: канонический файл, кто подключает, во какой pattern разворачивается. */
	private function compact_part( array $part, int $max_used ): array {
		$used = array_values( array_unique( (array) ( $part['used_by'] ?? [] ) ) );
		$out  = [
			'slug'         => (string) $part['slug'],
			'file'         => (string) $part['file'],
			'used_count'   => count( $used ),
			'used_by'      => array_slice( $used, 0, $max_used ),
			'pattern'      => $part['pattern'] ?? null,
			'pattern_file' => $part['pattern_file'] ?? null,
			'blocks'       => array_slice( (array) ( $part['blocks'] ?? [] ), 0, 8 ),
			'copies'       => array_slice( (array) ( $part['copies'] ?? [] ), 0, 4 ),
		];
		if ( 0 === count( $used ) ) {
			$out['unused'] = true; // ни один шаблон/part/pattern не подключает слаг
		}
		return $out;
	}

	/** Шаблон: что он тянет из parts/ и какие pattern'ы внутри. */
	private function compact_template( array $tpl, int $max_used ): array {
		$parts    = array_values( array_unique( (array) ( $tpl['parts'] ?? [] ) ) );
		$patterns = array_values( array_unique( (array) ( $tpl['patterns'] ?? [] ) ) );
		return [
			'slug'           => (string) $tpl['slug'],
			'file'           => (string) $tpl['file'],
			'parts'          => array_slice( $parts, 0, $max_used ),
			'patterns'       => array_slice( $patterns, 0, $max_used ),
			'parts_count'    => count( $parts ),
			'patterns_count' => count( $patterns ),
		];
	}

	/** Pattern: slug/title/файл и обратные ссылки — откуда он берётся. */
	private function compact_pattern( array $pattern, int $max_used ): array {
		$used  = array_values( array_unique( (array) ( $pattern['used_by'] ?? [] ) ) );
		$where = array_values( array_slice( (array) ( $pattern['rendered_in'] ?? [] ), 0, 3 ) );
		$out   = [
			'slug'        => (string) $pattern['slug'],
			'title'       => mb_substr( (string) $pattern['title'], 0, 40 ),
			'file'        => (string) $pattern['file'],
			'used_count'  => (int) ( $pattern['used_count'] ?? count( $used ) ),
		];
		if ( $used ) {
			// Ссылок на pattern обычно много, но они однотипны — хватает двух.
			$out['used_by'] = array_slice( $used, 0, min( 2, $max_used ) );
		}
		if ( $where ) {
			$out['rendered_in'] = $where; // pattern реально рендерится в контенте этих записей
		}
		if ( '' !== (string) ( $pattern['categories'] ?? '' ) ) {
			$out['categories'] = mb_substr( (string) $pattern['categories'], 0, 40 );
		}
		return $out;
	}

	/** PHP-символы: плоские списки, режутся общим бюджетом max_symbols. */
	private function project_symbols( array $symbols, array &$limited ): array {
		return [
			'declarations' => $this->cap_list( (array) $symbols['declarations'], $limited, 'declarations' ),
			'hooks'        => $this->cap_list( (array) $symbols['hooks'], $limited, 'hooks' ),
		];
	}

	/** Дерево вне темы: списки урезаются по max_files, факт среза — в limited. */
	private function project_site( array $site, array &$limited ): array {
		return [
			'mu_plugins'       => $this->cap_list( (array) $site['mu_plugins'], $limited, 'mu_plugins' ),
			'plugins_active'   => $this->cap_list( (array) $site['plugins_active'], $limited, 'plugins_active' ),
			'plugins_inactive' => $this->cap_list( (array) $site['plugins_inactive'], $limited, 'plugins_inactive' ),
			'themes_installed' => $this->cap_list( (array) $site['themes_installed'], $limited, 'themes_installed' ),
			'uploads'          => $this->cap_list( (array) $site['uploads'], $limited, 'uploads' ),
			'wp_content_files' => $this->cap_list( (array) $site['wp_content_files'], $limited, 'wp_content_files' ),
			'tree'             => $this->cap_list( (array) $site['tree'], $limited, 'tree' ),
		];
	}

	/* ---------- 3. ЦЕЛЕВАЯ ВЫДАЧА ПО ЗАДАЧЕ ---------- */

	/**
	 * Плоский список узлов карты для ранжирования по тексту задачи.
	 */
	private function focus_nodes( array $full ): array {
		$nodes = [];
		$theme = (string) ( $full['theme']['slug'] ?? '' );

		foreach ( $full['components']['parts'] as $part ) {
			$nodes[] = [
				'kind' => 'part',
				'name' => $part['slug'],
				'path' => $part['file'],
				'text' => $part['slug'] . ' ' . $part['file'] . ' ' . implode( ' ', (array) $part['used_by'] ) . ' ' . (string) $part['pattern'],
			];
			if ( ! empty( $part['pattern_file'] ) ) {
				$nodes[] = [
					'kind' => 'part_pattern',
					'name' => (string) $part['pattern'],
					'path' => $part['pattern_file'],
					'text' => $part['pattern'] . ' ' . $part['pattern_file'] . ' part ' . $part['slug'],
				];
			}
		}
		foreach ( $full['components']['patterns'] as $pattern ) {
			$nodes[] = [
				'kind' => 'pattern',
				'name' => $pattern['title'] . ' (' . $pattern['slug'] . ')',
				'path' => $pattern['file'],
				'text' => $pattern['slug'] . ' ' . $pattern['title'] . ' ' . $pattern['categories'] . ' ' . $pattern['file']
					. ' ' . implode( ' ', (array) $pattern['used_by'] ) . ' ' . implode( ' ', (array) ( $pattern['rendered_in'] ?? [] ) ),
			];
		}
		foreach ( $full['components']['templates'] as $tpl ) {
			$nodes[] = [
				'kind' => 'template',
				'name' => $tpl['slug'],
				'path' => $tpl['file'],
				'text' => $tpl['slug'] . ' ' . $tpl['file'] . ' ' . implode( ' ', (array) $tpl['parts'] ) . ' ' . implode( ' ', (array) $tpl['patterns'] ),
			];
		}
		foreach ( $full['components']['orphans'] as $orphan ) {
			$nodes[] = [
				'kind' => 'orphan',
				'name' => $orphan['slug'],
				'path' => $orphan['path'],
				'text' => $orphan['slug'] . ' ' . $orphan['path'] . ' ' . $orphan['reason'],
			];
		}
		foreach ( $full['components']['db_overrides'] as $override ) {
			$nodes[] = [
				'kind' => 'db_override',
				'name' => $override['slug'],
				'path' => 'post:' . $override['post_id'],
				'text' => $override['slug'] . ' ' . $override['type'] . ' ' . $override['theme'],
			];
		}
		foreach ( $full['symbols']['declarations'] as $decl ) {
			$nodes[] = [ 'kind' => $decl['kind'], 'name' => $decl['name'], 'path' => $decl['path'] . ':' . $decl['line'], 'text' => $decl['name'] . ' ' . $decl['path'] . ' ' . $decl['kind'] ];
		}
		foreach ( $full['symbols']['hooks'] as $hook ) {
			$nodes[] = [ 'kind' => 'hook', 'name' => $hook['hook'], 'path' => $hook['path'] . ':' . $hook['line'], 'text' => $hook['hook'] . ' ' . $hook['callback'] . ' ' . $hook['path'] . ' ' . $hook['kind'] ];
		}
		foreach ( $full['site']['mu_plugins'] as $mu ) {
			$nodes[] = [ 'kind' => 'mu_plugin', 'name' => basename( (string) $mu['path'] ), 'path' => $mu['path'], 'text' => (string) $mu['path'] . ' mu-plugin' ];
		}
		foreach ( $full['site']['plugins_active'] as $plugin ) {
			$nodes[] = [ 'kind' => 'plugin', 'name' => $plugin['name'], 'path' => $plugin['file'], 'text' => $plugin['name'] . ' ' . $plugin['file'] . ' ' . $plugin['dir'] ];
		}
		foreach ( $full['site']['themes_installed'] as $installed ) {
			$nodes[] = [ 'kind' => 'theme', 'name' => $installed['slug'], 'path' => 'wp-content/themes/' . $installed['slug'] . '/', 'text' => $installed['slug'] . ' ' . $installed['name'] . ' ' . ( $installed['active'] ? 'active' : '' ) ];
		}

		unset( $theme );
		return $nodes;
	}

	/**
	 * Ранжирование узлов по тексту задачи: точные вхождения, затем по stems,
	 * затем синонимы RU→EN. Возвращает только совпавшие узлы в пределах лимита.
	 */
	private function focus_result( array $full, string $query, int $limit ): array {
		$keywords = $this->keywords( $query );
		if ( ! $keywords ) {
			return [
				'query'   => $query,
				'keywords' => [],
				'matched' => [],
				'code'    => 'focus_too_weak',
				'note'    => 'focus слишком короткий или состоят из стоп-слов — передай существующие слова задачи.',
			];
		}

		$scores = [];
		foreach ( $this->focus_nodes( $full ) as $node ) {
			$hay = mb_strtolower( (string) $node['text'] );
			$score = 0;
			$hits  = [];
			foreach ( $keywords as $word ) {
				if ( '' === $word ) {
					continue;
				}
				$found = false;
				if ( mb_strpos( $hay, $word ) !== false ) {
					$found  = true;
					$score += 3;
				} elseif ( $this->synonym_match( $word, $hay ) ) {
					$found  = true;
					$score += 2;
				}
				if ( $found ) {
					$hits[] = $word;
				}
			}
			if ( $score > 0 ) {
				// Совпадение с именем файла/слагом ценнее совпадения в тексте связи.
				if ( mb_strpos( mb_strtolower( (string) $node['name'] ), $keywords[0] ) !== false ) {
					$score += 2;
				}
				$scores[] = [ $score, count( $hits ), $node, $hits ];
			}
		}

		usort( $scores, fn( $a, $b ) => [ $b[0] <=> $a[0], $b[1] <=> $a[1], strcmp( $a[2]['path'], $b[2]['path'] ) ][0] );

		$matched = [];
		foreach ( array_slice( $scores, 0, $limit ) as $row ) {
			$node        = $row[2];
			$matched[]   = [
				'kind'    => $node['kind'],
				'name'    => $node['name'],
				'path'    => $node['path'],
				'score'   => $row[0],
				'matched' => $row[3],
			];
		}

		return [
			'query'    => mb_substr( $query, 0, 200 ),
			'keywords' => $keywords,
			'nodes_scanned' => count( $this->focus_nodes( $full ) ),
			'matched'  => $matched,
			'limited'  => count( $scores ) > $limit,
			'next_action' => $matched
				? 'Прочитай выбранный файл (fs_read) перед правкой; orphan/db_override означают, что файл темы не рендерится.'
				: 'Совпадений нет: вызови scope="components" или scope="site" без focus, чтобы увидеть структуру целиком.',
		];
	}

	/**
	 * Токены задачи: слова ≥ 4 символов, минус стоп-слова, плюс stems и русские
	 * синонимы. Порядок сохраняет первый ключевой слово — по нему бустим имя файла.
	 */
	private function keywords( string $query ): array {
		$stop = [
			'это', 'что', 'как', 'для', 'и', 'в', 'на', 'не', 'но', 'или', 'чтобы', 'нужно', 'надо',
			'сделай', 'покажи', 'проверь', 'чтоб', 'сам', 'сама', 'саму', 'мой', 'моя',
			'the', 'and', 'for', 'with', 'this', 'that', 'please', 'make', 'show', 'check', 'site',
		];
		$words = preg_split( '/[^\p{L}\p{N}_-]+/u', mb_strtolower( $query ) ) ?: [];
		$out   = [];
		foreach ( $words as $word ) {
			if ( mb_strlen( $word ) < 4 || in_array( $word, $stop, true ) ) {
				continue;
			}
			$out[ $word ] = true;
			// Стем: русские словоформы «шапки/шапку/шапке» приводим к одному основанию.
			if ( mb_strlen( $word ) > 5 ) {
				$out[ mb_substr( $word, 0, 5 ) ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Синоним: если токен задачи совпал с ключом словаря (префиксно), ищем его
	 * английское соответствие в тексте узла.
	 */
	private function synonym_match( string $word, string $hay ): bool {
		foreach ( self::SYNONYMS as $stem => $english ) {
			if ( 0 !== strpos( $word, $stem ) ) {
				continue;
			}
			if ( mb_strpos( $hay, $english ) !== false ) {
				return true;
			}
		}
		return false;
	}

	/* ---------- ХЕЛПЕРЫ ---------- */

	/** Итератор файлов директории с ограничением глубины и пропуском тяжёлых папок. */
	private function walk( string $abs, int $depth ): Generator {
		if ( ! is_dir( $abs ) ) {
			return;
		}
		$skip = [ 'node_modules', 'vendor', '.git', 'assets', 'build', 'backupbuddy_backups', 'ai1wm-backups' ];
		$it   = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $abs, FilesystemIterator::SKIP_DOTS ),
				function ( $current ) use ( $skip, $abs, $depth ) {
					$name = $current->getFilename();
					if ( '.' === $name[0] ) {
						return false;
					}
					if ( $current->isDir() ) {
						if ( in_array( $name, $skip, true ) ) {
							return false;
						}
						$rel_depth = substr_count( rtrim( str_replace( $abs, '', $current->getPathname() ), '/' ), '/' ) + 1;
						return $rel_depth < $depth;
					}
					return true;
				}
			),
			RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ( $it as $file ) {
			if ( $file->isFile() ) {
				yield $file;
			}
		}
	}

	/** Относительный путь от базовой директории (прямые слэши). */
	private function rel( string $abs, string $base ): string {
		$abs  = str_replace( '\\', '/', $abs );
		$base = rtrim( str_replace( '\\', '/', $base ), '/' ) . '/';
		return 0 === strpos( $abs, $base ) ? substr( $abs, strlen( $base ) ) : basename( $abs );
	}

	private function base_name( string $filename ): string {
		return preg_replace( '/\.(php|html|json|css|js)$/', '', $filename );
	}

	/**
	 * Прочитать файл, если он не больше порога; null — файл слишком большой/недоступен.
	 * Порог защищает карту от попытки разобрать выгруженный бэкап на 40 МБ.
	 */
	private function read_small( string $abs, ?int $max_bytes = null ): ?string {
		$max_bytes = $max_bytes ?: $this->caps['scan_max_bytes'];
		if ( ! is_file( $abs ) ) {
			return null;
		}
		$size = @filesize( $abs );
		if ( false === $size || $size > $max_bytes ) {
			return null;
		}
		$content = @file_get_contents( $abs );
		return false === $content ? null : $content;
	}

	/**
	 * Разобрать Gutenberg-разметку: слаги подключаемых template-part, pattern'ов
	 * и имена использованных блоков.
	 */
	private function parse_refs( string $body ): array {
		$parts = $patterns = $blocks = [];
		if ( preg_match_all( '/<!--\s*wp:template-part\s+(\{[^}]*\})/', $body, $m ) ) {
			foreach ( $m[1] as $json ) {
				$data = json_decode( $json, true );
				if ( ! empty( $data['slug'] ) ) {
					$parts[] = (string) $data['slug'];
				}
			}
		}
		if ( preg_match_all( '/<!--\s*wp:pattern\s+(\{[^}]*\})/', $body, $m ) ) {
			foreach ( $m[1] as $json ) {
				$data = json_decode( $json, true );
				if ( ! empty( $data['slug'] ) ) {
					$patterns[] = (string) $data['slug'];
				}
			}
		}
		if ( preg_match_all( '/<!--\s*wp:([a-z][a-z0-9_-]*\/?[a-z0-9_-]*)/i', $body, $m ) ) {
			foreach ( $m[1] as $block ) {
				$block = (string) $block;
				if ( in_array( $block, [ 'template-part', 'pattern', 'more', 'nextpage', 'wordpress', 'wp', 'end' ], true ) ) {
					continue;
				}
				$blocks[] = strpos( $block, '/' ) === false ? 'core/' . $block : $block;
			}
		}
		return [
			'parts'    => array_values( array_unique( $parts ) ),
			'patterns' => array_values( array_unique( $patterns ) ),
			'blocks'   => array_values( array_unique( $blocks ) ),
		];
	}

	/** Поле из docblock-шапки pattern-файла: ` * Title: Header`. */
	private function header_field( string $head, string $field ): ?string {
		return preg_match( '/^\s*\*?\s*' . preg_quote( $field, '/' ) . ':\s*(.+)$/mi', $head, $m ) ? trim( $m[1] ) : null;
	}

	private function count_posts_type( string $post_type ): int {
		if ( ! function_exists( 'wp_count_posts' ) || ! post_type_exists( $post_type ) ) {
			return 0;
		}
		$counts = wp_count_posts( $post_type );
		return $counts ? array_sum( (array) $counts ) : 0;
	}

	/** Срез секции с фиксацией факта в `limited`. */
	private function cap_list( array $list, array &$limited, string $section ): array {
		$max = $this->caps['max_files'];
		if ( in_array( $section, [ 'declarations', 'hooks' ], true ) ) {
			$max = $this->caps['max_symbols'];
		}
		if ( count( $list ) > $max ) {
			$limited[ $section ] = true;
			$cut                 = array_slice( $list, 0, $max );
			$cut[]               = [ 'note' => 'срезано лимитом: всего ' . count( $list ) . ', показаны ' . $max . ' (уменьши scope или сузь focus)' ];
			return $cut;
		}
		return $list;
	}

	private function focus_limit( $raw ): int {
		$limit = null === $raw ? $this->caps['focus_limit'] : (int) $raw;
		return max( 1, min( 60, $limit ) );
	}
}
