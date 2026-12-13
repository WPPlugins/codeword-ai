<?php
/**
 * VibeWP RenderLocator — инструмент `locate_render` (Фаза C роадмапа).
 *
 * Отвечает на вопрос «где править», которого у агента раньше не было: элемент из
 * итогового HTML может одновременно упоминаться в кастомизированном шаблоне БД,
 * в templates/*.html, в parts/*.html, в pattern'е темы, в post_content записи,
 * в токене theme.json и в CSS плагина. Правка не того файла выглядит успешной
 * (файл изменён, тест зелёный), но на странице не меняется ничего — это корень
 * срывов #267/#268.
 *
 * Инструмент только читает: ничего не пишет в файлы и в БД, поэтому не входит
 * в VibeWP_Tools::MUTATING_TOOLS и не сбрасывает кэши карты.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-vibewp-toolshelpers.php';

class VibeWP_RenderLocator {

	use VibeWP_Tools_Helpers;

	/**
	 * Порядок «источника истины» по убыванию силы: чем меньше число, тем ближе
	 * к тому месту, после правки которого страница действительно изменится.
	 * У числа есть смысл только относительный — по нему ранжируются кандидаты.
	 */
	const LAYERS = [
		'db_template'       => 10, // кастомизированный шаблон: перекрывает файл темы
		'db_template_part'  => 12,
		'db_reusable_block' => 16,
		'db_pattern'        => 17,
		'site_option'       => 18, // название сайта и tagline: их нет ни в одном файле
		'post_content'      => 20, // разметка блока в контенте конкретной записи
		'theme_template'    => 24, // templates/*.html
		'theme_part'        => 26, // parts/*.html, template-parts/*.php
		'theme_pattern'     => 28, // patterns/*.php
		'theme_json'        => 32, // токены и стили через theme.json
		'theme_css'         => 34,
		'theme_source'      => 36, // php/js темы, не входящие в иерархию шаблонов
		'plugin'            => 40, // mu-plugins и активные плагины
	];

	/** Файлы больше этого размера не сканируем: шаблон such размера — артефакт. */
	const SCAN_FILE_BYTES = 300000;

	/** Общий бюджет чтения на один вызов: тема целиком (tt5 ~5 МБ) влезает целиком. */
	const SCAN_TOTAL_BYTES = 12000000;

	/** Сколько файлов максимум открываем за вызов. */
	const SCAN_MAX_FILES = 1500;

	/**
	 * Расширения, которые вообще имеет смысл открывать. Без этого фильтра
	 * обход темы сжигал бюджет байт на png/woff2 из assets/ и останавливался,
	 * не дойдя до parts/ — «footer» давал «источник не найден» при существующем
	 * parts/footer.html.
	 */
	const TEXT_EXTS = [ 'php', 'html', 'htm', 'css', 'js', 'json', 'txt', 'xml', 'inc' ];

	/** Сколько кандидатов отдаём наружу. */
	const MAX_CANDIDATES = 14;

	/**
	 * Отдельный кап на проход по плагинам: активный WooCommerce — это тысячи
	 * php-файлов, и без ограничителя резервный проход съедал весь бюджет вызова.
	 */
	const PLUGIN_MAX_FILES = 400;

	/** Размер подписи-фрагмента в кандидате, байт. */
	const SNIPPET_BYTES = 190;

	/**
	 * Теги, которые искать бессмысленно: они есть в каждом файле темы и только
	 * забивают выдачу шумом. Осмысленные теги (footer, header, nav, aside,
	 * figure, video, iframe) в поиск идут — по ним агент находит разметку
	 * компонента, когда класс неизвестен.
	 */
	const IGNORE_TAGS = [
		'div', 'span', 'p', 'a', 'ul', 'ol', 'li', 'img', 'h1', 'h2', 'h3', 'h4',
		'h5', 'h6', 'main', 'body', 'html', 'form', 'input', 'button', 'label',
		'table', 'tr', 'td', 'th', 'svg', 'path', 'small', 'strong', 'em', 'br',
	];

	/** Псевдоклассы, которые regex примет за классы (.a:hover → hover). */
	const PSEUDO_WORDS = [
		'hover', 'active', 'visited', 'focus', 'focus-within', 'focus-visible',
		'disabled', 'checked', 'first-child', 'last-child', 'only-child', 'not',
		'before', 'after', 'root', 'empty', 'placeholder-shown',
	];

	/** Комбинаторы и приоритеты, объясняемые модели один раз на вызов. */
	const OVERRIDE_ORDER = [
		'1. Кастомизированный шаблон в БД (wp_template / wp_template_part с origin=custom) перекрывает файл темы: правка templates/*.html ничего не изменит.',
		'2. Атрибуты блока (backgroundColor, textColor, fontSize) дают классы has-* и перекрывают обычные CSS-правила: цвет меняется токеном в theme.json или атрибутом блока, а не стилем.',
		'3. Разметка блока в post_content конкретной записи важнее pattern\'а темы: pattern — только заготовка, которая при вставке скопирована в контент.',
		'4. Файл parts/*.html каноничнее template-parts/*.html для блочной темы; копия с тем же именем в другой папке не рендерится.',
		'5. theme.json (токены, styles.blocks) задаёт значения до CSS; style.css и *.css темы перекрывают их только явным правилом.',
		'6. Служебные классы ядра (is-layout-*, alignwide, wp-block-*) живут в wp-includes/css/dist/block-library — их нельзя править в теме.',
	];

	private VibeWP_HttpTools $http;

	/** Бюджет сканирования: счётчики плюс отметки «упёрлись». */
	private array $budget = [ 'files' => 0, 'bytes' => 0, 'limited' => [] ];

	/** Кэш компонентов из repo-карты (сироты, переопределения, кто подключает part). */
	private ?array $components = null;

	public function __construct() {
		$this->init_paths();
		$this->http = new VibeWP_HttpTools();
	}

	/* ---------- ПУБЛИЧНОЕ API ---------- */

	/**
	 * locate_render: где элемент (selector) или текст действительно рендерится
	 * и какой файл/запись являются источником истины.
	 *
	 * @param array $args selector|text|path
	 */
	public function locate( array $args ): array {
		// Бюджет — на один вызов: локатор живёт в процессе вместе с VibeWP_Tools,
		// и без сброса второй вызов уже ничего бы не нашёл.
		$this->budget = [ 'files' => 0, 'bytes' => 0, 'limited' => [] ];
		$selector = trim( (string) ( $args['selector'] ?? '' ) );
		$text     = trim( (string) ( $args['text'] ?? '' ) );
		if ( '' === $selector && '' === $text ) {
			return $this->tool_error(
				'empty_query',
				'Нужно передать selector и/или text — иначе искать нечего.',
				'Для элемента: selector=".hero__figure". Для фразы: text="Оставить заявку". Путь страницы — опциональный path.'
			);
		}
		$needles = $this->needles( $selector, $text );
		if ( ! $needles ) {
			return $this->tool_error(
				'weak_query',
				'Из запроса не удалось извлечь искомое: «' . ( '' !== $selector ? $selector : $text ) . '».',
				'Передай конкретный класс (#id, .class) или дословный текст элемента.'
			);
		}

		$candidates = [];
		$this->scan_site_options( $needles, $candidates );
		$this->scan_db_templates( $needles, $candidates );
		$this->scan_post_content( $needles, $candidates );
		$this->scan_theme( $needles, $candidates );
		if ( ! $candidates ) {
			// Дешёвый проход по теме ничего не дал — идём в плагины: там живут
			// виджеты и блоки, которые рендерятся ядром (WooCommerce, ACF и т. п.).
			$this->scan_plugins( $needles, $candidates );
		}

		$all        = $candidates;
		$candidates = $this->rank( $candidates );
		$rendered   = $this->probe_rendered(
			isset( $args['path'] ) ? trim( (string) $args['path'] ) : ( '' !== $selector ? '/' : '' ),
			$selector
		);

		$out = [
			'ok'             => true,
			'query'          => [
				'selector' => $selector,
				'text'     => $text,
			],
			'needles'        => array_map( static fn( $n ) => $n['needle'], $needles ),
			'candidates'     => $candidates,
			'found'          => count( $candidates ),
			'token_meanings' => $this->token_meanings( $needles ),
			'override_order' => self::OVERRIDE_ORDER,
		];
		if ( null !== $rendered ) {
			$out['rendered'] = $rendered;
		}
		if ( $candidates ) {
			$out['decision'] = $this->decision( $candidates[0], $rendered, $all );
		} else {
			$out['decision']      = 'Источник не найден ни в теме, ни в плагинах, ни в контенте записей.';
			$out['next_action']   = 'Проверь селектор по фактическим классам страницы (page_snapshot), уточни text или ищи вручную через fs_grep по конкретной папке темы.';
		}
		if ( ! empty( $this->budget['limited'] ) ) {
			$out['limited'] = $this->budget['limited'];
		}
		return $out;
	}

	/* ---------- ИГЛЫ ПОИСКА ---------- */

	/**
	 * Что именно искать: классы/id из селектора, имена блоков, значения атрибутов
	 * и дословный текст. Бессмысленные теги (`div`, `span`, `p`) отсекаются
	 * IGNORE_TAGS, а осмысленные (`footer`, `nav`) остаются — по ним находится
	 * разметка компонента, когда класс неизвестен.
	 *
	 * @return array<int, array{needle: string, kind: string, weight: int}>
	 */
	private function needles( string $selector, string $text ): array {
		$out = [];
		if ( '' !== $text ) {
			$out[] = [ 'needle' => $text, 'kind' => 'text', 'weight' => 4 ];
		}
		if ( '' !== $selector ) {
			// Список (".a, .b") режем на части: искать будем каждый класс отдельно.
			foreach ( preg_split( '/,/', $selector ) ?: [] as $chain_part ) {
				if ( preg_match_all( '/([#.])([a-zA-Z_][a-zA-Z0-9_-]*)/', $chain_part, $m, PREG_SET_ORDER ) ) {
					foreach ( $m as $p ) {
						$token = $p[2];
						if ( in_array( strtolower( $token ), self::PSEUDO_WORDS, true ) ) {
							continue;
						}
						$out[] = [
							'needle' => $token,
							'kind'   => '#' === $p[1] ? 'id' : ( str_starts_with( $token, 'wp-block-' ) ? 'block' : 'class' ),
							'weight' => '#' === $p[1] ? 5 : 4,
						];
					}
				}
				if ( preg_match_all( '/\[\s*([a-zA-Z_][a-zA-Z0-9_-]*)\s*=/', $chain_part, $am ) ) {
					foreach ( $am[1] as $attr ) {
						$out[] = [ 'needle' => $attr, 'kind' => 'attribute', 'weight' => 2 ];
					}
				}
				// Одиночные теги цепочки (`footer nav a`): в файлах темы ищем саму
				// разметку `<footer`, иначе селектор из одних тегов оставался бы
				// «непонятным запросом» — а это самый частый вопрос про шапку и футер.
				foreach ( preg_split( '/[\s>+~]+/', trim( $chain_part ) ) ?: [] as $piece ) {
					if ( ! preg_match( '/^([a-zA-Z][a-zA-Z0-9]*)$/', $piece, $tm ) ) {
						continue;
					}
					$tag = strtolower( $tm[1] );
					if ( in_array( $tag, self::IGNORE_TAGS, true ) ) {
						continue;
					}
					$out[] = [ 'needle' => $tag, 'kind' => 'tag', 'weight' => 3 ];
				}
			}
		}
		$seen  = [];
		$clean = [];
		foreach ( $out as $n ) {
			$key = $n['kind'] . ':' . $n['needle'];
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$clean[]      = $n;
			if ( count( $clean ) >= 8 ) {
				break;
			}
		}
		return $clean;
	}

	/* ---------- СКАНИРОВАНИЕ СЛОЁВ ---------- */

	/**
	 * Тексты, которых нет ни в одном файле: название сайта и tagline живут в
	 * опциях, а блоки core/site-title и core/site-tagline их только выводят.
	 * Без этого слоя агент искал фразу из подвала по всей теме и не находил.
	 *
	 * @param array $needles
	 * @param array $candidates
	 */
	private function scan_site_options( array $needles, array &$candidates ): void {
		foreach ( [ 'blogname' => (string) get_option( 'blogname' ), 'blogdescription' => (string) get_option( 'blogdescription' ) ] as $option => $value ) {
			$value = trim( $value );
			if ( '' === $value ) {
				continue;
			}
			foreach ( $needles as $needle ) {
				if ( 'text' !== $needle['kind'] ) {
					continue;
				}
				$hit = 0 === strcasecmp( $needle['needle'], $value )
					|| ( mb_strlen( $needle['needle'] ) >= 4 && false !== mb_stripos( $value, $needle['needle'] ) );
				if ( ! $hit ) {
					continue;
				}
				$candidates[] = [
					'source'   => 'site_option',
					'priority' => self::LAYERS['site_option'],
					'where'    => 'Настройки → Общие, опция ' . $option,
					'ref'      => [ 'option' => $option ],
					'needle'   => $needle['needle'],
					'line'     => 0,
					'snippet'  => $this->clip( $value ),
					'note'     => 'текст хранится в опции сайта: в файлах темы его искать бесполезно, правь значение через wp_exec (update_option)',
				];
			}
		}
	}

	/**
	 * Шаблоны FSE в БД: wp_template, wp_template_part, переиспользуемые блоки
	 * и паттерны, сохранённые пользователем. Ключевое различие — origin:
	 * «custom» означает, что запись перекрывает файл темы, а любые другие
	 * значения — что в БД лежит синхронизированная копия, и править надо файл.
	 *
	 * @param array $needles
	 * @param array $candidates
	 */
	private function scan_db_templates( array $needles, array &$candidates ): void {
		$types = [
			'wp_template'      => 'db_template',
			'wp_template_part' => 'db_template_part',
			'wp_block'         => 'db_reusable_block',
			'wp_pattern'       => 'db_pattern',
		];
		foreach ( $types as $post_type => $layer ) {
			if ( ! post_type_exists( $post_type ) ) {
				continue;
			}
			$ids = (array) get_posts( [
				'post_type'      => $post_type,
				'post_status'    => 'any',
				'posts_per_page' => 40,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
			] );
			foreach ( $ids as $post_id ) {
				$post = get_post( (int) $post_id );
				if ( ! $post || '' === (string) $post->post_content ) {
					continue;
				}
				$theme_of = (string) get_post_meta( $post->ID, '_wp_theme', true );
				$origin   = (string) get_post_meta( $post->ID, '_wp_origin', true );
				$custom   = in_array( $origin, [ '', 'custom' ], true );
				if ( in_array( $post_type, [ 'wp_template', 'wp_template_part' ], true ) ) {
					$themes = wp_get_object_terms( $post->ID, 'wp_theme', [ 'fields' => 'names' ] );
					if ( ! is_wp_error( $themes ) && $themes ) {
						if ( ! in_array( get_stylesheet(), $themes, true ) ) continue;
						$theme_of = get_stylesheet();
						$effective = get_block_template( $theme_of . '//' . $post->post_name, $post_type );
						if ( ! $effective || (int) $effective->wp_id !== (int) $post->ID ) continue;
						$custom = 'custom' === $effective->source;
						$origin = (string) $effective->source;
					}
				}
				$file     = $this->sibling_theme_file( $post_type, (string) $post->post_name, $theme_of );
				$note     = '';
				$priority = self::LAYERS[ $layer ];
				if ( $custom ) {
					$note = 'кастомизированная запись БД (origin=' . ( '' === $origin ? 'нет мета' : $origin ) . ')'
						. ( $file ? ' перекрывает файл темы ' . $file : '' ) . ' — edit the effective database record with post_edit in Pro or update_template for native templates; changing the theme file will not affect this override.';
				} elseif ( $file && is_file( $this->wp_root . $file ) ) {
					$priority = self::LAYERS['wp_template_part' === $post_type ? 'theme_part' : 'theme_template'];
					$note     = 'в БД синхронизированная копия (origin=' . $origin . '): источник истины — файл ' . $file;
				}
				foreach ( $needles as $needle ) {
					$hit = $this->match_in( (string) $post->post_content, $needle );
					if ( null === $hit ) {
						continue;
					}
					$candidates[] = [
						'source'   => $layer,
						'priority' => $priority,
						'where'    => sprintf( 'запись %d (%s) «%s»', $post->ID, $post_type, mb_substr( (string) $post->post_name, 0, 40 ) ),
						'ref'      => [
							'post_id' => (int) $post->ID,
							'post'    => $post_type,
							'slug'    => (string) $post->post_name,
							'theme'   => $theme_of,
							'origin'  => $origin,
							'file'    => $file,
						],
						'needle'   => $needle['needle'],
						'line'     => $hit['line'],
						'snippet'  => $hit['text'],
						'note'     => $note,
					];
				}
			}
		}
	}

	/** Файл темы, которому «принадлежит» шаблон из БД (для объяснения переопределения). */
	private function sibling_theme_file( string $post_type, string $slug, string $theme_of ): string {
		if ( '' === $slug || '' === $theme_of ) {
			return '';
		}
		$base = 'wp-content/themes/' . $theme_of . '/';
		if ( 'wp_template' === $post_type ) {
			return $base . 'templates/' . $slug . '.html';
		}
		if ( 'wp_template_part' === $post_type ) {
			return $base . 'parts/' . $slug . '.html';
		}
		return '';
	}

	/** Разметка блоков в контенте записей: здесь живёт то, что вставлено из pattern'а. */
	private function scan_post_content( array $needles, array &$candidates ): void {
		$ids = (array) get_posts( [
			'post_type'      => [ 'page', 'post' ],
			'post_status'    => 'publish',
			'posts_per_page' => 40,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'fields'         => 'ids',
		] );
		$front = (int) get_option( 'page_on_front' );
		if ( $front > 0 ) {
			array_unshift( $ids, $front );
		}
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post || '' === (string) $post->post_content ) {
				continue;
			}
			$path  = (string) wp_parse_url( (string) get_permalink( $post ), PHP_URL_PATH );
			$label = sprintf( '%s:%d «%s» %s', $post->post_type, $post->ID, mb_substr( (string) get_the_title( $post ), 0, 40 ), $path ?: '/' );
			foreach ( $needles as $needle ) {
				$hit = $this->match_in( (string) $post->post_content, $needle );
				if ( null === $hit ) {
					continue;
				}
				$candidates[] = [
					'source'   => 'post_content',
					'priority' => self::LAYERS['post_content'],
					'where'    => $label,
					'ref'      => [ 'post_id' => (int) $post->ID, 'path' => $path ],
					'needle'   => $needle['needle'],
					'line'     => $hit['line'],
					'snippet'  => $hit['text'],
					'note'     => 'разметка блока в контенте записи: правь post_content (post_edit), а не файл темы',
				];
			}
		}
	}

	/** Файлы активной темы и, если она дочерняя, родительской. */
	private function scan_theme( array $needles, array &$candidates ): void {
		$theme  = wp_get_theme();
		$slugs  = array_filter( array_unique( [ (string) $theme->get_stylesheet(), (string) $theme->get_template() ] ) );
		$active = (string) $theme->get_stylesheet();
		foreach ( $slugs as $slug ) {
			$abs = $this->content_dir . '/themes/' . $slug;
			if ( ! is_dir( $abs ) ) {
				continue;
			}
			$parent_penalty = $slug === $active ? 0 : 6;
			$files          = [];
			foreach ( $this->walk( $abs ) as $path ) {
				if ( ! in_array( strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) ), self::TEXT_EXTS, true ) ) {
					continue;
				}
				$rel              = 'wp-content/themes/' . $slug . '/' . substr( $path, strlen( $abs ) + 1 );
				$files[ $rel ]    = $path;
			}
			// Порядок обхода файловой системы произволен, а бюджет вызова — нет:
			// без сортировки сканирование обрывалось на assets/, не дойдя до parts/,
			// и инструмент отвечал «источник не найден» на очевидный футер темы.
			$ordered = [];
			foreach ( array_keys( $files ) as $rel ) {
				$ordered[] = [ $files[ $rel ], $rel ];
			}
			usort( $ordered, function ( $x, $y ) {
				return $this->dir_rank( $x[1] ) <=> $this->dir_rank( $y[1] ) ?: strcmp( $x[1], $y[1] );
			} );
			foreach ( $ordered as [ $path, $rel ] ) {
				$body = $this->read_file( $path );
				if ( null === $body ) {
					continue;
				}
				$layer = $this->file_layer( $rel, strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) ) );
				$note  = $slug === $active ? '' : 'файл родительской темы: дочерняя тема перебивает его одноимённым файлом';
				foreach ( $needles as $needle ) {
					$hit = $this->match_in( $body, $needle );
					if ( null === $hit ) {
						continue;
					}
					$candidate = [
						'source'   => $layer,
						'priority' => self::LAYERS[ $layer ] + $parent_penalty,
						'where'    => $rel,
						'ref'      => [ 'path' => $rel, 'theme' => $slug ],
						'needle'   => $needle['needle'],
						'line'     => $hit['line'],
						'snippet'  => $hit['text'],
						'note'     => $note,
					];
					$this->enrich_file_candidate( $rel, $candidate );
					$candidates[] = $candidate;
				}
			}
		}
	}

	/** mu-plugins и активные плагины: резервный проход, когда тема ни при чём. */
	private function scan_plugins( array $needles, array &$candidates ): void {
		$dirs = [ $this->content_dir . '/mu-plugins' ];
		foreach ( (array) get_option( 'active_plugins', [] ) as $plugin_file ) {
			$dir = $this->content_dir . '/plugins/' . dirname( (string) $plugin_file );
			if ( ! in_array( $dir, $dirs, true ) ) {
				$dirs[] = $dir;
			}
		}
		foreach ( $dirs as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			foreach ( $this->walk( $dir ) as $path ) {
				$ext  = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
				if ( ! in_array( $ext, self::TEXT_EXTS, true ) ) {
					continue;
				}
				// Админские шаблоны плагинов на витрине не рендерятся, но по тегу
				// `footer` давали пять мусорных кандидатов раньше темы.
				if ( false !== stripos( $path, '/admin/' ) ) {
					continue;
				}
				$body = $this->read_file( $path, self::PLUGIN_MAX_FILES );
				if ( null === $body ) {
					continue;
				}
				foreach ( $needles as $needle ) {
					$hit = $this->match_in( $body, $needle );
					if ( null === $hit ) {
						continue;
					}
					$rel = $this->rel_to_wp( $path );
					$candidates[] = [
						'source'   => 'plugin',
						'priority' => self::LAYERS['plugin'],
						'where'    => $rel,
						'ref'      => [ 'path' => $rel ],
						'needle'   => $needle['needle'],
						'line'     => $hit['line'],
						'snippet'  => $hit['text'],
						'note'     => 'источник в плагине: правки темы его перекроют только CSS-переопределением',
					];
				}
			}
		}
	}

	/* ---------- ПОМОЩНИКИ СБОРКИ ---------- */

	/**
	 * Один проход по содержимому: первая строка, где встречается игла.
	 *
	 * @return array{line: int, text: string}|null
	 */
	private function match_in( string $body, array $needle ): ?array {
		if ( '' === $body ) {
			return null;
		}
		$pattern = match ( $needle['kind'] ) {
			'text'  => null,
			// Тег ищем как отдельное слово, а не как `<footer`: в FSE-разметке
			// тега нет вообще — там `Slug: тема/footer`, `core/template-part/footer`
			// и `"tagName":"footer"`, и по «острому» шаблону футер темы не находился.
			// Дефис и подчёркивание в границах слова: «nav» не совпадёт с «main-nav».
			default => '~(?<![\w-])' . preg_quote( $needle['needle'], '~' ) . '(?![\w-])~i',
		};
		foreach ( preg_split( '/\r?\n/', $body ) as $idx => $line ) {
			if ( null === $pattern ) {
				if ( false === stripos( $line, $needle['needle'] ) ) {
					continue;
				}
			} elseif ( 1 !== @preg_match( $pattern, $line ) ) {
				continue;
			}
			return [ 'line' => $idx + 1, 'text' => $this->clip( $line ) ];
		}
		return null;
	}

	/** Фрагмент строки без переносов, умещаемся в SNIPPET_BYTES. */
	private function clip( string $line ): string {
		$line = trim( preg_replace( '/\s+/u', ' ', $line ) ?? $line );
		return strlen( $line ) > self::SNIPPET_BYTES ? substr( $line, 0, self::SNIPPET_BYTES ) . '…' : $line;
	}

	/** Обход дерева темы/плагина с защитой от vendor-свалов и гигантских файлов. */
	private function walk( string $abs ): array {
		$files = [];
		if ( ! is_dir( $abs ) ) {
			return $files;
		}
		try {
			$it = new RecursiveIteratorIterator(
				new RecursiveCallbackFilterIterator(
					new RecursiveDirectoryIterator( $abs, FilesystemIterator::SKIP_DOTS ),
					static function ( $current ) {
						$name = $current->getFilename();
						if ( '' === $name || '.' === $name[0] ) {
							return false;
						}
						if ( $current->isDir() ) {
							return ! in_array( $name, [ 'node_modules', 'vendor', '.git', 'images', 'fonts', 'audio', 'video' ], true );
						}
						return true;
					}
				),
				RecursiveIteratorIterator::SELF_FIRST
			);
			$it->setMaxDepth( 4 );
			foreach ( $it as $file ) {
				if ( $file->isFile() ) {
					$files[] = $file->getPathname();
				}
			}
		} catch ( \Throwable $e ) {
			$this->budget['limited']['walk'] = true;
		}
		return $files;
	}

	/** Чтение файла в рамках бюджета вызова; null — файл не читали. */
	private function read_file( string $path, int $cap = self::SCAN_MAX_FILES ): ?string {
		if ( $this->budget['files'] >= $cap ) {
			$this->budget['limited']['scan_files'] = true;
			return null;
		}
		if ( filesize( $path ) > self::SCAN_FILE_BYTES ) {
			return null;
		}
		if ( $this->budget['bytes'] >= self::SCAN_TOTAL_BYTES ) {
			$this->budget['limited']['scan_bytes'] = true;
			return null;
		}
		$body = @file_get_contents( $path );
		if ( false === $body ) {
			return null;
		}
		$this->budget['files']++;
		$this->budget['bytes'] += strlen( $body );
		return $body;
	}

	/**
	 * Очередность обхода каталогов темы: сначала источники истины шаблонов,
	 * потом токены и стили, в последнюю очередь — ассеты.
	 */
	private function dir_rank( string $rel ): int {
		return match ( true ) {
			str_ends_with( $rel, 'theme.json' )                                          => 0,
			str_contains( $rel, '/templates/' )                                           => 1,
			str_contains( $rel, '/parts/' ) || str_contains( $rel, '/template-parts/' )   => 2,
			str_contains( $rel, '/patterns/' )                                            => 3,
			str_ends_with( $rel, 'style.css' )                                            => 4,
			str_contains( $rel, '/assets/' )                                              => 6,
			default                                                                       => 5,
		};
	}

	/** Слой файла по его расположению: то, что определяет приоритет правки. */
	private function file_layer( string $rel, string $ext ): string {
		if ( str_ends_with( $rel, 'theme.json' ) ) {
			return 'theme_json';
		}
		if ( str_contains( $rel, '/templates/' ) ) {
			return 'theme_template';
		}
		if ( str_contains( $rel, '/parts/' ) || str_contains( $rel, '/template-parts/' ) ) {
			return 'theme_part';
		}
		if ( str_contains( $rel, '/patterns/' ) ) {
			return 'theme_pattern';
		}
		return 'css' === $ext ? 'theme_css' : 'theme_source';
	}

	private function rel_to_wp( string $abs ): string {
		return str_replace( $this->wp_root, '', $abs );
	}

	/**
	 * Дополняет кандидата-файл сведениями из repo-карты: подключается ли он вообще,
	 * кем, и не является ли мёртвой копией.
	 */
	private function enrich_file_candidate( string $rel, array &$candidate ): void {
		$components = $this->components();
		if ( ! $components ) {
			return;
		}
		foreach ( (array) ( $components['orphans'] ?? [] ) as $orphan ) {
			if ( ( $orphan['path'] ?? '' ) !== $rel ) {
				continue;
			}
			// Мёртвый файл: правка в нём не отобразится ни на одной странице.
			$candidate['priority'] += 20;
			$this->append_note( $candidate, 'файл не рендерится: ' . ( $orphan['reason'] ?? '' ) );
			break;
		}
		if ( 'theme_part' !== $candidate['source'] ) {
			return;
		}
		foreach ( (array) ( $components['parts'] ?? [] ) as $part ) {
			if ( ( $part['file'] ?? '' ) !== $rel ) {
				continue;
			}
			$used                    = array_slice( (array) ( $part['used_by'] ?? [] ), 0, 3 );
			$candidate['used_by']   = $used;
			$count                   = (int) ( $part['used_count'] ?? count( $used ) );
			$candidate['used_count'] = $count;
			if ( $count > 1 ) {
				$this->append_note( $candidate, 'part подключается в ' . $count . ' местах — правка затронет все' );
			} elseif ( $count < 1 ) {
				$this->append_note( $candidate, 'part никуда не подключён — на странице он не рендерится' );
			}
			break;
		}
	}

	/** Аккуратная доклейка пояснения к заметке кандидата. */
	private function append_note( array &$candidate, string $note ): void {
		$note                = trim( $note );
		if ( '' === $note ) {
			return;
		}
		$candidate['note'] = '' === (string) ( $candidate['note'] ?? '' ) ? $note : trim( $candidate['note'] . '. ' . $note );
	}

	/** Компоненты из расширенной карты: один вызов на locate(), ошибки молчаливы. */
	private function components(): array {
		if ( null !== $this->components ) {
			return $this->components;
		}
		$this->components = [];
		try {
			if ( VibeWP_Config::repomap_enabled() ) {
				$map = ( new VibeWP_RepoMap() )->view( [ 'scope' => 'components' ] );
				if ( ! empty( $map['ok'] ) ) {
					$this->components = (array) ( $map['components'] ?? [] );
				}
			}
		} catch ( \Throwable $e ) {
			$this->components = [];
		}
		return $this->components;
	}

	/** Сортировка кандидатов по силе слоя, по одному месту на where. */
	private function rank( array $candidates ): array {
		$by_where = [];
		foreach ( $candidates as $c ) {
			$key = $c['where'];
			if ( isset( $by_where[ $key ] ) ) {
				$also                    = array_merge( (array) ( $by_where[ $key ]['also'] ?? [] ), [ $by_where[ $key ]['needle'], $c['needle'] ] );
				$by_where[ $key ]['also'] = array_values( array_unique( array_filter( $also ) ) );
				$by_where[ $key ]['priority'] = min( (int) $by_where[ $key ]['priority'], (int) $c['priority'] );
				continue;
			}
			$by_where[ $key ] = $c;
		}
		$out = array_values( $by_where );
		foreach ( $out as &$c ) {
			// Совпадение имени файла или записи с иглой — сильный сигнал: для
			// «footer» правится parts/footer.html, а pattern'ов с таким классом десятки.
			$name = strtolower( (string) ( $c['ref']['slug'] ?? ( ! empty( $c['ref']['path'] ) ? basename( $c['ref']['path'] ) : '' ) ) );
			if ( '' !== $name && '' !== $c['needle'] && false !== strpos( $name, strtolower( $c['needle'] ) ) ) {
				$c['priority'] -= 4;
			}
		}
		unset( $c );
		usort( $out, static fn( $a, $b ) => $a['priority'] === $b['priority'] ? strcmp( (string) $a['where'], (string) $b['where'] ) : $a['priority'] <=> $b['priority'] );
		if ( count( $out ) > self::MAX_CANDIDATES ) {
			$this->budget['limited']['candidates'] = true;
			$out = array_slice( $out, 0, self::MAX_CANDIDATES );
		}
		return $out;
	}

	/** Итоговая подсказка: что открыть и чем править. */
	private function decision( array $best, ?array $rendered, array $candidates = [] ): string {
		if ( VibeWP_Edition::is_lite() ) return $this->native_decision( $best, $rendered, $candidates );
		$verb = match ( true ) {
			in_array( $best['source'], [ 'db_template', 'db_template_part', 'db_reusable_block', 'db_pattern' ], true ) => 'прави post_content записи через post_edit',
			'site_option' === $best['source']  => 'прави значение опции через wp_exec (update_option) или в Настройки → Общие, файл темы тут ни при чём',
			'post_content' === $best['source'] => 'прави post_content записи через post_edit',
			'theme_json' === $best['source']   => 'прави токен в theme.json (после правки — обнови кэш стилей перезагрузкой страницы)',
			'theme_css' === $best['source']    => 'прави CSS темы через fs_patch',
			'plugin' === $best['source']       => 'это код плагина: безопаснее переопределить в CSS/child-теме, чем править чужой файл',
			default                            => 'прави файл через fs_patch',
		};
		$text = 'Начни с ' . $best['where'] . ' [' . $best['source'] . '] — ' . $verb . '.';
		$chain = $this->chain( $best, $candidates );
		if ( '' !== $chain ) {
			$text .= ' ' . $chain;
		}
		if ( '' !== (string) ( $best['note'] ?? '' ) ) {
			$text .= ' ' . $best['note'] . '.';
		}
		if ( $rendered && ! empty( $rendered['found'] ) && ! empty( $rendered['source_layer'] ) ) {
			$layer = (array) $rendered['source_layer'];
			$text  .= ' На ' . $rendered['checked'] . ' элемент рендерится как '
				. ( $layer['template_part'] ?? ( $layer['block_in_post_content'] ?? 'не определено' ) ) . '.';
		}
		return $text;
	}

	/**
	 * Цепочка рендера: запись БД подключает part, part ссылается на pattern, и
	 * разметка живёт в файле паттерна. Без этого «начни с записи home» звучит
	 * как «правь шаблон», хотя футер темы определяется другим файлом.
	 */
	private function native_decision( array $best, ?array $rendered, array $candidates = [] ): string {
		$source = $best['source'];
		$path = (string) ( $best['ref']['path'] ?? $best['ref']['file'] ?? $best['where'] );
		$slug = (string) ( $best['ref']['slug'] ?? pathinfo( $path, PATHINFO_FILENAME ) );
		$type = in_array( $source, [ 'theme_part', 'db_template_part' ], true ) ? 'wp_template_part' : 'wp_template';
		if ( in_array( $source, [ 'theme_template', 'theme_part', 'db_template', 'db_template_part' ], true ) && VibeWP_ExecTools::native_operation_available( 'get_template' ) ) {
			$verb = 'read it with wp_action get_template (slug=' . $slug . ', template_type=' . $type . '), then update_template using its state_hash as expected_hash and an exact diff; WordPress writes the native DB override, never the theme file';
		} elseif ( 'post_content' === $source ) {
			$verb = 'прави post_content записи через post_edit (post_id=' . (int) ( $best['ref']['post_id'] ?? 0 ) . ')';
		} elseif ( 'site_option' === $source ) {
			$verb = 'прави значение опции через wp_action get_option/update_option (в пределах scope и прав), файл темы тут ни при чём';
		} elseif ( in_array( $source, [ 'theme_json', 'theme_css' ], true ) && VibeWP_ExecTools::native_operation_available( 'get_global_styles' ) ) {
			$verb = 'предпочти локальные атрибуты блока; для авторизованной общетемовой правки используй wp_action get_global_styles/update_global_styles со структурированными путями (произвольный CSS недоступен)';
		} else {
			$verb = 'этот источник не пишется доступными инструментами Lite — найди нативную поверхность (контент/шаблон/стили), а если её нет, дай точную инструкцию для редактора и контекстную ссылку на Pro, не создавая страницу-замену';
		}
		$text = 'Начни с ' . $best['where'] . ' [' . $source . '] — ' . $verb . '.';
		$chain = $this->chain( $best, $candidates );
		if ( '' !== $chain ) {
			$text .= ' ' . $chain;
		}
		if ( '' !== (string) ( $best['note'] ?? '' ) ) {
			$text .= ' ' . $best['note'] . '.';
		}
		if ( $rendered && ! empty( $rendered['found'] ) && ! empty( $rendered['source_layer'] ) ) {
			$layer = (array) $rendered['source_layer'];
			$text  .= ' На ' . $rendered['checked'] . ' элемент рендерится как '
				. ( $layer['template_part'] ?? ( $layer['block_in_post_content'] ?? 'не определено' ) ) . '.';
		}
		return $text;
	}

	private function chain( array $best, array $candidates ): string {
		$steps = [ $best['where'] ];
		$cur   = $best;
		for ( $i = 0; $i < 3; $i++ ) {
			$next = $this->next_in_chain( $cur, $candidates, $steps );
			if ( null === $next ) {
				break;
			}
			$steps[] = $next['where'];
			$cur     = $next;
		}
		if ( count( $steps ) < 2 ) {
			return '';
		}
		return 'Цепочка: ' . implode( ' → ', $steps )
			. '; разметку меняй в последнем звене (тогда правка видна везде), а в первом — только для этой страницы.';
	}

	/**
	 * Следующее звено по ссылке `wp:template-part` / `wp:pattern` из совпавшей
	 * строки. Уже посещённые звенья не возвращаются — иначе цикл по self-link.
	 *
	 * @param array<int, string> $visited
	 * @return array<string, mixed>|null
	 */
	private function next_in_chain( array $from, array $candidates, array $visited ): ?array {
		$line = (string) ( $from['snippet'] ?? '' );
		if ( '' === $line || ! preg_match( '/wp:(?:template-part|pattern)\s+\{[^}]*"slug":"([^"]+)"/', $line, $m ) ) {
			return null;
		}
		$segs = explode( '/', $m[1] );
		$slug = strtolower( trim( (string) end( $segs ) ) );
		if ( '' === $slug ) {
			return null;
		}
		// Сначала точное совпадение имени: ссылка {"slug":"тема/footer"} ведёт в
		// patterns/footer.php, а не в первый попавшийся footer-centered.php.
		$fallback = null;
		foreach ( $candidates as $c ) {
			$path = (string) ( $c['ref']['path'] ?? '' );
			if ( '' === $path || in_array( (string) ( $c['where'] ?? '' ), $visited, true ) ) {
				continue;
			}
			if ( ! in_array( (string) ( $c['source'] ?? '' ), [ 'theme_part', 'theme_pattern' ], true ) ) {
				continue;
			}
			$base = strtolower( (string) pathinfo( $path, PATHINFO_FILENAME ) );
			if ( $base === $slug ) {
				return $c;
			}
			if ( null === $fallback && str_starts_with( $base, $slug . '-' ) ) {
				$fallback = $c;
			}
		}
		return $fallback;
	}

	/* ---------- ОТРАЖЕНИЕ В ИТОГОВОМ HTML ---------- */

	/**
	 * Probe по фактическому DOM: существует ли селектор на странице и из какого
	 * слоя он пришёл. Ошибку снимка не считаем отказом инструмента — просто
	 * говорим, что проверить не удалось.
	 *
	 * @return array<string, mixed>|null
	 */
	private function probe_rendered( string $path, string $selector ): ?array {
		if ( '' === $path || '' === $selector ) {
			return null;
		}
		$snap = $this->http->page_snapshot( [ 'path' => $path, 'selector' => $selector ] );
		if ( empty( $snap['ok'] ) ) {
			return [
				'checked' => $path,
				'found'   => false,
				'code'    => (string) ( $snap['code'] ?? '' ),
				'note'    => (string) ( $snap['error'] ?? 'Снимок страницы не выполнен.' ),
			];
		}
		$layer = (array) ( $snap['source_layer'] ?? [] );
		return [
			'checked'          => $path,
			'found'            => true,
			'matches'          => (int) ( $snap['matches'] ?? 0 ),
			'source_layer'     => $layer ? $layer : null,
			'block_attributes' => $layer['block_attrs'] ?? null,
			'classes'          => array_slice( (array) ( $snap['classes'] ?? [] ), 0, 24 ),
		];
	}

	/* ---------- СМЫСЛ КЛАССА: ТОКЕНЫ И СЛУЖЕБНЫЕ КЛАССЫ ЯДРА ---------- */

	/**
	 * Объясняет классы, которые правятся не в CSS: токены theme.json (has-*-color,
	 * has-*-font-size), служебные классы block library и классы блоков. Без этого
	 * агент переписывает style.css, а значение берётся из атрибута блока.
	 */
	private function token_meanings( array $needles ): array {
		$out       = [];
		$tokens    = $this->theme_tokens();
		$core_css  = 'wp-includes/css/dist/block-library/style.min.css';
		foreach ( $needles as $needle ) {
			$class = $needle['needle'];
			if ( ! in_array( $needle['kind'], [ 'class', 'block' ], true ) ) {
				continue;
			}
			if ( preg_match( '/^has-(.+?)-(background-color|border-color|color)$/', $class, $m ) ) {
				$attr  = [ 'background-color' => 'backgroundColor', 'border-color' => 'borderColor', 'color' => 'textColor' ][ $m[2] ];
				$tok   = $tokens['color'][ $m[1] ] ?? null;
				$out[] = [
					'class'      => $class,
					'meaning'    => $tok ? 'токен цвета из theme.json' : 'класс выглядит как токен theme.json, но в активной теме такого цвета в палитре нет',
					'declared'   => (bool) $tok,
					'token'      => $m[1],
					'value'      => $tok['value'] ?? '',
					'defined_in' => $tok['file'] ?? 'токена нет в theme.json активной темы: значение задаётся CSS темы/плагина или child-темы',
					'set_by'     => 'атрибут блока ' . $attr . ' (он в post_content или в разметке шаблона)',
					'edit'       => $tok
						? 'значение токена меняется в theme.json, сам класс снимается атрибутом блока; переопределение CSS работает хуже — has-* идёт после правил темы'
						: 'объяви токен в theme.json (settings.color.palette) или переопредели точным селектором — правка чужого has-* правила темы не сработает',
				];
			} elseif ( preg_match( '/^has-(.+?)-font-size$/', $class, $m ) ) {
				$tok = $tokens['fontSize'][ $m[1] ] ?? null;
				$out[] = [
					'class'      => $class,
					'meaning'    => $tok ? 'токен размера шрифта из theme.json' : 'класс выглядит как токен размера, но в активной теме такого размера нет',
					'declared'   => (bool) $tok,
					'token'      => $m[1],
					'value'      => $tok['value'] ?? '',
					'defined_in' => $tok['file'] ?? 'токена нет в theme.json активной темы: проверь settings.typography.fontSizes и CSS темы',
					'set_by'     => 'атрибут блока fontSize',
					'edit'       => 'меняй размер в theme.json или атрибут блока, а не в CSS',
				];
			} elseif ( preg_match( '/^is-layout-|^align|^wp-block-/', $class ) || in_array( $class, [ 'has-text-color', 'has-background' ], true ) ) {
				$out[] = [
					'class'      => $class,
					'meaning'    => 'служебный класс ядра (block library), не придуманный темой',
					'defined_in' => $core_css,
					'set_by'     => str_starts_with( $class, 'wp-block-' ) ? 'имя блока core/' . substr( $class, 9 ) : 'атрибуты/раскладка блока',
					'edit'       => 'не правь ядро и не удаляй класс из разметки: переопредели правило в CSS дочерней темы точным селектором',
				];
			}
		}
		return $out;
	}

	/**
	 * Токены theme.json активной (и родительской) темы: цвета палитры и размеры
	 * шрифтов — именно они дают классы has-*.
	 *
	 * @return array{color: array, fontSize: array}
	 */
	private function theme_tokens(): array {
		$out = [ 'color' => [], 'fontSize' => [] ];
		$theme = wp_get_theme();
		foreach ( array_filter( array_unique( [ (string) $theme->get_stylesheet(), (string) $theme->get_template() ] ) ) as $slug ) {
			$rel  = 'wp-content/themes/' . $slug . '/theme.json';
			$abs  = $this->wp_root . $rel;
			// theme.json читаем мимо бюджета: файл маленький, он нужен всегда и
			// именно он объясняет классы has-*, а после скана темы бюджет обычно исчерпан.
			if ( ! is_file( $abs ) || filesize( $abs ) > self::SCAN_FILE_BYTES ) {
				continue;
			}
			$body = @file_get_contents( $abs );
			if ( ! is_string( $body ) || '' === $body ) {
				continue;
			}
			$json = json_decode( $body, true );
			if ( ! is_array( $json ) ) {
				continue;
			}
			$palettes = [ (array) ( $json['settings']['color']['palette'] ?? [] ) ];
			foreach ( (array) ( $json['settings']['color']['palettes'] ?? [] ) as $named ) {
				$palettes[] = (array) ( $named['palette'] ?? [] );
			}
			foreach ( $palettes as $palette ) {
				foreach ( $palette as $item ) {
					if ( ! empty( $item['slug'] ) ) {
						$out['color'][ (string) $item['slug'] ] = [ 'value' => (string) ( $item['color'] ?? '' ), 'file' => $rel ];
					}
				}
			}
			foreach ( (array) ( $json['settings']['typography']['fontSizes'] ?? [] ) as $size ) {
				if ( ! empty( $size['slug'] ) ) {
					$out['fontSize'][ (string) $size['slug'] ] = [ 'value' => (string) ( $size['size'] ?? '' ), 'file' => $rel ];
				}
			}
		}
		return $out;
	}
}
