<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model;

use Hevard\Guard\Model\Cidr;
use PHPUnit\Framework\TestCase;

class CidrTest extends TestCase
{
    public function testMatchesIpv4Range(): void
    {
        $this->assertTrue(Cidr::matches('203.0.113.7', '203.0.113.0/24'));
        $this->assertFalse(Cidr::matches('198.51.100.1', '203.0.113.0/24'));
    }

    public function testMatchesIpv6Range(): void
    {
        $this->assertTrue(Cidr::matches('2001:db8::1', '2001:db8::/32'));
        $this->assertFalse(Cidr::matches('2001:db9::1', '2001:db8::/32'));
    }

    public function testPlainIpIsExactMatch(): void
    {
        $this->assertTrue(Cidr::matches('203.0.113.7', '203.0.113.7'));
        $this->assertFalse(Cidr::matches('203.0.113.8', '203.0.113.7'));
    }

    public function testFamilyMismatchNeverMatches(): void
    {
        $this->assertFalse(Cidr::matches('203.0.113.7', '2001:db8::/32'));
        $this->assertFalse(Cidr::matches('2001:db8::1', '0.0.0.0/0'));
    }

    public function testNonByteAlignedPrefix(): void
    {
        $this->assertTrue(Cidr::matches('10.0.0.130', '10.0.0.128/25'));
        $this->assertFalse(Cidr::matches('10.0.0.127', '10.0.0.128/25'));
    }

    public function testIsValid(): void
    {
        foreach (['10.0.0.0/8', '2001:db8::/32', '1.2.3.4', '0.0.0.0/0'] as $ok) {
            $this->assertTrue(Cidr::isValid($ok), $ok);
        }
        foreach (['abc', '10.0.0.0/33', '2001:db8::/129', '1.2.3.4/-1', '', '1.2.3.4/', '1.2.3.4/8x'] as $bad) {
            $this->assertFalse(Cidr::isValid($bad), $bad);
        }
    }

    public function testInvalidRequestIpNeverMatches(): void
    {
        $this->assertFalse(Cidr::matches('', '0.0.0.0/0'));
        $this->assertFalse(Cidr::matches('not-an-ip', '0.0.0.0/0'));
    }
}
