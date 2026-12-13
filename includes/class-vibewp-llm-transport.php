<?php
/**
 * VibeWP_Llm_Transport — контракт транспорта «плагин ↔ модель» (Фаза 3, п.16).
 *
 * Плагин умеет говорить с моделью двумя способами, и оба сводятся к одному:
 * принять messages + tools, вернуть content + tool_calls. Всё остальное (где лежит
 * ключ, какой URL, кто выбирает fallback-модель) — детали транспорта.
 *
 *   direct — VibeWP_Llm (BYOK): прямой вызов OpenRouter, ключ в config.php или в
 *            настройках плагина. Текущая, проверенная реализация.
 *   proxy  — VibeWP_Llm_Proxy (ViaProxy): вызов на наш gateway (адрес —
 *            VibeWP_Config::proxy_url()), который держит ключ OpenRouter у себя (§9 README).
 *
 * Выбор — через VibeWP_Llm_TransportFactory::make(), он читает VibeWP_Config::transport().
 * Инструменты исполняются локально в любом случае: транспорт — только «мозг».
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface VibeWP_Llm_Transport {

	/** Имя транспорта: 'direct' | 'proxy'. */
	public function transport(): string;

	/** Достаточно ли настроек, чтобы вообще обращаться к модели. */
	public function is_configured(): bool;

	/** Активная модель (для отображения в UI и промпте). */
	public function model(): string;

	/** Резервная модель (пусто = не используется). */
	public function fallback_model(): string;

	/** Модель для классификатора/автозаголовка (пусто = не используется). */
	public function classifier_model(): string;

	/**
	 * Основной вызов агента: сообщения + инструменты → ответ модели.
	 *
	 * @param array  $messages       OpenAI-формат [{role,content,(tool_calls|tool_call_id)}, ...]
	 * @param array  $tools          [{type:'function',function:{...}}, ...] — нативные tools.
	 * @param string $override_model Если не пусто — использовать эту модель вместо основной.
	 * @param bool   $is_service_call п.73: служебный вызов (tool result, continue) — не считается в dailyRequests
	 * @return array|WP_Error  ['content'=>string, 'tool_calls'=>[{name,args,id}], 'raw'=>array]
	 */
	public function chat( array $messages, array $tools = [], string $override_model = '', bool $is_service_call = false );

	/**
	 * Обёртка над chat() с fallback-цепочкой: при 429/safety/parse-error — повтор
	 * на резервной модели. Возвращает тот же формат, что и chat().
	 *
	 * @param bool $is_service_call п.73: служебный выззов (tool result, continue) — не считается в dailyRequests
	 * @return array|WP_Error
	 */
	public function chat_with_fallback( array $messages, array $tools = [], bool $is_service_call = false );

	/**
	 * Компактный JSON-вызов (классификатор задач, автозаголовок чата, планировщик).
	 * Возвращает декодированный массив или null — ошибки здесь не показываются.
	 *
	 * $timeout_override > 0 — явный таймаут одной попытки (сек). Нужен планировщику:
	 * он отправляет большой структурный промпт и ждёт развёрнутый JSON — модели вроде
	 * qwen3.7-flash не укладываются в дефолтные 30 секунд классификатора и планировщик
	 * молча уходит в plan_failed (регресс чата №412). 0 = оставить дефолт транспорта.
	 */
	public function complete_json( string $system, string $user, ?string $model = null, int $timeout_override = 0 ): ?array;

	/**
	 * Дешёвая проверка доступности: ['ok'=>bool, 'message'=>string, ...] —
	 * используется экраном настроек («Проверить соединение»).
	 */
	public function test_connection(): array;

	/**
	 * Почему транспорта не хватает для работы — полное сообщение (для чата и экранов).
	 * У каждого транспорта своя причина: нет ключа / не настроен прокси.
	 */
	public function not_configured_message(): string;

	/** Краткая версия того же — для ошибки в ленте шага. */
	public function not_configured_short(): string;

	/**
	 * Установить run_id для текущего прогона (один UUID на пользовательский промпт).
	 * Все вызовы chat() в рамках этого прогона должны передавать run_id в gateway.
	 */
	public function set_run_id( string $run_id ): void;
}
