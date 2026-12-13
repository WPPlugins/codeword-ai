<?php if ( ! defined( 'ABSPATH' ) ) { exit; } ?>
<h1>PRIVACY POLICY VIBECODEWP</h1>
<p><strong>Effective date:</strong> October 15, 2026<br>
<strong>Last updated:</strong> October 15, 2026<br>
<strong>Document version:</strong> 1.0.0</p>
<hr>
<p>This Privacy Policy (hereinafter — "Policy") describes what data Oilimpex s.r.o. (registered in the Czech Republic, hereinafter — "We", "Developer", "Licensor") collects, processes, and protects when you use the VibeCodeWP plugin (hereinafter — "Plugin"), as well as our websites and cloud services.</p>
<p>By using the Plugin, you agree to the data processing practices described in this Policy. This Policy is an integral part of the End User License Agreement (EULA).</p>
<p>We process data in accordance with the EU General Data Protection Regulation (GDPR) and other applicable regulations.</p>
<hr>

<h2>1. WHAT DATA WE COLLECT</h2>
<p>We collect only the data necessary for the functioning of the Plugin, providing support, and improving the product. Data is divided into the following categories.</p>

<h3>1.1. Local Data (stored only on your server)</h3>
<ul>
<li><strong>Chat history and prompts:</strong> the texts of your requests to the AI agent and the generated responses.</li>
<li><strong>Execution logs and audit trails:</strong> records of which tools (file reading, WP command execution) the agent used and the results of those actions.</li>
<li><strong>Backups:</strong> snapshots of file and database states created by the rollback mechanism before applying changes.</li>
</ul>
<p><strong>Important:</strong> this data is stored exclusively in your WordPress installation's database. The Developer has no access to it, does not collect it, and does not transfer it to its servers unless you explicitly use the error report submission feature.</p>
<p><strong>Responsibility for the safety of local data lies with you.</strong> We recommend regularly creating backups and ensuring the security of your database.</p>

<h3>1.2. Telemetry and Diagnostic Data</h3>
<p><strong>In the current version of the Plugin (1.0), telemetry is not collected or transmitted.</strong></p>
<p>In the event that a telemetry feature is introduced in future versions, it will operate on an <strong>opt-in</strong> basis (disabled by default) and collect only anonymized technical data:</p>
<ul>
<li>versions of WordPress, PHP, MySQL/MariaDB;</li>
<li>list of active themes and plugins (only their slug identifiers, without confidential settings);</li>
<li>type of server operating system.</li>
</ul>
<p>We <strong>DO NOT collect:</strong> URLs of your sites, IP addresses, usernames, passwords, content of posts/pages, data of your visitors or clients, or your API keys.</p>
<p>You will be notified of the introduction of telemetry in accordance with Section 8 of this Policy and Section 9 of the EULA (at least 14 days in advance).</p>

<h3>1.3. Account and Payment Data (only when using cloud services)</h3>
<p>If you register on our website to purchase credits or a subscription:</p>
<ul>
<li>name, email address;</li>
<li>transaction history and subscription status.</li>
</ul>
<p><strong>Payment data:</strong> we do not store or process your bank card data. All payments are processed by third-party certified payment gateways (e.g., Stripe, YooKassa) in accordance with their own privacy policies and PCI DSS standards.</p>
<hr>

