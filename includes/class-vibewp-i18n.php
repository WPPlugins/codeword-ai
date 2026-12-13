<?php
/**
 * VibeWP_I18n — локализация интерфейса и сервисных сообщений + настройки плагина.
 *
 * Единый словарь на язык: assets/i18n/{lang}.json (плоская карта ключ => строка,
 * плейсхолдеры %s/%d). Один и тот же словарь используется и в PHP (сервисные
 * сообщения), и в JS (подписи интерфейса — передаётся через wp_localize_script).
 *
 * Здесь же хранятся настройки (опция WP vibewp_settings): язык и уровень
 * детализации ленты (User/Pro/Dev). Dev — функция платного тарифа, поэтому
 * значение опции при чтении и записи занижается до Pro (см. clamp_level_by_plan).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_I18n {

	/** Поддерживаемые языки (en — базовый/primary). */
	const LANGUAGES = [ 'en', 'ru', 'es', 'de', 'fr', 'pt', 'it', 'ja', 'ar', 'zh' ];

	/** Уровни детализации ленты. Dev доступен только платным тарифам. */
	const LEVELS = [ 'user', 'pro', 'dev' ];

	/** Темы оформления (auto — следует системной prefers-color-scheme). */
	const THEMES = [ 'light', 'dark', 'auto' ];

	/** Имя опции WP с настройками. */
	const OPTION = 'vibewp_settings';

	/** Языки с письмом справа налево. */
	const RTL = [ 'ar' ];

	/** Английские названия языков — для языковой директивы в системном промпте. */
	const LANG_NAMES_EN = [
		'en' => 'English',
		'ru' => 'Russian',
		'es' => 'Spanish',
		'de' => 'German',
		'fr' => 'French',
		'pt' => 'Portuguese',
		'it' => 'Italian',
		'ja' => 'Japanese',
		'ar' => 'Arabic',
		'zh' => 'Chinese',
	];

	/** Кэш словарей: lang => array. */
	private static array $cache = [];

	/** Кэш настроек. */
	private static ?array $settings = null;

	/* ---------- НАСТРОЙКИ ---------- */

	/**
	 * Текущие настройки (с дефолтами и whitelist-валидацией).
	 *
	 * @return array{language:string,info_level:string}
	 */
	public static function get_settings(): array {
		if ( null !== self::$settings ) {
			return self::$settings;
		}
		$raw   = get_option( self::OPTION, [] );
		$raw   = is_array( $raw ) ? $raw : [];
		$lang  = (string) ( $raw['language'] ?? '' );
		$level = (string) ( $raw['info_level'] ?? '' );
		$theme = (string) ( $raw['theme'] ?? '' );
		// ?lang= в URL перекрывает всё (экран TOS — переключение языка).
		if ( isset( $_GET['lang'] ) ) {
			$get_lang = sanitize_key( wp_unslash( $_GET['lang'] ) );
			if ( in_array( $get_lang, self::LANGUAGES, true ) ) {
				$lang = $get_lang;
			}
		}
		if ( ! in_array( $lang, self::LANGUAGES, true ) ) {
			$lang = self::detect_default_lang();
		}
		if ( ! in_array( $level, self::LEVELS, true ) ) {
			$level = 'pro';
		}
		$level = self::clamp_level_by_plan( $level );
		if ( ! in_array( $theme, self::THEMES, true ) ) {
			$theme = 'auto';
		}
		self::$settings = [ 'language' => $lang, 'info_level' => $level, 'theme' => $theme ];
		return self::$settings;
	}

	/**
	 * Сохранить настройки (только валидные значения).
	 *
	 * @return array{language:string,info_level:string}
	 */
	public static function save_settings( array $in ): array {
		$cur   = self::get_settings();
		$lang  = (string) ( $in['language'] ?? $cur['language'] );
		$level = (string) ( $in['info_level'] ?? $cur['info_level'] );
		$theme = (string) ( $in['theme'] ?? $cur['theme'] );
		if ( ! in_array( $lang, self::LANGUAGES, true ) ) {
			$lang = $cur['language'];
		}
		if ( ! in_array( $level, self::LEVELS, true ) ) {
			$level = $cur['info_level'];
		}
		$level = self::clamp_level_by_plan( $level );
		if ( ! in_array( $theme, self::THEMES, true ) ) {
			$theme = $cur['theme'];
		}
		$data           = [ 'language' => $lang, 'info_level' => $level, 'theme' => $theme ];
		self::$settings = $data;
		update_option( self::OPTION, $data );
		return $data;
	}

	/** Язык по умолчанию: локаль сайта, если поддерживаем, иначе en. */
	private static function detect_default_lang(): string {
		// Приоритет 1: URL-параметр ?lang= (экран TOS — переключение языка).
		if ( isset( $_GET['lang'] ) ) {
			$get_lang = sanitize_key( wp_unslash( $_GET['lang'] ) );
			if ( in_array( $get_lang, self::LANGUAGES, true ) ) {
				// Сохраняем выбор в user_meta для устойчивости.
				if ( function_exists( 'get_current_user_id' ) && get_current_user_id() ) {
					update_user_meta( get_current_user_id(), 'vibewp_tos_language', $get_lang );
				}
				return $get_lang;
			}
		}
		// Приоритет 2: выбор пользователя на экране TOS (сохранён в user_meta).
		if ( function_exists( 'get_current_user_id' ) && get_current_user_id() ) {
			$meta = (string) get_user_meta( get_current_user_id(), 'vibewp_tos_language', true );
			if ( $meta && in_array( $meta, self::LANGUAGES, true ) ) {
				return $meta;
			}
		}
		// Приоритет 3: локаль WordPress.
		$locale = function_exists( 'get_locale' ) ? (string) get_locale() : '';
		$code   = strtolower( substr( $locale, 0, 2 ) );
		return in_array( $code, self::LANGUAGES, true ) ? $code : 'en';
	}

	/**
	 * Занизить уровень до разрешённого тарифом.
	 *
	 * Dev-детализация — платная функция, поэтому сохранённый «dev» на Free не должен
	 * ни читаться, ни переживать смену тарифа: крэмп стоит и на чтении, и на
	 * сохранении — опция в БД сама по себе не является источником права.
	 */
	private static function clamp_level_by_plan( string $level ): string {
		if ( 'dev' !== $level ) {
			return $level;
		}
		if ( class_exists( 'VibeWP_Gateway' ) && ! VibeWP_Gateway::is_detail_level_allowed( 'dev' ) ) {
			return 'pro';
		}
		return $level;
	}

	/* ---------- ЯЗЫК / НАПРАВЛЕНИЕ ---------- */

	public static function lang(): string {
		return self::get_settings()['language'];
	}

	public static function info_level(): string {
		return self::get_settings()['info_level'];
	}

	/** Текущая тема оформления: light | dark | auto. */
	public static function theme(): string {
		return self::get_settings()['theme'];
	}

	/** Направление письма для языка (rtl для арабского). */
	public static function dir( ?string $lang = null ): string {
		return in_array( $lang ?? self::lang(), self::RTL, true ) ? 'rtl' : 'ltr';
	}

	/** Язык — RTL? */
	public static function is_rtl( ?string $lang = null ): bool {
		return 'rtl' === self::dir( $lang );
	}

	/** Человекочитаемое (нативное) имя языка — для select в настройках. */
	public static function language_name( ?string $lang = null ): string {
		$d = self::dict( $lang );
		return (string) ( $d['_lang'] ?? ( self::LANG_NAMES_EN[ $lang ?? self::lang() ] ?? 'English' ) );
	}

	/** Английское имя текущего языка — для языковой директивы в промпте. */
	public static function language_name_en( ?string $lang = null ): string {
		return (string) ( self::LANG_NAMES_EN[ $lang ?? self::lang() ] ?? 'English' );
	}

	/** Список языков: code => нативное имя. */
	public static function languages(): array {
		$out = [];
		foreach ( self::LANGUAGES as $c ) {
			$d     = self::dict( $c );
			$out[ $c ] = (string) ( $d['_lang'] ?? ( self::LANG_NAMES_EN[ $c ] ?? $c ) );
		}
		return $out;
	}

	/* ---------- СЛОВАРЬ / ПЕРЕВОД ---------- */

	/** Загрузить и закэшировать словарь языка. */
	public static function dict( ?string $lang = null ): array {
		$lang = $lang ?? self::lang();
		if ( isset( self::$cache[ $lang ] ) ) {
			return self::$cache[ $lang ];
		}
		$safe = preg_replace( '/[^a-z]/', '', strtolower( $lang ) );
		$path = VIBECODEWP_PLUGIN_DIR . 'assets/i18n/' . $safe . '.json';
		$data = [];
		if ( is_readable( $path ) ) {
			$raw = file_get_contents( $path );
			$j   = false !== $raw ? json_decode( $raw, true ) : null;
			if ( is_array( $j ) ) {
				$data = $j;
			}
		}
		self::$cache[ $lang ] = $data;
		return $data;
	}

	/**
	 * Перевести ключ. Фоллбек: текущий язык → en → сам ключ.
	 * Плейсхолдеры %s/%d подставляются через vsprintf (только если переданы $args).
	 */
	public static function t( string $key, array $args = [] ): string {
		$lang = self::lang();
		$dict = self::dict( $lang );
		$val  = $dict[ $key ] ?? null;
		if ( null === $val && 'en' !== $lang ) {
			$val = self::dict( 'en' )[ $key ] ?? null;
		}
		if ( null === $val ) {
			$val = $key;
		}
		$val = (string) $val;
		if ( $args ) {
			$res = @vsprintf( $val, $args );
			if ( false !== $res ) {
				$val = $res;
			}
		}
		return $val;
	}

	/** Есть ли у ключа перевод (с учётом фоллбека на en)? Нужен каталогу ошибок шлюза. */
	public static function has( string $key, ?string $lang = null ): bool {
		$lang = $lang ?? self::lang();
		if ( isset( self::dict( $lang )[ $key ] ) ) {
			return true;
		}
		return 'en' !== $lang && isset( self::dict( 'en' )[ $key ] );
	}

	/** Полный словарь языка (для передачи в JS). */
	public static function all( ?string $lang = null ): array {
		return self::dict( $lang );
	}

	/**
	 * Словарь для JS: текущий язык поверх английского. В отличие от PHP-метода t(),
	 * у клиентского t() нет en-фоллбека, поэтому отсутствующий ключ показал бы сырой
	 * ключ в интерфейсе. Слияние с en закрывает новые/непереведённые строки английскими.
	 */
	public static function js_dict(): array {
		$lang = self::lang();
		if ( 'en' === $lang ) {
			return self::dict( 'en' );
		}
		return array_merge( self::dict( 'en' ), self::dict( $lang ) );
	}
}
