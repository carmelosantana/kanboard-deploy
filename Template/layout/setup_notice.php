<?php if (in_array('fail', $deployChecks, true)): ?>
    <p class="alert alert-error deploy-setup-notice" role="alert">
        <?= t('Deploy setup needs attention.') ?>
        <?= $this->url->link(t('Deploy settings'), 'DeploySettingsController', 'index', ['plugin' => 'Deploy']) ?>
    </p>
<?php endif ?>