<h2>2. LEGAL BASES FOR PROCESSING (GDPR, Article 6)</h2>
<p>We process personal data on the following legal bases:</p>
<table style="width:100%; border-collapse:collapse; margin:15px 0;">
<thead><tr style="border-bottom:2px solid var(--vibewp-border,#ddd);">
<th style="text-align:left; padding:8px;">Category of Data</th>
<th style="text-align:left; padding:8px;">Legal Basis</th>
<th style="text-align:left; padding:8px;">GDPR Article</th>
</tr></thead>
<tbody>
<tr style="border-bottom:1px solid var(--vibewp-border,#eee);"><td style="padding:8px;">Account data (name, email)</td><td style="padding:8px;">Performance of a contract</td><td style="padding:8px;">Art. 6(1)(b)</td></tr>
<tr style="border-bottom:1px solid var(--vibewp-border,#eee);"><td style="padding:8px;">Payment data (via gateways)</td><td style="padding:8px;">Performance of a contract + legal obligation</td><td style="padding:8px;">Art. 6(1)(b) + 6(1)(c)</td></tr>
<tr style="border-bottom:1px solid var(--vibewp-border,#eee);"><td style="padding:8px;">Telemetry (anonymized, opt-in)</td><td style="padding:8px;">Consent</td><td style="padding:8px;">Art. 6(1)(a)</td></tr>
<tr style="border-bottom:1px solid var(--vibewp-border,#eee);"><td style="padding:8px;">Data for security and fraud prevention</td><td style="padding:8px;">Legitimate interest</td><td style="padding:8px;">Art. 6(1)(f)</td></tr>
<tr style="border-bottom:1px solid var(--vibewp-border,#eee);"><td style="padding:8px;">Error reports (upon voluntary submission)</td><td style="padding:8px;">Consent</td><td style="padding:8px;">Art. 6(1)(a)</td></tr>
<tr><td style="padding:8px;">Processing of requests via cloud proxy</td><td style="padding:8px;">Performance of a contract</td><td style="padding:8px;">Art. 6(1)(b)</td></tr>
</tbody>
</table>
<p>You have the right to withdraw consent at any time (where processing is based on consent), without affecting the lawfulness of processing carried out before the withdrawal.</p>
<hr>

<h2>3. HOW WE USE YOUR DATA</h2>
<ul>
<li><strong>Provision of services:</strong> for routing your requests to AI models (if our cloud proxy is used) and managing your credits.</li>
<li><strong>Security:</strong> for detecting and preventing fraud, abuse, or violations of the EULA.</li>
<li><strong>Support and debugging:</strong> for analyzing error reports (if you voluntarily submitted them) and providing technical assistance.</li>
<li><strong>Product improvement:</strong> aggregated and anonymized data is used to understand which Plugin features are used most frequently.</li>
<li><strong>Legal obligations:</strong> for complying with tax, accounting, and other applicable legal requirements.</li>
</ul>
<hr>

<h2>4. TRANSFER OF DATA TO THIRD PARTIES</h2>
<p>We <strong>do not sell or rent</strong> your personal data. Data transfer is possible only in the following cases.</p>

<h3>4.1. Third-Party AI Providers (BYOK Model)</h3>
<p>If you use your own API keys, requests are sent <strong>directly from your server</strong> to the provider's servers. We do not act as an intermediary in this transfer.</p>
<p>The processing of your prompts and code fragments is governed by the privacy policy of the provider you select. We strongly recommend reviewing them:</p>
<ul>
<li><strong>OpenRouter:</strong> <a href="https://openrouter.ai/privacy">https://openrouter.ai/privacy</a></li>
<li><strong>DeepInfra:</strong> <a href="https://deepinfra.com/privacy">https://deepinfra.com/privacy</a></li>
<li><strong>OpenAI:</strong> <a href="https://openai.com/privacy">https://openai.com/privacy</a></li>
<li><strong>Anthropic:</strong> <a href="https://www.anthropic.com/privacy">https://www.anthropic.com/privacy</a></li>
</ul>

<h3>4.2. VibeCodeWP Cloud Proxy Service</h3>
<p>If you use our cloud credits, your request (including the prompt and necessary code context) is transmitted through our infrastructure to the AI model.</p>
<p>We temporarily process this data <strong>exclusively for the purpose of fulfilling the request</strong> and <strong>do not use the content of your prompts to train</strong> our own or third-party AI models without your explicit and separate consent.</p>

