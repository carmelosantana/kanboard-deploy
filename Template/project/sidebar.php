<?php if ($this->user->hasProjectAccess('DeployTargetController', 'index', $project['id'])): ?>
    <li <?= $this->app->checkMenuSelection('DeployTargetController', '', 'Deploy') ?>>
        <?= $this->url->link(t('Deploy'), 'DeployTargetController', 'index', ['plugin' => 'Deploy', 'project_id' => $project['id']]) ?>
    </li>
<?php endif ?>
