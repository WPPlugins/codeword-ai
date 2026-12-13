<?php if ( ! defined( 'ABSPATH' ) ) { exit; } ?>
<h1>DATA PROCESSING AGREEMENT (DPA) VIBECODEWP</h1>
<p><strong>Effective date:</strong> October 15, 2026<br>
<strong>Last updated:</strong> October 15, 2026<br>
<strong>Document version:</strong> 1.0.0</p>
<hr>
<p>This Data Processing Agreement (hereinafter — "DPA" or "Agreement") is an integral part of the End User License Agreement (EULA) and the VibeCodeWP Privacy Policy.</p>
<p>This DPA governs the processing of personal data in cases where the User acts as the <strong>Data Controller</strong> (determines the purposes and means of processing), and Oilimpex s.r.o. (registered in the Czech Republic, hereinafter — "Processor", "We") acts as the <strong>Data Processor</strong> (processes data on behalf of the Controller).</p>
<p>This DPA is drawn up in accordance with Article 28 of the EU General Data Protection Regulation (GDPR) and applicable data protection legislation.</p>
<hr>

<h2>1. SCOPE AND DISTRIBUTION OF ROLES</h2>
<h3>1.1. Cloud Services</h3>
<p>This DPA applies exclusively when the User uses <strong>VibeCodeWP cloud services</strong> (request proxy routing, cloud credits), where requests pass through the Processor's infrastructure. In this case, the Processor acts as a data processor, and the User acts as a controller.</p>

<h3>1.2. BYOK Mode (Bring Your Own Key)</h3>
<p>If the User uses <strong>their own API keys</strong> from third-party providers (OpenRouter, DeepInfra, etc.), requests are sent directly from the User's server to the provider. In this case, <strong>VibeCodeWP is not a Data Processor</strong>, has no access to the transmitted data, and bears no responsibility for its processing. The relationship is governed by the respective third-party provider's policy.</p>

<h3>1.3. Local Data</h3>
<p>Local data (chat history, logs, backups) stored in the User's WordPress database is processed <strong>exclusively by the User</strong>. The Processor has no access to it and does not act as its processor.</p>

<h3>1.4. Term of the DPA</h3>
<p>This DPA comes into force from the moment the User starts using VibeCodeWP cloud services and remains in effect until termination of the EULA or cessation of use of cloud services, whichever occurs first. The provisions of Sections 7 (Deletion and Return of Data), 8 (Audit), and 9 (Final Provisions) survive termination of the DPA.</p>
<hr>

<h2>2. NATURE AND PURPOSES OF PROCESSING</h2>
<p>The Processor processes personal data exclusively for the following purposes:</p>
<ul>
<li><strong>Provision of AI agent functionality</strong> (code generation, context analysis) via the cloud proxy.</li>
<li><strong>Management of the User's account</strong>, billing, and support.</li>
<li><strong>Ensuring security</strong> and preventing fraud.</li>
</ul>
<p>The Processor <strong>does not process data for its own marketing purposes</strong> and does not use the User's data (prompts, code fragments) to train its own or third-party foundation AI models.</p>
<p><strong>Duration of processing:</strong> processing is carried out for the term of the DPA, unless otherwise required by applicable law (see Section 7).</p>
<hr>

<h2>3. CATEGORIES OF DATA AND DATA SUBJECTS</h2>
<h3>3.1. Data Subjects</h3>
<ul>
<li>Representatives of the User (site administrators, developers).</li>
<li>In exceptional cases — end users of the User's site, if their personal data was intentionally or accidentally included by the User in the prompt text.</li>
</ul>

<h3>3.2. Categories of Data</h3>
<ul>
<li><strong>Account data:</strong> name, email, IP address (for security), transaction history.</li>
<li><strong>Technical data:</strong> prompts, fragments of PHP/JS/CSS code, <code>theme.json</code> structure, names of active plugins and themes.</li>
</ul>

<h3>3.3. Prohibition on Special Categories of Data</h3>
<p>The User undertakes <strong>not to transfer</strong> to the Processor special categories of personal data (racial or ethnic origin, political opinions, religious beliefs, biometric data, health data, sexual orientation, etc., Article 9 GDPR), as well as data constituting state, banking, commercial, or other legally protected secrets, without prior written agreement with the Processor.</p>
<p>If such data was transferred without agreement, the User bears full responsibility for the consequences of such transfer.</p>
<hr>

