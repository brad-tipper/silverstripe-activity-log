<?php

namespace BradTipper\ActivityLog\Tests\Stubs;

use BradTipper\ActivityLog\ActivityContextProvider;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

class StubContextProvider implements ActivityContextProvider, TestOnly
{
    public function getActivityContext(string $event, ?DataObject $object, array $data): array
    {
        return ['tenant' => 'acme'];
    }
}
