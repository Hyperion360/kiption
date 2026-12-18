<?php $this->layout('layout'); ?>
<section class="auth-card">
<h1><?= \App\Lang::t('takedown.heading') ?></h1>
<p class="lede"><?= \App\Lang::t('takedown.lede') ?></p>
<p><?= \App\Lang::t('takedown.scope') ?></p>
<?php if (!empty($error)): ?><p class="error" role="alert"><?= \App\Lang::t($error) ?></p><?php endif; ?>
<form method="post" action="/takedown">
  <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
  <label><?= \App\Lang::t('takedown.url') ?> <input type="url" name="url" aria-describedby="takedown-url-help" required maxlength="2000" placeholder="https://" value="<?= $this->e($old['url'] ?? '') ?>"></label>
  <p class="hint" id="takedown-url-help"><?= \App\Lang::t('takedown.url_help') ?></p>
  <label><?= \App\Lang::t('takedown.name') ?> <input type="text" name="name" required maxlength="100" value="<?= $this->e($old['name'] ?? '') ?>"></label>
  <label><?= \App\Lang::t('takedown.email') ?> <input type="email" name="email" required maxlength="254" value="<?= $this->e($old['email'] ?? '') ?>"></label>
  <label><?= \App\Lang::t('takedown.signature') ?> <input type="text" name="signature" required maxlength="150" autocomplete="off" value="<?= $this->e($old['signature'] ?? '') ?>"></label>
  <label class="check"><input type="checkbox" name="good_faith" value="1" required> <?= \App\Lang::t('takedown.statement_good_faith') ?></label>
  <label class="check"><input type="checkbox" name="penalty" value="1" required> <?= \App\Lang::t('takedown.statement_penalty') ?></label>
  <?php if (($turnstileKey ?? '') !== ''): ?>
  <div class="cf-turnstile" data-sitekey="<?= $this->e($turnstileKey) ?>"></div>
  <noscript><p class="error"><?= \App\Lang::t('contact.noscript') ?></p></noscript>
  <script src="<?= \App\Turnstile::SCRIPT ?>" async defer></script>
  <?php endif; ?>
  <button type="submit"><?= \App\Lang::t('takedown.send') ?></button>
</form>
</section>