<h2>4. OBLIGATIONS OF THE PROCESSOR (VIBECODEWP)</h2>
<p>The Processor undertakes to:</p>

<h3>4.1. Processing on Documented Instructions</h3>
<p>Process personal data only on the basis of documented instructions from the User. <strong>Documented instruction is deemed to be:</strong></p>
<ul>
<li>(a) sending a prompt through the Plugin interface;</li>
<li>(b) an explicit request through the cloud proxy API;</li>
<li>(c) other actions of the User clearly aimed at processing data for the purposes of providing the service.</li>
</ul>
<p>The Processor will immediately notify the User if, in its opinion, an instruction violates applicable data protection legislation.</p>

<h3>4.2. Confidentiality</h3>
<p>Ensure the confidentiality of data and oblige its personnel having access to the data to observe strict confidentiality. Confidentiality obligations remain in force after termination of employment or contractual relations with the Processor.</p>

<h3>4.3. Security Measures (Article 32 GDPR)</h3>
<p>Implement appropriate technical and organizational security measures in accordance with Article 32 GDPR, including:</p>
<ul>
<li>encryption of data in transit (TLS) and at rest;</li>
<li>encryption of API keys in the database;</li>
<li>role-based access control (RBAC) and the principle of least privilege;</li>
<li>regular backups and restoration testing;</li>
<li>security monitoring and access logging;</li>
<li>regular vulnerability testing and component updates;</li>
<li>personnel training on data protection.</li>
</ul>

<h3>4.4. Data Breach Notification</h3>
<p>Notify the User without undue delay, but no later than <strong>48 (forty-eight) hours</strong> after the Processor becomes aware of a personal data breach.</p>
<p><strong>The notification must contain:</strong></p>
<ul>
<li>description of the nature of the breach;</li>
<li>categories and approximate number of affected data subjects;</li>
<li>categories and approximate number of affected records;</li>
<li>possible consequences of the breach;</li>
<li>measures taken or proposed to address and mitigate the consequences;</li>
<li>contact person for further information.</li>
</ul>
<p>The Processor provides reasonable assistance to the User in fulfilling its obligations to notify supervisory authorities and data subjects in accordance with Articles 33–34 GDPR.</p>

<h3>4.5. Assistance in Exercising Data Subject Rights</h3>
<p>Provide reasonable assistance to the User in fulfilling data subject requests for access, rectification, erasure, restriction of processing, and data portability (Articles 15–20 GDPR).</p>

<h3>4.6. Assistance in Data Protection Impact Assessment (DPIA)</h3>
<p>Provide reasonable assistance to the User in conducting a Data Protection Impact Assessment (DPIA) to the extent necessary to comply with Article 35 GDPR, including providing information on processing measures and safeguards.</p>
<hr>

<h2>5. ENGAGEMENT OF SUB-PROCESSORS</h2>
<h3>5.1. General Consent</h3>
<p>The User gives <strong>general consent</strong> to the Processor engaging sub-processors for the provision of cloud services.</p>

<h3>5.2. Current List of Sub-Processors</h3>
<table style="width:100%; border-collapse:collapse; margin:15px 0;">
<thead><tr style="border-bottom:2px solid var(--vibewp-border,#ddd);">
<th style="text-align:left; padding:8px;">Category</th>
<th style="text-align:left; padding:8px;">Sub-Processor</th>
<th style="text-align:left; padding:8px;">Location</th>
</tr></thead>
<tbody>
<tr style="border-bottom:1px solid var(--vibewp-border,#eee);"><td style="padding:8px;">Hosting and infrastructure</td><td style="padding:8px;">Interserver</td><td style="padding:8px;">USA (California)</td></tr>
<tr style="border-bottom:1px solid var(--vibewp-border,#eee);"><td style="padding:8px;">Payment gateways</td><td style="padding:8px;">Stripe</td><td style="padding:8px;">USA / Ireland</td></tr>
<tr style="border-bottom:1px solid var(--vibewp-border,#eee);"><td style="padding:8px;">AI providers (cloud proxy)</td><td style="padding:8px;">OpenRouter</td><td style="padding:8px;">USA</td></tr>
<tr style="border-bottom:1px solid var(--vibewp-border,#eee);"><td style="padding:8px;">AI providers (cloud proxy)</td><td style="padding:8px;">DeepInfra</td><td style="padding:8px;">USA</td></tr>
<tr style="border-bottom:1px solid var(--vibewp-border,#eee);"><td style="padding:8px;">AI providers (cloud proxy)</td><td style="padding:8px;">OpenAI</td><td style="padding:8px;">USA</td></tr>
<tr><td style="padding:8px;">AI providers (cloud proxy)</td><td style="padding:8px;">Anthropic</td><td style="padding:8px;">USA</td></tr>
</tbody>
</table>
<p>The current list is always available at: <a href="https://vibecodewp.pro/dpa">https://vibecodewp.pro/dpa</a></p>

