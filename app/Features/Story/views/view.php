<?php // app/views/story/view.php ?>
<?php // C7 (frames M1/T2/D3), comp-fidelity pass: content-first mobile (the
     // cover column hides below 768px), the three outlined action cells, the
     // public reading-time estimate, member Read / You're-here chapter
     // states, the byline Follow toggle, and the warnings assurance line.
     // Every form keeps its existing endpoint and token shape; guest renders
     // still carry none of the member progress markup. The meta line's
     // reading time and the relabeled public strings are the sanctioned
     // guest-byte changes (the page cache rebuilds after deploy).
     $this->layout('layout');
     $progress = $progress ?? null;
     $last = $progress['last_position'] ?? null;
     $readPct = (int) ($progress['read_pct'] ?? 0);
     $hereTitle = '';
     if ($last !== null) {
         foreach ($chapters as $c) {
             if ((int) $c['position'] === (int) $last) { $hereTitle = (string) $c['title']; break; }
         }
     }
     // category_names is a nullable ", "-joined GROUP_CONCAT STRING (never an
     // array); re-separate for the comp's middle dots, status joins only when
     // categories exist so an uncategorized story never leads with a dot.
     $cats = str_replace(', ', ' · ', (string) ($story['category_names'] ?? ''));
     // Public reading-time estimate (M1/D3): the story's word_count at 250
     // wpm, "{h} h {m} min" past the hour, "{m} min" under it. Zero query
     // cost: word_count already rides the row.
     $minutes = (int) round(((int) $story['word_count']) / 250);
     $readTime = $minutes >= 60 ? intdiv($minutes, 60) . ' h ' . ($minutes % 60) . ' min' : $minutes . ' min';
     // The ratings join's warning arrives in the row (D3): empty renders the
     // comp's "No major warnings" assurance, a set one renders verbatim.
     $warning = trim((string) ($story['warning_text'] ?? '')); ?>
<?php $comic = !empty($comic);
     $first = $chapters !== [] ? (int) $chapters[0]['position'] : null;
     $episodes = $comic ? \App\Lang::t(count($chapters) === 1 ? 'comic.episodes_one' : 'comic.episodes_n', ['n' => count($chapters)]) : ''; ?>
