<?php // app/views/user/view.php ?>
<?php $this->layout('layout'); ?>
<?php if (\App\Features::on('feeds')): ?>
<link rel="alternate" type="application/atom+xml" title="<?= $this->e($profile['penname']) ?>" href="/feed/author/<?= $this->e($slug) ?>">
<?php endif; ?>
<section class="profile-card h-card">
  <?php if (!empty($profile['avatar_path'])): ?>
    <img class="avatar u-photo" src="<?= $this->e($profile['avatar_path']) ?>" alt="<?= $this->e(\App\Lang::t('user.avatar_of', ['name' => $profile['penname']])) ?>">
  <?php endif; ?>
  <h1 class="p-name"><a class="u-url" href="/user/view/<?= $this->e($slug) ?>"><?= $this->e($profile['penname']) ?></a></h1>
  <?php /* The badges sit apart from the facts, so a member with no badge
       gets no separator in front of the first fact. */
  $facts = [\App\Lang::t('user.member_since', ['date' => $this->e(\App\Dates::format((string) $profile['created_at']))])];
  // A count of zero says nothing: it stays off the card.
  if ((int) $profile['story_count'] > 0) $facts[] = \App\Lang::t('common.works_count', ['n' => number_format((int) $profile['story_count'])]);
  if ((int) $profile['series_count'] > 0) $facts[] = \App\Lang::t('user.series_count', ['n' => number_format((int) $profile['series_count'])]); ?>
  <p class="chapter-meta">
    <?php if (in_array($profile['role'], ['validated_author', 'moderator', 'admin'], true)): ?><span class="badge"><?= \App\Lang::t('user.author_badge') ?></span><?php endif; ?>
    <?php if ((int) $profile['is_beta'] === 1): ?><span class="badge"><?= \App\Lang::t('user.beta_reader') ?></span><?php endif; ?>
    <?php /* The same middle dot the story cards below use. It rides inside the fact before it, which never wraps, so a line cannot start with a dot. */ ?>
    <span class="fact"><?= implode(' ·</span> <span class="fact">', $facts) ?></span>
  </p>
  <?php if (($profile['bio'] ?? '') !== ''): ?>
    <div class="prose p-note"><?= \App\Markdown::render((string) $profile['bio']) /* markdown at rest; raw HTML cannot be stored */ ?></div>
  <?php endif; ?>
  <?php if ($pseuds !== []): ?>
  <section class="profile-recs" aria-labelledby="profile-pseuds-h">
    <h2 id="profile-pseuds-h"><?= \App\Lang::t('user.pseuds_heading') ?></h2>
    <ul>
      <?php foreach ($pseuds as $p): ?>
      <li><?= $this->e($p['name']) ?><?php if ($p['description'] !== ''): ?> <span class="chapter-meta"><?= $this->e($p['description']) ?></span><?php endif; ?></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>
  <?php if ($fields !== []): ?>
  <dl class="profile-fields">
    <?php foreach ($fields as $f): ?>
    <div><dt><?= $this->e($f['label']) ?></dt>
    <dd><?php if ($f['type'] === 'url'): ?><a href="<?= $this->e($f['url']) ?>" rel="<?= $f['staff'] ? 'noopener' : 'noopener nofollow' ?>"><?= $this->e($f['host']) ?></a><?php elseif ($f['type'] === 'yesno'): ?><?= \App\Lang::t('profilefields.yes') ?><?php else: ?><?= $this->e($f['value']) ?><?php endif; ?></dd></div>
    <?php endforeach; ?>
  </dl>
  <?php endif; ?>
  <?php if (!empty($profile['support_url'])): ?>
  <p><a href="<?= $this->e($profile['support_url']) ?>" rel="noopener nofollow"><?= \App\Lang::t('user.support', ['name' => $this->e($profile['penname'])]) ?></a></p>
  <?php endif; ?>
  <?php /* The recommendation shelf (renders only when it has content): the
       member's own picks with their one-line notes, oldest-rec first (the
       fold's GROUP_CONCAT walks the table in insertion order). */ ?>
  <?php if ($recs !== []): ?>
  <section class="profile-recs" aria-labelledby="profile-recs-h">
    <h2 id="profile-recs-h"><?= \App\Lang::t('user.recommended_heading') ?></h2>
    <ul>
      <?php foreach ($recs as $rec): ?>
      <li><a href="/story/view/<?= $this->e($rec['slug']) ?>"><?= $this->e($rec['title']) ?></a><?php if ($rec['note'] !== ''): ?> <span class="chapter-meta"><?= $this->e($rec['note']) ?></span><?php endif; ?></li>
      <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>
  <?php /* The jump row only earns its place with two sections to jump between. */
  $jumps = array_values(array_filter([
      $stories !== [] ? ['stories', 'user.stories_tab'] : null,
      $favorites !== [] ? ['favorites', 'user.favorites_tab'] : null,
  ])); ?>
  <?php if (count($jumps) >= 2): ?>
  <nav class="tabs chapter-meta" aria-label="<?= $this->e(\App\Lang::t('user.tabs_aria')) ?>">
    <?php foreach ($jumps as $i => [$id, $label]): ?>
    <span class="fact"><a href="#<?= $id ?>"><?= \App\Lang::t($label) ?></a><?= $i < count($jumps) - 1 ? ' ·' : '' ?></span>
    <?php endforeach; ?>
  </nav>
  <?php endif; ?>
  <?php if ($loggedIn && \App\Features::on('contact') && (int) $profile['id'] !== $me && !\App\ReadOnlyMode::locked()): ?>
  <p class="chapter-meta profile-contact"><a href="/user/contact/<?= $this->e($slug) ?>"><?= \App\Lang::t('user.contact_tab') ?></a></p>
  <?php endif; ?>
  <?php if ($loggedIn && \App\Features::on('mute') && (int) $profile['id'] !== $me && !\App\ReadOnlyMode::locked()): ?>
  <form method="post" action="/mute/add/<?= $this->e($slug) ?>" class="inline">
    <input type="hidden" name="_token" value="<?= $this->e($csrf) ?>">
    <button type="submit" aria-label="<?= $this->e(\App\Lang::t('user.mute_button_aria', ['name' => $profile['penname']])) ?>"><?= \App\Lang::t('mute.button') ?></button>
  </form>
  <?php endif; ?>
