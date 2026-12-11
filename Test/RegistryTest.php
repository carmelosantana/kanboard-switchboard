<?php

use Composer\Autoload\ClassLoader;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Http\Route;
use Kanboard\Core\Plugin\Hook;
use Kanboard\Core\Security\Token;
use Kanboard\Core\User\UserSession;
use Kanboard\Helper\UrlHelper;
use Kanboard\Plugin\AiConnector\Model\ProviderRegistry;
use Kanboard\Plugin\Switchboard\Command\CoreCommands;
use Kanboard\Plugin\Switchboard\Controller\SwitchboardApiController;
use Kanboard\Plugin\Switchboard\Model\Executor;
use Kanboard\Plugin\Switchboard\Model\Registry;
use Kanboard\Plugin\Switchboard\Plugin;
use PHPUnit\Framework\TestCase;
use Pimple\Container;
use Psr\Log\LoggerInterface;

final class RegistryTest extends TestCase
{
    private const CONTEXT = [
        'user_id' => 7,
        'route' => ['controller' => 'DashboardController', 'action' => 'show', 'plugin' => ''],
        'project_id' => null,
        'task_id' => null,
    ];
    private const USER = ['id' => 7, 'role' => 'app-user'];

    private Container $container;

    protected function setUp(): void
    {
        $this->container = new Container();
        $this->container['hook'] = new Hook();
        $this->container['logger'] = $this->createMock(LoggerInterface::class);
    }

    public function testPluginRegistersRegistryAsFactory(): void
    {
        (new Plugin($this->container))->initialize();

        $registry = $this->container['switchboardRegistry'];
        $this->assertInstanceOf(Registry::class, $registry);
        $this->assertNotSame($registry, $this->container['switchboardRegistry']);
    }

    public function testValidationKeepsFirstRegistrationAndLogsEachRejection(): void
    {
        $first = $this->command('acme.first', ['title' => 'First registration']);
        $this->container['hook']->on('switchboard:commands', static fn(array $ctx) => $ctx === self::CONTEXT ? [$first] : []);
        $this->listen([
            $this->command('create'),
            $this->command('acme.first', ['title' => 'Second registration']),
            array_diff_key($this->command('acme.untitled'), ['title' => true]),
            $this->command('acme.risk', ['risk' => 'dangerous']),
            $this->command('acme.target', ['target' => ['kind' => 'other']]),
            $this->command('acme.string-handler', ['target' => ['kind' => 'handler', 'handler' => 'strval']]),
            $this->command('acme.input', ['input' => [
                'type' => 'object',
                'properties' => array_fill_keys(['a', 'b', 'c', 'd'], ['type' => 'string']),
            ]]),
            $this->command('acme.foo', ['target' => ['kind' => 'key', 'key' => 'b']]),
            $this->command('switchboard.core.foo', ['target' => ['kind' => 'key', 'key' => 'b']]),
        ]);
        $logged = $this->recordWarnings(8);

        $commands = (new Registry($this->container))->all(self::CONTEXT);

        $this->assertSame(['acme.first', 'switchboard.core.foo'], array_column($commands, 'id'));
        $this->assertSame('First registration', $commands[0]['title']);
        $this->assertSame([
            'Switchboard: skipped command "create" (invalid id)',
            'Switchboard: skipped command "acme.first" (duplicate id)',
            'Switchboard: skipped command "acme.untitled" (missing title)',
            'Switchboard: skipped command "acme.risk" (invalid risk)',
            'Switchboard: skipped command "acme.target" (invalid target)',
            'Switchboard: skipped command "acme.string-handler" (invalid target)',
            'Switchboard: skipped command "acme.input" (invalid input schema)',
            'Switchboard: skipped command "acme.foo" (invalid target)',
        ], $logged->getArrayCopy());
    }

    public function testOnlyHandlersCanRequireConfirmationOrStepUp(): void
    {
        $route = ['controller' => 'BoardViewController', 'action' => 'show'];
        $handler = $this->command('acme.handler', ['risk' => 'consequential', 'step_up' => true]);
        $this->listen([
            $this->command('acme.x', ['risk' => 'consequential', 'target' => ['kind' => 'post'] + $route]),
            $this->command('acme.y', ['step_up' => true, 'target' => ['kind' => 'route'] + $route]),
            $handler,
        ]);
        $logged = $this->recordWarnings(2);

        $commands = (new Registry($this->container))->all(self::CONTEXT);

        $this->assertSame(['acme.handler'], array_column($commands, 'id'));
        $this->assertSame('consequential', $commands[0]['risk']);
        $this->assertTrue($commands[0]['step_up']);
        $this->assertSame([
            'Switchboard: skipped command "acme.x" (invalid risk)',
            'Switchboard: skipped command "acme.y" (invalid risk)',
        ], $logged->getArrayCopy());
    }