<article class="story-page<?= $comic ? ' is-comic' : '' ?>">
  <div class="story-hero">
    <div class="story-side">
    <aside class="story-cover">
      <?php if (!empty($story['cover_path'])): ?>
        <img class="cover" src="<?= $this->e($story['cover_path']) ?>" alt="">
      <?php else: /* typographic cover: 2:3 brand-green card, comp T2/D3 */ ?>
        <div class="cover-card"><span class="cover-kicker"><?= \App\Lang::t('story.cover_kicker') ?></span>
          <span class="cover-title"><?= $this->e($story['title']) ?></span>
          <span class="cover-author"><?= $this->e($story['penname']) ?></span></div>
      <?php endif; ?>
    </aside>
    <div class="story-actions">
      <?php if ($comic && $last === null && $first !== null): ?>
      <a class="continue-cta" href="/story/read/<?= $this->e($story['slug']) ?>/<?= $first ?>"><span class="continue-label"><?= \App\Lang::t('comic.read_first', ['n' => $first]) ?></span></a>
      <?php endif; ?>
      <?php if ($last !== null): ?>
      <a class="continue-cta" href="/story/read/<?= $this->e($story['slug']) ?>/<?= (int) $last ?>">
        <span class="continue-label"><?= \App\Lang::t('reader.continue') ?></span>
        <span class="continue-sub"><?= $comic ? \App\Lang::t('comic.continue_sub', ['n' => (int) $last, 'pct' => $readPct]) : (\App\Features\Reader\ChapterLabel::hasLabel($hereTitle)
            ? \App\Lang::t('reader.continue_sub_line', ['line' => $this->e(\App\Features\Reader\ChapterLabel::line($hereTitle, (int) $last)), 'pct' => $readPct])
            : \App\Lang::t('reader.continue_sub', ['roman' => \App\Features\Reader\Roman::numeral((int) $last), 'title' => $this->e($hereTitle !== '' ? $hereTitle : \App\Lang::t('story.chapter_n', ['n' => (int) $last])), 'pct' => $readPct])) ?></span></a>
      <?php endif; ?>
      <?php /* The comp's three action cells (D3): kudos, favorite, later.
           Guests get the kudos form (guest kudos are keyed by IP) and login
           links for the member-only cells. The smaller member affordances
           (reading lists, coauthor exit, report, support) sit in the muted
           row below, exactly tokened as before. */ ?>
      <div class="engagement-bar">
        <div class="action-row">
          <div class="action-cell">
            <?php if ((int) $kudos_by_me === 1): ?>
            <span class="action-label"><?= \App\Lang::t('story.kudos_count', ['n' => number_format((int) $kudos_count)]) ?></span>
            <span class="action-state"><?= \App\Lang::t('story.you_left_kudos') ?></span>
            <?php elseif (\App\ReadOnlyMode::locked()): ?>
            <span class="action-label"><?= \App\Lang::t('story.kudos_count', ['n' => number_format((int) $kudos_count)]) ?></span>
            <?php else: ?>
            <form method="post" action="/kudos/add/<?= $this->e($story['slug']) ?>" class="inline">
              <?php if (!empty($csrf)): ?><input type="hidden" name="_token" value="<?= $this->e($csrf) ?>"><?php endif; ?>
              <button type="submit" class="action-btn"><?= \App\Lang::t('story.kudos_count', ['n' => number_format((int) $kudos_count)]) ?></button>
            </form>
            <?php endif; ?>
          </div>
          <?php if (!\App\ReadOnlyMode::locked()): ?>
          <div class="action-cell">
            <?php if (!empty($csrf)): ?>
            <form method="post" action="/favorites/toggle/<?= $this->e($story['slug']) ?>" class="inline">
              <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
              <button type="submit" class="action-btn<?= (int) $favorite_by_me === 1 ? ' is-on' : '' ?>"><?= \App\Lang::t((int) $favorite_by_me === 1 ? 'story.in_your_favorites' : 'story.add_to_favorites') ?></button>
            </form>
            <?php else: ?>
            <a class="action-link" href="/auth/login"><?= \App\Lang::t('story.add_to_favorites') ?></a>
            <?php endif; ?>
          </div>
          <div class="action-cell">
            <?php if (!empty($csrf)): ?>
            <form method="post" action="/story/mark/<?= $this->e($story['slug']) ?>" class="inline">
              <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
              <button type="submit" class="action-btn<?= $marked_at_me !== null ? ' is-on' : '' ?>"><?= $marked_at_me === null ? \App\Lang::t('story.mark_for_later') : \App\Lang::t('story.unmark') ?></button>
            </form>
            <?php else: ?>
            <a class="action-link" href="/auth/login"><?= \App\Lang::t('story.mark_for_later') ?></a>
            <?php endif; ?>
          </div>
          <?php endif; ?>
        </div>
        <div class="action-aux">
          <?php if (\App\Features::on('lists')): ?><a href="/lists"><?= \App\Lang::t('story.lists_link') ?></a><?php endif; ?>
          <?php if (!\App\ReadOnlyMode::locked()): ?>
            <?php if (empty($csrf)): ?>
            <a href="/auth/login"><?= \App\Lang::t('subscriptions.subscribe') ?></a>
            <?php elseif (empty($isAuthor)): ?>
            <form method="post" action="/subscriptions/story/<?= $this->e($story['slug']) ?>" class="inline">
              <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
              <button type="submit"><?= \App\Lang::t((int) ($story['subscribed_by_me'] ?? 0) === 1 ? 'subscriptions.unsubscribe' : 'subscriptions.subscribe') ?></button>
            </form>
            <?php endif; ?>
          <?php endif; ?>
          <?php /* The public recommendation count rides the same one-query fold
               (rec_count); the forms are member-gated beside the Report
               disclosure (the zero-JS details pattern). */ ?>
          <span class="action-label"><?= \App\Lang::t((int) $rec_count === 1 ? 'story.rec_count_one' : 'story.rec_count', ['n' => number_format((int) $rec_count)]) ?></span>
          <?php if (!empty($csrf) && !\App\ReadOnlyMode::locked()): ?>
          <details class="report-disclosure"><summary><?= \App\Lang::t('story.recommend') ?></summary>
          <form method="post" action="/recommend/add/<?= $this->e($story['slug']) ?>" class="inline">
            <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
            <input name="note" maxlength="200" placeholder="<?= $this->e(\App\Lang::t('story.recommend_note_placeholder')) ?>" aria-label="<?= $this->e(\App\Lang::t('story.recommend_note_placeholder')) ?>">
            <button type="submit"><?= \App\Lang::t('story.recommend') ?></button>
          </form>
          <form method="post" action="/recommend/remove/<?= $this->e($story['slug']) ?>" class="inline">
            <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
            <button type="submit"><?= \App\Lang::t('story.recommend_remove') ?></button>
          </form></details>
          <?php endif; ?>
          <?php if (!empty($csrf)): ?>
            <?php if (!empty($amCoauthor) && \App\Settings::on('coauthors_on') && !\App\ReadOnlyMode::locked()): ?>
            <form method="post" action="/coauthor/leave/<?= $this->e($story['slug']) ?>" class="inline">
              <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
              <button type="submit"><?= \App\Lang::t('story.leave_coauthor') ?></button>
            </form>
            <?php endif; ?>
            <details class="report-disclosure"><summary><?= \App\Lang::t('story.report_short') ?></summary>
            <form method="post" action="/report/story/<?= $this->e($story['slug']) ?>" class="inline">
              <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
              <input name="reason" required maxlength="500" placeholder="<?= $this->e(\App\Lang::t('story.report_placeholder')) ?>" aria-label="<?= $this->e(\App\Lang::t('story.report_placeholder')) ?>">
              <button type="submit"><?= \App\Lang::t('story.report') ?></button>
            </form></details>
          <?php endif; ?>
          <?php /* Monetization stays off fanwork pages (Task 4): the link
               renders only for the original-work attestation. Profiles keep
               it for every author. */ ?>
          <?php if (!empty($story['support_url']) && (int) ($story['is_original'] ?? 0) === 1): ?>
          <a href="<?= $this->e($story['support_url']) ?>" rel="noopener nofollow"><?= \App\Lang::t('story.support') ?></a>
          <?php endif; ?>
        </div>
      </div>
    </div>
    </div>
    <div class="story-main">
    <div class="story-info">
      <p class="eyebrow"><?= $cats !== '' ? $this->e($cats) . ' · ' : '' ?><?= \App\Lang::t($story['completed'] ? 'story.complete' : 'story.wip') ?><?php if (($story['updated_at'] ?? '') !== ''): ?><span class="eyebrow-updated<?= !empty($loggedIn) && \App\Freshness::fresh($story['updated_at'] ?? null) ? ' is-fresh' : '' ?>"> · <?= $this->e(\App\Lang::t('story.updated_short', ['date' => \App\Dates::format((string) $story['updated_at'], false)])) ?></span><?php endif; ?></p>
      <h1><?= $this->e($story['title']) ?></h1>
      <?php /* the byline is a div because the Follow toggle is a form: the
           HTML parser auto-closes a p element when a form element opens,
           which would break the comp's one-line byline at tablet and
           desktop widths. */ ?>
      <div class="byline"><?= \App\Lang::t('story.by') ?> <?= $this->render('user/_author_link', ['slug' => $story['profile_slug'], 'name' => $story['penname']]) ?><?php foreach ($coauthors as $co): ?>, <?= $this->render('user/_author_link', ['slug' => $co['p'], 'name' => $co['n']]) ?><?php endforeach; ?><?php if (!empty($csrf) && empty($isAuthor) && !\App\ReadOnlyMode::locked()): ?><?php if ((int) $following_author === 1): ?> · <span class="follow-state"><?= \App\Lang::t('story.you_follow_author') ?></span><?php else: ?> · <form method="post" action="/follow/author/<?= (int) $story['author_id'] ?>" class="inline"><input type="hidden" name="_token" value="<?= $this->e($csrf) ?>"><button type="submit" class="follow-btn"><?= \App\Lang::t('story.follow_author') ?></button></form><?php endif; ?><?php endif; ?><?php if (!empty($csrf) && (!empty($isAuthor) || !empty($amCoauthor) || ($viewerRole ?? '') === 'admin') && !\App\ReadOnlyMode::locked()): ?> · <a class="story-edit-link" href="/story/edit/<?= $this->e($story['slug']) ?>"><?= \App\Lang::t('story.edit_link') ?></a><?php endif; ?></div>
      <?php /* one markup, two presentations: the meta line shows below 1024px, the stats dl from 1024px up. The reading time is public (word_count at 250 wpm); the member-only minutes-left note joins it. */ ?>
      <p class="meta meta-line"><?= $this->e($story['rating_label']) ?> · <?php if ($comic): ?><?= $episodes ?><?php else: ?><?= number_format((int) $story['word_count']) ?> <?= \App\Lang::t('story.words') ?> · <?= \App\Lang::t(count($chapters) === 1 ? 'reader.chapters_n_one' : 'reader.chapters_n', ['n' => count($chapters)]) ?> · <?= \App\Lang::t('story.read_time', ['time' => $readTime]) ?><?php /* a finished story (0 min) says so through its 100% marker, not "about 0 min left" */ if ($progress !== null && ($progress['minutes_left'] ?? 0) > 0): ?> · <?= \App\Lang::t('reader.about_left', ['min' => (int) $progress['minutes_left']]) ?><?php endif; ?><?php endif; ?>
        <?php if ((int) $story['is_adult'] === 1): ?><span class="badge"><?= \App\Lang::t('story.adult') ?></span><?php endif; ?>
        <?php if ((int) $story['is_restricted'] === 1): ?><span class="badge"><?= \App\Lang::t('story.registered_only') ?></span><?php endif; ?>
        <?php if ($story['round_robin']): ?><span class="badge"><?= \App\Lang::t('story.round_robin') ?></span><?php endif; ?>
        <?php if (($story['language'] ?? '') !== ''): ?><span class="badge"><?= $this->e($story['language']) ?></span><?php endif; ?></p>
      <dl class="story-stats">
        <div><dt><?= \App\Lang::t('story.rating') ?></dt><dd><?= $this->e($story['rating_label']) ?></dd></div>
        <?php if ($comic): ?><div><dt><?= \App\Lang::t('comic.episodes') ?></dt><dd><?= number_format(count($chapters)) ?></dd></div><?php else: ?>
        <div><dt><?= \App\Lang::t('story.words_label') ?></dt><dd><?= number_format((int) $story['word_count']) ?></dd></div>
        <div><dt><?= \App\Lang::t('reader.time_left') ?></dt><dd><?= $this->e($readTime) ?></dd></div><?php endif; ?>
        <?php if ($progress !== null && ($progress['minutes_left'] ?? 0) > 0): ?><div><dt><?= \App\Lang::t('story.time_left_label') ?></dt><dd><?= \App\Lang::t('reader.min_left', ['n' => (int) $progress['minutes_left']]) ?></dd></div><?php endif; ?>
        <div><dt><?= \App\Lang::t('story.kudos_label') ?></dt><dd><?= number_format((int) $kudos_count) ?></dd></div>
        <div><dt><?= \App\Lang::t('story.reviews_heading') ?></dt><dd><?= number_format((int) $review_count) ?></dd></div>
      </dl>
      <p class="summary"><?= $this->e($story['summary']) ?></p>
      <?php if (($story['gift_to'] ?? '') !== ''): ?>
      <p class="meta"><?= \App\Lang::t('story.gift_line', ['name' => $this->e($story['gift_to'])]) ?></p>
      <?php endif; ?>
      <?php if (($story['crosspost_url'] ?? '') !== ''): ?>
      <p class="meta"><?= \App\Lang::t('story.crossposted_from') ?> <a href="<?= $this->e($story['crosspost_url']) ?>" rel="nofollow"><?= \App\Lang::t('story.crosspost_original') ?></a>.</p>
      <?php endif; ?>
      <?php if ($series !== [] && \App\Settings::on('series_on')): ?>
      <p class="meta"><?= \App\Lang::t('story.series_label') ?>
        <?php foreach ($series as $i => $ser): ?><?= $i > 0 ? ', ' : '' ?><a href="/series/view/<?= $this->e($ser['s']) ?>"><?= $this->e($ser['t']) ?></a><?php endforeach; ?>
      </p>
      <?php endif; ?>
      <?php /* D3 chips: one outlined chip per tag (the type rides the
           title attribute), and the warnings line closes the row as the
           comp's last chip. Each chip links to the filtered search. */ ?>
      <div class="story-tags">
      <?php if ($tags !== []): ?>
      <div class="tag-chips"><?php foreach ($tags as $typeName => $names): ?><?php foreach ($names as $tagName => $tagId): ?><a class="tag-chip" href="/search?tag=<?= (int) $tagId ?>" title="<?= $this->e($typeName) ?>"><?= $this->e((string) $tagName) ?></a><?php endforeach; ?><?php endforeach; ?></div>
      <?php endif; ?>
      <?php if (($characters ?? []) !== []): ?>
      <p class="meta story-characters"><?= \App\Lang::t('story.characters_label') ?>
        <?php foreach ($characters as $i => $ch): ?><?= $i > 0 ? ', ' : '' ?><a class="character" href="/search?character=<?= (int) $ch['i'] ?>"><?= $this->e($ch['name']) ?></a><?php endforeach; ?>
      </p>
      <?php endif; ?>
      <p class="meta story-warnings"><?= $warning !== '' ? $this->e($warning) : \App\Lang::t('story.no_warnings') ?></p>
      </div>
      <?php if (($story['notes'] ?? '') !== ''): ?>
      <aside class="story-notes" aria-label="<?= $this->e(\App\Lang::t('story.notes')) ?>"><p class="notes-label"><?= \App\Lang::t('story.notes') ?></p><?= \App\Markdown::render($story['notes']) ?></aside>
      <?php endif; ?>
    </div>
  <section class="chapters" aria-labelledby="chapters-h">
    <div class="section-head"><h2 id="chapters-h"><?= \App\Lang::t($comic ? 'comic.episodes' : 'story.chapters') ?></h2>
      <?php if (\App\Features::on('exports')): ?>
      <nav class="section-links">
        <a href="/story/whole/<?= $this->e($story['slug']) ?>"><?= \App\Lang::t('story.whole_link') ?></a> <a href="/story/download/<?= $this->e($story['slug']) ?>/epub"><?= \App\Lang::t('story.download_epub') ?></a> <a href="/story/download/<?= $this->e($story['slug']) ?>/html"><?= \App\Lang::t('story.download_html') ?></a> <a href="/story/download/<?= $this->e($story['slug']) ?>/doc"><?= \App\Lang::t('story.download_doc') ?></a>
      </nav>
      <?php endif; ?>
    </div>
    <?php if ($comic && \App\Features::on('exports')): ?><p class="meta"><?= \App\Lang::t('comic.export_note') ?></p><?php endif; ?>
    <?php /* T2/D3 print "6,904 words"; M1 prints the bare count. The unit
         rides a custom property so the pinned count span stays bare. */ ?>
    <ol class="chapter-list"<?php if (!$comic): ?> style="--words-unit:'<?= $this->e(str_replace(["'", '\\'], '', ' ' . \App\Lang::t('story.words'))) ?>'"<?php endif; ?>>
      <?php foreach ($chapters as $c):
          $pos = (int) $c['position'];
          $cur = $last !== null && $pos === (int) $last;
          $isRead = $last !== null && $pos < (int) $last; ?>
      <li class="<?= $cur ? 'is-current' : ($isRead ? 'is-read' : '') ?>">
        <a href="/story/read/<?= $this->e($story['slug']) ?>/<?= $pos ?>"<?= $cur ? ' aria-current="page"' : '' ?>>
          <span class="ch-num"><?= $comic ? $pos : \App\Features\Reader\Roman::numeral($pos) ?></span>
          <span class="ch-title"><?= $this->e($comic ? \App\Comic::name((string) $c['title'], $pos) : \App\Features\Reader\ChapterLabel::name((string) $c['title'], (int) $c['position'])) ?><?php if ($cur): ?><span class="ch-here"><?= \App\Lang::t('story.you_are_here', ['pct' => $readPct]) ?></span><?php endif; ?><?php if (isset($c['gate'])): ?> <span class="badge"><?= $this->e($c['gate']['badge']) ?></span><?php endif; ?></span>
          <span class="ch-meta"><?php if ($isRead): ?><?= \App\Lang::t('story.read_label') ?><?php else: ?><?= $comic ? $this->e(\App\Dates::format((string) ($c['at'] ?? ''), false)) : number_format((int) $c['word_count']) ?><?php endif; ?></span>
        </a></li>
      <?php endforeach; ?>
    </ol>
  </section>
