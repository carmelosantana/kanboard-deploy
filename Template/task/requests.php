<table class="deploy-task-requests deploy-table" role="table">
    <thead role="rowgroup">
        <tr role="row">
            <th scope="col" role="columnheader"><?= t('Request') ?></th>
            <th scope="col" role="columnheader"><?= t('Status') ?></th>
            <th scope="col" role="columnheader"><?= t('Action') ?></th>
            <th scope="col" role="columnheader"><?= t('Target') ?></th>
            <th scope="col" role="columnheader"><?= t('Requester') ?></th>
            <th scope="col" role="columnheader"><?= t('Created') ?></th>
            <th scope="col" role="columnheader"><?= t('Finished') ?></th>
            <th scope="col" role="columnheader"><?= t('Approver') ?></th>
            <th scope="col" role="columnheader"><?= t('Environment keys') ?></th>
            <?php if ($canWrite): ?>
                <th scope="col" role="columnheader"><?= t('Actions') ?></th>
            <?php endif ?>
        </tr>
    </thead>
    <tbody role="rowgroup">
        <?php foreach ($requests as $request): ?>
            <?php $requestParams = ['plugin' => 'Deploy', 'request_id' => $request['id']]; ?>
            <tr role="row">
                <td role="cell"><span class="deploy-cell-label" aria-hidden="true"
                    data-deploy-label="<?= $this->text->e(t('Request')) ?>"></span>#<?= $request['id'] ?></td>
                <td role="cell"><span class="deploy-cell-label" aria-hidden="true"
                    data-deploy-label="<?= $this->text->e(t('Status')) ?>"></span><?= trim($this->render('Deploy:layout/status', ['status' => $request['status']])) ?></td>
                <td role="cell">
                    <span class="deploy-cell-label" aria-hidden="true" data-deploy-label="<?= $this->text->e(t('Action')) ?>"></span>
                    <?= $this->text->e($request['action']) ?>
                </td>
                <td role="cell">
                    <span class="deploy-cell-label" aria-hidden="true" data-deploy-label="<?= $this->text->e(t('Target')) ?>"></span>
                    <?= $this->text->e($targetLabels[$request['target_id']] ?? '#'.$request['target_id']) ?>
                </td>
                <td role="cell">
                    <span class="deploy-cell-label" aria-hidden="true" data-deploy-label="<?= $this->text->e(t('Requester')) ?>"></span>
                    <?= $this->text->e($usernames[$request['requested_by']] ?? '#'.$request['requested_by']) ?>
                </td>
                <?php foreach (['created_at' => t('Created'), 'finished_at' => t('Finished')] as $field => $label): ?>
                    <td role="cell">
                        <?php if ($request[$field] !== null): ?>
                            <span class="deploy-cell-label" aria-hidden="true" data-deploy-label="<?= $this->text->e($label) ?>"></span>
                            <time datetime="<?= gmdate(DATE_ATOM, $request[$field]) ?>"><?= $this->text->e($this->dt->datetime($request[$field])) ?></time>
                        <?php endif ?>
                    </td>
                <?php endforeach ?>
                <td role="cell">
                    <?php if ($request['approved_by'] !== null): ?>
                        <span class="deploy-cell-label" aria-hidden="true" data-deploy-label="<?= $this->text->e(t('Approver')) ?>"></span>
                        <?= $this->text->e($usernames[$request['approved_by']] ?? '#'.$request['approved_by']) ?>
                    <?php endif ?>
                </td>
                <td role="cell">
                    <?php if ($request['env_keys'] !== []): ?>
                        <span class="deploy-cell-label" aria-hidden="true" data-deploy-label="<?= $this->text->e(t('Environment keys')) ?>"></span>
                        <ul>
                            <?php foreach ($request['env_keys'] as $name => $change): ?>
                                <li><code><?= $this->text->e($name) ?></code> (<?= $this->text->e($change['op']) ?>)</li>
                            <?php endforeach ?>
                        </ul>
                    <?php endif ?>
                </td>
                <?php if ($canWrite): ?>
                    <td role="cell">
                        <?php if (in_array($request['status'], ['queued', 'running'], true)): ?>
                            <span class="deploy-cell-label" aria-hidden="true" data-deploy-label="<?= $this->text->e(t('Actions')) ?>"></span>
                            <form method="post" action="<?= $this->url->href('DeployTaskController', 'cancel', $requestParams) ?>">
                                <?= $this->form->csrf() ?>
                                <button type="submit" class="btn"><?= t('Cancel') ?></button>
                            </form>
                        <?php elseif ($request['status'] === 'pending_approval'): ?>
                            <span class="deploy-cell-label" aria-hidden="true" data-deploy-label="<?= $this->text->e(t('Actions')) ?>"></span>
                            <?php if ($request['can_withdraw']): ?>
                                <form method="post" action="<?= $this->url->href('DeployTaskController', 'withdraw', $requestParams) ?>">
                                    <?= $this->form->csrf() ?>
                                    <button type="submit" class="btn"><?= t('Withdraw') ?></button>
                                </form>
                            <?php endif ?>
                            <?= $this->url->link(t('Approve'), 'DeployApprovalController', 'show', $requestParams) ?>
                        <?php endif ?>
                    </td>
                <?php endif ?>
            </tr>
        <?php endforeach ?>
    </tbody>
</table>
