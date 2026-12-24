<?php
/** Publish to the web: a card for each place this site goes to, and the kinds of places that can be added. */
use LouLocal\Publish\Kinds;

// how the last publish went; not for a place that is no longer in the list
if ($status !== null && ($status['state'] ?? '') !== 'running' && !in_array($status['target'] ?? '', array_column($targets, 'id'), true)) {
    $status = null;
}
$running = ($status['state'] ?? '') === 'running';
$off = $running ? ' disabled' : '';
$run = static function (string $id, string $label, bool $primary, bool $all, string $title = '') use ($self, $csrf, $e, $off): string {
    return '<form method="post" action="' . $self . '?r=publish-run" class="inline"><input type="hidden" name="_csrf" value="' . $e($csrf) . '">'
        . '<input type="hidden" name="id" value="' . $e($id) . '">' . ($all ? '<input type="hidden" name="all" value="1">' : '')
        . '<button class="btn' . ($primary ? ' btn-primary' : '') . '" type="submit"' . ($title !== '' ? ' title="' . $title . '"' : '') . $off . '>' . $label . '</button></form>';
};
?>
<link rel="stylesheet" href="/_lou-desktop/publish.css">
<div class="page-head">
  <h1><?= $t('Publish to the web') ?></h1>
</div>
<?php if ($baseUrlReal): // without one, Lou itself says so at the top of every page ?>
<p class="pub-address"><?= Kinds::icon('globe', 17) ?> <span><?= $e((string) preg_replace('#^https?://|/$#', '', $baseUrl)) ?></span> <a href="<?= $self ?>?r=settings"><?= $t('Change') ?></a></p>
<?php endif ?>

<?php if ($running): ?>
<div class="alert"><?= $t('Publishing to {name}…', ['name' => (string) ($status['name'] ?? '')]) ?> <a href="<?= $self ?>?r=publish-status"><?= $t('See progress') ?></a></div>
<?php elseif (($status['state'] ?? '') === 'failed'): ?>
<div class="alert alert-error"><strong><?= $t('Publishing to {name} did not finish.', ['name' => (string) ($status['name'] ?? '')]) ?></strong> <?= $e((string) ($status['error'] ?? '')) ?>
  <?= $t('What did arrive is remembered: the next try sends the rest.') ?></div>
<?php elseif (($status['state'] ?? '') === 'cancelled'): ?>
<div class="alert"><?= $t('Publishing to {name} was cancelled.', ['name' => (string) ($status['name'] ?? '')]) ?> <?= $t('Files that were already sent stay there. The next try sends the rest.') ?></div>
<?php elseif (($status['state'] ?? '') === 'ask'): ?>
<div class="alert"><?= $t('Publishing to {name} waits for your answer.', ['name' => (string) ($status['name'] ?? '')]) ?> <a href="<?= $self ?>?r=publish-status"><?= $t('Check the server') ?></a></div>
<?php elseif ($status !== null && ($status['state'] ?? '') !== 'done'): ?>
<div class="alert"><?= $t('Publishing stopped (the app was closed?). The next try carries on.') ?></div>
<?php endif ?>

