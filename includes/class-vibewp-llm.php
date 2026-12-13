<?php
/**
 * VibeWP_Llm — Lite-заглушка (WordPress.org сборка).
 *
 * Подменяется build.sh поверх Pro-версии. В Lite BYOK (прямой транспорт к
 * OpenRouter/DeepInfra/Anthropic/OpenAI своим ключом) отсутствует вовсе: все
 * запросы идут только через сервер VibeCodeWP (VibeWP_Llm_Proxy). Поэтому здесь
 * нет ни эндпоинтов провайдеров, ни заголовков с ключом, ни реализации chat().
 *
 * Класс сохраняет ОБЩИЕ статические счётчики метрик, которые использует
 * прокси-транспорт, агент и блок кредитов (record/take_service_usages,
 * normalize_usage, sum_usage, mark_asked_model, request_kb) — они не относятся к
 * BYOK и нужны Lite. Интерфейсные методы экземпляра деградированы до
 * «не настроено»: фабрика транспорта в Lite всегда возвращает прокси, поэтому
 * этот класс в продуктовом пути не создаётся.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Llm implements VibeWP_Llm_Transport {

	/* ---------- ИНЕРТНЫЙ ЭКЗЕМПЛЯР (BYOK в Lite недоступен) ---------- */

	public function set_run_id( string $run_id ): void {
		// Прямой транспорт в Lite не используется.
	}

	public function is_configured(): bool {
		return false;
	}

	public function transport(): string {
		return VibeWP_Config::TRANSPORT_DIRECT;
	}

	public function not_configured_message(): string {
		return VibeWP_I18n::t( 'svc.noKey' );
	}

	public function not_configured_short(): string {
		return VibeWP_I18n::t( 'svc.noKeyTick' );
	}

	public function model(): string {
		return '';
	}

	public function fallback_model(): string {
		return '';
	}

	public function classifier_model(): string {
		return '';
	}

	/**
	 * @return array|WP_Error
	 */
	public function chat( array $messages, array $tools = [], string $override_model = '', bool $is_service_call = false ) {
		return new WP_Error( 'byok_unavailable', $this->not_configured_message() );
	}

	/**
	 * @return array|WP_Error
	 */
	public function chat_with_fallback( array $messages, array $tools = [], bool $is_service_call = false ) {
		return $this->chat( $messages, $tools, '', $is_service_call );
	}

	public function complete_json( string $system, string $user, ?string $model = null, int $timeout_override = 0 ): ?array {
		return null;
	}

	public function test_connection(): array {
		return [ 'ok' => false, 'message' => $this->not_configured_message() ];
	}

	/* ---------- ОБЩИЕ СТАТИКИ МЕТРИК (использует прокси-транспорт/агент/кредиты) ---------- */

	/**
	 * Запрошенная модель как отдельный факт метрики шага.
	 *
	 * Провайдер или гейтвей вправе вернуть в `model` другое имя; тогда в метрику
	 * кладём `asked` — запрошенное имя, и дальше по чату показывается явное
	 * предупреждение, а не тихая замена.
	 *
	 * @param array  $usage метрика шага из normalize_usage().
	 * @param string $asked какую модель мы реально просили.
	 * @return array
	 */
	public static function mark_asked_model( array $usage, string $asked ): array {
		if ( [] === $usage || '' === trim( $asked ) ) {
			return $usage;
		}
		$got = (string) ( $usage['model'] ?? '' );
		if ( '' !== $got && $got !== trim( $asked ) ) {
			$usage['asked'] = trim( $asked );
		}
		return $usage;
	}

	/** Объём отправленного тела в КБ — для текста ошибки обрыва. */
	public static function request_kb( array $res ): int {
		return (int) max( 1, round( (int) ( $res['body_bytes'] ?? 0 ) / 1024 ) );
	}

	/**
	 * Метрики служебных complete_json-вызовов, ещё не приписанные ни одному шагу.
	 *
	 * Счётчик статический и общий для обоих транспортов: и VibeWP_Llm (direct), и
	 * VibeWP_Llm_Proxy пишут через self::, поэтому агент забирает накопленное одним
	 * вызовом независимо от выбранного транспорта.
	 */
	private static array $service_usages = [];

	/**
	 * Запомнить метрику служебного JSON-вызова (планировщик, заголовок, классификатор).
	 * Пустая метрика (провайдер не отдал usage) не пишется — не захламлять счётчик.
	 */
	public static function record_service_usage( array $usage ): void {
		if ( [] !== $usage ) {
			self::$service_usages[] = $usage;
		}
	}

	/**
	 * Забрать и обнулить накопленные служебные метрики.
	 *
	 * @return array[] список метрик в формате normalize_usage().
	 */
	public static function take_service_usages(): array {
		$usages           = self::$service_usages;
		self::$service_usages = [];
		return $usages;
	}

	/**
	 * usage ответа провайдера → компактная метрика шага для meta сообщения.
	 *
	 * @return array пустой массив, если метрики в ответе нет (провайдер не отдал usage).
	 */
	public static function normalize_usage( array $json, string $model = '' ): array {
		$u = $json['usage'] ?? null;
		if ( ! is_array( $u ) || $u === [] ) {
			return [];
		}
		$pd = $u['prompt_tokens_details'] ?? null;
		$cd = $u['completion_tokens_details'] ?? $u['completion_details'] ?? null;
		return [
			'in'     => (int) ( $u['prompt_tokens'] ?? 0 ),
			'out'    => (int) ( $u['completion_tokens'] ?? 0 ),
			'total'  => (int) ( $u['total_tokens'] ?? 0 ),
			'cached' => is_array( $pd ) ? (int) ( $pd['cached_tokens'] ?? 0 ) : 0,
			'reason' => is_array( $cd ) ? (int) ( $cd['reasoning_tokens'] ?? 0 ) : 0,
			'cost'   => is_numeric( $u['cost'] ?? null ) ? (float) $u['cost'] : null,
			'model'  => (string) ( $json['model'] ?? $model ),
		];
	}

	/**
	 * Сумма метрик нескольких обращений в один шаг.
	 *
	 * @param array[] $usages список метрик от normalize_usage().
	 * @return array пустой массив, если метрик нет.
	 */
	public static function sum_usage( array $usages ): array {
		$sum   = [ 'in' => 0, 'out' => 0, 'total' => 0, 'cached' => 0, 'reason' => 0, 'cost' => 0.0, 'model' => '', 'asked' => '' ];
		$calls = 0;
		$costs = false;
		foreach ( $usages as $u ) {
			if ( ! is_array( $u ) || $u === [] ) {
				continue;
			}
			$calls++;
			foreach ( [ 'in', 'out', 'total', 'cached', 'reason' ] as $k ) {
				$sum[ $k ] += (int) ( $u[ $k ] ?? 0 );
			}
			if ( isset( $u['cost'] ) && null !== $u['cost'] ) {
				$sum['cost'] += (float) $u['cost'];
				$costs        = true;
			}
			if ( '' !== (string) ( $u['model'] ?? '' ) ) {
				$sum['model'] = (string) $u['model'];
			}
			if ( '' !== (string) ( $u['asked'] ?? '' ) ) {
				$sum['asked'] = (string) $u['asked'];
			}
		}
		if ( 0 === $calls ) {
			return [];
		}
		$sum['calls'] = $calls;
		if ( ! $costs ) {
			$sum['cost'] = null;
		}
		return $sum;
	}
}