<h3>5.3. Responsibility for Sub-Processors</h3>
<p>The Processor bears <strong>full responsibility</strong> to the User for the performance by sub-processors of their data protection obligations to the same extent as if the processing were carried out by the Processor itself.</p>

<h3>5.4. Changes to the List of Sub-Processors</h3>
<p>When changing the list of sub-processors, the Processor will notify the User at least <strong>14 (fourteen) days</strong> before the changes take effect, giving the User the right to object.</p>
<p><strong>Consequences of objection:</strong> if the User objects to a new sub-processor on reasonable grounds, the Processor will:</p>
<ul>
<li>(a) propose an alternative solution without engaging such sub-processor; or</li>
<li>(b) grant the User the right to terminate the DPA and cease using the relevant cloud services without penalty.</li>
</ul>
<hr>

<h2>6. INTERNATIONAL DATA TRANSFERS</h2>
<p>The User understands and agrees that some sub-processors (in particular, AI model providers, hosting providers) may be located outside the European Economic Area (EEA) or the Russian Federation.</p>
<p>The Processor guarantees that such transfer is carried out <strong>only with appropriate legal bases</strong>, such as:</p>
<ul>
<li><strong>Adequacy decision of the European Commission</strong> (including the EU-US Data Privacy Framework for certified organizations);</li>
<li><strong>Standard Contractual Clauses (SCC)</strong> approved by the European Commission (Decision 2021/914);</li>
<li><strong>Other lawful transfer mechanisms</strong> provided for by Chapter V GDPR.</li>
</ul>
<p>Where necessary, the Processor applies <strong>additional safeguards</strong>: encryption, pseudonymization, and minimization of transmitted data.</p>
<p>A copy of the applicable safeguards may be provided to the User upon request.</p>
<hr>

<h2>7. DELETION AND RETURN OF DATA UPON TERMINATION</h2>
<h3>7.1. Obligations of the Processor</h3>
<p>Upon termination of the EULA, cessation of use of cloud services, or upon a reasonable request of the User, the Processor shall, within <strong>30 (thirty) calendar days</strong>:</p>
<ul>
<li>delete all personal data of the User from its servers; or</li>
<li>return it to the User in a structured, machine-readable format.</li>
</ul>

<h3>7.2. Exception</h3>
<p>The Processor may retain data for the period necessary to comply with applicable legal requirements (e.g., accounting, tax records) or to protect against legal claims. In this case, the data is stored in isolation and is not processed for any other purposes.</p>

<h3>7.3. Confirmation of Deletion</h3>
<p>Upon the User's request, the Processor provides written confirmation of data deletion (certificate of deletion).</p>
<hr>

<h2>8. AUDIT AND INSPECTIONS</h2>
<h3>8.1. Documentary Evidence</h3>
<p>Upon a reasonable request of the User, the Processor will provide the necessary documentation (e.g., security reports, certificates, testing results) confirming compliance with this DPA.</p>

<h3>8.2. Right to Audit</h3>
<p>The User has the right to audit the Processor's compliance with its obligations under this DPA — independently or through an authorized auditor bound by confidentiality obligations.</p>
<p><strong>Conditions for conducting the audit:</strong></p>
<ul>
<li>no more than <strong>once per year</strong> (except when the audit is required by a supervisory authority or in connection with a security incident);</li>
<li>with at least <strong>30 (thirty) days'</strong> prior notice to the Processor;</li>
<li>during business hours and in a manner that does not disrupt the Processor's normal operations;</li>
<li>at the User's expense;</li>
<li>subject to the Processor's trade secrets and the signing of a confidentiality agreement.</li>
</ul>

