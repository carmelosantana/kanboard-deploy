<?php

namespace Kanboard\Plugin\Deploy\Test;

use InvalidArgumentException;
use Kanboard\Plugin\Deploy\Model\EnvDiff;
use PHPUnit\Framework\TestCase;

final class EnvDiffTest extends TestCase
{
    public function testParsePreservesLinesAndUsesTheLastAssignment(): void
    {
        $current = "# comment\r\nTOKEN=older-fixture\n\nTOKEN=newer=fixture\r\nEMPTY=\n# tail";
        $parsed = EnvDiff::parse($current);

        $this->assertTrue($parsed['lines'] === [
            "# comment\r\n", "TOKEN=older-fixture\n", "\n", "TOKEN=newer=fixture\r\n", "EMPTY=\n", '# tail',
        ], 'Parsing changed the original lines');
        $this->assertTrue($parsed['values'] === ['TOKEN' => 'newer=fixture', 'EMPTY' => ''], 'Incorrect effective assignments');
        $this->assertSame(['lines' => [], 'values' => []], EnvDiff::parse(''));
    }

    public function testApplyReplacesEffectiveAssignmentAndRemovesAllUnsetOccurrences(): void
    {
        $current = "# comment\r\nTOKEN=original-fixture\r\nDROP=first-fixture\r\n\r\n"
            ."TOKEN=effective-fixture\nDROP=second-fixture\nOPAQUE LINE\r\nKEEP=  untouched-fixture  \r\n";
        $result = EnvDiff::apply($current, ['TOKEN' => 'replacement-fixture', 'ADDED' => ''], ['DROP', 'ABSENT']);

        $this->assertTrue($result === "# comment\r\nTOKEN=original-fixture\r\n\r\n"
            ."TOKEN=replacement-fixture\nOPAQUE LINE\r\nKEEP=  untouched-fixture  \r\nADDED=\r\n",
            'Applying changes did not preserve the expected bytes');
        $this->assertTrue(EnvDiff::apply("KEEP=fixture", ['ADDED' => ''], []) === "KEEP=fixture\nADDED=",
            'Appending to an unterminated env needs a separator');
        $this->assertTrue(EnvDiff::apply('TOKEN=fixture', ['TOKEN' => 'updated-fixture'], []) === 'TOKEN=updated-fixture',
            'Replacing an unterminated line changed its ending');
        $this->assertSame('ADDED=', EnvDiff::apply('', ['ADDED' => ''], []));
    }

    public function testKeysAndMaskedDiffExposeOnlyMetadata(): void
    {
        $set = ['NEW' => 'new-fixture-value', 'OLD' => 'replacement-fixture-value'];
        $unset = ['DROP'];
        $current = "OLD=old-fixture-value\nDROP=removed-fixture-value\n";
        $this->assertTrue(EnvDiff::keys($set, $unset) === [
            'NEW' => ['op' => 'set', 'sha256' => hash('sha256', $set['NEW'])],
            'OLD' => ['op' => 'set', 'sha256' => hash('sha256', $set['OLD'])],
            'DROP' => ['op' => 'unset', 'sha256' => null],
        ], 'Unexpected env key metadata');
        $this->assertTrue(EnvDiff::masked($current, $set, $unset) === ['+ NEW=••••', '~ OLD=••••', '- DROP'],
            'Unexpected masked env diff');
        $this->assertTrue(EnvDiff::hash($current) === hash('sha256', $current), 'Unexpected base hash');
    }

    public function testMaskedKeysUsesStoredOperationsWithoutExposingHashesOrValues(): void
    {
        $current = "export OLD=fixture-old\nDROP=fixture-removed\n";
        $set = ['NEW' => 'fixture-new', 'OLD' => 'fixture-replaced'];
        $unset = ['DROP', 'ABSENT'];
        $keys = EnvDiff::keys($set, $unset);
        $diff = EnvDiff::maskedKeys($current, $keys);

        $this->assertSame(['+ NEW=••••', '~ OLD=••••', '- DROP'], $diff);
        $this->assertSame(EnvDiff::masked($current, $set, $unset), $diff);
        $this->assertStringNotContainsString($keys['NEW']['sha256'], implode("\n", $diff));
    }

