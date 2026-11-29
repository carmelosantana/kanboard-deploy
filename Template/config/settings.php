<?php
$checkLabels = [
    'vault' => e('Vault with Server sharing'),
    'foreman' => e('Foreman'),
    'seal_key' => 'DEPLOY_SEAL_KEY_FILE',
    'sodium' => e('Sodium'),
    'connections' => e('Connections'),
];
$statusLabels = ['ok' => t('OK'), 'warn' => t('Warning'), 'fail' => t('Failed')];
?>
<div data-slot="settings-page" data-layout="split">
    <div class="page-header" data-slot="settings-intro">
        <h2><?= t('Deploy settings') ?></h2>
        <p><?= t('Manage Dokploy connections and choose which Kanboard projects can deploy through them.') ?></p>
    </div>

    <section data-slot="settings-section" id="deploy-setup-checks">
        <header><h3><?= t('Deployment checks') ?></h3></header>
        <div data-part="body">
            <ul data-slot="check-list">
                <?php foreach ($checks as $id => $status): ?>
                    <li data-state="<?= $this->text->e($status) ?>">
                        <span><?= $this->text->e($checkLabels[$id]) ?></span>
                        <span><?= $statusLabels[$status] ?></span>
                    </li>
                <?php endforeach ?>
            </ul>
        </div>
    </section>

    <section data-slot="settings-section" id="deploy-connections" data-own-actions>
        <header><h3><?= t('Connections') ?></h3></header>
        <div data-part="body">
            <?php if ($connections === []): ?>
                <p><?= t('No connections added.') ?></p>
            <?php else: ?>
                <div data-slot="record-list">
                    <?php foreach ($connections as $connection): ?>
                        <?= $this->render('Deploy:config/connection', [
                            'connection' => $connection, 'projects' => $projects, 'connectionStatusLabel' => $connectionStatusLabel,
                        ]) ?>
                    <?php endforeach ?>
                </div>
            <?php endif ?>
        </div>
    </section>

    <form method="post" action="<?= $this->url->href('DeploySettingsController', 'save', ['plugin' => 'Deploy']) ?>" data-settings-form>
        <?= $this->form->csrf() ?>
        <section data-slot="settings-section" id="deploy-add-connection">
            <header><h3><?= t('Add a connection') ?></h3></header>
            <div data-part="body">
                <div data-slot="setting" data-width="md">
                    <?= $this->form->label(t('Name'), 'name') ?>
                    <p class="form-help" data-part="desc" id="deploy-name-desc">
                        <?= t('Choose a name that makes the Dokploy instance easy to recognize. Use up to 100 characters.') ?>
                    </p>
                    <div data-part="control">
                        <?= $this->form->text('name', [], [], ['required', 'maxlength="100"', 'aria-describedby="deploy-name-desc"']) ?>
                        <p data-part="error" hidden></p>
                    </div>
                </div>

                <div data-slot="setting" data-width="lg">
                    <?= $this->form->label(t('Base URL'), 'base_url') ?>
                    <p class="form-help" data-part="desc" id="deploy-url-desc">
                        <?= t('Enter the Dokploy base URL, up to 255 characters. Use HTTPS unless all resolved addresses are private and private addresses are enabled.') ?>
                    </p>
                    <div data-part="control">
                        <?= $this->form->input('url', 'base_url', [], [], ['required', 'maxlength="255"', 'aria-describedby="deploy-url-desc"'], 'form-text') ?>
                        <p data-part="error" hidden></p>
                    </div>
                </div>

                <div data-slot="setting" data-kind="secret" data-width="lg">
                    <?= $this->form->label(t('Vault reference'), 'vault_ref') ?>
                    <p class="form-help" data-part="desc" id="deploy-vault-ref-desc">
                        <?= t('Enter the reference to the Vault password field shared with Server for Deploy, such as vault://42/password.') ?>
                    </p>
                    <div data-part="control">
                        <div data-slot="secret" data-state="empty">
                            <div data-part="entry">
                                <?= $this->form->password('vault_ref', [], [], [
                                    'required', 'maxlength="160"', 'placeholder="vault://42/password"',
                                    'autocomplete="off"', 'aria-describedby="deploy-vault-ref-desc"',
                                ]) ?>
                                <button class="btn" type="button" data-action="reveal" aria-controls="form-vault_ref" aria-pressed="false"><?= t('Show') ?></button>
                            </div>
                        </div>
                        <p data-part="error" hidden></p>
                    </div>
                </div>

                <div data-slot="setting" data-kind="toggle">
                    <?= $this->form->label(t('Allow private addresses'), 'allow_private') ?>
                    <p class="form-help" data-part="desc" id="deploy-private-desc">
                        <?= t('Enable only for a Dokploy host on loopback, a private network, or a carrier-grade NAT network such as Tailscale.') ?>
                    </p>
                    <div data-part="control">
                        <input type="checkbox" role="switch" data-slot="switch" id="form-allow_private"
                               name="allow_private" value="1" aria-describedby="deploy-private-desc">
                    </div>
                </div>
            </div>
        </section>

        <div class="form-actions" data-slot="save-bar">
            <span data-part="state" role="status"><?= t('All changes saved') ?></span>
            <button class="btn" type="reset" data-action="discard"><?= t('Discard') ?></button>
            <button class="btn btn-blue" type="submit"><?= t('Save') ?></button>
        </div>
    </form>

    <section data-slot="settings-section" id="deploy-setup-guide">
        <header><h3><?= t('Setup guide') ?></h3></header>
        <div data-part="body">
            <ol>
                <li><?= t('Install Vault, turn on Server sharing, and set VAULT_SERVER_KEY_FILE outside DATA_DIR.') ?></li>
                <li><?= t('Install Foreman and add its crontab entry, or use its page-visit fallback.') ?></li>
                <li><?= t('In Dokploy 0.30.0 or newer, create a dedicated member user and grant it access only to the services you deploy. Create an API key for that user with a high rate limit or no limit. Dokploy keys default to 10 requests a day.') ?></li>
                <li><?= t('Store the key in Vault in the password field and share it with Server for the Deploy consumer. Copy its Vault reference.') ?></li>
                <li><?= t('Set DEPLOY_SEAL_KEY_FILE outside DATA_DIR.') ?></li>
                <li><?= t('Add the connection here with its Vault reference, check it, and share it with the projects that need it. Mark production targets as protected.') ?></li>
                <li><?= t('Rotate the Dokploy key by creating a new key and updating the same Vault entry. The connection keeps the same reference.') ?></li>
            </ol>
            <p><?= t('Enable allow_private for a Dokploy host on loopback, a private network, or a carrier-grade NAT network such as Tailscale. Plain HTTP requires this setting and all resolved addresses must be private.') ?></p>
        </div>
    </section>

    <?php if ($connections !== []): ?>
        <section data-slot="settings-section" id="deploy-danger" data-tone="danger" data-own-actions>
            <header><h3><?= t('Remove connections') ?></h3></header>
            <div data-part="body">
                <?php foreach ($connections as $connection): ?>
                    <div data-slot="setting" data-kind="action">
                        <div data-part="label"><?= $this->text->e($connection['name']) ?></div>
                        <p class="form-help" data-part="desc"><?= t('Remove all deployment targets that use this connection before removing it.') ?></p>
                        <div data-part="control">
                            <?= $this->modal->confirm('trash-o', t('Remove connection'), 'DeploySettingsController', 'confirmRemove', [
                                'plugin' => 'Deploy', 'connection_id' => (int) $connection['id'],
                            ]) ?>
                        </div>
                    </div>
                <?php endforeach ?>
            </div>
        </section>
    <?php endif ?>
</div>
