<?php // app/Features/Auth/views/verify.php ?>
<?php $this->layout('layout'); ?>
<section class="auth-card">
  <h1><?= \App\Lang::t('auth.verify.heading') ?></h1>
  <p class="lede"><?= $this->e(\App\Lang::t('auth.verify.lede_password', ['name' => $penname])) ?></p>
  <?php if ($error !== null): ?><p id="form-error" role="alert"><?= $this->e($error) ?></p><?php endif; ?>
  <form method="post" action="/auth/activate">
    <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
    <input type="hidden" name="token" value="<?= $this->e($token) ?>">
    <label><?= \App\Lang::t('auth.reset.new_password') ?> <input type="password" name="password" minlength="8" required autocomplete="new-password"<?= $error !== null ? ' aria-describedby="form-error"' : '' ?>></label>
    <button><?= \App\Lang::t('auth.verify.submit') ?></button>
  </form>
</section>
