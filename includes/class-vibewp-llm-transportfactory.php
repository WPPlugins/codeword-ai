<?php
/**
 * VibeWP_Llm_TransportFactory — единственная точка создания транспорта (Фаза 3, п.16).
 *
 * Раньше Agent/Rules/Admin делали `new VibeWP_Llm()`, и точка переключения на прокси
 * была бы размазана по трём файлам. Теперь все создают транспорт здесь, а выбор делает
 * VibeWP_Config::transport(): 'direct' (BYOK, OpenRouter напрямую) или 'proxy' (ViaProxy).
 *
 * Неизвестное или пустое значение всегда трактуется как 'direct' — сайт не должен
 * остаться без модели из-за опечатки в конфиге.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VibeWP_Llm_TransportFactory {

	/**
	 * Собрать транспорт по конфигу (или по явно переданному имени — для тестов).
	 */
	public static function make( string $transport = '' ): VibeWP_Llm_Transport {
		$name = strtolower( trim( $transport ) );
		if ( '' === $name ) {
			$name = VibeWP_Config::transport();
		}
		if ( VibeWP_Config::TRANSPORT_PROXY === $name ) {
			return new VibeWP_Llm_Proxy();
		}
		return new VibeWP_Llm();
	}

	/**
	 * Краткое состояние для экранов/диагностики: транспорт, настроен ли, модель.
	 * Секретов (ключа и токена) здесь нет — только факт заполнения и маска.
	 */
	public static function describe(): array {
		$t = self::make();
		return [
			'transport'   => $t->transport(),
			'configured'  => $t->is_configured(),
			'model'       => $t->model(),
			'proxy_url'   => VibeWP_Config::proxy_url(),
			'site_id'     => VibeWP_Config::proxy_site_id(),
			'key_source'  => VibeWP_Config::key_source(),
			'token_set'   => '' !== VibeWP_Config::proxy_secret_token(),
		];
	}
}
