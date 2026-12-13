<?php if ( ! defined( 'ABSPATH' ) ) { exit; } ?>
<h1>END USER LICENSE AGREEMENT (EULA) VIBECODEWP</h1>
<p><strong>Effective date:</strong> October 15, 2026<br>
<strong>Last updated:</strong> October 15, 2026<br>
<strong>Document version:</strong> 1.0.0</p>
<hr>
<p>This End User License Agreement (hereinafter — "Agreement") is a legally binding contract between you (an individual or legal entity, hereinafter — "User", "You") and Oilimpex s.r.o. (registered in the Czech Republic, hereinafter — "Licensor", "We", "Developer").</p>
<p>By installing, activating, copying, or using the VibeCodeWP plugin (hereinafter — "Software", "Plugin"), you confirm that you have read, understood, and unconditionally accept all terms of this Agreement. If you do not agree with any of the terms, you have no right to install or use the Plugin and must immediately delete it from your servers.</p>
<p>If you use the Plugin on behalf of a legal entity, you confirm that you have the authority to accept this Agreement on its behalf.</p>
<hr>

<h2>1. SUBJECT OF THE AGREEMENT AND LICENSE</h2>
<h3>1.1. Proprietary Components</h3>
<p>The Licensor grants you a <strong>non-exclusive, non-transferable, revocable</strong> license to use the proprietary components of the Software (cloud services, premium features, request proxy routing) in accordance with the terms of this Agreement.</p>
<p><strong>Important:</strong> This license restricts the use of <strong>ONLY proprietary components</strong> (cloud credits, premium features) within the number of sites provided by your purchased plan.</p>
<p><strong>Examples:</strong></p>
<ul>
<li><strong>"Free" plan:</strong> 1 site. Cloud credits are limited to the starter allowance; using your own API keys (BYOK) is not included.</li>
<li><strong>"Standard" plan:</strong> 1 site. Cloud credits and BYOK are included.</li>
<li><strong>"Business" plan:</strong> 3 sites. Cloud credits and BYOK are included.</li>
<li><strong>"Enterprise" plan:</strong> 10 sites. Cloud credits and BYOK are included.</li>
</ul>
<p>You may install and use the GPLv2+ components of the Plugin (core) on any number of sites without restrictions. Plan limitations apply <strong>ONLY</strong> to proprietary cloud services.</p>
<p>This license may not be resold, sublicensed, or transferred to third parties without the written consent of the Licensor.</p>

<h3>1.2. Components under GPLv2+</h3>
<p>The core part of the Plugin, distributed through the WordPress.org directory, is licensed under the terms of the <strong>GNU General Public License version 2 or any later version (GPLv2+)</strong>. This means that with respect to GPL components, you have the right to:</p>
<ul>
<li>use them for any purpose;</li>
<li>study their source code;</li>
<li>modify them;</li>
<li>distribute copies and modifications under the terms of GPLv2+.</li>
</ul>
<p>The terms of GPLv2+ prevail over Section 1.1 with respect to the relevant components. In the event of any conflict between this Agreement and the text of GPLv2+ with respect to GPL components, the text of GPLv2+ shall apply.</p>

<h3>1.3. Premium Features and Cloud Services</h3>
<p>Any premium features, cloud services, request proxy routing, subscriptions, and credits (hereinafter — "Cloud Services") are governed by this Agreement and separate documents (Refund Policy, Terms of Service), which are an integral part of this Agreement.</p>

<h3>1.4. Age and Legal Capacity</h3>
<p>Use of the Plugin is permitted for persons who have reached <strong>18 years of age</strong>, or for minors — with the consent of a legal representative. By accepting this Agreement, you confirm compliance with this requirement.</p>
<hr>

<h2>2. SPECIFICS OF ARTIFICIAL INTELLIGENCE USE</h2>
<h3>2.1. Content Generation</h3>
<p>The Software uses third-party language models (LLMs) to generate PHP code, configurations (e.g., <code>theme.json</code>), SQL queries, texts, and other artifacts.</p>

<h3>2.2. Disclaimer of Accuracy Warranties</h3>
<p>You understand and agree that AI may generate <strong>inaccurate, suboptimal, outdated, insecure, or conflicting</strong> code that may conflict with other plugins and themes. AI does not replace a professional developer and cannot serve as the sole source of truth when making technical decisions.</p>

