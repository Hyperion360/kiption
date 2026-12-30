<?php // app/Features/Story/views/_contents.php ?>
<?php /* The contents and bookmarks sheet of both readers. A comic ($comic) lists episodes by number and date
       where a text story lists roman numerals and word counts. */
     $comic = !empty($comic); ?>
  <div id="contents" class="sheet" role="dialog" aria-label="<?= $this->e(\App\Lang::t($member ? 'reader.contents_bookmarks' : 'reader.contents')) ?>">
    <a class="sheet-handle" href="#sheet-close" aria-hidden="true" tabindex="-1"></a><a class="sheet-done" href="#sheet-close"><?= \App\Lang::t('common.done') ?></a>
    <?php /* radio tabs: two native radios + :checked CSS switch the panes (zero JS) */ ?>
    <?php if ($member): ?>
    <input type="radio" name="ctab" id="ctab-contents" class="ctab-radio" checked>
    <input type="radio" name="ctab" id="ctab-bookmarks" class="ctab-radio">
    <div class="sheet-tabs">
      <label for="ctab-contents"><?= \App\Lang::t('reader.contents') ?></label>
      <label for="ctab-bookmarks"><?= \App\Lang::t('reader.bookmarks') ?><?= $bookmarks !== [] ? ' · ' . count($bookmarks) : '' ?></label>
    </div>
    <?php endif; ?>
    <div class="pane pane-contents">
      <h2 class="sheet-title"><?= \App\Lang::t('reader.contents') ?></h2>
      <?php /* member annotations (D1): the current chapter carries its minutes-left,
             chapters with bookmarks carry their count; word counts stay for mobile */ ?>
      <ol class="chapter-list"<?php if (!$comic): ?> style="--words-unit:'<?= $this->e(str_replace(["'", '\\'], '', ' ' . \App\Lang::t('story.words'))) ?>'"<?php endif; ?>>
        <?php
        $bmCount = [];
        foreach ($bookmarks as $b) { if ($b['position'] !== null) { $p2 = (int) $b['position']; $bmCount[$p2] = ($bmCount[$p2] ?? 0) + 1; } }
        foreach ($chapters as $c): $cur = (int) $c['position'] === (int) $position; ?>
        <li<?= $cur ? ' class="is-current"' : '' ?>>
          <a href="/story/read/<?= $this->e($story['slug']) ?>/<?= (int) $c['position'] ?>"<?= $cur ? ' aria-current="page"' : '' ?>>
            <span class="ch-num"><?= $comic ? (int) $c['position'] : \App\Features\Reader\Roman::numeral((int) $c['position']) ?></span>
            <span class="ch-title"><?= $this->e($comic ? \App\Comic::name((string) $c['title'], (int) $c['position']) : \App\Features\Reader\ChapterLabel::name((string) $c['title'], (int) $c['position'])) ?><?php if (isset($c['gate'])): ?> <span class="badge"><?= $this->e($c['gate']['badge']) ?></span><?php endif; ?></span>
            <span class="ch-note"><?php if ($cur && ($progress['minutes_left'] ?? null) !== null): ?><?= \App\Lang::t('reader.min_left', ['n' => (int) $progress['minutes_left']]) ?><?php elseif (($bmCount[(int) $c['position']] ?? 0) > 0): $n2 = $bmCount[(int) $c['position']]; ?><?= $n2 ?> <?= \App\Lang::t($n2 === 1 ? 'reader.bookmark_one' : 'reader.bookmark_many') ?><?php endif; ?></span>
            <span class="ch-meta"><?= $comic ? $this->e(\App\Dates::format((string) ($c['at'] ?? ''), false)) : number_format((int) $c['word_count']) ?></span>
          </a></li>
        <?php endforeach; ?>
      </ol>
    </div>
    <?php if ($member): ?>
    <div class="pane pane-bookmarks">
      <h2 class="sheet-title"><?= \App\Lang::t('reader.bookmarks') ?></h2>
      <?php $resume = ($progress['last_position'] ?? null) !== null ? (int) $progress['last_position'] : null; ?>
      <?php if ($bookmarks === [] && $resume === null): ?><p class="meta"><?= \App\Lang::t('common.none_yet') ?></p>
      <?php else: ?>
      <ul class="bookmark-list">
        <?php if ($resume !== null): /* M5: the reading position leads the list */ ?>
        <li class="bm-resume">
          <p class="bm-kind"><?= \App\Lang::t('reader.where_left_off') ?></p>
          <a class="bm-chapter" href="/story/read/<?= $this->e($story['slug']) ?>/<?= $resume ?>"><?= $this->e(($comic ? \App\Comic::line($titles[$resume] ?? '', $resume) : \App\Features\Reader\ChapterLabel::line($titles[$resume] ?? '', $resume))) ?></a><span class="bm-pct"> · <?= (int) ($progress['read_pct'] ?? 0) ?>%</span>
        </li>
        <?php endif; ?>
        <?php foreach ($bookmarks as $b): ?>
        <li>
          <p class="bm-kind"><?= \App\Lang::t('reader.bookmark') ?><?php if ($b['at'] !== ''): ?><time class="bm-date" datetime="<?= $this->e($b['at']) ?>"><?= $this->e(\App\Dates::format($b['at'], false)) ?></time><?php endif; ?></p>
          <?php if ($b['position'] !== null): ?>
          <a class="bm-chapter" href="/story/read/<?= $this->e($story['slug']) ?>/<?= (int) $b['position'] ?>"><?= $this->e(($comic ? \App\Comic::line($titles[(int) $b['position']] ?? '', (int) $b['position']) : \App\Features\Reader\ChapterLabel::line($titles[(int) $b['position']] ?? '', (int) $b['position']))) ?></a>
          <?php endif; ?>
          <?php if ($b['note'] !== ''): ?><p class="bm-note"><?= $this->e($b['note']) ?></p><?php endif; ?>
          <?php if ($b['position'] !== null): ?>
          <?php if (!\App\ReadOnlyMode::locked()): ?><div class="bm-actions">
            <?php /* the note rides the existing upsert (bookmarkAdd): a no-JS disclosure holds the form */ ?>
            <details class="bm-note-edit"><summary><?= \App\Lang::t($b['note'] === '' ? 'reader.add_note' : 'reader.edit_note') ?></summary>
              <form method="post" action="/reader/bookmarkadd/<?= $this->e($story['slug']) ?>/<?= (int) $b['position'] ?>">
                <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
                <label><span class="visually-hidden"><?= \App\Lang::t('reader.note_label') ?></span><textarea name="note" rows="2" maxlength="500"><?= $this->e($b['note']) ?></textarea></label>
                <button type="submit"><?= \App\Lang::t('common.save') ?></button>
              </form>
            </details>
            <form method="post" action="/reader/bookmarkremove/<?= $this->e($story['slug']) ?>/<?= (int) $b['position'] ?>" class="inline">
              <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
              <button type="submit" class="link-btn"><?= \App\Lang::t('common.remove') ?></button>
            </form>
          </div><?php endif; ?>
          <?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>