    public function testInputPropertyTitlesMustBeNonEmptyStringsOfAtMost80Characters(): void
    {
        $title = str_repeat('é', 80);
        $input = static fn(mixed $title): array => [
            'type' => 'object',
            'properties' => ['name' => ['type' => 'string', 'title' => $title]],
        ];
        $this->listen([
            $this->command('acme.valid', ['input' => $input($title)]),
            $this->command('acme.number', ['input' => $input(5)]),
            $this->command('acme.empty', ['input' => $input('')]),
            $this->command('acme.long', ['input' => $input($title . 'é')]),
        ]);
        $logged = $this->recordWarnings(3);
        $registry = new Registry($this->container);

        $commands = $registry->all(self::CONTEXT);

        $this->assertSame(['acme.valid'], array_column($commands, 'id'));
        $this->assertSame($input($title), $registry->toClient($commands[0])['input']);
        $this->assertSame([
            'Switchboard: skipped command "acme.number" (invalid input schema)',
            'Switchboard: skipped command "acme.empty" (invalid input schema)',
            'Switchboard: skipped command "acme.long" (invalid input schema)',
        ], $logged->getArrayCopy());
    }

    public function testBrokenListenersAreLoggedAndOtherListenersSurvive(): void
    {
        $this->container['hook']->on('switchboard:commands', static fn() => throw new RuntimeException('private'));
        $this->container['hook']->on('switchboard:commands', static fn(): string => 'garbage');
        $this->listen([$this->command('acme.survivor')]);
        $logged = $this->recordWarnings(2);

        $commands = (new Registry($this->container))->all(self::CONTEXT);

        $this->assertSame(['acme.survivor'], array_column($commands, 'id'));
        $this->assertSame(array_fill(0, 2, 'Switchboard: skipped command "" (listener failed)'), $logged->getArrayCopy());
    }

    public function testAllNormalizesAndSortsByGroupThenTitleIgnoringCase(): void
    {
        $this->listen([
            $this->command('acme.last', ['group' => 'Zoo', 'title' => 'A']),
            $this->command('acme.third'),
            $this->command('acme.second', ['group' => 'a', 'title' => 'Zoo']),
            $this->command('acme.first', ['group' => 'A', 'title' => 'apple']),
        ]);

        $commands = (new Registry($this->container))->all(self::CONTEXT);

        $this->assertSame(['acme.first', 'acme.second', 'acme.third', 'acme.last'], array_column($commands, 'id'));
        $defaults = ['group' => 'General', 'keywords' => [], 'icon' => 'command', 'risk' => 'read',
            'step_up' => false, 'requires_ai' => false, 'input' => null];
        $this->assertEquals($defaults, array_intersect_key($commands[2], $defaults));
    }

    public function testToClientKeepsPublicTargetDataAndUsesRawUrl(): void
    {
        $url = '/?controller=BoardViewController&action=show&project_id=15';
        $route = $this->createMock(Route::class);
        $route->expects($this->exactly(3))->method('findUrl')
            ->with('BoardViewController', 'show', ['project_id' => 15])
            ->willReturn('');
        $this->container['route'] = $route;
        $urlHelper = $this->getMockBuilder(UrlHelper::class)
            ->setConstructorArgs([$this->container])
            ->onlyMethods(['dir'])
            ->getMock();
        $urlHelper->method('dir')->willReturn('/');
        $this->container['helper'] = (object) ['url' => $urlHelper];
        $registry = new Registry($this->container);
        $handler = static fn(): array => [];
        $this->listen([$this->command('acme.handler', [
            'permission' => static fn(): bool => true,
            'target' => ['kind' => 'handler', 'handler' => $handler],
        ])]);
        $descriptor = $registry->all(self::CONTEXT)[0];
        $this->assertSame($handler, $descriptor['target']['handler']);
        $client = $registry->toClient($descriptor);
        $this->assertArrayNotHasKey('permission', $client);
        $this->assertSame(['kind' => 'handler'], $client['target']);

        foreach (['route', 'modal', 'post'] as $kind) {
            $target = ['kind' => $kind, 'controller' => 'BoardViewController', 'action' => 'show',
                'params' => ['project_id' => 15]];
            $expected = ['kind' => $kind];
            if ($kind === 'modal') {
                $target['size'] = $expected['size'] = 'large';
            }
            $client = $registry->toClient($this->command('acme.link', ['target' => $target]));
            $this->assertSame($expected, $client['target']);
            $this->assertSame($url, $client['url']);
        }

        $key = ['kind' => 'key', 'key' => 'v+b'];
        $this->assertSame($key, $registry->toClient($this->command('switchboard.core.board', ['target' => $key]))['target']);
    }

