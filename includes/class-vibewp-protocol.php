<?php
/**
 * VibeWP Protocol — парсеры ответов LLM.
 *
 * 4-уровневый фоллбек:
 *   1) Markdown: [Tool call: name]\n{json_args}
 *   2) XML/LLaMA-style: tool_call-блоки name + JSON args
 *   3) JSON: {"content":"...", "tool_calls":[...]}
 *   4) Голый текст — финальный ответ без инструментов.
 *
 * Вынесен из VibeWP_Llm для тестируемости и разделения ответственности:
 * Llm = только транспорт (HTTP, retry, fallback-цепочка),
 * Protocol = только разбор текста ответа в структурированные tool_calls.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Protocol {

	/**
	 * Разобрать текстовый ответ агента в контент + tool_calls.
	 *
	 * Порядок фоллбека: markdown → XML → JSON → голый текст.
	 *
	 * @param string $text Сырой текст из choices[0].message.content.
	 * @return array{content:string, tool_calls:array}
	 */
	public static function parse( string $text ): array {
		$text = trim( $text );
		if ( $text === '' ) {
			return [ 'content' => '', 'tool_calls' => [] ];
		}

		// 1) Markdown-стиль: [Tool call: name]\n{json_args}
		//    (LLaMA его часто выдаёт вместо нативного XML, когда не задан tools API)
		$md_calls = self::parse_markdown_tool_calls( $text );
		if ( ! empty( $md_calls ) ) {
			$clean = preg_replace( '/^\s*\[\s*Tool\s*call\s*:\s*[A-Za-z_][A-Za-z0-9_]*\s*\]\s*\n?\s*\{.*?\}\s*$/sm', '', $text );
			$clean = trim( preg_replace( '/\n{2,}/', "\n", $clean ) );
			return [ 'content' => $clean, 'tool_calls' => $md_calls ];
		}

		// 2) LLaMA-style: tool_call-блоки с именем и JSON-аргументами.
		$xml_calls = self::parse_xml_tool_calls( $text );
		if ( ! empty( $xml_calls ) ) {
			$clean = preg_replace( '/<\s*tool_call\s*>.*?<\s*\/\s*tool_call\s*>/s', '', $text );
			$clean = trim( preg_replace( '/\n{2,}/', "\n", $clean ) );
			return [ 'content' => $clean, 'tool_calls' => $xml_calls ];
		}

		// 3) JSON-объект: { "content": "...", "tool_calls": [...] }
		$json = self::try_parse_json_protocol( $text );
		if ( $json !== null ) {
			return $json;
		}

		// 4) Голый текст — финальный ответ.
		return [ 'content' => $text, 'tool_calls' => [] ];
	}

	/**
	 * Парсер markdown-стиля: [Tool call: name] с последующей JSON-строкой args.
	 */
	public static function parse_markdown_tool_calls( string $text ): array {
		$calls = [];
		$pattern = '/\[\s*Tool\s*call\s*:\s*([A-Za-z_][A-Za-z0-9_]*)\s*\]\s*\n?\s*(\{.*?\})/si';
		if ( ! preg_match_all( $pattern, $text, $matches, PREG_SET_ORDER ) ) {
			return [];
		}
		foreach ( $matches as $m ) {
			$name = $m[1];
			$args = json_decode( $m[2], true );
			$calls[] = [ 'name' => $name, 'args' => is_array( $args ) ? $args : [] ];
		}
		return $calls;
	}

	/**
	 * Парсер LLaMA-style блоков: tool_call с именем и JSON-аргументами.
	 * Возвращает массив ['name'=>..., 'args'=>[...]].
	 */
	public static function parse_xml_tool_calls( string $text ): array {
		$calls = [];
		$pattern = '/<\s*tool_call\s*>\s*([A-Za-z_][A-Za-z0-9_]*)\s*\n?\s*(.*?)\s*<\s*\/\s*tool_call\s*>/s';
		if ( ! preg_match_all( $pattern, $text, $matches, PREG_SET_ORDER ) ) {
			return [];
		}
		foreach ( $matches as $m ) {
			$name = $m[1];
			$args_raw = trim( $m[2] );
			$args = [];
			if ( $args_raw !== '' ) {
				$decoded = json_decode( $args_raw, true );
				if ( is_array( $decoded ) ) {
					$args = $decoded;
				} else {
					// Возможно модель обернула в ```json```.
					if ( preg_match( '/\{.*\}/s', $args_raw, $jm ) ) {
						$decoded2 = json_decode( $jm[0], true );
						if ( is_array( $decoded2 ) ) $args = $decoded2;
					}
				}
			}
			$calls[] = [ 'name' => $name, 'args' => $args ];
		}
		return $calls;
	}

	/**
	 * Попытаться распарсить JSON-объект с полем content/tool_calls.
	 */
	public static function try_parse_json_protocol( string $text ): ?array {
		$candidates = [ $text ];
		if ( preg_match( '/```(?:json)?\s*(\{.*?\})\s*```/s', $text, $m ) ) {
			$candidates[] = $m[1];
		}
		$start = strpos( $text, '{' );
		$end   = strrpos( $text, '}' );
		if ( $start !== false && $end !== false && $end > $start ) {
			$candidates[] = substr( $text, $start, $end - $start + 1 );
		}
		foreach ( $candidates as $c ) {
			$data = json_decode( $c, true );
			if ( is_array( $data ) && ( isset( $data['content'] ) || isset( $data['tool_calls'] ) ) ) {
				$content = isset( $data['content'] ) ? (string) $data['content'] : '';
				$calls   = [];
				if ( ! empty( $data['tool_calls'] ) && is_array( $data['tool_calls'] ) ) {
					foreach ( $data['tool_calls'] as $call ) {
						if ( ! is_array( $call ) || empty( $call['name'] ) ) continue;
						$args = $call['args'] ?? [];
						if ( is_string( $args ) ) {
							$decoded = json_decode( $args, true );
							$args = is_array( $decoded ) ? $decoded : [];
						}
						$calls[] = [
							'name' => (string) $call['name'],
							'args' => is_array( $args ) ? $args : [],
						];
					}
				}
				return [ 'content' => $content, 'tool_calls' => $calls ];
			}
		}
		return null;
	}

	/**
	 * Вычистить из текста ответа служебную разметку tool-протокола, которая утекла
	 * сквозь транспорт в контент пузыря.
	 *
	 * Корень: шлюз разбирает нативные tool-call маркеры модели (DeepSeek DSML с
	 * полноширинной чертой U+FF5C, антропик-стиль) в structured tool_calls. Но если
	 * модель выдала их криво — лишний пробел (`</｜DSML｜ calls>`), незакрытый параметр,
	 * либо сама сочинила «ответ системы» (`<tool_result>{...}`) — парсер их не ловит,
	 * и сырой мусор доезжает до пользователя как текст ассистента (инцидент чата №1
	 * на clean-lite: пузырь с `</｜DSML｜ parameter>`). Чистим на стороне плагина, чтобы
	 * защита работала в обеих редакциях и при любом состоянии парсера шлюза.
	 */
	public static function strip_leaked_tool_markup( string $text ): string {
		if ( '' === $text ) {
			return $text;
		}
		// DSML-маркеры DeepSeek: `<｜DSML｜tool_calls>`, `</｜DSML｜ invoke>` и т.п.
		// Полноширинная черта U+FF5C в обычном тексте не встречается — резём смело.
		$text = preg_replace( '/<\/?\x{FF5C}\s*DSML\s*\x{FF5C}[^>]*>/u', '', $text );
		// Антропик-стиль tool-маркеры, если прошли сквозь транспорт сырыми.
		$text = preg_replace( '#</?\s*antml:[a-z_]+[^>]*>#i', '', $text );
		// Галлюцинированные обёртки результата инструмента, выданные как текст.
		$text = preg_replace( '#</?\s*(?:tool_result|tool_response|tool_calls|function_calls)\b[^>]*>#i', '', $text );
		// Одинокий JSON «результата инструмента», который модель сочинила сама
		// (ролевой ответ за систему). В пользовательском контенте такого не бывает.
		$text = preg_replace( '/\{[^{}]*"tool_name"[^{}]*\}/', '', $text );
		$text = preg_replace( '/\n{2,}/', "\n", $text );
		$text = trim( (string) $text );
		// Если после чистки остались только пунктуационные огрытки (одинокий backtick,
		// тире) — это не контент: возвращаем пустую строку, чтобы ход отработал как
		// «тихий финал» вместо пузыря с мусором.
		if ( '' !== $text && ! preg_match( '/[\p{L}\p{N}]{2,}/u', $text ) ) {
			return '';
		}
		return $text;
	}

	/**
	 * Убирает служебный «якорь хода» в начале ответа модели («small_anchor_1@@»,
	 * «@@» и т.п.). Это артефакт шаблона модели, а не содержимое для человека:
	 * в чате служебной разметки быть не должно (инцидент чата #1264 — ответ
	 * начинался с «small_anchor_1@@[State] …»).
	 *
	 * После «@@» требуется пробел или «[» — иначе пострадают обычные строки
	 * вида «user@@host», которые в тексте встречаются.
	 *
	 * Второй вид того же артефакта — огрызок JSON-строки перед первым тегом
	 * («="[State] …», «": [State] …», чат #1806): кавычки, «=» и «:» в начале
	 * ответа человеку не нужны. Режем только этот узкий набор символов и только
	 * когда сразу за ним идёт «[», чтобы не тронуть обычный текст в кавычках.
	 */
	public static function strip_leaked_anchor( string $text ): string {
		if ( '' === $text ) {
			return $text;
		}
		$text = self::strip_internal_echo( $text );
		if ( '' === $text ) {
			return '';
		}
		$text = preg_replace( '/^\s*[="\'`:]{1,4}\s*(?=\[)/u', '', $text );
		$text = preg_replace( '/^\s*(?:[A-Za-z][A-Za-z0-9_]*\d*)?@@(?=\s|\[)/u', '', $text );
		// Заголовок-решётка перед тегом контракта («# [State] …») — тот же огрызок
		// разметки: модель оборачивает первый тег в markdown-заголовок (кейс #02 Lite).
		$text = preg_replace( '/^\s*#{1,4}\s*(?=\[(?:State|Known|Goal|Next|Done)\])/u', '', $text );
		// Чужие каркасные теги с двоеточием в имени (ручной приём 8091: ответ начинался
		// со строки «<budget:token_budget>200000</budget:token_budget>»). Такого маркера
		// ни в плагине, ни в шлюзе нет — это модель скопировала стиль наших [State]/[Known]
		// меток и дописала собственный «бюджет»; строка осела в истории и транслировалась
		// в каждый следующий ход. В HTML имя тега с «:» не встречается, поэтому режем
		// только строку целиком из такой пары тегов: настоящий текст и разметка целы.
		$text = preg_replace( '/^\s*<[A-Za-z][A-Za-z0-9_.-]*:[A-Za-z][A-Za-z0-9_.-]*>[^<\n]*<\/[A-Za-z][A-Za-z0-9_.-]*:[A-Za-z][A-Za-z0-9_.-]*>\s*$/mu', '', (string) $text );
		$text = preg_replace( '/^\s*[="\'`:]{1,4}\s*(?=\[)/u', '', $text );
		// Двойной служебный флаг в тексте («@@COMPLETE@@», «@@TASK_DONE@@») — метка модели,
		// а не содержимое: выше вырезается только ведущий огрызок, а флаг доезжал до
		// пользователя в конце ответа (ручной приём 8095).
		$text = preg_replace( '/\s*@@[A-Z][A-Z0-9_]{2,}@@\s*/u', ' ', (string) $text );
		return ltrim( (string) $text );
	}

	/**
	 * Вырезает эхо внутренних блоков harness'а, которые модель иногда дословно
	 * повторяет в видимом ответе («# ACTIVE PLAN TASK…», «# ACTIVE THEME MAP {…}»,
	 * «# ACTIVE THEME DNA {…}» и их директивы). Это внутренние леса, не текст для
	 * человека (чат #12): построчно убираем, сохраняя любой настоящий текст/контракт.
	 */
	public static function strip_internal_echo( string $text ): string {
		if ( '' === $text ) {
			return $text;
		}
		// Модель дословно пересказала инструкцию reasoning-контракта (чат #16 Lite:
		// «[State], [Known], [Goal], [Next], [Done] … are MANDATORY…») — это описание
		// формата, а не ответ человека. Такое эхо убираем целиком.
		if ( self::is_contract_recital( $text ) ) {
			return '';
		}
		// Модель дословно повторяет внутренний блок промпта (чат #12): заголовки
		// `# ACTIVE PLAN TASK…`, `# ACTIVE THEME MAP…`, `# THEME DNA…`,
		// `# VISUAL CALIBRATION…`. Распознаются именно заголовки блоков: модель может
		// по-человечески упомянуть термин в середине фразы — вырезать такое нельзя,
		// иначе исчезнет настоящий ответ (регресс кейса #04 Pro).
		if ( ! preg_match( '/(?:^|\n)\s*#\s*(?:ACTIVE (?:PLAN TASK|THEME MAP)|THEME DNA|VISUAL CALIBRATION)\b/u', $text ) ) {
			return $text;
		}
		if ( preg_match( '/\[(?:State|Known|Goal|Next|Done)\]/u', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			return ltrim( substr( $text, $m[0][1] ) );
		}
		return '';
	}

	/**
	 * Пересказ модели служебной инструкции reasoning-контракта. Признаки берутся
	 * из букв текста промпта (формулировки обязательности, «теги остаются
	 * английскими», шаблонные описания тегов): совпадение двух и более —
	 * это эхо harness'а, а не содержательная реплика.
	 */
	public static function is_contract_recital( string $text ): bool {
		if ( '' === trim( $text ) ) {
			return false;
		}
		$marks = 0;
		foreach ( [
			'/are MANDATORY/i',
			'/tags themselves stay in English/i',
			'/ONE short line/i',
			'/(?:\[State\]\s*)where the task is now/i',
			'/(?:\[Known\]\s*)only the facts/i',
			'/(?:\[Done\]\s*)the concrete criterion/i',
			'/expected every turn but a turn without it/i',
		] as $re ) {
			if ( preg_match( $re, $text ) ) {
				$marks++;
			}
		}
		return $marks >= 2;
	}

	/* ---------- Reasoning-контракт (п.24) ---------- */

	/**
	 * Пять тегов структурированного размышления. Теги — структурные
	 * маркеры и всегда на английском (как имена инструментов); содержимое после них
	 * пишется на языке интерфейса. Порядок фиксирован.
	 */
	public const REASONING_TAGS = [ 'State', 'Known', 'Goal', 'Next', 'Done' ];

	/*
	 * Обязательное ядро контракта: четыре тега без которых размышление не имеет
	 * смысла (где мы, что знаем, чего добиваемся, что делаем).
	 *
	 * [Done] в ядро не входит не из мягкотелости: живой аудит 31 последнего шага
	 * (выборка id > 4000, 06.10.2026) дал 21 «нарушение контракта», и все 21 — это
	 * отсутствующий [Done] при полных четырёх остальных тегах. Модель держит
	 * State/Known/Goal/Next на flash-классе стабильно, а критерий завершённости
	 * шага опускает. Флаг «контракт нарушен», который всегда true, бесполезен как
	 * телеметрия и мешал бы любому решению, которое на него опирается.
	 *
	 * При этом [Done] остаётся в `missing` — отсутствие видно в meta шага
	 * (VibeWP_Meta::REASONING_MISSING), так что смягчение флага не прячет факт.
	 */
	public const REASONING_CORE = [ 'State', 'Known', 'Goal', 'Next' ];

	/**
	 * Разобрать структурированное размышление из текста ответа.
	 * Принимает теги вида `[State] ...` и, как запасной вариант, `State: ...`.
	 *
	 * @return array{ok:bool, fields:array<string,string>, missing:string[]}
	 */
	public static function parse_reasoning( string $text ): array {
		$fields  = [];
		$missing = [];
		foreach ( self::REASONING_TAGS as $tag ) {
			$value = self::reasoning_field( $text, $tag );
			if ( '' === $value ) {
				$missing[] = $tag;
			} else {
				$fields[ $tag ] = $value;
			}
		}
		// ok — по обязательному ядру; `missing` честно перечисляет и опциональный [Done].
		return [
			'ok'      => [] === array_intersect( self::REASONING_CORE, $missing ),
			'fields'  => $fields,
			'missing' => $missing,
		];
	}

	/** Краткая проверка: соблюдено ли обязательное ядро контракта (четыре тега). */
	public static function reasoning_contract_ok( string $text ): bool {
		return self::parse_reasoning( $text )['ok'];
	}

	/**
	 * Признаки сознательной остановки в ожидании решения пользователя. Ищем в полях
	 * [Next]/[Done] контракта размышления: тег — структурный маркер на английском, а
	 * значение модель пишет на языке интерфейса, поэтому список покрывает и English
	 * («final answer», «awaiting user choice»), и русский («финальный ответ»,
	 * «жду выбора», «уточнить у пользователя»). Фразы намеренно узкие: голой «?» в
	 * тексте недостаточно, иначе агент останавливался бы на каждом рассуждении.
	 */
	private const AWAITING_MARKERS = [
		'/(*UCP)\b(final\s*answer|awaiting\s*\w*|stop\s*and\s*(wait|ask)\w*)/iu',
		'/(*UCP)(финальн\w*\s+ответ|ожидан\w*|жд\w*\s+\w*(решени|выбор|ответ|подтвержд|уточнен)\w*|уточн(ю|уем|ить|ение|иваю)\w*|спреш\w*\s+пользователя|вопрос\s+пользовател)/iu',
	];

	/**
	 * Единый для всех поведенческих гейтов ответ на вопрос: «этот ход — осознанный
	 * финал с уточнением/вопросом пользователю или модель просто забыла вызвать
	 * инструмент?». Пинковать такой ход нельзя: это воля агента, а не сбой
	 * (инцидент чата №659 — gate_no_edit перебил корректное уточнение).
	 *
	 * Фикс 2026-10-07: awaiting только если НЕТ незавершённых этапов/инструментов
	 * в контексте. Если агент задал вопрос, но в плане есть незавершённые этапы,
	 * он должен продолжить работу, а не останавливаться (регресс тестов #9, #10).
	 *
	 * @param string $text Текст ответа агента.
	 * @param array|null $plan Текущий план (если есть) для проверки outstanding tasks.
	 */
	public static function requires_clarification( string $text ): bool {
		return (bool) preg_match( '/^\h*\[Clarification required\]\h*$/mi', self::edition_prose( $text ) );
	}

	public static function awaiting_user( string $text, ?array $plan = null ): bool {
		if ( self::requires_clarification( $text ) ) return true;
		if ( '' === trim( $text ) ) {
			return false;
		}
		// Если есть план с незавершёнными этапами — это не финальное ожидание,
		// а промежуточное уточнение. Агент должен продолжить работу.
		if ( null !== $plan && ! empty( $plan['tasks'] ) ) {
			$has_outstanding = false;
			foreach ( (array) $plan['tasks'] as $task ) {
				if ( is_array( $task ) && 'done' !== (string) ( $task['status'] ?? '' ) ) {
					$has_outstanding = true;
					break;
				}
			}
			if ( $has_outstanding ) {
				return false;
			}
		}
		$contract = '';
		foreach ( [ 'Next', 'Done' ] as $tag ) {
			$contract .= ' ' . self::reasoning_field( $text, $tag );
		}
		if ( '' === trim( $contract ) ) {
			return false;
		}
		foreach ( self::AWAITING_MARKERS as $pattern ) {
			if ( preg_match( $pattern, $contract ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Признак жёсткого блокера редакции в финальном ответе: агент прямо говорит, что
	 * оставшаяся работа требует возможностей, которых в текущей редакции НЕТ (запись
	 * файлов, исполнение кода), и потому предлагает варианты/рекомендует Pro.
	 *
	 * Используется только в Lite (см. вызов в VibeWP_Agent): такой ход — терминальная
	 * точка даже в авто-режиме. Переходить к заведомо невыполнимому этапу и выбивать
	 * из модели галлюцинации (вызовы несуществующих fs_patch/wp_exec) нельзя — нужно
	 * остановиться и оставить варианты финалом.
	 *
	 * Детектор намеренно требует СОЧЕТАНИЯ трёх сигналов: упоминание редакции/Pro,
	 * явная неспособность выполнить И передача выбора пользователю (варианты/альтернативы).
	 * По отдельности каждая из фраз встречается и в обычных ответах — например, приветствие
	 * «я в Lite, не могу править файлы темы» без предлагаемых вариантов блокером не является.
	 */
	public static function declares_edition_blocker( string $text ): bool {
		if ( '' === trim( $text ) ) {
			return false;
		}
		$text = self::edition_prose( $text );
		if ( preg_match( '/^\s*\[Edition blocked\]\s*$/mi', $text ) ) return true;
		$has_edition = (bool) preg_match( '/VibeCodeWP\s*(?:Lite|Pro)|\bLite\b|\bPro\b|Pro-верс|Lite-редак|Lite-верс|edition/iu', $text );
		if ( ! $has_edition ) {
			return false;
		}
		$incapable = (bool) preg_match( '/не\s*доступ|недоступ|требуется|нужна|нужен|физически\s+нет|не\s+могу|не\s+смогу|не\s+уме|нет\s+инструмент|отсутств|выходит\s+за\s+границ|отклон|not\s+available|requires|cannot|can\'?t|upgrade/iu', $text );
		if ( ! $incapable ) {
			return false;
		}
		// Третий сигнал: агент реально передаёт выбор пользователю (варианты/альтернативы),
		// а не просто обронил оговорку про ограничения Lite.
		return (bool) preg_match( '/вариант|альтернатив|какой\s+(?:путь|вариант)|выбер|скажи,?\s+какой|любы\w*\s+из|как\s+(?:закрыть|решить)|предлага|рекоменд|порекоменд|option|alternativ|choose|recommend/iu', $text );
	}

	/** Fixed alternatives are presentation, never a new plan-blocking signal. */
	private static function alternatives_block(): string {
		return VibeWP_I18n::t( 'svc.editionAlternatives' ) . "\n"
			. '1. ' . VibeWP_I18n::t( 'svc.editionPro' ) . "\n"
			. '2. ' . VibeWP_I18n::t( 'svc.editionNative' ) . "\n"
			. '3. ' . VibeWP_I18n::t( 'svc.editionManual' );
	}

	private static function edition_prose( string $text ): string {
		$block = self::alternatives_block();
		if ( str_starts_with( $text, $block ) ) $text = substr( $text, strlen( $block ) );
		return (string) preg_replace( '/^\h*(`{3,}|~{3,})[^\n]*\n.*?^\h*\1\h*$/ms', '', $text );
	}

	/** Prepend localized choices without reordering prose or touching code. */
	public static function edition_alternatives( string $text ): string {
		$block = self::alternatives_block();
		if ( str_starts_with( $text, $block ) ) $text = substr( $text, strlen( $block ) );
		$fence = '';
		$lines = explode( "\n", $text );
		foreach ( $lines as $i => $line ) {
			if ( preg_match( '/^\h*(`{3,}|~{3,})/', $line, $m ) ) {
				if ( '' === $fence ) $fence = $m[1];
				elseif ( str_starts_with( $m[1], $fence ) ) $fence = '';
				continue;
			}
			if ( '' === $fence && '[edition blocked]' === strtolower( trim( $line ) ) ) unset( $lines[ $i ] );
		}
		$text = trim( implode( "\n", $lines ) );
		$pro_relevant = (bool) preg_match( '/fs_(?:write|patch|delete)|wp_exec|functions\.php|(?:theme|PHP).{0,30}(?:file|code)|(?:file|code).{0,30}(?:theme|PHP)|file editing|файл.{0,30}тем/iu', self::edition_prose( $text ) );
		if ( $pro_relevant && ! str_contains( $text, 'https://vibecodewp.pro' ) ) {
			$text .= "\n\n" . VibeWP_I18n::t( 'svc.editionProLink' );
		}
		return $text;
	}

	/**
	 * Значение одного тега: текст после `[Tag]` или `Tag:` до следующего тега либо
	 * конца текста. Теги принимаются и выстроенные в одну строку (слабые модели, напр.
	 * glm-5.3-flash, пишут именно так) — границей значения служит следующий тег, а не
	 * перевод строки; прежний якорь «тег в начале строки» давал ложный reasoning:false.
	 */
	private static function reasoning_field( string $text, string $tag ): string {
		$q   = preg_quote( $tag, '/' );
		$all = implode( '|', array_map( static fn( $t ) => preg_quote( $t, '/' ), self::REASONING_TAGS ) );
		// Значение тега длится до следующего тега (в скобках или с двоеточием) либо до конца текста.
		$next    = '(?=\s*\[\s*(?:' . $all . ')\s*\]|\s*\b(?:' . $all . ')\s*:|$)';
		$pattern = '/(?:\[\s*' . $q . '\s*\]|' . $q . '\s*:)\s*(.+?)' . $next . '/si';
		if ( preg_match( $pattern, $text, $m ) ) {
			return trim( $m[1] );
		}
		return '';
	}

	/**
	 * Блок системного промпта с описанием контракта. Теги не переводятся,
	 * содержимое — на языке $ui_lang.
	 */
	public static function reasoning_prompt_block( string $ui_lang ): string {
		$labels = [];
		foreach ( self::REASONING_TAGS as $tag ) {
			$labels[] = '[' . $tag . ']';
		}
		$tags = implode( ', ', $labels );
		return "# REASONING CONTRACT (mandatory, every turn)\n"
			. "Before you act, start the message content with a compact reasoning block — these tags, each on its own line, in this order: {$tags}. "
			. "[State], [Known], [Goal] and [Next] are MANDATORY; [Done] is expected every turn but a turn without it is still a valid turn. "
			. "Write each value as ONE short line in {$ui_lang}; the tags themselves stay in English (they are structural markers, like tool names).\n"
			. "[State] where the task is now (what already happened this run). [Known] only the facts you have actually confirmed with tools — no guesses. "
			. "[Goal] the single next thing this turn must achieve. [Next] the exact tool call (or final answer) you are about to make. "
			. "[Done] the concrete criterion that proves this step is complete — write it whenever you know it.\n"
			. "Keep it terse — no padding, no retelling the whole history. If a [Known] value would be a guess, say so and verify it instead of acting on it. "
			. "Then make the tool call (or give the final answer). The same block precedes the final answer too. "
			. "CRITICAL: If your turn presents options, recommendations, or asks the user to choose — that IS the final answer. "
			. "Mark [Next] with 'final answer — awaiting user choice' (or the same phrase in {$ui_lang}) and do NOT make any tool call in the same turn. "
			. "A turn must not both offer choices AND execute tools — pick one. "
			. "If execution genuinely needs missing user input or authorization, put [Clarification required] on its own line and ask the specific question. "
			. "This pauses the current task without failing it. Never use that marker for a routine final answer, an edition limitation, or asking to continue an automatic plan.";
	}
}
