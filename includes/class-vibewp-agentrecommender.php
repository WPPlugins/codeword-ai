<?php
/**
 * VibeWP_AgentRecommender — авто-рекомендация типа агента (AT-7, agent-types.md).
 *
 * Дешёвый детерминированный keyword-классификатор по тексту запроса. Никакого LLM:
 * вызывается на каждое изменение в композере (с debounce на клиенте), должен быть
 * мгновенным и бесплатным. Приоритет совпадений фиксирован:
 *   debug → design → seo → content → dev → wp → auto.
 *
 * ВАЖНО (решение заказчика §4.3): рекомендация показывается ТОЛЬКО когда выбран 'auto'
 * и НИКОГДА не меняет тип сама — это подсказка [Использовать X] [Оставить Auto].
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_AgentRecommender {

	/**
	 * Правила в порядке приоритета: slug => регулярка (по lowercased тексту).
	 * Модификатор `(*UCP)` делает \b/\w юникодными — иначе \b вокруг кириллицы не
	 * срабатывает. Стемы намеренно широкие (подстрока), промах = более ранний slug.
	 */
	private const RULES = [
		'debug'   => '/(*UCP)(почем\w*|ошибк|не работает|не открыв|не грузит|сломал|упал|падает|вы\w*л?ет\w*ел|fatal|error|warning|notice|exception|critical|стек\w*|trace|белый экран|\b500\b|\bбаг|\bbug\b|debug|отлад|\bлог\w*|crash|краш)/u',
		'design'  => '/(*UCP)(красив|дизайн|\bui\/ux|цвет|оттен\w*|шрифт|\bfont|кнопк|стиль|\bstyle|верстк|\blayout|\bcss|перекрас|иконк|\bicon|анимац|улучш\w* (вид|экран|интерфейс|блок|мен\w*))/u',
		'seo'     => '/(*UCP)(\bseo\b|\bh1\b|\bh2\b|\bh3\b|\bh4\b|\bh5\b|\bh6\b|\bhead\w*|заголовк|мета-?тег|\bmeta|description|описани\w* (страниц|страни|meta)|sitemap|robots|alt-?текст|core web|\bcwv\b|page speed|\bschema\b|structured data|микроразм|поиск\w* систем|ранжир|\brank\w* поис)/u',
		'content' => '/(*UCP)(\bпост\w*|\bзапис\w*|\bблог\b|стать\w*|страниц\w*|товар|описани\w*|\bконтент\b|\bтекст\w*|\bменю|навигац|\bmenu|\bproduct|\bcategory|каталог|\bpage\b)/u',
		'dev'     => '/(*UCP)(\bphp\b|\bjavascript\b|\bjs\b|\bapi\b|\bкод\b|\bcode\b|функц|\bfunction|хук|\bhook|шорткод|\bshortcode|\bclass\b|\bкласс\b|интеграц|webhook|\bcron\b|\bajax\b|\brest\b|\bgit\b|\bnpm\b|база данн|\bsql\b|\bquery)/u',
		'wp'      => '/(*UCP)(\bacf\b|gutenberg|\bблок|\bblock|тема|\btheme|настрой|конфигур|плагин|\bplugin|\bwidget|виджет|customizer|\bwoo\b|woocommerce)/u',
	];

	/**
	 * Определить рекомендуемый тип агента по тексту запроса.
	 *
	 * @param string $user_prompt исходный текст пользователя.
	 * @return string slug из VibeWP_Config::task_types() или 'auto'.
	 */
	public static function recommend( string $user_prompt ): string {
		$text = mb_strtolower( trim( $user_prompt ), 'UTF-8' );
		if ( '' === $text ) {
			return 'auto';
		}
		foreach ( self::RULES as $slug => $pattern ) {
			$ok = @preg_match( $pattern, $text );
			if ( $ok === 1 ) {
				// Проверяем, что slug реально существует в реестре типов.
				if ( isset( VibeWP_Config::task_types()[ $slug ] ) ) {
					return $slug;
				}
			}
		}
		return 'auto';
	}

	/**
	 * Возвращает ['type'=>slug,'name'=>display] либо null, если recommended == auto
	 * или выбран не-auto тип (тогда показывать нет смысла — тип уже явный).
	 *
	 * @param string $user_prompt
	 * @param string $current_task_type
	 * @return array|null
	 */
	public static function widget_data( string $user_prompt, string $current_task_type ): ?array {
		if ( 'auto' !== $current_task_type ) {
			return null; // уже явно выбрано — не навязываем.
		}
		$slug = self::recommend( $user_prompt );
		if ( 'auto' === $slug ) {
			return null;
		}
		$types = VibeWP_Config::task_types();
		if ( ! isset( $types[ $slug ] ) ) {
			return null;
		}
		return [
			'type' => $slug,
			'name' => $types[ $slug ]['name'],
			'icon' => $types[ $slug ]['icon'],
			'color' => $types[ $slug ]['color'],
		];
	}
}
