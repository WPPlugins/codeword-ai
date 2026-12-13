<?php
/**
 * VibeWP — экран «Совместимость» / «Состояние системы» (онбординг + Capability Probe).
 *
 * Честный отчёт VibeWP_EnvProbe: что работает / заблокировано / деградировало,
 * какие инструменты в итоге доступны и как добиться 100% (план §3). Первичный
 * профиль рендерится сервером (работает без JS), кнопка «Перепроверить» обновляет
 * регион #vibewp-compat-report через AJAX (vibecodewp_env_refresh) — см. assets/js/compat.js.
 *
 * Карта инструментов берётся из tools_map() (живой оверлей подписки), а не из
 * кэшированного profile()['tools'], чтобы wp_exec при истёкшей подписке не
 * показывался доступным.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$vibewp_theme = VibeWP_I18n::theme();
$vibewp_dir   = VibeWP_I18n::dir();
$vibewp_rtl   = VibeWP_I18n::is_rtl();

$vibewp_profile        = VibeWP_EnvProbe::profile();
$vibewp_profile['tools'] = VibeWP_EnvProbe::tools_map();
$vibewp_tier           = (string) ( $vibewp_profile['tier'] ?? 'limited' );
$vibewp_tier_label     = VibeWP_EnvProbe::tier_label( $vibewp_tier );
$vibewp_locked         = class_exists( 'VibeWP_Gateway' ) && VibeWP_Gateway::pro_tools_locked();
$vibewp_checked        = ! empty( $vibewp_profile['checked_at'] ) ? (int) $vibewp_profile['checked_at'] : 0;

// «Состояние системы»: 4 ключевые проверки Capability Probe (php_functions,
// extensions, filesystem, network) с подсказками. Эти же строки входят в общий
// отчёт (build_report), поэтому таблицу «Окружение сервера» ниже фильтруем по
// меткам health-строк — иначе эти 4 проверки показывались бы дважды.
$vibewp_health        = is_array( $vibewp_profile['health'] ?? null ) ? $vibewp_profile['health'] : VibeWP_EnvProbe::health();
$vibewp_health_labels = [];
foreach ( $vibewp_health as $vibewp_h ) {
	$vibewp_health_labels[ (string) ( $vibewp_h['label'] ?? '' ) ] = true;
}
$vibewp_sandbox_mode = (string) ( $vibewp_profile['sandbox_mode'] ?? 'off' );

// Отчёт «Окружение» строится в probe без учёта живой подписки; при блокировке Pro
// правим строку wp_exec, чтобы она не противоречила карте инструментов и баннеру.
if ( $vibewp_locked && ! empty( $vibewp_profile['report'] ) && is_array( $vibewp_profile['report'] ) ) {
	foreach ( $vibewp_profile['report'] as &$vibewp_row ) {
		if ( isset( $vibewp_row['label'] ) && false !== strpos( (string) $vibewp_row['label'], 'wp_exec' ) ) {
			$vibewp_row['value'] = VibeWP_I18n::t( 'compat.execLockedValue' );
			$vibewp_row['state'] = 'warn';
		}
	}
	unset( $vibewp_row );
}

// Метки режимов и подсказка уровня — общие с compat.js (словарь i18n, держим синхронно).
$vibewp_mode_labels = [
	'on'            => '',
	'direct'        => VibeWP_I18n::t( 'compat.modeDirect' ),
	'wp_filesystem' => 'WP_Filesystem',
	'read_only'     => VibeWP_I18n::t( 'compat.modeReadOnly' ),
	'cli'           => 'php -l',
	'tokens'        => 'token_get_all',
	'subprocess'    => 'subprocess',
	'off'           => VibeWP_I18n::t( 'compat.modeOff' ),
];
$vibewp_tier_hints  = [
	'full'      => VibeWP_I18n::t( 'compat.tierHintFull' ),
	'limited'   => VibeWP_I18n::t( 'compat.tierHintLimited' ),
	'read_only' => VibeWP_I18n::t( 'compat.tierHintReadOnly' ),
];

/**
 * Состояние инструмента по его карте: ok (полный) / warn (доступен, но деградировал) / bad (недоступен).
 *
 * @param array<string,mixed> $info
 */
