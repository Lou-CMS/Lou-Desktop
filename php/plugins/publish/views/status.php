<?php
/** Progress of a running publish. publish.js keeps the page up to date in place; without scripts it reloads itself. */
$state = (string) ($status['state'] ?? '');
$sending = ($status['step'] ?? '') === 'send';
$total = (int) ($status['total'] ?? 0);
$done = (int) ($status['done'] ?? 0);
// one bar for both halves: building the site, then sending it
$percent = $sending ? 50 + intdiv(50 * $done, max(1, $total)) : intdiv(50 * $done, max(1, $total));
?>
<?php if ($state === 'running'): ?><noscript><meta http-equiv="refresh" content="1"></noscript>
<script src="/_lou-desktop/publish.js" defer></script><?php endif ?>
<link rel="stylesheet" href="/_lou-desktop/publish.css">
<div class="page-head">
  <h1><?= $t('Publishing') ?></h1>
  <div class="page-actions"><a class="btn" href="<?= $self ?>?r=publish"><?= $t('Back to Publish') ?></a></div>
</div>
<div id="publish-status">
<?php if ($status === null): ?>
<p class="muted"><?= $t('Nothing is being published.') ?></p>
<?php elseif ($state === 'running'): ?>
  <section class="card wide job">
    <p class="job-bar"><progress max="100" value="<?= $percent ?>"><?= $percent ?>%</progress> <span class="job-percent"><?= $percent ?>%</span></p>
    <p class="job-step"><?php if ($sending): ?><?= $t('Sending to {name}: {done} of {total}', ['name' => (string) ($status['name'] ?? ''), 'done' => $done, 'total' => $total]) ?><?php
        elseif ($total > 0): ?><?= $t('Building the site: {done} of {total} pages', ['done' => $done, 'total' => $total]) ?><?php else: ?><?= $t('Building the site…') ?><?php endif ?></p>
    <p class="muted pub-file"><small><code><?= $e((string) ($status['file'] ?? '')) ?></code></small></p>
    <?php if ($stopping): ?><p class="muted"><?= $t('Stopping…') ?></p><?php else: ?>
    <form method="post" action="<?= $self ?>?r=publish-cancel">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <button class="btn" type="submit"><?= $t('Cancel') ?></button>
    </form>
    <?php endif ?>
  </section>
  <p class="muted"><?= $t('You can keep editing meanwhile. Changes you publish now go out next time.') ?></p>
<?php elseif ($state === 'done'): ?>
<section class="card wide pub-result">
  <p><strong><?= $t('Published to {name}.', ['name' => (string) $status['name']]) ?></strong>
  <?= $t('{sent} files sent, {removed} removed, {unchanged} unchanged.', ['sent' => (int) $status['sent'], 'removed' => (int) $status['removed'], 'unchanged' => (int) $status['unchanged']]) ?></p>
  <?php foreach ((array) ($status['warnings'] ?? []) as $w): ?><div class="alert"><?= $e((string) $w) ?></div><?php endforeach ?>
</section>
<?php elseif ($state === 'failed'): ?>
  <div class="alert alert-error"><strong><?= $t('Publishing did not finish.') ?></strong> <?= $e((string) ($status['error'] ?? '')) ?></div>
  <p class="muted"><?= $t('What did arrive is remembered: the next try sends the rest.') ?></p>
<?php elseif ($state === 'cancelled'): ?>
  <p><strong><?= $t('Publishing was cancelled.') ?></strong> <?= $t('Files that were already sent stay there. The next try sends the rest.') ?></p>
<?php else: ?>
  <p class="muted"><?= $t('Publishing stopped (the app was closed?). The next try carries on.') ?></p>
<?php endif ?>
</div>