<?= \App\Extension\Gate::slot('story', ['value' => $story['gate_story'] ?? null, 'slug' => $story['slug'], 'csrf' => $csrf ?? null]) ?>
  <?php if (!empty($csrf) && ($viewerRole ?? '') === 'admin'): ?>
  <section class="owner-tools form-card" aria-labelledby="owner-tools">
    <p class="form-card-title" id="owner-tools"><?= \App\Lang::t('story.owner_tools') ?></p>
    <form method="post" action="/adminstories/featured/<?= $this->e($story['slug']) ?>" class="inline">
      <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
      <button type="submit"><?= \App\Lang::t((int) ($story['featured'] ?? 0) === 1 ? 'story.unfeature' : 'story.feature') ?></button>
    </form>
    <form method="post" action="/adminstories/reassign/<?= $this->e($story['slug']) ?>" class="inline">
      <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
      <label><?= \App\Lang::t('story.move_label') ?> <input name="penname" required maxlength="100" placeholder="<?= $this->e(\App\Lang::t('story.move_placeholder')) ?>"></label>
      <button type="submit"><?= \App\Lang::t('story.move') ?></button>
    </form>
  </section>
  <?php endif; ?>
  <?php if (\App\Settings::on('reviews_on')): ?>
  <section class="story-reviews" aria-labelledby="reviews">
  <h2 id="reviews"><?= \App\Lang::t('story.reviews_heading') . ' (' . number_format((int) $review_count) . ')' ?></h2>
  <?php if ($reviews === []): ?><p class="chapter-meta"><?= \App\Lang::t('common.none_yet') ?></p>
  <?php else: ?>
    <?php foreach ($reviews as $r): ?>
      <article class="review">
        <?php /* The site's meta convention: middle dots, a short date (the raw
           ISO stamp stays in the datetime attribute for machines). */ ?>
        <p class="chapter-meta"><?= $this->e($r['penname'] ?? $r['guest_name'] ?? \App\Lang::t('common.anonymous')) ?><?= $r['rating'] !== null && \App\Settings::on('review_scores_on') ? ' · ' . (int) $r['rating'] . '/10' : '' ?> · <time datetime="<?= $this->e($r['created_at']) ?>"><?= $this->e(\App\Dates::format((string) $r['created_at'])) ?></time></p>
        <div class="prose"><?= \App\Markdown::render($r['body'] ?? '') ?></div>
        <?php if (!empty($csrf) && (in_array($viewerRole ?? '', ['moderator', 'admin'], true) || !empty($isAuthor)) && !\App\ReadOnlyMode::locked()): ?> <a class="review-delete" href="/review/remove/<?= (int) $r['id'] ?>"><?= \App\Lang::t('review.delete') ?></a><?php endif; ?>
        <?php if (!empty($r['replies'])): ?>
          <?php foreach ($r['replies'] as $rep): ?>
            <blockquote class="review-reply">
              <p class="chapter-meta"><?= $this->e($rep['penname'] ?? $rep['guest_name'] ?? \App\Lang::t('common.anonymous')) ?><?= $rep['is_author_reply'] ? ' · ' . \App\Lang::t('story.author_reply') : '' ?></p>
              <div class="prose"><?= \App\Markdown::render($rep['body'] ?? '') ?></div>
              <?php if (!empty($csrf) && (in_array($viewerRole ?? '', ['moderator', 'admin'], true) || !empty($isAuthor)) && !\App\ReadOnlyMode::locked()): ?> <a class="review-delete" href="/review/remove/<?= (int) $rep['id'] ?>"><?= \App\Lang::t('review.delete') ?></a><?php endif; ?>
              <?php if (!empty($csrf)): ?>
                <div class="review-tools"><details class="report-disclosure"><summary><?= \App\Lang::t('story.report_short') ?></summary>
                <form method="post" action="/report/review/<?= (int) $rep['id'] ?>" class="inline">
                  <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
                  <input name="reason" required maxlength="500" placeholder="<?= $this->e(\App\Lang::t('story.report_reply_placeholder')) ?>" aria-label="<?= $this->e(\App\Lang::t('story.report_reply_placeholder')) ?>">
                  <button type="submit"><?= \App\Lang::t('story.report_short') ?></button>
                </form></details></div>
              <?php endif; ?>
            </blockquote>
          <?php endforeach; ?>
        <?php endif; ?>
        <?php /* Reply and Report fold into disclosures (native details, no
           script): two text inputs under every review read as a form page,
           not a reviews section. Same pattern as the story-level Report. */ ?>
        <?php if (!empty($csrf)): ?>
          <div class="review-tools">
          <?php if (!\App\ReadOnlyMode::locked()): ?><details class="report-disclosure"><summary><?= \App\Lang::t('story.reply') ?></summary>
          <form method="post" action="/review/reply/<?= (int) $r['id'] ?>" class="inline">
            <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
            <input name="body" required maxlength="5000" placeholder="<?= $this->e(\App\Lang::t('story.reply_placeholder')) ?>" aria-label="<?= $this->e(\App\Lang::t('story.reply_placeholder')) ?>">
            <button type="submit"><?= \App\Lang::t('story.reply') ?></button>
          </form></details><?php endif; ?>
          <details class="report-disclosure"><summary><?= \App\Lang::t('story.report_short') ?></summary>
          <form method="post" action="/report/review/<?= (int) $r['id'] ?>" class="inline">
            <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
            <input name="reason" required maxlength="500" placeholder="<?= $this->e(\App\Lang::t('story.report_review_placeholder')) ?>" aria-label="<?= $this->e(\App\Lang::t('story.report_review_placeholder')) ?>">
            <button type="submit"><?= \App\Lang::t('story.report_short') ?></button>
          </form></details>
          </div>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
    <?php if ($review_count > count($reviews) || $repliesDropped): ?><p class="chapter-meta"><?= \App\Lang::t('story.recent_50') ?></p><?php endif; ?>
  <?php endif; ?>
  <?php if (\App\ReadOnlyMode::locked()): ?>
  <?php elseif (!empty($csrf)): ?>
    <form class="form-card review-form" method="post" action="/review/add/<?= $this->e($story['slug']) ?>">
      <p class="form-card-title"><?= \App\Lang::t('story.leave_review') ?></p>
      <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
      <label><?= \App\Lang::t('story.review_label') ?> <textarea name="body" rows="4"<?= \App\Settings::on('review_scores_on') && \App\Settings::on('rating_only') ? '' : ' required' ?> maxlength="5000"></textarea></label>
      <?php if (\App\Settings::on('review_scores_on')): ?><fieldset class="rating-pips"><legend><?= \App\Lang::t('story.rating_optional') ?></legend>
        <input type="radio" name="rating" value="" id="rating-none" checked><label for="rating-none"><?= \App\Lang::t('story.rating_none') ?></label>
