<?php // app/Features/Auth/views/verify.php ?>
<?php $this->layout('layout'); ?>
<section class="auth-card">
  <h1><?= \App\Lang::t('auth.verify.heading') ?></h1>
  <?php if ($penname !== null): ?>
    <p class="lede"><?= $this->e(\App\Lang::t('auth.verify.lede', ['name' => $penname])) ?></p>
    <form method="post" action="/auth/activate">
      <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
      <input type="hidden" name="token" value="<?= $this->e($token) ?>">
      <button><?= \App\Lang::t('auth.verify.submit') ?></button>
    </form>
  <?php else: ?>
    <p class="notice" role="alert"><?= \App\Lang::t('auth.verify.expired') ?></p>
    <p class="auth-links"><a href="/auth/login"><?= \App\Lang::t('nav.login') ?></a><?php if (\App\Posting::registrationOpen()): ?> <a href="/auth/register"><?= \App\Lang::t('auth.to_post_register') ?></a><?php endif; ?></p>
  <?php endif; ?>
</section>
