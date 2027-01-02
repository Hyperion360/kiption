<?php // app/views/auth/register.php ?>
<?php $this->layout('layout'); ?>
<section class="auth-card">
  <h1><?= \App\Lang::t('auth.register.heading') ?></h1>
  <?php if (!empty($to)): ?><p class="notice"><?= \App\Lang::t(($to === 'post' ? 'auth.register.to_post' : 'auth.register.to_continue') . (($mode ?? '') === 'verify' ? '' : '_direct')) ?></p><?php endif; ?>
  <?php if (($error ?? null) !== null): ?><p class="error"><?= $this->e($error) ?></p><?php endif; ?>
  <form method="post" action="/auth/store">
    <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
    <?php if (!empty($to)): ?><input type="hidden" name="to" value="<?= $this->e($to) ?>"><?php endif; ?>
    <label><?= \App\Lang::t('auth.register.penname') ?> <input name="penname" required minlength="2" maxlength="40" aria-describedby="penname-hint" value="<?= $this->e($penname ?? '') ?>"></label>
    <p id="penname-hint" class="hint"><?= \App\Lang::t('auth.register.penname_hint') ?></p>
    <label><?= \App\Lang::t('auth.email') ?> <input type="email" name="email" required value="<?= $this->e($email ?? '') ?>"></label>
    <label><?= \App\Lang::t('auth.password') ?> <input type="password" name="password" required minlength="8" autocomplete="new-password"></label>
    <div hidden aria-hidden="true"><label><?= \App\Lang::t('auth.register.leave_empty') ?> <input type="text" name="homepage" value="" tabindex="-1" autocomplete="off"></label></div>
    <input type="hidden" name="form_ts" value="<?= $this->e($stamp ?? '') ?>">
    <?php if (!empty($question)): ?>
      <label><?= $this->e($question) ?> <input name="check_answer" required maxlength="100" autocomplete="off"></label>
    <?php endif; ?>
    <?php if (($mode ?? '') === 'invite'): ?>
      <label><?= \App\Lang::t('auth.register.invite_code') ?> <input name="invite" required value="<?= $this->e($invite ?? '') ?>"></label>
    <?php endif; ?>
    <button type="submit"><?= \App\Lang::t('auth.register.submit') ?></button>
  </form>
  <?php if (!empty($terms_url)): ?>
  <p class="auth-terms"><?php if (\App\FooterLegal::linkable($terms_url)): ?><?= \App\Lang::t('auth.terms_pre') ?> <a href="<?= $this->e($terms_url) ?>"<?= \App\ExternalLinks::rel($terms_url) ?>><?= \App\Lang::t('auth.terms_label') ?></a>.<?php else: ?><?= \App\Lang::t('auth.terms_link', ['terms' => \App\Lang::t('auth.terms_label')]) ?><?php endif; ?></p>
  <?php endif; ?>
  <p class="auth-links"><span><?= \App\Lang::t('auth.register.have_account') ?> <a href="/auth/login<?= empty($to) ? '' : '?to=' . $this->e($to) ?>"><?= \App\Lang::t('nav.login') ?></a>.</span></p>
</section>
