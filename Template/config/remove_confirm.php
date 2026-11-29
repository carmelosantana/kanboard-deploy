<div class="page-header">
    <h2><?= t('Remove connection') ?></h2>
</div>

<div class="confirm">
    <p class="alert alert-info">
        <?= t('Remove the connection “%s”? Deployments using this connection will stop.', $name) ?>
    </p>
    <form method="post" action="<?= $this->url->href('DeploySettingsController', 'remove', ['plugin' => 'Deploy', 'connection_id' => $connectionId]) ?>">
        <?= $this->form->csrf() ?>
        <input type="hidden" name="confirmed" value="1">
        <?= $this->modal->submitButtons(['submitLabel' => t('Remove connection'), 'color' => 'red']) ?>
    </form>
</div>
