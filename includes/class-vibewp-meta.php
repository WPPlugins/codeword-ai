<?php
/**
 * VibeWP Meta — типизированные константы ключей meta-массива сообщений.
 *
 * Все ключи, под которыми хранятся данные в колонке meta таблицы vibewp_messages,
 * собраны здесь как строковые константы. Исключает опечатки в строковых литералах
 * и упрощает grep по кодовой базе.
 *
 * Группы:
 *   - Классификация:  ZONE, RISK_NOTE, CATEGORIES
 *   - Подтверждение:  NEEDS_CONFIRM, GRAY_CONFIRMED
 *   - Инструменты:    TOOL_CALLS, TOOL_CALL_ID, TOOL
 *   - Статусы:        LIMIT, ERROR, FATAL, STOPPED
 *   - Антицикл/гейт:  LOOP_GUARD, LOOP_NUDGE, EXPLORE_NUDGE, DRIFT_NUDGE, ACTION_NUDGE, GATE_NUDGE, STAGE_NUDGE, REASONING_NUDGE
 *   - Reasoning:      REASONING, REASONING_MISSING
 *   - Наблюдение:     USAGE
 *   - Plan/Act:       PLAN, PLAN_CONTINUE, AWAITING_PLAN_APPROVAL, PLAN_FAILED
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Meta {

	// ── Классификация задачи ──────────────────────────────────────────────

	/** Зона задачи: 'black' | 'gray' | 'white' | 'gray_declined'. */
	public const ZONE = 'zone';

	/** Примечание о риске (серая зона), string. */
	public const RISK_NOTE = 'risk_note';

	/** Массив категорий классификации, string[]. */
	public const CATEGORIES = 'categories';

	// ── Подтверждение серой зоны ──────────────────────────────────────────

	/** Флаг: задача ждёт подтверждения пользователя, bool. */
	public const NEEDS_CONFIRM = 'needs_confirmation';

	/** Флаг: пользователь подтвердил серую зону, bool. */
	public const GRAY_CONFIRMED = 'gray_confirmed';

	// ── Инструменты (tool_calls / tool) ───────────────────────────────────

	/** Массив вызовов инструментов в assistant-сообщении, array<{name,args,id}>. */
	public const TOOL_CALLS = 'tool_calls';

	/** Идентификатор вызова инструмента в tool-сообщении, string. */
	public const TOOL_CALL_ID = 'tool_call_id';

	/** Имя исполненного инструмента в tool-сообщении, string. */
	public const TOOL = 'tool';

	// ── Визуальный цикл «look» (захват скриншота браузером) ───────────────

	/** Tool-сообщение ждёт скриншот от браузера пользователя, bool. */
	public const AWAITING_CAPTURE = 'awaiting_capture';

	/** Параметры ожидаемого захвата в meta tool-сообщения, array{url,width}. */
	public const CAPTURE = 'capture';

	// ── Статусы завершения ────────────────────────────────────────────────

	/** Достигнут лимит шагов агента, bool. */
	public const LIMIT = 'limit';

	/** Шаг завершился ошибкой (не фатал), bool. */
	public const ERROR = 'error';

	/** Фатальная ошибка (shutdown handler), bool. */
	public const FATAL = 'fatal';

	/** Агент остановлен пользователем, bool. */
	public const STOPPED = 'stopped';

	// ── Антицикл и гейты ──────────────────────────────────────────────────

	/** Зацикливание обнаружено 2+ раз — агент остановлен, bool. */
	public const LOOP_GUARD = 'loop_guard';

	/** Пинок при обнаружении цикла (первый раз), bool. */
	public const LOOP_NUDGE = 'loop_nudge';

	/** Пинок при избыточном исследовании файлов (4+ fs_list/fs_grep подряд), bool. */
	public const EXPLORE_NUDGE = 'explore_nudge';

	/** Пинок при дрейфе (6+ read-only шагов без записи), bool. */
	public const DRIFT_NUDGE = 'drift_nudge';

	/** Раннее требование действия для прямой задачи после минимального исследования, bool. */
	public const ACTION_NUDGE = 'action_nudge';

	/** Пинок finish-gate (правка без верификации), bool. */
	public const GATE_NUDGE = 'gate_nudge';

	/**
	 * Пинок этапа плана: модель пытается закрыть этап без доказательства
	 * (нет реальных действий / нет правки / правка не проверена), bool.
	 */
	public const STAGE_NUDGE = 'stage_nudge';

	/** Пинок при нарушении reasoning-контракта (жёсткий режим, п.24), bool. */
	public const REASONING_NUDGE = 'reasoning_nudge';

	/** Пинок намерения: модель описала следующее действие, но не вызвала инструмент (ревизия #334), bool. */
	public const INTENT_NUDGE = 'intent_nudge';

	/** Флаг на assistant-сообщении: обязательное ядро reasoning-контракта соблюдено (п.24), bool. */
	public const REASONING = 'reasoning';

	/**
	 * Теги reasoning-контракта, которые модель опустила, string[].
	 *
	 * Пишется только при непустом списке: `[Done]` отсутствует систематически, и
	 * без отдельного поля шага с полным ядром выглядели бы как «контракт нарушен».
	 */
	public const REASONING_MISSING = 'reasoning_missing';

	// ── Наблюдение (инфраструктура «test token») ──────────────────────────

	/**
	 * Метрика одного обращения к модели: in/out/total/cached/reason/cost/model.
	 * Пишется в meta assistant-сообщения, чтобы прогоны сравнивались по данным
	 * стенда, а не по ручным выпискам из панели OpenRouter.
	 */
	public const USAGE = 'usage';

	/** Служебное сообщение с созданным или обновлённым Plan/Act-планом. */
	public const PLAN = 'plan';

	/** Пользователь подтвердил переход к следующей подзадаче плана. */
	public const PLAN_CONTINUE = 'plan_continue';

	/** План составлен и ждёт утверждения пользователем, bool (п.23). */
	public const AWAITING_PLAN_APPROVAL = 'awaiting_plan_approval';

	/** Модель не смогла составить план, bool (п.23). */
	public const PLAN_FAILED = 'plan_failed';

	/**
	 * Служебная заметка «план собрать не удалось — выполняю задачу одним потоком».
	 * В отличие от PLAN_FAILED, это НЕ финал: за заметкой обязан стартовать прямой
	 * Act-поток. Флаг нужен, чтобы tick() не принял реплику без tool_calls за
	 * завершение задачи (регресс чата №175).
	 */
	public const PLAN_FALLBACK = 'plan_fallback';

	/** Server-owned provenance for the active user brief. */
	public const REQUEST_ROOT_ID = 'request_root_id';
	public const REQUEST_KIND = 'request_kind';
}
