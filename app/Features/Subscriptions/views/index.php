<?php // app/views/subscriptions/index.php ?>
<?php $this->layout('layout'); ?>
<section class="page">
  <header class="page-head">
    <h1><?= \App\Lang::t('subscriptions.heading') ?></h1>
    <p><?= \App\Lang::t('subscriptions.lede') ?></p>
  </header>
  <?php if ($rows === []): ?><p class="empty-state"><?= \App\Lang::t('subscriptions.none') ?> <a href="/browse"><?= \App\Lang::t('subscriptions.browse') ?></a></p>
  <?php else: ?>
  <ul class="row-list follow-rows">
    <?php foreach ($rows as $r): ?>
    <li>
      <a class="row-title" href="/<?= $r['kind'] === 'series' ? 'series' : 'story' ?>/view/<?= $this->e($r['slug']) ?>"><?= $this->e($r['title']) ?></a>
      <span class="row-meta"><?= \App\Lang::t($r['kind'] === 'series' ? 'subscriptions.row_series' : 'subscriptions.row_story', ['mode' => \App\Lang::t('subscriptions.mode_' . $r['notify_mode'])]) ?></span>
      <?php if (!\App\ReadOnlyMode::locked()): ?><span class="row-actions">
        <form method="post" action="/subscriptions/mode/<?= (int) $r['id'] ?>" class="inline">
          <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>"><button type="submit" class="link-btn"><?= \App\Lang::t('subscriptions.cycle') ?></button>
        </form>
        <form method="post" action="/subscriptions/stop/<?= (int) $r['id'] ?>" class="inline">
          <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>"><button type="submit" class="link-btn"><?= \App\Lang::t('subscriptions.stop') ?></button>
        </form>
      </span><?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
