<?php /* The "Post As" choices: the account's pen name, then each extra one. $pseuds: id => name; $selected: id or 0. */ ?>
<option value="0"><?= $this->e(\App\Lang::t('story.post_as_penname')) ?></option>
<?php foreach ($pseuds as $id => $name): ?>
<option value="<?= (int) $id ?>"<?= (int) $selected === (int) $id ? ' selected' : '' ?>><?= $this->e($name) ?></option>
<?php endforeach; ?>
