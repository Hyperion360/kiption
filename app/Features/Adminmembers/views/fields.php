<?php // app/views/adminmembers/fields.php ?>
<?php $this->layout('layout'); ?>
<section>
  <h1><?= \App\Lang::t('adminmembers.fields_heading') ?></h1>
  <p class="lede"><?= \App\Lang::t('adminmembers.fields_lede', ['name' => $this->e((string) ($member['penname'] ?? '') === '' ? $member['email'] : $member['penname'])]) ?></p>
  <?php if (!empty($error)): ?><p class="error" role="alert"><?= $error /* lang text; the label inside is already escaped */ ?></p><?php endif; ?>
  <?php if ($fields === []): ?>
  <p class="chapter-meta"><?= \App\Lang::t('adminmembers.fields_none') ?></p>
  <?php else: ?>
  <form method="post" class="form-card" action="/adminmembers/setfields/<?= (int) $member['id'] ?>">
    <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
    <?php foreach ($fields as $f): ?>
    <?php if ($f['type'] === 'yesno'): ?>
    <input type="hidden" name="field[<?= (int) $f['id'] ?>]" value="0">
    <label><input type="checkbox" value="1" name="field[<?= (int) $f['id'] ?>]"<?= $f['value'] === '1' ? ' checked' : '' ?>> <?= $this->e($f['label']) ?></label>
    <?php else: ?>
    <label><?= $this->e($f['label']) ?> <input type="<?= $f['type'] === 'url' ? 'url' : 'text' ?>" maxlength="<?= $f['type'] === 'url' ? \App\ProfileFields::MAX_URL : \App\ProfileFields::MAX_TEXT ?>" name="field[<?= (int) $f['id'] ?>]" value="<?= $this->e($f['value']) ?>"></label>
    <?php endif; ?>
    <?php endforeach; ?>
    <button type="submit"><?= \App\Lang::t('adminmembers.fields_save') ?></button>
  </form>
  <?php endif; ?>
  <p><a href="/adminmembers"><?= \App\Lang::t('adminmembers.fields_back') ?></a></p>
</section>
