<?php // app/Features/Queue/views/preview.php: a waiting story, for the moderator deciding on it ?>
<?php $this->layout('layout'); ?>
<article class="queue-page">
  <p><a href="/queue?tab=stories"><?= \App\Lang::t('queue.back') ?></a></p>
  <h1><?= $this->e($rows[0]['title']) ?></h1>
  <p class="lede"><?= \App\Lang::t('story.by') ?> <?= $this->e((string) $rows[0]['penname']) ?></p>
  <?php if ((string) $rows[0]['summary'] !== ''): ?><p class="summary"><?= $this->e($rows[0]['summary']) ?></p><?php endif; ?>
  <div class="prose"><?= \App\Markdown::render((string) $rows[0]['notes']) ?></div>
  <?php foreach ($rows as $c): if ($c['position'] === null) continue; ?>
  <h2><?= \App\Lang::t('story.chapter_n', ['n' => (int) $c['position']]) ?><?= trim((string) $c['ch_title']) === '' ? '' : ': ' . $this->e((string) $c['ch_title']) ?></h2>
  <div class="prose">
    <?= \App\Markdown::render((string) $c['notes_before']) ?>
    <?= \App\Markdown::render((string) $c['content'], false, \App\Settings::on('chapter_images_on')) ?>
    <?= \App\Markdown::render((string) $c['notes_after']) ?>
  </div>
  <?php endforeach; ?>
  <p><a href="/queue?tab=stories"><?= \App\Lang::t('queue.back') ?></a></p>
</article>
