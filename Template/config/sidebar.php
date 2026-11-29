<?php if ($this->user->isAdmin()): ?>
    <li <?= $this->app->checkMenuSelection('DeploySettingsController', '', 'Deploy') ?>>
        <?= $this->url->link(t('Deploy'), 'DeploySettingsController', 'index', ['plugin' => 'Deploy']) ?>
    </li>
<?php endif ?>
