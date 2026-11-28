<?php

namespace BradTipper\ActivityLog\Tests\Stubs;

use BradTipper\ActivityLog\Model\ActivityLogEntry;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

class VetoExtension extends Extension implements TestOnly
{
    protected function onBeforeActivityLog(ActivityLogEntry $entry): ?bool
    {
        return $entry->Event === 'veto.me' ? false : null;
    }
}