<h3>2.3. Security Tools (Sandbox and Rollback)</h3>
<p>The Plugin provides built-in mechanisms:</p>
<ul>
<li>isolated execution (sandbox);</li>
<li>static analysis (linting);</li>
<li>change rollback (rollback).</li>
</ul>
<p>You acknowledge that these mechanisms are <strong>risk reduction tools</strong> but <strong>do not provide an absolute guarantee</strong> of data safety or site functionality. Logical errors, business logic errors, and vulnerabilities in the generated code may not be detected by the sandbox or linter.</p>

<h3>2.4. Obligation of Independent Verification</h3>
<p>You bear <strong>full and exclusive responsibility</strong> for:</p>
<ul>
<li>independent verification of the generated code;</li>
<li>testing, including in a staging environment;</li>
<li>final approval of any changes;</li>
<li>application of code in the production environment.</li>
</ul>
<p>The Licensor is not responsible for the consequences of applying generated code if you have not performed proper verification and testing.</p>
<hr>

<h2>3. THIRD-PARTY SERVICES AND BYOK MODEL (BRING YOUR OWN KEY)</h2>
<h3>3.1. Supported Providers</h3>
<p>The Plugin supports integration with third-party AI providers (e.g., OpenRouter, DeepInfra, and others) using your own API keys (BYOK model).</p>

<h3>3.2. Responsibility for Keys</h3>
<p>You are solely responsible for:</p>
<ul>
<li>obtaining API keys;</li>
<li>their secure storage;</li>
<li>payment for usage;</li>
<li>compliance with the terms of the respective providers.</li>
</ul>
<p>The Licensor does not store, transfer, or have access to your API keys in plain text. Keys are stored encrypted (<strong>AES-256-CBC</strong>) in your site's database.</p>

<h3>3.3. Data Transfer to Third Parties</h3>
<p>The transfer of prompts, code fragments, your site's context, and other data to third-party LLMs is governed <strong>exclusively</strong> by the Terms of Use and Privacy Policies of the respective providers. The Licensor does not control and is not responsible for how third-party providers process, store, or use your data.</p>
<p>Before using third-party services, you must review their policies.</p>
<hr>

<h2>4. CLOUD SERVICES AND CREDITS</h2>
<h3>4.1. Purchase of Credits</h3>
<p>If you purchase cloud credits or a subscription for request proxy routing through the Licensor's infrastructure, such purchases are governed by this Agreement and the Refund Policy.</p>

<h3>4.2. Deduction and Refund</h3>
<p>Credits are deducted at the moment a request is sent to the AI model.</p>
<p><strong>"Use it or lose it" rule:</strong> Credits provided as part of a monthly subscription or plan are valid <strong>exclusively during the current paid billing period (calendar month)</strong>. Unused credits expire at the end of the billing period. They are not carried over (rolled over) to the next month and are not subject to monetary compensation.</p>
<p>Refunds for:</p>
<ul>
<li>already consumed tokens;</li>
<li>failed generations caused by errors in your prompt or settings;</li>
<li>unused balances upon termination of the Agreement at your initiative</li>
</ul>
<p>— are <strong>not provided</strong>, unless otherwise expressly stated in the Refund Policy.</p>
<p><strong>Exception:</strong> if a failed generation or credit deduction was caused by a confirmed Software error, the Licensor, at its discretion, restores credits or refunds the funds.</p>

<h3>4.3. Fate of Credits upon Termination for Violation</h3>
<p>Upon termination of the Agreement on the grounds specified in Section 5, unused credits and balances are <strong>not refunded</strong>.</p>
<hr>

<h2>5. PROHIBITED ACTIONS</h2>
<p>You undertake <strong>not to use</strong> the Software for:</p>
<p><strong>5.1.</strong> Creating, distributing, or implementing malicious software, viruses, backdoors, exploits, ransomware.</p>
<p><strong>5.2.</strong> Infringing copyrights, trademark rights, patents, or other intellectual property rights of third parties.</p>
<p><strong>5.3.</strong> Automated scraping of data from websites without the explicit permission of their owners.</p>
<p><strong>5.4.</strong> Generating and distributing spam, phishing materials, disinformation.</p>
<p><strong>5.5.</strong> Creating materials that violate child protection legislation, incite hatred or hostility.</p>
<p><strong>5.6.</strong> Any actions violating applicable local, national, or international legislation.</p>
<p><strong>Violation of these provisions leads to immediate termination of this Agreement and blocking of access to the Licensor's Cloud Services without refund.</strong></p>
<hr>

