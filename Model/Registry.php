<?php

namespace Kanboard\Plugin\Switchboard\Model;

use Closure;
use Kanboard\Core\Base;
use Kanboard\Plugin\AiConnector\Model\ProviderRegistry;
use Pimple\Container;
use Throwable;

class Registry extends Base
{
    private const DEFAULTS = [
        'group' => 'General',
        'keywords' => [],
        'icon' => 'command',
        'risk' => 'read',
        'step_up' => false,
        'requires_ai' => false,
        'input' => null,
    ];

    private Permission $permission;

    public function __construct(Container $c)
    {
        parent::__construct($c);
        $this->permission = new Permission($c);
    }

    public function all(array $ctx): array
    {
        $commands = [];
        foreach ($this->hook->getListeners('switchboard:commands') as $listener) {
            try {
                $descriptors = $listener($ctx);
            } catch (Throwable) {
                $this->warn('', 'listener failed');
                continue;
            }
            if (!is_array($descriptors)) {
                $this->warn('', 'listener failed');
                continue;
            }

            foreach ($descriptors as $descriptor) {
                $descriptor = (is_array($descriptor) ? $descriptor : []) + self::DEFAULTS;
                $id = is_string($descriptor['id'] ?? null) ? $descriptor['id'] : '';
                $reason = $this->invalidReason($descriptor, $id, isset($commands[$id]));
                if ($reason !== null) {
                    $this->warn($id, $reason);
                    continue;
                }

                $commands[$id] = $this->normalize($descriptor);
            }
        }

        usort($commands, static fn(array $a, array $b): int =>
            strcasecmp($a['group'], $b['group']) ?: strcasecmp($a['title'], $b['title']));

        return $commands;
    }

    public function permitted(array $user, array $ctx): array
    {
        return array_values(array_filter(
            $this->commandsForUser($user, $ctx),
            fn(array $descriptor): bool => $this->isPermitted($descriptor, $user, $ctx)
        ));
    }

    public function find(string $id, array $user, array $ctx): ?array
    {
        $descriptor = $this->commandsForUser($user, $ctx)[$id] ?? null;

        return $descriptor !== null && $this->isPermitted($descriptor, $user, $ctx) ? $descriptor : null;
    }

    public function toClient(array $descriptor): array
    {
        $client = array_intersect_key($descriptor, self::DEFAULTS + [
            'id' => true,
            'title' => true,
            'description' => true,
            'shortcut' => true,
        ]);
        $target = $descriptor['target'];
        $kind = $target['kind'];
        $client['target'] = ['kind' => $kind];

        if (in_array($kind, ['route', 'modal', 'post'], true)) {
            $client['url'] = $this->helper->url->to($target['controller'], $target['action'], $target['params'] ?? []);
        }
        if ($kind === 'modal' && isset($target['size'])) {
            $client['target']['size'] = $target['size'];
        }
        if ($kind === 'key') {
            $client['target']['key'] = $target['key'];
        }
        if ($kind === 'dock') {
            $client['target']['url'] = $target['url'];
            $client['target']['panel'] = $target['panel'];
        }

        return $client;
    }

    private function commandsForUser(array $user, array $ctx): array
    {
        $commands = array_column($this->all($ctx), null, 'id');
        foreach ($this->dockCommands($user) as $id => $descriptor) {
            if (isset($commands[$id])) {
                $this->warn($id, 'duplicate of dock action');
                continue;
            }
            $commands[$id] = $descriptor;
        }

        $apps = $this->appCommands();
        if (isset($apps['harbor.dashboard'])) {
            unset($commands['switchboard.core.dashboard']);
        }
        foreach ($apps + $this->settingsCommands() as $id => $descriptor) {
            // A dock action or a command that opens the same page already covers the app.
            $url = $descriptor['target']['url'];
            $covering = isset($commands[$id]) ? $id : array_find_key($commands, fn(array $command): bool =>
                ($command['target']['url'] ?? null) === $url || $this->routeUrl($command['target']) === $url);
            if ($covering === null) {
                $commands[$id] = $descriptor;
                continue;
            }
            // The covering command still answers to the words the app is known by.
            $commands[$covering]['keywords'] = array_values(array_unique(array_merge(
                $commands[$covering]['keywords'] ?? [],
                $descriptor['keywords']
            )));
        }

        return $commands;
    }

