<?php // app/views/lists/view.php ?>
<?php $this->layout('layout'); ?>
<section>
  <h1><?= $this->e($list['title']) ?></h1>
  <p class="chapter-meta">
    <?= \App\Lang::t('story.by') ?> <?= $this->render('user/_author_link', ['slug' => $list['owner_slug'], 'name' => $list['owner_penname']]) ?>
    | <?= \App\Lang::t('common.works_count', ['n' => number_format(count($items) + count($series))]) ?>
    | <?= \App\Lang::t('story.published') ?> <?= $this->e(\App\Dates::format((string) $list['created_at'])) ?>
    <?php if ((int) $list['is_public'] !== 1): ?>| <?= \App\Lang::t('lists.private_label') ?><?php endif; ?>
  </p>
  <?php if ($list['summary'] !== ''): ?><p><?= $this->e($list['summary']) ?></p><?php endif; ?>
  <?php if ($isOwner && !\App\ReadOnlyMode::locked()): ?>
  <p>
    <a href="/lists/edit/<?= $this->e($list['slug']) ?>"><?= \App\Lang::t('common.edit') ?></a>
    <form method="post" action="/lists/delete/<?= $this->e($list['slug']) ?>" class="inline">
      <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
      <button type="submit"><?= \App\Lang::t('common.delete') ?></button>
    </form>
  </p>
  <?php endif; ?>
  <ol>
    <?php foreach ($items as $it): ?>
      <li>
        <a href="/story/view/<?= $this->e($it['slug']) ?>"><?= $this->e($it['title']) ?></a>
        <?php if ((string) ($it['note'] ?? '') !== ''): ?><span class="chapter-meta"> - <?= $this->e($it['note']) ?></span><?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ol>
  <?php if ($series !== []): ?>
  <h2><?= \App\Lang::t('lists.series_heading') ?></h2>
  <ul>
    <?php foreach ($series as $it): ?>
      <li>
        <a href="/series/view/<?= $this->e($it['slug']) ?>"><?= $this->e($it['title']) ?></a>
        <?php if ((string) ($it['note'] ?? '') !== ''): ?><span class="chapter-meta"> - <?= $this->e($it['note']) ?></span><?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if ($items === [] && $series === []): ?><p class="chapter-meta"><?= \App\Lang::t('lists.empty') ?></p><?php endif; ?>
</section>
