<?php
/** Add or change a publish target. Secret fields are never shown back: leaving one empty keeps the saved one. */
$value = static fn (string $f): string => (string) ($input[$f] ?? ($target['settings'][$f] ?? ''));
?>
<link rel="stylesheet" href="/_lou-desktop/publish.css">
<div class="page-head">
  <h1 class="pub-title"><span class="pub-icon"><?= \LouLocal\Publish\Kinds::icon(\LouLocal\Publish\Kinds::ALL[$type][2] ?? 'server') ?></span> <?= $target ? $t('Change {name}', ['name' => $target['name']]) : $t($def['label']) ?></h1>
</div>
<?php if ($error): ?><div class="alert alert-error"><?= $e($error) ?></div><?php endif ?>
<form method="post" action="<?= $self ?>?r=publish-target" class="card stack pub-form">
  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
  <input type="hidden" name="id" value="<?= $e((string) ($target['id'] ?? '')) ?>">
  <input type="hidden" name="type" value="<?= $e($type) ?>">
  <label><?= $t('Name') ?> <input name="name" maxlength="80" value="<?= $e((string) ($input['name'] ?? ($target['name'] ?? ''))) ?>" placeholder="<?= $t($def['label']) ?>"></label>
  <?php foreach ($def['settings'] as $field => $f): [$label, $kind, $required] = $f; $help = $f[3] ?? ''; ?>
    <?php if ($kind === 'bool'): ?>
    <?php $on = $target === null && $input === [] ? (bool) ($f[4] ?? false) : (bool) ($input[$field] ?? ($target['settings'][$field] ?? false)); ?>
    <label class="check"><input type="checkbox" name="s_<?= $e($field) ?>" value="1"<?= $on ? ' checked' : '' ?>> <?= $t($label) ?></label>
    <?php elseif ($kind === 'secret' && $field === 'private_key'): ?>
    <label><?= $t($label) ?>
      <textarea name="s_<?= $e($field) ?>" rows="4" autocomplete="off" spellcheck="false" placeholder="<?= !empty($secretsSaved[$field]) ? $t('Saved in the keychain. Leave empty to keep it.') : '' ?>"></textarea>
    </label>
    <?php elseif ($kind === 'secret'): ?>
    <label><?= $t($label) ?>
      <input type="password" name="s_<?= $e($field) ?>" autocomplete="off"<?= $required && empty($secretsSaved[$field]) ? ' required' : '' ?> placeholder="<?= !empty($secretsSaved[$field]) ? $t('Saved in the keychain. Leave empty to keep it.') : '' ?>">
    </label>
    <?php elseif ($kind === 'path'): ?>
    <?php // Browse… opens the system's own folder picker or save dialog; Lou Desktop's window shows the button (PICK_JS in lib.rs) ?>
    <label for="s_<?= $e($field) ?>"><?= $t($label) ?></label>
    <div class="field-row">
      <input id="s_<?= $e($field) ?>" name="s_<?= $e($field) ?>" value="<?= $e($value($field)) ?>"<?= $required ? ' required' : '' ?> spellcheck="false">
      <button class="btn" type="button" data-desktop-pick="<?= $type === 'zip' ? 'zip' : 'folder' ?>" data-for="s_<?= $e($field) ?>" hidden><?= $t('Browse…') ?></button>
    </div>
    <?php else: ?>
    <label><?= $t($label) ?> <input name="s_<?= $e($field) ?>" value="<?= $e($value($field)) ?>"<?= $required ? ' required' : '' ?>></label>
    <?php endif ?>
    <?php if ($help !== ''): ?><p class="muted"><small><?= $t($help) ?></small></p><?php endif ?>
  <?php endforeach ?>
  <?php if (!empty($target['settings']['host_key'])): ?><p class="muted"><small><?= $t('Server identity you accepted: {key}', ['key' => (string) $target['settings']['host_key']]) ?></small></p><?php endif ?>
  <?php if (!empty($target['settings']['cert_key'])): ?><p class="muted"><small><?= $t('Server identity you accepted: {key}', ['key' => (string) $target['settings']['cert_key']]) ?></small></p><?php endif ?>
  <p class="muted"><small><?= $t('Passwords and tokens are kept in this computer\'s keychain, never in the site or its file.') ?></small></p>
  <div><button class="btn btn-primary" type="submit"><?= $t('Save') ?></button> <a class="btn" href="<?= $self ?>?r=publish"><?= $t('Cancel') ?></a></div>
</form>
