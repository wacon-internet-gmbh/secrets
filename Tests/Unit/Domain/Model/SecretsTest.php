<?php

declare(strict_types=1);

namespace WACON\Secrets\Tests\Unit\Domain\Model;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;
use WACON\Secrets\Domain\Model\Secrets;

final class SecretsTest extends UnitTestCase
{
    #[Test]
    public function getSecretReturnsEmptyStringInitially(): void
    {
        self::assertSame('', (new Secrets())->getSecret());
    }

    #[Test]
    public function setSecretSetsSecret(): void
    {
        $subject = new Secrets();
        $subject->setSecret('v2:abc');

        self::assertSame('v2:abc', $subject->getSecret());
    }

    #[Test]
    public function endtimeIsZeroInitiallyAndCanBeSet(): void
    {
        $subject = new Secrets();
        self::assertSame(0, $subject->getEndtime());

        $subject->setEndtime(1800000000);
        self::assertSame(1800000000, $subject->getEndtime());
    }
}
