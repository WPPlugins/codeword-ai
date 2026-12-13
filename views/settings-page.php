<?php
/**
 * VibeWP — страница «Настройки»: транспорт до модели (п.17), язык, детализация ленты, тема.
 * Форма серверная: POST → admin-post.php?action=vibecodewp_save_settings.
 *
 * Секреты (ключ OpenRouter/DeepInfra, токен прокси) показываются в админке
 * целиком: админка за авторизацией, маска «••••abc» не защищает ничего, а
 * человек должен видеть сохранённый ключ как есть. Поля — обычный text:
 * Chrome не воспринимает их как credential-формы и не вбивает автозаполнение.
 *
 * Обычный поток WP (без полноэкранной раскладки чата), единый стиль с основным экраном.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$vibewp_settings  = VibeWP_I18n::get_settings();
$vibewp_lang      = $vibewp_settings['language'];
$vibewp_level     = $vibewp_settings['info_level'];
$vibewp_theme     = $vibewp_settings['theme'];
$vibewp_languages = VibeWP_I18n::languages();
$vibewp_dir       = VibeWP_I18n::dir();
$vibewp_rtl       = VibeWP_I18n::is_rtl();
$vibewp_updated   = isset( $_GET['updated'] );

// Транспорт и ключи (п.16/п.17).
$vibewp_transport    = VibeWP_Config::transport();
$vibewp_proxy_url    = VibeWP_Config::proxy_url();
$vibewp_proxy_site   = VibeWP_Config::proxy_site_id();
$vibewp_token_full   = (string) VibeWP_Config::proxy_secret_token();
// UI-редактирование полей прокси — только по явномy согласию оператора (self-hosted).
$vibewp_dev_proxy    = (bool) apply_filters( 'vibewp_allow_ui_proxy_fields', false );
// Подписка: карточка активации рисуется из JS по API.gateway (единственная
// реализация рендера для экрана чата и настроек), здесь только контейнер.
$vibewp_gateway      = VibeWP_Gateway::status();
$is_free             = VibeWP_Gateway::is_free_plan();
// Косметический замок вкладки «Контекст» (SiteSnapshot) — только Pro. В Lite build.sh
// вырезает регион, и $vw_feature_lock остаётся false: снимок сайта доступен всем,
// настоящий потолок — кредиты/дневные запросы шлюза, а не локальный гейт плана.
$vw_feature_lock = false;
// Dev-детализация ленты — платная функция. На Free залочена тем же тарифным
// гейтом, что и BYOK: право даёт шлюз, а не значение опции в БД.
$vibewp_dev_locked   = ! VibeWP_Gateway::is_detail_level_allowed( 'dev' );
$vibewp_test         = get_transient( 'vibecodewp_transport_test' );
$vibewp_rejected_raw = array_filter( array_map( 'sanitize_key', explode( ',', (string) ( $_GET['rejected'] ?? '' ) ) ) );
// info_level отклонён не из-за формата, а из-за тарифа — у него своё сообщение.
$vibewp_level_locked = in_array( 'info_level', $vibewp_rejected_raw, true );
$vibewp_rejected_raw = array_values( array_diff( $vibewp_rejected_raw, [ 'info_level' ] ) );
if ( $vibewp_test ) {
	delete_transient( 'vibecodewp_transport_test' );
}

$vibewp_levels = [
	'user' => [ 'label' => 'settings.levelUser', 'desc' => 'settings.levelUserDesc' ],
	'pro'  => [ 'label' => 'settings.levelPro', 'desc' => 'settings.levelProDesc' ],
	'dev'  => [ 'label' => 'settings.levelDev', 'desc' => 'settings.levelDevDesc' ],
];

$vibewp_themes = [
	'light' => 'settings.themeLight',
	'dark'  => 'settings.themeDark',
	'auto'  => 'settings.themeAuto',
];

// Данные контекст-снимка
$vibewp_snapshot_data = null;
$vibewp_snapshot_age  = '';
$vibewp_snapshot_date = '';
if ( class_exists( 'VibeWP_SiteSnapshot' ) ) {
	$snapshot_obj    = new VibeWP_SiteSnapshot();
	$snapshot_raw    = get_option( VibeWP_SiteSnapshot::OPTION );
	if ( ! empty( $snapshot_raw['built_at'] ) ) {
		$vibewp_snapshot_data = $snapshot_raw;
		// built_at может быть timestamp (число) или строкой даты
		$built_timestamp = is_numeric( $snapshot_raw['built_at'] )
			? (int) $snapshot_raw['built_at']
			: strtotime( $snapshot_raw['built_at'] );
		$now                  = time();
		$age_seconds          = $now - $built_timestamp;
		$vibewp_snapshot_date = gmdate( 'Y-m-d H:i', $built_timestamp );
		if ( $age_seconds < 3600 ) {
			$vibewp_snapshot_age = VibeWP_I18n::t( 'settings.snapshotAgeMin', [ (string) round( $age_seconds / 60 ) ] );
		} elseif ( $age_seconds < 86400 ) {
			$vibewp_snapshot_age = VibeWP_I18n::t( 'settings.snapshotAgeHours', [ (string) round( $age_seconds / 3600 ) ] );
		} else {
			$vibewp_snapshot_age = VibeWP_I18n::t( 'settings.snapshotAgeDays', [ (string) round( $age_seconds / 86400 ) ] );
		}
	}
}
?>
<div class="wrap vibewp-wrap vibewp-settings-page<?php echo $vibewp_rtl ? ' vibewp-rtl' : ''; ?>" dir="<?php echo esc_attr( $vibewp_dir ); ?>" data-vibewp-theme="<?php echo esc_attr( $vibewp_theme ); ?>">

	<div class="vw-settings">
		<div class="vw-settings-head">
			<a class="vw-btn vw-btn--ghost vw-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=vibecodewp' ) ); ?>">
				<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"/><polyline points="12 19 5 12 12 5"/></svg>
				<?php echo esc_html( VibeWP_I18n::t( 'settings.backToChat' ) ); ?>
			</a>
		</div>

		<h1 class="vw-settings-title">
			<img class="vw-settings-logo" src="<?php echo esc_url( VIBECODEWP_PLUGIN_URL . 'assets/images/logo.png' ); ?>" alt="VibeCodeWP" width="32" height="32">
			VibeCodeWP<span class="vw-edition-chip"><?php echo esc_html( strtoupper( VibeWP_Edition::slug() ) ); ?></span> <button type="button" class="vibewp-badge vibewp-badge-plan vibewp-badge-plan--<?php echo esc_attr( VibeWP_Gateway::plan_slug() ); ?>" id="vibewp-plan-badge" title="<?php echo esc_attr( VibeWP_I18n::t( 'ui.planBadgeTitle' ) ); ?>"><?php echo esc_html( VibeWP_Gateway::plan_label() ); ?></button>
		</h1>
		<h2 class="vw-settings-subtitle"><?php echo esc_html( VibeWP_I18n::t( 'settings.pageTitle' ) ); ?></h2>

		<!-- Вкладки настроек -->
		<div class="vw-settings-tabs">
			<button type="button" class="vw-tab-btn vw-tab-btn--active" data-tab="general"><?php echo esc_html( VibeWP_I18n::t( 'settings.tabGeneral' ) ); ?></button>
			<button type="button" class="vw-tab-btn" data-tab="model"><?php echo esc_html( VibeWP_I18n::t( 'settings.tabModel' ) ); ?></button>
			<button type="button" class="vw-tab-btn" data-tab="context"><?php echo esc_html( VibeWP_I18n::t( 'settings.tabContext' ) ); ?></button>
			<button type="button" class="vw-tab-btn" data-tab="subscription"><?php echo esc_html( VibeWP_I18n::t( 'settings.gwTab' ) ); ?></button>
		</div>

		<?php if ( $vibewp_updated ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php echo esc_html( VibeWP_I18n::t( 'settings.saved' ) ); ?></p></div>
		<?php endif; ?>

		<?php if ( $vibewp_rejected_raw ) : ?>
			<div class="notice notice-error is-dismissible"><p><?php
				// Имена полей показываем как в форме — это техническое сообщение об отклонённом вводе.
				echo esc_html( VibeWP_I18n::t( 'settings.rejected', [ implode( ', ', $vibewp_rejected_raw ) ] ) );
			?></p></div>
		<?php endif; ?>

		<?php if ( $vibewp_level_locked ) : ?>
			<div class="notice notice-warning is-dismissible"><p><?php
				echo esc_html( VibeWP_I18n::t( 'settings.levelDevLocked' ) );
			?></p></div>
		<?php endif; ?>

		<?php if ( isset( $_GET['tested'] ) && is_array( $vibewp_test ) ) : ?>
			<?php
			$test_message = '' !== (string) ( $vibewp_test['message'] ?? '' )
				? (string) $vibewp_test['message']
				: VibeWP_I18n::t( ! empty( $vibewp_test['ok'] ) ? 'settings.testOk' : 'settings.testFail' );
			?>
			<div class="notice <?php echo empty( $vibewp_test['ok'] ) ? 'notice-error' : 'notice-success'; ?> is-dismissible">
				<p>
					<?php echo esc_html( $test_message ); ?>
					<?php if ( ! empty( $vibewp_test['latency'] ) ) : ?>
						<span class="vw-mono vw-test-meta"><?php echo esc_html( (int) $vibewp_test['latency'] . ' ms' ); ?></span>
					<?php endif; ?>
				</p>
			</div>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vw-settings-form" autocomplete="off">
			<?php wp_nonce_field( 'vibecodewp_save_settings' ); ?>
			<input type="hidden" name="action" value="vibecodewp_save_settings">

			<!-- Вкладка: Общее -->
			<div class="vw-tab-content vw-tab-content--active" data-tab="general">
				<!-- Язык -->
				<div class="vw-field">
					<label for="vibecodewp_language" class="vw-field-label">
						<?php echo esc_html( VibeWP_I18n::t( 'settings.language' ) ); ?>
					</label>
					<select name="vibecodewp_language" id="vibecodewp_language" class="vw-field-input">
						<?php foreach ( $vibewp_languages as $code => $name ) : ?>
							<?php
							$suffix = '';
							if ( 'en' === $code ) {
								$suffix .= ' · ' . VibeWP_I18n::t( 'settings.primaryTag' );
							}
							if ( in_array( $code, VibeWP_I18n::RTL, true ) ) {
								$suffix .= ' · ' . VibeWP_I18n::t( 'settings.rtlTag' );
							}
							?>
							<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $code, $vibewp_lang ); ?>>
								<?php echo esc_html( $name . ' (' . $code . ')' . $suffix ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<p class="vw-field-hint"><?php echo esc_html( VibeWP_I18n::t( 'settings.languageHint' ) ); ?></p>
				</div>

				<!-- Тема -->
				<div class="vw-field">
					<label for="vibecodewp_theme" class="vw-field-label">
						<?php echo esc_html( VibeWP_I18n::t( 'settings.theme' ) ); ?>
					</label>
					<select name="vibecodewp_theme" id="vibecodewp_theme" class="vw-field-input">
						<?php foreach ( $vibewp_themes as $vibewp_theme_code => $vibewp_theme_label ) : ?>
							<option value="<?php echo esc_attr( $vibewp_theme_code ); ?>" <?php selected( $vibewp_theme_code, $vibewp_theme ); ?>>
								<?php echo esc_html( VibeWP_I18n::t( $vibewp_theme_label ) ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<p class="vw-field-hint"><?php echo esc_html( VibeWP_I18n::t( 'settings.themeHint' ) ); ?></p>
				</div>

				<!-- Уровень детализации -->
				<div class="vw-field">
					<div class="vw-field-label">
						<?php echo esc_html( VibeWP_I18n::t( 'settings.infoLevel' ) ); ?>
					</div>
					<fieldset class="vw-levels">
						<?php foreach ( $vibewp_levels as $code => $meta ) : ?>
							<?php $vibewp_is_locked = $vibewp_dev_locked && 'dev' === $code; ?>
							<label class="vw-level <?php echo $vibewp_is_locked ? 'vw-level--locked' : ''; ?>">
								<input type="radio" name="vibecodewp_info_level" value="<?php echo esc_attr( $code ); ?>" <?php checked( $code, $vibewp_level ); ?> <?php disabled( $vibewp_is_locked ); ?>>
								<strong>
									<?php echo esc_html( VibeWP_I18n::t( $meta['label'] ) ); ?>
									<?php if ( $vibewp_is_locked ) : ?>
										<span class="vw-level-lock">🔒</span>
									<?php endif; ?>
								</strong>
								<span class="description"><?php echo esc_html( VibeWP_I18n::t( $meta['desc'] ) ); ?></span>
								<?php if ( $vibewp_is_locked ) : ?>
									<span class="vw-level-lock-hint">
										<?php echo esc_html( VibeWP_I18n::t( 'settings.levelDevLocked' ) ); ?>
										<a href="#" class="vw-level-upgrade-link" data-upgrade-modal><?php echo esc_html( VibeWP_I18n::t( 'settings.levelUpgradeCta' ) ); ?></a>
									</span>
								<?php endif; ?>
							</label>
						<?php endforeach; ?>
					</fieldset>
				</div>
			</div>

			<!-- Вкладка: Модель -->
			<div class="vw-tab-content" data-tab="model">

				<!-- Выбор транспорта: две большие плашки -->
				<div class="vw-transport-cards">
					<!-- Via VibeCodeWP servers -->
					<label class="vw-transport-card <?php echo 'proxy' === $vibewp_transport ? 'vw-transport-card--active' : ''; ?>">
						<input type="radio" name="vibecodewp_transport" value="proxy" <?php checked( 'proxy' === $vibewp_transport ); ?> class="vw-transport-radio">
						<div class="vw-transport-card-content">
							<div class="vw-transport-card-icon">🚀</div>
							<div class="vw-transport-card-body">
								<div class="vw-transport-card-title"><?php echo esc_html( VibeWP_I18n::t( 'settings.transportViaServer' ) ); ?></div>
								<div class="vw-transport-card-desc"><?php echo esc_html( VibeWP_I18n::t( 'settings.transportViaServerDesc' ) ); ?></div>
							</div>
						</div>
					</label>

				</div><!-- /.vw-transport-cards (Lite fallback: BYOK-блок вырезается, закрываем здесь) -->

				<?php if ( $vibewp_dev_proxy ) : ?>
					<!-- Служебный блок: редактирование адреса и токенов прокси.
						 Включается фильтром `vibewp_allow_ui_proxy_fields` (self-hosted/отладка).
						 В обычном режиме значения приходят только из config.php. -->
					<div class="vw-field">
						<div class="vw-field-label"><?php echo esc_html( VibeWP_I18n::t( 'settings.devProxySection' ) ); ?></div>
					</div>
					<div class="vw-field">
						<label for="vibecodewp_proxy_url" class="vw-field-label">
							<?php echo esc_html( VibeWP_I18n::t( 'settings.proxyUrl' ) ); ?>
						</label>
						<input type="text" name="vibecodewp_proxy_url" id="vibecodewp_proxy_url" class="vw-field-input vw-mono" value="<?php echo esc_attr( $vibewp_proxy_url ); ?>" placeholder="https://your-gateway.example.com" autocomplete="off" spellcheck="false">
						<p class="vw-field-hint"><?php echo esc_html( VibeWP_I18n::t( 'settings.proxyUrlHint' ) ); ?></p>
					</div>
					<div class="vw-field vw-field-row">
						<div class="vw-field">
							<label for="vibecodewp_proxy_site_id" class="vw-field-label">
								<?php echo esc_html( VibeWP_I18n::t( 'settings.proxySiteId' ) ); ?>
							</label>
							<input type="text" name="vibecodewp_proxy_site_id" id="vibecodewp_proxy_site_id" class="vw-field-input vw-mono" value="<?php echo esc_attr( $vibewp_proxy_site ); ?>" autocomplete="off" spellcheck="false">
						</div>
						<div class="vw-field">
							<label for="vibecodewp_proxy_token" class="vw-field-label">
								<?php echo esc_html( VibeWP_I18n::t( 'settings.proxyToken' ) ); ?>
							</label>
							<input type="text" name="vibecodewp_proxy_token" id="vibecodewp_proxy_token" class="vw-field-input vw-mono<?php echo '' !== trim( $vibewp_token_full ) ? ' vw-masked' : ''; ?>" value="<?php echo esc_attr( $vibewp_token_full ); ?>" autocomplete="one-time-code" spellcheck="false" data-lpignore="true" data-1p-ignore="true" data-form-type="other" readonly>
							<p class="vw-field-hint"><?php echo esc_html( VibeWP_I18n::t( '' !== trim( $vibewp_token_full ) ? 'settings.proxyTokenHintSet' : 'settings.proxyTokenHintEmpty' ) ); ?></p>
							<label class="vw-check">
								<input type="checkbox" name="vibecodewp_clear_proxy_token" value="1">
								<?php echo esc_html( VibeWP_I18n::t( 'settings.proxyTokenClear' ) ); ?>
							</label>
						</div>
					</div>
				<?php endif; ?>
			</div><!-- /.vw-tab-content[model] -->

			<!-- Вкладка: Контекст (вне формы, отдельная секция) -->
			<div class="vw-tab-content" data-tab="context">
				<?php if ( $vw_feature_lock ) : ?>
					<div class="vw-snapshot-locked">
						<div class="vw-snapshot-locked-icon">
							<svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
								<rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
								<path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
							</svg>
						</div>
						<h3><?php echo esc_html( VibeWP_I18n::t( 'settings.contextLockedTitle' ) ); ?></h3>
						<p><?php echo esc_html( VibeWP_I18n::t( 'settings.contextLockedDesc' ) ); ?></p>
						<button type="button" class="vw-btn vw-btn--primary" data-upgrade-modal>
							<?php echo esc_html( VibeWP_I18n::t( 'settings.contextUpgradeBtn' ) ); ?>
						</button>
					</div>
				<?php else : ?>
				<div class="vw-snapshot-info">
					<div class="vw-snapshot-header">
						<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
						<h3><?php echo esc_html( VibeWP_I18n::t( 'settings.snapshotTitle' ) ); ?></h3>
					</div>
					<?php if ( $vibewp_snapshot_data ) : ?>
						<div class="vw-snapshot-status">
							<span class="vw-snapshot-badge vw-snapshot-badge--ok"><?php echo esc_html( VibeWP_I18n::t( 'settings.snapshotBuilt' ) ); ?></span>
							<span class="vw-snapshot-age"><?php echo esc_html( $vibewp_snapshot_age ); ?></span>
							<span class="vw-snapshot-date"><?php echo esc_html( $vibewp_snapshot_date ); ?></span>
						</div>
						<div class="vw-snapshot-meta">
							<span>Fingerprint: <code><?php echo esc_html( substr( $vibewp_snapshot_data['fingerprint'] ?? '', 0, 12 ) ); ?></code></span>
						</div>
					<?php else : ?>
						<div class="vw-snapshot-status">
							<span class="vw-snapshot-badge vw-snapshot-badge--empty"><?php echo esc_html( VibeWP_I18n::t( 'settings.snapshotEmpty' ) ); ?></span>
						</div>
					<?php endif; ?>
					<div class="vw-snapshot-actions">
						<button type="button" class="vw-btn vw-btn--primary" id="vibewp-snapshot-rebuild">
							<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
							<?php echo esc_html( VibeWP_I18n::t( 'settings.snapshotRebuild' ) ); ?>
						</button>
						<span class="vw-snapshot-hint"><?php echo esc_html( VibeWP_I18n::t( 'settings.snapshotHint' ) ); ?></span>
					</div>
				</div><!-- /.vw-snapshot-info -->
				<?php endif; ?>
			</div><!-- /.vw-tab-content[context] -->

			<!-- Вкладка «Подписка»: вне формы настроек, живёт на AJAX (активация — не «сохранение») -->
			<div class="vw-tab-content" data-tab="subscription">
				<div class="vw-gw-root" id="vw-gw-root">
					<?php
					// Заготовка без JS: карточку перерисует admin.js, но адрес и остаток должны
					// быть видны и так — иначе на отключённом JS экран выглядит пустым.
					if ( $vibewp_gateway['active'] ) {
						echo esc_html(
							VibeWP_I18n::t(
								$vibewp_gateway['creditsRemaining'] === null ? 'settings.gwNoJsActive' : 'settings.gwNoJsBalance',
								[ $vibewp_gateway['plan'], (string) $vibewp_gateway['creditsRemaining'] ]
							)
						);
					} else {
						echo esc_html( VibeWP_I18n::t( 'settings.gwNoJs' ) );
					}
					?>
				</div>
			</div>

			<p class="vw-settings-actions">
				<button type="submit" class="vw-btn vw-btn--primary">
					<?php echo esc_html( VibeWP_I18n::t( 'settings.save' ) ); ?>
				</button>
				<button type="submit" name="vibecodewp_test_transport" value="1" class="vw-btn vw-btn--ghost">
					<?php echo esc_html( VibeWP_I18n::t( 'settings.testConnection' ) ); ?>
				</button>
			</p>
		</form>

		<!-- П.2: реальная версия сборки — тусклой строкой внизу настроек. -->
		<p class="vw-settings-version">
			<?php echo esc_html( VibeWP_Edition::label() ); ?> · v<?php echo esc_html( VIBECODEWP_VERSION ); ?>
		</p>
	</div>
</div>

