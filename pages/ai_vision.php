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
  <div class="rs8-ai-heading"><div><h2>AI Model Usage</h2><p class="note">RS8 usage / limit. Busy models skip and recover automatically.</p></div><button type="button" class="btn secondary" data-ai-refresh>Refresh</button></div>
  <div class="rs8-ai-table-wrap rs8-ai-usage-table"><table><thead><tr><th>AI Model</th><th>Requests / day</th><th>Requests / min</th><th>Tokens / day</th><th>Tokens / min</th><th>Status</th><th>Action</th></tr></thead><tbody data-ai-models><tr><td colspan="7">Loading...</td></tr></tbody></table></div>
  <p class="note rs8-ai-legend">* Reference limit (unverified) · † Some token usage unreported · — Limit unknown</p>
  <div class="rs8-ai-usage-footer"><details class="rs8-ai-technical"><summary>Technical details &amp; rate limits</summary>
    <div data-ai-technical-models></div>
    <p class="note">RS8 counts its own API attempts and reported tokens, not all account activity. Limits from provider headers take priority over dashboard entries and reference numbers. Gemini reports input tokens and resets its daily reporting at midnight Pacific; Groq reports combined tokens over a rolling 24 hours. Actual quota accounting may differ. Providers enforce their own quotas; HTTP 429 applies a cooldown. Refresh reads saved status only. Provider busy (503) is automatically retested after 5, 10, then 15 minutes while a scanning form or this page is active; longer provider retry intervals are respected. Each probe uses one request. Test remains available for other errors. A model returns only after a successful JSON response. Verify the active project and intended free tier in the provider console; paid accounts may incur charges.</p>
    <p><a href="https://aistudio.google.com/rate-limit" target="_blank" rel="noopener noreferrer">Gemini rate limits</a> · <a href="https://console.groq.com/settings/limits" target="_blank" rel="noopener noreferrer">Groq rate limits</a></p>
    <p class="note">Complete native PDF and original-image extraction results may be reused for 24 hours. Browser-rendered Groq PDF batches do not populate the shared cache. Cache contains no original file bytes and cannot bypass duplicate, warehouse or stock checks. Clearing it does not delete inventory documents.</p>
  </details><button type="button" class="btn secondary" data-ai-clear-cache>Clear extraction cache</button></div>
</section>