    public function testPermittedAndFindUsePermissions(): void
    {
        $this->listen([
            $this->command('acme.hidden', ['permission' => static fn(): bool => false]),
            $this->command('acme.visible'),
        ]);

        $registry = new Registry($this->container);
        $user = ['id' => 7, 'role' => 'app-user'];

        $this->assertSame(['acme.visible'], array_column($registry->permitted($user, self::CONTEXT), 'id'));
        $this->assertNull($registry->find('acme.hidden', $user, self::CONTEXT));
        $this->assertSame('acme.visible', $registry->find('acme.visible', $user, self::CONTEXT)['id']);
    }

    public function testPermittedIncludesDockActionsUnderQuickActions(): void
    {
        $this->registerDockFixture();
        $registry = new Registry($this->container);
        $commands = array_column($registry->permitted(self::USER, self::CONTEXT), null, 'id');

        $this->assertArrayHasKey('fixture.calc', $commands);
        $calc = $commands['fixture.calc'];
        $this->assertSame('Quick actions', $calc['group']);
        $this->assertSame('Calculator', $calc['title']);
        $this->assertSame('read', $calc['risk']);
        $this->assertSame('=', $calc['shortcut']);
        $this->assertSame('calculator', $calc['icon']);
        $target = [
            'kind' => 'dock',
            'url' => '/?controller=FixtureController&action=show&plugin=Fixture',
            'panel' => true,
        ];
        $this->assertSame($target, $calc['target']);
        $this->assertSame($target, $registry->toClient($calc)['target']);
        $navTarget = ['kind' => 'dock', 'url' => '/x', 'panel' => false];
        $this->assertSame($navTarget, $commands['fixture.nav']['target']);
        $this->assertSame($navTarget, $registry->toClient($commands['fixture.nav'])['target']);
        $this->assertSame('reversible', $commands['fixture.nav']['risk']);
    }

    public function testPermittedOmitsPaletteOpenerFromDockActions(): void
    {
        $this->container['harborActionRegistry'] = new class {
            public function forDock(array $user): array
            {
                return [
                    ['id' => 'switchboard.open', 'label' => 'Search and commands', 'route' => '/switchboard'],
                    ['id' => 'fixture.calc', 'label' => 'Calculator', 'route' => '/fixture/calc'],
                ];
            }
        };
        $this->recordWarnings(0);
        $registry = new Registry($this->container);
        $commands = array_column($registry->permitted(self::USER, self::CONTEXT), null, 'id');

        $this->assertSame('Quick actions', $commands['fixture.calc']['group']);
        $this->assertArrayNotHasKey('switchboard.open', $commands);
        $this->assertNull($registry->find('switchboard.open', self::USER, self::CONTEXT));
    }

