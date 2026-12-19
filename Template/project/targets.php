<?php $route = ['plugin' => 'Deploy', 'project_id' => (int) $project['id']]; ?>
<div class="page-header">
    <h2><?= t('Deploy targets') ?></h2>
</div>

<?php if ($targets === []): ?>
    <p><?= t('No targets added.') ?></p>
<?php else: ?>
    <table class="deploy-targets deploy-table" role="table">
        <thead role="rowgroup">
            <tr role="row">
                <th scope="col" role="columnheader"><?= t('Label') ?></th>
                <th scope="col" role="columnheader"><?= t('Kind') ?></th>
                <th scope="col" role="columnheader"><?= t('Service') ?></th>
                <th scope="col" role="columnheader"><?= t('Environment') ?></th>
                <th scope="col" role="columnheader"><?= t('Actions') ?></th>
            </tr>
        </thead>
        <tbody role="rowgroup">
            <?php foreach ($targets as $target): ?>
                <?php $targetRoute = $route + ['target_id' => (int) $target['id']]; ?>
                <tr role="row">
                    <td role="cell">
                        <span class="deploy-cell-label" aria-hidden="true" data-deploy-label="<?= $this->text->e(t('Label')) ?>"></span>
                        <?= $this->text->e($target['label']) ?>
                        <?php if ($target['protected']): ?>
                            <?= $this->render('Deploy:layout/status', ['status' => 'protected', 'label' => t('Protected')]) ?>
                        <?php endif ?>
                    </td>
                    <td role="cell">
                        <span class="deploy-cell-label" aria-hidden="true" data-deploy-label="<?= $this->text->e(t('Kind')) ?>"></span>
                        <?= $this->text->e($target['service_kind']) ?>
                    </td>
                    <td role="cell">
                        <span class="deploy-cell-label" aria-hidden="true" data-deploy-label="<?= $this->text->e(t('Service')) ?>"></span>
                        <?= $this->text->e($target['service_name']) ?>
                    </td>
                    <td role="cell">
                        <span class="deploy-cell-label" aria-hidden="true" data-deploy-label="<?= $this->text->e(t('Environment')) ?>"></span>
                        <?= $this->text->e($target['environment_name'] ?: t('Default')) ?>
                    </td>
                    <td role="cell">
                        <span class="deploy-cell-label" aria-hidden="true" data-deploy-label="<?= $this->text->e(t('Actions')) ?>"></span>
                        <?php if ($canProtect || ! $target['protected']): ?>
                            <form method="post" action="<?= $this->url->href('DeployTargetController', 'remove', $targetRoute) ?>">
                                <?= $this->form->csrf() ?>
                                <button class="btn" type="submit"><?= t('Remove') ?></button>
                            </form>
                        <?php endif ?>
                        <?php if ($canProtect): ?>
                            <form method="post" action="<?= $this->url->href('DeployTargetController', 'protect', $targetRoute) ?>">
                                <?= $this->form->csrf() ?>
                                <input type="hidden" name="protected" value="<?= $target['protected'] ? '0' : '1' ?>">
                                <button class="btn" type="submit"><?= $target['protected'] ? t('Unprotect') : t('Protect') ?></button>
                            </form>
                        <?php endif ?>
                    </td>
                </tr>
            <?php endforeach ?>
        </tbody>
    </table>
<?php endif ?>

<section>
    <h3><?= t('Add a target') ?></h3>
    <?php if ($connections === []): ?>
        <p><?= t('No Deploy connections are shared with this project.') ?></p>
    <?php endif ?>
    <?php foreach ($connections as $connection): ?>
        <article class="deploy-connection-picker">
            <h4><?= $this->text->e($connection['name']) ?></h4>
            <?php
                $connectionId = (int) $connection['id'];
                $status = $connectionStatusMessage($connection['last_check_status']);
            ?>
            <?php if ($status !== ''): ?>
                <p><?= $this->text->e($status) ?></p>
            <?php endif ?>
            <form method="post" action="<?= $this->url->href('DeployTargetController', 'services', $route + ['connection_id' => $connectionId]) ?>">
                <?= $this->form->csrf() ?>
                <button class="btn" type="submit"><?= t('Load services') ?></button>
            </form>
            <?php if ($loadedConnectionId === $connectionId && $entries !== []): ?>
                <form method="post" action="<?= $this->url->href('DeployTargetController', 'add', $route) ?>">
                    <?= $this->form->csrf() ?>
                    <input type="hidden" name="connection_id" value="<?= $connectionId ?>">
                    <p>
                        <label>
                            <?= t('Service') ?>
                            <select name="selection" required>
                                <option value=""><?= t('Select a service') ?></option>
                                <?php foreach ($entries as $entry): ?>
                                    <?php $selection = json_encode([$entry['service_kind'], $entry['service_id'], $entry['environment_id']], JSON_HEX_AMP); ?>
                                    <option value="<?= $this->text->e($selection) ?>">
                                        <?= $this->text->e($entry['project_name']) ?> /
                                        <?= $this->text->e($entry['environment_name'] ?: t('Default')) ?> /
                                        <?= $this->text->e($entry['service_name']) ?>
                                        (<?= $this->text->e($entry['service_kind']) ?>)
                                    </option>
                                <?php endforeach ?>
                            </select>
                        </label>
                    </p>
                    <p><label><?= t('Label') ?> <input type="text" name="label" maxlength="100" required></label></p>
                    <button class="btn btn-blue" type="submit"><?= t('Add target') ?></button>
                </form>
            <?php endif ?>
        </article>
    <?php endforeach ?>
</section>
