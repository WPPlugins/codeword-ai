<?php
/**
 * Защита целостности ядра WordPress (п.25d, v0.10.3).
 *
 * Причина появления — инцидент чата #416: агент через wp_exec выполнил
 * activate_plugin(), а затем `update_option('active_plugins', (array) get_option(...))`.
 * Значение опции превратилось в `[""]`, WordPress перестал загружать ЛЮБЫЕ плагины,
 * эндпоинты VibeCodeWP исчезли, UI показал «AJAX ошибка», а повторная активация
 * в админке падала снова — агент продолжал дёргать ту же опцию.
 *
 * Четыре барьера:
 *  1. guard_code()  — отказ на текстовом уровне: код для wp_exec с активацией плагинов,
 *     записью в active_plugins или записью в wp-content/plugins/ не исполняется вовсе;
 *  1b. subprocess_veto() — фильтр `pre_update_option_active_plugins` внутри самого
 *     подпроцесса: regex обходится конкатенацией (`'active_'.'plugins'`) и вызовом
 *     activate_plugin(), а на пути записи в БД обойти нечего — значение возвращается
 *     прежним, строка wp_options не меняется; обходных флагов в подпроцессе больше нет —
 *     штатная миграция slug живёт в родительском процессе, где этот фильтр не зарегистрирован;
 *  2. guard_write_path() — отказ на уровне ФС: запись в wp-content/plugins/* (чужие
 *     плагины) закрыта, правки делаются в теме или mu-plugin (правило из ui-design);
 *  3. ensure_alive() — после любого шага список плагинов перепроверяется и чинится,
 *     причём то же самое делает mu-plugin на muplugins_loaded (он живёт всегда,
 *     даже когда active_plugins уже сломан — единственный способ выздороветь сам).
 *
 * Осознанное отключение: register_deactivation_hook ставит флаг GUARD_OFF, и тогда
 * guard не возвращает плагин в список — пользователь выключил его намеренно.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-vibewp-kernelguard-runtime.php';

class VibeWP_KernelGuard {
	use VibeWP_KernelGuard_Runtime;

	/** slug плагина в active_plugins (используется и mu-plugin'ом — он не знает констант). */
	const SELF_SLUG_FALLBACK = 'vibecodewp/vibecodewp.php';

	/** Эталонный список активных плагинов, который guard помнит как безопасный. */
	const BACKUP_KEY = 'vibecodewp_active_plugins_backup';

	/** Журнал срабатываний guard'а (последние N событий, видно в диагностике). */
	const EVENTS_KEY = 'vibecodewp_guard_events';

	/** Хэш доставленного mu-plugin'а (чтобы не пересчитывать md5 на каждом запросе). */
	const MU_HASH_KEY = 'vibecodewp_muplugin_hash';

	/** Имя mu-plugin'а: источник лежит в плагине, доставка — install_mu_plugin(). */
	const MU_FILE = 'vibecodewp-kernel-guard.php';

	/** Флаг «выключено намеренно» (ставится хуком деактивации). */
	const OFF_KEY = 'vibecodewp_guard_off';

	/** Сколько событий guard'а хранить в журнале. */
	const MAX_EVENTS = 8;

	/** Метка в выводе подпроцесса: сработал data-layer veto на active_plugins. */
	const VETO_MARKER = '[vcwp-kernel-veto]';

	/** Опасные для ядра конструкции внутри кода wp_exec — запрещены при любых настройках. */
	const DANGEROUS = [
		'~\b(activate|deactivate)_plugins?\s*\(~i'                     => 'activate_plugin()/deactivate_plugins() из кода агента',
		'~\b(delete_plugins?|uninstall_plugin)\s*\(~i'                 => 'удаление плагина из кода агента (delete_plugins()/uninstall_plugin())',
		'~(update|add)_option\s*\(\s*[\'"]active_plugins[\'"]~i'       => 'запись в опцию active_plugins',
		'~delete_option\s*\(\s*[\'"]active_plugins[\'"]~i'             => 'удаление опции active_plugins',
		'~update\s+.*options\b[^;]*active_plugins~is'                  => 'SQL-правка строки active_plugins',
		'~[\'"]checked_plugins[\'"]~i'                                 => 'прямая правка checklist плагинов',
	];

	/**
	 * Писатели в wp-content/plugins/ из кода wp_exec — тот же veto, что fs_*
	 * (барьер 2), но на уровне кода: до появления этого списка file_put_contents
	 * в чужой плагин из подпроцесса проходил, тогда как fs_write той же цели
	 * отказывал — неконсистентность. DANGEROUS_FS снимается только
	 * allow_plugin_writes (реальная разработка плагина). Чтение не запрещено:
	 * file_get_contents чужого плагина легитимен. Ограничение regex — путь,
	 * собранный из констант (WP_PLUGIN_DIR . '/x.php'), не ловится; барьер
	 * страхует от случайного, а не от целеустремлённого обхода. Приписка
	 * (?<!mu-) нужна, чтобы «plugins/» не матчился внутри легитимного mu-plugins/.
	 */
	const DANGEROUS_FS = [
		'~\b(file_put_contents|fwrite|fputs|copy|rename|touch|mkdir|rmdir|unlink)\s*\([^;]*(?<!mu-)plugins/~i' => 'запись/создание/удаление под wp-content/plugins/',
		'~\bfopen\s*\([^;]*(?<!mu-)plugins/[^;]*,\s*[\'"](?:[wacx]|r[bt]*\+)~i'                                            => 'открытие файла wp-content/plugins/ на запись (fopen w/a/c/x)',
		'~\b(shell_exec|exec|passthru|system|popen|proc_open)\s*\([^;]*(?<!mu-)plugins/~i'                    => 'shell-команда, touching wp-content/plugins/',
		'~\bfile_get_contents\s*\(\s*[^;]*(?<!mu-)plugins/[^;]*FILE_APPEND~i'                                 => 'дозапись в файл wp-content/plugins/ (FILE_APPEND)',
	];

	/** Плагин, который guard защищает, в формате active_plugins. */
	public static function self_slug(): string {
		if ( defined( 'VIBECODEWP_PLUGIN_FILE' ) && function_exists( 'plugin_basename' ) ) {
			return plugin_basename( VIBECODEWP_PLUGIN_FILE );
		}
		return self::SELF_SLUG_FALLBACK;
	}

	/**
	 * Сырое значение active_plugins напрямую из БД.
	 * Кэш опций (alloptions) после subprocess негодует: родитель держит старое значение,
	 * поэтому для проверки нужен именно SELECT.
	 */
	public static function raw_list(): array {
		global $wpdb;
		$val = $wpdb->get_var( $wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'active_plugins'
		) );
		if ( null === $val ) {
			$val = get_option( 'active_plugins', '' );
		}
		$list = is_serialized( $val ) ? maybe_unserialize( $val ) : $val;
		return is_array( $list ) ? $list : ( is_string( $list ) && '' !== trim( $list ) ? [ $list ] : [] );
	}

	/**
	 * Диагностика состояния: что не так со списком плагинов.
	 * @return array{ok:bool,problems:array,raw:array,clean:array}
	 */
	public static function inspect(): array {
		$raw     = self::raw_list();
		$clean   = [];
		$invalid = 0;
		foreach ( $raw as $p ) {
			$p = is_string( $p ) ? trim( str_replace( '\\', '/', $p ) ) : '';
			if ( '' === $p ) {
				$invalid++;
				continue;
			}
			$clean[] = $p;
		}
		$problems = [];
		if ( $invalid > 0 ) {
			$problems[] = 'empty_entries';       // `[""]` — ровно тот случай из #416
		}
		if ( $clean !== $raw && 0 === $invalid ) {
			$problems[] = 'unnormalized_paths';
		}
		$missing_self = ! in_array( self::self_slug(), $clean, true );
		if ( $missing_self ) {
			$problems[] = 'self_inactive';
		}
		return [
			'ok'       => ! $problems || [ 'self_inactive' ] === $problems,
			'problems' => $problems,
			'raw'      => $raw,
			'clean'    => $clean,
		];
	}

	/** Пользователь выключил плагин сам — не вмешиваемся. */
	public static function off_by_user(): bool {
		return (bool) get_option( self::OFF_KEY, false );
	}

	/**
	 * Запомнить текущий (валидный) список как безопасный эталон.
	 * Вызывается при загрузке плагина и в конце каждого тика.
	 */
	public static function remember(): void {
		$state = self::inspect();
		if ( $state['problems'] && ! in_array( 'self_inactive', $state['problems'], true ) ) {
			return; // не сохраняем заведомо битое значение
		}
		if ( ! in_array( self::self_slug(), $state['clean'], true ) ) {
			return; // нас нет в списке — эталоном это быть не может
		}
		$existing = (array) get_option( self::BACKUP_KEY, [] );
		if ( $existing === $state['clean'] ) {
			return;
		}
		update_option( self::BACKUP_KEY, $state['clean'], false );
	}

	/**
	 * Починить список: убрать пустые записи, вернуть свой slug.
	 * @return array{repaired:bool,before:array,after:array,problems:array}
	 */
	public static function repair( string $reason = '' ): array {
		$state  = self::inspect();
		$before = $state['raw'];
		if ( $state['ok'] ) {
			return [ 'repaired' => false, 'before' => $before, 'after' => $before, 'problems' => $state['problems'] ];
		}

		$target = $state['clean'];
		// Пустой/битый список доверяем эталону из backup — иначе останемся вообще без плагинов.
		if ( ! in_array( self::self_slug(), $target, true ) ) {
			$backup = (array) get_option( self::BACKUP_KEY, [] );
			foreach ( (array) $backup as $p ) {
				$p = is_string( $p ) ? trim( $p ) : '';
				if ( '' !== $p && ! in_array( $p, $target, true ) ) {
					$target[] = $p;
				}
			}
		}
		if ( ! in_array( self::self_slug(), $target, true ) ) {
			$target[] = self::self_slug();
		}
		// Файл должен существовать: WordPress иначе молча игнорирует запись.
		$target = array_values( array_filter( $target, static function ( $p ) {
			if ( ! is_string( $p ) || '' === $p ) {
				return false;
			}
			$dir = function_exists( 'vibewp_plugins_dir' ) ? rtrim( vibewp_plugins_dir(), '/' ) : ( defined( 'WP_PLUGIN_DIR' ) ? rtrim( WP_PLUGIN_DIR, '/' ) : '' );
			return '' !== $dir && file_exists( $dir . '/' . $p );
		} ) );
		// Включение и выключение плагинов — действие человека, не плагина
		// (правило wordpress.org «Changing Active Plugins»). Восстановление
		// списка нужно там, где агент исполняет PHP и может испортить опцию
		// (инцидент чата #416) — то есть в Pro, где есть wp_exec. В Lite wp_exec
		// физически отсутствует (подменный класс инструментов), поэтому Lite
		// список не переписывает: обнаружение и журнал остаются, запись уходит.
		$repaired = false;


		self::log_event( [
			'type'     => $repaired ? 'repair' : 'detected',
			'reason'   => $reason,
			'problems' => $state['problems'],
			'before'   => $before,
			'after'    => $target,
		] );

		return [ 'repaired' => $repaired, 'before' => $before, 'after' => $target, 'problems' => $state['problems'] ];
	}

	/**
	 * Проверка после шага: если список испорчен — чиним немедленно, в этом же запросе.
	 * @return array пустой массив, если всё в порядке
	 */
	public static function ensure_alive( string $reason = 'tick' ): array {
		$state = self::inspect();
		if ( $state['ok'] ) {
			self::remember();
			return [];
		}
		// self_inactive при включённом флаге пользователя — штатная деактивация.
		if ( [ 'self_inactive' ] === $state['problems'] && self::off_by_user() ) {
			return [];
		}
		$rep = self::repair( $reason );
		if ( ! $rep['repaired'] ) {
			return [];
		}
		return $rep;
	}

	/**
	 * Барьер 1: код для wp_exec не должен трогать ядро и писать в чужие плагины.
	 * @return array|null tool_error при находке
	 */
	public static function guard_code( string $code ): ?array {
		foreach ( self::DANGEROUS as $pattern => $label ) {
			if ( preg_match( $pattern, $code ) ) {
				return [
					'ok'          => false,
					'code'        => 'kernel_protected',
					'error'       => 'Операция запрещена: ' . $label . '. Она меняет состав или активность плагинов сайта — '
						. 'это решение человека, а не агента (вплоть до самовыключения самого агента).',
					'next_action' => 'Включать, выключать и удалять плагины может только пользователь: «Плагины → Активные» и «Плагины → Удалить». '
						. 'Если нужен PHP-хук на сайте — запиши код в mu-plugin (wp-content/mu-plugins/) или в functions.php активной темы; '
						. 'существующие плагины читай, но не меняй их состав. Остановись и спроси пользователя, если удаление действительно нужно задаче.',
				];
			}
		}
		// Барьер 2 на уровне кода: тем же wp_exec агент мог перезаписать файл чужого
		// плагина, минуя fs_write/fs_patch. allow_plugin_writes снимает только эту часть:
		// активация (DANGEROUS) запрещена при любом значении флага.
		if ( ! VibeWP_Config::allow_plugin_writes() ) {
			foreach ( self::DANGEROUS_FS as $pattern => $label ) {
				if ( preg_match( $pattern, $code ) ) {
					return [
						'ok'          => false,
						'code'        => 'plugin_write_forbidden',
						'error'       => 'Операция запрещена: ' . $label . '. Запись в wp-content/plugins/ из кода — '
							. 'тот же запрет, что у fs_write/fs_patch: правка чужого плагина делает изменение неоткатываемым.',
						'next_action' => 'Сделай это в теме (patterns/parts/templates, theme.json, functions.php) или '
							. 'mu-plugin (wp-content/mu-plugins/); существующий плагин читай через file_get_contents/fs_read. '
							. 'Если пользователь явно просит починить ЕГО плагин в wp-content/plugins/ — попроси включить '
							. 'allow_plugin_writes в config.php и повтори запрос.',
					];
				}
			}
		}
		return null;
	}

	/**
	 * Барьер 1b: PHP-код вставки в bootstrap подпроцесса wp_exec.
	 *
	 * guard_code() — статический regex, его можно обойти конкатенацией имени опции или
	 * косвенным вызовом (activate_plugin() внутри тоже зовёт update_option('active_plugins')).
	 * Этот фильтр стоит на самом пути записи: `update_option()` применяет
	 * `pre_update_option_active_plugins` ДО сравнения с прежним значением, поэтому возврат
	 * старого значения приводит к «значения равны → ничего не пишем» (wp-includes/option.php).
	 *
	 * Прежний обходной флаг $GLOBALS['vcwp_kernel_veto_off'] убран: он был нужен только
	 * миграции Install, а она исполняется в родительском процессе, где этот фильтр не
	 * зарегистрирован; внутри же подпроцесса флаг был кнопкой разоружения барьера —
	 * код агента мог выставить его сам.
	 */
	public static function subprocess_veto(): string {
		$code = <<<'PHP'
add_filter( 'pre_update_option_active_plugins', function ( $value, $old_value ) {
	$keep = get_option( 'active_plugins', array() );
	if ( ! is_array( $keep ) || ! array_filter( $keep ) ) {
		$keep = is_array( $old_value ) ? $old_value : array();
	}
	fwrite( STDERR, "\nMARKER запись в active_plugins отклонена защитой ядра VibeCodeWP\n" );
	return $keep;
}, 5, 2 );
PHP;
		return str_replace( 'MARKER', self::VETO_MARKER, $code ) . "\n";
	}

	/**
	 * Барьер 2: путь на запись не должен вести в чужой плагин.
	 * @param string $rel путь относительно ABSPATH (wp-content/plugins/…)
	 */
	public static function guard_write_path( string $rel ): ?array {
		$rel = strtolower( ltrim( str_replace( '\\', '/', $rel ), '/' ) );
		if ( strpos( $rel, 'wp-content/plugins/' ) !== 0 ) {
			return null;
		}
		if ( VibeWP_Config::allow_plugin_writes() ) {
			return null;
		}
		return [
			'ok'          => false,
			'code'        => 'plugin_write_forbidden',
			'error'       => 'Запись в wp-content/plugins/ запрещена: правка чужого плагина или создание нового '
				. 'для визуальной задачи отключает сайт и делает изменение неоткатываемым.',
			'next_action' => 'Сделай это в теме: pattern/parts/templates активной темы, theme.json (токены), functions.php; '
				. 'для PHP-логики без правки темы — mu-plugin в wp-content/mu-plugins/. '
				. 'Если задача действительно про разработку плагина, попроси пользователя включить '
				. 'allow_plugin_writes в config.php.',
		];
	}

	/** Короткий журнал срабатываний (видно в настройках плагина и при диагностике). */
	public static function log_event( array $event ): void {
		$event['at'] = current_time( 'mysql' );
		$events      = (array) get_option( self::EVENTS_KEY, [] );
		array_unshift( $events, $event );
		update_option( self::EVENTS_KEY, array_slice( $events, 0, self::MAX_EVENTS ), false );
	}

	/** Пометить, что плагин выключен человеком (хук деактивации). */
	public static function mark_user_deactivation(): void {
		update_option( self::OFF_KEY, 1, false );
	}

	/* ---------- Доставка mu-plugin'а (без него самоисцеление не переносится) ---------- */

	/**
	 * Исходник защиты внутри плагина — единственное место, где его правят.
	 * Путь считается от папки класса, а не от константы: при uninstall плагин не
	 * загружается и VIBECODEWP_PLUGIN_DIR не определена.
	 */
	public static function mu_source_file(): string {
		return dirname( __DIR__ ) . '/mu-plugin/' . self::MU_FILE;
	}

	/** Куда WordPress грузит mu-plugins. */
	public static function mu_target_file(): string {
		// Каталог mu-plugins — резолвером от файла плагина (vibewp_mu_plugins_dir()).
		// Фоллбэк на константу ядра: guard может быть загружен в изолированном
		// подпроцессе, где главный bootstrap плагина не выполнялся.
		$dir = function_exists( 'vibewp_mu_plugins_dir' ) ? rtrim( vibewp_mu_plugins_dir(), '/' ) : ( defined( 'WPMU_PLUGIN_DIR' ) ? rtrim( WPMU_PLUGIN_DIR, '/' ) : '' );
		return $dir . '/' . self::MU_FILE;
	}

	/**
	 * Проверка PHP-файла перед доставкой в mu-plugins.
	 *
	 * Mu-plugin грузится безусловно и вне try/catch: файл с синтаксическим фаталом
	 * уронил бы весь сайт, а не только агента. Поэтому копируем только то, что
	 * проходит `php -l`. Если линтер недоступен (exec запрещён хостингом) — не
	 * мешаем доставке: возврат null.
	 *
	 * @return bool|null true — код валиден, false — фатал, null — проверить нельзя
	 */
	public static function lint_file( string $path ): ?bool {
		if ( ! is_readable( $path ) || ! class_exists( 'VibeWP_Subprocess' ) ) {
			return null;
		}
		return VibeWP_Subprocess::lint_file( $path );
	}

	/** Плашка в админке, если доставку выполнить не удалось (защита неполная). */
	public static function hook_mu_notice(): void {
		add_action( 'admin_notices', static function () {
			$status = self::install_mu_plugin();
			if ( ! empty( $status['ok'] ) ) {
				return;
			}
			printf(
				'<div class="notice notice-error"><p><strong>VibeCodeWP:</strong> защита целостности ядра неполная — %s. '
				. 'Скопируй файл вручную: <code>%s</code> → <code>wp-content/mu-plugins/%s</code>. Без него плагин не сможет '
				. 'восстановить себя, если список активных плагинов будет испорчен.</p></div>',
				esc_html( (string) ( $status['error'] ?? 'неизвестная причина' ) ),
				esc_html( 'wp-content/plugins/' . dirname( self::self_slug() ) . '/mu-plugin/' . self::MU_FILE ),
				esc_html( 'wp-content/mu-plugins/' . self::MU_FILE )
			);
		} );
	}

	/** Плагин включили — запрет на самовосстановление снимаем. */
	public static function clear_user_deactivation(): void {
		delete_option( self::OFF_KEY );
	}
}
