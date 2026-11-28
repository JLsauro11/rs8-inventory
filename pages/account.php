<?php
$user=one('SELECT id,full_name,username,role,is_active,last_login,created_at FROM users WHERE id=?',[u_id()]);
if (!$user) throw new RuntimeException('Unable to load your account.');
$initial=strtoupper(substr($user['full_name'],0,1));
$myLocations=is_role('admin')?'All location':implode(', ',array_column(warehouse_options(),'name'));
if (!$myLocations) $myLocations='No assigned warehouse';
?>
<div class="account-hero card">
  <div class="account-hero-body">
    <div class="account-avatar"><?=h($initial)?></div>
    <div><div class="eyebrow">PERSONAL WORKSPACE</div><h2><?=h($user['full_name'])?></h2><p>@<?=h($user['username'])?> · <?=h(nice_status($user['role']))?></p></div>
  </div>
  <div class="account-status"><span class="security-dot"></span> Active account</div>
</div>
<div class="grid-2 account-settings-grid">
  <section class="card">
    <div class="card-head"><div><h3>Profile Information</h3><p>Your personal login name and account details</p></div><span class="tag">MY ACCOUNT</span></div>
    <div class="settings-item"><span>Full name</span><b><?=h($user['full_name'])?></b></div>
    <div class="settings-item"><span>Username</span><b>@<?=h($user['username'])?></b></div>
    <div class="settings-item"><span>Role / permissions</span><b><?=h(nice_status($user['role']))?></b></div>
    <div class="settings-item"><span>Authorized warehouse(s)</span><b><?=h($myLocations)?></b></div>
    <div class="settings-item"><span>Member since</span><b><?=fmt_date($user['created_at'])?></b></div>
    <p class="note">To change your name or username, confirm your current password. Role permissions can only be edited by an administrator.</p>
    <?=form_open('account_profile','stack-form')?>
      <?=field('Full name','full_name','text',(string)$user['full_name'],true,'autocomplete="name"')?>
      <?=field('Username','username','text',(string)$user['username'],true,'autocomplete="username" pattern="[A-Za-z0-9._-]{3,80}" minlength="3"')?>
      <?=field('Current password to authorize changes','current_password','password','',true,'autocomplete="current-password"')?>
      <button type="submit" class="btn primary">Edit profile →</button>
    </form>
  </section>
  <section class="card" data-rs8-help-anchor="account-security">
    <div class="card-head"><div><h3>Security & Password</h3><p>Keep warehouse transactions protected</p></div><span class="tag">ACCOUNT SECURITY</span></div>
    <div class="security-feature" data-rs8-info-for="account-security" data-rs8-help-title="Password safety"><span class="security-feature-icon">✦</span><div><b>Secure password</b><p>Updating your password requires your current password and a new password with at least 6 characters (12+ recommended for stronger security).</p></div></div>
    <div class="settings-item"><span>Last sign in</span><b><?=fmt_date($user['last_login'])?></b></div>
    <div class="settings-item"><span>Account status</span><?=badge($user['is_active']?'active':'inactive')?></div>
    <?=form_open('account_password','stack-form')?>
      <?=field('Current password','current_password','password','',true,'autocomplete="current-password"')?>
      <?=field('New password (minimum 6 characters)','new_password','password','',true,'minlength="6" autocomplete="new-password"')?>
      <?=field('Confirm new password','confirm_password','password','',true,'minlength="6" autocomplete="new-password"')?>
      <button type="submit" class="btn secondary">Change password →</button>
    </form>
    <p class="note">Password updates affect future logins. Contact your administrator if you suspect your account has been accessed without authorization.</p>
  </section>
</div>
