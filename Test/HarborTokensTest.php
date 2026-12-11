<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Plugin\Switchboard\Plugin;
use KanboardTests\units\Base;

final class HarborTokensTest extends Base
{
    private const CSS = __DIR__.'/../Assets/css/switchboard.css';
    private const KIT_TOKENS = [
        'border', 'foreground', 'muted', 'muted-foreground', 'popover', 'ring', 'row-line', 'secondary', 'shadow-xl',
        'tooltip-shadow-color',
    ];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $tokens = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($tokens)) {
            $harbor = $this->stripComments(file_get_contents($tokens));
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('/--'.preg_quote($token, '/').'\s*:/', $harbor);
            }
        }

        $css = $this->stripComments(file_get_contents(self::CSS));
        $outsideTokenFallbacks = preg_replace(
            '~var\(\s*--(?:'.implode('|', self::KIT_TOKENS).')\s*,[^()]*(?:\([^()]*\)[^()]*)*\)~',
            'var()',
            $css
        );
        $this->assertDoesNotMatchRegularExpression('~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(~i', $outsideTokenFallbacks);
        $this->assertDoesNotMatchRegularExpression('~var\(\s*--[\w-]+\s*\)~', $css, 'Every var() needs a fallback.');
    }

    public function testPrivatePaletteAliasesKitTokens(): void
    {
        $css = $this->stripComments(file_get_contents(self::CSS));
        preg_match_all('/(--switchboard-[\w-]+)\s*:\s*([^;}]+)/', $css, $declarations, PREG_SET_ORDER);
        $this->assertNotEmpty($declarations);
        foreach ($declarations as [, $property, $value]) {
            $this->assertMatchesRegularExpression('~^var\(\s*--(?:'.implode('|', self::KIT_TOKENS).')\s*,~', $value, $property);
        }
    }

    public function testSitewideStylesheetIsIntentional(): void
    {
        // The command palette, launcher and live regions are available from every page.
        (new Plugin($this->container))->initialize();
        $this->container['request'] = new Request(
            $this->container,
            ['REQUEST_METHOD' => 'GET'],
            ['controller' => 'DashboardController', 'action' => 'show']
        );
        $this->container['router']->dispatch();
        $hook = $this->container['helper']->hook;
        $this->assertStringContainsString('plugins/Switchboard/Assets/css/switchboard.css', $hook->asset('css', 'template:layout:css'));
        $scripts = $hook->asset('js', 'template:layout:js');
        foreach (['switchboard-core.js', 'switchboard.js'] as $script) {
            $this->assertStringContainsString('plugins/Switchboard/Assets/js/'.$script, $scripts);
        }

        $css = file_get_contents(self::CSS);
        // Raised from 6000 when the palette gained its field row, icon column, key hints and the header search pill.
        $this->assertLessThanOrEqual(9000, strlen($css));
        preg_match_all('/([^{}]+)\{/', $this->stripComments($css), $rules);
        foreach ($rules[1] as $rule) {
            if (str_starts_with(trim($rule), '@media ')) {
                continue;
            }
            foreach (explode(',', $rule) as $selector) {
                $selector = trim($selector);
                $this->assertMatchesRegularExpression(
                    '~\A(?:html:has\(dialog\[data-slot=switchboard\]\[open\]\)\z|'
                    .'(?:dialog\[data-slot=switchboard\]|a\[data-slot=switchboard-trigger\]|'
                    .'#switchboard-root\s*>\s*\[data-slot=switchboard-(?:status|toast)\])'
                    .'(?=\z|[\s>:\[])[^+\~]*\z)~',
                    $selector
                );
            }
        }
    }

    private function stripComments(string $css): string
    {
        return preg_replace('~/\*.*?\*/~s', '', $css);
    }
}
