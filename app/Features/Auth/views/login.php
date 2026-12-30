<?php $this->layout('layout'); ?>
<section class="auth-card" data-js-module="draft-cleanup">
<h1><?= \App\Lang::t('auth.login.heading') ?></h1>
<p class="lede"><?= \App\Lang::t('auth.login.lede') ?></p>
<?php $q = empty($to) ? '' : '?to=' . $this->e($to); ?>
<?php if (!empty($to) && !\App\ReadOnlyMode::on()): ?><p class="notice"><?= \App\Lang::t(($to === 'post' ? 'auth.to_post' : 'auth.to_continue') . (($registration ?? '') === 'invite' ? '_invite' : '')) ?><?php if (\App\Posting::registrationOpen()): ?> <a href="/auth/register<?= $q ?>"><?= \App\Lang::t('auth.to_post_register') ?></a><?php endif; ?></p><?php endif; ?>
<?php if ($error): ?><p id="form-error" role="alert"><?= $this->e($error) ?></p><?php endif; ?>
<form method="post" action="/auth/attempt">
  <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
  <?php if (!empty($to)): ?><input type="hidden" name="to" value="<?= $this->e($to) ?>"><?php endif; ?>
  <label><?= \App\Lang::t('auth.email') ?> <input type="email" name="email" required autocomplete="email"<?= isset($error) ? ' aria-describedby="form-error"' : '' ?>></label>
  <label><?= \App\Lang::t('auth.password') ?> <input type="password" name="password" required autocomplete="current-password"<?= isset($error) ? ' aria-describedby="form-error"' : '' ?>></label>
  <button><?= \App\Lang::t('auth.login.heading') ?></button>
</form>
<p class="auth-links"><a href="/auth/forgot"><?= \App\Lang::t('auth.login.forgot') ?></a> <a href="/auth/link<?= $q ?>"><?= \App\Lang::t('auth.login.link') ?></a><?php if (empty($to) && ($registration ?? '') !== 'closed' && !\App\ReadOnlyMode::on()): ?> <a href="/auth/register"><?= \App\Lang::t('auth.login.create') ?></a><?php endif; ?></p>
</section>
