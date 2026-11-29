<div class="page-header">
    <h2><?= t('Deploy settings') ?></h2>
</div>

<section>
    <h3><?= t('Deployment checks') ?></h3>
    <?php
    $checkLabels = [
        'vault' => t('Vault with Server sharing'),
        'foreman' => t('Foreman'),
        'seal_key' => 'DEPLOY_SEAL_KEY_FILE',
        'sodium' => t('Sodium'),
        'connections' => t('Connections'),
    ];
    $statusLabels = ['ok' => e('OK'), 'warn' => e('Warning'), 'fail' => e('Failed')];
    ?>
    <dl>
        <?php foreach ($checks as $id => $status): ?>
            <div class="deploy-check">
                <dt><?= $this->text->e($checkLabels[$id]) ?></dt>
                <dd><?= $this->render('Deploy:layout/status', ['status' => $status, 'label' => $statusLabels[$status]]) ?></dd>
            </div>
        <?php endforeach ?>
    </dl>
</section>

<section>
    <h3><?= t('Connections') ?></h3>
    <?php if ($connections === []): ?>
        <p><?= t('No connections added.') ?></p>
    <?php endif ?>
    <?php foreach ($connections as $connection): ?>
        <?= $this->render('Deploy:config/connection', [
            'connection' => $connection, 'projects' => $projects, 'connectionStatusLabel' => $connectionStatusLabel,
        ]) ?>
    <?php endforeach ?>

    <h4><?= t('Add a connection') ?></h4>
    <form method="post" action="<?= $this->url->href('DeploySettingsController', 'save', ['plugin' => 'Deploy']) ?>">
        <?= $this->form->csrf() ?>
        <p><label><?= t('Name') ?> <input type="text" name="name" maxlength="100" required></label></p>
        <p><label><?= t('Base URL') ?> <input type="url" name="base_url" maxlength="255" required></label></p>
        <p><label><?= t('Vault reference') ?> <input type="text" name="vault_ref" placeholder="vault://42/password" maxlength="160" required></label></p>
        <p><label><input type="checkbox" name="allow_private" value="1"> <?= t('Allow private addresses') ?></label></p>
        <div class="form-actions">
            <button class="btn btn-blue" type="submit"><?= t('Add connection') ?></button>
        </div>
    </form>
</section>

<section>
    <h3><?= t('Setup guide') ?></h3>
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
</section>
