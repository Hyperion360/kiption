<?php // app/views/story/whole.php ?>
<?php // C9 (frame M3): every chapter closes with the boundary separator (dots,
     // roman caption, kudos form, review link) and every later chapter opens
     // with the comp's next-chapter kicker above its h2.p-name. The anchors,
     // the print link, the noindex behavior, and the beacon's absence are
     // pinned by WholeViewTest and stay byte-identical.
     $this->layout('layout');
     $comic = \App\Comic::active($story['comic_view'] ?? null);
     $roman = static fn (array $c): string => $comic ? (string) (int) $c['position'] : \App\Features\Reader\Roman::numeral((int) $c['position']);
     $name = static fn (array $c): string => $comic ? \App\Comic::name((string) $c['title'], (int) $c['position'])
         : \App\Features\Reader\ChapterLabel::name((string) $c['title'], (int) $c['position']); ?>
<?php /* The whole-work reading view doubles as the print view: the media="print"
   stylesheet is pure CSS plus the browser print command (no JS, no ?print=
   URL variant). The read beacon deliberately does NOT embed here: reads count
   per chapter only, and the whole view is not a chapter read. */ ?>
<link rel="stylesheet" media="print" href="<?= \App\AssetUrl::for('print.css') ?>">
<article class="h-entry whole-work">
  <header class="whole-head">
    <p class="eyebrow"><?= \App\Lang::t('story.whole_link') ?></p>
    <h1><a class="u-url" href="/story/view/<?= $this->e($story['slug']) ?>"><?= $this->e($story['title']) ?></a></h1>
    <p class="meta"><?= \App\Lang::t('story.by') ?> <span class="p-author h-card"><?= $this->e($story['penname']) ?></span>
      · <?= $this->e($story['rating_label']) ?><?php if ((int) $story['is_adult'] === 1): ?> <span class="badge"><?= \App\Lang::t('story.adult') ?></span><?php endif; ?>
      <?php if (!$comic): ?>· <?= number_format((int) $story['word_count']) ?> <?= \App\Lang::t('story.words') ?><?php endif; ?>

      · <?= \App\Lang::t('story.updated_label') ?> <time class="dt-updated" datetime="<?= $this->e($story['updated_at']) ?>"><?= $this->e(\App\Dates::format((string) $story['updated_at'])) ?></time></p>
    <span class="print-hint"><?= \App\Lang::t('story.whole_print_hint') ?></span>
  </header>
<?php if (\App\Notices::has('msg.printer')): ?>
  <div class="prose printer-notice"><?= \App\Notices::html('msg.printer') /* Markdown, every character escaped */ ?></div>
<?php endif; ?>
  <nav class="whole-toc" aria-label="<?= $this->e(\App\Lang::t('story.whole_toc_aria')) ?>">
    <h2><?= \App\Lang::t('story.whole_toc') ?></h2>
    <ol class="chapter-list">
      <?php foreach ($chapters as $c): ?>
      <li><a href="#ch-<?= (int) $c['position'] ?>"><span class="ch-num"><?= $roman($c) ?></span><span class="ch-title"><?= $this->e($name($c)) ?></span><?php if (!$comic): ?><span class="ch-meta"><?= number_format((int) ($c['word_count'] ?? 0)) ?></span><?php endif; ?></a></li>
      <?php endforeach; ?>
    </ol>
  </nav>
  <?php foreach ($chapters as $i => $c): ?>
  <section class="prose" id="ch-<?= (int) $c['position'] ?>">
    <?php $kick = !$comic ? \App\Features\Reader\ChapterLabel::kicker((string) $c['title'], (int) $c['position'])
        : (trim((string) $c['title']) === '' || \App\Features\Reader\ChapterLabel::hasLabel((string) $c['title']) ? '' : \App\Lang::t('comic.episode', ['n' => (int) $c['position']])); if ($kick !== '' && ($i > 0 || \App\Features\Reader\ChapterLabel::hasLabel((string) $c['title']))): /* chapter I's position kicker would repeat the TOC above it; the book's own label never does */ ?><p class="ch-kicker"><?= $this->e($kick) ?></p><?php endif; ?>
    <h2 class="p-name"><?= $this->e($name($c)) ?></h2>
    <?= \App\Markdown::render($c['content'], false, \App\Settings::on('chapter_images_on')) /* markdown at rest; raw HTML cannot be stored */ ?>
  </section>
  <?php $endLabel = $comic ? \App\Comic::endLabel((string) $c['title'], (int) $c['position']) : \App\Features\Reader\ChapterLabel::endLabel((string) $c['title'], (int) $c['position']); ?>
  <div class="chapter-end" role="group" aria-label="<?= $this->e($endLabel) ?>">
    <span class="dots" aria-hidden="true"></span>
    <p><?= $this->e($endLabel) ?></p>
    <div class="chapter-end-actions">
      <?php if (!\App\ReadOnlyMode::locked()): ?><form method="post" action="/kudos/add/<?= $this->e($story['slug']) ?>" class="inline">
        <?php if (!empty($csrf)): ?><input type="hidden" name="_token" value="<?= $this->e($csrf) ?>"><?php endif; ?>
        <button type="submit"><?= \App\Lang::t('story.leave_kudos') ?></button>
      </form><?php endif; ?>
      <a href="/story/view/<?= $this->e($story['slug']) ?>#reviews"><?= \App\Lang::t('reader.review_link') ?></a>
    </div>
  </div>
  <?php endforeach; ?>
</article>
