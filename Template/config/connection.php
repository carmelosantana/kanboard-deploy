<?php
$route = ['plugin' => 'Deploy', 'connection_id' => (int) $connection['id']];
$sharedProjects = array_intersect_key($projects, $connection['shares']);
$availableProjects = array_diff_key($projects, $connection['shares']);
?>
<article class="deploy-connection">
    <h4><?= $this->text->e($connection['name']) ?></h4>
    <dl>
        <dt><?= t('Base URL') ?></dt>
        <dd><?= $this->text->e($connection['base_url']) ?></dd>
        <dt>allow_private</dt>
        <dd><?= $connection['allow_private'] ? t('Yes') : t('No') ?></dd>
        <dt><?= t('Last check status') ?></dt>
        <dd><?= $this->render('Deploy:layout/status', [
            'status' => $connection['last_check_status'] ?? 'unchecked',
            'label' => $connectionStatusLabel($connection['last_check_status']),
        ]) ?></dd>
        <dt><?= t('Dokploy version') ?></dt>
        <dd><?= $this->text->e($connection['backend_version'] ?? t('Unknown')) ?></dd>
    </dl>

    <h5><?= t('Shared projects') ?></h5>
    <?php if ($sharedProjects === []): ?>
        <p><?= t('This connection has no shared projects.') ?></p>
    <?php else: ?>
        <ul>
            <?php foreach ($sharedProjects as $projectId => $name): ?>
                <li>
                    <form method="post" action="<?= $this->url->href('DeploySettingsController', 'unshare', $route) ?>">
                        <?= $this->form->csrf() ?>
                        <input type="hidden" name="project_id" value="<?= (int) $projectId ?>">
                        <?= $this->text->e($name) ?>
                        <button class="btn" type="submit"><?= t('Unshare') ?></button>
                    </form>
                </li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>

    <?php if ($availableProjects !== []): ?>
        <form method="post" action="<?= $this->url->href('DeploySettingsController', 'share', $route) ?>">
            <?= $this->form->csrf() ?>
            <label>
                <?= t('Project') ?>
                <select name="project_id" required>
                    <option value=""><?= t('Choose a project') ?></option>
                    <?php foreach ($availableProjects as $projectId => $name): ?>
                        <option value="<?= (int) $projectId ?>"><?= $this->text->e($name) ?></option>
                    <?php endforeach ?>
                </select>
            </label>
            <button class="btn" type="submit"><?= t('Share connection') ?></button>
        </form>
    <?php endif ?>

    <form method="post" action="<?= $this->url->href('DeploySettingsController', 'check', $route) ?>">
        <?= $this->form->csrf() ?>
        <button class="btn" type="submit"><?= t('Check connection') ?></button>
    </form>
    <form method="post" action="<?= $this->url->href('DeploySettingsController', 'remove', $route) ?>">
        <?= $this->form->csrf() ?>
        <button class="btn btn-red" type="submit"><?= t('Remove connection') ?></button>
    </form>
</article>
