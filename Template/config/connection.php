<?php
$route = ['plugin' => 'Deploy', 'connection_id' => (int) $connection['id']];
$sharedProjects = array_intersect_key($projects, $connection['shares']);
$availableProjects = array_diff_key($projects, $connection['shares']);
$projectFieldId = 'deploy-share-project-'.$route['connection_id'];
$checkUrl = $this->url->href('DeploySettingsController', 'check', $route);
$checkJsonUrl = $checkUrl.(str_contains($checkUrl, '?') ? '&amp;' : '?').'format=json';
?>
<article data-part="record">
    <div>
        <h4 data-part="title"><?= $this->text->e($connection['name']) ?></h4>
        <div data-part="meta">
            <dl data-slot="fact-list">
                <dt><?= t('Base URL') ?></dt>
                <dd><?= $this->text->e($connection['base_url']) ?></dd>
                <dd></dd>
                <dt><?= t('Allow private addresses') ?></dt>
                <dd><?= $connection['allow_private'] ? t('Yes') : t('No') ?></dd>
                <dd></dd>
                <dt><?= t('Last check status') ?></dt>
                <dd><?= $this->text->e($connectionStatusLabel($connection['last_check_status'])) ?></dd>
                <dd></dd>
                <dt><?= t('Dokploy version') ?></dt>
                <dd><?= $this->text->e($connection['backend_version'] ?? t('Unknown')) ?></dd>
                <dd></dd>
            </dl>
        </div>

        <div data-part="actions">
            <div>
                <?php // Harbor binds test-action to its own CSRF form. Core can submit it directly. ?>
                <form method="post" action="<?= $checkUrl ?>" data-settings-form>
                    <?= $this->form->csrf() ?>
                    <div data-slot="test-action">
                        <button class="btn" type="submit" data-test-url="<?= $checkJsonUrl ?>"><?= t('Check connection') ?></button>
                        <output role="status"></output>
                    </div>
                </form>

                <details>
                    <summary><?= t('Project sharing') ?></summary>
                    <h5><?= t('Shared projects') ?></h5>
                    <?php if ($sharedProjects === []): ?>
                        <p><?= t('This connection has no shared projects.') ?></p>
                    <?php else: ?>
                        <ul>
                            <?php foreach ($sharedProjects as $projectId => $name): ?>
                                <li>
                                    <form method="post" action="<?= $this->url->href('DeploySettingsController', 'unshare', $route) ?>">
                                        <?= $this->form->csrf() ?>
                                        <input type="hidden" name="project_id" value="<?= (int) $projectId ?>">
                                        <?= $this->text->e($name) ?>
                                        <button class="btn" type="submit"><?= t('Unshare') ?></button>
                                    </form>
                                </li>
                            <?php endforeach ?>
                        </ul>
                    <?php endif ?>

                    <?php if ($availableProjects !== []): ?>
                        <form method="post" action="<?= $this->url->href('DeploySettingsController', 'share', $route) ?>">
                            <?= $this->form->csrf() ?>
                            <div data-slot="setting" data-width="md" data-stack>
                                <label for="<?= $projectFieldId ?>"><?= t('Project') ?></label>
                                <p class="form-help" data-part="desc" id="<?= $projectFieldId ?>-desc">
                                    <?= t('Allow this project to deploy using the connection.') ?>
                                </p>
                                <div data-part="control">
                                    <select class="form-select" name="project_id" id="<?= $projectFieldId ?>" aria-describedby="<?= $projectFieldId ?>-desc" required>
                                        <option value=""><?= t('Choose a project') ?></option>
                                        <?php foreach ($availableProjects as $projectId => $name): ?>
                                            <option value="<?= (int) $projectId ?>"><?= $this->text->e($name) ?></option>
                                        <?php endforeach ?>
                                    </select>
                                </div>
                            </div>
                            <button class="btn" type="submit"><?= t('Share connection') ?></button>
                        </form>
                    <?php endif ?>
                </details>
            </div>
        </div>
    </div>
</article>
