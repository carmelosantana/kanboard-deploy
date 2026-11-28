<?php

namespace Kanboard\Plugin\Deploy\Test;

use Kanboard\Plugin\Deploy\Model\SealError;
use PHPUnit\Framework\TestCase;

final class SealErrorTest extends TestCase
{
    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testSealErrorAutoloadsOnItsOwn(): void
    {
        $this->assertTrue(class_exists(SealError::class));
        $this->assertSame('bad_seal', (new SealError('bad_seal'))->getMessage());
    }
}