$vibewp_tool_state = static function ( array $info ): string {
	if ( empty( $info['available'] ) ) {
		return 'bad';
	}
	$mode = (string) ( $info['mode'] ?? 'on' );
	return in_array( $mode, [ 'on', 'direct', 'cli', 'subprocess' ], true ) ? 'ok' : 'warn';
};
$vibewp_state_labels = [
	'ok'  => VibeWP_I18n::t( 'compat.stateOk' ),
	'warn' => VibeWP_I18n::t( 'compat.stateWarn' ),
	'bad' => VibeWP_I18n::t( 'compat.stateBad' ),
];
?>
<div class="wrap vibewp-wrap vibewp-settings-page vibewp-compat-page<?php echo $vibewp_rtl ? ' vibewp-rtl' : ''; ?>" dir="<?php echo esc_attr( $vibewp_dir ); ?>" data-vibewp-theme="<?php echo esc_attr( $vibewp_theme ); ?>">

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
		<h2 class="vw-settings-subtitle"><?php echo esc_html( VibeWP_I18n::t( 'compat.subtitle' ) ); ?></h2>

		<div class="vw-compat-toolbar">
			<button type="button" class="vw-btn vw-btn--primary vw-btn--sm" id="vibewp-compat-refresh"><?php echo esc_html( VibeWP_I18n::t( 'compat.refresh' ) ); ?></button>
			<span class="vw-compat-status" id="vibewp-compat-status" role="status" aria-live="polite"></span>
		</div>

		<!-- Динамический регион: сервер рендерит первично, compat.js перерисовывает после «Перепроверить». -->
		<div id="vibewp-compat-report">
			<div class="vw-compat-tier vw-compat-tier--<?php echo esc_attr( $vibewp_tier ); ?>">
				<span class="vw-compat-tier-label"><?php echo esc_html( VibeWP_I18n::t( 'compat.tierLevel', [ $vibewp_tier_label ] ) ); ?></span>
				<span class="vw-compat-tier-hint"><?php echo esc_html( $vibewp_tier_hints[ $vibewp_tier ] ?? $vibewp_tier_hints['limited'] ); ?></span>
			</div>

			<?php if ( 'full' !== $vibewp_sandbox_mode ) : ?>
				<!-- Жёлтая деградация: exec отключён хостингом — graceful degradation на Virtual Preview. -->
				<div class="vw-compat-notice" role="status">
					<strong><?php echo esc_html( VibeWP_I18n::t( 'sandbox.unavailableTitle' ) ); ?></strong>
					<?php echo esc_html( VibeWP_I18n::t( 'sandbox.unavailableHint' ) ); ?>
				</div>
			<?php endif; ?>

			<?php if ( $vibewp_locked ) : ?>
				<div class="vw-compat-notice">
					<strong><?php echo esc_html( VibeWP_I18n::t( 'compat.proNoticeStrong' ) ); ?></strong>
					<?php echo esc_html( VibeWP_I18n::t( 'compat.proNoticeRest' ) ); ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=vibecodewp-settings&tab=subscription' ) ); ?>"><?php echo esc_html( VibeWP_I18n::t( 'compat.manageSubscription' ) ); ?></a>
				</div>
			<?php endif; ?>

			<p class="vw-compat-checked">
				<?php echo $vibewp_checked ? esc_html( VibeWP_I18n::t( 'compat.lastCheck', [ date_i18n( 'd.m.Y H:i', $vibewp_checked ) ] ) ) : esc_html( VibeWP_I18n::t( 'compat.neverChecked' ) ); ?>
			</p>

			<div class="vw-faq-section">
				<h3 class="vw-faq-title"><?php echo esc_html( VibeWP_I18n::t( 'compat.sectionHealth' ) ); ?></h3>
				<?php if ( empty( $vibewp_health ) ) : ?>
					<p class="vw-compat-empty"><?php echo esc_html( VibeWP_I18n::t( 'compat.noData' ) ); ?></p>
				<?php else : ?>
					<table class="vw-compat-table"><tbody>
					<?php foreach ( $vibewp_health as $vibewp_h ) :
						$vibewp_state = (string) ( $vibewp_h['state'] ?? 'ok' ); ?>
						<tr class="vw-compat-row vw-compat-row--<?php echo esc_attr( $vibewp_state ); ?>">
							<td class="vw-compat-dot"><i></i></td>
							<th><?php echo esc_html( (string) ( $vibewp_h['label'] ?? '' ) ); ?></th>
							<td>
								<?php echo esc_html( (string) ( $vibewp_h['value'] ?? '' ) ); ?>
								<?php if ( '' !== (string) ( $vibewp_h['hint'] ?? '' ) ) : ?>
									<span class="vw-compat-hint"><?php echo esc_html( (string) $vibewp_h['hint'] ); ?></span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody></table>
				<?php endif; ?>
			</div>

			<div class="vw-faq-section">
				<h3 class="vw-faq-title"><?php echo esc_html( VibeWP_I18n::t( 'compat.sectionEnv' ) ); ?></h3>
				<?php if ( empty( $vibewp_profile['report'] ) ) : ?>
					<p class="vw-compat-empty"><?php echo esc_html( VibeWP_I18n::t( 'compat.noData' ) ); ?></p>
				<?php else : ?>
					<table class="vw-compat-table"><tbody>
					<?php foreach ( $vibewp_profile['report'] as $vibewp_row ) :
						// 4 health-проверки показаны выше («Состояние системы») — не дублируем.
						if ( isset( $vibewp_health_labels[ (string) ( $vibewp_row['label'] ?? '' ) ] ) ) {
							continue;
						}
						$vibewp_state = (string) ( $vibewp_row['state'] ?? 'ok' ); ?>
						<tr class="vw-compat-row vw-compat-row--<?php echo esc_attr( $vibewp_state ); ?>">
							<td class="vw-compat-dot"><i></i></td>
							<th><?php echo esc_html( (string) ( $vibewp_row['label'] ?? '' ) ); ?></th>
							<td><?php echo esc_html( (string) ( $vibewp_row['value'] ?? '' ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody></table>
				<?php endif; ?>
			</div>

			<div class="vw-faq-section">
				<h3 class="vw-faq-title"><?php echo esc_html( VibeWP_I18n::t( 'compat.sectionTools' ) ); ?></h3>
				<?php if ( empty( $vibewp_profile['tools'] ) ) : ?>
					<p class="vw-compat-empty"><?php echo esc_html( VibeWP_I18n::t( 'compat.noData' ) ); ?></p>
				<?php else : ?>
					<ul class="vw-compat-tools">
					<?php foreach ( $vibewp_profile['tools'] as $vibewp_name => $vibewp_info ) :
						$vibewp_info  = is_array( $vibewp_info ) ? $vibewp_info : [];
						$vibewp_state = $vibewp_tool_state( $vibewp_info );
						$vibewp_mode  = (string) ( $vibewp_info['mode'] ?? 'on' );
						$vibewp_mode_label = $vibewp_mode_labels[ $vibewp_mode ] ?? $vibewp_mode;
						$vibewp_reason   = (string) ( $vibewp_info['reason'] ?? '' );
						$vibewp_fallback = (string) ( $vibewp_info['fallback'] ?? '' ); ?>
						<li class="vw-compat-tool vw-compat-tool--<?php echo esc_attr( $vibewp_state ); ?>">
							<div class="vw-compat-tool-head">
								<span class="vw-compat-tool-name"><?php echo esc_html( (string) $vibewp_name ); ?></span>
								<span class="vw-compat-tool-badge"><?php echo esc_html( $vibewp_state_labels[ $vibewp_state ] ); ?></span>
								<?php if ( '' !== $vibewp_mode_label ) : ?>
									<span class="vw-compat-tool-mode"><?php echo esc_html( $vibewp_mode_label ); ?></span>
								<?php endif; ?>
							</div>
							<?php if ( '' !== $vibewp_reason ) : ?>
								<div class="vw-compat-tool-reason"><?php echo esc_html( $vibewp_reason ); ?></div>
							<?php endif; ?>
							<?php if ( '' !== $vibewp_fallback ) : ?>
								<div class="vw-compat-tool-fallback">↳ <?php echo esc_html( $vibewp_fallback ); ?></div>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>

			<div class="vw-faq-section">
				<h3 class="vw-faq-title"><?php echo esc_html( VibeWP_I18n::t( 'compat.sectionRecs' ) ); ?></h3>
				<?php if ( empty( $vibewp_profile['recommendations'] ) ) : ?>
					<p class="vw-compat-empty"><?php echo esc_html( VibeWP_I18n::t( 'compat.noLimits' ) ); ?></p>
				<?php else : ?>
					<ul class="vw-compat-recs">
					<?php foreach ( $vibewp_profile['recommendations'] as $vibewp_rec ) : ?>
						<li><?php echo esc_html( (string) $vibewp_rec ); ?></li>
					<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
		</div>
	</div>
</div>
