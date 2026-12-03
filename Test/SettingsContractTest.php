<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Switchboard\Controller\SwitchboardSettingsController;
use Kanboard\Plugin\Switchboard\Plugin;
use KanboardTests\units\Base;

final class SettingsContractTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        (new Plugin($this->container))->initialize();
    }

    public function testAdminRendersTheSettingsContract(): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById(1));
        $providers = ['example.issues' => 'Issue tracker', 'example.docs' => 'Documentation'];
        foreach ($providers as $id => $title) {
            $this->container['hook']->on('switchboard:search', static fn(): array => [[
                'id' => $id,
                'title' => $title,
                'external' => true,
                'order' => static fn(): int => 10,
                'search' => static fn(): array => [],
            ]]);
        }
        $this->container['configModel']->save(['switchboard_external_providers' => '["example.issues"]']);
        $this->route('SwitchboardSettingsController', 'admin', 'Switchboard');
        $html = $this->renderSettings('admin');

        $this->assertSettingsContract($html, 'split', '#config-section .sidebar-content');

        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $form = $document->querySelector('#config-section .sidebar-content form[data-settings-form]');
        $this->assertSame('post', $form->getAttribute('method'));
        $this->assertNotNull($form->querySelector('input[name="csrf_token"]'));
        $this->assertNotNull($form->querySelector('[data-slot="save-bar"] button[type="reset"][data-action="discard"]'));
        $state = $form->querySelector('[data-part="state"][role="status"]');
        $this->assertNotNull($state);
        $this->assertSame('All changes saved', trim($state->textContent));

        $rows = $form->querySelectorAll('[data-slot="setting"]');
        $this->assertCount(count($providers), $rows);
        foreach ($rows as $row) {
            $this->assertSame('toggle', $row->getAttribute('data-kind'));
            $this->assertContains($row->getAttribute('data-width'), ['xs', 'sm', 'md', 'lg', 'full']);
            $switch = $row->querySelector('[data-part="control"] input[type="checkbox"][role="switch"][data-slot="switch"]');
            $this->assertNotNull($switch);
            $this->assertSame('providers[]', $switch->getAttribute('name'));
            $id = $switch->getAttribute('value');
            $this->assertArrayHasKey($id, $providers);
            $this->assertSame($id === 'example.issues', $switch->hasAttribute('checked'));
            $label = $row->querySelector('label[for]');
            $this->assertNotNull($label);
            $this->assertNotSame('', $switch->id);
            $this->assertSame($switch->id, $label->getAttribute('for'));
            $this->assertSame($row->querySelector('[data-part="desc"]')->id, $switch->getAttribute('aria-describedby'));
            $this->assertSame($providers[$id], trim($label->textContent));
            unset($providers[$id]);
        }
    }

    public function testShowRendersTheScopedSettingsContract(): void
    {
        $users = $this->container['userModel'];
        $userId = $users->create(['username' => 'alice', 'role' => Role::APP_USER]);
        $this->container['userSession']->initialize($users->getById($userId));
        $this->container['userMetadataModel']->save($userId, ['switchboard.single_keys' => '1']);
        $this->route('SwitchboardSettingsController', 'show', 'Switchboard');
        $html = $this->renderSettings('show');

        $contentSelector = '#user-section .sidebar-content';
        $this->assertSettingsContract($html, 'split', $contentSelector, 'user');
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $page = $document->querySelector($contentSelector.' [data-slot="settings-page"]');
        $form = $page->querySelector('form[data-settings-form]');
        $shortcuts = $form->querySelector('[data-slot="settings-section"]');
        $this->assertNotNull($shortcuts);
        $this->assertSame('Shortcuts', trim($shortcuts->querySelector('header h3')->textContent));
        $row = $shortcuts->querySelector('[data-slot="setting"][data-kind="toggle"]');
        $this->assertNotNull($row);
        $switch = $row->querySelector('[data-part="control"] input[name="single_keys"][type="checkbox"][data-slot="switch"][role="switch"][value="1"][checked]');
        $this->assertNotNull($switch);
        $label = $row->querySelector('label[for]');
        $this->assertNotNull($label);
        $this->assertSame($switch->id, $label->getAttribute('for'));
        $this->assertSame('Single-key shortcuts', trim($label->textContent));
        $desc = $row->querySelector('[data-part="desc"]');
        $this->assertNotSame('', $desc->id);
        $this->assertSame($desc->id, $switch->getAttribute('aria-describedby'));
        $this->assertSame('Opens the command palette with / when no field has focus. Turn it off if a screen reader or another tool uses that key.', trim($desc->textContent));
        $error = $row->querySelector('[data-part="error"][hidden]');
        $this->assertNotNull($error);
        $this->assertSame('', trim($error->textContent));
        $this->assertNull($form->querySelector('[name="clear"]'));
        $this->assertCount(1, $form->querySelectorAll('button[type="submit"]'));
        $this->assertNotNull($form->querySelector('[data-slot="save-bar"] button[type="reset"][data-action="discard"]'));
        $this->assertSame('All changes saved', trim($form->querySelector('[data-part="state"][role="status"]')->textContent));

        $recents = $page->querySelector('[data-slot="settings-section"][data-own-actions]');
        $this->assertNotNull($recents);
        $this->assertSame($page, $recents->parentNode);
        $this->assertSame('Recent commands', trim($recents->querySelector('header h3')->textContent));
        $action = $recents->querySelector('[data-slot="setting"][data-kind="action"]');
        $this->assertNotNull($action);
        $this->assertSame('Recent commands', trim($action->querySelector('[data-part="label"]')->textContent));
        $this->assertSame("Clears the commands the palette lists first for you. Other people's lists stay.", trim($action->querySelector('[data-part="desc"]')->textContent));
        $clear = $action->querySelector('[data-part="control"] form');
        $this->assertNotNull($clear);
        $this->assertNotNull($clear->querySelector('input[type="hidden"][name="clear"][value="1"]'));
        $this->assertSame('Clear recent commands', trim($clear->querySelector('button[type="submit"]')->textContent));
        $this->assertNull($clear->querySelector('[name="confirmed"]'));
        $saveUrl = $this->container['helper']->url->to('SwitchboardSettingsController', 'save', ['plugin' => 'Switchboard']);
        foreach ([$form, $clear] as $postForm) {
            $this->assertSame($saveUrl, $postForm->getAttribute('action'));
            $this->assertSame('post', $postForm->getAttribute('method'));
            $this->assertNotNull($postForm->querySelector('input[type="hidden"][name="csrf_token"]'));
        }
    }

    public function testKitModulesRequestSettingsOnlyForTheSettingsController(): void
    {
        foreach ([
            ['SwitchboardSettingsController', 'admin', 'Switchboard', ['settings']],
            ['SwitchboardSettingsController', 'adminSave', 'Switchboard', []],
            ['SwitchboardSettingsController', 'show', 'Switchboard', ['settings']],
            ['SwitchboardSettingsController', 'save', 'Switchboard', []],
            ['SwitchboardPageController', 'index', 'Switchboard', []],
            ['DashboardController', 'show', null, []],
            ['SwitchboardSettingsController', 'admin', 'OtherPlugin', []],
            ['SwitchboardSettingsController', 'show', 'OtherPlugin', []],
        ] as [$controller, $action, $plugin, $expected]) {
            $this->route($controller, $action, $plugin);
            $router = $this->container['router'];
            $requested = [];
            $this->container['hook']->merge('kit:modules', $requested, [$router->getController(), $router->getPlugin() ?: null]);
            $this->assertSame($expected, $requested, "$controller::$action ($plugin)");
        }
    }

    public function testManifestRecommendsHarborSettingsKit(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, flags: JSON_THROW_ON_ERROR);
        $recommendations = array_column($manifest['recommends'], null, 'plugin');
        $this->assertSame('2.7.0', $recommendations['Harbor']['min_version'] ?? null);
    }

    private function route(string $controller, string $action, ?string $plugin): void
    {
        $this->container['request'] = new Request(
            $this->container,
            ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/index.php', 'PHP_SELF' => '/index.php'],
            ['controller' => $controller, 'action' => $action, 'plugin' => $plugin ?? '']
        );
        $this->container['router']->dispatch();
    }

    private function renderSettings(string $action): string
    {
        $response = $this->createMock(Response::class);
        $html = '';
        $response->expects($this->once())->method('html')->willReturnCallback(
            static function (string $body) use (&$html): void {
                $html = $body;
            }
        );
        $this->container['response'] = $response;
        (new SwitchboardSettingsController($this->container))->$action();

        return $html;
    }

    private function assertSettingsContract(string $html, string $layout, string $contentSelector, ?string $scope = null): void
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $content = $document->querySelector($contentSelector);
        $this->assertNotNull($content);
        $pages = $content->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages);
        $page = $pages->item(0);
        $this->assertContains($layout, ['split', 'indexed']);
        $this->assertSame($layout, $page->getAttribute('data-layout'));
        if ($scope === null) {
            $this->assertFalse($page->hasAttribute('data-scope'));
        } else {
            $this->assertSame($scope, $page->getAttribute('data-scope'));
        }

        $forms = $content->querySelectorAll('form[data-settings-form]');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertTrue($page->contains($form));
        $bars = $content->querySelectorAll('[data-slot="save-bar"]');
        $this->assertCount(1, $bars);
        $bar = $bars->item(0);
        $this->assertTrue($form->contains($bar));
        $this->assertTrue($bar->classList->contains('form-actions'));
        $submit = $bar->querySelector('button[type="submit"]');
        $this->assertNotNull($submit);
        $this->assertSame('Save', trim($submit->textContent));

        $settings = $page->querySelectorAll('[data-slot="setting"]');
        $this->assertGreaterThan(0, $settings->length);
        foreach ($settings as $setting) {
            $description = $setting->querySelector('[data-part="desc"].form-help');
            $this->assertNotNull($description);
            $this->assertNotSame('', trim($description->textContent));
            $width = $setting->getAttribute('data-width');
            $widthOptional = in_array($setting->getAttribute('data-kind'), ['toggle', 'action', 'readonly'], true);
            if (!$widthOptional || $setting->hasAttribute('data-width')) {
                $this->assertContains($width, ['xs', 'sm', 'md', 'lg', 'full']);
            }
        }

        foreach ($content->querySelectorAll('label[for]') as $label) {
            $id = $label->getAttribute('for');
            $this->assertNotNull($document->getElementById($id), 'Missing control for label targeting ' . $id);
        }
        $this->assertCount(0, $content->querySelectorAll('[style]'));
    }
}
