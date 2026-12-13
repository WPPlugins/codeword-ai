<?php
/**
 * VibeWP_EditionSwitch — Lite и Pro не могут работать одновременно.
 *
 * Обе редакции собираются из одной кодовой базы (tools/build.sh) и лежат в разных
 * каталогах («vibecodewp-lite/», «vibecodewp-pro/»), но имя главного файла, константы
 * VIBECODEWP_*, классы VibeWP_*, опции vibecodewp_* и таблицы wp_vibecodewp_* у них
 * ОДИНАКОВЫЕ. Два артефакта в одном запросе означают, что второй define() молча
 * проигрывает первому, а автозагрузка тянет классы из чужого каталога: Pro начинает
 * работать Lite-кодом (с вырезанным shell-исполнением) и наоборот. Поэтому:
 *
 *   - Lite уступает место Pro — его главный файл выходит ДО определения констант;
 *   - Pro снимает Lite с активности, но не трогает ни файлы, ни данные;
 *   - подписка НЕ перевыпускается: лицензия одна на обе редакции (шлюз ключует
 *     подписку по site_id), поэтому /api/activate в переходе не участвует — он
 *     инвалидирует secret_token;
 *   - обнуление счётчиков тарифа делает шлюз по явному POST /api/edition-upgrade,
 *     идемпотентно (повтор не выдаёт кредиты второй раз).
 *
 * Это переход версии плагина (lite → pro), а не тарифа: тариф (Free/Standard/Pro/
 * Enterprise) остаётся ровно тем, что куплен, и никак не меняется из-за редакции.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_EditionSwitch {

	/** Имя главного файла — одинаковое у обеих редакций. */
	const MAIN = 'vibecodewp.php';

	/** Опция с состоянием перехода. Живёт, пока пользователь не скроет плашку. */
	const PENDING_KEY = 'vibecodewp_pending_edition_upgrade';

	/** Сколько раз сходить на шлюз, прежде чем сдаться и показать ошибку. */
	const MAX_ATTEMPTS = 3;

	/** Пауза между попытками переноса, сек (не долбить шлюз на каждой странице). */
	const RETRY_AFTER = 300;

	/** Плашка о завершённом переходе живёт столько и гаснет сама, дней. */
	const NOTICE_DAYS = 30;

	/* ---------- Guard: вызывается из vibecodewp.php до define() ---------- */

	/**
	 * Разрешить ли этому файлу продолжать загрузку.
	 *
	 * @param string      $edition     Редакция этого файла ('lite' | 'pro') — литерал сборки.
	 * @param string      $main_file   __FILE__ главного файла.
	 * @param string|null $loaded_dir  Каталог копии, чьи классы уже объявлены в этом
	 *                                 процессе (по умолчанию — VIBECODEWP_PLUGIN_DIR).
	 *                                 Нужен потому, что ядро WP при активации файл плагина
	 *                                 НЕ подключает: Lite и Pro встречаются в одном
	 *                                 процессе на следующем запросе, когда оба числятся
	 *                                 активными. Загруженную редакцию уже не отменить —
	 *                                 второй набор классов был бы fatal 'Cannot declare
	 *                                 class', поэтому уступившая копия выходит молча.
	 * @return bool false — файл обязан немедленно выйти (уступаем другой копии).
	 */
	public static function enforce( string $edition, string $main_file, ?string $loaded_dir = null ): bool {
		$self   = self::slug_of( $main_file );
		$others = self::active_siblings( $self );
		$loaded = null === $loaded_dir
			? ( defined( 'VIBECODEWP_PLUGIN_DIR' ) ? (string) VIBECODEWP_PLUGIN_DIR : '' )
			: $loaded_dir;

		if ( '' !== $loaded && rtrim( $loaded, '/' ) . '/' !== rtrim( dirname( $main_file ), '/' ) . '/' ) {
			// В процессе уже живёт другая копия: объявлять свои классы нельзя.
			// Pro всё равно должен выключить Lite — сделает это через state (option),
			// а сам стартует на следующем запросе, когда Lite уже не будет в списке.
			if ( 'pro' === $edition ) {
				foreach ( $others as $slug => $ed ) {
					if ( 'lite' === $ed ) {
						self::retire( $slug, $self );
					}
				}
			}
			return false;
		}

		if ( ! $others ) {
			return true;
		}
		if ( 'lite' === $edition ) {
			foreach ( $others as $ed ) {
				// Pro-копия (или копия, чью редакцию не прочитали) активна — уходим:
				// Pro — основная редакция, Lite — вынужденная сборка для wp.org.
				if ( 'lite' !== $ed ) {
					return false;
				}
			}
			return true; // это такие же Lite-копии (дубликат установки) — не лезем
		}
		foreach ( $others as $slug => $ed ) {
			if ( 'lite' === $ed ) {
				self::retire( $slug, $self );
			}
		}
		return true;
	}

	/**
	 * Снять Lite с активности. Файлы, таблицы и креды не трогаются: удаление
	 * артефакта — дело рук пользователя (плашка подскажет где).
	 */
	private static function retire( string $slug, string $replacement ): void {
		// Снятие sibling-редакции с активности живёт в файле, который НЕ едет в
		// Lite-сборку (каталог .org запрещает плагинам деактивировать чужие
		// плагины). В смешанном процессе Lite+Pro этот класс приходит из первой
		// копии (Lite), поэтому решение принимает наличие модуля на диске, а не
		// константа редакции: без модуля retire() молчит — данных не касаемся.
		$module = __DIR__ . '/class-vibewp-proretire.php';
		if ( is_readable( $module ) ) {
			require_once $module;
		}
		if ( class_exists( 'VibeWP_ProRetire' ) ) {
			VibeWP_ProRetire::retire( $slug, $replacement );
		}
	}

	/* ---------- Состояние перехода ---------- */

	/**
	 * Состояние перехода или null, если его нет.
	 * @return array{state:string,from:string,to:string,lite:string,at:int,attempts:int}|null
	 */
	public static function pending(): ?array {
		$opt = get_option( self::PENDING_KEY, false );
		if ( ! is_array( $opt ) || empty( $opt['state'] ) ) {
			return null;
		}
		// Плашка не должна жить вечно: шлюз мог быть недоступен месяцами.
		$at = (int) ( $opt['at'] ?? 0 );
		if ( $at && 'pending' !== $opt['state'] && time() - $at > self::NOTICE_DAYS * 86400 ) {
			delete_option( self::PENDING_KEY );
			return null;
		}
		return $opt;
	}

	/** Запомнить (или обновить) переход: Lite снят, надо перенести подписку. */
	public static function mark_pending( string $lite_slug ): void {
		$old      = self::pending();
		$attempts = is_array( $old ) && ( $old['lite'] ?? '' ) === $lite_slug
			? (int) ( $old['attempts'] ?? 0 )
			: 0;
		update_option(
			self::PENDING_KEY,
			[
				'state'    => 'pending',
				'from'     => 'lite',
				'to'       => 'pro',
				'lite'     => $lite_slug,
				'at'       => time(),
				'attempts' => $attempts,
			],
			false
		);
	}

	/**
	 * Подать сигнал шлюзу, что установка переехала на Pro. Делается не в момент
	 * переключения (тогда запрос уехал бы из-под ноги активатора), а на следующем
	 * админ-запросе — с ограничением числа попыток.
	 */
	public static function maybe_report(): void {
		$pending = self::pending();
		if ( ! $pending || 'pending' !== $pending['state'] ) {
			return;
		}
		if ( class_exists( 'VibeWP_Gateway' ) && null !== VibeWP_Gateway::request_error() ) {
			return;
		}
		$attempts = (int) ( $pending['attempts'] ?? 0 );
		$last     = (int) ( $pending['last_try'] ?? 0 );
		if ( $attempts >= self::MAX_ATTEMPTS || ( $last && time() - $last < self::RETRY_AFTER ) ) {
			return;
		}
		$pending['attempts'] = $attempts + 1;
		$pending['last_try'] = time();
		update_option( self::PENDING_KEY, $pending, false );

		// Lite мог уйти на шлюз не дальше экрана приветствия: привязки нет,
		// переносить нечего — Pro зарегистрируется сам при первом входе.
		if ( ! class_exists( 'VibeWP_Gateway' ) || ! VibeWP_Gateway::is_active() ) {
			self::finish( [ 'transfer' => 'none' ] );
			return;
		}
		$res = VibeWP_Gateway::edition_upgrade();
		if ( is_wp_error( $res ) ) {
			// Сбоя не замечаем на глазах у пользователя: плашка остаётся «в процессе»
			// до третьей попытки, потом честно говорит об ошибке и даёт «Повторить».
			$pending          = self::pending() ?: [ 'state' => 'pending', 'at' => time() ];
			$pending['state'] = $attempts + 1 >= self::MAX_ATTEMPTS ? 'failed' : 'pending';
			$pending['error'] = $res->get_error_message();
			update_option( self::PENDING_KEY, $pending, false );
			return;
		}
		$res['transfer'] = 'gateway';
		self::finish( $res );
	}

	/** Переход завершён: запоминаем результат, плашка покажет его до «Скрыть». */
	private static function finish( array $info ): void {
		$pending           = self::pending() ?: [ 'state' => 'done', 'at' => time() ];
		$pending['state']  = 'done';
		$pending['done_at'] = time();
		foreach ( [ 'transfer', 'switched', 'reset', 'skipped' ] as $k ) {
			if ( array_key_exists( $k, $info ) ) {
				$pending[ $k ] = $info[ $k ];
			}
		}
		update_option( self::PENDING_KEY, $pending, false );
	}

	/* ---------- Хуки и плашка ---------- */

	/** Ставим себе хуки, только если переход действительно был. */
	public static function boot(): void {
		if ( ! self::pending() ) {
			return;
		}
		if ( is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() ) {
			self::maybe_report();
		}
		add_action( 'admin_notices', [ __CLASS__, 'notice' ] );
		add_action( 'admin_post_vibecodewp_edition_notice', [ __CLASS__, 'handle_notice_action' ] );
	}

	/** Плашка о переходе: состояние, счётчики и подсказка про удаление Lite. */
	public static function notice(): void {
		$pending = self::pending();
		if ( ! $pending ) {
			return;
		}
		// Ссылки даём только тем, кто реально может управлять плагинами.
		$can = current_user_can( 'activate_plugins' );
		$cls = 'notice notice-info';
		$out = '';
		switch ( (string) $pending['state'] ) {
			case 'failed':
				$cls = 'notice notice-warning';
				$out = sprintf(
					'<strong>VibeCodeWP:</strong> %s',
					esc_html( VibeWP_I18n::t( 'edition.transferFailed', [ (string) ( $pending['error'] ?? '' ) ] ) )
				);
				break;
			case 'done':
				$text = VibeWP_I18n::t(
					'none' === ( $pending['transfer'] ?? '' ) ? 'edition.transferNone' : 'edition.transferDone'
				);
				$reset = (array) ( $pending['reset'] ?? [] );
				if ( ! empty( $reset['applied'] ) ) {
					$text .= ' ' . VibeWP_I18n::t(
						'edition.transferReset',
						[ (string) ( $reset['credits'] ?? 0 ), (string) ( $reset['dailyRequests'] ?? 0 ) ]
					);
				}
				$out = sprintf( '<strong>VibeCodeWP Pro:</strong> %s', esc_html( $text ) );
				break;
			default:
				$out = sprintf(
					'<strong>VibeCodeWP:</strong> %s',
					esc_html( VibeWP_I18n::t( 'edition.transferring' ) )
				);
		}

		$network_lite = isset( self::network_plugins()[ (string) ( $pending['lite'] ?? '' ) ] );
		if ( $network_lite ) {
			$out = esc_html( VibeWP_I18n::t( 'edition.networkLiteRetained' ) ) . ' ' . ( 'pending' === $pending['state'] ? '' : $out );
		}
		$bits = [ $out ];
		if ( $can && ! $network_lite && self::lite_on_disk() ) {
			$bits[] = sprintf(
				'<a href="%s">%s</a> — %s',
				esc_url( admin_url( 'plugins.php' ) ),
				esc_html( VibeWP_I18n::t( 'edition.pluginsLink' ) ),
				esc_html( VibeWP_I18n::t( 'edition.deleteLite' ) )
			);
		}
		$bits = implode( ' ', $bits );

		if ( $can && 'pending' !== $pending['state'] ) {
			$links = [
				sprintf(
					'<a href="%s">%s</a>',
					esc_url( self::notice_url( 'dismiss' ) ),
					esc_html( VibeWP_I18n::t( 'edition.dismiss' ) )
				),
			];
			if ( 'failed' === $pending['state'] ) {
				$links[] = sprintf(
					'<a href="%s">%s</a>',
					esc_url( self::notice_url( 'retry' ) ),
					esc_html( VibeWP_I18n::t( 'edition.retry' ) )
				);
			}
			$bits .= ' <em>(' . implode( ' · ', $links ) . ')</em>';
		}

		// Своих кнопок «Скрыть»/«Повторить» хватает. is-dismissible не ставим: ядро
		// по классам гасит сразу все notice вида «notice notice-info» у пользователя,
		// включая плагины соседей.
		printf( '<div class="%s"><p>%s</p></div>', esc_attr( $cls ), wp_kses_post( $bits ) );
	}

	/** Ссылка на себя через admin-post: обработчик проверит nonce и права. */
	private static function notice_url( string $what ): string {
		return wp_nonce_url(
			add_query_arg(
				[
					'action' => 'vibecodewp_edition_notice',
					'what'   => $what,
				],
				admin_url( 'admin-post.php' )
			),
			'vibecodewp_edition_notice'
		);
	}

	/** «Скрыть» убирает плашку, «Повторить» даёт шлюзу ещё три попытки. */
	public static function handle_notice_action(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html( VibeWP_I18n::t( 'edition.needRoles' ) ) );
		}
		check_admin_referer( 'vibecodewp_edition_notice' );
		$what = isset( $_GET['what'] ) ? sanitize_key( wp_unslash( $_GET['what'] ) ) : 'dismiss';
		if ( 'retry' === $what ) {
			$pending = self::pending();
			if ( $pending ) {
				$pending['state']    = 'pending';
				$pending['attempts'] = 0;
				$pending['last_try'] = 0;
				unset( $pending['error'] );
				update_option( self::PENDING_KEY, $pending, false );
			}
		} else {
			delete_option( self::PENDING_KEY );
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'plugins.php' ) );
		exit;
	}

	/* ---------- Поиск копий другой редакции ---------- */

	/** Slug главного файла относительно каталога плагинов: «vibecodewp-pro/vibecodewp.php». */
	public static function slug_of( string $file ): string {
		// Каталог плагинов — от файла плагина (vibewp_plugins_dir()), а не склейка
		// константы ядра. Фоллбэк обязателен: этот класс грузится ДО define'ов
		// главного файла (enforce() вызывается из них).
		$dir  = str_replace( '\\', '/', function_exists( 'vibewp_plugins_dir' ) ? rtrim( vibewp_plugins_dir(), '/' ) : ( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '' ) );
		$path = str_replace( '\\', '/', $file );
		if ( '' !== $dir && 0 === strpos( $path, $dir ) ) {
			return ltrim( substr( $path, strlen( $dir ) ), '/' );
		}
		return basename( dirname( $path ) ) . '/' . basename( $path );
	}

	/**
	 * Активные копии плагина, отличные от этой.
	 * @return array<string,string> slug => 'lite' | 'pro' | '' (редакция не прочитана)
	 */
	public static function active_siblings( string $self_slug ): array {
		$out    = [];
		$active = array_unique( array_merge( (array) get_option( 'active_plugins', [] ), array_keys( self::network_plugins() ) ) );
		$plugins = function_exists( 'vibewp_plugins_dir' ) ? rtrim( vibewp_plugins_dir(), '/' ) : ( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '' );
		foreach ( $active as $slug ) {
			$slug = is_string( $slug ) ? trim( $slug ) : '';
			if ( '' === $slug || $slug === $self_slug || ! self::is_ours( $slug ) ) {
				continue;
			}
			$out[ $slug ] = self::edition_of( $plugins . '/' . $slug );
		}
		return $out;
	}

	private static function network_plugins(): array {
		return is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', [] ) : [];
	}

	/**
	 * Наш ли это главный файл: имя файла обязательно наше, каталог — либо
	 * исторический слаг редакции, либо каталог текущей установки, либо любой
	 * другой, но с нашим фирменным литералом в главном файле. Префикс
	 * имени не пережил бы смену permalink: имя пакета диктует каталог, и оно
	 * меняется независимо от продукта (раунд 4 ревью: Lite под slug
	 * code-ai-agent не распознавался Pro, и переезд редакции не срабатывал).
	 */
	private static function is_ours( string $slug ): bool {
		if ( basename( $slug ) !== self::MAIN ) {
			return false;
		}
		$dir = strtolower( basename( dirname( $slug ) ) );
		if ( '' === $dir || '.' === $dir ) {
			return false;
		}
		foreach ( [ 'vibecodewp', 'vibewp', 'temuks-vibecode' ] as $prefix ) {
			if ( 0 === strpos( $dir, $prefix ) ) {
				return true;
			}
		}
		if ( defined( 'VIBECODEWP_PLUGIN_DIR' ) ) {
			$self = strtolower( basename( rtrim( str_replace( '\\', '/', VIBECODEWP_PLUGIN_DIR ), '/' ) ) );
			if ( '' !== $self && $dir === $self ) {
				return true;
			}
		}
		// Неизвестный каталог (смена permalink диктует имя): признаём своим по
		// фирменному литералу сборки в шапке главного файла. Читаем только
		// начало, стоимость сопоставима с edition_of(), который всё равно зовётся следом.
		$plugins_dir = function_exists( 'vibewp_plugins_dir' ) ? rtrim( vibewp_plugins_dir(), '/' ) : ( defined( 'WP_PLUGIN_DIR' ) ? rtrim( WP_PLUGIN_DIR, '/' ) : '' );
		$file        = $plugins_dir . '/' . $slug;
		if ( ! is_readable( $file ) ) {
			return false;
		}
		$head = @file_get_contents( $file, false, null, 0, 4096 );
		return is_string( $head ) && false !== strpos( $head, '$vibecodewp_edition' );
	}

	/** Редакция по главному файлу. Сначала литерал сборки ($vibecodewp_edition),
	 * затем имя каталога (vibecodewp-lite / vibecodewp-pro) — на случай, если файл
	 * не читается или это сборка до появления литерала.
	 * @return string 'lite' | 'pro' | '' — '' значит «не определили».
	 */
	public static function edition_of( string $file ): string {
		$needle = '$vibecodewp_edition';
		if ( is_readable( $file ) ) {
			// Читаем только начало: литерал стоит в шапке файла, а артефакт весит много.
			$head = @file_get_contents( $file, false, null, 0, 4096 );
			if ( is_string( $head ) && false !== strpos( $head, $needle )
				&& preg_match( '/' . preg_quote( $needle, '/' ) . '\s*=\s*\'([a-z]+)\'/', $head, $m ) ) {
				return 'lite' === $m[1] ? 'lite' : 'pro';
			}
		}
		$dir = strtolower( basename( dirname( $file ) ) );
		if ( false !== strpos( $dir, 'lite' ) ) {
			return 'lite';
		}
		if ( false !== strpos( $dir, 'pro' ) ) {
			return 'pro';
		}
		return '';
	}

	/** Все установленные копии плагина на диске: slug => редакция ('' — не понята). */
	public static function installed_mains(): array {
		$out = [];
		$plugins = function_exists( 'vibewp_plugins_dir' ) ? rtrim( vibewp_plugins_dir(), '/' ) : ( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '' );
		if ( '' === $plugins ) {
			return $out;
		}
		foreach ( (array) glob( $plugins . '/*/' . self::MAIN ) as $file ) {
			$slug = self::slug_of( $file );
			if ( ! self::is_ours( $slug ) ) {
				continue;
			}
			$out[ $slug ] = self::edition_of( $file );
		}
		return $out;
	}

	/** Есть ли на диске копия Lite (активна или нет) — для подсказки «можно удалить». */
	public static function lite_on_disk(): bool {
		foreach ( self::installed_mains() as $ed ) {
			if ( 'lite' === $ed ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Есть ли на диске копия ДРУГОЙ редакции, кроме удаляемой. Щадящий uninstall
	 * обязан сохранить общие креды, таблицы и настройки: лицензия одна на обе
	 * редакции, и удаление Lite не имеет права обнулять подписку Pro.
	 *
	 * Неопознанную копию тоже считаем чужой — потерять данные страшнее, чем держать
	 * лишнюю опцию.
	 */
	public static function sibling_installed( string $self_slug, string $self_edition ): bool {
		foreach ( self::installed_mains() as $slug => $ed ) {
			if ( '' !== $self_slug && $slug === $self_slug ) {
				continue;
			}
			if ( '' === $self_edition || $ed !== $self_edition ) {
				return true;
			}
		}
		return false;
	}
}
