<?php
/**
 * Экран пользовательского соглашения (Terms of Service).
 * Показывается при первом входе в плагин, пока пользователь не примет условия.
 *
 * Тексты — через VibeWP_I18n::t() с ключами tos.*.
 * JS — инлайн, т.к. основной admin.js может зависеть от VIBECODEWP-объекта,
 * который на этом экране не нужен (только AJAX принятия).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$t = static fn( string $key ) => VibeWP_I18n::t( $key );
?>
<div class="vibewp-tos-wrap">
	<div class="vibewp-tos-card">
		<?php
		$vibewp_tos_lang = VibeWP_I18n::lang();
		$vibewp_tos_flags = [
			'en' => '🇺🇸', 'ru' => '🇷🇺', 'es' => '🇪🇸', 'de' => '🇩🇪', 'fr' => '🇫🇷',
			'pt' => '🇵🇹', 'it' => '🇮🇹', 'ja' => '🇯🇵', 'ar' => '🇸🇦', 'zh' => '🇨🇳',
		];
		$vibewp_tos_lang_names = [
			'en' => 'English', 'ru' => 'Русский', 'es' => 'Español', 'de' => 'Deutsch', 'fr' => 'Français',
			'pt' => 'Português', 'it' => 'Italiano', 'ja' => '日本語', 'ar' => 'العربية', 'zh' => '中文',
		];
		?>
		<div style="text-align: right; margin-bottom: 10px;">
			<select id="vibewp-tos-lang" style="padding: 4px 8px; border-radius: 4px; border: 1px solid rgba(255,255,255,0.2); background: rgba(255,255,255,0.1); color: inherit; font-size: 13px; cursor: pointer;">
				<?php foreach ( $vibewp_tos_flags as $vibewp_code => $vibewp_flag ) : ?>
				<option value="<?php echo esc_attr( $vibewp_code ); ?>"<?php selected( $vibewp_tos_lang, $vibewp_code ); ?>><?php echo esc_html( $vibewp_flag . ' ' . $vibewp_tos_lang_names[ $vibewp_code ] ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
		<h1 class="vibewp-tos-title"><?php echo esc_html( $t( 'tos.title' ) ); ?></h1>
		<p class="vibewp-tos-subtitle"><?php echo esc_html( $t( 'tos.subtitle' ) ); ?></p>

		<div class="vibewp-tos-content">
			<section class="vibewp-tos-section">
				<p class="vibewp-tos-text" style="margin: 0 0 10px 0; font-size: 14px;">
					<?php echo esc_html( $t( 'tos.introText' ) ); ?>
				</p>
				<ul style="list-style: none; padding: 0; margin: 0;">
					<li style="margin-bottom: 8px; font-size: 13px; line-height: 1.5;"><?php echo wp_kses( $t( 'tos.itemAiCode' ), [ 'strong' => [] ] ); ?></li>
					<li style="margin-bottom: 8px; font-size: 13px; line-height: 1.5;"><?php echo wp_kses( $t( 'tos.itemThirdParty' ), [ 'strong' => [] ] ); ?></li>
					<li style="margin-bottom: 8px; font-size: 13px; line-height: 1.5;"><?php echo wp_kses( $t( 'tos.itemLicense' ), [ 'strong' => [] ] ); ?></li>
					<li style="margin-bottom: 8px; font-size: 13px; line-height: 1.5;"><?php echo wp_kses( $t( 'tos.itemDisclaimer' ), [ 'strong' => [] ] ); ?></li>
					<li style="margin-bottom: 8px; font-size: 13px; line-height: 1.5;"><?php echo wp_kses( $t( 'tos.itemProhibited' ), [ 'strong' => [] ] ); ?></li>
					<li style="margin-bottom: 8px; font-size: 13px; line-height: 1.5;"><?php echo wp_kses( $t( 'tos.itemData' ), [ 'strong' => [] ] ); ?></li>
					<li style="font-size: 13px; line-height: 1.5;"><?php echo wp_kses( $t( 'tos.itemAge' ), [ 'strong' => [] ] ); ?></li>
				</ul>
			</section>

			<section class="vibewp-tos-section">
				<h2 class="vibewp-tos-section-title">
					<span class="vibewp-tos-icon">✅</span>
					<?php echo esc_html( $t( 'tos.howToUse' ) ); ?>
				</h2>
				<ul class="vibewp-tos-list">
					<li><?php echo esc_html( $t( 'tos.howToUse1' ) ); ?></li>
					<li><?php echo esc_html( $t( 'tos.howToUse2' ) ); ?></li>
					<li><?php echo esc_html( $t( 'tos.howToUse3' ) ); ?></li>
					<li><?php echo esc_html( $t( 'tos.howToUse4' ) ); ?></li>
				</ul>
			</section>

			<section class="vibewp-tos-section">
				<h2 class="vibewp-tos-section-title">
					<span class="vibewp-tos-icon">🚫</span>
					<?php echo esc_html( $t( 'tos.howNotToUse' ) ); ?>
				</h2>
				<ul class="vibewp-tos-list">
					<li><?php echo esc_html( $t( 'tos.howNotToUse1' ) ); ?></li>
					<li><?php echo esc_html( $t( 'tos.howNotToUse2' ) ); ?></li>
					<li><?php echo esc_html( $t( 'tos.howNotToUse3' ) ); ?></li>
					<li><?php echo esc_html( $t( 'tos.howNotToUse4' ) ); ?></li>
				</ul>
			</section>

			<section class="vibewp-tos-section">
				<h2 class="vibewp-tos-section-title">
					<span class="vibewp-tos-icon">⚖️</span>
					<?php echo esc_html( $t( 'tos.responsibility' ) ); ?>
				</h2>
				<p class="vibewp-tos-text"><?php echo esc_html( $t( 'tos.responsibilityText1' ) ); ?></p>
				<p class="vibewp-tos-text"><?php echo esc_html( $t( 'tos.responsibilityText2' ) ); ?></p>
			</section>

			<section class="vibewp-tos-section" style="margin-top: 20px; padding: 15px; background: rgba(255,255,255,0.05); border-radius: 6px;">
				<p class="vibewp-tos-text" style="margin: 0; font-size: 13px; opacity: 0.85;">
					📄 <?php
					$faq_url = admin_url( 'admin.php?page=vibecodewp-faq' );
					printf(
						wp_kses(
							$t( 'tos.legalDocs' ),
							[ 'a' => [ 'href' => [], 'target' => [], 'style' => [] ] ]
						),
						esc_url( add_query_arg( [ 'tab' => 'legal', 'doc' => 'eula' ], $faq_url ) ),
						esc_url( add_query_arg( [ 'tab' => 'legal', 'doc' => 'privacy' ], $faq_url ) ),
						esc_url( add_query_arg( [ 'tab' => 'legal', 'doc' => 'dpa' ], $faq_url ) ),
						esc_url( add_query_arg( [ 'tab' => 'legal', 'doc' => 'tos' ], $faq_url ) ),
						esc_url( add_query_arg( [ 'tab' => 'legal', 'doc' => 'refund' ], $faq_url ) )
					);
					?></p>
			</section>
		</div>

		<div class="vibewp-tos-actions">
			<label class="vibewp-tos-checkbox-label">
				<input type="checkbox" class="vibewp-tos-checkbox" id="vibewp-tos-checkbox">
				<span><?php echo esc_html( $t( 'tos.acceptCheckbox' ) ); ?></span>
			</label>

			<p class="vibewp-tos-hint" id="vibewp-tos-hint" style="display:none;">
				<?php echo esc_html( $t( 'tos.checkRequired' ) ); ?>
			</p>

			<p class="vibewp-tos-error" id="vibewp-tos-error" style="display:none;" role="alert"></p>

			<div class="vibewp-tos-buttons">
				<a href="<?php echo esc_url( admin_url() ); ?>" class="vibewp-tos-btn vibewp-tos-btn-decline">
					<?php echo esc_html( $t( 'tos.declineBtn' ) ); ?>
				</a>
				<button type="button" class="vibewp-tos-btn vibewp-tos-btn-accept" id="vibewp-tos-accept">
					<?php echo esc_html( $t( 'tos.acceptBtn' ) ); ?>
				</button>
			</div>
		</div>
	</div>
</div>

