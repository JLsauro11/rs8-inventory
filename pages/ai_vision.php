<?php
declare(strict_types=1);
require_role('admin');
?>
<section class="card" data-rs8-ai-admin>
  <div class="eyebrow">ADMINISTRATION / DOCUMENT EXTRACTION</div>
  <h2>AI Vision</h2>
  <p class="note">Gemini and Groq extract documents for Receiving and Releasing. Inventory still requires operator verification. API keys never appear in the browser after saving.</p>
  <div role="status" aria-live="polite" data-ai-message class="note"></div>
  <form data-ai-settings method="post" action="ai_vision_api.php" autocomplete="off">
    <?=csrf()?>
    <input type="hidden" name="action" value="settings">
    <div class="rs8-ai-settings-grid">
      <?php foreach(['gemini'=>'Google Gemini','groq'=>'Groq'] as $provider=>$label):?>
      <fieldset class="rs8-ai-provider">
        <legend><?=h($label)?></legend>
        <p class="note" data-ai-key-state="<?=h($provider)?>">Checking configuration...</p>
        <label class="field"><span>New API key (leave blank to keep saved key)</span><input type="password" maxlength="512" name="<?=h($provider)?>_key" autocomplete="new-password" placeholder="Enter API key"></label>
        <label class="rs8-ai-check"><input type="checkbox" name="<?=h($provider)?>_enabled" value="yes"> Enable provider</label>
        <label class="rs8-ai-check"><input type="checkbox" name="<?=h($provider)?>_remove" value="yes"> Remove saved key</label>
      </fieldset>
      <?php endforeach;?>
    </div>
    <label class="rs8-ai-check"><input type="checkbox" name="approved" value="yes"><span>I confirm company approval to send document content to enabled AI providers and have checked that the API projects use the intended free plan. I understand provider data-use terms and quota/billing changes are outside RS8's control.</span></label>
    <p class="note">Gemini free-tier content may be used for product improvement. Verify <a href="https://ai.google.dev/gemini-api/terms" target="_blank" rel="noopener noreferrer">Google terms</a> and <a href="https://console.groq.com/docs/your-data" target="_blank" rel="noopener noreferrer">Groq data controls</a> before enabling company documents. Enable Zero Data Retention in Groq if available.</p>
    <details class="rs8-ai-provider" style="margin:12px 0"><summary>Account dashboard limits (optional)</summary>
      <p class="note">Enter exact values from the active Gemini project or Groq organization dashboard. Leave unknown values blank. These are display references; provider headers and API rate-limit responses control scan availability. Re-enter after changing API keys.</p>
      <div class="rs8-ai-table-wrap"><table><thead><tr><th>Model</th><th>RPM</th><th>RPD</th><th>TPM</th><th>TPD</th></tr></thead><tbody data-ai-limit-inputs></tbody></table></div>
    </details>
    <label class="field"><span>Confirm current Admin password</span><input type="password" name="admin_password" autocomplete="current-password" maxlength="256" required></label>
    <button type="submit" class="btn primary">Save Configuration</button>
  </form>
</section>
<section class="card" data-rs8-ai-usage>
  <div class="rs8-ai-heading"><div><h2>AI Model Usage</h2><p class="note">Priority order is shown below. Counters show RS8 attempts and provider-reported token usage only, not account-wide usage. Reference limits are labeled; provider response headers take priority.</p></div><button type="button" class="btn secondary" data-ai-refresh>Refresh</button></div>
  <p class="note">Only responding AI models are eligible for document scans. A failed or untested model is skipped until a successful Admin connection test. Click Refresh after a cooldown, then Test to restore the model. Refresh alone does not contact any AI provider.</p>
  <div class="rs8-ai-table-wrap"><table><thead><tr><th>Model / priority</th><th>Daily attempts / RPD</th><th>Minute attempts / RPM</th><th>Reported tokens today / TPD</th><th>Minute tokens / TPM</th><th>Status</th><th>Connection</th></tr></thead><tbody data-ai-models><tr><td colspan="7">Loading...</td></tr></tbody></table></div>
  <p class="note">Gemini daily RS8 reporting resets at midnight Pacific time; Groq daily RS8 reporting is a rolling 24 hours. Gemini usage shows reported input tokens; Groq shows reported combined tokens (provider quota accounting may differ, including cached tokens). Unreported usage is marked, not estimated. Groq RPD and TPM headers include account remaining/reset when supplied. Gemini exact project limits must be checked in AI Studio. The provider enforces actual quotas; no estimated local token reservation blocks a scan. HTTP 429 honors the provider retry interval when supplied, otherwise a short protective cooldown. Confirm your intended free-tier configuration; this application cannot verify billing tier or prevent charges on a paid account.</p>
  <p><a href="https://aistudio.google.com/rate-limit" target="_blank" rel="noopener noreferrer">Gemini rate limits</a> · <a href="https://console.groq.com/settings/limits" target="_blank" rel="noopener noreferrer">Groq rate limits</a></p>
  <button type="button" class="btn secondary" data-ai-clear-cache>Clear extraction cache</button>
  <p class="note">Complete native PDF and original-image extraction results may be reused for the exact same file for 24 hours. Browser-rendered Groq PDF batches do not populate the shared cache. Cache does not contain original file bytes and does not bypass duplicate, warehouse or stock checks. Clearing it does not delete inventory documents.</p>
</section>
