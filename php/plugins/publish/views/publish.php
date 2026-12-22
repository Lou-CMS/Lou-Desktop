<?php
/** Publish to the web: this site's targets (where it goes), publish buttons, and the last result. */
$fmtBytes = static fn (int $b): string => $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : ($b >= 1024 ? round($b / 1024) . ' KB' : $b . ' B');
$running = ($status['state'] ?? '') === 'running';
?>
<div class="page-head">
  <h1><?= $t('Publish to the web') ?></h1>
</div>
<p class="lead muted"><?= $t('Publishing builds the site as plain files and sends them where you choose. After the first time, only what changed is sent.') ?></p>

<?php if (!$baseUrlReal): ?>
<div class="alert"><?= $t('Set the address the site will have on the web in {!settings} first, so search engines and shared links point to the right place.', ['settings' => '<a href="' . $self . '?r=settings">' . $t('Settings') . '</a>']) ?></div>
<?php else: ?>
<p class="muted"><?= $t('Site address: {url}', ['url' => $baseUrl]) ?> · <a href="<?= $self ?>?r=settings"><?= $t('Change') ?></a></p>
<?php endif ?>

<?php if ($status !== null): ?>
<div class="alert">
  <?php if ($running): ?>
    <?= $t('Publishing to {name}…', ['name' => (string) ($status['name'] ?? '')]) ?> <a href="<?= $self ?>?r=publish-status"><?= $t('See progress') ?></a>
  <?php elseif (($status['state'] ?? '') === 'done'): ?>
    <?= $t('Published to {name} {!when}: {sent} files sent, {removed} removed, {unchanged} unchanged.', [
        'name' => (string) $status['name'], 'when' => $time((string) $status['at']), 'sent' => (int) $status['sent'],
        'removed' => (int) $status['removed'], 'unchanged' => (int) $status['unchanged']]) ?>
  <?php elseif (($status['state'] ?? '') === 'failed'): ?>
    <strong><?= $t('Publishing to {name} did not finish.', ['name' => (string) ($status['name'] ?? '')]) ?></strong> <?= $e((string) ($status['error'] ?? '')) ?>
    <?= $t('What did arrive is remembered: the next try sends the rest.') ?>
  <?php elseif (($status['state'] ?? '') === 'cancelled'): ?>
    <?= $t('Publishing to {name} was cancelled.', ['name' => (string) ($status['name'] ?? '')]) ?> <?= $t('Files that were already sent stay there. The next try sends the rest.') ?>
  <?php else: ?>
    <?= $t('Publishing stopped (the app was closed?). The next try carries on.') ?>
  <?php endif ?>
</div>
<?php endif ?>

<?php if ($targets === []): ?>
<div class="empty"><p class="muted"><?= $t('Nowhere to publish to yet. Add a place below.') ?></p></div>
<?php else: ?>
<table class="table list">
  <thead><tr><th><?= $t('Where') ?></th><th><?= $t('Last published') ?></th><th></th></tr></thead>
  <tbody>
  <?php foreach ($targets as $tg): ?>
    <tr>
      <td><strong><?= $e($tg['name']) ?></strong><br><span class="muted"><?= $t($tg['kind']) ?><?php $where = \LouDesktop\Deploy\Targets::where($tg); ?><?php if ($where !== ''): ?>: <code><?= $e($where) ?></code><?php endif ?></span></td>
      <td><?php if ($tg['manifest'] === null): ?><span class="muted"><?= $t('Never') ?></span><?php else: ?><?= $time((string) $tg['manifest']['at']) ?><?php if (empty($tg['manifest']['complete'])): ?> <span class="badge badge-warn"><?= $t('unfinished') ?></span><?php endif ?><?php endif ?></td>
      <td>
        <form method="post" action="<?= $self ?>?r=publish-run" class="inline">
          <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
          <input type="hidden" name="id" value="<?= $e($tg['id']) ?>">
          <button class="btn btn-primary" type="submit"<?= $running ? ' disabled' : '' ?>><?= $t('Publish') ?></button>
        </form>
        <a class="btn" href="<?= $self ?>?r=publish-target&amp;id=<?= $e($tg['id']) ?>"><?= $t('Change') ?></a>
        <?php // a zip is always whole, and Netlify and Cloudflare say themselves which files they lack
        if ($tg['manifest'] !== null && !in_array($tg['type'], ['zip', 'netlify', 'cloudflare'], true)): ?>
        <form method="post" action="<?= $self ?>?r=publish-run" class="inline">
          <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
          <input type="hidden" name="id" value="<?= $e($tg['id']) ?>">
          <input type="hidden" name="all" value="1">
          <button class="btn btn-link" type="submit" title="<?= $t('Lou sends only what changed since the last time. Use this when files were changed or deleted there by other means.') ?>"<?= $running ? ' disabled' : '' ?>><?= $t('Send everything again') ?></button>
        </form>
        <?php endif ?>
        <form method="post" action="<?= $self ?>?r=publish-target-delete" class="inline" data-confirm="<?= $t('Remove {name} from this list? Nothing is deleted where it published to.', ['name' => $tg['name']]) ?>">
          <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
          <input type="hidden" name="id" value="<?= $e($tg['id']) ?>">
          <button class="btn btn-link link-danger" type="submit"><?= $t('Remove') ?></button>
        </form>
      </td>
    </tr>
  <?php endforeach ?>
  </tbody>
</table>
<?php endif ?>

<h2><?= $t('Add a place to publish to') ?></h2>
<ul class="stack">
  <?php foreach ($types as $type => $def): ?>
  <li><a href="<?= $self ?>?r=publish-target&amp;type=<?= $e($type) ?>"><?= $t($def['label']) ?></a></li>
  <?php endforeach ?>
</ul>
