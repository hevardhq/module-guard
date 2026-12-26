<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model;

use Hevard\Guard\Model\CustomRuleValidator;
use PHPUnit\Framework\TestCase;

class CustomRuleValidatorTest extends TestCase
{
    private function validate(array $row): array
    {
        return (new CustomRuleValidator())->validate(['_r1' => $row]);
    }

    public function testValidRowPasses(): void
    {
        $this->assertSame([], $this->validate([
            'name' => 'ok', 'path' => 'customer/address_file/upload', 'ip' => '10.0.0.0/8, 2001:db8::1',
            'input_key' => 'a,b', 'input_pattern' => 'ev(il|ul)', 'mode' => 'log',
        ]));
    }

    public function testBadRegexRejected(): void
    {
        $errors = $this->validate(['name' => 'Bad pattern', 'input_pattern' => '(unclosed', 'mode' => 'block']);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Bad pattern', $errors[0]);
    }

    public function testPatternContainingDelimiterIsValid(): void
    {
        $this->assertSame([], $this->validate(['name' => 'tilde', 'input_pattern' => 'a~b', 'mode' => 'block']));
    }

    public function testBadIpRejected(): void
    {
        $errors = $this->validate(['name' => 'ip', 'ip' => '10.0.0.0/33', 'mode' => 'block']);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('10.0.0.0/33', $errors[0]);
    }

    public function testRowWithoutConditionsRejected(): void
    {
        $errors = $this->validate(['name' => 'empty', 'mode' => 'block']);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString('at least one of', $errors[0]);
    }

    public function testUnknownModeRejected(): void
    {
        $errors = $this->validate(['name' => 'm', 'path' => 'x', 'mode' => 'drop']);
        $this->assertCount(1, $errors);
    }

    public function testUnnamedRowUsesRowId(): void
    {
        $errors = $this->validate(['mode' => 'block']);
        $this->assertStringContainsString('_r1', $errors[0]);
    }

    public function testEmptyPlaceholderRowIgnored(): void
    {
        $this->assertSame([], (new CustomRuleValidator())->validate(['__empty' => '']));
    }
}
