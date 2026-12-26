<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Model\Feed;

use Magento\Framework\FlagManager;

/**
 * FlagManager mock over $this->flags (values stored as given, like the real JSON round-trip for arrays).
 */
trait InMemoryFlags
{
    private array $flags = [];

    private function flagManager(): FlagManager
    {
        $flagManager = $this->createMock(FlagManager::class);
        $flagManager->method('getFlagData')->willReturnCallback(fn (string $code) => $this->flags[$code] ?? null);
        $flagManager->method('saveFlag')->willReturnCallback(function (string $code, $value): bool {
            $this->flags[$code] = json_decode(json_encode($value), true);
            return true;
        });
        return $flagManager;
    }
}