<h3>8.3. Audit Required by Law</h3>
<p>Direct audits of the Processor's infrastructure are also permitted in cases expressly provided for by applicable law or by a competent authority's requirement.</p>
<hr>

<h2>9. LIABILITY</h2>
<h3>9.1. Liability of the Processor</h3>
<p>The Processor is liable for damage caused by processing that violates this DPA or applicable data protection legislation.</p>

<h3>9.2. Liability of the User</h3>
<p>The User is responsible for:</p>
<ul>
<li>the lawfulness of transferring data to the Processor;</li>
<li>having appropriate legal bases for processing;</li>
<li>compliance with the prohibition on transferring special categories of data (Section 3.3);</li>
<li>the accuracy and relevance of the transferred data.</li>
</ul>

<h3>9.3. Limitation of Liability</h3>
<p>The aggregate liability of the Processor under this DPA is limited in accordance with Section 6 of the EULA, unless applicable law provides otherwise.</p>
<hr>

<h2>10. FINAL PROVISIONS</h2>
<h3>10.1. Priority of the DPA</h3>
<p>In the event of a conflict between the terms of this DPA and the EULA/Privacy Policy <strong>on matters of personal data processing, this DPA shall prevail</strong>.</p>

<h3>10.2. Applicable Law</h3>
<p>This DPA is governed by the law specified in the applicable law section of the EULA, taking into account the mandatory provisions of the GDPR for data subjects located in the EEA.</p>

<h3>10.3. Changes to the DPA</h3>
<p>Changes to this DPA are made in the manner provided for in Section 9 of the EULA. The User is notified of material changes affecting data processing at least 14 days in advance.</p>

<h3>10.4. Severability</h3>
<p>If any provision of this DPA is held invalid, the remaining provisions shall remain in force.</p>
<hr>

<h2>11. CONTACT INFORMATION</h2>
<p>Data protection contact person:</p>
<ul>
<li><strong>Email:</strong> vibecodewp@gmail.com</li>
<li><strong>Postal address:</strong> Oilimpex s.r.o., Csl. armady 371/11, 160 00 Praha-6, Czech Republic</li>
<li><strong>Website:</strong> <a href="https://vibecodewp.pro">https://vibecodewp.pro</a></li>
</ul>
<hr>

<h2>ANNEX A. LIST OF SECURITY MEASURES</h2>
<p>In accordance with Section 4.3 of this DPA, the Processor applies the following measures:</p>
<table style="width:100%; border-collapse:collapse; margin:15px 0;">
<thead><tr style="border-bottom:2px solid var(--vibewp-border,#ddd);">
<th style="text-align:left; padding:8px;">Category</th>
<th style="text-align:left; padding:8px;">Measures</th>
</tr></thead>
<tbody>
<tr style="border-bottom:1px solid var(--vibewp-border,#eee);"><td style="padding:8px;">Encryption</td><td style="padding:8px;">TLS 1.2+ in transit; AES-256-CBC for API keys at rest</td></tr>
<tr style="border-bottom:1px solid var(--vibewp-border,#eee);"><td style="padding:8px;">Access control</td><td style="padding:8px;">RBAC, principle of least privilege</td></tr>
<tr style="border-bottom:1px solid var(--vibewp-border,#eee);"><td style="padding:8px;">Monitoring</td><td style="padding:8px;">Access logging, anomaly alerts</td></tr>
<tr style="border-bottom:1px solid var(--vibewp-border,#eee);"><td style="padding:8px;">Backup</td><td style="padding:8px;">Regular backups, restoration testing</td></tr>
<tr style="border-bottom:1px solid var(--vibewp-border,#eee);"><td style="padding:8px;">Vulnerability management</td><td style="padding:8px;">Regular scans, updates, patching</td></tr>
<tr><td style="padding:8px;">Physical security</td><td style="padding:8px;">Data center protection (via sub-processors)</td></tr>
</tbody>
</table>
<hr>
<p><strong>© 2026 Oilimpex s.r.o. All rights reserved.</strong></p>
