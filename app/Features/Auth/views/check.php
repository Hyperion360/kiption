<?php // app/Features/Auth/views/check.php ?>
<?php $this->layout('layout'); ?>
<section class="auth-card">
  <h1><?= \App\Lang::t('auth.check.heading') ?></h1>
  <?php if (($error ?? null) !== null): ?><p class="error" role="alert"><?= $this->e($error) ?></p><?php endif; ?>
  <?php if (!empty($mailIssue)): ?>
    <p class="notice" role="status"><?= \App\Lang::t('auth.mail_not_sent') ?> <a href="/auth/forgot"><?= \App\Lang::t('auth.forgot.title') ?></a></p>
  <?php elseif (!empty($sent)): ?>
    <p class="notice" role="status"><?= \App\Lang::t('auth.check.resent') ?></p>
  <?php endif; ?>
  <p class="lede"><?= $this->e(\App\Lang::t('auth.check.lede', ['email' => $email])) ?></p>
  <form method="post" action="/auth/resend">
    <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
    <?php if ($to !== null): ?><input type="hidden" name="to" value="<?= $this->e($to) ?>"><?php endif; ?>
    <button class="btn-primary"><?= \App\Lang::t('auth.check.resend') ?></button>
  </form>
  <h2><?= \App\Lang::t('auth.check.change_heading') ?></h2>
  <form method="post" action="/auth/readdress">
    <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
    <?php if ($to !== null): ?><input type="hidden" name="to" value="<?= $this->e($to) ?>"><?php endif; ?>
    <label><?= \App\Lang::t('auth.check.new_email') ?> <input type="email" name="email" required autocomplete="email"></label>
    <button class="btn-secondary"><?= \App\Lang::t('auth.check.change') ?></button>
  </form>
  <p class="auth-links"><a href="/auth/login<?= $to !== null ? '?to=' . $this->e($to) : '' ?>"><?= \App\Lang::t('auth.back_to_login') ?></a></p>
</section>