<h2>6. DISCLAIMER OF WARRANTIES AND LIMITATION OF LIABILITY</h2>
<h3>6.1. "As Is"</h3>
<p>THE SOFTWARE IS PROVIDED <strong>"AS IS"</strong>, WITHOUT ANY EXPRESS OR IMPLIED WARRANTIES, including, but not limited to, implied warranties of merchantability, fitness for a particular purpose, non-infringement, uninterrupted operation, and absence of errors.</p>

<h3>6.2. Disclaimer of Liability for Damages</h3>
<p>To the maximum extent permitted by applicable law, the Licensor shall not be liable for any direct, indirect, incidental, special, punitive, or consequential damages (including, without limitation, loss of data, loss of profit, site downtime, data recovery costs, or reputational damage) arising from the use or inability to use the Plugin, even if the Licensor was advised of the possibility of such damages.</p>

<h3>6.3. Limitation of Aggregate Liability</h3>
<p>In any case, the aggregate financial liability of the Licensor for any claim related to this Agreement or the use of the Plugin is <strong>strictly limited to the amount actually paid by you to the Licensor for the use of the Plugin during the 12 (twelve) months</strong> immediately preceding the event giving rise to the claim.</p>
<p>If you use the free version of the Plugin, the aggregate liability of the Licensor is limited to <strong>zero</strong>.</p>

