<?php
/** File → Keep history with the site…: whether the change history travels in the .lou file (or the site's folder). */
$mb = $size['bytes'] >= 1048576 ? round($size['bytes'] / 1048576, 1) . ' MB' : max(1, (int) round($size['bytes'] / 1024)) . ' KB';
?>
<link rel="stylesheet" href="/_lou-desktop/publish.css">
<div class="page-head">
  <h1><?= $t('Keep history with the site') ?></h1>
</div>
<form method="post" action="<?= $self ?>?r=keep-history" class="card stack pub-form">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <p><?= $t('The history lets you see and undo what earlier publishes changed. It normally stays on this computer, so the site\'s file stays small.') ?></p>
  <label class="check"><input type="checkbox" name="on" value="1"<?= $on ? ' checked' : '' ?>> <?= $t('Save the history with the site') ?></label>
  <p class="muted"><small><?= $t('Turn it on to have the history on another computer too. Whoever gets the file can then see earlier versions of the texts and pictures.') ?>
    <?php if ($size['entries'] > 0): ?><?= $t('Now {n} entries, about {size} before compression.', ['n' => $size['entries'], 'size' => $mb]) ?><?php else: ?><?= $t('There is no history yet.') ?><?php endif ?></small></p>
  <div><button class="btn btn-primary" type="submit"><?= $t('Save') ?></button> <a class="btn" href="<?= $self ?>?r=history"><?= $t('See the history') ?></a></div>
</form>
