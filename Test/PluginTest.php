<?php

use Kanboard\Core\Plugin\Hook;
use Kanboard\Plugin\Switchboard\Plugin;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

final class PluginTest extends TestCase
{
    public function testVersionsAgree(): void
    {
        $manifest = $this->readManifest();
        $plugin = new Plugin(new Container());

        $this->assertSame('1.4.0', $manifest['version']);
        $this->assertSame($manifest['version'], $plugin->getPluginVersion());
    }

    public function testManifest(): void
    {
        $manifest = $this->readManifest();

        $this->assertSame('>=1.2.47', $manifest['kanboard_version']);
        $this->assertSame('>=8.4', $manifest['php_version']);
        $this->assertSame([], $manifest['requires']);
        $this->assertArrayHasKey('recommends', $manifest);
        $this->assertIsArray($manifest['recommends']);
        $this->assertTrue(array_is_list($manifest['recommends']));
        $this->assertCount(1, $manifest['recommends']);
        $recommendation = $manifest['recommends'][0];
        $this->assertSame('Harbor', $recommendation['plugin']);
        $this->assertSame('2.7.0', $recommendation['min_version']);
        $this->assertSame("uses Harbor's tokens and dialog styling when installed", $recommendation['reason']);
    }

    public function testRegistersDockButton(): void
    {
        $container = new Container();
        $container['hook'] = new Hook();
        (new Plugin($container))->initialize();

        $actions = [];
        foreach ($container['hook']->getListeners('kit:actions') as $listener) {
            array_push($actions, ...$listener());
        }
        $actions = array_column($actions, null, 'id');
        $this->assertArrayHasKey('switchboard.open', $actions);
        $action = $actions['switchboard.open'];

        foreach ([
            'slot' => 'dock',
            'icon' => 'search',
            'risk' => 'read',
            'order' => 0,
            'phone' => false,
            'stepUp' => false,
            'when' => '',
            'key' => null,
            'label' => 'Search and commands',
            'route' => ['SwitchboardPageController', 'index', 'plugin' => 'Switchboard'],
        ] as $field => $value) {
            $this->assertSame($value, $action[$field], $field);
        }
        $this->assertTrue($action['can']([], ['id' => 7, 'role' => 'app-user']));
        $this->assertFalse($action['can']([], []));
    }

    public function testHarborShellGetsTheHeaderSearchFieldInsteadOfADockButtonAndMenuLink(): void
    {
        $container = new Container();
        $container['hook'] = new Hook();
        $container['harborShell'] = new stdClass();
        (new Plugin($container))->initialize();

        $actions = [];
        foreach ($container['hook']->getListeners('kit:actions') as $listener) {
            array_push($actions, ...$listener());
        }
        $this->assertSame([], $actions);
        $this->assertSame(
            ['Switchboard:header/trigger'],
            array_column($container['hook']->getListeners('template:harbor:header:search'), 'template')
        );

        $trigger = file_get_contents(__DIR__.'/../Template/header/trigger.php');
        $this->assertStringContainsString('data-slot="switchboard-trigger" data-variant="search"', $trigger);
        $this->assertStringContainsString('aria-keyshortcuts="Control+K Meta+K"', $trigger);
        $link = file_get_contents(__DIR__.'/../Template/header/link.php');
        $this->assertStringStartsWith('<?php if (empty($switchboardShell)): ?>', $link);
    }

    private function readManifest(): array
    {
        $path = __DIR__.'/../plugin.json';
        $this->assertFileExists($path);

        return json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    }
}
