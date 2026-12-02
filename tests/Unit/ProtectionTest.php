<?php

namespace bensomething\rocket\tests\Unit;

use bensomething\rocket\models\Settings;
use bensomething\rocket\services\Protection;
use PHPUnit\Framework\TestCase;

class ProtectionTest extends TestCase
{
    public function testHidesEachSitesIdsOnThatSiteOnly(): void
    {
        $this->assertSame(
            ['not', ['or',
                ['and', ['elements_sites.siteId' => 1], ['elements.id' => [244, 504]]],
                ['and', ['elements_sites.siteId' => 2], ['elements.id' => [54]]],
            ]],
            Protection::buildCondition([1 => [244, 504], 2 => [54]]),
        );
    }

    public function testAddsNoConditionWhenNothingIsLocked(): void
    {
        $this->assertNull(Protection::buildCondition([]));
        $this->assertNull(Protection::buildCondition([1 => []]));
    }

    public function testIsOnByDefault(): void
    {
        $this->assertTrue((new Settings())->hideProtected);
    }
}