<?php if ($targets === []): ?>
<div class="empty"><p><strong><?= $t('Nowhere to publish to yet') ?></strong></p><p class="muted"><?= $t('Publishing builds the site as plain files and sends them to the place you choose below. After the first time, only what changed is sent.') ?></p></div>
<?php else: ?>
<ul class="pub-list">
  <?php foreach ($targets as $tg):
      [$kind, , $icon] = Kinds::ALL[$tg['type']];
      $where = \LouDesktop\Deploy\Targets::where($tg);
      $changes = $tg['changes'];          // null: not known (the site has no finished build here)
      $published = $tg['manifest'] !== null;
      $whole = $tg['type'] === 'zip';     // every publish writes all of it
      $picks = in_array($tg['type'], ['netlify', 'cloudflare'], true);   // they say themselves which files they lack
      $everything = $t('Sends every file again. For when files were changed or deleted there by other means.');
  ?>
  <li class="card pub-card">
    <span class="pub-icon"><?= Kinds::icon($icon) ?></span>
    <div class="pub-text">
      <div class="pub-name"><h2><?= $e($tg['name']) ?></h2>
        <?php if (!$published): ?><span class="badge badge-warn"><?= $t('Not published yet') ?></span>
        <?php elseif ($changes === 0): ?><span class="badge"><?= $t('Up to date') ?></span>
        <?php else: ?>
          <?php if (empty($tg['manifest']['complete'])): ?><span class="badge badge-warn"><?= $t('Unfinished') ?></span><?php endif ?>
          <?php if ($changes !== null): ?><span class="badge pub-badge"><?= $changes === 1 ? $t('1 change') : $t('{n} changes', ['n' => number_format($changes)]) ?></span><?php endif ?>
        <?php endif ?>
      </div>
      <p><?= $t($kind) ?><?php if ($where !== ''): ?> · <code><?= $e($where) ?></code><?php endif ?></p>
      <?php if ($tg['address'] !== null): ?><p><?= $t('Site address there:') ?> <a href="<?= $e($tg['address']) ?>" target="_blank" rel="noopener"><?= $e((string) preg_replace('#^https?://|/$#', '', $tg['address'])) ?></a></p><?php endif ?>
      <p><small><?php if ($published): ?><?= $t('Last published {!when}', ['when' => $time((string) $tg['manifest']['at'])]) ?><?php
          elseif ($changes !== null): ?><?= $t('{n} files to send', ['n' => number_format($changes)]) ?><?php endif ?></small></p>
    </div>
    <div class="pub-actions">
      <?php if (!$published || $whole): ?>
        <?= $run($tg['id'], $t('Publish everything'), true, false) ?>
      <?php else: ?>
        <?php if ($changes === 0): ?><button class="btn" type="button" disabled><?= $t('Publish changes ({n})', ['n' => 0]) ?></button>
        <?php else: ?><?= $run($tg['id'], $changes === null ? $t('Publish changes') : $t('Publish changes ({n})', ['n' => number_format($changes)]), true, false) ?><?php endif ?>
        <?php if (!$picks): ?><?= $run($tg['id'], $t('Publish everything'), false, true, $everything) ?><?php endif ?>
      <?php endif ?>
      <details class="pub-more" name="pub-more">
        <summary class="btn" aria-label="<?= $t('More for {name}', ['name' => $tg['name']]) ?>"><?= Kinds::icon('more', 18) ?></summary>
        <div class="pub-menu">
          <a href="<?= $self ?>?r=publish-target&amp;id=<?= $e($tg['id']) ?>"><?= $t('Change') ?></a>
          <?php if ($picks && $changes === 0): ?>
          <form method="post" action="<?= $self ?>?r=publish-run">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="id" value="<?= $e($tg['id']) ?>">
            <button type="submit"<?= $off ?>><?= $t('Publish again') ?></button>
          </form>
          <?php endif ?>
          <form method="post" action="<?= $self ?>?r=publish-target-delete" data-confirm="<?= $t('Remove {name} from this list? Nothing is deleted where it published to.', ['name' => $tg['name']]) ?>">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="id" value="<?= $e($tg['id']) ?>">
            <button class="link-danger" type="submit"><?= $t('Remove') ?></button>
          </form>
        </div>
      </details>
    </div>
  </li>
  <?php endforeach ?>
</ul>
<?php endif ?>

<h2><?= $t('Add a place to publish to') ?></h2>
<ul class="pub-kinds">
  <?php foreach (Kinds::ALL as $type => [$name, $hint, $icon]): ?>
  <li><a class="card pub-kind" href="<?= $self ?>?r=publish-target&amp;type=<?= $e($type) ?>"><?= Kinds::icon($icon) ?><span><strong><?= $t($name) ?></strong><small><?= $t($hint) ?></small></span></a></li>
  <?php endforeach ?>
</ul>
