<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Core\Plugin\Hook;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Switchboard\Plugin;
use KanboardTests\units\Base;

final class LayoutRootTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->container['hook'] = new Hook();
        $this->container['request'] = new Request(
            $this->container,
            ['REQUEST_METHOD' => 'GET'],
            ['project_id' => '21', 'task_id' => '42']
        );
        (new Plugin($this->container))->initialize();
    }

    public function testGuestsHaveNoLayoutRoot(): void
    {
        $this->assertSame('', trim($this->renderLayoutBottom()));
    }

    public function testLoggedInRootHasEndpointsContextAndStatus(): void
    {
        $this->logIn();
        $root = $this->layoutRoot();

        foreach (['commands', 'providers', 'search', 'run', 'used', 'page'] as $endpoint) {
            $this->assertNotEmpty($root->getAttribute("data-$endpoint-url"));
        }
        $this->assertNotEmpty($root->getAttribute('data-csrf'));
        $this->assertTrue($this->container['token']->validateCSRFToken($root->getAttribute('data-form-csrf')));
        $this->assertSame('1', $root->getAttribute('data-single-keys'));
        $this->assertSame('21', $root->getAttribute('data-project-id'));
        $this->assertSame('42', $root->getAttribute('data-task-id'));
        $this->assertNotNull($root->querySelector('[data-slot="switchboard-status"][role="status"]'));
    }

    /** A live region is announced only when it exists before its first message (#7338). */
    public function testRootHasAnEmptyToastLiveRegionBeforeAnyMessage(): void
    {
        $this->logIn();
        $slot = $this->layoutRoot()->querySelector('[data-slot="switchboard-toast"][role="status"]');
        $this->assertNotNull($slot);
        $this->assertSame('', $slot->textContent);
    }

    /** @dataProvider legacyRegistries */
    public function testSavedPreferenceDisablesSingleKeyShortcuts(?object $registry): void
    {
        if ($registry !== null) {
            $this->container['harborActionRegistry'] = $registry;
        }
        $userId = $this->logIn();
        $metadata = $this->container['userMetadataModel'];
        $this->assertTrue($metadata->save($userId, ['switchboard.single_keys' => '0']));

        $this->assertSame('0', $this->layoutRoot()->getAttribute('data-single-keys'));
        $this->assertArrayNotHasKey('kit.single_keys', $metadata->getAll($userId));

        $this->assertTrue($metadata->save($userId, ['kit.single_keys' => '0', 'switchboard.single_keys' => '1']));
        $this->assertSame('1', $this->layoutRoot()->getAttribute('data-single-keys'));
    }

    public static function legacyRegistries(): array
    {
        return [
            'no Harbor' => [null],
            'Harbor without forDock' => [new stdClass()],
        ];
    }

    public function testHarborPreferenceTakesPrecedenceOverTheLegacyPreference(): void
    {
        $this->installDockRegistry();
        $userId = $this->logIn();
        $metadata = $this->container['userMetadataModel'];
        $this->assertTrue($metadata->save($userId, ['kit.single_keys' => '0', 'switchboard.single_keys' => '1']));

        $this->assertSame('0', $this->layoutRoot()->getAttribute('data-single-keys'));
        $this->assertSame('0', $metadata->getAll($userId)['kit.single_keys']);
    }

    public function testHarborMigratesAnUnsetPreferenceOnce(): void
    {
        $this->installDockRegistry();
        $userId = $this->logIn();
        $metadata = $this->container['userMetadataModel'];
        $this->assertTrue($metadata->save($userId, ['switchboard.single_keys' => '0']));

        $this->assertSame('0', $this->layoutRoot()->getAttribute('data-single-keys'));
        $this->assertSame('0', $metadata->getAll($userId)['kit.single_keys'] ?? null);

        $this->assertTrue($metadata->save($userId, ['kit.single_keys' => '1']));
        $this->assertSame('1', $this->layoutRoot()->getAttribute('data-single-keys'));
        $this->assertSame('1', $metadata->getAll($userId)['kit.single_keys']);
    }

    private function installDockRegistry(): void
    {
        $this->container['harborActionRegistry'] = new class {
            public function forDock(array $user): array
            {
                return [];
            }
        };
    }

    private function logIn(): int
    {
        $users = $this->container['userModel'];
        $userId = $users->create(['username' => 'layout-user', 'role' => Role::APP_USER]);
        $this->container['userSession']->initialize($users->getById($userId));

        return $userId;
    }

    private function renderLayoutBottom(): string
    {
        return $this->container['helper']->hook->render('template:layout:bottom');
    }

    private function layoutRoot(): \Dom\Element
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html>'.$this->renderLayoutBottom());
        $root = $document->getElementById('switchboard-root');
        $this->assertInstanceOf(\Dom\Element::class, $root);

        return $root;
    }
}
