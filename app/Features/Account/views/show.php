<?php // app/views/account/show.php ?>
<?php $this->layout('layout'); ?>
<?php // The member's Library (the header's right-edge link, comp T2/D3): the
     // reading shelf leads, then the member's own work and follows. Profile
     // and preference forms live on /account/settings, linked from the head. ?>
<section class="page">
  <header class="page-head">
    <h1><?= \App\Lang::t('account.library_heading') ?></h1>
    <p class="lede"><?= $this->e($me['a']) ?> <span class="lede-sub"><?= $this->e($me['b']) ?></span></p>
    <div class="page-actions"><a href="/account/settings"><?= \App\Lang::t('account.settings') ?></a><?php if (\App\Features::on('stats')): ?><a href="/stats"><?= \App\Lang::t('stats.link') ?></a><?php endif; ?>
      <form method="post" action="/auth/logout" class="inline"><input type="hidden" name="_token" value="<?= $this->e($csrf) ?>"><button type="submit" class="link-btn"><?= \App\Lang::t('nav.logout') ?></button></form></div>
  </header>
  <?php /* Every shelf is a row list: serif title on the left, its state on
       the right, the whole row one link. Empty shelves say what fills them. */ ?>
  <h2 class="section-label"><?= \App\Lang::t('account.continue_reading') ?></h2>
  <?php if ($progress === []): ?><p class="empty-state"><?= \App\Lang::t('account.nothing_progress') ?> <a href="/browse/recent"><?= \App\Lang::t('account.find_something') ?></a></p>
  <?php else: ?>
  <ul class="row-list">
    <?php foreach ($progress as $p): ?>
    <li><a href="/story/read/<?= $this->e($p['a']) ?>/<?= (int) $p['c'] ?>"><span class="row-title"><?= $this->e($p['b']) ?></span><span class="row-meta"><?= \App\Lang::t('account.chapter_of', ['n' => (int) $p['c'], 'm' => (int) $p['d']]) ?></span></a></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <h2 class="section-label"><?= \App\Lang::t('account.marked') ?></h2>
  <?php if ($marked === []): ?><p class="empty-state"><?= \App\Lang::t('account.nothing_marked') ?></p>
  <?php else: ?>
  <ul class="row-list">
    <?php foreach ($marked as $m): ?>
    <li><a href="/story/view/<?= $this->e($m['a']) ?>"><span class="row-title"><?= $this->e($m['b']) ?></span></a></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <h2 class="section-label" id="your-stories"><?= \App\Lang::t('account.your_stories') ?></h2>
<?= \App\Extension\Gate::slot('your_stories') ?>
  <?php if ($stories === []): ?><p class="empty-state"><?= \App\Lang::t('common.none_yet') ?></p>
  <?php else: ?>
  <ul class="row-list">
    <?php foreach ($stories as $s): ?>
    <li><a href="/story/<?= \App\ReadOnlyMode::locked() ? 'view' : 'edit' ?>/<?= $this->e($s['a']) ?>"><span class="row-title"><?= $this->e($s['b']) ?></span><span class="row-meta"><?= $s['c'] === '1' ? \App\Lang::t('account.published') : (($s['d'] ?? '0') === '1' ? (!empty($s['f']) ? \App\Lang::t('ed.account_scheduled', ['date' => $this->e(\App\Dates::format((string) $s['f']))]) : \App\Lang::t('account.draft')) : \App\Lang::t('account.in_review')) ?></span></a></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if (!\App\ReadOnlyMode::locked()): ?><p class="section-more"><a href="/story/new"><?= \App\Lang::t('nav.post_story') ?></a></p><?php endif; ?>
  <?php if (\App\Settings::on('series_on')): ?>
  <h2 class="section-label"><?= \App\Lang::t('account.your_series') ?></h2>
  <?php if ($seriesList !== []): ?>
  <ul class="row-list">
    <?php foreach ($seriesList as $s): ?>
    <li><a href="/series/view/<?= $this->e($s['a']) ?>"><span class="row-title"><?= $this->e($s['b']) ?></span><span class="row-meta"><?= \App\Lang::t('common.works_count', ['n' => (int) $s['c']]) ?><?= (int) $s['d'] > 0 ? ' · ' . \App\Lang::t('account.pending', ['n' => (int) $s['d']]) : '' ?> · <?= $this->e($s['e']) ?></span></a></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
  <?php if (!\App\ReadOnlyMode::locked()): ?><p class="section-more"><a href="/series/new"><?= \App\Lang::t('account.new_series') ?></a></p><?php endif; ?>
  <?php endif; ?>
  <p class="section-more"><a href="/subscriptions"><?= \App\Lang::t('subscriptions.account_link') ?></a></p>
  <h2 class="section-label"><?= \App\Lang::t('account.following') ?></h2>
  <?php if ($following === []): ?><p class="empty-state"><?= \App\Lang::t('account.nobody_yet') ?></p>
  <?php else: ?>
  <ul class="row-list follow-rows">
    <?php foreach ($following as $f): ?>
    <li>
      <span class="row-title"><?= $this->e($f['b']) ?></span>
      <span class="row-meta"><?= \App\Lang::t('account.stories_notify', ['n' => (int) $f['d'], 'mode' => $this->e($f['c'])]) ?></span>
      <?php if (!\App\ReadOnlyMode::locked()): ?><span class="row-actions">
        <form method="post" action="/follow/mode/<?= (int) $f['a'] ?>" class="inline">
          <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>"><button type="submit" class="link-btn"><?= \App\Lang::t('account.cycle_mode') ?></button>
        </form>
        <form method="post" action="/follow/stop/<?= (int) $f['a'] ?>" class="inline">
          <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>"><button type="submit" class="link-btn"><?= \App\Lang::t('account.unfollow') ?></button>
        </form>
      </span><?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
