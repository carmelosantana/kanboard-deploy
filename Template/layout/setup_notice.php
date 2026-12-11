<?php if (in_array('fail', $deployChecks, true)): ?>
    <p class="alert alert-error deploy-setup-notice" role="alert">
        <i class="fa fa-exclamation-triangle" aria-hidden="true"></i>
        <span><?= t('Deploy setup needs attention.') ?></span>
        <?= $this->url->link(t('Deploy settings'), 'DeploySettingsController', 'index', ['plugin' => 'Deploy']) ?>
    </p>
<?php endif ?>
