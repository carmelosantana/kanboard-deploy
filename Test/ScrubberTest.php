<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Plugin\Deploy\Model\Scrubber;
use PHPUnit\Framework\TestCase;

final class ScrubberTest extends TestCase
{
    public function testRedactsRawUrlAndJsonFormsAfterRemovingAnsi(): void
    {
        $key = 'fixture/key + "quoted"';
        $value = "fixture / \"é\" \\value";
        $forms = static fn (string $secret): array => [
            $secret,
            rawurlencode($secret),
            urlencode($secret),
            substr(json_encode($secret, JSON_THROW_ON_ERROR), 1, -1),
            substr(json_encode($secret, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 1, -1),
        ];
        $log = implode(' | ', [
            "safe\x1b]0;window title\x07",
            "fixture\x1b[31;1m/key + \"quoted\"\x1b[0m",
            ...$forms($key),
            ...$forms($value),
        ]);

        $this->assertTrue(
            Scrubber::scrub($log, $key, [$value]) === 'safe'.str_repeat(' | [redacted]', 11),
            'The scrubber left ANSI codes or exposed a credential form',
        );
    }

    public function testShortValuesSurviveAndOverlappingSecretsAreFullyRedacted(): void
    {
        $result = Scrubber::scrub('true abcde abcdef abcdef-more', 'abcdef', ['', 'true', 'abcde', 'abcdef-more']);
        $this->assertTrue($result === 'true abcde [redacted] [redacted]', 'Incorrect short or overlapping secret handling');
        $this->assertTrue(Scrubber::scrub('a marker', 'a', []) === '[redacted] m[redacted]rker',
            'The length limit should not apply to the backend key');
        $this->assertTrue(Scrubber::scrub('ééééé éééééé', '', ['ééééé', 'éééééé']) === 'ééééé [redacted]',
            'The env value length limit should count characters');
    }

    public function testKeepsTheLastTwoHundredLinesIncludingBlankLines(): void
    {
        $kept = "\r\n".implode("\r\n", range(4, 202))."\r\n";
        $this->assertSame($kept, Scrubber::scrub("1\r\n2\r\n".$kept, '', []));
        $this->assertSame('', Scrubber::scrub('', '', []));
    }
}
