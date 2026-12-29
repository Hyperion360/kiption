<?php // app/Features/Story/views/comic.php ?>
<?php /* The comic reader. Scroll Down stacks the pages and appends further episodes like the text reader; the two
       page views are a scroll-snap strip, one page a screen, with plain anchor links, so everything here works with
       scripting off. */
     $this->layout('layout');
     $member = (int) ($me ?? 0) !== 0;
     $paged = $view !== 'scroll';
     $bookmarked = false;
     $titles = [];
     foreach ($chapters as $c) { $titles[(int) $c['position']] = (string) $c['title']; }
     foreach ($bookmarks as $b) {
         if ($b['position'] !== null && (int) $b['position'] === (int) $position) { $bookmarked = true; break; }
     }
     $base = '/story/read/' . $story['slug'] . '/';
     $line = \App\Comic::line((string) ($chapter['title'] ?? ''), (int) $position);
     $unit = [
         'story' => $story, 'chapter' => $chapter, 'position' => $position, 'total' => $total, 'prev' => $prev, 'next' => $next,
         'titles' => $titles, 'csrf' => $csrf, 'member' => $member, 'bookmarked' => $bookmarked, 'pct_start' => $pct_start,
         'pct_end' => $pct_end, 'gated' => $gated, 'scroll_stop' => $scroll_stop, 'episode' => $episode, 'date' => $date,
         'view' => $view, 'turn' => $turn,
     ];
     $bm = ['member' => $member, 'story' => $story, 'position' => $position, 'bookmarked' => $bookmarked, 'csrf' => $csrf];
     $viewIcon = '<svg class="bar-icon" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round" aria-hidden="true"><path d="M4 5h7v14H4zM13 5h7v14h-7z"/></svg>';
     $views = [
         'scroll' => ['comic.view_scroll', 'comic.view_scroll_note'],
         'ltr' => ['comic.view_ltr', 'comic.view_page_note'],
         'rtl' => ['comic.view_rtl', 'comic.view_page_note'],
     ]; ?>
<div class="reader comic<?= $paged ? ' comic-paged' : '' ?><?= $view === 'rtl' ? ' comic-rtl' : '' ?>" data-js-module="keys<?= $paged ? '' : ' panes' ?> comic"
     data-comic="<?= (int) $story['id'] ?>"
     data-prev="<?= $this->e($prev !== null ? $base . (int) $prev : '') ?>"
     data-next="<?= $this->e($next !== null ? $base . (int) $next : '') ?>"
     data-next-url="<?= $this->e(!$paged && $next !== null && empty($scroll_stop) ? '/story/fragment/' . $story['slug'] . '/' . (int) $next : '') ?>">
  <header class="reader-head">
    <a class="rt-brand" href="/"><?= $this->e(\App\SiteName::get()) ?></a>
    <span class="rt-divider" aria-hidden="true"></span>
    <a class="reader-back" href="/story/view/<?= $this->e($story['slug']) ?>" aria-label="<?= $this->e(\App\Lang::t('reader.back_to_story')) ?>">←</a>
    <div class="reader-titles"><a class="rt-story" href="/story/view/<?= $this->e($story['slug']) ?>"><?= $this->e($story['title']) ?></a>
      <span class="rt-chapter"><?= $this->e($line) ?></span></div>
    <span class="rt-by"><?= \App\Lang::t('story.by') ?> <?= $this->e($story['penname']) ?></span>
    <span class="reader-pct" data-js="reader-pct"><?= (int) $pct_end ?>%</span>
    <nav class="rt-ctls" aria-label="<?= $this->e(\App\Lang::t('reader.bar_aria')) ?>">
      <a class="rt-ctl" href="#contents"><span class="ctl-bars" aria-hidden="true"><span></span><span></span><span></span></span><?= \App\Lang::t('reader.contents') ?></a>
      <a class="rt-ctl" href="#view"><?= $viewIcon ?><?= \App\Lang::t('comic.view') ?></a>
