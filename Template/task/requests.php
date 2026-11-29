<table class="deploy-task-requests">
    <thead>
        <tr>
            <th scope="col"><?= t('Request') ?></th>
            <th scope="col"><?= t('Status') ?></th>
            <th scope="col"><?= t('Action') ?></th>
            <th scope="col"><?= t('Target') ?></th>
            <th scope="col"><?= t('Requester') ?></th>
            <th scope="col"><?= t('Created') ?></th>
            <th scope="col"><?= t('Finished') ?></th>
            <th scope="col"><?= t('Approver') ?></th>
            <th scope="col"><?= t('Environment keys') ?></th>
            <?php if ($canWrite): ?>
                <th scope="col"><?= t('Actions') ?></th>
            <?php endif ?>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($requests as $request): ?>
            <?php $requestParams = ['plugin' => 'Deploy', 'request_id' => $request['id']]; ?>
            <tr>
                <td>#<?= $request['id'] ?></td>
                <td><?= $this->text->e($request['status']) ?></td>
                <td><?= $this->text->e($request['action']) ?></td>
                <td><?= $this->text->e($targetLabels[$request['target_id']] ?? '#'.$request['target_id']) ?></td>
                <td><?= $this->text->e($usernames[$request['requested_by']] ?? '#'.$request['requested_by']) ?></td>
                <?php foreach (['created_at', 'finished_at'] as $field): ?>
                    <td>
                        <?php if ($request[$field] !== null): ?>
                            <time datetime="<?= gmdate(DATE_ATOM, $request[$field]) ?>"><?= $this->text->e($this->dt->datetime($request[$field])) ?></time>
                        <?php endif ?>
                    </td>
                <?php endforeach ?>
                <td>
                    <?php if ($request['approved_by'] !== null): ?>
                        <?= $this->text->e($usernames[$request['approved_by']] ?? '#'.$request['approved_by']) ?>
                    <?php endif ?>
                </td>
                <td>
                    <?php if ($request['env_keys'] !== []): ?>
                        <ul>
                            <?php foreach ($request['env_keys'] as $name => $change): ?>
                                <li><code><?= $this->text->e($name) ?></code> (<?= $this->text->e($change['op']) ?>)</li>
                            <?php endforeach ?>
                        </ul>
                    <?php endif ?>
                </td>
                <?php if ($canWrite): ?>
                    <td>
                        <?php if (in_array($request['status'], ['queued', 'running'], true)): ?>
                            <form method="post" action="<?= $this->url->href('DeployTaskController', 'cancel', $requestParams) ?>">
                                <?= $this->form->csrf() ?>
                                <button type="submit" class="btn"><?= t('Cancel') ?></button>
                            </form>
                        <?php elseif ($request['status'] === 'pending_approval'): ?>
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