    /** Harbor's launcher apps, so every app is one keystroke away. Harbor applied permission. */
    private function appCommands(): array
    {
        if (!isset($this->container['harborShell'])) {
            return [];
        }
        $shell = $this->container['harborShell'];
        if (!is_object($shell) || !method_exists($shell, 'launcher')) {
            return [];
        }

        try {
            $launcher = $shell->launcher();
        } catch (Throwable) {
            $this->warn('', 'launcher unavailable');
            return [];
        }

        $commands = [];
        foreach (['user' => 'Apps', 'admin' => 'Admin'] as $scope => $group) {
            foreach ($launcher[$scope] ?? [] as $app) {
                $id = is_string($app['id'] ?? null) ? $app['id'] : '';
                if (!CommandId::isValid($id) || !$this->nonEmptyString($app['label'] ?? null)
                    || !$this->nonEmptyString($app['url'] ?? null)) {
                    continue;
                }
                $commands[$id] = $this->normalize([
                    'id' => $id,
                    'group' => $group,
                    'title' => $app['label'],
                    'keywords' => $app['keywords'] ?? [],
                    'icon' => $app['icon'] ?? 'cube',
                    'target' => ['kind' => 'dock', 'url' => $app['url'], 'panel' => false],
                ] + self::DEFAULTS);
            }
        }

        return $commands;
    }

