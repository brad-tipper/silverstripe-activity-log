<?php

namespace BradTipper\ActivityLog\Tests\Stubs;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

class PageDataExtension extends Extension implements TestOnly
{
    protected function updateActivityLogData(array &$data, string $action): void
    {
        $data['hook'] = $action . ':' . $this->owner->Title;
    }
}
