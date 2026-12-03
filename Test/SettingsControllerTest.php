<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Plugin\Hook;
use Kanboard\Core\Plugin\Loader;
use Kanboard\Core\Security\Role;
use Kanboard\Middleware\ApplicationAuthorizationMiddleware;
use Kanboard\Plugin\Switchboard\Plugin;
use KanboardTests\units\Base;

final class SettingsControllerTest extends Base
{
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        (new Loader($this->container))->loadSchema('Switchboard');

        $this->container['hook'] = new Hook();
        $this->container['route']->enable();
        (new Plugin($this->container))->initialize();
    }

    public function testSaveStoresOffAndClearEmptiesOnlyTheCurrentUsersRecents(): void
    {
        $this->login(Role::APP_USER);
        $frecency = $this->container['switchboardFrecency'];
        $frecency->record($this->userId, 'example.recent');
        $frecency->record(1, 'example.other');

        $this->call('/switchboard/settings/save', []);
        $this->assertSame('0', $this->container['userMetadataModel']->getAll($this->userId)['switchboard.single_keys']);
        $this->assertSame(['example.recent'], $frecency->recent($this->userId));
        $this->assertSingleKeysRendersOff($this->call('/switchboard/settings'));

        $this->call('/switchboard/settings/save', ['clear' => '1']);
        $this->assertSame('0', $this->container['userMetadataModel']->getAll($this->userId)['switchboard.single_keys']);
        $this->assertSame([], $frecency->recent($this->userId));
        $this->assertSame(['example.other'], $frecency->recent(1));
    }

    public function testSaveWritesOnlyTheSessionUser(): void
    {
        $this->login(Role::APP_USER, 'alice');
        $bob = $this->container['userModel']->create(['username' => 'bob', 'role' => Role::APP_USER]);
        $metadata = $this->container['userMetadataModel'];
        $metadata->save($this->userId, ['switchboard.single_keys' => '1']);
        $metadata->save($bob, ['switchboard.single_keys' => '1']);
        $frecency = $this->container['switchboardFrecency'];
        $frecency->record($this->userId, 'example.alice');
        $frecency->record($bob, 'example.bob');
        $query = ['user_id' => (string) $bob];

        $this->call('/switchboard/settings/save', $query + ['single_keys' => '0'], query: $query);
        $this->assertSame('0', $metadata->getAll($this->userId)['switchboard.single_keys']);
        $this->assertArrayNotHasKey('kit.single_keys', $metadata->getAll($this->userId));
        $this->assertSame('1', $metadata->getAll($bob)['switchboard.single_keys']);
        $this->assertSame(['example.alice'], $frecency->recent($this->userId));
        $this->assertSame(['example.bob'], $frecency->recent($bob));
        $this->assertSingleKeysRendersOff($this->call('/switchboard/settings', query: $query));

        $this->call('/switchboard/settings/save', $query + ['clear' => '1'], query: $query);
        $this->assertSame([], $frecency->recent($this->userId));
        $this->assertSame(['example.bob'], $frecency->recent($bob));
        $this->assertSame('0', $metadata->getAll($this->userId)['switchboard.single_keys']);
        $this->assertSame('1', $metadata->getAll($bob)['switchboard.single_keys']);
    }

    /** @dataProvider singleKeySaveTargets */
    public function testSaveWritesOnlyTheSessionUsersSingleKeyPreference(?object $registry, array $expected): void
    {
        if ($registry !== null) {
            $this->container['harborActionRegistry'] = $registry;
        }
        $this->login(Role::APP_USER, 'alice');
        $bob = $this->container['userModel']->create(['username' => 'bob', 'role' => Role::APP_USER]);
        $metadata = $this->container['userMetadataModel'];
        $metadata->save($this->userId, ['switchboard.single_keys' => '1']);
        $bobPreferences = ['kit.single_keys' => '1', 'switchboard.single_keys' => '1'];
        $metadata->save($bob, $bobPreferences);
        $query = ['user_id' => (string) $bob];

        $this->call('/switchboard/settings/save', $query + ['single_keys' => '0'], query: $query);

        $this->assertSame($expected, $metadata->getAll($this->userId));
        $this->assertSame($bobPreferences, $metadata->getAll($bob));
        $this->assertSingleKeysRendersOff($this->call('/switchboard/settings', query: $query));
    }

    public static function singleKeySaveTargets(): array
    {
        $dockRegistry = new class {
            public function forDock(array $user): array
            {
                return [];
            }
        };

        return [
            'no Harbor' => [null, ['switchboard.single_keys' => '0']],
            'Harbor without forDock' => [new stdClass(), ['switchboard.single_keys' => '0']],
            'Harbor with forDock' => [$dockRegistry, ['kit.single_keys' => '0', 'switchboard.single_keys' => '1']],
        ];
    }

    public function testBothSavesRequireCsrf(): void
    {
        $this->login(Role::APP_ADMIN);
        $metadata = $this->container['userMetadataModel'];
        $metadata->save($this->userId, ['switchboard.single_keys' => '1']);
        $frecency = $this->container['switchboardFrecency'];
        $frecency->record($this->userId, 'example.recent');
        $config = $this->container['configModel'];
        $config->save(['switchboard_external_providers' => '["example.external"]']);
        foreach ([
            ['/switchboard/settings/save', ['single_keys' => '0']],
            ['/switchboard/settings/save', ['clear' => '1']],
            ['/switchboard/admin/save', ['providers' => []]],
        ] as [$path, $post]) {
            try {
                $this->call($path, $post, false);
                $this->fail('Settings accepted without CSRF');
            } catch (AccessForbiddenException) {
                $this->assertSame('1', $metadata->getAll($this->userId)['switchboard.single_keys']);
                $this->assertSame(['example.recent'], $frecency->recent($this->userId));
                $this->assertSame('["example.external"]', $config->getOption('switchboard_external_providers'));
            }
        }
    }

    public function testAccessMapDeniesManagerAdminSave(): void
    {
        $this->login(Role::APP_MANAGER);
        $authorization = $this->container['applicationAuthorization'];
        $route = $this->container['route']->findRoute('switchboard/admin/save');
        $this->assertFalse($authorization->isAllowed($route['controller'], $route['action'], Role::APP_MANAGER));
        $this->assertTrue($authorization->isAllowed($route['controller'], $route['action'], Role::APP_ADMIN));

        $route = $this->container['route']->findRoute('switchboard/admin');
        $this->assertFalse($authorization->isAllowed($route['controller'], $route['action'], Role::APP_MANAGER));
    }

    public function testUserCanPostSettingsWhenAnotherPluginRestrictsSettingsControllerSave(): void
    {
        $this->login(Role::APP_USER);
        $this->container['applicationAccessMap']->add('SettingsController', ['save'], Role::APP_ADMIN);

        $this->call('/switchboard/settings/save', ['single_keys' => '0']);

        $this->assertSame('0', $this->container['userMetadataModel']->getAll($this->userId)['switchboard.single_keys']);
    }

    public function testAdminDisplaysAndSavesOnlyRegisteredExternalProviders(): void
    {
        $this->login(Role::APP_ADMIN);
        $this->provider('example.external', 'External example', true);
        $this->provider('example.internal', 'Internal example', false);
        $this->provider('example.internal', 'Duplicate example', true);
        $html = $this->call('/switchboard/admin');
        $this->assertStringContainsString('External example', $html);
        $this->assertStringNotContainsString('Internal example', $html);
        $this->assertStringNotContainsString('Duplicate example', $html);

        $this->call('/switchboard/admin/save', ['providers' => [
            'example.external', 'evil.provider', 'example.internal', 'switchboard.tasks', 'example.external',
        ]]);
        $this->assertSame('["example.external"]', $this->container['configModel']->getOption('switchboard_external_providers'));

        $this->call('/switchboard/admin/save', []);
        $this->assertSame('[]', $this->container['configModel']->getOption('switchboard_external_providers'));
    }

    public function testAdminDisplaysAPlainTextEmptyStateWithoutExternalProviders(): void
    {
        $this->login(Role::APP_ADMIN);
        $document = \Dom\HTMLDocument::createFromString($this->call('/switchboard/admin'), LIBXML_NOERROR);
        $content = $document->querySelector('#config-section .sidebar-content');
        $this->assertNotNull($content);
        $this->assertStringContainsString('No external search providers registered', $content->textContent);
        $this->assertCount(0, $content->querySelectorAll('input[type="checkbox"]'));
    }

    private function provider(string $id, string $title, bool $external): void
    {
        $this->container['hook']->on('switchboard:search', static fn(): array => [[
            'id' => $id,
            'title' => $title,
            'external' => $external,
            'order' => static fn(): int => 10,
            'search' => static fn(): array => [],
        ]]);
    }

    private function assertSingleKeysRendersOff(string $html): void
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $checkbox = $document->querySelector('#user-section .sidebar-content input[type="checkbox"][name="single_keys"][value="1"]');
        $this->assertNotNull($checkbox);
        $this->assertFalse($checkbox->hasAttribute('checked'));
    }

    private function login(string $role, string $username = 'settings-user'): void
    {
        $users = $this->container['userModel'];
        $this->userId = $users->create(['username' => $username, 'role' => $role]);
        $this->container['userSession']->initialize($users->getById($this->userId));
    }

    private function call(string $path, ?array $post = null, bool $csrf = true, array $query = []): string
    {
        if ($post !== null && $csrf) {
            $post['csrf_token'] = $this->container['token']->getCSRFToken();
        }
        $this->container['request'] = new Request(
            $this->container,
            [
                'REQUEST_METHOD' => $post === null ? 'GET' : 'POST',
                'REQUEST_URI' => $path,
                'PHP_SELF' => '/index.php',
            ],
            $query,
            $post ?? []
        );
        $html = '';
        $response = $this->createMock(Response::class);
        $response->method('html')->willReturnCallback(static function (string $body) use (&$html): void {
            $html = $body;
        });
        $response->method('withStatusCode')->willReturnSelf();
        $this->container['response'] = $response;

        $router = $this->container['router'];
        $router->dispatch();
        (new ApplicationAuthorizationMiddleware($this->container))->execute();
        $controller = 'Kanboard\\Plugin\\'.$router->getPlugin().'\\Controller\\'.$router->getController();
        (new $controller($this->container))->{$router->getAction()}();

        return $html;
    }
}