<?= $this->render('story/_bookmark_control', ['variant' => 'rt'] + $bm) ?>
    </nav>
    <div class="reader-progress" role="progressbar" aria-label="<?= $this->e(\App\Lang::t('reader.progress_aria')) ?>"
         aria-valuenow="<?= (int) $pct_end ?>" aria-valuemin="0" aria-valuemax="100"
         style="<?= $this->e('--p-start:' . (int) $pct_start . '%;--p-end:' . (int) $pct_end . '%') ?>"
         data-js="reader-progress"<?= $paged ? '' : ' data-js-module="position"' ?>
         data-p-start="<?= (int) $pct_start ?>" data-p-end="<?= (int) $pct_end ?>"></div>
  </header>
  <?php if ($paged): ?>
  <div class="reader-main">
    <?= $this->render('story/_comic_chapter', $unit) ?>
  </div>
  <?php else: ?>
  <div class="reader-main" data-js-module="infinite">
    <?= $this->render('story/_comic_chapter', $unit) ?>
    <nav class="chapter-nav" aria-label="<?= $this->e(\App\Lang::t('comic.nav_aria')) ?>">
      <?php if ($prev !== null): ?><a href="<?= $this->e($base . (int) $prev) ?>"><?= \App\Lang::t('common.previous') ?></a><?php else: ?><span></span><?php endif; ?>
      <?php if ($next !== null): ?><a href="<?= $this->e($base . (int) $next) ?>"><?= \App\Lang::t('common.next') ?></a><?php endif; ?>
    </nav>
  </div>
  <?php endif; ?>
  <nav class="reader-bar" aria-label="<?= $this->e(\App\Lang::t('reader.bar_aria')) ?>">
    <a class="bar-item" href="#contents" aria-label="<?= $this->e(\App\Lang::t('reader.contents')) ?>">
      <span class="bar-top"><svg class="bar-icon" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" aria-hidden="true"><path d="M9 6h11M9 12h11M9 18h11M4.5 6h.01M4.5 12h.01M4.5 18h.01"/></svg></span>
      <span class="bar-caption"><?= \App\Lang::t('reader.contents') ?></span>
    </a>
    <span class="bar-chapter">
      <span class="bar-top"><span class="bar-count"><?= (int) $position ?> / <?= (int) $total ?></span></span>
      <span class="bar-caption"><?= \App\Lang::t('comic.episode_word') ?></span>
    </span>
    <a class="bar-item" href="#view" aria-label="<?= $this->e(\App\Lang::t('comic.view')) ?>">
      <span class="bar-top"><?= $viewIcon ?></span>
      <span class="bar-caption"><?= \App\Lang::t('comic.view') ?></span>
    </a>
<?= $this->render('story/_bookmark_control', ['variant' => 'bar'] + $bm) ?>
  </nav>
<?= $this->render('story/_contents', ['comic' => true, 'story' => $story, 'chapters' => $chapters, 'position' => $position, 'progress' => null, 'bookmarks' => $bookmarks, 'titles' => $titles, 'member' => $member, 'csrf' => $csrf]) ?>
  <div id="view" class="sheet" role="dialog" aria-label="<?= $this->e(\App\Lang::t('comic.view_heading')) ?>">
    <a class="sheet-handle" href="#sheet-close" aria-hidden="true" tabindex="-1"></a><a class="sheet-done" href="#sheet-close"><?= \App\Lang::t('common.done') ?></a>
    <h2 class="sheet-title"><?= \App\Lang::t('comic.view_heading') ?></h2>
    <ul class="comic-views">
      <?php foreach ($views as $key => [$name, $note]): ?>
      <li><a href="<?= $this->e($base . (int) $position . '?view=' . $key . '#e' . (int) $position . 'p1') ?>" data-comic-view="<?= $key ?>"<?= $key === $view ? ' aria-current="true"' : '' ?>>
        <span><?= \App\Lang::t($name) ?><small><?= \App\Lang::t($note) ?><?php if ($key === $default): ?> <?= $this->e(\App\Lang::t('comic.choice', ['name' => $story['penname']])) ?><?php endif; ?></small></span>
        <?php if ($key === $view): ?><b><?= \App\Lang::t('comic.current') ?></b><?php endif; ?></a></li>
      <?php endforeach; ?>
    </ul>
    <p class="hint"><?= \App\Lang::t('comic.view_hint') ?></p>
  </div>
  <p class="visually-hidden" role="status"></p>
</div>
