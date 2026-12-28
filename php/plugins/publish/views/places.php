<?php
/**
 * The places this site goes to, with a tick each, inside the card "Put it online" of Lou's Publish page. The ticks and the
 * button belong to that page's form (form="publish-form"); the menus have small forms of their own.
 */
use LouDesktop\Deploy\Targets;
use LouLocal\Publish\Kinds;

$state = (string) ($status['state'] ?? '');
$name = (string) ($status['name'] ?? '');
// how the last publish went; not for a place that is no longer in the list
if ($state !== 'running' && !isset($places[(string) ($status['target'] ?? '')])) {
    $state = '';
}
$running = $state === 'running';
$toSend = array_filter($places, static fn (array $p): bool => $p['behind'] !== 0);
$ticked = array_filter($places, static fn (array $p): bool => !$p['off']);
$something = $changes > 0 || array_intersect_key($toSend, $ticked) !== [];
$label = $changes > 0 ? ($changes === 1 ? $t('Publish 1 change') : $t('Publish {n} changes', ['n' => number_format($changes)])) : $t('Publish');
$small = static function (string $route, string $id, string $label, array $more = [], string $class = '', string $confirm = '', bool $off = false) use ($self, $csrf, $e): string {
    $out = '<form method="post" action="' . $self . '?r=' . $route . '"' . ($confirm !== '' ? ' data-confirm="' . $confirm . '"' : '') . '>';
    foreach (['_csrf' => $csrf, 'id' => $id] + $more as $k => $v) {
        $out .= '<input type="hidden" name="' . $k . '" value="' . $e((string) $v) . '">';
    }
    return $out . '<button type="submit"' . ($class !== '' ? ' class="' . $class . '"' : '') . ($off ? ' disabled' : '') . '>' . $label . '</button></form>';
};
?>
<link rel="stylesheet" href="/_lou-desktop/publish.css">
<script src="/_lou-desktop/publish.js" defer></script>
<?php if ($running): ?>
<div class="alert"><?= $t('Publishing to {name}…', ['name' => $name]) ?> <a href="<?= $self ?>?r=publish-status"><?= $t('See progress') ?></a></div>
<?php elseif ($state === 'failed'): ?>
<div class="alert alert-error"><strong><?= $t('Publishing to {name} did not finish.', ['name' => $name]) ?></strong> <?= $e((string) ($status['error'] ?? '')) ?>
  <?= $t('What did arrive is remembered: the next try sends the rest.') ?></div>
<?php elseif ($state === 'cancelled'): ?>
<div class="alert"><?= $t('Publishing to {name} was cancelled.', ['name' => $name]) ?> <?= $t('Files that were already sent stay there. The next try sends the rest.') ?></div>
<?php elseif ($state === 'ask'): ?>
<div class="alert"><?= $t('Publishing to {name} waits for your answer.', ['name' => $name]) ?> <a href="<?= $self ?>?r=publish-status"><?= $t('Check the server') ?></a></div>
<?php elseif ($state !== '' && $state !== 'done'): ?>
<div class="alert"><?= $t('Publishing stopped (the app was closed?). The next try carries on.') ?></div>
<?php endif ?>

