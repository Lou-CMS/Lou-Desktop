<?php
/** Progress of a running publish. publish.js keeps the page up to date in place; without scripts it reloads itself. */
$state = (string) ($status['state'] ?? '');
$sending = ($status['step'] ?? '') === 'send';
$total = (int) ($status['total'] ?? 0);
$done = (int) ($status['done'] ?? 0);
// one bar for both halves: building the site (unless this computer's copy is what goes out), then sending it; and for every place
$percent = intdiv(100 * $done, max(1, $total));
$percent = !empty($status['built']) ? $percent : ($sending ? 50 + intdiv($percent, 2) : intdiv($percent, 2));
$parts = (int) ($status['parts'] ?? 1);
$percent = intdiv(100 * (int) ($status['part'] ?? 0) + $percent, max(1, $parts));
// one end for each place; a question's answer publishes to its place alone
$ends = $status === null ? [] : (array) ($status['places'] ?? [$status]);
?>
<?php if ($state === 'running'): ?><noscript><meta http-equiv="refresh" content="1"></noscript>
<script src="/_lou-desktop/publish.js" defer></script><?php endif ?>
<link rel="stylesheet" href="/_lou-desktop/publish.css">
<div class="page-head">
  <h1><?= $t('Publishing') ?></h1>
  <div class="page-actions"><a class="btn" href="<?= $self ?>?r=review"><?= $t('Back to Publish') ?></a></div>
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
<?php else: foreach ($ends as $end): $state = (string) ($end['state'] ?? ''); $status = $end; $to = (string) ($end['name'] ?? ''); ?>
<?php if ($state === 'done'): ?>
<section class="card wide pub-result">
  <p><strong><?= $t('Published to {name}.', ['name' => (string) $status['name']]) ?></strong>
  <?= $t('{sent} files sent, {removed} removed, {unchanged} unchanged.', ['sent' => (int) $status['sent'], 'removed' => (int) $status['removed'], 'unchanged' => (int) $status['unchanged']]) ?></p>
  <?php foreach ((array) ($status['warnings'] ?? []) as $w): ?><div class="alert"><?= $e((string) $w) ?></div><?php endforeach ?>
</section>
<?php elseif ($state === 'ask'): $ssh = ($status['setting'] ?? '') === 'host_key'; ?>
<section class="card wide stack">
  <h2><?= $t('Is this your web host\'s server?') ?></h2>
  <p><?= $ssh ? $t('Lou Desktop connects to {host} for the first time and can\'t tell by itself that it is the right server.', ['host' => (string) $status['host']])
      : $t('The certificate of {host} doesn\'t prove that it is the right server. That is common on shared web hosts.', ['host' => (string) $status['host']]) ?>
    <?= $t('Nothing was sent yet, not even your password.') ?></p>
  <p><?= $t('Go on if you use a network you trust, for example at home. On public Wi-Fi, wait until you are on your own network.') ?></p>
  <details><summary><?= $t('Compare with what your host says') ?></summary>
    <?php if (($status['about'] ?? '') !== ''): ?><p><?= $e((string) $status['about']) ?></p><?php endif ?>
    <p><?= $ssh ? $t('Fingerprint of the server\'s key:') : $t('Fingerprint of the certificate\'s key:') ?><br><code><?= $e((string) $status['key']) ?></code></p>
  </details>
  <form method="post" action="<?= $self ?>?r=publish-trust">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <input type="hidden" name="id" value="<?= $e((string) $status['target']) ?>">
    <input type="hidden" name="key" value="<?= $e((string) $status['key']) ?>">
    <button class="btn btn-primary" type="submit"><?= $t('Trust this server and publish') ?></button>
    <a class="btn" href="<?= $self ?>?r=review"><?= $t('Not now') ?></a>
  </form>
  <p class="muted"><small><?= $ssh ? $t('You are asked only once. If the server\'s identity changes later, publishing stops.') : $t('You are asked again only when the certificate changes.') ?></small></p>
</section>
<?php elseif ($state === 'failed'): ?>
  <div class="alert alert-error"><strong><?= $t('Publishing to {name} did not finish.', ['name' => $to]) ?></strong> <?= $e((string) ($status['error'] ?? '')) ?></div>
  <p class="muted"><?= $t('What did arrive is remembered: the next try sends the rest.') ?></p>
<?php elseif ($state === 'cancelled'): ?>
  <p><strong><?= $t('Publishing to {name} was cancelled.', ['name' => $to]) ?></strong> <?= $t('Files that were already sent stay there. The next try sends the rest.') ?></p>
<?php else: ?>
  <p class="muted"><?= $t('Publishing stopped (the app was closed?). The next try carries on.') ?></p>
<?php endif; endforeach; endif ?>
</div>
