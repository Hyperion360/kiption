<?php // Keep the first destination visible and long menus usable without scripts.
$inline = count($headerLinks) > 2 ? 1 : 2;
foreach (array_slice($headerLinks, 0, $inline, true) as $url => $label): ?>
      <a class="nav-wide nav-custom" href="<?= $this->e($url) ?>"><?= $this->e($label) ?></a>
<?php endforeach; ?>
<?php if (count($headerLinks) > $inline): ?>
      <details class="nav-extra" name="site-menus">
        <summary><?= \App\Lang::t('nav.more') ?></summary>
        <div>
<?php foreach (array_slice($headerLinks, $inline, null, true) as $url => $label): ?>
          <a href="<?= $this->e($url) ?>"><?= $this->e($label) ?></a>
<?php endforeach; ?>
        </div>
      </details>
<?php endif; ?>
