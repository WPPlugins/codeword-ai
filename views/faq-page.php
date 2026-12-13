<?php
/**
 * VibeWP — страница «Справка»: FAQ, примеры, видео, помощь.
 * Информационная страница без формы сохранения.
 * Тексты — через VibeWP_I18n::t() (ключи faq.*), юридические документы —
 * отдельные ru/en-шаблоны в views/legal/.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$vibewp_theme = VibeWP_I18n::theme();
$vibewp_dir   = VibeWP_I18n::dir();
$vibewp_rtl   = VibeWP_I18n::is_rtl();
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
		<h2 class="vw-settings-subtitle"><?php echo esc_html( VibeWP_I18n::t( 'faq.subtitle' ) ); ?></h2>

		<!-- Вкладки -->
		<div class="vw-settings-tabs">
			<button type="button" class="vw-tab-btn vw-tab-btn--active" data-tab="faq"><?php echo esc_html( VibeWP_I18n::t( 'faq.tabFaq' ) ); ?></button>
			<button type="button" class="vw-tab-btn" data-tab="help"><?php echo esc_html( VibeWP_I18n::t( 'faq.tabHelp' ) ); ?></button>
			<button type="button" class="vw-tab-btn" data-tab="examples"><?php echo esc_html( VibeWP_I18n::t( 'faq.tabExamples' ) ); ?></button>
			<button type="button" class="vw-tab-btn" data-tab="video"><?php echo esc_html( VibeWP_I18n::t( 'faq.tabVideo' ) ); ?></button>
			<button type="button" class="vw-tab-btn" data-tab="legal"><?php echo esc_html( VibeWP_I18n::t( 'faq.tabLegal' ) ); ?></button>
		</div>

		<!-- FAQ -->
		<div class="vw-tab-content vw-tab-content--active" data-tab="faq">
			<div class="vw-accordion">
				<div class="vw-accordion-item vw-accordion-item--open">
					<button type="button" class="vw-accordion-head">
						<span><?php echo esc_html( VibeWP_I18n::t( 'faq.whatTitle' ) ); ?></span>
						<svg class="vw-accordion-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
					</button>
					<div class="vw-accordion-body"><div class="vw-accordion-inner">
						<p class="vw-faq-text"><?php echo esc_html( VibeWP_I18n::t( 'faq.whatText' ) ); ?></p>
					</div></div>
				</div>
				<div class="vw-accordion-item">
					<button type="button" class="vw-accordion-head">
						<span><?php echo esc_html( VibeWP_I18n::t( 'faq.agentsTitle' ) ); ?></span>
						<svg class="vw-accordion-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
					</button>
					<div class="vw-accordion-body"><div class="vw-accordion-inner">
						<div class="vw-faq-agents">
							<?php
							$vibewp_agents = [
								'Auto'    => 'faq.agentAutoDesc',
								'Dev'     => 'faq.agentDevDesc',
								'Design'  => 'faq.agentDesignDesc',
								'WP'      => 'faq.agentWpDesc',
								'SEO'     => 'faq.agentSeoDesc',
								'Content' => 'faq.agentContentDesc',
								'Debug'   => 'faq.agentDebugDesc',
							];
							foreach ( $vibewp_agents as $vibewp_agent_name => $vibewp_agent_key ) : ?>
							<div class="vw-faq-agent">
								<strong><?php echo esc_html( $vibewp_agent_name ); ?></strong> — <?php echo esc_html( VibeWP_I18n::t( $vibewp_agent_key ) ); ?>
							</div>
							<?php endforeach; ?>
						</div>
					</div></div>
				</div>
				<div class="vw-accordion-item">
					<button type="button" class="vw-accordion-head">
						<span><?php echo esc_html( VibeWP_I18n::t( 'faq.modesTitle' ) ); ?></span>
						<svg class="vw-accordion-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
					</button>
					<div class="vw-accordion-body"><div class="vw-accordion-inner">
						<p class="vw-faq-text"><?php echo esc_html( VibeWP_I18n::t( 'faq.modesText' ) ); ?></p>
					</div></div>
				</div>
				<div class="vw-accordion-item">
					<button type="button" class="vw-accordion-head">
						<span><?php echo esc_html( VibeWP_I18n::t( 'faq.planTitle' ) ); ?></span>
						<svg class="vw-accordion-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
					</button>
					<div class="vw-accordion-body"><div class="vw-accordion-inner">
						<p class="vw-faq-text"><?php echo esc_html( VibeWP_I18n::t( 'faq.planText' ) ); ?></p>
					</div></div>
				</div>
				<div class="vw-accordion-item">
					<button type="button" class="vw-accordion-head">
						<span><?php echo esc_html( VibeWP_I18n::t( 'faq.contextTitle' ) ); ?></span>
						<svg class="vw-accordion-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
					</button>
					<div class="vw-accordion-body"><div class="vw-accordion-inner">
						<p class="vw-faq-text"><?php echo esc_html( VibeWP_I18n::t( 'faq.contextText' ) ); ?></p>
					</div></div>
				</div>
				<div class="vw-accordion-item">
					<button type="button" class="vw-accordion-head">
						<span><?php echo esc_html( VibeWP_I18n::t( 'faq.sandboxTitle' ) ); ?></span>
						<svg class="vw-accordion-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
					</button>
					<div class="vw-accordion-body"><div class="vw-accordion-inner">
						<p class="vw-faq-text"><?php echo esc_html( VibeWP_I18n::t( 'faq.sandboxText' ) ); ?></p>
					</div></div>
				</div>
				<div class="vw-accordion-item">
					<button type="button" class="vw-accordion-head">
						<span><?php echo esc_html( VibeWP_I18n::t( 'faq.rollbackTitle' ) ); ?></span>
						<svg class="vw-accordion-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
					</button>
					<div class="vw-accordion-body"><div class="vw-accordion-inner">
						<p class="vw-faq-text"><?php echo esc_html( VibeWP_I18n::t( 'faq.rollbackText' ) ); ?></p>
					</div></div>
				</div>
				<div class="vw-accordion-item">
					<button type="button" class="vw-accordion-head">
						<span><?php echo esc_html( VibeWP_I18n::t( 'faq.subscriptionTitle' ) ); ?></span>
						<svg class="vw-accordion-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
					</button>
					<div class="vw-accordion-body"><div class="vw-accordion-inner">
						<p class="vw-faq-text"><?php echo esc_html( VibeWP_I18n::t( 'faq.subscriptionText' ) ); ?></p>
					</div></div>
				</div>
				<div class="vw-accordion-item">
					<button type="button" class="vw-accordion-head">
						<span><?php echo esc_html( VibeWP_I18n::t( 'faq.modelsTitle' ) ); ?></span>
						<svg class="vw-accordion-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
					</button>
					<div class="vw-accordion-body"><div class="vw-accordion-inner">
						<p class="vw-faq-text"><?php echo esc_html( VibeWP_I18n::t( 'faq.modelsText' ) ); ?></p>
					</div></div>
				</div>
			</div>
		</div>

		<!-- Помощь -->
		<div class="vw-tab-content" data-tab="help">
			<?php
			// Ссылки подставляются в словарь — разметка своя, kses безопасен.
			$vibewp_settings_link = '<a href="' . esc_url( admin_url( 'admin.php?page=vibecodewp-settings' ) ) . '">' . esc_html( VibeWP_I18n::t( 'faq.helpSettingsLink' ) ) . '</a>';
			$vibewp_context_link  = '<a href="' . esc_url( admin_url( 'admin.php?page=vibecodewp-settings&tab=context' ) ) . '">' . esc_html( VibeWP_I18n::t( 'faq.helpContextLink' ) ) . '</a>';
			$vibewp_state_link    = '<a href="' . esc_url( admin_url( 'admin.php?page=vibecodewp-compat' ) ) . '">' . esc_html( VibeWP_I18n::t( 'faq.helpStateLink' ) ) . '</a>';
			$vibewp_tg_link       = '<a href="https://t.me/artpaschenko" target="_blank" rel="noopener">@artpaschenko</a>';
			$vibewp_email_link    = '<a href="mailto:vibecodewp@gmail.com">vibecodewp@gmail.com</a>';

			// Группы раздела «Помощь»: [ ключ заголовка группы, [ статьи ] ],
			// статья — [ ключ заголовка, ключ текста, подстановки для %s ].
			$vibewp_help_groups = [
				[
					'faq.helpGroupProblems',
					[
						[ 'faq.helpSendTitle',  'faq.helpSendText',  [ $vibewp_settings_link ] ],
						[ 'faq.helpFilesTitle', 'faq.helpFilesText', [ $vibewp_context_link ] ],
						[ 'faq.helpStuckTitle', 'faq.helpStuckText', [] ],
						[ 'faq.helpSlowTitle',  'faq.helpSlowText',  [] ],
						[ 'faq.helpRefuseTitle','faq.helpRefuseText',[] ],
						[ 'faq.helpBrokenTitle','faq.helpBrokenText',[] ],
						[ 'faq.helpLoopTitle',  'faq.helpLoopText',  [] ],
						[ 'faq.helpAbortTitle', 'faq.helpAbortText', [] ],
						[ 'faq.helpQuotaTitle', 'faq.helpQuotaText', [] ],
					],
				],
				[
					'faq.helpGroupUsage',
					[
						[ 'faq.helpTaskTitle',   'faq.helpTaskText',   [] ],
						[ 'faq.helpPlanTitle',   'faq.helpPlanText',   [] ],
						[ 'faq.helpVerifyTitle', 'faq.helpVerifyText', [] ],
						[ 'faq.helpUndoTitle',   'faq.helpUndoText',   [] ],
						[ 'faq.helpAttachTitle', 'faq.helpAttachText', [] ],
					],
				],
				[
					'faq.helpGroupLimits',
					[
						[ 'faq.helpCanTitle',  'faq.helpCanText',  [] ],
						[ 'faq.helpFeedTitle', 'faq.helpFeedText', [] ],
					],
				],
				[
					'faq.helpGroupService',
					[
						[ 'faq.helpStateTitle',   'faq.helpStateText',   [ $vibewp_state_link ] ],
						[ 'faq.helpContactTitle', 'faq.helpContactText', [ $vibewp_tg_link, $vibewp_email_link ] ],
					],
				],
			];
			?>
			<?php foreach ( $vibewp_help_groups as $vibewp_group_index => $vibewp_group ) : ?>
			<div class="vw-faq-group">
				<h3 class="vw-faq-group-title"><?php echo esc_html( VibeWP_I18n::t( $vibewp_group[0] ) ); ?></h3>
				<div class="vw-accordion">
					<?php foreach ( $vibewp_group[1] as $vibewp_item_index => $vibewp_item ) : ?>
					<div class="vw-accordion-item<?php echo ( 0 === $vibewp_group_index && 0 === $vibewp_item_index ) ? ' vw-accordion-item--open' : ''; ?>">
						<button type="button" class="vw-accordion-head">
							<span><?php echo esc_html( VibeWP_I18n::t( $vibewp_item[0] ) ); ?></span>
							<svg class="vw-accordion-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
						</button>
						<div class="vw-accordion-body"><div class="vw-accordion-inner">
							<p class="vw-faq-text"><?php echo wp_kses_post( VibeWP_I18n::t( $vibewp_item[1], $vibewp_item[2] ) ); ?></p>
						</div></div>
					</div>
					<?php endforeach; ?>
				</div>
			</div>
			<?php endforeach; ?>
		</div>

		<!-- Примеры -->
		<div class="vw-tab-content" data-tab="examples">
			<?php
			// Примеры сгруппированы по агентам: 7 групп × 3 примера.
			// Описание группы берём из тех же ключей faq.agent*Desc, что и в блоке
			// «Агенты» во вкладке FAQ, — списки агентов не должны расходиться.
			// Набор примеров одинаков для Lite и Pro: задачи, недоступные в Lite,
			// агент отклоняет сам и тут же предлагает переход на Pro.
			$vibewp_example_groups = [
				'Auto'    => [ 'Auto',    'faq.agentAutoDesc' ],
				'Dev'     => [ 'Dev',     'faq.agentDevDesc' ],
				'Design'  => [ 'Design',  'faq.agentDesignDesc' ],
				'WP'      => [ 'Wp',      'faq.agentWpDesc' ],
				'SEO'     => [ 'Seo',     'faq.agentSeoDesc' ],
				'Content' => [ 'Content', 'faq.agentContentDesc' ],
				'Debug'   => [ 'Debug',   'faq.agentDebugDesc' ],
			];
			?>
			<?php foreach ( $vibewp_example_groups as $vibewp_ex_name => $vibewp_ex_group ) : ?>
			<div class="vw-ex-group">
				<div class="vw-ex-group-head">
					<span class="vw-ex-group-name"><?php echo esc_html( $vibewp_ex_name ); ?></span>
					<span class="vw-ex-group-desc"><?php echo esc_html( VibeWP_I18n::t( $vibewp_ex_group[1] ) ); ?></span>
				</div>
				<?php foreach ( array( 1, 2, 3 ) as $vibewp_ex_i ) : ?>
				<div class="vw-ex-item">
					<div class="vw-ex-item-title"><?php echo esc_html( VibeWP_I18n::t( 'faq.ex' . $vibewp_ex_group[0] . $vibewp_ex_i . 'Title' ) ); ?></div>
					<div class="vw-faq-example">
						<code><?php echo esc_html( VibeWP_I18n::t( 'faq.ex' . $vibewp_ex_group[0] . $vibewp_ex_i . 'Prompt' ) ); ?></code>
					</div>
				</div>
				<?php endforeach; ?>
			</div>
			<?php endforeach; ?>
		</div>

		<!-- Видео -->
		<div class="vw-tab-content" data-tab="video">
			<div class="vw-faq-section">
				<div class="vw-faq-placeholder">
					<svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><polygon points="23 7 16 12 23 17 23 7"/><rect x="1" y="5" width="15" height="14" rx="2" ry="2"/></svg>
					<p><?php echo esc_html( VibeWP_I18n::t( 'faq.videoSoon' ) ); ?></p>
					<span><?php echo esc_html( VibeWP_I18n::t( 'faq.videoNote' ) ); ?></span>
				</div>
			</div>
		</div>

		<!-- Правовая информация -->
		<div class="vw-tab-content" data-tab="legal">
			<?php
			$vibewp_lang = VibeWP_I18n::lang();
			$vibewp_is_ru = ( 'ru' === $vibewp_lang );
			$vibewp_legal_dir = VIBECODEWP_PLUGIN_DIR . 'views/legal/';
			$vibewp_legal_suffix = $vibewp_is_ru ? '-ru' : '-en';

			$vibewp_legal_docs = [
				[ 'id' => 'eula',    'title_ru' => 'Лицензионное соглашение',       'title_en' => 'End User License Agreement' ],
				[ 'id' => 'privacy', 'title_ru' => 'Политика конфиденциальности',   'title_en' => 'Privacy Policy' ],
				[ 'id' => 'dpa',     'title_ru' => 'Обработка данных (DPA)',        'title_en' => 'Data Processing Agreement' ],
				[ 'id' => 'tos',     'title_ru' => 'Условия оказания услуг',        'title_en' => 'Terms of Service' ],
				[ 'id' => 'refund',  'title_ru' => 'Политика возвратов',            'title_en' => 'Refund Policy' ],
			];

			// Активный документ из URL (?doc=xx), по умолчанию — первый.
			$vibewp_active_doc = isset( $_GET['doc'] ) ? sanitize_key( wp_unslash( $_GET['doc'] ) ) : '';
			$vibewp_doc_ids = array_column( $vibewp_legal_docs, 'id' );
			if ( ! in_array( $vibewp_active_doc, $vibewp_doc_ids, true ) ) {
				$vibewp_active_doc = $vibewp_doc_ids[0];
			}

			$vibewp_faq_url = admin_url( 'admin.php?page=vibecodewp-faq&tab=legal' );
			?>

			<!-- Навигация по документам -->
			<div class="vw-legal-doc-tabs" style="display:flex; flex-wrap:wrap; gap:6px; margin-bottom:20px;">
				<?php foreach ( $vibewp_legal_docs as $vibewp_doc ) :
					$vibewp_title = $vibewp_is_ru ? $vibewp_doc['title_ru'] : $vibewp_doc['title_en'];
					$vibewp_is_active = ( $vibewp_doc['id'] === $vibewp_active_doc );
					$vibewp_doc_url = add_query_arg( 'doc', $vibewp_doc['id'], $vibewp_faq_url );
					?>
					<a href="<?php echo esc_url( $vibewp_doc_url ); ?>"
					   class="vw-legal-doc-tab<?php echo $vibewp_is_active ? ' vw-legal-doc-tab--active' : ''; ?>"
					   style="padding:6px 14px; border-radius:6px; font-size:13px; text-decoration:none; border:1px solid var(--vw-border,#ddd); color:<?php echo $vibewp_is_active ? 'var(--vw-accent,#0073aa)' : 'inherit'; ?>; background:<?php echo $vibewp_is_active ? 'var(--vw-accent-light,rgba(0,115,170,0.08))' : 'var(--vw-bg-muted,rgba(0,0,0,0.03))'; ?>; font-weight:<?php echo $vibewp_is_active ? '600' : '400'; ?>;">
						<?php echo esc_html( $vibewp_title ); ?>
					</a>
				<?php endforeach; ?>
			</div>

			<!-- Контент активного документа -->
			<?php foreach ( $vibewp_legal_docs as $vibewp_doc ) :
				$vibewp_doc_file = $vibewp_legal_dir . $vibewp_doc['id'] . $vibewp_legal_suffix . '.php';
				$vibewp_title = $vibewp_is_ru ? $vibewp_doc['title_ru'] : $vibewp_doc['title_en'];
				$vibewp_is_active = ( $vibewp_doc['id'] === $vibewp_active_doc );
				$vibewp_doc_url = add_query_arg( 'doc', $vibewp_doc['id'], $vibewp_faq_url );
				?>
				<div class="vw-legal-doc-content" id="legal-doc-<?php echo esc_attr( $vibewp_doc['id'] ); ?>" style="<?php echo $vibewp_is_active ? '' : 'display:none;'; ?>">
					<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:15px;">
						<h2 style="font-size:20px; margin:0;"><?php echo esc_html( $vibewp_title ); ?></h2>
						<a href="<?php echo esc_url( $vibewp_doc_url ); ?>" target="_blank" rel="noopener" style="font-size:12px; opacity:0.7; text-decoration:none;" title="<?php echo esc_attr( $vibewp_is_ru ? 'Открыть в новой вкладке' : 'Open in new tab' ); ?>">↗</a>
					</div>
					<div style="max-width:900px; line-height:1.7; font-size:14px;">
						<?php
						if ( is_readable( $vibewp_doc_file ) ) {
							include $vibewp_doc_file;
						} else {
							echo '<p style="color:var(--vw-text-muted,#666);">';
							echo esc_html( $vibewp_is_ru ? 'Документ временно недоступен.' : 'Document temporarily unavailable.' );
							echo '</p>';
						}
						?>
					</div>
				</div>
			<?php endforeach; ?>

			<!-- Контактная информация -->
			<div class="vw-faq-section" style="margin-top:30px; padding:20px; background:var(--vw-bg-subtle,#f5f5f5); border-radius:8px;">
				<h3 class="vw-faq-title" style="font-size:16px; margin-bottom:10px;"><?php echo esc_html( $vibewp_is_ru ? 'Контактная информация' : 'Contact Information' ); ?></h3>
				<p class="vw-faq-text" style="margin:0; font-size:13px; line-height:1.6;">
					<strong><?php echo esc_html( $vibewp_is_ru ? 'Юридическое лицо:' : 'Legal entity:' ); ?></strong> Oilimpex s.r.o.<br>
					<strong><?php echo esc_html( $vibewp_is_ru ? 'Адрес:' : 'Address:' ); ?></strong> Csl. armady 371/11, 160 00 Praha-6, Czech Republic<br>
					<strong>IČO:</strong> 26701171 · <strong>DIČ (VAT):</strong> CZ26701171<br>
					<strong>Email:</strong> <a href="mailto:vibecodewp@gmail.com">vibecodewp@gmail.com</a><br>
					<strong>Telegram:</strong> <a href="https://t.me/artpaschenko" target="_blank" rel="noopener">@artpaschenko</a>
				</p>
			</div>
		</div>
	</div>
</div>