<?php if ($places !== []): ?>
<ul class="pub-places">
  <?php foreach ($places as $id => $p):
      [$kind] = Kinds::ALL[$p['type']];
      $where = Targets::where($p);
      $behind = $p['behind'];
      $sent = $p['manifest'] !== null;
      $picks = in_array($p['type'], ['netlify', 'cloudflare'], true);   // they say themselves which files they lack
  ?>
  <li class="pub-place">
    <input type="checkbox" id="place-<?= $e($id) ?>" name="places[]" value="<?= $e($id) ?>" form="publish-form"<?= $p['off'] ? '' : ' checked' ?><?= $behind !== 0 ? ' data-behind' : '' ?>>
    <div class="pub-text">
      <div class="pub-name"><label for="place-<?= $e($id) ?>"><?= $e($p['name']) ?></label>
        <?php if (!$sent): ?><span class="badge badge-warn"><?= $t('Not published yet') ?></span>
        <?php elseif (empty($p['manifest']['complete'])): ?><span class="badge badge-warn"><?= $t('Unfinished') ?></span>
        <?php elseif ($behind === 0 && $changes === 0): ?><span class="badge"><?= $t('Up to date') ?></span>
        <?php elseif ($behind): ?><span class="badge pub-badge" title="<?= $t('This place missed earlier publishes. It gets those too.') ?>"><?= $behind === 1 ? $t('1 file behind') : $t('{n} files behind', ['n' => number_format($behind)]) ?></span>
        <?php endif ?>
      </div>
      <p><?= $t($kind) ?><?php if ($where !== ''): ?> · <code><?= $e($where) ?></code><?php endif ?></p>
      <?php if ($p['address'] !== null): ?><p><a href="<?= $e($p['address']) ?>" target="_blank" rel="noopener"><?= $e((string) preg_replace('#^https?://|/$#', '', $p['address'])) ?></a></p><?php endif ?>
      <?php if ($sent): ?><p><?= $t('Last published {!when}', ['when' => $time((string) $p['manifest']['at'])]) ?></p><?php endif ?>
    </div>
    <details class="pub-more" name="pub-more">
      <summary class="btn" aria-label="<?= $t('More for {name}', ['name' => $p['name']]) ?>"><?= Kinds::icon('more', 18) ?></summary>
      <div class="pub-menu">
        <a href="<?= $self ?>?r=publish-target&amp;id=<?= $e($id) ?>"><?= $t('Change') ?></a>
        <?php if ($sent): // the changes above are not in it: those go with the button ?>
        <?= $small('publish-run', $id, $picks ? $t('Publish again') : $t('Publish everything'), $picks ? [] : ['all' => 1], '', '', $running) ?>
        <?php endif ?>
        <?= $small('publish-target-delete', $id, $t('Remove'), [], 'link-danger', $t('Remove {name} from this list? Nothing is deleted where it published to.', ['name' => $p['name']])) ?>
      </div>
    </details>
  </li>
  <?php endforeach ?>
</ul>
<?php endif ?>

<details class="pub-add"<?= $places === [] ? ' open' : '' ?>>
  <summary><?= $t('Add a place to publish to') ?></summary>
  <?php if ($places === []): ?><p class="muted"><?= $t('The site goes there as plain files. After the first time, only what changed is sent.') ?></p><?php endif ?>
  <ul class="pub-kinds">
    <?php foreach (Kinds::ALL as $type => [$kind, $hint, $icon]): ?>
    <li><a class="pub-kind" href="<?= $self ?>?r=publish-target&amp;type=<?= $e($type) ?>"><?= Kinds::icon($icon) ?><span><strong><?= $t($kind) ?></strong><small><?= $t($hint) ?></small></span></a></li>
    <?php endforeach ?>
  </ul>
</details>

<button class="btn btn-primary pub-go" type="submit" form="publish-form" data-changes="<?= $changes ?>" data-label="<?= $label ?>" data-nothing="<?= $t('Nothing to publish') ?>"<?= $ready && $something && !$running ? '' : ' disabled' ?><?= !$ready || $running ? ' data-off' : '' ?>><?= $something ? $label : $t('Nothing to publish') ?></button>
<?php if ($places === []): ?>
<p class="muted"><?= $t('Without a place, publishing only updates this computer\'s copy of the site.') ?></p>
<?php else: ?>
<p class="muted pub-ticked"<?= $ticked === [] ? ' hidden' : '' ?>><?= $changes > 0 ? $t('Goes to the ticked places. You can undo a publish under {!history}.', ['history' => '<a href="' . $self . '?r=history">' . $t('History') . '</a>'])
    : ($toSend !== [] ? $t('Tick a place that is behind to send it what it misses.') : $t('Every place has the latest version.')) ?></p>
<p class="muted pub-unticked"<?= $ticked === [] ? '' : ' hidden' ?>><?= $changes > 0 ? $t('No place is ticked: this only updates this computer\'s copy of the site.') : $t('No place is ticked.') ?></p>
<?php endif ?>
