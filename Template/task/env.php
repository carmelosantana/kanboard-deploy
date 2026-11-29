<?php
$params = ['plugin' => 'Deploy', 'task_id' => $taskId, 'target_id' => $targetId];
?>
<section class="deploy-env">
    <div class="page-header"><h2><?= t('Change env') ?> · <?= $this->text->e($targetLabel) ?></h2></div>
    <?php if ($protected): ?>
        <p><?= t('Changes to this target need approval.') ?></p>
    <?php endif ?>

    <form method="post" action="<?= $this->url->href('DeployTaskController', 'env', $params) ?>">
        <?= $this->form->csrf() ?>
        <?php if ($keys !== []): ?>
            <fieldset>
                <legend><?= t('Unset existing keys') ?></legend>
                <?php foreach ($keys as $key): ?>
                    <label>
                        <input type="checkbox" name="unset[]" value="<?= $this->text->e($key) ?>"<?= in_array($key, $unsetNames, true) ? ' checked' : '' ?>>
                        <?= $this->text->e($key) ?>
                    </label>
                <?php endforeach ?>
            </fieldset>
        <?php endif ?>
        <fieldset>
            <legend><?= t('Set keys') ?></legend>
            <div data-deploy-env-rows>
                <?php foreach ($setNames as $name): ?>
                    <div class="deploy-env-row">
                        <label>
                            <?= t('Key name') ?>
                            <input type="text" name="set_name[]" value="<?= $this->text->e($name) ?>">
                        </label>
                        <label>
                            <?= t('Value') ?>
                            <input type="password" name="set_value[]" autocomplete="off">
                        </label>
                        <button type="button" data-deploy-env-remove hidden><?= t('Remove row') ?></button>
                    </div>
                <?php endforeach ?>
            </div>
            <button type="button" data-deploy-env-add hidden><?= t('Add row') ?></button>
        </fieldset>
        <div class="form-actions">
            <button type="submit" class="btn btn-blue"><?= t('Submit changes') ?></button>
            <?= $this->url->link(t('Back to task'), 'TaskViewController', 'show', ['task_id' => $taskId], anchor: 'deploy') ?>
        </div>
    </form>
</section>