    /** Harbor's list of settings pages, so "resend" or "webhooks" finds the page. Admins only; Harbor checks. */
    private function settingsCommands(): array
    {
        $shell = $this->container['harborShell'] ?? null;
        if (!is_object($shell) || !method_exists($shell, 'settings')) {
            return [];
        }

        try {
            $pages = $shell->settings();
        } catch (Throwable) {
            $this->warn('', 'settings list unavailable');
            return [];
        }

        $commands = [];
        foreach ($pages as $page) {
            $label = $page['label'] ?? null;
            $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $label)) ?? '', '-');
            $id = 'settings.' . $slug;
            if ($slug === '' || !CommandId::isValid($id) || isset($commands[$id])
                || !$this->nonEmptyString($label) || !$this->nonEmptyString($page['url'] ?? null)) {
                continue;
            }
            $commands[$id] = $this->normalize([
                'id' => $id,
                'group' => 'Settings',
                'title' => $label,
                'keywords' => ['settings'],
                'icon' => 'cog',
                'target' => ['kind' => 'dock', 'url' => $page['url'], 'panel' => false],
            ] + self::DEFAULTS);
        }

        return $commands;
    }

    private function routeUrl(array $target): ?string
    {
        return ($target['kind'] ?? null) === 'route'
            ? $this->helper->url->to($target['controller'], $target['action'], $target['params'] ?? [])
            : null;
    }

    private function dockCommands(array $user): array
    {
        if (!isset($this->container['harborActionRegistry'])) {
            return [];
        }
        $registry = $this->container['harborActionRegistry'];
        if (!is_object($registry) || !method_exists($registry, 'forDock')) {
            return [];
        }

        $commands = [];
        foreach ($registry->forDock($user) as $action) {
            $id = $action['id'];
            if ($id === 'switchboard.open') {
                continue;
            }

            $url = $this->dockUrl($action['route']);
            if ($url === null) {
                continue;
            }

            $commands[$id] = $this->normalize([
                'id' => $id,
                'group' => 'Quick actions',
                'title' => $action['label'],
                'risk' => $action['risk'] ?? self::DEFAULTS['risk'],
                'shortcut' => $action['key'] ?? null,
                'icon' => $action['icon'] ?? self::DEFAULTS['icon'],
                'target' => ['kind' => 'dock', 'url' => $url, 'panel' => isset($action['panel'])],
            ] + self::DEFAULTS);
        }

        return $commands;
    }

    private function dockUrl(array|string $route): ?string
    {
        if (is_string($route)) {
            return $route;
        }

        $controller = $route['controller'] ?? $route[0] ?? null;
        $action = $route['action'] ?? $route[1] ?? null;
        if (!is_string($controller) || !is_string($action)) {
            return null;
        }

        $params = array_diff_key($route, [0 => true, 1 => true, 'controller' => true, 'action' => true]);
        return $this->helper->url->to($controller, $action, $params);
    }

    private function isPermitted(array $descriptor, array $user, array $ctx): bool
    {
        if ($descriptor['target']['kind'] === 'dock') {
            return true; // Harbor's forDock() already applied permission for this user.
        }

        return $this->permission->allows($descriptor['permission'] ?? null, $user, $ctx)
            && (!$descriptor['requires_ai'] || $this->aiReady());
    }

    private function aiReady(): bool
    {
        try {
            return class_exists(ProviderRegistry::class) && (new ProviderRegistry($this->container))->isReady();
        } catch (Throwable) {
            return false;
        }
    }

    private function invalidReason(array $descriptor, string $id, bool $duplicate): ?string
    {
        return match (true) {
            !CommandId::isValid($id) => 'invalid id',
            $duplicate => 'duplicate id',
            !$this->nonEmptyString($descriptor['title'] ?? null) => 'missing title',
            !in_array($descriptor['risk'], ['read', 'reversible', 'consequential'], true) => 'invalid risk',
            !$this->validTarget($descriptor['target'] ?? null, $id) => 'invalid target',
            $descriptor['target']['kind'] !== 'handler'
                && ($descriptor['risk'] === 'consequential' || $descriptor['step_up']) => 'invalid risk',
            !$this->validInput($descriptor['input']) => 'invalid input schema',
            default => null,
        };
    }

    private function validTarget(mixed $target, string $id): bool
    {
        if (!is_array($target)) {
            return false;
        }

        $handler = $target['handler'] ?? null;
        return match ($target['kind'] ?? null) {
            'key' => str_starts_with($id, 'switchboard.core.') && $this->nonEmptyString($target['key'] ?? null),
            'handler' => ($handler instanceof Closure || is_array($handler)) && is_callable($handler),
            'route', 'modal', 'post' => $this->nonEmptyString($target['controller'] ?? null)
                && $this->nonEmptyString($target['action'] ?? null)
                && is_array($target['params'] ?? [])
                && (!isset($target['size']) || $this->nonEmptyString($target['size'])),
            default => false,
        };
    }

    private function validInput(mixed $input): bool
    {
        if ($input === null) {
            return true;
        }

        if (!is_array($input) || ($input['type'] ?? null) !== 'object'
            || !is_array($input['properties'] ?? null) || count($input['properties']) > 3
            || array_diff_key($input, ['type' => true, 'properties' => true, 'required' => true])) {
            return false;
        }

        foreach ($input['properties'] as $name => $property) {
            if (!$this->nonEmptyString($name) || !$this->validProperty($property)) {
                return false;
            }
        }

        $required = $input['required'] ?? [];
        return is_array($required) && array_is_list($required)
            && array_all($required, static fn($name): bool => is_string($name) && isset($input['properties'][$name]));
    }

    private function validProperty(mixed $property): bool
    {
        if (!is_array($property) || ($property['type'] ?? null) !== 'string'
            || array_diff_key($property, [
                'type' => true, 'title' => true, 'maxLength' => true, 'enum' => true, 'format' => true,
            ])) {
            return false;
        }

        $title = $property['title'] ?? null;
        $maxLength = $property['maxLength'] ?? 500;
        $enum = $property['enum'] ?? null;
        $format = $property['format'] ?? null;

        return (!array_key_exists('title', $property) || ($this->nonEmptyString($title) && mb_strlen($title, 'UTF-8') <= 80))
            && (!array_key_exists('maxLength', $property) || (is_int($property['maxLength']) && $maxLength >= 0))
            && (!array_key_exists('enum', $property)
                || (is_array($enum) && array_is_list($enum) && $enum !== []
                    && array_all($enum, static fn($value): bool => is_string($value))))
            && (!array_key_exists('format', $property) || in_array($format, ['project', 'task', 'user'], true));
    }

    private function normalize(array $descriptor): array
    {
        foreach (['group', 'icon'] as $field) {
            if (!$this->nonEmptyString($descriptor[$field])) {
                $descriptor[$field] = self::DEFAULTS[$field];
            }
        }
        foreach (['description', 'shortcut'] as $field) {
            if (!is_string($descriptor[$field] ?? null)) {
                unset($descriptor[$field]);
            }
        }
        $descriptor['keywords'] = is_array($descriptor['keywords'])
            ? array_values(array_filter($descriptor['keywords'], is_string(...)))
            : [];
        $descriptor['step_up'] = (bool) $descriptor['step_up'];
        $descriptor['requires_ai'] = (bool) $descriptor['requires_ai'];

        return $descriptor;
    }

    private function nonEmptyString(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    private function warn(string $id, string $reason): void
    {
        $this->logger->warning(sprintf('Switchboard: skipped command "%s" (%s)', $id, $reason));
    }
}
