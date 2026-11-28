<?php

namespace BradTipper\ActivityLog\Tests\Stubs;

use BradTipper\ActivityLog\ActivityLogger;
use RuntimeException;
use SilverStripe\Dev\TestOnly;

class FailingLogger extends ActivityLogger implements TestOnly
{
    public function prune(int $days): int
    {
        throw new RuntimeException('Prune failed');
    }
}
