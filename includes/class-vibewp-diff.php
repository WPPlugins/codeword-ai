<?php
/**
 * VibeWP_Diff — точечные правки SEARCH/REPLACE.
 *
 * Порт стратегии MultiSearchReplace из Roo-Code (multi-search-replace.ts) на чистый PHP.
 * Принимает текст файла и diff из одного или нескольких блоков:
 *
 *   <<<<<<< SEARCH
 *   точный существующий код
 *   =======
 *   новая замена
 *   >>>>>>> REPLACE
 *
 * Матчинг каждого блока по приоритету:
 *   1) точное построчное совпадение;
 *   2) fuzzy middle-out: окно той же длины, score = схожесть строк (similar_text);
 *   3) порог fuzzy_threshold — ниже него блок попадает в failed (файл не трогаем).
 *
 * При провале возвращает bestMatch с номерами строк — агент делает fs_read и ретраит.
 * Отступы сохраняются как в Roo (relative indent от фактической строки оригинала).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Diff {

	/** Маркеры блоков. */
	const M_SEARCH  = '<<<<<<< SEARCH';
	const M_SEP     = '=======';
	const M_REPLACE = '>>>>>>> REPLACE';

	/** Допустимый «шум» вокруг маркеров (пробелы, лишний '>' как у Sonnet). */
	private const RE_SEARCH  = '/^<{7}\s*SEARCH>?\s*$/';
	private const RE_SEP     = '/^={7}\s*$/';
	private const RE_REPLACE = '/^>{7}\s*REPLACE\s*$/';

	/**
	 * Применить diff к содержимому файла.
	 *
	 * @param string $original  Текущее содержимое файла.
	 * @param string $diff      Текст с блоками SEARCH/REPLACE.
	 * @param float  $threshold Порог схожести для fuzzy-матчинга (0..1).
	 * @return array{success:bool,content:string,applied:int,failed:array,error?:string}
	 */
	public static function apply( string $original, string $diff, float $threshold = 0.85 ): array {
		$diff = self::normalize_newlines( $diff );

		$valid = self::validate_markers( $diff );
		if ( ! $valid['success'] ) {
			return [
				'success' => false,
				'content' => $original,
				'applied' => 0,
				'failed'  => [],
				'error'   => $valid['error'],
			];
		}

		$blocks = self::parse_blocks( $diff );
		if ( empty( $blocks ) ) {
			return [
				'success' => false,
				'content' => $original,
				'applied' => 0,
				'failed'  => [],
				'error'   => 'Не найдено ни одного блока SEARCH/REPLACE. Формат: <<<<<<< SEARCH ... ======= ... >>>>>>> REPLACE',
			];
		}

		// Определяем разделитель строк оригинала, чтобы склеить тем же.
		$line_ending = ( strpos( $original, "\r\n" ) !== false ) ? "\r\n" : "\n";
		$result      = self::split_lines( self::normalize_newlines( $original ) );

		$applied = 0;
		$failed  = [];

		foreach ( $blocks as $block ) {
			$search_lines  = self::split_lines( $block['search'] );
			$replace_lines = ( '' === $block['replace'] ) ? [] : self::split_lines( $block['replace'] );

			// Пустой SEARCH не поддерживаем: для вставки нужен контекст-якорь.
			if ( 0 === count( $search_lines ) || ( 1 === count( $search_lines ) && '' === trim( $search_lines[0] ) ) ) {
				$failed[] = [
					'search'   => $block['search'],
					'error'    => 'Пустой блок SEARCH. Для вставки укажите существующую строку-якорь и добавьте новый код вокруг неё.',
					'score'    => 0,
					'line'     => 0,
				];
				continue;
			}

			if ( $block['search'] === $block['replace'] ) {
				$failed[] = [
					'search' => $block['search'],
					'error'  => 'SEARCH и REPLACE идентичны — менять нечего.',
					'score'  => 1,
					'line'   => 0,
				];
				continue;
			}

			// Exact substring match: long CSS/JSON blocks with blank lines used to fail
			// the line window at 54% even though the bytes existed (chat 1540).
			$joined = implode( "\n", $result );
			$needle = self::normalize_newlines( $block['search'] );
			$at     = ( '' !== $needle ) ? strpos( $joined, $needle ) : false;
			if ( false !== $at ) {
				$joined = substr_replace( $joined, self::normalize_newlines( $block['replace'] ), $at, strlen( $needle ) );
				$result = self::split_lines( $joined );
				$applied++;
				continue;
			}

			$match = self::find_match( $result, $search_lines, $threshold );

			if ( $match['index'] < 0 || $match['score'] < $threshold ) {
				$best = $match['index'] >= 0
					? implode( "\n", array_slice( $result, $match['index'], count( $search_lines ) ) )
					: '';
				$failed[] = [
					'search'    => $block['search'],
					'error'     => sprintf(
						'Не найдено достаточно похожее совпадение (%d%% схожесть, нужно %d%%). Прочитай файл заново (fs_read) и повтори с точным контекстом.',
						(int) round( $match['score'] * 100 ),
						(int) round( $threshold * 100 )
					),
					'score'     => round( $match['score'], 3 ),
					'line'      => $match['index'] >= 0 ? $match['index'] + 1 : 0,
					'bestMatch' => $best,
				];
				continue;
			}

			$index        = $match['index'];
			$matched      = array_slice( $result, $index, count( $search_lines ) );
			$indented_rep = self::reindent( $matched, $search_lines, $replace_lines );

			$before = array_slice( $result, 0, $index );
			$after  = array_slice( $result, $index + count( $search_lines ) );
			$result = array_merge( $before, $indented_rep, $after );
			$applied++;
		}

		$content = implode( $line_ending, $result );

		return [
			'success' => $applied > 0,
			'content' => $content,
			'applied' => $applied,
			'failed'  => $failed,
		];
	}

	/* ---------- ПАРСИНГ И ВАЛИДАЦИЯ ---------- */

	/**
	 * State-machine проверка порядка маркеров (как validateMarkerSequencing в Roo).
	 *
	 * @return array{success:bool,error?:string}
	 */
	private static function validate_markers( string $diff ): array {
		$state = 0; // 0 = START, 1 = AFTER_SEARCH, 2 = AFTER_SEPARATOR.
		$line  = 0;

		$search_count  = 0;
		$sep_count     = 0;
		$replace_count = 0;

		$lines = self::split_lines( self::normalize_newlines( $diff ) );
		foreach ( $lines as $l ) {
			$t = trim( $l );
			if ( preg_match( self::RE_SEARCH, $t ) ) {
				$search_count++;
			}
			if ( preg_match( self::RE_SEP, $t ) ) {
				$sep_count++;
			}
			if ( preg_match( self::RE_REPLACE, $t ) ) {
				$replace_count++;
			}
		}

		foreach ( $lines as $l ) {
			$line++;
			$t = trim( $l );

			switch ( $state ) {
				case 0: // START — ждём SEARCH.
					if ( preg_match( self::RE_SEP, $t ) ) {
						return self::marker_error( '=======', '<<<<<<< SEARCH', $line, $search_count !== $replace_count );
					}
					if ( preg_match( self::RE_REPLACE, $t ) ) {
						return self::marker_error( '>>>>>>> REPLACE', '<<<<<<< SEARCH', $line, false );
					}
					if ( preg_match( self::RE_SEARCH, $t ) ) {
						$state = 1;
					} elseif ( '' !== $t && 0 === strpos( $t, '<<<<<<<' ) ) {
						return self::marker_error( $t, '<<<<<<< SEARCH', $line, false );
					}
					break;

				case 1: // AFTER_SEARCH — ждём =======.
					if ( preg_match( self::RE_SEARCH, $t ) ) {
						return self::marker_error( '<<<<<<< SEARCH', '=======', $line, false );
					}
					if ( preg_match( self::RE_REPLACE, $t ) ) {
						return self::marker_error( '>>>>>>> REPLACE', '=======', $line, false );
					}
					if ( preg_match( self::RE_SEP, $t ) ) {
						$state = 2;
					}
					break;

				case 2: // AFTER_SEPARATOR — ждём REPLACE.
					if ( preg_match( self::RE_SEARCH, $t ) ) {
						return self::marker_error( '<<<<<<< SEARCH', '>>>>>>> REPLACE', $line, false );
					}
					if ( preg_match( self::RE_SEP, $t ) ) {
						return self::marker_error( '=======', '>>>>>>> REPLACE', $line, $search_count !== $replace_count );
					}
					if ( preg_match( self::RE_REPLACE, $t ) ) {
						$state = 0;
					}
					break;
			}
		}

		if ( 0 !== $state ) {
			$expected = ( 1 === $state ) ? '=======' : '>>>>>>> REPLACE';
			return [
				'success' => false,
				'error'   => 'Неожиданный конец diff: не хватает закрывающего маркера ' . $expected . '.',
			];
		}

		return [ 'success' => true ];
	}

	private static function marker_error( string $found, string $expected, int $line, bool $structure ): array {
		if ( $structure ) {
			return [
				'success' => false,
				'error'   => sprintf(
					"Блок diff повреждён: найден '%s' на строке %d, ожидался '%s'. Проверь, что каждый блок — это <<<<<<< SEARCH ... ======= ... >>>>>>> REPLACE, а маркеры внутри кода экранированы.",
					$found,
					$line,
					$expected
				),
			];
		}
		return [
			'success' => false,
			'error'   => sprintf(
				"Некорректный блок diff: '%s' на строке %d, ожидался '%s'.\nПравильный формат:\n<<<<<<< SEARCH\n[точный существующий код]\n=======\n[новая замена]\n>>>>>>> REPLACE",
				$found,
				$line,
				$expected
			),
		];
	}

	/**
	 * Разбить diff на блоки ['search'=>..,'replace'=>..].
	 */
	private static function parse_blocks( string $diff ): array {
		$lines  = self::split_lines( self::normalize_newlines( $diff ) );
		$blocks = [];
		$state  = 0; // 0 = вне блока, 1 = набираем SEARCH, 2 = набираем REPLACE.
		$search = [];
		$replace = [];

		foreach ( $lines as $l ) {
			$t = trim( $l );
			if ( 0 === $state && preg_match( self::RE_SEARCH, $t ) ) {
				$state   = 1;
				$search  = [];
				$replace = [];
				continue;
			}
			if ( 1 === $state && preg_match( self::RE_SEP, $t ) ) {
				$state = 2;
				continue;
			}
			if ( 2 === $state && preg_match( self::RE_REPLACE, $t ) ) {
				$blocks[] = [
					'search'  => self::strip_trailing_blank( $search ),
					'replace' => self::strip_trailing_blank( $replace ),
				];
				$state = 0;
				continue;
			}
			if ( 1 === $state ) {
				$search[] = $l;
			} elseif ( 2 === $state ) {
				$replace[] = $l;
			}
		}

		return $blocks;
	}

	/** Склеить строки, убрав одну завершающую пустую (артефакт переноса перед маркером). */
	private static function strip_trailing_blank( array $lines ): string {
		// Убираем ровно одну пустую строку в конце, если она есть (маркер был с новой строки).
		if ( count( $lines ) > 0 && '' === end( $lines ) ) {
			array_pop( $lines );
		}
		return implode( "\n", $lines );
	}

	/* ---------- МАТЧИНГ ---------- */

	/**
	 * Найти лучшее окно под search_lines. Точное совпадение приоритетнее fuzzy.
	 *
	 * @return array{index:int,score:float}
	 */
	private static function find_match( array $haystack, array $search_lines, float $threshold ): array {
		$n         = count( $search_lines );
		$total     = count( $haystack );
		if ( $n > $total ) {
			return [ 'index' => -1, 'score' => 0 ];
		}

		// 1) Точное совпадение (raw).
		for ( $i = 0; $i + $n <= $total; $i++ ) {
			$exact = true;
			for ( $j = 0; $j < $n; $j++ ) {
				if ( $haystack[ $i + $j ] !== $search_lines[ $j ] ) {
					$exact = false;
					break;
				}
			}
			if ( $exact ) {
				return [ 'index' => $i, 'score' => 1.0 ];
			}
		}

		// 1b) Точное совпадение после нормализации отступов и хвостовых пробелов:
		// длинные CSS-блоки отличаются одним пробелом и больше не тонут в fuzzy 54%.
		$norm_search = array_map( [ self::class, 'normalize_line' ], $search_lines );
		for ( $i = 0; $i + $n <= $total; $i++ ) {
			$same = true;
			for ( $j = 0; $j < $n; $j++ ) {
				if ( self::normalize_line( $haystack[ $i + $j ] ) !== $norm_search[ $j ] ) {
					$same = false;
					break;
				}
			}
			if ( $same ) {
				return [ 'index' => $i, 'score' => 1.0 ];
			}
		}

		// 1c) То же самое, но с раскрытым JSON-экранированием слэшей. Блочная разметка
		// хранит атрибуты вида "patternName":"core\/pattern", а модель, читая объект через
		// REST/JSON, возвращает их как «core/pattern» — раньше из-за этого патч шаблона
		// падал в diff_error, и агент тратил шаги на перечтение (ручной тест 8095, шапка).
		$unesc_search = array_map( [ self::class, 'unescape_slashes' ], $norm_search );
		for ( $i = 0; $i + $n <= $total; $i++ ) {
			$same = true;
			for ( $j = 0; $j < $n; $j++ ) {
				if ( self::unescape_slashes( self::normalize_line( $haystack[ $i + $j ] ) ) !== $unesc_search[ $j ] ) {
					$same = false;
					break;
				}
			}
			if ( $same ) {
				return [ 'index' => $i, 'score' => 1.0 ];
			}
		}

		// 2) Fuzzy middle-out: сравниваем «подстриженные» строки (терпимо к отступам).
		$search_trimmed = array_map( [ self::class, 'rtrim_line' ], array_map( 'ltrim', $search_lines ) );
		$search_chunk   = implode( "\n", $search_trimmed );

		$mid    = intdiv( $total, 2 );
		$left   = $mid;
		$right  = $mid + 1;
		$best   = [ 'index' => -1, 'score' => 0 ];

		while ( $left >= 0 || $right + $n <= $total ) {
			if ( $left >= 0 && $left + $n <= $total ) {
				$score = self::window_similarity( $haystack, $left, $n, $search_chunk );
				if ( $score > $best['score'] ) {
					$best = [ 'index' => $left, 'score' => $score ];
				}
			}
			if ( $right + $n <= $total && $right >= 0 ) {
				$score = self::window_similarity( $haystack, $right, $n, $search_chunk );
				if ( $score > $best['score'] ) {
					$best = [ 'index' => $right, 'score' => $score ];
				}
			}
			$left--;
			$right++;
		}

		return $best;
	}

	/** Нормализованная строка для точного сравнения без отступов и лишних пробелов. */
	private static function normalize_line( string $line ): string {
		return trim( preg_replace( '/[ \t]+/', ' ', $line ) );
	}

	/** Раскрывает JSON-экранирование слэшей: «core\/pattern» → «core/pattern». */
	private static function unescape_slashes( string $line ): string {
		return str_replace( '\\/', '/', $line );
	}

	/** Схожесть окна [start, start+n) с подготовленным search_chunk (0..1). */
	private static function window_similarity( array $haystack, int $start, int $n, string $search_chunk ): float {
		$window = [];
		for ( $k = 0; $k < $n; $k++ ) {
			$window[] = self::rtrim_line( ltrim( $haystack[ $start + $k ] ) );
		}
		return self::similarity( implode( "\n", $window ), $search_chunk );
	}

	/**
	 * Схожесть двух строк 0..1. similar_text не имеет лимита длины (в отличие от levenshtein).
	 */
	private static function similarity( string $a, string $b ): float {
		if ( $a === $b ) {
			return 1.0;
		}
		$la = strlen( $a );
		$lb = strlen( $b );
		if ( 0 === $la || 0 === $lb ) {
			return 0.0;
		}
		$percent = 0.0;
		similar_text( $a, $b, $percent );
		return $percent / 100.0;
	}

	/* ---------- ОТСТУПЫ ---------- */

	/**
	 * Перенести отступы: берём фактический отступ совпавших строк оригинала и
	 * применяем относительную дельту из SEARCH к REPLACE (порт логики Roo).
	 */
	private static function reindent( array $matched_lines, array $search_lines, array $replace_lines ): array {
		if ( empty( $replace_lines ) ) {
			return [];
		}
		$matched_indent  = self::leading_ws( $matched_lines[0] ?? '' );
		$search_indent   = self::leading_ws( $search_lines[0] ?? '' );
		$search_base_len = strlen( $search_indent );

		$out = [];
		foreach ( $replace_lines as $line ) {
			if ( '' === trim( $line ) ) {
				$out[] = rtrim( $line );
				continue;
			}
			$current_indent = self::leading_ws( $line );
			$current_len    = strlen( $current_indent );
			$relative       = $current_len - $search_base_len;

			if ( $relative < 0 ) {
				$final_indent = substr( $matched_indent, 0, max( 0, strlen( $matched_indent ) + $relative ) );
			} else {
				$final_indent = $matched_indent . substr( $current_indent, $search_base_len );
			}
			$out[] = $final_indent . ltrim( $line );
		}
		return $out;
	}

	private static function leading_ws( string $line ): string {
		if ( preg_match( '/^[\t ]*/', $line, $m ) ) {
			return $m[0];
		}
		return '';
	}

	private static function rtrim_line( string $line ): string {
		return rtrim( $line );
	}

	/* ---------- ХЕЛПЕРЫ ---------- */

	private static function normalize_newlines( string $s ): string {
		return str_replace( [ "\r\n", "\r" ], "\n", $s );
	}

	private static function split_lines( string $s ): array {
		if ( '' === $s ) {
			return [];
		}
		return explode( "\n", $s );
	}
}