    public function testHarborLauncherAppsBecomeCommandsOncePerPage(): void
    {
        $this->registerDockFixture();
        $this->container['harborShell'] = new class {
            public function launcher(): array
            {
                return [
                    'user' => [
                        ['id' => 'harbor.dashboard', 'label' => 'Dashboard', 'icon' => 'tachometer', 'url' => '/dashboard/7', 'keywords' => ['home']],
                        ['id' => 'menu.kensho', 'label' => 'Kensho', 'icon' => null, 'url' => '/kensho', 'keywords' => []],
                        // The dock already opens this page.
                        ['id' => 'menu.navigate', 'label' => 'Navigate', 'icon' => 'hashtag', 'url' => '/x', 'keywords' => ['compass', 'wayfinding']],
                        ['id' => 'Not Valid', 'label' => 'Skipped', 'icon' => 'cube', 'url' => '/skipped', 'keywords' => []],
                    ],
                    'admin' => [
                        ['id' => 'harbor.settings', 'label' => 'Settings', 'icon' => 'cog', 'url' => '/settings', 'keywords' => []],
                    ],
                ];
            }

            public function settings(): array
            {
                return [
                    // The Settings app already opens this page.
                    ['label' => 'About', 'url' => '/settings'],
                    ['label' => 'Email settings', 'url' => '/settings/email'],
                    ['label' => 'Gumshoe · Run log', 'url' => '/gumshoe/log'],
                    ['label' => '···', 'url' => '/nameless'],
                ];
            }
        };
        $this->container['hook']->on('switchboard:commands', CoreCommands::forContext(...));
        $this->recordWarnings(0);
        $registry = new Registry($this->container);
        $commands = array_column($registry->permitted(self::USER, self::CONTEXT), null, 'id');

        $this->assertSame('Apps', $commands['menu.kensho']['group']);
        $this->assertSame('cube', $commands['menu.kensho']['icon']);
        $this->assertSame(['kind' => 'dock', 'url' => '/kensho', 'panel' => false], $commands['menu.kensho']['target']);
        $this->assertSame(['home'], $commands['harbor.dashboard']['keywords']);
        $this->assertSame('Admin', $commands['harbor.settings']['group']);
        $this->assertSame('/settings', $registry->toClient($commands['harbor.settings'])['target']['url']);
        // Settings pages are commands too, so typing a page's name finds it.
        $this->assertSame('Settings', $commands['settings.email-settings']['group']);
        $this->assertSame(['settings'], $commands['settings.email-settings']['keywords']);
        $this->assertSame('/gumshoe/log', $commands['settings.gumshoe-run-log']['target']['url']);
        $this->assertArrayNotHasKey('settings.about', $commands);
        $this->assertCount(2, array_filter($commands, static fn(array $command): bool => $command['group'] === 'Settings'));
        // One Dashboard entry, and nothing the dock or an invalid id would duplicate.
        $this->assertArrayNotHasKey('switchboard.core.dashboard', $commands);
        $this->assertArrayNotHasKey('menu.navigate', $commands);
        $this->assertSame('Quick actions', $commands['fixture.nav']['group']);
        // The dock action that covers an app is still found by the app's keywords.
        $this->assertSame([], array_diff(['compass', 'wayfinding'], $commands['fixture.nav']['keywords']));
        $this->assertSame([], array_filter(array_keys($commands), static fn(string $id): bool => str_contains($id, ' ')));
    }

    public function testCoreDashboardCommandStaysWithoutHarborApps(): void
    {
        $this->registerDockFixture();
        $this->container['hook']->on('switchboard:commands', CoreCommands::forContext(...));
        $commands = array_column((new Registry($this->container))->permitted(self::USER, self::CONTEXT), null, 'id');

        $this->assertSame('tachometer', $commands['switchboard.core.dashboard']['icon']);
        $this->assertSame('filter', $commands['switchboard.core.focus-filter']['icon']);
    }

    public function testDockActionsComeOnlyFromForDock(): void
    {
        $this->registerDockFixture();
        $this->container['hook']->on('kit:actions', static fn(): array => [[
            'id' => 'fixture.hidden', 'slot' => 'dock', 'label' => 'Hidden',
            'route' => '/hidden', 'icon' => 'eye', 'key' => null, 'risk' => 'read',
            'when' => '', 'stepUp' => false, 'can' => static fn(): bool => true,
        ]]);
        $registry = new Registry($this->container);
        $dock = $this->container['harborActionRegistry'];
        $otherUser = ['id' => 8, 'role' => 'app-user'];

        $this->assertSame([], $registry->all(self::CONTEXT));
        $this->assertSame([], $dock->users);
        $this->assertSame(['fixture.calc', 'fixture.nav'], array_column(
            $registry->permitted(self::USER, self::CONTEXT), 'id'
        ));
        $this->assertSame([self::USER], $dock->users);
        $this->assertNull($registry->find('fixture.calc', $otherUser, self::CONTEXT));
        $this->assertSame([self::USER, $otherUser], $dock->users);
    }

    public function testOwnCommandWinsOverDockDuplicate(): void
    {
        $this->registerDockFixture();
        $own = $this->command('fixture.calc');
        $this->listen([$own]);
        $logged = $this->recordWarnings(2);
        $registry = new Registry($this->container);
        $commands = array_column($registry->permitted(self::USER, self::CONTEXT), null, 'id');

        $this->assertSame(['fixture.calc', 'fixture.nav'], array_keys($commands));
        $this->assertSame($own['target'], $commands['fixture.calc']['target']);
        $this->assertSame($own['target'], $registry->find('fixture.calc', self::USER, self::CONTEXT)['target']);
        $this->assertSame(array_fill(0, 2, 'Switchboard: skipped command "fixture.calc" (duplicate of dock action)'),
            $logged->getArrayCopy());
    }

