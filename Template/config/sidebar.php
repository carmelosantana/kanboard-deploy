<?php if ($this->user->isAdmin()): ?>
    <li <?= $this->app->checkMenuSelection('SettingsController', '', 'Deploy') ?>>
        <?= $this->url->link(t('Deploy'), 'SettingsController', 'index', ['plugin' => 'Deploy']) ?>
    </li>
<?php endif ?>
