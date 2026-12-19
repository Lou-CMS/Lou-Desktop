<?php
/** Progress of a running publish. The page reloads itself every two seconds until it is done (no script needed). */
$state = (string) ($status['state'] ?? '');
?>
<?php if ($state === 'running'): ?><meta http-equiv="refresh" content="2"><?php endif ?>
<div class="page-head">
  <h1><?= $t('Publishing') ?></h1>
  <div class="page-actions"><a class="btn" href="<?= $self ?>?r=publish"><?= $t('Back to Publish') ?></a></div>
</div>
<?php if ($status === null): ?>
<p class="muted"><?= $t('Nothing is being published.') ?></p>
<?php elseif ($state === 'running'): ?>
  <?php if (($status['step'] ?? '') !== 'send'): ?>
  <p><?= $t('Building the site…') ?></p>
  <?php else: $total = max(1, (int) ($status['total'] ?? 1)); $done = (int) ($status['done'] ?? 0); ?>
  <p><?= $t('Sending to {name}: {done} of {total}', ['name' => (string) ($status['name'] ?? ''), 'done' => $done, 'total' => (int) ($status['total'] ?? 0)]) ?></p>
  <progress max="<?= $total ?>" value="<?= $done ?>"></progress>
  <?php if (!empty($status['file'])): ?><p class="muted"><small><code><?= $e((string) $status['file']) ?></code></small></p><?php endif ?>
  <?php endif ?>
  <p class="muted"><?= $t('You can keep editing meanwhile. Changes you publish now go out next time.') ?></p>
<?php elseif ($state === 'done'): ?>
  <p><strong><?= $t('Published to {name}.', ['name' => (string) $status['name']]) ?></strong>
  <?= $t('{sent} files sent, {removed} removed, {unchanged} unchanged.', ['sent' => (int) $status['sent'], 'removed' => (int) $status['removed'], 'unchanged' => (int) $status['unchanged']]) ?></p>
  <?php foreach ((array) ($status['warnings'] ?? []) as $w): ?><div class="alert"><?= $e((string) $w) ?></div><?php endforeach ?>
<?php elseif ($state === 'failed'): ?>
  <div class="alert alert-error"><strong><?= $t('Publishing did not finish.') ?></strong> <?= $e((string) ($status['error'] ?? '')) ?></div>
  <p class="muted"><?= $t('What did arrive is remembered: the next try sends the rest.') ?></p>
<?php else: ?>
  <p class="muted"><?= $t('Publishing stopped (the app was closed?). The next try carries on.') ?></p>
<?php endif ?>
