<?php // app/Features/Story/views/_comic_chapter.php ?>
<?php /* One episode, shared by the comic reader and the fragment the infinite module appends. It keeps _chapter.php's
       contract (.chapter-unit, article.h-entry, the parked-able beacon, the unit-state template). Story data only,
       so cached guest bytes stay stable. $view is the layout; $turn is the direction a page number switches to from
       Scroll Down. */
     $paged = $view !== 'scroll';
     $base = '/story/read/' . $story['slug'] . '/';
     $unitRead = $base . (int) $position;
     $title = (string) ($chapter['title'] ?? '');
     $name = \App\Comic::name($title, (int) $position);
     $line = \App\Comic::line($title, (int) $position);
     $endLabel = trim($title) === ''
         ? \App\Lang::t('comic.end', ['n' => (int) $position])
         : \App\Lang::t('comic.end_title', ['n' => (int) $position, 'title' => $name]);
     $totalPages = (int) $episode['total'];
     $nextAttr = !$paged && $next !== null && empty($scroll_stop) ? ' data-next-url="' . $this->e('/story/fragment/' . $story['slug'] . '/' . (int) $next) . '"' : '';
     $items = [];
     if (($chapter['notes_before'] ?? '') !== '') $items[] = ['id' => 'e' . (int) $position . 'nb', 'html' => \App\Markdown::render($chapter['notes_before']), 'class' => 'chapter-meta'];
     foreach ($episode['items'] as $item) $items[] = $item;
     if (($chapter['notes_after'] ?? '') !== '') $items[] = ['id' => 'e' . (int) $position . 'na', 'html' => \App\Markdown::render($chapter['notes_after']), 'class' => 'chapter-meta'];
     $end = 'e' . (int) $position . 'end';
     // Pages View opens the next episode at its first slide, a note before page one included, not where it was left.
     $nextRead = $next === null ? '' : $base . (int) $next . ($paged ? '#e' . (int) $next : '');
     $page = function (array $p): string {
         if ($p['missing']) return '<span class="comic-missing">' . $this->e(\App\Lang::t('comic.missing')) . '</span>';
         return '<img src="' . $this->e($p['src']) . '" alt="' . $this->e($p['alt']) . '"'
             . ($p['width'] !== null ? ' width="' . (int) $p['width'] . '" height="' . (int) $p['height'] . '"' : '')
             . ($p['n'] > 2 ? ' loading="lazy"' : '') . '>';
     };
     $number = function (array $p, string $to, string $label) use ($unitRead, $totalPages): string {
         return '<a class="comic-num" dir="ltr" href="' . $this->e($unitRead . '?view=' . $to . '#' . $p['id']) . '" aria-label="'
             . $this->e(\App\Lang::t($label, ['x' => $p['n'], 'n' => $totalPages])) . '"><span>' . $this->e(\App\Lang::t('comic.page_of', ['x' => $p['n'], 'n' => $totalPages])) . '</span></a>';
     };
     $header = '<header class="chapter-meta visually-hidden"><a class="u-url" href="/story/view/' . $this->e($story['slug']) . '">' . $this->e($story['title']) . '</a> '
         . $this->e(\App\Lang::t('story.by')) . ' <span class="p-author h-card">' . $this->e($story['penname']) . '</span> | '
         . $this->e(\App\Lang::t('story.published')) . ' <time class="dt-published" datetime="' . $this->e($date) . '">' . $this->e(\App\Dates::format((string) $date)) . '</time> | '
         . $this->e(\App\Lang::t('story.updated_label')) . ' <time class="dt-updated" datetime="' . $this->e($story['updated_at']) . '">' . $this->e(\App\Dates::format((string) $story['updated_at'])) . '</time></header>';
     ob_start(); ?>
  <div class="chapter-end" role="group" aria-label="<?= $this->e($endLabel) ?>" dir="ltr">
    <span class="dots" aria-hidden="true"></span>
    <p><?= $this->e($endLabel) ?></p>
    <p><time datetime="<?= $this->e($date) ?>"><?= $this->e(\App\Dates::format((string) $date)) ?></time></p>
    <?php $follow = \App\Extension\Gate::slot('follow', ['slug' => $story['slug'], 'position' => (int) $position, 'latest' => $next === null]); ?>
    <?php if ($follow !== ''): ?><div class="comic-follow"><?= $follow ?></div><?php endif; ?>
    <?php if (!empty($story['support_url']) && (int) ($story['is_original'] ?? 0) === 1): ?>
    <p><a href="<?= $this->e($story['support_url']) ?>" rel="noopener nofollow"><?= \App\Lang::t('story.support') ?></a></p>
    <?php endif; ?>
    <div class="chapter-end-actions">
      <?php if (!\App\ReadOnlyMode::locked()): ?><form method="post" action="/kudos/add/<?= $this->e($story['slug']) ?>" class="inline">
        <?php if (!empty($csrf)): ?><input type="hidden" name="_token" value="<?= $this->e($csrf) ?>"><?php endif; ?>
        <button type="submit"><?= \App\Lang::t('story.leave_kudos') ?></button>
      </form><?php endif; ?>
      <a href="/story/view/<?= $this->e($story['slug']) ?>#reviews"><?= $this->e(\App\Lang::t('reader.review_link')) ?> · <?= (int) ($story['review_count'] ?? 0) ?></a>
      <a href="/review/chapter/<?= $this->e($story['slug']) ?>/<?= (int) $position ?>"><?= $this->e(\App\Lang::t('comic.comment')) ?></a>
    </div>
    <?php if ($next !== null): $nextTitle = trim((string) ($titles[(int) $next] ?? '')); ?>
    <div class="next-chapter">
      <a href="<?= $this->e($nextRead) ?>">
        <?php if ($nextTitle !== ''): ?><span class="ch-kicker"><?= $this->e(\App\Lang::t('comic.episode', ['n' => (int) $next])) ?><span class="visually-hidden">.</span></span><?php endif; ?>
        <span class="next-title"><?= $this->e(\App\Comic::name($nextTitle, (int) $next)) ?></span>
      </a>
    </div>
    <?php endif; ?>
  </div>