</section>
<?= $gatePanel ?? '' ?>
<?php /* The author's stories and favorites on the same page (one indexable
     URL per author). Each section renders only when it has cards; past the
     first page the listing's page two takes over. */ ?>
<?php if ($stories === [] && $favorites === []): ?>
<p class="profile-empty"><?= \App\Lang::t('user.empty') ?></p>
<?php endif; ?>
<?php foreach ([['stories', $stories, $moreStories, 'user.stories_tab', '/user/stories/'], ['favorites', $favorites, $moreFavorites, 'user.favorites_tab', '/user/favorites/']] as [$id, $cards, $more, $label, $base]): ?>
<?php if ($cards !== []): ?>
<section class="profile-shelf" id="<?= $id ?>" aria-labelledby="<?= $id ?>-h">
  <h2 id="<?= $id ?>-h"><?= \App\Lang::t($label) ?></h2>
  <ul class="story-list">
<?= $this->render('browse/_story_cards', ['stories' => $cards, 'fresh' => $loggedIn]) ?>
  </ul>
  <?php if ($more): ?>
  <nav class="pager" aria-label="<?= $this->e(\App\Lang::t('common.pages_aria')) ?>"><a class="pager-next" href="<?= $base . $this->e($slug) ?>?page=2<?= $id === 'stories' ? $sortQuery : '' ?>" rel="next"><?= \App\Lang::t('common.older') ?></a></nav>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php endforeach; ?>
