<?php $this->layout('layout'); ?>
<section class="auth-card">
<h1><?= \App\Lang::t('takedown.received_heading') ?></h1>
<p class="notice" role="status"><?= \App\Lang::t('takedown.received', ['id' => (int) $id]) ?></p>
<p><?= \App\Lang::t('takedown.received_when', ['when' => $this->e($when)]) ?></p>
<p><?= \App\Lang::t('takedown.received_next') ?></p>
</section>
