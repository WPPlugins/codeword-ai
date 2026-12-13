<?php
/**
 * VibeWP — основной экран чата. Все подписи — через VibeWP_I18n::t().
 * Корневой контейнер получает dir и класс vibewp-rtl для языков справа-налево.
 *
 * Редизайн v0.5.0: трёхпанельный интерфейс в стиле VibeCode.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$t     = static function ( string $k, array $a = [] ): string { return VibeWP_I18n::t( $k, $a ); };
$dir   = VibeWP_I18n::dir();
$rtl   = VibeWP_I18n::is_rtl();
$theme = VibeWP_I18n::theme();

// Текст предупреждения зависит от выбранного транспорта (п.16-17): ключ ищут в config.php,
// а настройки прокси — только в разделе VibeWP → Настройки.
$vibewp_transport_now = VibeWP_Llm_TransportFactory::make()->transport();
$vibewp_warn_key      = VibeWP_Config::TRANSPORT_PROXY === $vibewp_transport_now ? 'ui.warnNoProxy' : 'ui.warnNoKey';
// Состояние подписки: баланс в правой панели и баннер блокировки рисуются отсюда,
// пока JS не догрузит свежий кэш (его обновляет каждый ответ шлюза).
$vibewp_gateway       = VibeWP_Gateway::status();
$vibewp_gateway_block = is_array( $vibewp_gateway['block'] ?? null ) ? $vibewp_gateway['block'] : null;
$is_free              = VibeWP_Gateway::is_free_plan();
// Косметические замки фич по тарифу (Deep/скрепка/Контекст/Песочница/План и их
// правые панели) — только Pro. Настоящий потолок для всех — кредиты и дневные
// запросы шлюза плюс фактические возможности хоста (EnvProbe), а не локальный гейт
// плана. В Lite build.sh вырезает регион ниже, и $vw_feature_lock остаётся false:
// замки не ставятся, фичи доступны всем (иначе trialware-риск, guideline 5).
$vw_feature_lock = false;
// В Lite на месте «Песочницы» — «Предпросмотр»: изоляция без exec/SQLite невозможна,
// вместо неё агент правит скрытую тест-страницу. В Pro подписи не меняются.
$vw_is_pro       = VibeWP_Edition::is_pro();
$vw_sbx_label    = $vw_is_pro ? $t( 'ui.sandboxMode' ) : $t( 'ui.previewMode' );
$vw_sbx_title    = $vw_is_pro ? $t( 'ui.sandboxModeTitle' ) : $t( 'ui.previewModeTitle' );
// Плашка тарифа возле логотипа и внизу левой панели: Free/Standard/Pro/Enterprise.
$plan_name            = $vibewp_gateway['planLabel'] ?? 'Free';
$plan_slug            = (string) ( $vibewp_gateway['planSlug'] ?? 'free' );
// Переменные панели баланса (остаток кредитов рисуется сервером, пока JS не догрузился).
$credits_remaining = (int) ( $vibewp_gateway['creditsRemaining'] ?? 20 );
$credits_total     = (int) ( $vibewp_gateway['creditsTotal'] ?? 20 );
if ( $credits_total <= 0 ) {
	$credits_total = 20; // Free без среза шлюза: показываем месячную норму, а не деление на ноль.
}
// Дневные запросы (п.73): счёт ведёт шлюз, лимит берём из его features.
$daily_used  = (int) ( $vibewp_gateway['dailyRequests'] ?? 0 );
$daily_limit = (int) ( $vibewp_gateway['dailyLimit'] ?? 0 );
$daily_over  = $daily_limit > 0 && $daily_used >= $daily_limit;
?>
<div class="wrap vibewp-wrap vibewp-app vibewp-edition-<?php echo esc_attr( VibeWP_Edition::slug() ); ?><?php echo $rtl ? ' vibewp-rtl' : ''; ?>" dir="<?php echo esc_attr( $dir ); ?>" data-vibewp-theme="<?php echo esc_attr( $theme ); ?>">

	<!-- ===== Список чатов ===== -->
	<aside class="vw-chatlist-panel">
		<div class="vw-chatlist-header">
			<div class="vw-chatlist-brand">
				<img class="vw-chatlist-logo" src="<?php echo esc_url( VIBECODEWP_PLUGIN_URL . 'assets/images/logo.png' ); ?>" alt="VibeCodeWP" width="28" height="28">
				<span class="vw-chatlist-title">VibeCodeWP<span class="vw-edition-chip"><?php echo esc_html( strtoupper( VibeWP_Edition::slug() ) ); ?></span></span>
				<button type="button" class="vibewp-badge vibewp-badge-plan vibewp-badge-plan--<?php echo esc_attr( $plan_slug ); ?>" id="vibewp-plan-badge" title="<?php echo esc_attr( $t( 'ui.planBadgeTitle' ) ); ?>"><?php echo esc_html( $plan_name ); ?></button>
			</div>
			<button class="vw-btn-new-chat" id="vibewp-new-chat-btn">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
				<?php echo esc_html( $t( 'ui.newChat' ) ); ?>
			</button>
			<div class="vw-search-box">
				<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
				<input type="search" class="vw-search-input" placeholder="<?php echo esc_attr( $t( 'ui.searchChats' ) ); ?>" id="vibewp-chat-search">
			</div>
			<div class="vw-chat-filters">
				<button class="vw-filter-btn vw-filter-btn--active" data-filter="all"><?php echo esc_html( $t( 'ui.filterAll' ) ); ?></button>
				<button class="vw-filter-btn" data-filter="favorites"><?php echo esc_html( $t( 'ui.filterFavorites' ) ); ?></button>
			</div>
		</div>

		<div class="vw-chatlist-body" id="vibewp-chatlist-body">
			<div class="vw-chatlist-group">
				<div class="vw-chatlist-group-label"><?php echo esc_html( $t( 'ui.today' ) ); ?></div>
				<ul class="vw-chat-list" id="vibewp-active-list"></ul>
			</div>
			<details class="vw-chatlist-group vw-chatlist-archived" open>
				<summary class="vw-chatlist-group-label"><?php echo esc_html( $t( 'ui.archive' ) ); ?> (<span id="vibewp-archive-count">0</span>)</summary>
				<ul class="vw-chat-list" id="vibewp-archived-list"></ul>
			</details>
		</div>

		<?php
		// Панель Usage есть только на шлюзовом транспорте: кредиты, дневные запросы и
		// шаги за прогон считает подписка. На BYOK (прямой ключ) их нет вовсе — как на
		// Enterprise: показывать закешированные цифры шлюза значит врать.
		?>

		<!-- Тарифный баланс: остаток кредитов подписки (subscription.creditsRemaining). -->
		<!-- T-9: показываем всегда, даже без подписки (Free тариф) -->
		<?php if ( VibeWP_Config::TRANSPORT_PROXY === $vibewp_transport_now ) : ?>
		<div class="vw-balance-card" id="vibewp-balance-panel">
			<div class="vw-balance-card-header">
				<span class="vw-balance-card-title"><?php echo esc_html( $t( 'ui.balanceTitle' ) ); ?></span>
				<button type="button" class="vw-balance-refresh" id="vibewp-balance-refresh" title="<?php echo esc_attr( $t( 'ui.gwRefreshBalance' ) ); ?>">
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
						<polyline points="23 4 23 10 17 10"></polyline>
						<polyline points="1 20 1 14 7 14"></polyline>
						<path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path>
					</svg>
				</button>
			</div>
			<div class="vw-balance-progress-row">
				<div class="vw-balance-progress">
					<?php
					$percent = min( 100, max( 0, ( $credits_remaining / $credits_total ) * 100 ) );
					?>
					<div class="vw-balance-progress-bar" style="width: <?php echo esc_attr( $percent ); ?>%;"></div>
				</div>
				<span class="vw-balance-percent" id="vibewp-balance-percent"><?php echo esc_html( number_format( $percent, 0 ) ); ?>%</span>
			</div>
			<div class="vw-balance-usage" id="vibewp-balance-value">
				<?php echo esc_html( $t( 'ui.balanceUsage', [ $credits_remaining, $credits_total ] ) ); ?>
			</div>
			<!-- п.73: дневные запросы считает шлюз, лимит — из его features. -->
			<?php if ( $is_free ) : ?>
			<div class="vw-balance-daily<?php echo $daily_over ? ' vw-balance-daily--over' : ''; ?>" id="vibewp-balance-daily"<?php if ( $daily_over ) : ?> title="<?php echo esc_attr( $t( 'svc.gw.daily_requests_exceeded' ) ); ?>"<?php endif; ?>>
				<span id="vibewp-daily-used"><?php echo esc_html( $daily_used ); ?></span><?php echo $daily_limit > 0 ? esc_html( ' / ' . $daily_limit ) : ''; ?> <?php echo esc_html( $t( 'ui.balanceDailyRequests' ) ); ?>
			</div>
			<?php endif; ?>
			<?php if ( 'enterprise' !== $vibewp_gateway['plan'] ) : ?>
			<button type="button" class="vw-balance-upgrade-btn" id="vibewp-balance-upgrade">
				<?php echo esc_html( $t( 'ui.balanceUpgrade' ) ); ?>
			</button>
			<?php endif; ?>
		</div>
		<?php endif; ?>

		<!-- П.1 (раунд 3): настройки слева (80%), (i) справа (20%). -->
		<div class="vw-chatlist-footer">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=vibecodewp-settings' ) ); ?>" class="vw-btn-settings-link">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M12 1v4M12 19v4M4.22 4.22l2.83 2.83M16.95 16.95l2.83 2.83M1 12h4M19 12h4M4.22 19.78l2.83-2.83M16.95 7.05l2.83-2.83"/></svg>
				<?php echo esc_html( $t( 'ui.navSettings' ) ); ?>
			</a>
			<a class="vw-chatlist-info-btn" href="<?php echo esc_url( admin_url( 'admin.php?page=vibecodewp-compat' ) ); ?>" title="<?php echo esc_attr( $t( 'settings.healthMenuTitle' ) ); ?>">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
			</a>
			<a class="vw-chatlist-info-btn" href="<?php echo esc_url( admin_url( 'admin.php?page=vibecodewp-faq' ) ); ?>" title="<?php echo esc_attr( $t( 'settings.helpMenuTitle' ) ); ?>">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>
			</a>
		</div>
	</aside>

	<!-- ===== Основная область: чат ===== -->
	<section class="vw-main">
		<!-- Предупреждение: транспорт LLM не настроен (текст зависит от direct/proxy) -->
		<div id="vibewp-warn" class="vw-warn-bar" style="display:none;">
			<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
			<span>⚠️ <?php echo esc_html( $t( $vibewp_warn_key ) ); ?></span>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=vibecodewp-settings&tab=subscription' ) ); ?>" class="vw-warn-bar-btn">
				<?php echo esc_html( $t( 'ui.warnActivate' ) ); ?>
			</a>
		</div>

		<?php
		// Ограничения хостинга: плашка только про то, что закрыл сам сервер (нет записи
		// в файлы, выключен exec/php), а не редакция: в Lite она не показывается вовсе.
		// Снимок берём из кэша, без проба — проб живёт на странице «Состояние системы»
		// и не должен замедлять открытие чата.
		$vibewp_env_limits = class_exists( 'VibeWP_EnvProbe' ) ? VibeWP_EnvProbe::hosting_limits() : array();
		?>
		<?php if ( $vibewp_env_limits ) : ?>
		<?php
		// Плашка закрыта по умолчанию и открывается скриптом: решение о показе
		// зависит от localStorage, а показывать её на кадр и тут же прятать — безобразие.
		// data-limits — набор ограничений на момент проба; по нему помним, что именно
		// пользователь уже скрыл.
		?>
		<div id="vibewp-env-warn" class="vw-warn-bar" role="status" style="display:none;" data-limits="<?php echo esc_attr( implode( ',', $vibewp_env_limits ) ); ?>">
			<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
			<span><?php echo esc_html( $t( 'ui.warnEnvLimited' ) ); ?></span>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=vibecodewp-compat' ) ); ?>" class="vw-warn-bar-btn">
				<?php echo esc_html( $t( 'settings.healthMenuTitle' ) ); ?>
			</a>
			<button type="button" class="vw-warn-bar-close" id="vibewp-env-warn-close" aria-label="<?php echo esc_attr( $t( 'ui.dismiss' ) ); ?>">&times;</button>
		</div>
		<?php endif; ?>

		<?php
		// Тарифная блокировка шлюза (README2.md §3.3): показываем причину и CTA, а не
		// сырую ошибку. JS заменяет содержимое, когда статус приходит с активации/чата.
		$vibewp_gw_block = $vibewp_gateway_block['message'] ?? '';
		?>
		<div id="vibewp-gw-banner" class="vw-gw-banner" style="display:none;" role="status">
			<span class="vw-gw-banner-text"><?php echo esc_html( $vibewp_gw_block ); ?></span>
			<a class="vw-gw-banner-cta vw-btn vw-btn--sm vw-btn--ghost" id="vibewp-gw-banner-link"
				href="<?php echo esc_url( admin_url( 'admin.php?page=vibecodewp-settings&tab=subscription' ) ); ?>">
				<?php echo esc_html( $t( 'ui.gwOpenSubscription' ) ); ?>
			</a>
			<button type="button" class="vw-gw-banner-close" id="vibewp-gw-banner-close" aria-label="<?php echo esc_attr( $t( 'ui.dismiss' ) ); ?>">&times;</button>
		</div>

		<?php
		// Два раздельных баннера: обновление (жёлтый) и кастомное сообщение оператора (зелёный).
		$vibewp_gw_alert       = (string) ( $vibewp_gateway['alert'] ?? '' );
		$vibewp_gw_update      = ! empty( $vibewp_gateway['updatePlugin'] );
		$vibewp_gw_update_url  = $vibewp_gw_update ? (string) ( $vibewp_gateway['updateUrl'] ?? '' ) : '';
		$vibewp_gw_latest_ver  = (string) ( $vibewp_gateway['latestVersion'] ?? '' );
		?>
		<?php if ( $vibewp_gw_update ) : ?>
		<div id="vibewp-gw-update" class="vw-gw-alert vw-gw-alert--update" role="status">
			<span class="vw-gw-alert-text"><?php
				if ( $vibewp_gw_latest_ver ) {
					/* translators: %s: new plugin version */
					echo esc_html( sprintf( $t( 'ui.gwUpdateAvailable' ), $vibewp_gw_latest_ver ) );
				} else {
					echo esc_html( $t( 'ui.gwUpdateAvailableNoVer' ) );
				}
			?></span>
			<?php if ( $vibewp_gw_update_url ) : ?>
			<a class="vw-gw-alert-cta vw-btn vw-btn--sm vw-btn--ghost" href="<?php echo esc_url( $vibewp_gw_update_url ); ?>" target="_blank" rel="noopener">
				<?php echo esc_html( $t( 'ui.gwUpdatePlugin' ) ); ?>
			</a>
			<?php endif; ?>
		</div>
		<?php endif; ?>
		<?php
		// Кастомный баннер оператора рисуется ВСЕГДА, даже если на момент отрисовки
		// текста ещё не было: текст приходит с шлюза и обновляется опросом уже в
		// открытой странице. Раньше бокс создавался только сервером и только при
		// непустом тексте, поэтому баннер, выпущенный оператором после загрузки
		// страницы, не появлялся до полной перезагрузки.
		// Атрибут hidden здесь бесполезен: у .vw-gw-alert задано display:flex, и
		// правило класса перебивает [hidden] — скрываем инлайновым style.
		?>
		<div id="vibewp-gw-alert" class="vw-gw-alert vw-gw-alert--custom" role="status"<?php echo '' === $vibewp_gw_alert ? ' style="display:none"' : ''; ?>>
			<span class="vw-gw-alert-text"><?php echo esc_html( $vibewp_gw_alert ); ?></span>
			<button type="button" class="vw-gw-alert-close" id="vibewp-gw-alert-close" aria-label="<?php echo esc_attr( $t( 'ui.dismiss' ) ); ?>">&times;</button>
		</div>

		<header class="vw-chat-head">
			<div class="vw-chat-head-left">
				<div class="vw-chat-head-breadcrumb">
					<span class="vw-breadcrumb-agent">WP Agent<span class="vw-agent-edition"><?php echo esc_html( strtoupper( VibeWP_Edition::slug() ) ); ?></span></span>
					<span class="vw-breadcrumb-sep">·</span>
					<span class="vw-breadcrumb-project"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></span>
				</div>
				<div class="vw-chat-title" id="vibewp-chat-title"><?php echo esc_html( $t( 'ui.selectChat' ) ); ?></div>
			</div>
			<div class="vw-chat-head-right">
				<div class="vw-agent-badge">
					<div class="vw-agent-avatar vw-agent-avatar--wp">
						<svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-1 17.93c-3.95-.49-7-3.85-7-7.93 0-.62.08-1.21.21-1.79L9 15v1c0 1.1.9 2 2 2v1.93zm6.9-2.54c-.26-.81-1-1.39-1.9-1.39h-1v-3c0-.55-.45-1-1-1H8v-2h2c.55 0 1-.45 1-1V7h2c1.1 0 2-.9 2-2v-.41c2.93 1.19 5 4.06 5 7.41 0 2.08-.8 3.97-2.1 5.39z"/></svg>
					</div>
					<span class="vw-agent-name">WP Agent<span class="vw-agent-edition"><?php echo esc_html( strtoupper( VibeWP_Edition::slug() ) ); ?></span></span>
					<span class="vw-agent-status-dot" title=""></span>
				</div>
				<div class="vw-chat-actions">
					<button class="vw-btn-icon" id="vibewp-btn-rename" disabled title="<?php echo esc_attr( $t( 'ui.renameBtn' ) ); ?>">
						<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4z"/></svg>
					</button>
					<button class="vw-btn-icon vw-btn-icon--star" id="vibewp-btn-favorite" disabled title="<?php echo esc_attr( $t( 'ui.favBtn' ) ); ?>">
						<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
					</button>
					<button class="vw-btn-icon" id="vibewp-btn-archive" disabled title="<?php echo esc_attr( $t( 'ui.archiveBtn' ) ); ?>">
						<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5"/><line x1="10" y1="12" x2="14" y2="12"/></svg>
					</button>
					<button class="vw-btn-icon" id="vibewp-btn-restore" style="display:none" title="<?php echo esc_attr( $t( 'ui.restoreBtn' ) ); ?>">
						<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/></svg>
					</button>
					<button class="vw-btn-icon vw-btn-icon--danger" id="vibewp-btn-delete" disabled title="<?php echo esc_attr( $t( 'ui.deleteBtn' ) ); ?>">
						<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
					</button>
				</div>
			</div>
		</header>

		<div class="vw-messages-wrap">
			<div class="vw-chat-watermark" id="vibewp-chat-watermark" aria-hidden="true"></div>
			<div class="vw-messages" id="vibewp-messages">
				<div class="vw-empty-state">
					<div class="vw-empty-icon">
						<svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
					</div>
					<p class="vw-empty-title"><?php echo esc_html( $t( 'ui.empty' ) ); ?></p>
					<p class="vw-empty-hint"><em><?php echo esc_html( $t( 'ui.emptyExample' ) ); ?></em></p>
				</div>
			</div>
		</div>

		<!-- Баннер безопасной остановки -->
		<div class="vw-stop-banner" id="vibewp-stop-banner" hidden>
			<div class="vw-stop-banner-text">
				<strong><?php echo esc_html( $t( 'ui.stopBrokenTitle' ) ); ?></strong>
				<span><?php echo esc_html( $t( 'ui.stopBrokenBody' ) ); ?></span>
			</div>
			<div class="vw-stop-banner-actions">
				<button type="button" class="vw-btn vw-btn--primary" id="vibewp-stop-rollback"><?php echo esc_html( $t( 'ui.rollbackRun' ) ); ?></button>
				<button type="button" class="vw-btn" id="vibewp-stop-dismiss"><?php echo esc_html( $t( 'ui.dismiss' ) ); ?></button>
			</div>
		</div>

		<!-- Очередь сообщений -->
		<div class="vw-queue" id="vibewp-queue" hidden></div>

		<!-- Композер -->
		<form class="vw-composer" id="vibewp-composer">
			<!-- П.7: скрепка переехала внутрь поля ввода (слева внизу, без обводки). -->
			<div class="vw-composer-inputwrap">
				<textarea
					id="vibewp-input"
					class="vw-composer-input"
					rows="2"
					placeholder="<?php echo esc_attr( $t( 'ui.inputPlaceholder' ) ); ?>"></textarea>
				<button type="button" class="vw-btn-attach-inline<?php echo $vw_feature_lock ? ' vw-ctrl--locked' : ''; ?>" id="vibewp-btn-attach" title="<?php echo esc_attr( $vw_feature_lock ? $t( 'ui.featureLocked' ) : $t( 'ui.attachFile' ) ); ?>"<?php echo $vw_feature_lock ? ' data-locked="1" aria-disabled="true"' : ''; ?>>
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>
				</button>
				<input type="file" id="vibewp-file-input" style="display:none;" accept="image/*,.txt,.csv,.json,.xml,.md" <?php echo $vw_feature_lock ? 'disabled' : ''; ?>>
			</div>
			<div class="vw-composer-bar">
				<div class="vw-composer-controls">
					<?php
					// Режимы работы LLM: fast/auto/deep (gateway-spec.md). Сегмент-
					// переключатель в левом краю бара (п.7); недоступный тарифу режим
					// приглушён и по клику открывает модалку тарифов. Deep закрыт на
					// Free/без подписки — на тех же условиях, что Контекст/Песочница/План.
					$vibewp_modes = [
						'fast' => [ 'name' => 'Fast', 'label' => 'Fast Mode', 'desc' => 'ui.modeFastDesc' ],
						'auto' => [ 'name' => 'Auto', 'label' => 'Auto Mode', 'desc' => 'ui.modeAutoDesc' ],
						'deep' => [ 'name' => 'Deep', 'label' => 'Deep Mode', 'desc' => 'ui.modeDeepDesc' ],
					];
					$vibewp_current_mode = VibeWP_Config::mode();
					if ( ! isset( $vibewp_modes[ $vibewp_current_mode ] ) ) {
						$vibewp_current_mode = 'auto';
					}
					// Сохранённый Deep на Free рендерим как Auto — JS (restrictGwModes)
					// переключит режим в опции и сохранит.
					if ( $vw_feature_lock && 'deep' === $vibewp_current_mode ) {
						$vibewp_current_mode = 'auto';
					}
					?>
					<!-- п.7 (раунд 3): сегмент-переключатель; v0.10.35: при BYOK (direct) скрыт — пользователь выбрал конкретную модель -->
					<?php if ( VibeWP_Config::TRANSPORT_PROXY === $vibewp_transport_now ) : ?>
					<div class="vw-mode-seg" id="vibewp-mode-wrap" role="group" aria-label="<?php echo esc_attr( $t( 'ui.modeChoose' ) ); ?>">
						<?php foreach ( $vibewp_modes as $vibewp_mode => $vibewp_mode_info ) :
							// П.8: шлюзовый гейт + собственный запрет Deep на Free (шлюз может
							// ещё не вырезать deep из modes для бесплатных).
							$mode_allowed = VibeWP_Gateway::is_mode_allowed( $vibewp_mode )
								&& ! ( $vw_feature_lock && 'deep' === $vibewp_mode );
							$is_active    = ( $vibewp_mode === $vibewp_current_mode );
						?>
						<button type="button" class="vw-mode-option vw-mode-seg-btn<?php echo $mode_allowed ? '' : ' vw-agent-option--locked'; ?><?php echo $is_active ? ' active' : ''; ?>" data-mode="<?php echo esc_attr( (string) $vibewp_mode ); ?>" data-label="<?php echo esc_attr( (string) $vibewp_mode_info['label'] ); ?>" data-desc="<?php echo esc_attr( $t( $vibewp_mode_info['desc'] ) ); ?>" title="<?php echo esc_attr( $t( $vibewp_mode_info['desc'] ) ); ?>"<?php echo $mode_allowed ? '' : ' data-locked="1"'; ?>><?php echo esc_html( (string) $vibewp_mode_info['name'] ); ?></button>
						<?php endforeach; ?>
					</div>
					<?php else : ?>
					<!-- BYOK: показываем имя выбранной модели вместо переключателя режимов -->
					<div class="vw-composer-model" id="vibewp-mode-wrap">
						<button type="button" class="vw-mode-btn" id="vibewp-mode-btn" title="<?php echo esc_attr( VibeWP_Config::model() ); ?>" disabled>
							<span class="vw-mode-label" id="vibewp-mode-label"><?php echo esc_html( VibeWP_Config::model() ); ?></span>
						</button>
					</div>
					<?php endif; ?>
				</div>
				<div class="vw-composer-actions">
					<div class="vw-composer-context-toggle vw-composer-lockable<?php echo $vw_feature_lock ? ' vw-composer-lockable--locked' : ''; ?>" title="<?php echo esc_attr( $vw_feature_lock ? $t( 'ui.featureLocked' ) : $t( 'ui.contextModeTitle' ) ); ?>"<?php echo $vw_feature_lock ? ' data-locked="1"' : ''; ?>>
						<label class="vw-toggle">
							<input type="checkbox" id="vibewp-context-toggle" checked <?php echo $vw_feature_lock ? 'disabled' : ''; ?>>
							<span class="vw-toggle-slider"></span>
							<span class="vw-toggle-label"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/></svg><?php echo esc_html( $t( 'ui.contextMode' ) ); ?></span>
						</label>
					</div>
					<!-- Песочница (в Lite — «Предпросмотр»): общая, флаг per-chat — работаем в бою или в изоляции -->
					<div class="vw-composer-sandbox-toggle vw-composer-lockable<?php echo $vw_feature_lock ? ' vw-composer-lockable--locked' : ''; ?>" title="<?php echo esc_attr( $vw_feature_lock ? $t( 'ui.featureLocked' ) : $vw_sbx_title ); ?>"<?php echo $vw_feature_lock ? ' data-locked="1"' : ''; ?>>
						<label class="vw-toggle">
							<input type="checkbox" id="vibewp-sandbox-toggle" <?php echo $vw_feature_lock ? 'disabled' : ''; ?>>
							<span class="vw-toggle-slider"></span>
							<span class="vw-toggle-label"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg><?php echo esc_html( $vw_sbx_label ); ?></span>
						</label>
					</div>
					<!-- Режим «План»: сначала этапы, правки — после утверждения (п.23) -->
					<div class="vw-composer-plan-toggle vw-composer-lockable<?php echo $vw_feature_lock ? ' vw-composer-lockable--locked' : ''; ?>" title="<?php echo esc_attr( $vw_feature_lock ? $t( 'ui.featureLocked' ) : $t( 'ui.planModeTitle' ) ); ?>"<?php echo $vw_feature_lock ? ' data-locked="1"' : ''; ?>>
						<label class="vw-toggle">
							<input type="checkbox" id="vibewp-plan-toggle" <?php echo $vw_feature_lock ? 'disabled' : ''; ?>>
							<span class="vw-toggle-slider"></span>
							<span class="vw-toggle-label"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1" ry="1"/><path d="M9 12h6M9 16h6"/></svg><?php echo esc_html( $t( 'ui.planMode' ) ); ?></span>
						</label>
					</div>
					<!-- Селектор типа задачи (агента) -->
					<!-- <div class="vw-composer-agent-wrap">
						<button type="button" class="vw-composer-agent-btn" id="vibewp-agent-select-btn" title="Выбрать агента">
							<img class="vw-agent-icon-img" src="" alt="" width="16" height="16">
							<span class="vw-agent-name-text">Agent Auto</span>
							<svg class="vw-agent-chevron" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="6 9 12 15 18 9"/></svg>
						</button>
						<div class="vw-agent-dropdown" id="vibewp-agent-dropdown" hidden>
							<?php foreach ( VibeWP_Config::task_types() as $slug => $info ) :
								$is_allowed = VibeWP_Gateway::is_agent_allowed( $slug );
								$locked_class = $is_allowed ? '' : ' vw-agent-option--locked';
							?>
							<button type="button" class="vw-agent-option<?php echo esc_attr( $locked_class ); ?>" data-type="<?php echo esc_attr( $slug ); ?>" <?php echo $is_allowed ? '' : 'data-locked="1"'; ?>>
								<img class="vw-agent-option-icon" src="<?php echo esc_url( VIBECODEWP_PLUGIN_URL . 'assets/images/' . $info['icon'] ); ?>" alt="" width="24" height="24">
								<div class="vw-agent-option-info">
									<span class="vw-agent-option-name"><?php echo esc_html( $info['name'] ); ?></span>
									<span class="vw-agent-option-desc"><?php echo esc_html( VibeWP_I18n::t( $info['desc'] ) ); ?></span>
								</div>
								<?php if ( ! $is_allowed ) : ?>
								<svg class="vw-agent-lock-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
								<?php endif; ?>
							</button>
							<?php endforeach; ?>
						</div>
					</div> -->
					<div class="vw-composer-buttons">
						<button type="button" class="vw-btn vw-btn--stop" id="vibewp-btn-stop" style="display:none;"><?php echo esc_html( $t( 'ui.stopSoft' ) ); ?></button>
						<button type="submit" class="vw-btn vw-btn--send" id="vibewp-send">
							<span class="vw-send-label" id="vibewp-send-label"><?php echo esc_html( $t( 'ui.send' ) ); ?></span>
							<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
						</button>
					</div>
				</div>
			</div>
			<!-- AT-7: виджет авто-рекомендации агента (показывается только при выбранном Auto) -->
			<div class="vw-agent-recommend" id="vibewp-agent-recommend" hidden></div>
		</form>
	</section>

	<!-- ===== Правая панель: контекст ===== -->
	<aside class="vw-context-panel">
		<!-- П.4 (раунд 3): Sandbox и «Откат действий» — пара компактных карточек
		     в один ряд, в правом верхнем углу (над «Активным агентом»). -->
		<div class="vw-context-section">
			<div class="vw-panel-cards">
				<button type="button" class="vw-sandbox-card" id="vibewp-btn-sandbox" title="<?php echo esc_attr( $vw_sbx_title ); ?>">
					<span class="vw-sandbox-icon">
						<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.27 6.96 12 12.01 20.73 6.96"/><line x1="12" y1="22.08" x2="12" y2="12"/></svg>
					</span>
					<span class="vw-sandbox-info">
												<span class="vw-sandbox-name"><?php echo esc_html( $vw_sbx_label ); ?></span>
					</span>
				</button>
				<button type="button" class="vw-btn-files" id="vibewp-btn-files" disabled title="<?php echo esc_attr( $t( 'ui.rollbackActionsTitle' ) ); ?>">
					<span class="vw-btn-files-icon">
						<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 1 0 2.13-9.36L1 10"/></svg>
					</span>
					<span class="vw-btn-files-info">
						<span class="vw-btn-files-label"><?php echo esc_html( $t( 'ui.rollbackActions' ) ); ?></span>
						<span class="vw-btn-files-count" id="vibewp-files-count" hidden>0</span>
					</span>
				</button>
			</div>
		</div>

		<div class="vw-context-section">
			<div class="vw-context-label"><?php echo esc_html( $t( 'ui.activeAgent' ) ); ?></div>
			<div class="vw-context-agent-card vw-agent-card-clickable" id="vw-context-agent-card">
				<img class="vw-context-agent-img" src="<?php echo esc_url( VIBECODEWP_PLUGIN_URL . 'assets/images/Auto.png' ); ?>" alt="" width="40" height="40">
				<div class="vw-context-agent-info">
					<div class="vw-context-agent-name" id="vw-context-agent-name">Auto Agent</div>
					<div class="vw-context-agent-desc" id="vw-context-agent-desc"><?php echo esc_html( VibeWP_I18n::t( 'auto.taskDesc' ) ); ?></div>
				</div>
				<svg class="vw-agent-card-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="6 9 12 15 18 9"/></svg>
			</div>
			<!-- Дропдаун агентов для правой панели -->
			<div class="vw-agent-dropdown vw-agent-dropdown--panel" id="vibewp-panel-agent-dropdown" hidden>
				<?php foreach ( VibeWP_Config::task_types() as $slug => $info ) :
					$is_allowed = VibeWP_Gateway::is_agent_allowed( $slug );
					$locked_class = $is_allowed ? '' : ' vw-agent-option--locked';
				?>
				<button type="button" class="vw-agent-option<?php echo esc_attr( $locked_class ); ?>" data-type="<?php echo esc_attr( $slug ); ?>" <?php echo $is_allowed ? '' : 'data-locked="1"'; ?>>
					<img class="vw-agent-option-icon" src="<?php echo esc_url( VIBECODEWP_PLUGIN_URL . 'assets/images/' . $info['icon'] ); ?>" alt="" width="24" height="24">
					<div class="vw-agent-option-info">
						<span class="vw-agent-option-name"><?php echo esc_html( $info['name'] ); ?></span>
						<span class="vw-agent-option-desc"><?php echo esc_html( VibeWP_I18n::t( $info['desc'] ) ); ?></span>
					</div>
					<?php if ( ! $is_allowed ) : ?>
					<svg class="vw-agent-lock-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
					<?php endif; ?>
				</button>
				<?php endforeach; ?>
			</div>
		</div>

		<div class="vw-context-divider"></div>

		<!-- Панель плана скрыта по умолчанию: показывается renderPlan() только при наличии этапов. -->
		<div class="vw-context-section" id="vibewp-plan-panel" hidden>
			<div class="vw-context-label vw-plan-label">
				<span><?php echo esc_html( $t( 'ui.planTitle' ) ); ?></span>
				<span class="vw-plan-progress" id="vibewp-plan-progress"></span>
				<button type="button" class="vw-plan-clear" id="vibewp-plan-clear" title="<?php echo esc_attr( $t( 'ui.planCancel' ) ); ?>">
					<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
				</button>
			</div>
			<div class="vw-plan-hint" id="vibewp-plan-hint" hidden><?php echo esc_html( $t( 'ui.planAwaiting' ) ); ?></div>
			<!-- Автовыполнение: прогонять этапы непрерывно, без пауз между ними -->
			<div class="vw-plan-auto" id="vibewp-plan-auto-wrap" hidden title="<?php echo esc_attr( $t( 'ui.planAutoExecuteTitle' ) ); ?>">
				<label class="vw-toggle">
					<input type="checkbox" id="vibewp-plan-auto-toggle">
					<span class="vw-toggle-slider"></span>
					<span class="vw-toggle-label"><?php echo esc_html( $t( 'ui.planAutoExecute' ) ); ?></span>
				</label>
			</div>
			<ol class="vibewp-plan-list" id="vibewp-plan-list"></ol>
			<div class="vw-plan-actions" id="vibewp-plan-actions" hidden>
				<button type="button" class="vw-btn vw-btn--sm vw-btn--send" id="vibewp-btn-plan-approve"><?php echo esc_html( $t( 'ui.planApprove' ) ); ?></button>
				<button type="button" class="vw-btn vw-btn--sm vw-btn--ghost" id="vibewp-btn-plan-edit"><?php echo esc_html( $t( 'ui.planEdit' ) ); ?></button>
			</div>
			<!-- Ручная правка плана (п.23): выполненные этапы не редактируются -->
			<div class="vw-plan-editor" id="vibewp-plan-editor" hidden>
				<div class="vw-plan-editor-tasks" id="vibewp-plan-editor-tasks"></div>
				<div class="vw-plan-editor-bar">
					<button type="button" class="vw-btn vw-btn--sm vw-btn--ghost" id="vibewp-btn-plan-add"><?php echo esc_html( $t( 'ui.planAddTask' ) ); ?></button>
					<span class="vw-plan-editor-spacer"></span>
					<button type="button" class="vw-btn vw-btn--sm vw-btn--ghost" id="vibewp-btn-plan-cancel"><?php echo esc_html( $t( 'ui.cancel' ) ); ?></button>
					<button type="button" class="vw-btn vw-btn--sm vw-btn--send" id="vibewp-btn-plan-save"><?php echo esc_html( $t( 'ui.planSave' ) ); ?></button>
				</div>
			</div>
		</div>

		<div class="vw-context-divider" id="vibewp-plan-divider" hidden></div>

		<!-- «Режимы/модели в чате» удалены по запросу пользователя: пункт не информативен. -->

		<div class="vw-context-divider" id="vibewp-credits-divider" style="display:none"></div>

		<div class="vw-context-section" id="vibewp-credits-panel" style="display:none">
			<div class="vw-context-label"><?php echo esc_html( $t( 'ui.chatCredits' ) ); ?></div>
			<div class="vw-context-credits" id="vibewp-credits-total">
				<span class="vw-context-credits-empty">—</span>
			</div>
		</div>

		<div class="vw-context-section" <?php echo $vw_feature_lock ? 'hidden' : ''; ?>>
			<div class="vw-context-label"><?php echo esc_html( $t( 'ui.projectContext' ) ); ?></div>
			<div class="vw-context-project">
				<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/></svg>
				<span><?php echo esc_html( get_bloginfo( 'name' ) ); ?></span>
			</div>
			<div class="vw-context-path"><?php echo esc_html( function_exists( 'vibewp_wp_root' ) ? vibewp_wp_root() : ABSPATH ); ?></div>
		</div>

		<!-- Related files: скрыто, пока нет файлов; показывает refreshContextFiles(). -->
		<div class="vw-context-divider" id="vibewp-related-divider" style="display:none" <?php echo $vw_feature_lock ? 'hidden' : ''; ?>></div>

		<div class="vw-context-section" id="vibewp-related-section" style="display:none" <?php echo $vw_feature_lock ? 'hidden' : ''; ?>>
			<div class="vw-context-label"><?php echo esc_html( $t( 'ui.relatedFiles' ) ); ?></div>
			<ul class="vw-context-files" id="vibewp-context-files"></ul>
			<div class="vw-context-empty" id="vibewp-context-empty"><?php echo esc_html( $t( 'ui.noRelatedFiles' ) ); ?></div>
		</div>

		<!-- Быстрые действия — скрыто, неактуально -->
		<div class="vw-context-section" style="display:none">
			<div class="vw-context-label"><?php echo esc_html( $t( 'ui.quickActions' ) ); ?></div>
			<div class="vw-quick-actions">
				<button class="vw-quick-action">
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
					<?php echo esc_html( $t( 'ui.explainCode' ) ); ?>
				</button>
				<button class="vw-quick-action">
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
					<?php echo esc_html( $t( 'ui.improve' ) ); ?>
				</button>
				<button class="vw-quick-action">
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
					<?php echo esc_html( $t( 'ui.addComment' ) ); ?>
				</button>
				<button class="vw-quick-action">
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg>
					<?php echo esc_html( $t( 'ui.createTests' ) ); ?>
				</button>
				<button class="vw-quick-action">
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
					<?php echo esc_html( $t( 'ui.findErrors' ) ); ?>
				</button>
			</div>
		</div>
	</aside>

	<!-- ===== Модалка файлов ===== -->
	<div class="vw-modal" id="vibewp-files-modal" style="display:none;">
		<div class="vw-modal-card">
			<header class="vw-modal-header">
				<h2><?php echo esc_html( $t( 'ui.filesModalTitle' ) ); ?></h2>
				<button class="vw-modal-close" id="vibewp-files-close">×</button>
			</header>
			<div class="vw-modal-toolbar">
				<button class="vw-btn" id="vibewp-rollback-all"><span aria-hidden="true">↩</span> <?php echo esc_html( $t( 'ui.rollbackAll' ) ); ?></button>
				<span class="vw-toolbar-hint"><?php echo esc_html( $t( 'ui.rollbackAllHint' ) ); ?></span>
			</div>
			<div class="vw-modal-body">
				<table class="vw-table" id="vibewp-files-table">
					<thead>
						<tr><th><?php echo esc_html( $t( 'ui.colFile' ) ); ?></th><th><?php echo esc_html( $t( 'ui.colAction' ) ); ?></th><th><?php echo esc_html( $t( 'ui.colDate' ) ); ?></th><th></th></tr>
					</thead>
					<tbody></tbody>
				</table>
			</div>
		</div>
	</div>

	<!-- ===== Модалка подтверждения серой зоны ===== -->
	<div class="vw-modal" id="vibewp-gray-modal" style="display:none;">
		<div class="vw-modal-card vw-modal-gray">
			<header class="vw-modal-header">
				<h2>⚠️ <?php echo esc_html( $t( 'ui.grayTitle' ) ); ?></h2>
				<button class="vw-modal-close" id="vibewp-gray-close">×</button>
			</header>
			<div class="vw-modal-body">
				<p class="vw-gray-lead"><?php echo esc_html( $t( 'ui.grayLead' ) ); ?></p>
				<div class="vw-gray-risk" id="vibewp-gray-risk"></div>
				<p class="vw-gray-question"><?php echo esc_html( $t( 'ui.grayQuestion' ) ); ?></p>
			</div>
			<footer class="vw-modal-footer">
				<button class="vw-btn" id="vibewp-gray-decline"><?php echo esc_html( $t( 'ui.cancel' ) ); ?></button>
				<button class="vw-btn vw-btn--primary" id="vibewp-gray-accept"><?php echo esc_html( $t( 'ui.grayAccept' ) ); ?></button>
			</footer>
		</div>
	</div>
</div>