<?php for ($i = 0; $i <= 10; $i++): ?>
        <input type="radio" name="rating" value="<?= $i ?>" id="rating-<?= $i ?>"><label for="rating-<?= $i ?>"><?= $i ?></label>
<?php endfor; ?>
      </fieldset><?php endif; ?>
      <button type="submit" class="btn-primary"><?= \App\Lang::t('story.post_review') ?></button>
    </form>
  <?php elseif (!\App\Settings::on('guest_reviews')): ?>
    <p class="chapter-meta"><a href="/auth/login"><?= \App\Lang::t('story.sign_in_to_review') ?></a></p>
  <?php else: ?>
    <form class="form-card review-form" method="post" action="/review/add/<?= $this->e($story['slug']) ?>">
      <p class="form-card-title"><?= \App\Lang::t('story.leave_review') ?></p>
      <label><?= \App\Lang::t('story.name') ?> <input name="guest_name" required maxlength="40"></label>
      <label><?= \App\Lang::t('story.review_label') ?> <textarea name="body" rows="4"<?= \App\Settings::on('review_scores_on') && \App\Settings::on('rating_only') ? '' : ' required' ?> maxlength="5000"></textarea></label>
      <?php if (\App\Settings::on('review_scores_on')): ?><fieldset class="rating-pips"><legend><?= \App\Lang::t('story.rating_optional') ?></legend>
        <input type="radio" name="rating" value="" id="rating-none" checked><label for="rating-none"><?= \App\Lang::t('story.rating_none') ?></label>
<?php for ($i = 0; $i <= 10; $i++): ?>
        <input type="radio" name="rating" value="<?= $i ?>" id="rating-<?= $i ?>"><label for="rating-<?= $i ?>"><?= $i ?></label>
<?php endfor; ?>
      </fieldset><?php endif; ?>
      <button type="submit" class="btn-primary"><?= \App\Lang::t('story.post_review_guest') ?></button>
    </form>
  <?php endif; ?>
  </section>
  <?php endif; ?>
    </div>
  </div>
</article>
