<?php
/**
 * VibeWP_Credits — перевод метрики шага (`meta.usage`, п.25d) в кредиты (п.71).
 *
 * Класс сознательно не хранит баланс. Монетизационный план (server-APIkey plan.md,
 * финальный абзац) требует, чтобы авторитетом по остатку был gateway: пропатченный
 * PHP-плагин на сайте клиента всегда сможет дорисовать себе `999999 credits`. Здесь
 * живёт только чистое преобразование «доллары → кредиты» и агрегация по чату — то, что
 * можно вычислить по уже сохранённым метрикам и что не является учётом.
 *
 * Формула (monetisation plan.md, «Более безопасная внутренняя формула»):
 *
 *     credits = ceil( effective_cost / 0.008 )
 *
 * Курс $0.008 — внутренний safe COGS, пользователю НЕ показывается (для клиента кредит
 * стоит ~$0.01, и именно эта разница — ~20 % резерв, а не множитель к задаче: 500
 * кредитов Standard'а = $4 планового liability при $5 AI-бюджете тарифа). Поэтому
 * пересчёт здесь строгий и без запасного коэффициента, иначе резерв был бы учтён
 * дважды.
 *
 * Замеры батареи v0.10.3 воспроизводятся формулой точно:
 *   R-005 read $0.005834 → 1, R-006 UI $0.021281 → 3, R-007 modal $0.135451 → 17.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Credits {

	/** Внутренний курс: долларов безопасного COGS на один кредит. */
	const DEFAULT_COURSE = 0.008;

	/*
	 * Цены листинга для оценки, когда провайдер не отдал `usage.cost`. Это ОБЩИЙ
	 * прайс (фоллбек): для конкретной модели берёт строка из Config::model_price(),
	 * а сюда попадают только модели, отсутствующие в таблице.
	 *
	 * Проверены живыми замерами, а не взяты из прайс-листа на слух: R-005
	 * (16 359 in / 772 out / 0 cached) и R-006 (195 475 in / 155 008 cached / 6 842 out)
	 * с точностью до $0.000001 воспроизводятся именно этой тройкой цен.
	 *
	 * reasoning-токены в отдельную строку не вынесены: OpenRouter считает completion
	 * вместе с ними (test token/README.md, §1), поэтому `reason` внутри `out`.
	 */

	/** Токены промпта, не попавшие в prompt cache. */
	const DEFAULT_PRICE_INPUT = 0.3;

	/** Токены промпта, зачитанные из кэша (~в 50 раз дешевле свежих). */
	const DEFAULT_PRICE_CACHED = 0.006;

	/** Completion-токены (включая reasoning). */
	const DEFAULT_PRICE_OUTPUT = 1.2;

	/** Курс кредита в долларах COGS. Границы держит Config::float: 0 < x ≤ 1. */
	public static function course(): float {
		return VibeWP_Config::float( 'credits_course', 0.0, 1.0 );
	}

	/**
	 * Сколько кредитов стоит стоимость в долларах.
	 *
	 * Null, отрицательная или нулевая стоимость — 0 кредитов: задача без метрики не
	 * должна превращаться в «1 кредит» ради красоты отчёта. Дробная часть всегда
	 * округляется вверх (ceil), то есть частичный кредит клиенту не начисляется.
	 */
	public static function credits_for_cost( ?float $cost ): int {
		if ( null === $cost || $cost <= 0.0 ) {
			return 0;
		}
		$course = self::course();
		if ( $course <= 0.0 ) {
			return 0;
		}
		return (int) ceil( $cost / $course );
	}

	/**
	 * Оценка стоимости по токенным полям метрики — фоллбек, когда `cost` нет.
	 *
	 * Поля соответствуют `VibeWP_Llm::normalize_usage()`: in / out / cached. Отсутствие
	 * поля читается как ноль, а не как ошибка: метрика могла прийти из провайдера,
	 * который не отдаёт `prompt_tokens_details`.
	 *
	 * Прайс берётся по имени модели из метрики (`model`): DeepInfra не отдаёт
	 * `usage.cost` вовсе, а его листинг отличается от общего прайса в разы —
	 * одна цифра на все модели давала бы систематическую ошибку в обе стороны.
	 * Модели без строки в таблице считают по общему прайсу.
	 */
	public static function estimate_cost( array $usage ): float {
		$in     = max( 0, (int) ( $usage['in'] ?? 0 ) );
		$cached = min( $in, max( 0, (int) ( $usage['cached'] ?? 0 ) ) );
		$out    = max( 0, (int) ( $usage['out'] ?? 0 ) );

		$by_model = self::model_price( $usage );
		$price_in     = null !== $by_model ? $by_model['in'] : VibeWP_Config::float( 'credits_price_input', 0.0, 1000.0 );
		$price_cached = null !== $by_model ? $by_model['cached'] : VibeWP_Config::float( 'credits_price_cached', 0.0, 1000.0 );
		$price_out    = null !== $by_model ? $by_model['out'] : VibeWP_Config::float( 'credits_price_output', 0.0, 1000.0 );

		// `cached` — часть `in`, поэтому свежие токены считаем без кэшированной доли.
		return ( $in - $cached ) * $price_in / 1000000.0
			+ $cached * $price_cached / 1000000.0
			+ $out * $price_out / 1000000.0;
	}

	/**
	 * Строка прайса для модели из метрики шага или null, если считать по общему прайсу.
	 *
	 * @return array{in:float,cached:float,out:float}|null
	 */
	public static function model_price( array $usage ): ?array {
		$model = trim( (string) ( $usage['model'] ?? '' ) );
		if ( '' === $model ) {
			return null;
		}
		return VibeWP_Config::model_price( $model );
	}

	/**
	 * Метрика шага или суммы метрик задачи → стоимость и цена в кредитах.
	 *
	 * Фактическая `cost` от провайдера приоритетнее оценки: прайс зависит от провайдера,
	 * на которого зарутил запрос, и листинг его не воспроизводит (test token/README.md).
	 *
	 * @return array{cost:float,credits:int,estimated:bool}
	 */
	public static function price_usage( array $usage ): array {
		$cost = $usage['cost'] ?? null;
		if ( is_numeric( $cost ) && null !== $cost ) {
			return [
				'cost'      => (float) $cost,
				'credits'   => self::credits_for_cost( (float) $cost ),
				'estimated' => false,
			];
		}
		$cost = self::estimate_cost( $usage );
		return [
			'cost'      => $cost,
			'credits'   => self::credits_for_cost( $cost ),
			'estimated' => true,
		];
	}

	/**
	 * Итог по всем assistant-шагам чата (п.72: правая панель — «всего в этом чате»).
	 */
	public static function chat_cost( int $chat_id ): array {
		return self::messages_cost( VibeWP_Store::instance()->get_messages( $chat_id ) );
	}

	/**
	 * Итог по списку сообщений (п.72: «Использовано N кредитов» — и по задаче, и по чату).
	 *
	 * Считаются только сообщения с ключом `usage`: чаты до v0.10.3 метрики не имеют,
	 * и для них `measurable` остаётся false — UI обязан показать «стоимость недоступна»,
	 * а не ноль (ноль выглядел бы как «задача бесплатна»).
	 *
	 * Стоимость собирается ПО ШАГАМ, а не из `sum_usage()`: тот складывает только
	 * известные `cost` и молча теряет шаг, где провайдер цену не отдал. Для метрики
	 * прогонов это приемлемо, для биллинга — нет: потерянный шаг превратился бы в
	 * задачу нулевой стоимости.
	 *
	 * Применяется и ко всему чату (через chat_cost), и к срезу одного запуска — там
	 * $rows это сообщения от границы последнего user-этапа (VibeWP_Agent::run_cost()).
	 *
	 * @param array[] $rows строки в том виде, как их отдаёт VibeWP_Store::get_messages().
	 * @return array{measurable:bool,steps:int,calls:int,in:int,out:int,cached:int,
	 *               reason:int,cost:?float,credits:int,estimated:bool,models:string[],
	 *               substituted:?array{asked:string,got:string}}
	 */
	public static function messages_cost( array $rows ): array {
		$result = [
			'measurable'  => false,
			'steps'       => 0,
			'calls'       => 0,
			'in'          => 0,
			'out'         => 0,
			'cached'      => 0,
			'reason'      => 0,
			'cost'        => null,
			'credits'     => 0,
			'estimated'   => false,
			'models'      => [],
			'substituted' => null,
		];

		// Один assistant-шаг может содержать несколько обращений к модели (докрутки,
		// пинок намерения, fallback) — sum_usage() это учитывает полем `calls`.
		$usages = [];
		foreach ( $rows as $row ) {
			if ( 'assistant' !== ( $row['role'] ?? '' ) ) {
				continue;
			}
			$meta = $row['meta'] ?? null;
			if ( ! is_array( $meta ) ) {
				continue;
			}
			$usage = $meta[ VibeWP_Meta::USAGE ] ?? null;
			if ( ! is_array( $usage ) || [] === $usage ) {
				continue;
			}
			$usages[] = $usage;
		}

		if ( [] === $usages ) {
			return $result;
		}

		$sum = VibeWP_Llm::sum_usage( $usages );

		$total   = 0.0;
		$partial = false;
		foreach ( $usages as $u ) {
			$price = self::price_usage( $u );
			$total += $price['cost'];
			if ( $price['estimated'] ) {
				$partial = true;
			}
		}

		$result['measurable'] = true;
		$result['steps']      = count( $usages );
		$result['calls']      = (int) ( $sum['calls'] ?? count( $usages ) );
		$result['in']         = (int) ( $sum['in'] ?? 0 );
		$result['out']        = (int) ( $sum['out'] ?? 0 );
		$result['cached']     = (int) ( $sum['cached'] ?? 0 );
		$result['reason']     = (int) ( $sum['reason'] ?? 0 );
		$result['cost']       = $total;
		$result['credits']    = self::credits_for_cost( $total );
		// true, если хоть один шаг пришёл без фактической цены: отчёт честно помечается
		// оценочным, а не «точным».
		$result['estimated']  = $partial;
		$model                = (string) ( $sum['model'] ?? '' );
		$result['models']     = '' !== $model ? [ $model ] : [];
		// Сервер ответил не той моделью, что просили (подмена гейтвея либо сработавший
		// резерв). Оставлять это только в метрике нельзя: пользователь выбрал одну модель,
		// а отвечала другая — расхождение показываем в сводке запуска.
		// Исключение: proxy-транспорт пишет в asked РЕЖИМ (fast/auto/deep), а не модель
		// (так его читает vibewp_chat_models) — это не подмена, а контракт режим-эры.
		$asked = (string) ( $sum['asked'] ?? '' );
		if ( '' !== $asked && '' !== $model && $asked !== $model
			&& ! in_array( $asked, VibeWP_Config::MODES, true ) ) {
			$result['substituted'] = [ 'asked' => $asked, 'got' => $model ];
		}

		return $result;
	}

	/**
	 * Плановое COGS по кредитам — для внутренней оценки маржи, не для списания.
	 *
	 * Обратная сторона `credits_for_cost()`: N кредитов это какое количество долларов
	 * нашего COGS. Разница с ценой тарифа (кредит ~$0.01 для клиента) и есть резерв.
	 */
	public static function liability( int $credits ): float {
		return $credits * self::course();
	}
}