<h3>4.3. Payment Gateways</h3>
<p>Data necessary for processing payments is transferred to certified payment providers (Stripe, YooKassa, etc.) to the minimum extent necessary for the transaction.</p>

<h3>4.4. Legal Requirements</h3>
<p>We may disclose information if required by law, by court order, or by government authorities, or to protect our legitimate rights, property, or safety.</p>
<hr>

<h2>5. INTERNATIONAL DATA TRANSFERS (GDPR, Chapter V)</h2>
<p>Our servers and those of our partners may be located outside the European Economic Area (EEA), including in the United States.</p>
<p>When transferring personal data outside the EEA, we ensure an adequate level of protection through one of the following methods:</p>
<ul>
<li><strong>Adequacy Decision:</strong> transfer to countries recognized by the European Commission as providing an adequate level of protection, including the United States under the <strong>EU-US Data Privacy Framework</strong> (for certified organizations).</li>
<li><strong>Provider Responsibility:</strong> third-party AI providers (OpenRouter, DeepInfra, OpenAI, Anthropic) independently ensure compliance with GDPR requirements and apply appropriate safeguards (SCC, EU-US DPF) for data processing.</li>
<li><strong>Additional Safeguards:</strong> where necessary, we apply encryption, pseudonymization, and minimization of transmitted data.</li>
</ul>
<p>Requests for a copy of the applicable safeguards may be sent to the address specified in Section 10.</p>
<hr>

<h2>6. DATA PROTECTION</h2>
<p>We apply modern technical and organizational measures to protect your data:</p>
<ul>
<li>API keys stored in the WordPress database are <strong>encrypted</strong> before storage using standard cryptographic algorithms.</li>
<li>We do not provide our employees with direct access to our users' site databases.</li>
<li>Our own servers (for the website and cloud proxy) are protected by firewalls, intrusion monitoring, and regular backups.</li>
<li>Access to personal data is granted only to those employees for whom it is necessary to perform their duties.</li>
</ul>
<p><strong>In the event of a data breach</strong> that may pose a risk to your rights and freedoms, we will notify you and the competent authorities within the timeframes established by GDPR (no later than 72 hours from detection).</p>
<hr>

<h2>7. YOUR RIGHTS (INCLUDING GDPR)</h2>
<p>Depending on your jurisdiction (in particular, if you are located in the European Economic Area), you have the following rights with respect to your personal data:</p>
<ul>
<li><strong>Right of access:</strong> you may request a copy of your personal data that we process.</li>
<li><strong>Right to rectification:</strong> you may update or correct inaccurate data in your account.</li>
<li><strong>Right to erasure ("right to be forgotten"):</strong> you may request deletion of your account and related data. Please note: deletion of local data from your WordPress site's database must be performed by you independently through the Plugin interface or by uninstalling the Plugin.</li>
<li><strong>Right to restriction of processing:</strong> you may request restriction of processing of your data in certain cases.</li>
<li><strong>Right to data portability:</strong> you may request transfer of your data in a structured, machine-readable format.</li>
<li><strong>Right to withdraw consent:</strong> you may withdraw consent at any time for processing based on consent (including telemetry, once it is introduced).</li>
<li><strong>Right to object:</strong> you may object to processing based on legitimate interest.</li>
<li><strong>Right to lodge a complaint:</strong> you have the right to lodge a complaint with the supervisory authority of your country of residence (in the EU — with the relevant DPA).</li>
</ul>
<p><strong>Response time:</strong> we respond to data subject requests within <strong>30 (thirty) calendar days</strong> of receipt. For complex or multiple requests, the period may be extended in accordance with GDPR, of which we will notify you.</p>
<p>To exercise these rights, contact us at the address specified in Section 10.</p>
<hr>