<h3>6.4. Indemnification</h3>
<p>You undertake to <strong>indemnify the Licensor</strong> against all losses, expenses, costs, and legal fees (including reasonable attorneys' fees) arising from:</p>
<ul>
<li>third-party claims related to the use of AI-generated code on your site;</li>
<li>your violation of Section 5 of this Agreement;</li>
<li>your infringement of third-party rights when using the Plugin;</li>
<li>your use of the Plugin in a manner not provided for by this Agreement.</li>
</ul>
<p>The Licensor reserves the right to assume the defense of any such claim, in which case you undertake to cooperate with the Licensor.</p>

<h3>6.5. Consumer Protection Clause</h3>
<p>If you are a <strong>consumer</strong> (an individual using the Plugin for personal purposes), nothing in this Agreement limits your rights under mandatory consumer protection legislation and does not exclude the Licensor's liability in cases where such exclusion is expressly prohibited by law.</p>
<hr>

<h2>7. CONFIDENTIALITY AND DATA</h2>
<h3>7.1. Personal Data</h3>
<p>The processing of personal data is carried out in accordance with our <a href="https://vibecodewp.pro/privacy">Privacy Policy</a>, which is an integral part of this Agreement.</p>

<h3>7.2. Local Data</h3>
<p>Chat history, tool execution logs, backups created by the Plugin are stored <strong>locally</strong> in your WordPress site's database. The Licensor has no access to this data and <strong>is not responsible for its safety, integrity, or confidentiality</strong>. You are solely responsible for:</p>
<ul>
<li>the security of your database;</li>
<li>backups;</li>
<li>third-party access to your server.</li>
</ul>

<h3>7.3. Data Transfer to Third-Party LLMs</h3>
<p>When using third-party AI providers (Section 3), your prompts, code fragments, and site context are transferred to the respective services. The Licensor is not responsible for the processing of this data by third parties.</p>
<hr>

<h2>8. TERM AND TERMINATION</h2>
<h3>8.1. Entry into Force</h3>
<p>This Agreement enters into force from the moment of installation or activation of the Plugin and remains in effect until termination.</p>

<h3>8.2. Termination by the Licensor</h3>
<p>The Licensor has the right to terminate this Agreement and revoke the license unilaterally in the event of:</p>
<ul>
<li>your violation of its terms;</li>
<li>violation of Section 5;</li>
<li>reasonable suspicion of fraud or abuse.</li>
</ul>
<p>Such termination takes effect immediately. Unused credits and balances are not refunded.</p>

<h3>8.3. Termination by the User</h3>
<p>You have the right to cease using the Plugin at any time and delete it from your servers. Refunds for unused credits are governed by the Refund Policy.</p>

<h3>8.4. Consequences of Termination</h3>
<p>Upon termination, you must:</p>
<ul>
<li>cease using the Plugin;</li>
<li>delete all its copies from your servers;</li>
<li>cease using Cloud Services.</li>
</ul>
<p>Sections 3, 5, 6, 7, 9, and 10 survive termination.</p>
<hr>

<h2>9. CHANGES TO TERMS</h2>
<h3>9.1. Right to Amend</h3>
<p>The Licensor reserves the right to amend this Agreement. You will be notified of material changes in one of the following ways:</p>
<ul>
<li>by email specified in your account;</li>
<li>via a notification in the WordPress admin panel;</li>
<li>by publishing a new version on our website.</li>
</ul>

<h3>9.2. Effective Date of Changes</h3>
<p>Changes take effect no earlier than <strong>14 (fourteen) days</strong> after notification.</p>

<h3>9.3. Continued Use</h3>
<p>Continued use of the Plugin after changes take effect constitutes your acceptance of the new version. If you do not agree — you must cease use and delete the Plugin.</p>

<h3>9.4. Current Version</h3>
<p>The current version of the Agreement is always available at: <a href="https://vibecodewp.pro/eula">https://vibecodewp.pro/eula</a></p>
<hr>

<h2>10. APPLICABLE LAW AND DISPUTE RESOLUTION</h2>
<h3>10.1. Applicable Law</h3>
<p>This Agreement is governed by and construed in accordance with the laws of the <strong>Czech Republic</strong>, without regard to conflict of law rules.</p>

<h3>10.2. Pre-Litigation Procedure</h3>
<p>All disputes arising from this Agreement shall be resolved through negotiations. The party initiating the dispute sends the other party a written notice describing the essence of the disagreement. The response period is <strong>30 (thirty) calendar days</strong> from receipt of the notice.</p>

<h3>10.3. Jurisdiction</h3>
<p>If no agreement is reached, the dispute is submitted to the competent court at the Licensor's location (<strong>Prague, Czech Republic</strong>).</p>
<p><strong>Exception:</strong> if you are a consumer, mandatory consumer protection legislation may grant you the right to bring a claim at your place of residence or stay. In this case, such mandatory provisions apply.</p>

<h3>10.4. Applicability to GPL Components</h3>
<p>Disputes concerning GPL components are resolved in accordance with the terms of GPLv2+ and applicable open license legislation.</p>
<hr>

<h2>11. CONTACT INFORMATION</h2>
<p>If you have questions about this Agreement, please contact us:</p>
<ul>
<li><strong>Email:</strong> vibecodewp@gmail.com</li>
<li><strong>Website:</strong> <a href="https://vibecodewp.pro">https://vibecodewp.pro</a></li>
<li><strong>Legal address:</strong> Oilimpex s.r.o., Csl. armady 371/11, 160 00 Praha-6, Czech Republic</li>
<li><strong>Company ID (IČO):</strong> 26701171</li>
<li><strong>VAT ID (DIČ):</strong> CZ26701171</li>
</ul>
<hr>

<h2>12. FINAL PROVISIONS</h2>
<h3>12.1. Entire Agreement</h3>
<p>This Agreement, together with the documents referenced herein (the <a href="https://vibecodewp.pro/privacy">Privacy Policy</a>, including the list of third-party AI providers set out in Section 4.1 thereof, the Refund Policy and the Terms of Service), constitutes the entire agreement between you and the Licensor and supersedes all prior arrangements.</p>

<h3>12.2. Severability</h3>
<p>If any provision of this Agreement is held invalid or unenforceable, this shall not affect the validity of the remaining provisions. The invalid provision shall be replaced by a provision closest in meaning and permitted by law.</p>

<h3>12.3. No Waiver</h3>
<p>The Licensor's failure to exercise any right under this Agreement does not constitute a waiver of such right.</p>

<h3>12.4. Assignment</h3>
<p>You may not transfer your rights and obligations under this Agreement to third parties without the written consent of the Licensor. The Licensor may assign its rights and obligations to third parties without your consent.</p>
<p><strong>© 2026 Oilimpex s.r.o. All rights reserved.</strong></p>
