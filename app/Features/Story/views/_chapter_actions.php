<?php // app/Features/Story/views/_chapter_actions.php ?>
<?php /* The chapter-end actions shared by the text chapter and the comic episode: kudos, reviews, and the comment
       link, whose label ($comment, a Lang key) names what it is on. */ ?>
    <div class="chapter-end-actions">
      <?php if (!\App\ReadOnlyMode::locked()): ?><form method="post" action="/kudos/add/<?= $this->e($story['slug']) ?>" class="inline">
        <?php if (!empty($csrf)): ?><input type="hidden" name="_token" value="<?= $this->e($csrf) ?>"><?php endif; ?>
        <button type="submit"><?= \App\Lang::t('story.leave_kudos') ?></button>
      </form><?php endif; ?>
      <a href="/story/view/<?= $this->e($story['slug']) ?>#reviews"><?= $this->e(\App\Lang::t('reader.review_link')) ?> · <?= (int) ($story['review_count'] ?? 0) ?></a>
      <?php /* count-free by design: the cached guest unit's bytes stay story-data-only */ ?>
      <a href="/review/chapter/<?= $this->e($story['slug']) ?>/<?= (int) $position ?>"><?= $this->e(\App\Lang::t($comment)) ?></a>
    </div>
