<?php // app/views/favorites/index.php ?>
<?php $this->layout('layout'); ?>
<section>
  <h1><?= \App\Lang::t('favorites.heading') ?></h1>
  <?php if (($error ?? null) !== null): ?><p class="error"><?= $this->e($error) ?></p><?php endif; ?>
  <?php if ($rows === []): ?><p class="chapter-meta"><?= \App\Lang::t('favorites.none') ?></p>
  <?php else: ?>
  <ul>
    <?php foreach ($rows as $r): ?>
      <li>
        <a href="/<?= $r['kind'] === 'series' ? 'series' : 'story' ?>/view/<?= $this->e($r['slug']) ?>"><?= $this->e($r['title']) ?></a>
        <?php if ($r['kind'] === 'series'): ?><span class="chapter-meta">(<?= \App\Lang::t('favorites.series') ?>)</span>
        <?php else: ?><span class="chapter-meta">(<?= \App\Lang::t('favorites.kudos_updated', ['n' => number_format((int) $r['kudos_count']), 'date' => $this->e(\App\Dates::format($r['updated_at']))]) ?>)</span><?php endif; ?>
        <p><?= $this->e($r['summary']) ?></p>
        <?php if ($r['note'] !== ''): ?><p class="fav-note"><?= nl2br($this->e($r['note'])) ?></p><?php endif; ?>
        <?php if (!\App\ReadOnlyMode::locked()): ?>
        <details>
          <summary><?= \App\Lang::t($r['note'] === '' ? 'favorites.add_note' : 'favorites.edit_note') ?></summary>
          <form method="post" action="/favorites/note/<?= (int) $r['id'] ?>">
            <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
            <label><?= \App\Lang::t('favorites.note_label') ?> <textarea name="note" rows="3" maxlength="5000"><?= $this->e($r['note']) ?></textarea></label>
            <button type="submit"><?= \App\Lang::t('favorites.save_note') ?></button>
          </form>
        </details>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
