<?php

namespace BradTipper\ActivityLog\Tests\Stubs;

use BradTipper\ActivityLog\Model\ActivityLogEntry;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

class TenantStampExtension extends Extension implements TestOnly
{
    protected function onBeforeActivityLog(ActivityLogEntry $entry): void
    {
        $entry->Tenant = 'acme';
    }
}