<h2>8. DATA RETENTION</h2>
<ul>
<li><strong>Local data:</strong> stored on your server until you delete it manually or uninstall the Plugin (with the full data cleanup option).</li>
<li><strong>Account data:</strong> stored for as long as your account is active. After account deletion, data is retained for the period necessary to fulfill legal and accounting obligations (in accordance with applicable law), after which it is anonymized or deleted.</li>
<li><strong>Cloud proxy data:</strong> prompts and context transmitted through our infrastructure are processed temporarily and deleted after the request is fulfilled, except where their retention is necessary for error diagnostics (no more than 30 days) or required by law.</li>
</ul>
<hr>

<h2>9. CHILDREN'S DATA</h2>
<p>The Plugin and our services are <strong>not intended for persons under 18 years of age</strong>. We do not knowingly collect personal data of children.</p>
<p>If we become aware that we have received such data without the consent of a legal representative, we will take steps to immediately delete it. If you become aware of such a case — contact us at the address in Section 10.</p>
<hr>

<h2>10. CONTACT INFORMATION</h2>
<p>If you have questions, suggestions, or requests regarding this Privacy Policy or the processing of your data, contact us:</p>
<ul>
<li><strong>Email:</strong> vibecodewp@gmail.com</li>
<li><strong>Postal address:</strong> Oilimpex s.r.o., Csl. armady 371/11, 160 00 Praha-6, Czech Republic</li>
<li><strong>Website:</strong> <a href="https://vibecodewp.pro">https://vibecodewp.pro</a></li>
</ul>
<hr>

<h2>11. CHANGES TO THE PRIVACY POLICY</h2>
<p>We may periodically update this Policy. We will notify you of material changes in one of the following ways:</p>
<ul>
<li>publication of a new version on our website with an updated "Last updated" date;</li>
<li>notification in the WordPress admin panel;</li>
<li>email to the address associated with your account.</li>
</ul>
<p><strong>Material changes</strong> affecting your rights (e.g., introduction of telemetry, change of legal bases, transfer of data to new categories of recipients) take effect no earlier than <strong>14 (fourteen) days</strong> after notification.</p>
<p>Continued use of the Plugin after changes take effect constitutes your acceptance of the updated Policy. If you do not agree — you must cease use and delete the Plugin.</p>
<p>The current version of the Policy is always available at: <a href="https://vibecodewp.pro/privacy">https://vibecodewp.pro/privacy</a></p>
<hr>

<h2>ANNEX A. TECHNICAL INTEGRATION WITH WORDPRESS</h2>
<p>To comply with WordPress.org recommendations, the Plugin is integrated with the Privacy Policy Guide via the <code>wp_add_privacy_policy_content()</code> function. This allows the site administrator to include the suggested text about data processing in their privacy policy.</p>
<p>Example integration code:</p>
<pre style="background:var(--vibewp-bg-secondary,#f5f5f5); padding:15px; border-radius:6px; overflow-x:auto; font-size:13px;"><code>add_action( 'admin_init', 'vibecodewp_add_privacy_policy_content' );

function vibecodewp_add_privacy_policy_content() {
    if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
        return;
    }

    $content = '&lt;p class="privacy-policy-tutorial"&gt;' 
        . __( 'VibeCodeWP uses third-party AI providers for code generation. When using your own API keys (BYOK), prompts and code fragments are transmitted directly to the selected service.', 'codeword-ai' ) 
        . '&lt;/p&gt;'
        . '&lt;strong class="privacy-policy-tutorial"&gt;' 
        . __( 'Suggested Text:', 'codeword-ai' ) 
        . '&lt;/strong&gt;'
        . '&lt;p&gt;' 
        . __( 'When using VibeCodeWP, your request data may be transmitted to third-party AI services (OpenRouter, DeepInfra, etc.) in accordance with their privacy policies.', 'codeword-ai' ) 
        . '&lt;/p&gt;';

    wp_add_privacy_policy_content( 'VibeCodeWP', wp_kses_post( wpautop( $content, false ) ) );
}</code></pre>
<hr>
<p><strong>© 2026 Oilimpex s.r.o. All rights reserved.</strong></p>
