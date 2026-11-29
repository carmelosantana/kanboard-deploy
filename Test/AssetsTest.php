<?php

namespace Kanboard\Plugin\Deploy\Test;

use PHPUnit\Framework\TestCase;

final class AssetsTest extends TestCase
{
    public function testPaletteUsesHarborTokensWithStockFallbacks(): void
    {
        $css = $this->stylesheet();
        $this->assertMatchesRegularExpression('/var\(--(?:card|muted|foreground|border),\s*[^)]+\)/', $css);

        // Remove custom property fallbacks, including ones containing nested functions.
        $withoutFallbacks = preg_replace(
            '/var\(\s*--[\w-]+\s*,\s*(?:[^()]++|(?<function>\((?:[^()]++|(?&function))*\)))*\)/',
            '',
            $css
        );
        $this->assertDoesNotMatchRegularExpression(
            '/#[\da-f]{3,8}\b|\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\(/i',
            $withoutFallbacks,
            'Put hard-coded colours in a custom property fallback.'
        );
    }

    public function testTablesStackOnPhones(): void
    {
        $this->assertMatchesRegularExpression(
            '/@media\s*\(max-width:\s*640px\)\s*\{(?:[^{}]*\{[^{}]*\})*?[^{}]*\.deploy-table\s+tr\s*\{[^{}]*display:\s*block\s*;/',
            $this->stylesheet()
        );
    }

    private function stylesheet(): string
    {
        return preg_replace('~/\*.*?\*/~s', '', file_get_contents(__DIR__.'/../Assets/css/deploy.css'));
    }
}
