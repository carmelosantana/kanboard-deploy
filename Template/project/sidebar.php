<?php if ($this->user->hasProjectAccess('TargetController', 'index', $project['id'])): ?>
    <li <?= $this->app->checkMenuSelection('TargetController', '', 'Deploy') ?>>
        <?= $this->url->link(t('Deploy'), 'TargetController', 'index', ['plugin' => 'Deploy', 'project_id' => $project['id']]) ?>
    </li>
<?php endif ?>
