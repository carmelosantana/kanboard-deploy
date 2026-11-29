<?php

namespace Kanboard\Plugin\Deploy\Test;

use Dom\HTMLDocument;

require_once __DIR__.'/DeployHarness.php';
require_once __DIR__.'/DeployPageTestCase.php';

final class SettingsContractTest extends DeployPageTestCase
{
    public function testDeploySettingsFollowTheHarborContractWithoutHarbor(): void
    {
        $this->bootPage('/deploy/settings');
        $id = $this->container['deployConnections']->create([
            'name' => 'Dokploy',
            'base_url' => 'https://deploy.example.test',
            'vault_ref' => 'vault://42/password',
        ], (int) $this->container['userModel']->getByUsername('admin')['id']);

        [$status, $html] = $this->dispatch('/deploy/settings', 'admin');
        $this->assertSame(200, $status);
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $page = $document->querySelector('[data-slot="settings-page"][data-layout="split"]');
        $this->assertNotNull($page);
        $this->assertCount(0, $page->querySelectorAll('[style]'));

        $record = $page->querySelector('[data-slot="record-list"] [data-part="record"]');
        $this->assertNotNull($record);
        $actions = $record->querySelector('[data-part="actions"]');
        $this->assertNotNull($actions);
        $this->assertNotNull($actions->querySelector('[data-slot="test-action"] output[role="status"]'));
        $this->assertNotNull($actions->querySelector('button[data-test-url$="/'.$id.'/check?format=json"]'));
        $this->assertNotNull($actions->querySelector('form[action$="/'.$id.'/share"]'));
        $this->assertNotNull($record->querySelector('[data-slot="fact-list"]'));
        $this->assertNotNull($page->querySelector('[data-slot="check-list"]'));

        $bars = $page->querySelectorAll('[data-slot="save-bar"].form-actions');
        $this->assertCount(1, $bars);
        $bar = $bars->item(0);
        $form = $bar->closest('form[data-settings-form]');
        $this->assertNotNull($form);
        $this->assertSame('Save', trim($bar->querySelector('button[type="submit"]')->textContent));

        foreach ([
            ['[data-width="md"]', 'name'],
            ['[data-width="lg"]', 'base_url'],
            ['[data-kind="secret"][data-width="lg"]', 'vault_ref'],
            ['[data-kind="toggle"]', 'allow_private'],
        ] as [$selector, $field]) {
            $control = $form->querySelector('[data-slot="setting"]'.$selector.' input[name="'.$field.'"]');
            $this->assertNotNull($control, $field);
            $this->assertNotNull($control->closest('[data-part="control"]'), $field);
        }
        $this->assertNotNull($form->querySelector('[data-slot="secret"] input[name="vault_ref"]'));
        $this->assertNotNull($form->querySelector('[data-slot="switch"][name="allow_private"]'));
        foreach ($page->querySelectorAll('[data-slot="setting"]') as $setting) {
            $description = $setting->querySelector('.form-help[data-part="desc"]');
            $this->assertNotNull($description);
            $this->assertNotSame('', trim($description->textContent));
        }
        $this->assertNotNull($page->querySelector(
            '[data-tone="danger"] a.js-modal-confirm[href$="/'.$id.'/confirm-remove"]',
        ));

        foreach ([
            ['DeploySettingsController', 'Deploy', ['settings']],
            ['DeployTargetController', 'Deploy', []],
            ['DeploySettingsController', 'Other', []],
        ] as [$controller, $plugin, $expected]) {
            $modules = [];
            $this->container['hook']->merge('kit:modules', $modules, [$controller, $plugin]);
            $this->assertSame($expected, $modules);
        }
    }
}
