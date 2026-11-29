<?php

use Kanboard\Plugin\Deploy\Controller\DeployTaskController;

$deploy = DeployTaskController::sectionData($this->app, $task);
if ($deploy === []) {
    return;
}

$taskParams = ['plugin' => 'Deploy', 'task_id' => (int) $task['id']];
?>
<section id="deploy" class="deploy-section">
    <div class="page-header"><h2><?= t('Deploy') ?></h2></div>

    <?php if ($deploy['pendingRequestId'] > 0): ?>
        <p class="alert alert-success" role="status">
            <?= t('Deploy request %s needs approval.', $deploy['pendingRequestId']) ?>
            <?= $this->url->link(t('Approve'), 'DeployApprovalController', 'show', [
                'plugin' => 'Deploy', 'request_id' => $deploy['pendingRequestId'],
            ]) ?>
        </p>
    <?php endif ?>

    <?php if ($deploy['showSetup']): ?>
        <p><?= $this->url->link(t('Configure deployment targets'), 'DeployTargetController', 'index', [
            'plugin' => 'Deploy', 'project_id' => (int) $task['project_id'],
        ]) ?></p>
    <?php elseif ($deploy['showTargets']): ?>
        <table class="deploy-task-targets deploy-table" role="table">
            <thead role="rowgroup">
                <tr role="row">
                    <th scope="col" role="columnheader"><?= t('Target') ?></th>
                    <th scope="col" role="columnheader"><?= t('Actions') ?></th>
                </tr>
            </thead>
            <tbody role="rowgroup">
                <?php foreach ($deploy['targets'] as $target): ?>
                    <tr role="row">
                        <td role="cell">
                            <span class="deploy-cell-label" aria-hidden="true" data-deploy-label="<?= $this->text->e(t('Target')) ?>"></span>
                            <?= $this->text->e($target['label']) ?>
                            <?php if ($target['protected']): ?>
                                <?= $this->render('Deploy:layout/status', ['status' => 'protected', 'label' => t('needs approval')]) ?>
                            <?php endif ?>
                        </td>
                        <td role="cell">
                            <span class="deploy-cell-label" aria-hidden="true" data-deploy-label="<?= $this->text->e(t('Actions')) ?>"></span>
                            <form method="post" action="<?= $this->url->href('DeployTaskController', 'run', $taskParams) ?>">
                                <?= $this->form->csrf() ?>
                                <input type="hidden" name="target_id" value="<?= $target['id'] ?>">
                                <button type="submit" name="redeploy" value="0" class="btn"><?= t('Deploy') ?></button>
                                <button type="submit" name="redeploy" value="1" class="btn"><?= t('Redeploy') ?></button>
                                <?= $this->url->link(t('Change env'), 'DeployTaskController', 'env', $taskParams + ['target_id' => $target['id']]) ?>
                            </form>
                        </td>
                    </tr>
                <?php endforeach ?>
            </tbody>
        </table>
    <?php endif ?>

    <?php if ($deploy['requests'] !== []): ?>
        <?= $this->render('Deploy:task/requests', $deploy) ?>
        <?= $this->render('Deploy:task/log', ['logPanels' => $deploy['logPanels']]) ?>
    <?php endif ?>
</section>
