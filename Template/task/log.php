<?php require __DIR__.'/requests.php'; ?>

<?php foreach ($logPanels as $panel): ?>
    <figure class="deploy-log">
        <figcaption><?= t('Log for request %s', $panel['id']) ?></figcaption>
        <?php if ($panel['status'] !== null): ?>
            <pre data-deploy-log="<?= $this->url->href('DeployTaskController', 'log', [
                'plugin' => 'Deploy', 'request_id' => $panel['id'],
            ]) ?>" data-deploy-status="<?= $this->text->e($panel['status']) ?>"></pre>
        <?php else: ?>
            <pre>
<?= $this->text->e($panel['tail']) ?></pre>
        <?php endif ?>
    </figure>
<?php endforeach ?>