    public function testNoHarborNoDockSource(): void
    {
        $this->listen([$this->command('fixture.own')]);
        $registry = new Registry($this->container);

        $this->assertSame(['General'], array_column($registry->permitted(self::USER, self::CONTEXT), 'group'));
        $this->assertNull($registry->find('fixture.calc', self::USER, self::CONTEXT));

        $this->container['harborActionRegistry'] = new stdClass();
        $this->assertSame(['General'], array_column($registry->permitted(self::USER, self::CONTEXT), 'group'));
        $this->assertNull($registry->find('fixture.calc', self::USER, self::CONTEXT));
    }

    public function testRunRejectsDockKind(): void
    {
        $this->registerDockFixture();
        $registry = new Registry($this->container);
        $this->container['switchboardRegistry'] = $registry;
        $this->container['switchboardExecutor'] = new Executor($this->container);

        $session = $this->createMock(UserSession::class);
        $session->method('getAll')->willReturn(self::USER);
        $session->method('getId')->willReturn(self::USER['id']);
        $this->container['userSession'] = $session;
        $token = $this->createMock(Token::class);
        $token->method('validateReusableCSRFToken')->with('valid-token')->willReturn(true);
        $this->container['token'] = $token;
        $response = $this->createMock(Response::class);
        $response->expects($this->exactly(2))->method('json')->with(['error' => 'unknown command'], 404);
        $this->container['response'] = $response;

        $controller = new SwitchboardApiController($this->container);
        foreach (['fixture.missing', 'fixture.calc'] as $id) {
            $this->container['request'] = new Request(
                $this->container, ['REQUEST_METHOD' => 'POST'], [], ['id' => $id, 'csrf_token' => 'valid-token']
            );
            $controller->run();
        }
        $this->assertSame('dock', $registry->find('fixture.calc', self::USER, self::CONTEXT)['target']['kind'] ?? null);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testAiCommandsAreHiddenWhenConnectorIsAbsent(): void
    {
        // The shared harness can have AiConnector installed alongside Switchboard.
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            $loader->setPsr4('Kanboard\Plugin\AiConnector\\', []);
        }
        $this->assertFalse(class_exists(ProviderRegistry::class));
        $this->listen([$this->command('acme.ai', ['requires_ai' => true])]);

        $registry = new Registry($this->container);
        $user = ['id' => 7, 'role' => 'app-user'];
        $this->assertSame(['acme.ai'], array_column($registry->all(self::CONTEXT), 'id'));
        $this->assertSame([], $registry->permitted($user, self::CONTEXT));
        $this->assertNull($registry->find('acme.ai', $user, self::CONTEXT));
    }

    private function command(string $id, array $overrides = []): array
    {
        return $overrides + [
            'id' => $id,
            'title' => $id,
            'target' => ['kind' => 'handler', 'handler' => static fn(): array => []],
        ];
    }

    private function registerDockFixture(): void
    {
        $route = $this->createMock(Route::class);
        $route->method('findUrl')->willReturn('');
        $this->container['route'] = $route;
        $urlHelper = $this->getMockBuilder(UrlHelper::class)
            ->setConstructorArgs([$this->container])
            ->onlyMethods(['dir'])
            ->getMock();
        $urlHelper->method('dir')->willReturn('/');
        $this->container['helper'] = (object) ['url' => $urlHelper];
        $this->container['harborActionRegistry'] = new class {
            public array $users = [];

            public function forDock(array $user): array
            {
                $this->users[] = $user;
                $nav = ['id' => 'fixture.nav', 'label' => 'Navigate', 'route' => '/x', 'risk' => 'reversible'];
                if ($user['id'] !== 7) {
                    return [$nav];
                }

                return [[
                    'id' => 'fixture.calc',
                    'label' => 'Calculator',
                    'route' => ['controller' => 'FixtureController', 'action' => 'show', 'plugin' => 'Fixture'],
                    'panel' => '/fixture/panel',
                    'key' => '=',
                    'icon' => 'calculator',
                    'risk' => 'read',
                ], $nav];
            }
        };
    }

    private function listen(array $commands): void
    {
        $this->container['hook']->on('switchboard:commands', static fn(): array => $commands);
    }

    private function recordWarnings(int $count): ArrayObject
    {
        $messages = new ArrayObject();
        $this->container['logger']->expects($this->exactly($count))->method('warning')
            ->willReturnCallback(static function (string $message) use ($messages): void {
                $messages[] = $message;
            });

        return $messages;
    }
}
