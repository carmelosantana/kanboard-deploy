<section class="deploy-approval">
    <div class="page-header"><h2><?= $this->text->e($title) ?></h2></div>

    <?php if ($is_ajax): ?>
        <?= $this->app->flashMessage() ?>
    <?php endif ?>

    <?php if ($refusal !== null): ?>
        <p class="alert alert-error"><?= $this->text->e($refusal) ?></p>
    <?php endif ?>

    <?php if ($details !== null): ?>
        <dl>
            <dt><?= t('Target') ?></dt>
            <dd><?= $this->text->e($details['target']) ?></dd>
            <dt><?= t('Service') ?></dt>
            <dd><?= $this->text->e($details['service'] ?? t('Unavailable')) ?></dd>
            <dt><?= t('Action') ?></dt>
            <dd><?= $this->text->e($details['action']) ?></dd>
            <dt><?= t('Requester') ?></dt>
            <dd><?= $this->text->e($details['requester']) ?></dd>
            <dt><?= t('Created') ?></dt>
            <dd><time datetime="<?= gmdate(DATE_ATOM, $details['createdAt']) ?>"><?= $this->text->e($this->dt->datetime($details['createdAt'])) ?></time></dd>
            <?php if ($details['expiresAt'] !== null): ?>
                <dt><?= t('Expires') ?></dt>
                <dd><time datetime="<?= gmdate(DATE_ATOM, $details['expiresAt']) ?>"><?= $this->text->e($this->dt->datetime($details['expiresAt'])) ?></time></dd>
            <?php endif ?>
        </dl>

        <?php if ($details['showDiff']): ?>
            <h3><?= t('Environment changes') ?></h3>
            <form method="post" action="<?= $this->url->href('DeployApprovalController', 'diff', ['plugin' => 'Deploy', 'request_id' => $requestId]) ?>">
                <?= $this->form->csrf() ?>
                <button type="submit" class="btn"><?= t('Preview environment diff') ?></button>
            </form>
            <?php if (!$details['preview']): ?>
                <ul>
                    <?php foreach ($details['operations'] as $key => $op): ?>
                        <li><code><?= $this->text->e($key) ?></code>: <?= $this->text->e($op) ?></li>
                    <?php endforeach ?>
                </ul>
            <?php elseif ($details['diff'] === null): ?>
                <p><?= t('Environment diff unavailable.') ?></p>
            <?php elseif ($details['diff'] === []): ?>
                <p><?= t('No environment key changes.') ?></p>
            <?php else: ?>
                <ul>
                    <?php foreach ($details['diff'] as $line): ?>
                        <li><code><?= $this->text->e($line) ?></code></li>
                    <?php endforeach ?>
                </ul>
            <?php endif ?>
        <?php endif ?>
    <?php endif ?>

    <?php if ($showPasswordHint): ?>
        <p><?= t("Your account signs in without a Kanboard password, so it can't approve deploys.") ?></p>
    <?php endif ?>

    <?php if ($canApprove): ?>
        <form method="post" action="<?= $this->url->href('DeployApprovalController', 'approve', ['plugin' => 'Deploy', 'request_id' => $requestId]) ?>">
            <?= $this->form->csrf() ?>
            <label>
                <?= t('Kanboard password') ?>
                <input type="password" name="password" autocomplete="current-password" required>
            </label>
            <?php if ($needsOtp): ?>
                <label>
                    <?= t('6-digit 2FA code') ?>
                    <input type="text" name="otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
                </label>
            <?php endif ?>
            <div class="form-actions">
                <button type="submit" class="btn btn-blue"><?= t('Approve') ?></button>
            </div>
        </form>
    <?php endif ?>

    <?php if ($details !== null): ?>
        <?= $this->url->link(t('Back to task'), 'TaskViewController', 'show', ['task_id' => $details['taskId']], anchor: 'deploy') ?>
    <?php endif ?>
</section>
