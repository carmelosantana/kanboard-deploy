<?php

namespace Kanboard\Plugin\Deploy\Test;

use Dom\HTMLDocument;
use Dom\XPath;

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
        $content = $document->querySelector('#config-section .sidebar-content');
        $this->assertNotNull($content);
        $pages = $content->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages);
        $page = $pages->item(0);
        $this->assertSame('split', $page->getAttribute('data-layout'));
        $this->assertCount(0, $content->querySelectorAll('[style]'));

        foreach ($content->querySelectorAll('label[for]') as $label) {
            $target = $label->getAttribute('for');
            $this->assertNotNull($document->getElementById($target), 'Missing control for label targeting '.$target);
        }

        $forms = $content->querySelectorAll('form[data-settings-form]');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertTrue($page->contains($form));

        $list = $page->querySelector('[data-slot="record-list"]');
        $this->assertNotNull($list);
        $record = $list->querySelector('[data-part="record"]');
        $this->assertNotNull($record);
        $xpath = new XPath($document);
        foreach (['title', 'meta', 'actions'] as $part) {
            $this->assertCount(1, $xpath->query('child::*[@data-part="'.$part.'"]', $record), $part);
        }
        $actions = $xpath->query('child::*[@data-part="actions"]', $record)->item(0);
        $this->assertNotNull($actions->querySelector('[data-slot="test-action"] output[role="status"]'));
        $check = $actions->querySelector('form[method="post"][action$="/'.$id.'/check"]');
        $this->assertNotNull($check);
        $this->assertNotNull($check->querySelector('input[name="csrf_token"]'));
        $this->assertNotNull($check->querySelector('button[type="submit"][data-test-url$="/'.$id.'/check?format=json"]'));
        $this->assertCount(1, $xpath->query('child::*', $actions));
        $editor = $list->querySelector('[data-part="editor"]');
        $this->assertNotNull($editor);
        $this->assertNotNull($editor->querySelector('form[action$="/'.$id.'/share"]'));
        $this->assertNotNull($record->querySelector('[data-slot="fact-list"]'));
        $this->assertNotNull($page->querySelector('[data-slot="check-list"]'));

        $bars = $content->querySelectorAll('[data-slot="save-bar"]');
        $this->assertCount(1, $bars);
        $bar = $bars->item(0);
        $this->assertTrue($form->contains($bar));
        $this->assertTrue($bar->classList->contains('form-actions'));
        $this->assertNotNull($bar->querySelector('button[type="button"][data-action="discard"]'));
        $this->assertSame('Save', trim($bar->querySelector('button[type="submit"]')->textContent));

        foreach ([
            ['[data-width="md"]', 'name'],
            ['[data-width="lg"]', 'base_url'],
            ['[data-width="lg"]', 'vault_ref'],
            ['[data-kind="toggle"]', 'allow_private'],
        ] as [$selector, $field]) {
            $control = $form->querySelector('[data-slot="setting"]'.$selector.' input[name="'.$field.'"]');
            $this->assertNotNull($control, $field);
            $this->assertNotNull($control->closest('[data-part="control"]'), $field);
        }
        $this->assertNotNull($form->querySelector('input[type="text"][name="vault_ref"]'));
        $this->assertNull($form->querySelector('[data-slot="secret"], [data-action="reveal"]'));
        $this->assertNotNull($form->querySelector('[data-slot="switch"][name="allow_private"]'));
        foreach ($page->querySelectorAll('[data-slot="setting"]') as $setting) {
            $description = $setting->querySelector('.form-help[data-part="desc"]');
            $this->assertNotNull($description);
            $this->assertNotSame('', trim($description->textContent));
            $widthOptional = in_array($setting->getAttribute('data-kind'), ['toggle', 'action', 'readonly'], true);
            if (!$widthOptional || $setting->hasAttribute('data-width')) {
                $this->assertContains($setting->getAttribute('data-width'), ['xs', 'sm', 'md', 'lg', 'full']);
            }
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
