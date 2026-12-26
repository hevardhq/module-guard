<?php
declare(strict_types=1);

namespace Hevard\Guard\Api;

/**
 * A place rules come from (bundled file, admin config, later the update feed).
 */
interface RuleSourceInterface
{
    /**
     * Cheap fingerprint (no parsing) that changes whenever this source's rules change.
     */
    public function getCacheKey(): string;

    /**
     * @return list<array> rules in the Hevard_Guard rule schema
     */
    public function getRules(): array;
}
