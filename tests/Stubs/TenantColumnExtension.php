<?php

namespace BradTipper\ActivityLog\Tests\Stubs;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

class TenantColumnExtension extends Extension implements TestOnly
{
    private static array $db = [
        'Tenant' => 'Varchar(50)',
    ];
}