    public function testSetPreservesExportAndIndentation(): void
    {
        foreach (['export ', '  ', "\t export "] as $prefix) {
            $current = "# Skipped\r\n".$prefix."TOKEN=abcdef\r\n# Tail";
            $expected = "# Skipped\r\n".$prefix."TOKEN=updated-fixture\r\n# Tail";
            $this->assertTrue(EnvDiff::apply($current, ['TOKEN' => 'updated-fixture'], []) === $expected,
                'Replacing an assignment changed its prefix or surrounding bytes');
            $this->assertSame(['~ TOKEN=••••'], EnvDiff::masked($current, ['TOKEN' => 'updated-fixture'], []));
            $this->assertSame(hash('sha256', $current), EnvDiff::hash($current));
        }
    }

    public function testUnsetRemovesExportedAndIndentedAssignments(): void
    {
        foreach (['export ', '  ', "\t export "] as $prefix) {
            $current = "# Skipped\n".$prefix."TOKEN=abcdef\r\n# Tail";
            $this->assertTrue(EnvDiff::apply($current, [], ['TOKEN']) === "# Skipped\n# Tail",
                'Unsetting an assignment changed surrounding bytes or left the assignment');
            $this->assertSame(['- TOKEN'], EnvDiff::masked($current, [], ['TOKEN']));
        }
    }

    public function testMaskedDiffOmitsAbsentUnsetKeys(): void
    {
        $this->assertSame([], EnvDiff::masked('TOKEN=abcdef', [], ['ABSENT']));
    }

    public function testValidationRejectsInvalidChangesAtEachEntryPoint(): void
    {
        $invalid = [
            [['BAD-KEY' => 'fixture'], []],
            [[], ["VALID\n"]],
            [[str_repeat('A', 129) => 'fixture'], []],
            [['KEY' => str_repeat('é', 16385)], []],
            [['KEY' => "fixture\nOTHER=another-fixture"], []],
            [['KEY' => ['fixture']], []],
            [[], [123]],
            [array_fill_keys(array_map(static fn ($i) => 'KEY'.$i, range(1, 100)), ''), ['EXTRA']],
            [[], []],
            [['KEY' => 'fixture'], ['KEY']],
        ];
        foreach ($invalid as [$set, $unset]) {
            foreach ([
                fn () => EnvDiff::keys($set, $unset),
                fn () => EnvDiff::masked('', $set, $unset),
                fn () => EnvDiff::apply('', $set, $unset),
            ] as $operation) {
                try {
                    $operation();
                    $this->fail('Invalid env change was accepted');
                } catch (InvalidArgumentException $e) {
                    $this->assertTrue($e->getMessage() === 'bad_env', 'Unexpected env validation error');
                }
            }
        }
    }

    public function testValidationAcceptsLimits(): void
    {
        $set = array_fill_keys(array_map(static fn ($i) => 'KEY'.$i, range(1, 99)), '');
        $set[str_repeat('A', 128)] = str_repeat('é', 16384);

        $this->assertCount(100, EnvDiff::keys($set, []));
    }

    public function testUnsetLimitCountsDistinctKeys(): void
    {
        $this->assertSame(
            ['KEY' => ['op' => 'unset', 'sha256' => null]],
            EnvDiff::keys([], array_fill(0, 101, 'KEY')),
        );
    }

    public function testValuesIncludeQuotedAndUnquotedAssignments(): void
    {
        $current = "# IGNORED=comment-fixture\nTOKEN=\"double-fixture\"\nTOKEN='single-fixture'\n"
            ."UNPAIRED='literal-fixture\"\nPLAIN=plain-fixture";

        $this->assertTrue(EnvDiff::values($current) === [
            '"double-fixture"', 'double-fixture', "'single-fixture'", 'single-fixture',
            "'literal-fixture\"", 'plain-fixture',
        ], 'Unexpected values for log redaction');
    }

    public function testValuesIncludeExportedAndIndentedAssignments(): void
    {
        foreach (['export ', '  ', "\t export "] as $prefix) {
            $this->assertTrue(EnvDiff::values($prefix.'TOKEN=abcdef') === ['abcdef'],
                'An assignment with an export or indentation prefix was skipped');
        }
    }

    public function testValuesIncludeUnescapedDoubleQuotedAssignments(): void
    {
        $current = <<<'ENV'
P="a\"bcdef"
PATH="left\\right\q"
SINGLE='left\\right'
ENV;

        $expected = <<<'VALUES'
"a\"bcdef"
a\"bcdef
a"bcdef
"left\\right\q"
left\\right\q
left\right\q
'left\\right'
left\\right
VALUES;

        $this->assertTrue(EnvDiff::values($current) === explode("\n", $expected),
            'Unexpected values for escaped quotes and backslashes');
    }
}