<?php $chapterEnd = (string) ob_get_clean(); ?>
<div class="chapter-unit" data-read-url="<?= $this->e($unitRead) ?>"<?= $nextAttr ?>>
  <article class="h-entry" id="e<?= (int) $position ?>" data-episode="<?= (int) $position ?>" data-p-start="<?= (int) $pct_start ?>" data-p-end="<?= (int) $pct_end ?>"<?= $nextAttr ?>>
    <?= $header ?>
    <h1 class="p-name visually-hidden"><?= $this->e($line) ?></h1>
    <?php if ($paged): ?>
    <?php /* sections in reading order; dir="rtl" alone makes the strip run right to left */ ?>
    <div class="comic-strip" role="region" tabindex="0" aria-label="<?= $this->e(\App\Lang::t($view === 'rtl' ? 'comic.pages_rtl' : 'comic.pages_ltr')) ?>"<?= $view === 'rtl' ? ' dir="rtl"' : '' ?>>
      <?php foreach ($items as $i => $item):
          $isPage = isset($item['src']);
          $before = $i > 0 ? $items[$i - 1]['id'] : null;
          $after = $items[$i + 1]['id'] ?? $end; ?>
      <section class="comic-slide<?= $isPage ? '' : ' comic-words' ?>" id="<?= $item['id'] ?>" aria-label="<?= $this->e($isPage ? \App\Lang::t('comic.page_label', ['x' => $item['n'], 'n' => $totalPages]) : \App\Lang::t('comic.text_slide')) ?>">
        <?php if ($isPage): ?><?= $page($item) ?><?php else: ?><div class="prose<?= isset($item['class']) ? ' ' . $item['class'] : '' ?>" dir="ltr"><?= $item['html'] ?></div><?php endif; ?>
        <nav class="comic-turn" aria-label="<?= $this->e($isPage ? \App\Lang::t('comic.page_controls', ['x' => $item['n']]) : \App\Lang::t('comic.text_slide')) ?>">
          <?php if ($before !== null): ?><a href="#<?= $before ?>"><?= \App\Lang::t('common.previous') ?></a><?php else: ?><span></span><?php endif; ?>
          <?= $isPage ? $number($item, 'scroll', 'comic.open_scroll') : '<span></span>' ?>
          <a href="#<?= $after ?>"><?= \App\Lang::t('common.next') ?></a>
        </nav>
      </section>
      <?php endforeach; ?>
      <section class="comic-slide comic-last" id="<?= $end ?>" aria-label="<?= $this->e(\App\Lang::t('comic.end_slide')) ?>">
        <?= $chapterEnd ?>
        <?php if ($items !== []): ?><nav class="comic-turn" aria-label="<?= $this->e(\App\Lang::t('comic.end_slide')) ?>"><a href="#<?= $items[count($items) - 1]['id'] ?>"><?= \App\Lang::t('common.previous') ?></a><span></span><?php if ($next !== null): ?><a href="<?= $this->e($nextRead) ?>"><?= \App\Lang::t('common.next') ?></a><?php else: ?><span></span><?php endif; ?></nav><?php endif; ?>
      </section>
    </div>
    <?php else: ?>
    <div class="comic-scroll e-content">
      <?php foreach ($items as $item): ?>
      <?php if (isset($item['src'])): ?>
      <div class="comic-page" id="<?= $item['id'] ?>"><?= $page($item) ?><?= $number($item, $turn, 'comic.open_pages') ?></div>
      <?php else: ?>
      <div class="prose comic-text<?= isset($item['class']) ? ' ' . $item['class'] : '' ?>"><?= $item['html'] ?></div>
      <?php endif; ?>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <img class="comic-beacon" src="/beacon/read/<?= (int) $story['id'] ?>/<?= (int) $story['ch_id'] ?>" alt="" width="1" height="1">
  </article>
  <?php if (!$paged): ?><?= $chapterEnd ?><?php endif; ?>
  <template class="unit-state" data-position="<?= (int) $position ?>" data-prev="<?= $prev !== null ? $this->e($base . (int) $prev) : '' ?>" data-next="<?= $next !== null ? $this->e($base . (int) $next) : '' ?>" data-status="<?= $this->e($line) ?>"<?= !empty($member) && empty($gated) && !\App\ReadOnlyMode::locked() ? ' data-progress-url="/reader/progress/' . $this->e($story['slug']) . '/' . (int) $position . '"' : '' ?>>
    <div data-slot="label"><span class="rt-chapter"><?= $this->e($line) ?></span></div>
    <span class="bar-count"><?= (int) $position ?> / <?= (int) $total ?></span>
    <div data-slot="rt"><?= $this->render('story/_bookmark_control', ['variant' => 'rt', 'member' => !empty($member), 'story' => $story, 'position' => $position, 'bookmarked' => !empty($bookmarked), 'csrf' => $csrf]) ?></div>
    <div data-slot="bar"><?= $this->render('story/_bookmark_control', ['variant' => 'bar', 'member' => !empty($member), 'story' => $story, 'position' => $position, 'bookmarked' => !empty($bookmarked), 'csrf' => $csrf]) ?></div>
  </template>
</div>
